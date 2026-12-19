<?php
declare(strict_types=1);

/**
 * Web Push (RFC 8030/8188/8291/8292) senza dipendenze esterne.
 *
 * - crittografia aes128gcm con ECDH P-256 e HKDF-SHA256;
 * - autenticazione VAPID (JWT ES256) con chiavi generate una volta e
 *   conservate nel database (oppure fornite da config.php);
 * - invio HTTPS tramite cURL verso il push service del browser.
 *
 * Le tabelle sono create automaticamente (CREATE TABLE IF NOT EXISTS) per
 * funzionare anche su installazioni esistenti senza passaggi manuali.
 */

require_once __DIR__ . '/i18n.php';

const PUSH_TTL_S = 86400;
const PUSH_VAPID_TTL_S = 43200;
const PUSH_HUNGER_THRESHOLD = 80;
const PUSH_HUNGER_COOLDOWN_S = 43200;
const PUSH_MAX_SUBSCRIPTIONS_PER_USER = 10;
const PUSH_MAX_FAILURES = 20;
const PUSH_TEXT_LIMIT = 220;

function push_ensure_schema(): void
{
    static $done = false;
    if ($done) {
        return;
    }

    $pdo = db();
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS push_subscriptions (
           id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
           user_id INT UNSIGNED NOT NULL,
           endpoint VARCHAR(512) NOT NULL,
           endpoint_hash CHAR(64) NOT NULL,
           p256dh VARCHAR(128) NOT NULL,
           auth VARCHAR(64) NOT NULL,
           locale VARCHAR(5) NOT NULL DEFAULT 'it',
           user_agent VARCHAR(255) NOT NULL DEFAULT '',
           created_at DATETIME NOT NULL,
           updated_at DATETIME NOT NULL,
           last_success_at DATETIME NULL,
           failure_count SMALLINT UNSIGNED NOT NULL DEFAULT 0,
           UNIQUE KEY uniq_push_endpoint (endpoint_hash),
           KEY idx_push_user (user_id),
           CONSTRAINT fk_push_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
         ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS push_settings (
           name VARCHAR(64) NOT NULL PRIMARY KEY,
           value TEXT NOT NULL
         ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS push_hunger_reminders (
           chat_id INT UNSIGNED NOT NULL PRIMARY KEY,
           last_sent_at DATETIME NOT NULL,
           CONSTRAINT fk_push_hunger_chat FOREIGN KEY (chat_id) REFERENCES chats(id) ON DELETE CASCADE
         ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    $done = true;
}

// --- Utility base64url, HKDF e chiavi EC ----------------------------------

function push_base64url_encode(string $data): string
{
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}

function push_base64url_decode(string $value): ?string
{
    $value = trim($value);
    if (preg_match('/^[A-Za-z0-9_-]*$/', $value) !== 1) {
        return null;
    }
    $value = strtr($value, '-_', '+/');
    $remainder = strlen($value) % 4;
    if ($remainder > 0) {
        $value .= str_repeat('=', 4 - $remainder);
    }
    $decoded = base64_decode($value, true);

    return $decoded === false ? null : $decoded;
}

function push_hkdf_extract(string $salt, string $ikm): string
{
    return hash_hmac('sha256', $ikm, $salt, true);
}

function push_hkdf_expand(string $prk, string $info, int $length): string
{
    $output = '';
    $block = '';
    $counter = 1;
    while (strlen($output) < $length) {
        $block = hash_hmac('sha256', $block . $info . chr($counter), $prk, true);
        $output .= $block;
        $counter++;
    }

    return substr($output, 0, $length);
}

function push_ec_public_pem(string $uncompressed): ?string
{
    if (strlen($uncompressed) !== 65 || ord($uncompressed[0]) !== 0x04) {
        return null;
    }

    $der = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200') . $uncompressed;
    if ($der === false) {
        return null;
    }

    return "-----BEGIN PUBLIC KEY-----\n"
        . chunk_split(base64_encode($der), 64, "\n")
        . "-----END PUBLIC KEY-----\n";
}

function push_ec_public_raw(OpenSSLAsymmetricKey $key): ?string
{
    $details = openssl_pkey_get_details($key);
    if ($details === false || !isset($details['ec']['x'], $details['ec']['y'])) {
        return null;
    }

    $x = str_pad((string) $details['ec']['x'], 32, "\0", STR_PAD_LEFT);
    $y = str_pad((string) $details['ec']['y'], 32, "\0", STR_PAD_LEFT);

    return "\x04" . $x . $y;
}

function push_generate_ec_key(): OpenSSLAsymmetricKey
{
    $options = [
        'private_key_type' => OPENSSL_KEYTYPE_EC,
        'curve_name' => 'prime256v1',
    ];
    $key = @openssl_pkey_new($options);
    if ($key === false) {
        // Alcune build PHP/OpenSSL non trovano il file di configurazione
        // predefinito: proviamo i percorsi più comuni prima di arrenderci.
        foreach (['/etc/ssl/openssl.cnf', '/etc/pki/tls/openssl.cnf'] as $config) {
            if (!is_readable($config)) {
                continue;
            }
            $key = @openssl_pkey_new($options + ['config' => $config]);
            if ($key !== false) {
                break;
            }
        }
    }
    if ($key === false) {
        throw new RuntimeException('Impossibile generare la chiave EC.');
    }

    return $key;
}

/**
 * Converte una firma ECDSA DER (prodotta da openssl_sign) nel formato
 * JWS ES256: R e S ciascuno su 32 byte.
 */
function push_export_private_key(OpenSSLAsymmetricKey $key): ?string
{
    if (@openssl_pkey_export($key, $pem) && is_string($pem) && $pem !== '') {
        return $pem;
    }
    foreach (['/etc/ssl/openssl.cnf', '/etc/pki/tls/openssl.cnf'] as $config) {
        if (!is_readable($config)) {
            continue;
        }
        if (@openssl_pkey_export($key, $pem, null, ['config' => $config])
            && is_string($pem) && $pem !== '') {
            return $pem;
        }
    }

    return null;
}

function push_der_to_raw_signature(string $der): ?string
{
    $length = strlen($der);
    $pos = 0;
    if ($length < 8 || ord($der[$pos++]) !== 0x30) {
        return null;
    }

    $seqLength = ord($der[$pos++]);
    if ($seqLength & 0x80) {
        $octets = $seqLength & 0x7f;
        if ($octets < 1 || $octets > 2 || $pos + $octets > $length) {
            return null;
        }
        $seqLength = 0;
        for ($i = 0; $i < $octets; $i++) {
            $seqLength = ($seqLength << 8) | ord($der[$pos++]);
        }
    }
    if ($pos + $seqLength > $length) {
        return null;
    }

    if (ord($der[$pos++]) !== 0x02) {
        return null;
    }
    $rLength = ord($der[$pos++]);
    if ($rLength === 0 || $pos + $rLength > $length) {
        return null;
    }
    $r = substr($der, $pos, $rLength);
    $pos += $rLength;

    if ($pos >= $length || ord($der[$pos++]) !== 0x02) {
        return null;
    }
    $sLength = ord($der[$pos++]);
    if ($sLength === 0 || $pos + $sLength > $length) {
        return null;
    }
    $s = substr($der, $pos, $sLength);

    $r = ltrim($r, "\0");
    $s = ltrim($s, "\0");
    if (strlen($r) > 32 || strlen($s) > 32) {
        return null;
    }

    return str_pad($r, 32, "\0", STR_PAD_LEFT) . str_pad($s, 32, "\0", STR_PAD_LEFT);
}

// --- VAPID ------------------------------------------------------------------

function push_vapid_subject_default(): string
{
    $host = trim((string) ($_SERVER['HTTP_HOST'] ?? ''));
    if ($host !== '' && preg_match('/^[A-Za-z0-9.\-]+(?::\d+)?$/', $host) === 1) {
        return 'https://' . $host;
    }

    return 'mailto:admin@localhost';
}

/**
 * Restituisce ['public' => base64url, 'private' => PEM, 'subject' => string].
 * Se config.php definisce VAPID_PUBLIC_KEY/VAPID_PRIVATE_KEY queste hanno la
 * precedenza; altrimenti le chiavi vengono create una volta e salvate in DB.
 */
function push_vapid_keys(): array
{
    static $cached = null;
    if (is_array($cached)) {
        return $cached;
    }

    $subject = defined('VAPID_SUBJECT') && is_string(VAPID_SUBJECT) && VAPID_SUBJECT !== ''
        ? VAPID_SUBJECT
        : push_vapid_subject_default();

    if (defined('VAPID_PUBLIC_KEY') && defined('VAPID_PRIVATE_KEY')
        && is_string(VAPID_PUBLIC_KEY) && VAPID_PUBLIC_KEY !== ''
        && is_string(VAPID_PRIVATE_KEY) && VAPID_PRIVATE_KEY !== '') {
        return $cached = [
            'public' => VAPID_PUBLIC_KEY,
            'private' => VAPID_PRIVATE_KEY,
            'subject' => $subject,
        ];
    }

    push_ensure_schema();
    $load = static function (): array {
        $stmt = db()->query(
            "SELECT name, value FROM push_settings
              WHERE name IN ('vapid_public', 'vapid_private', 'vapid_subject')"
        );
        $values = [];
        foreach ($stmt->fetchAll() as $row) {
            $values[(string) $row['name']] = (string) $row['value'];
        }
        return $values;
    };

    $values = $load();
    if (!isset($values['vapid_public'], $values['vapid_private'])
        || $values['vapid_public'] === '' || $values['vapid_private'] === '') {
        $key = push_generate_ec_key();
        $privatePem = push_export_private_key($key);
        if ($privatePem === null) {
            throw new RuntimeException('Impossibile esportare la chiave VAPID.');
        }
        $publicRaw = push_ec_public_raw($key);
        if ($publicRaw === null) {
            throw new RuntimeException('Impossibile leggere la chiave pubblica VAPID.');
        }
        $insert = db()->prepare('INSERT IGNORE INTO push_settings (name, value) VALUES (?, ?)');
        $insert->execute(['vapid_public', push_base64url_encode($publicRaw)]);
        $insert->execute(['vapid_private', $privatePem]);
        $insert->execute(['vapid_subject', $subject]);
        $values = $load();
    }

    return $cached = [
        'public' => $values['vapid_public'] ?? '',
        'private' => $values['vapid_private'] ?? '',
        'subject' => ($values['vapid_subject'] ?? '') !== '' ? $values['vapid_subject'] : $subject,
    ];
}

function push_vapid_header(string $endpoint): ?string
{
    $parts = parse_url($endpoint);
    if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
        return null;
    }
    $origin = strtolower((string) $parts['scheme']) . '://' . strtolower((string) $parts['host']);
    if (isset($parts['port']) && (int) $parts['port'] !== 443) {
        $origin .= ':' . (int) $parts['port'];
    }

    $keys = push_vapid_keys();
    $private = openssl_pkey_get_private($keys['private']);
    if ($private === false) {
        return null;
    }

    $header = push_base64url_encode((string) json_encode(['typ' => 'JWT', 'alg' => 'ES256']));
    $claims = push_base64url_encode((string) json_encode([
        'aud' => $origin,
        'exp' => time() + PUSH_VAPID_TTL_S,
        'sub' => $keys['subject'],
    ], JSON_UNESCAPED_SLASHES));
    $input = $header . '.' . $claims;

    if (!openssl_sign($input, $derSignature, $private, OPENSSL_ALGO_SHA256)) {
        return null;
    }
    $rawSignature = push_der_to_raw_signature($derSignature);
    if ($rawSignature === null) {
        return null;
    }

    return 'vapid t=' . $input . '.' . push_base64url_encode($rawSignature)
        . ', k=' . $keys['public'];
}

// --- Cifratura payload aes128gcm -------------------------------------------

/**
 * Cifra il payload JSON secondo RFC 8291.
 * I parametri opzionali servono solo per i test vettoriali.
 */
function push_encrypt_payload(
    array $subscription,
    string $payload,
    ?string $salt = null,
    ?OpenSSLAsymmetricKey $senderKey = null
): ?string {
    $uaPublic = push_base64url_decode((string) ($subscription['p256dh'] ?? ''));
    $authSecret = push_base64url_decode((string) ($subscription['auth'] ?? ''));
    if ($uaPublic === null || strlen($uaPublic) !== 65 || ord($uaPublic[0]) !== 0x04
        || $authSecret === null || strlen($authSecret) !== 16) {
        return null;
    }

    $uaPublicPem = push_ec_public_pem($uaPublic);
    if ($uaPublicPem === null) {
        return null;
    }

    $key = $senderKey ?? push_generate_ec_key();
    $asPublic = push_ec_public_raw($key);
    if ($asPublic === null) {
        return null;
    }

    $ecdhSecret = openssl_pkey_derive($uaPublicPem, $key, 32);
    if (!is_string($ecdhSecret) || strlen($ecdhSecret) !== 32) {
        return null;
    }

    $prkKey = push_hkdf_extract($authSecret, $ecdhSecret);
    $keyInfo = "WebPush: info\0" . $uaPublic . $asPublic;
    $ikm = push_hkdf_expand($prkKey, $keyInfo, 32);

    $salt = $salt ?? random_bytes(16);
    if (strlen($salt) !== 16) {
        return null;
    }
    $prk = push_hkdf_extract($salt, $ikm);
    $cek = push_hkdf_expand($prk, "Content-Encoding: aes128gcm\0", 16);
    $nonce = push_hkdf_expand($prk, "Content-Encoding: nonce\0", 12);

    $tag = '';
    $ciphertext = openssl_encrypt(
        $payload . "\x02",
        'aes-128-gcm',
        $cek,
        OPENSSL_RAW_DATA,
        $nonce,
        $tag,
        '',
        16
    );
    if ($ciphertext === false || strlen($tag) !== 16) {
        return null;
    }

    return $salt . pack('N', 4096) . chr(65) . $asPublic . $ciphertext . $tag;
}

// --- Validazione e gestione sottoscrizioni --------------------------------

function push_valid_endpoint(string $endpoint): bool
{
    if ($endpoint === '' || strlen($endpoint) > 512 || preg_match('/\s/', $endpoint) === 1) {
        return false;
    }
    $parts = parse_url($endpoint);
    if (!is_array($parts) || strtolower((string) ($parts['scheme'] ?? '')) !== 'https') {
        return false;
    }
    if (isset($parts['user']) || isset($parts['pass'])) {
        return false;
    }
    if (isset($parts['port']) && (int) $parts['port'] !== 443) {
        return false;
    }
    $host = strtolower((string) ($parts['host'] ?? ''));
    if ($host === '' || $host === 'localhost' || str_ends_with($host, '.local')
        || str_ends_with($host, '.localhost') || str_ends_with($host, '.internal')) {
        return false;
    }
    if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
        return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    }

    return str_contains($host, '.');
}

function push_valid_subscription(array $subscription): bool
{
    $endpoint = trim((string) ($subscription['endpoint'] ?? ''));
    $keys = $subscription['keys'] ?? null;
    if (!is_array($keys) || !push_valid_endpoint($endpoint)) {
        return false;
    }
    $p256dh = push_base64url_decode((string) ($keys['p256dh'] ?? ''));
    $auth = push_base64url_decode((string) ($keys['auth'] ?? ''));

    return $p256dh !== null && strlen($p256dh) === 65 && ord($p256dh[0]) === 0x04
        && $auth !== null && strlen($auth) === 16;
}

function push_subscribe(
    int $userId,
    array $subscription,
    string $locale,
    string $userAgent
): bool {
    if ($userId <= 0 || !push_valid_subscription($subscription)) {
        return false;
    }
    if (!is_supported_locale($locale)) {
        $locale = DEFAULT_LOCALE;
    }
    $endpoint = trim((string) $subscription['endpoint']);
    $keys = $subscription['keys'];
    $p256dh = push_base64url_decode((string) $keys['p256dh']);
    $auth = push_base64url_decode((string) $keys['auth']);
    if ($p256dh === null || $auth === null) {
        return false;
    }

    push_ensure_schema();
    $now = now_utc();
    $hash = hash('sha256', $endpoint);
    $stmt = db()->prepare(
        'INSERT INTO push_subscriptions
           (user_id, endpoint, endpoint_hash, p256dh, auth, locale, user_agent,
            created_at, updated_at, failure_count)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 0)
         ON DUPLICATE KEY UPDATE
           user_id = VALUES(user_id),
           endpoint = VALUES(endpoint),
           p256dh = VALUES(p256dh),
           auth = VALUES(auth),
           locale = VALUES(locale),
           user_agent = VALUES(user_agent),
           updated_at = VALUES(updated_at),
           failure_count = 0'
    );
    $stmt->execute([
        $userId,
        $endpoint,
        $hash,
        push_base64url_encode($p256dh),
        push_base64url_encode($auth),
        $locale,
        substr($userAgent, 0, 255),
        $now,
        $now,
    ]);

    // Mantiene solo le sottoscrizioni più recenti dell'utente.
    $prune = db()->prepare(
        'DELETE FROM push_subscriptions
          WHERE user_id = :user_id
            AND id NOT IN (
              SELECT id FROM (
                SELECT id FROM push_subscriptions
                 WHERE user_id = :user_id_inner
                 ORDER BY updated_at DESC, id DESC
                 LIMIT ' . PUSH_MAX_SUBSCRIPTIONS_PER_USER . '
              ) AS recent
            )'
    );
    $prune->execute([':user_id' => $userId, ':user_id_inner' => $userId]);

    return true;
}

function push_unsubscribe(?int $userId, string $endpoint): void
{
    $endpoint = trim($endpoint);
    if ($endpoint === '') {
        return;
    }
    push_ensure_schema();
    $hash = hash('sha256', $endpoint);
    if ($userId === null) {
        $stmt = db()->prepare('DELETE FROM push_subscriptions WHERE endpoint_hash = ?');
        $stmt->execute([$hash]);
        return;
    }
    $stmt = db()->prepare('DELETE FROM push_subscriptions WHERE user_id = ? AND endpoint_hash = ?');
    $stmt->execute([$userId, $hash]);
}

function push_subscriptions_for_user(int $userId): array
{
    $stmt = db()->prepare('SELECT * FROM push_subscriptions WHERE user_id = ? ORDER BY updated_at DESC');
    $stmt->execute([$userId]);

    return $stmt->fetchAll();
}

function push_delete_subscription(int $id): void
{
    $stmt = db()->prepare('DELETE FROM push_subscriptions WHERE id = ?');
    $stmt->execute([$id]);
}

// --- Invio HTTP -------------------------------------------------------------

/**
 * @return string 'sent' | 'gone' | 'failed'
 */
function push_deliver(array $subscription, string $jsonPayload): string
{
    if (!function_exists('curl_init')) {
        return 'failed';
    }
    $endpoint = (string) ($subscription['endpoint'] ?? '');
    if (!push_valid_endpoint($endpoint)) {
        return 'failed';
    }
    $body = push_encrypt_payload($subscription, $jsonPayload);
    if ($body === null) {
        return 'failed';
    }
    $auth = push_vapid_header($endpoint);
    if ($auth === null) {
        return 'failed';
    }

    $ch = curl_init($endpoint);
    if ($ch === false) {
        return 'failed';
    }
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $body,
        CURLOPT_HTTPHEADER => [
            'Authorization: ' . $auth,
            'Content-Encoding: aes128gcm',
            'Content-Type: application/octet-stream',
            'TTL: ' . PUSH_TTL_S,
            'Urgency: high',
            'Expect:',
        ],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 5,
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_USERAGENT => 'Pigeon-Push/1.0',
    ]);
    curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);

    if (in_array($status, [200, 201, 202, 204], true)) {
        return 'sent';
    }
    if (in_array($status, [404, 410], true)) {
        return 'gone';
    }

    return 'failed';
}

function push_record_attempt(array $subscription, string $result): void
{
    $id = (int) ($subscription['id'] ?? 0);
    if ($id <= 0) {
        return;
    }
    if ($result === 'gone') {
        push_delete_subscription($id);
        return;
    }
    if ($result === 'sent') {
        $stmt = db()->prepare(
            'UPDATE push_subscriptions
                SET last_success_at = ?, failure_count = 0
              WHERE id = ?'
        );
        $stmt->execute([now_utc(), $id]);
        return;
    }

    $failures = (int) ($subscription['failure_count'] ?? 0) + 1;
    if ($failures >= PUSH_MAX_FAILURES) {
        push_delete_subscription($id);
        return;
    }
    $stmt = db()->prepare('UPDATE push_subscriptions SET failure_count = ? WHERE id = ?');
    $stmt->execute([$failures, $id]);
}

/**
 * Invia una notifica a tutte le sottoscrizioni di un utente.
 * $payloadForLocale riceve 'it' o 'en' e restituisce l'array del payload.
 */
function push_send_to_user(int $userId, callable $payloadForLocale): int
{
    if ($userId <= 0) {
        return 0;
    }
    push_ensure_schema();
    $subscriptions = push_subscriptions_for_user($userId);
    if ($subscriptions === []) {
        return 0;
    }

    $sent = 0;
    foreach ($subscriptions as $subscription) {
        $locale = (string) ($subscription['locale'] ?? DEFAULT_LOCALE);
        if (!is_supported_locale($locale)) {
            $locale = DEFAULT_LOCALE;
        }
        $payload = $payloadForLocale($locale);
        if (!is_array($payload) || $payload === []) {
            continue;
        }
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($json) || strlen($json) > 3800) {
            continue;
        }
        $result = push_deliver($subscription, $json);
        push_record_attempt($subscription, $result);
        if ($result === 'sent') {
            $sent++;
        }
    }

    return $sent;
}

function push_text_preview(string $text, int $limit = PUSH_TEXT_LIMIT): string
{
    $text = trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
    if (function_exists('mb_substr')) {
        return mb_strlen($text, 'UTF-8') > $limit
            ? mb_substr($text, 0, $limit - 1, 'UTF-8') . '…'
            : $text;
    }

    return strlen($text) > $limit ? substr($text, 0, $limit - 1) . '…' : $text;
}

// --- Eventi applicativi -----------------------------------------------------

function push_notify_new_message(
    int $chatId,
    int $senderId,
    string $senderName,
    string $content,
    ?string $sticker,
    bool $isPending
): void {
    $chat = find_chat_by_id($chatId);
    if ($chat === null) {
        return;
    }
    $recipientId = (int) $chat['user_a_id'] === $senderId
        ? (int) $chat['user_b_id']
        : (int) $chat['user_a_id'];
    if ($recipientId === $senderId || is_blocked_between($senderId, $recipientId)) {
        return;
    }
    $recipient = find_user_by_id($recipientId);
    if ($recipient === null || (int) ($recipient['notify_messages'] ?? 0) !== 1) {
        return;
    }

    $urlPath = url('chat.php?with=' . rawurlencode($senderName));
    // Stesso tag delle notifiche mostrate dal polling: se entrambi sono
    // attivi la notifica viene sostituita invece di duplicarsi.
    $tag = ($isPending ? 'pigeon-request-' : 'pigeon-chat-') . $senderName;
    $preview = push_text_preview($content);
    $sticker = $sticker !== null && $sticker !== '' ? $sticker : null;

    push_send_to_user($recipientId, static function (string $locale) use (
        $senderName,
        $preview,
        $sticker,
        $urlPath,
        $tag,
        $isPending
    ): array {
        if ($sticker !== null) {
            $label = t_locale($locale, 'sticker.' . $sticker);
            if ($label === 'sticker.' . $sticker) {
                $label = $sticker;
            }
            $body = t_locale($locale, 'push.sticker', ['name' => $label]);
        } elseif ($preview !== '') {
            $body = $preview;
        } else {
            $body = t_locale($locale, 'push.empty_message');
        }

        return [
            'title' => $senderName,
            'body' => $body,
            'tag' => $tag,
            'url' => $urlPath,
            'type' => $isPending ? 'request' : 'message',
        ];
    });
}

/**
 * Notifica il verso del piccione. Con $excludeUserId = 0 notifica entrambi
 * i partecipanti (usato dal cron quando nessuno sta facendo polling).
 */
function push_notify_pigeon_coo(int $chatId, int $excludeUserId = 0): int
{
    $chat = find_chat_by_id($chatId);
    if ($chat === null || (string) $chat['status'] !== 'accepted') {
        return 0;
    }
    $userAId = (int) $chat['user_a_id'];
    $userBId = (int) $chat['user_b_id'];
    if (is_blocked_between($userAId, $userBId)) {
        return 0;
    }

    $stmt = db()->prepare(
        'SELECT content FROM messages
          WHERE chat_id = ? AND user_id IS NULL AND deleted_at IS NULL
          ORDER BY id DESC LIMIT 1'
    );
    $stmt->execute([$chatId]);
    $content = (string) ($stmt->fetchColumn() ?: '');
    if ($content === '') {
        return 0;
    }
    $pigeon = get_pigeon($chatId);
    $pigeonName = $pigeon !== null && $pigeon['name'] !== null ? (string) $pigeon['name'] : '';
    $preview = push_text_preview($content);
    $delivered = 0;

    foreach ([$userAId, $userBId] as $recipientId) {
        if ($recipientId === $excludeUserId) {
            continue;
        }
        $partnerId = $recipientId === $userAId ? $userBId : $userAId;
        $recipient = find_user_by_id($recipientId);
        $partner = find_user_by_id($partnerId);
        if ($recipient === null || $partner === null
            || (int) ($recipient['notify_pigeon'] ?? 0) !== 1) {
            continue;
        }
        $partnerName = (string) $partner['username'];
        $urlPath = url('chat.php?with=' . rawurlencode($partnerName));
        $tag = 'pigeon-chat-' . $partnerName;

        $delivered += push_send_to_user($recipientId, static function (string $locale) use (
            $pigeonName,
            $preview,
            $urlPath,
            $tag
        ): array {
            return [
                'title' => $pigeonName !== '' ? $pigeonName : t_locale($locale, 'js.pigeon_default'),
                'body' => $preview,
                'tag' => $tag,
                'url' => $urlPath,
                'type' => 'pigeon',
            ];
        });
    }

    return $delivered;
}

function push_notify_hungry_pigeon(int $chatId, array $pigeon, int $nowTs): int
{
    if ((string) ($pigeon['status'] ?? '') !== 'active'
        || current_hunger($pigeon, $nowTs) < PUSH_HUNGER_THRESHOLD) {
        return 0;
    }
    $chat = find_chat_by_id($chatId);
    if ($chat === null || (string) $chat['status'] !== 'accepted') {
        return 0;
    }
    $userA = (int) $chat['user_a_id'];
    $userB = (int) $chat['user_b_id'];
    if (is_blocked_between($userA, $userB)) {
        return 0;
    }

    $pigeonName = $pigeon['name'] !== null && $pigeon['name'] !== '' ? (string) $pigeon['name'] : '';
    $delivered = 0;
    foreach ([[$userA, $userB], [$userB, $userA]] as [$userId, $partnerId]) {
        $user = find_user_by_id($userId);
        $partner = find_user_by_id($partnerId);
        if ($user === null || $partner === null || (int) ($user['notify_pigeon'] ?? 0) !== 1) {
            continue;
        }
        $urlPath = url('nido.php?with=' . rawurlencode((string) $partner['username']));
        $tag = 'pigeon-hungry-' . $chatId;
        $delivered += push_send_to_user($userId, static function (string $locale) use (
            $pigeonName,
            $urlPath,
            $tag
        ): array {
            $name = $pigeonName !== '' ? $pigeonName : t_locale($locale, 'js.pigeon_default');
            return [
                'title' => $name,
                'body' => t_locale($locale, 'push.hungry_body', ['name' => $name]),
                'tag' => $tag,
                'url' => $urlPath,
                'type' => 'hunger',
            ];
        });
    }

    return $delivered;
}

/**
 * Fa tubare i piccioni attivi nelle chat non bloccate e invia le push del
 * verso a tutti i partecipanti. Pensata per il cron insieme ai promemoria.
 */
function push_run_pigeon_coos(?int $now = null): int
{
    $now = $now ?? time();

    $stmt = db()->query(
        "SELECT p.*
           FROM pigeons p
           JOIN chats c ON c.id = p.chat_id
          WHERE p.status = 'active'
            AND c.status = 'accepted'"
    );
    $sent = 0;
    foreach ($stmt->fetchAll() as $pigeon) {
        $chatId = (int) $pigeon['chat_id'];
        $chat = find_chat_by_id($chatId);
        if ($chat === null
            || is_blocked_between((int) $chat['user_a_id'], (int) $chat['user_b_id'])) {
            continue;
        }
        if (maybe_pigeon_speak($chatId, $now, $pigeon)) {
            $sent += push_notify_pigeon_coo($chatId, 0);
        }
    }

    return $sent;
}

function push_send_test(int $userId): int
{
    $urlPath = url('index.php');

    return push_send_to_user($userId, static function (string $locale) use ($urlPath): array {
        return [
            'title' => t_locale($locale, 'push.test_title'),
            'body' => t_locale($locale, 'push.test_body'),
            'tag' => 'pigeon-test',
            'url' => $urlPath,
            'type' => 'test',
        ];
    });
}

/**
 * Controlla i piccioni affamati e invia un promemoria con cooldown.
 * Pensata per un cron ogni 15-30 minuti (cron/pigeon-reminders.php).
 */
function push_run_hunger_reminders(?int $now = null): int
{
    $now = $now ?? time();
    push_ensure_schema();

    $stmt = db()->query(
        "SELECT p.*
           FROM pigeons p
           JOIN chats c ON c.id = p.chat_id
          WHERE p.status = 'active'
            AND c.status = 'accepted'"
    );
    $pigeons = $stmt->fetchAll();
    if ($pigeons === []) {
        return 0;
    }

    $remindersStmt = db()->query('SELECT chat_id, last_sent_at FROM push_hunger_reminders');
    $lastReminders = [];
    foreach ($remindersStmt->fetchAll() as $row) {
        $lastReminders[(int) $row['chat_id']] = (string) $row['last_sent_at'];
    }

    $sent = 0;
    $upsert = db()->prepare(
        'INSERT INTO push_hunger_reminders (chat_id, last_sent_at)
         VALUES (?, ?)
         ON DUPLICATE KEY UPDATE last_sent_at = VALUES(last_sent_at)'
    );
    foreach ($pigeons as $pigeon) {
        $chatId = (int) $pigeon['chat_id'];
        if (current_hunger($pigeon, $now) < PUSH_HUNGER_THRESHOLD) {
            continue;
        }
        if (isset($lastReminders[$chatId])) {
            $last = strtotime($lastReminders[$chatId] . ' UTC');
            if ($last !== false && $now - $last < PUSH_HUNGER_COOLDOWN_S) {
                continue;
            }
        }
        $delivered = push_notify_hungry_pigeon($chatId, $pigeon, $now);
        if ($delivered > 0) {
            $upsert->execute([$chatId, gmdate('Y-m-d H:i:s', $now)]);
            $sent += $delivered;
        }
    }

    return $sent;
}
