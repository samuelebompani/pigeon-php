<?php
declare(strict_types=1);

/**
 * Hardening e secondo fattore.
 *
 * Qui vivono header di sicurezza, timeout di sessione, rate limit degli eventi
 * sensibili e il flusso TOTP (RFC 6238) con codici di recupero.
 */

require_once __DIR__ . '/totp.php';
require_once __DIR__ . '/i18n.php';

const SESSION_IDLE_S = 2592000;         // 30 giorni di inattività
const SESSION_ABSOLUTE_S = 15552000;    // 180 giorni dall'accesso
const SESSION_REGENERATE_S = 86400;     // rotazione dell'ID ogni 24 ore
const SESSION_COOKIE_REFRESH_S = 3600;  // rinnovo della scadenza del cookie ogni ora
const REGISTER_MAX_PER_HOUR = 5;        // per IP
const SECURITY_EVENT_RETENTION_S = 604800; // 7 giorni
const TOTP_MAX_FAILS = 5;
const TOTP_FAIL_WINDOW_S = 900;         // 15 minuti
const REAUTH_MAX_FAILS = 5;             // verifiche password/codice dal profilo
const REAUTH_FAIL_WINDOW_S = 900;       // 15 minuti
const TOTP_PENDING_S = 300;              // 5 minuti per completare il 2FA
const TOTP_SETUP_S = 600;                // 10 minuti per confermare la configurazione
const TRUSTED_DEVICE_DAYS = 30;          // durata del cookie "ricordami"
const TRUSTED_DEVICE_MAX_PER_USER = 10;  // token attivi per utente
const TRUSTED_DEVICE_COOKIE = 'pigeon_trusted';
const REMEMBER_COOKIE = 'pigeon_remember';
const REMEMBER_DAYS = 30;                // sessione ricordata: 30 giorni di inattività
const REMEMBER_ABSOLUTE_DAYS = 180;      // durata massima di un token ricordato
const REMEMBER_MAX_PER_USER = 10;        // token ricordati per utente

function is_api_request(): bool
{
    return str_contains($_SERVER['SCRIPT_NAME'] ?? '', '/api/');
}

/**
 * Directory dedicata per i file di sessione: evita che altri script sullo
 * stesso hosting, con un gc_maxlifetime più corto, cancellino le sessioni
 * persistenti di Pigeon. Se non è utilizzabile resta quella di sistema.
 */
function pigeon_session_save_path(): ?string
{
    $base = sys_get_temp_dir();
    if ($base === '' || !is_dir($base) || !is_writable($base)) {
        return null;
    }

    $dir = rtrim($base, '/\\') . DIRECTORY_SEPARATOR
        . 'pigeon-sessions-' . substr(hash('sha256', PIGEON_ROOT), 0, 12);
    if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
        return null;
    }
    if (!is_writable($dir)) {
        return null;
    }

    return $dir;
}

function session_cookie_path(): string
{
    return BASE_URL === '' ? '/' : rtrim(BASE_URL, '/') . '/';
}

/**
 * Parametri del cookie di sessione: persistente (30 giorni, rinnovati
 * sull'attività) così chiudere browser o PWA non costringe a rifare il login.
 */
function session_cookie_options(): array
{
    return [
        'lifetime' => SESSION_IDLE_S,
        'path' => session_cookie_path(),
        'domain' => '',
        'secure' => trusted_device_is_https(),
        'httponly' => true,
        'samesite' => 'Lax',
    ];
}

function refresh_session_cookie(): void
{
    if (session_status() !== PHP_SESSION_ACTIVE || session_id() === '' || headers_sent()) {
        return;
    }

    $options = session_cookie_options();
    setcookie(session_name(), session_id(), [
        'expires' => time() + (int) $options['lifetime'],
        'path' => $options['path'],
        'domain' => $options['domain'],
        'secure' => $options['secure'],
        'httponly' => $options['httponly'],
        'samesite' => $options['samesite'],
    ]);
}

function security_headers(bool $https): void
{
    header_remove('X-Powered-By');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: same-origin');
    header('X-Frame-Options: DENY');
    header('X-Permitted-Cross-Domain-Policies: none');
    header('Cross-Origin-Opener-Policy: same-origin');
    header('Cross-Origin-Resource-Policy: same-origin');
    header('X-Robots-Tag: noindex, nofollow, noarchive');
    header('Permissions-Policy: geolocation=(), microphone=(), camera=(), payment=(), usb=()');
    header(
        "Content-Security-Policy: default-src 'self'; base-uri 'self'; "
        . "form-action 'self'; frame-ancestors 'none'; object-src 'none'; "
        . "img-src 'self' data:; font-src 'self'; style-src 'self'; "
        . "script-src 'self'; connect-src 'self'"
    );
    // Le pagine contengono dati privati: niente cache del browser né proxy.
    header('Cache-Control: no-store, max-age=0');
    header('Pragma: no-cache');

    if ($https) {
        header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
    }
}

/**
 * Chiude la sessione se è scaduta per inattività o durata massima e ruota
 * periodicamente l'ID di sessione contro il session fixation.
 */
function check_session_security(): void
{
    if (empty($_SESSION['user_id']) && !remember_restore_session()) {
        return;
    }

    $now = time();
    $loginAt = (int) ($_SESSION['login_at'] ?? 0);
    $lastSeen = (int) ($_SESSION['last_seen'] ?? 0);

    $expired = ($loginAt > 0 && $now - $loginAt > SESSION_ABSOLUTE_S)
        || ($lastSeen > 0 && $now - $lastSeen > SESSION_IDLE_S);

    if ($expired) {
        destroy_session();

        if (is_api_request()) {
            json_error(401, t('errors.session_expired_api'));
        }

        redirect('login.php?expired=1');
    }

    $_SESSION['last_seen'] = $now;

    $regenerated = (int) ($_SESSION['last_regenerated'] ?? $loginAt);
    if ($now - $regenerated > SESSION_REGENERATE_S) {
        session_regenerate_id(true);
        $_SESSION['last_regenerated'] = $now;
        refresh_session_cookie();
        $_SESSION['last_cookie_refresh'] = $now;
        remember_extend_current((int) $_SESSION['user_id']);
    } else {
        $cookieRefreshed = (int) ($_SESSION['last_cookie_refresh'] ?? 0);
        if ($now - $cookieRefreshed >= SESSION_COOKIE_REFRESH_S) {
            refresh_session_cookie();
            $_SESSION['last_cookie_refresh'] = $now;
        }
    }
}

// --- Eventi di sicurezza e rate limit ------------------------------------

function record_security_event(string $event, string $ip, string $username = ''): void
{
    // Pulizia opportunistica degli eventi vecchi.
    if (random_int(1, 200) === 1) {
        $stmt = db()->prepare('DELETE FROM security_events WHERE created_at < ?');
        $stmt->execute([gmdate('Y-m-d H:i:s', time() - SECURITY_EVENT_RETENTION_S)]);
    }

    $stmt = db()->prepare(
        'INSERT INTO security_events (event, ip, username, created_at) VALUES (?, ?, ?, ?)'
    );
    $stmt->execute([$event, $ip, username_slice($username), now_utc()]);
}

function security_event_count(string $event, string $ip, string $username, int $window): int
{
    $since = gmdate('Y-m-d H:i:s', time() - $window);
    $stmt = db()->prepare(
        'SELECT COUNT(*) FROM security_events
         WHERE event = :event AND created_at > :since
           AND (ip = :ip OR (username <> \'\' AND username = :username))'
    );
    $stmt->execute([
        ':event' => $event,
        ':since' => $since,
        ':ip' => $ip,
        ':username' => username_slice($username),
    ]);

    return (int) $stmt->fetchColumn();
}

function registration_rate_limited(string $ip): bool
{
    return security_event_count('register', $ip, '', 3600) >= REGISTER_MAX_PER_HOUR;
}

function totp_rate_limited(string $ip, string $username): bool
{
    return security_event_count('totp_fail', $ip, $username, TOTP_FAIL_WINDOW_S) >= TOTP_MAX_FAILS;
}

function reauthentication_rate_limited(string $ip, string $username): bool
{
    return security_event_count('reauth_fail', $ip, $username, REAUTH_FAIL_WINDOW_S) >= REAUTH_MAX_FAILS;
}

function record_reauthentication_failure(string $ip, string $username): void
{
    record_security_event('reauth_fail', $ip, $username);
}

function clear_reauthentication_failures(string $username): void
{
    $stmt = db()->prepare("DELETE FROM security_events WHERE event = 'reauth_fail' AND username = ?");
    $stmt->execute([username_slice($username)]);
}

// --- Flusso di login a due fattori ---------------------------------------

function start_two_factor(array $user): void
{
    session_regenerate_id(true);
    $_SESSION['pending_2fa'] = [
        'user_id' => (int) $user['id'],
        'expires' => time() + TOTP_PENDING_S,
    ];
    $_SESSION['pending_2fa_fails'] = 0;
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    unset($_SESSION['totp_setup']);
}

function pending_two_factor(): ?array
{
    $pending = $_SESSION['pending_2fa'] ?? null;
    if (!is_array($pending) || !isset($pending['user_id'], $pending['expires'])) {
        return null;
    }
    if (time() > (int) $pending['expires']) {
        unset($_SESSION['pending_2fa'], $_SESSION['pending_2fa_fails']);
        return null;
    }

    $user = find_user_by_id((int) $pending['user_id']);
    if ($user === null || (int) $user['totp_enabled'] !== 1 || (string) $user['totp_secret'] === '') {
        unset($_SESSION['pending_2fa'], $_SESSION['pending_2fa_fails']);
        return null;
    }

    return $user;
}

function cancel_two_factor(): void
{
    unset($_SESSION['pending_2fa'], $_SESSION['pending_2fa_fails']);
    session_regenerate_id(true);
}

// --- Dispositivi fidati ("ricordami su questo dispositivo") ---------------

function trusted_device_cookie_path(): string
{
    return session_cookie_path();
}

function trusted_device_is_https(): bool
{
    return (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off')
        || (($_SERVER['SERVER_PORT'] ?? '') === '443');
}

/**
 * Token del cookie corrente, solo se ha il formato atteso. Il valore in
 * chiaro non finisce mai nel database: lì resta solo il suo hash SHA-256.
 */
function trusted_device_token(): ?string
{
    $raw = $_COOKIE[TRUSTED_DEVICE_COOKIE] ?? null;
    if (!is_string($raw) || !preg_match('/^[a-f0-9]{64}$/', $raw)) {
        return null;
    }

    return $raw;
}

function trusted_device_clear_cookie(): void
{
    if (!isset($_COOKIE[TRUSTED_DEVICE_COOKIE])) {
        return;
    }

    unset($_COOKIE[TRUSTED_DEVICE_COOKIE]);
    if (headers_sent()) {
        return;
    }

    setcookie(TRUSTED_DEVICE_COOKIE, '', [
        'expires' => time() - 42000,
        'path' => trusted_device_cookie_path(),
        'secure' => trusted_device_is_https(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

function trusted_device_prune(int $userId): void
{
    $stmt = db()->prepare('DELETE FROM trusted_devices WHERE user_id = ? AND expires_at <= ?');
    $stmt->execute([$userId, now_utc()]);

    $stmt = db()->prepare(
        'SELECT id FROM trusted_devices WHERE user_id = ? ORDER BY created_at ASC, id ASC'
    );
    $stmt->execute([$userId]);
    $ids = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    $excess = count($ids) - (TRUSTED_DEVICE_MAX_PER_USER - 1);

    if ($excess > 0) {
        $oldest = array_slice($ids, 0, $excess);
        $placeholders = implode(',', array_fill(0, count($oldest), '?'));
        $stmt = db()->prepare("DELETE FROM trusted_devices WHERE id IN ($placeholders)");
        $stmt->execute($oldest);
    }
}

/**
 * Crea un nuovo token per il dispositivo, lo salva come hash e lo mette in un
 * cookie HttpOnly. Se il browser aveva già un token, quello vecchio viene
 * sostituito per non accumulare righe a ogni "ricordami".
 */
function trusted_device_remember(int $userId): void
{
    $token = bin2hex(random_bytes(32));
    $expires = time() + TRUSTED_DEVICE_DAYS * 86400;

    $existing = trusted_device_token();
    if ($existing !== null) {
        $stmt = db()->prepare('DELETE FROM trusted_devices WHERE user_id = ? AND token_hash = ?');
        $stmt->execute([$userId, hash('sha256', $existing)]);
    }

    trusted_device_prune($userId);

    $userAgent = substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255);
    $stmt = db()->prepare(
        'INSERT INTO trusted_devices
            (user_id, token_hash, user_agent, ip, created_at, expires_at)
         VALUES (?, ?, ?, ?, ?, ?)'
    );
    $stmt->execute([
        $userId,
        hash('sha256', $token),
        $userAgent,
        client_ip(),
        now_utc(),
        gmdate('Y-m-d H:i:s', $expires),
    ]);

    if (!headers_sent()) {
        setcookie(TRUSTED_DEVICE_COOKIE, $token, [
            'expires' => $expires,
            'path' => trusted_device_cookie_path(),
            'secure' => trusted_device_is_https(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }

    $_COOKIE[TRUSTED_DEVICE_COOKIE] = $token;
}

/**
 * Vero solo se il cookie corrente è valido per questo utente e non è scaduto.
 * Un token sconosciuto o scaduto viene rimosso dal browser.
 */
function trusted_device_matches(int $userId): bool
{
    $token = trusted_device_token();
    if ($token === null) {
        return false;
    }

    $now = now_utc();
    $stmt = db()->prepare(
        'SELECT id, user_id, (expires_at > ?) AS is_valid
         FROM trusted_devices WHERE token_hash = ? LIMIT 1'
    );
    $stmt->execute([$now, hash('sha256', $token)]);
    $row = $stmt->fetch();

    if ($row === false) {
        trusted_device_clear_cookie();
        return false;
    }

    // Il cookie appartiene a un altro account sullo stesso browser: non toccarlo.
    if ((int) $row['user_id'] !== $userId) {
        return false;
    }

    if ((int) $row['is_valid'] !== 1) {
        $stmt = db()->prepare('DELETE FROM trusted_devices WHERE id = ?');
        $stmt->execute([(int) $row['id']]);
        trusted_device_clear_cookie();
        return false;
    }

    $stmt = db()->prepare('UPDATE trusted_devices SET last_used_at = ? WHERE id = ?');
    $stmt->execute([$now, (int) $row['id']]);

    return true;
}

function trusted_device_count(int $userId): int
{
    $stmt = db()->prepare('DELETE FROM trusted_devices WHERE user_id = ? AND expires_at <= ?');
    $stmt->execute([$userId, now_utc()]);

    $stmt = db()->prepare('SELECT COUNT(*) FROM trusted_devices WHERE user_id = ?');
    $stmt->execute([$userId]);

    return (int) $stmt->fetchColumn();
}

function trusted_device_label(string $userAgent): string
{
    $ua = strtolower(trim($userAgent));
    if ($ua === '') {
        return t('profile.device_unknown');
    }

    if (str_contains($ua, 'edg/')) {
        $browser = 'Edge';
    } elseif (str_contains($ua, 'opr/') || str_contains($ua, 'opera')) {
        $browser = 'Opera';
    } elseif (str_contains($ua, 'firefox/') || str_contains($ua, 'fxios')) {
        $browser = 'Firefox';
    } elseif (str_contains($ua, 'chrome/') || str_contains($ua, 'crios')) {
        $browser = 'Chrome';
    } elseif (str_contains($ua, 'safari/')) {
        $browser = 'Safari';
    } else {
        $browser = t('profile.device_browser');
    }

    if (str_contains($ua, 'android')) {
        $os = 'Android';
    } elseif (str_contains($ua, 'iphone') || str_contains($ua, 'ipad') || str_contains($ua, 'ipod')) {
        $os = 'iOS';
    } elseif (str_contains($ua, 'windows')) {
        $os = 'Windows';
    } elseif (str_contains($ua, 'mac os x') || str_contains($ua, 'macintosh')) {
        $os = 'macOS';
    } elseif (str_contains($ua, 'linux')) {
        $os = 'Linux';
    } else {
        $os = '';
    }

    return $os !== '' ? $browser . ' · ' . $os : $browser;
}

function list_trusted_devices(int $userId): array
{
    $cleanup = db()->prepare('DELETE FROM trusted_devices WHERE user_id = ? AND expires_at <= ?');
    $cleanup->execute([$userId, now_utc()]);

    $currentToken = trusted_device_token();
    $currentHash = $currentToken !== null ? hash('sha256', $currentToken) : '';

    $stmt = db()->prepare(
        'SELECT id, user_agent, ip, created_at, last_used_at, expires_at, token_hash
           FROM trusted_devices
          WHERE user_id = ?
          ORDER BY COALESCE(last_used_at, created_at) DESC, id DESC'
    );
    $stmt->execute([$userId]);

    return array_map(static function (array $row) use ($currentHash): array {
        return [
            'id' => (int) $row['id'],
            'label' => trusted_device_label((string) $row['user_agent']),
            'ip' => (string) $row['ip'],
            'created_at' => (string) $row['created_at'],
            'last_used_at' => $row['last_used_at'] !== null ? (string) $row['last_used_at'] : null,
            'expires_at' => (string) $row['expires_at'],
            'is_current' => $currentHash !== '' && hash_equals((string) $row['token_hash'], $currentHash),
        ];
    }, $stmt->fetchAll());
}

function trusted_device_revoke(int $userId, int $deviceId): bool
{
    $stmt = db()->prepare('SELECT token_hash FROM trusted_devices WHERE id = ? AND user_id = ? LIMIT 1');
    $stmt->execute([$deviceId, $userId]);
    $tokenHash = $stmt->fetchColumn();
    if ($tokenHash === false) {
        return false;
    }

    $currentToken = trusted_device_token();
    $isCurrent = $currentToken !== null
        && hash_equals((string) $tokenHash, hash('sha256', $currentToken));

    $delete = db()->prepare('DELETE FROM trusted_devices WHERE id = ? AND user_id = ?');
    $delete->execute([$deviceId, $userId]);

    if ($isCurrent) {
        trusted_device_clear_cookie();
    }

    return true;
}

function trusted_device_forget_all(int $userId): void
{
    $stmt = db()->prepare('DELETE FROM trusted_devices WHERE user_id = ?');
    $stmt->execute([$userId]);
    trusted_device_clear_cookie();
}

// --- Accesso persistente ("ricordami") -----------------------------------

function remember_token(): ?string
{
    $raw = $_COOKIE[REMEMBER_COOKIE] ?? null;
    if (!is_string($raw) || preg_match('/^[a-f0-9]{64}$/', $raw) !== 1) {
        return null;
    }

    return $raw;
}

function remember_cookie_clear(): void
{
    if (!isset($_COOKIE[REMEMBER_COOKIE])) {
        return;
    }

    unset($_COOKIE[REMEMBER_COOKIE]);
    if (headers_sent()) {
        return;
    }

    setcookie(REMEMBER_COOKIE, '', [
        'expires' => time() - 42000,
        'path' => session_cookie_path(),
        'domain' => '',
        'secure' => trusted_device_is_https(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

function remember_cookie_set(string $token, int $expires): void
{
    if (headers_sent()) {
        return;
    }

    setcookie(REMEMBER_COOKIE, $token, [
        'expires' => $expires,
        'path' => session_cookie_path(),
        'domain' => '',
        'secure' => trusted_device_is_https(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    $_COOKIE[REMEMBER_COOKIE] = $token;
}

function remember_expiry_for(int $now, int $createdAt): int
{
    return min(
        $now + REMEMBER_DAYS * 86400,
        $createdAt + REMEMBER_ABSOLUTE_DAYS * 86400
    );
}

function remember_table_ensure(): void
{
    static $done = false;
    if ($done) {
        return;
    }

    $pdo = db();
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS remember_tokens (
           id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
           user_id INT UNSIGNED NOT NULL,
           token_hash CHAR(64) NOT NULL,
           session_epoch INT UNSIGNED NOT NULL DEFAULT 0,
           user_agent VARCHAR(255) NOT NULL DEFAULT '',
           ip VARCHAR(45) NOT NULL DEFAULT '',
           created_at DATETIME NOT NULL,
           last_used_at DATETIME NOT NULL,
           expires_at DATETIME NOT NULL,
           UNIQUE KEY uniq_remember_token (token_hash),
           KEY idx_remember_user (user_id, expires_at),
           CONSTRAINT fk_remember_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
         ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    $done = true;
}

function remember_prune(int $userId): void
{
    $pdo = db();
    $stmt = $pdo->prepare('DELETE FROM remember_tokens WHERE user_id = ? AND expires_at <= ?');
    $stmt->execute([$userId, now_utc()]);

    $stmt = $pdo->prepare(
        'SELECT id FROM remember_tokens WHERE user_id = ? ORDER BY last_used_at ASC, id ASC'
    );
    $stmt->execute([$userId]);
    $ids = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    $excess = count($ids) - (REMEMBER_MAX_PER_USER - 1);

    if ($excess > 0) {
        $oldest = array_slice($ids, 0, $excess);
        $placeholders = implode(',', array_fill(0, count($oldest), '?'));
        $stmt = $pdo->prepare("DELETE FROM remember_tokens WHERE id IN ($placeholders)");
        $stmt->execute($oldest);
    }
}

/**
 * Crea un nuovo token di accesso persistente per il browser corrente e lo
 * mette in un cookie HttpOnly. Nel database resta solo l'hash SHA-256.
 */
function remember_issue(int $userId): void
{
    remember_table_ensure();
    $pdo = db();
    $now = time();
    $token = bin2hex(random_bytes(32));
    $expires = remember_expiry_for($now, $now);

    $existing = remember_token();
    if ($existing !== null) {
        $stmt = $pdo->prepare('DELETE FROM remember_tokens WHERE token_hash = ?');
        $stmt->execute([hash('sha256', $existing)]);
    }

    remember_prune($userId);

    $nowSql = now_utc();
    $stmt = $pdo->prepare(
        'INSERT INTO remember_tokens
            (user_id, token_hash, session_epoch, user_agent, ip, created_at, last_used_at, expires_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $stmt->execute([
        $userId,
        hash('sha256', $token),
        session_epoch_for_user($userId),
        substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255),
        client_ip(),
        $nowSql,
        $nowSql,
        gmdate('Y-m-d H:i:s', $expires),
    ]);

    remember_cookie_set($token, $expires);
}

/**
 * Revoca il token persistente del browser corrente (usato dal logout).
 */
function remember_forget_current(): void
{
    $token = remember_token();
    if ($token !== null) {
        try {
            remember_table_ensure();
            $stmt = db()->prepare('DELETE FROM remember_tokens WHERE token_hash = ?');
            $stmt->execute([hash('sha256', $token)]);
        } catch (Throwable $e) {
            error_log('[pigeon] remember forget: ' . $e->getMessage());
        }
    }

    remember_cookie_clear();
}

/**
 * Allunga la scadenza del token persistente corrente (e del cookie) finché
 * l'utente usa l'app, fino al limite assoluto del token.
 */
function remember_extend_current(int $userId): void
{
    $token = remember_token();
    if ($token === null) {
        try {
            remember_issue($userId);
        } catch (Throwable $e) {
            error_log('[pigeon] remember issue: ' . $e->getMessage());
        }
        return;
    }

    try {
        remember_table_ensure();
        $stmt = db()->prepare(
            'SELECT id, created_at FROM remember_tokens
              WHERE token_hash = ? AND user_id = ? LIMIT 1'
        );
        $stmt->execute([hash('sha256', $token), $userId]);
        $row = $stmt->fetch();

        if ($row === false) {
            remember_cookie_clear();
            remember_issue($userId);
            return;
        }

        $now = time();
        $expires = remember_expiry_for($now, utc_ts((string) $row['created_at']));
        if ($expires <= $now) {
            $stmt = db()->prepare('DELETE FROM remember_tokens WHERE id = ?');
            $stmt->execute([(int) $row['id']]);
            remember_cookie_clear();
            return;
        }

        $stmt = db()->prepare(
            'UPDATE remember_tokens SET last_used_at = ?, expires_at = ? WHERE id = ?'
        );
        $stmt->execute([now_utc(), gmdate('Y-m-d H:i:s', $expires), (int) $row['id']]);
        remember_cookie_set($token, $expires);
    } catch (Throwable $e) {
        error_log('[pigeon] remember extend: ' . $e->getMessage());
    }
}

/**
 * Ripristina la sessione dal cookie persistente quando il file di sessione
 * non c'è più (chiusura app, pulizia sessione dell'hosting). Il token viene
 * ruotato a ogni ripristino.
 */
function remember_restore_session(): bool
{
    $token = remember_token();
    if ($token === null) {
        return false;
    }

    try {
        remember_table_ensure();
        $stmt = db()->prepare(
            'SELECT rt.user_id, rt.session_epoch, rt.created_at, rt.expires_at,
                    u.session_epoch AS user_epoch
               FROM remember_tokens rt
               JOIN users u ON u.id = rt.user_id
              WHERE rt.token_hash = ? LIMIT 1'
        );
        $stmt->execute([hash('sha256', $token)]);
        $row = $stmt->fetch();
    } catch (Throwable $e) {
        error_log('[pigeon] remember restore: ' . $e->getMessage());
        return false;
    }

    if ($row === false) {
        remember_cookie_clear();
        return false;
    }

    $now = time();
    $valid = utc_ts((string) $row['expires_at']) > $now
        && utc_ts((string) $row['created_at']) > $now - REMEMBER_ABSOLUTE_DAYS * 86400
        && (int) $row['session_epoch'] === (int) $row['user_epoch'];

    if (!$valid) {
        try {
            $stmt = db()->prepare('DELETE FROM remember_tokens WHERE token_hash = ?');
            $stmt->execute([hash('sha256', $token)]);
        } catch (Throwable $e) {
            error_log('[pigeon] remember delete: ' . $e->getMessage());
        }
        remember_cookie_clear();
        return false;
    }

    login_session((int) $row['user_id']);

    return true;
}

/**
 * Accetta un codice TOTP corrente (non riutilizzabile) oppure un codice di
 * recupero monouso. Su successo apre la sessione autenticata.
 */
function complete_two_factor(string $code): bool
{
    $user = pending_two_factor();
    if ($user === null) {
        return false;
    }

    $userId = (int) $user['id'];
    $step = totp_verify((string) $user['totp_secret'], $code, time());

    if ($step !== null && $step > (int) ($user['totp_last_used'] ?? 0)) {
        $stmt = db()->prepare('UPDATE users SET totp_last_used = ? WHERE id = ?');
        $stmt->execute([$step, $userId]);
        login_session($userId);
        return true;
    }

    if (redeem_recovery_code($userId, $code)) {
        login_session($userId);
        return true;
    }

    record_security_event('totp_fail', client_ip(), (string) $user['username']);
    $_SESSION['pending_2fa_fails'] = (int) ($_SESSION['pending_2fa_fails'] ?? 0) + 1;

    if ($_SESSION['pending_2fa_fails'] >= TOTP_MAX_FAILS) {
        unset($_SESSION['pending_2fa'], $_SESSION['pending_2fa_fails']);
    }

    return false;
}

// --- Configurazione del 2FA ----------------------------------------------

function totp_setup_start(int $userId, string $account): array
{
    $secret = totp_generate_secret();
    $_SESSION['totp_setup'] = [
        'user_id' => $userId,
        'secret' => $secret,
        'expires' => time() + TOTP_SETUP_S,
    ];

    return ['secret' => $secret, 'uri' => totp_uri($secret, $account)];
}

function totp_setup_current(int $userId): ?array
{
    $setup = $_SESSION['totp_setup'] ?? null;
    if (!is_array($setup) || (int) ($setup['user_id'] ?? 0) !== $userId) {
        return null;
    }
    if (time() > (int) ($setup['expires'] ?? 0)) {
        unset($_SESSION['totp_setup']);
        return null;
    }

    return $setup;
}

/**
 * Conferma la configurazione, attiva il 2FA e restituisce i codici di recupero
 * in chiaro: vanno mostrati una sola volta e mai salvati così sul server.
 */
function totp_setup_confirm(int $userId, string $code): array
{
    $setup = totp_setup_current($userId);
    if ($setup === null) {
        throw new InvalidArgumentException(t('security.totp_setup_expired'));
    }

    $step = totp_verify((string) $setup['secret'], $code, time());
    if ($step === null) {
        throw new InvalidArgumentException(t('security.totp_invalid_code'));
    }

    $stmt = db()->prepare(
        'UPDATE users SET totp_secret = ?, totp_enabled = 1, totp_last_used = ? WHERE id = ?'
    );
    // Il codice usato per la conferma resta valido fino alla fine della finestra,
    // così l'utente può fare subito il primo login senza attendere 30 secondi.
    $stmt->execute([(string) $setup['secret'], max(0, $step - 1), $userId]);

    // Il cambio di configurazione 2FA invalida le altre sessioni attive.
    bump_session_epoch($userId);

    $codes = recovery_codes_generate();
    recovery_codes_store($userId, $codes);

    unset($_SESSION['totp_setup']);
    $_SESSION['totp_new_codes'] = $codes;

    return $codes;
}

function take_totp_new_codes(): array
{
    $codes = $_SESSION['totp_new_codes'] ?? [];
    unset($_SESSION['totp_new_codes']);

    return is_array($codes) ? $codes : [];
}

function totp_disable(int $userId, string $password, string $code): void
{
    $user = find_user_by_id($userId);
    if ($user === null) {
        throw new InvalidArgumentException(t('auth.password_wrong'));
    }

    $username = (string) $user['username'];
    $ip = client_ip();
    if (reauthentication_rate_limited($ip, $username)) {
        throw new InvalidArgumentException(t('auth.too_many_attempts'));
    }

    if (!password_verify($password, (string) $user['password_hash'])) {
        record_reauthentication_failure($ip, $username);
        throw new InvalidArgumentException(t('auth.password_wrong'));
    }

    $step = totp_verify((string) ($user['totp_secret'] ?? ''), trim($code), time());
    $validCode = $step !== null && $step > (int) ($user['totp_last_used'] ?? 0);
    if (!$validCode && !redeem_recovery_code($userId, $code)) {
        record_reauthentication_failure($ip, $username);
        throw new InvalidArgumentException(t('security.totp_disable_bad_code'));
    }

    clear_reauthentication_failures($username);

    $stmt = db()->prepare(
        'UPDATE users SET totp_secret = NULL, totp_enabled = 0, totp_last_used = NULL WHERE id = ?'
    );
    $stmt->execute([$userId]);

    // Il cambio di configurazione 2FA invalida le altre sessioni attive.
    bump_session_epoch($userId);

    $stmt = db()->prepare('DELETE FROM recovery_codes WHERE user_id = ?');
    $stmt->execute([$userId]);

    // Senza 2FA i dispositivi fidati non hanno più senso.
    trusted_device_forget_all($userId);

    unset($_SESSION['totp_setup'], $_SESSION['totp_new_codes']);
}

// --- Codici di recupero ---------------------------------------------------

function recovery_codes_store(int $userId, array $codes): void
{
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare('DELETE FROM recovery_codes WHERE user_id = ?');
        $stmt->execute([$userId]);

        $stmt = $pdo->prepare(
            'INSERT INTO recovery_codes (user_id, code_hash, created_at) VALUES (?, ?, ?)'
        );
        $now = now_utc();
        foreach ($codes as $code) {
            $normalized = recovery_code_normalize($code);
            $stmt->execute([$userId, hash('sha256', $normalized), $now]);
        }

        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

function redeem_recovery_code(int $userId, string $code): bool
{
    $normalized = recovery_code_normalize($code);
    if (strlen($normalized) < 8) {
        return false;
    }

    $hash = hash('sha256', $normalized);
    $stmt = db()->prepare(
        'SELECT id FROM recovery_codes
         WHERE user_id = ? AND code_hash = ? AND used_at IS NULL LIMIT 1'
    );
    $stmt->execute([$userId, $hash]);
    $id = $stmt->fetchColumn();

    if ($id === false) {
        return false;
    }

    $stmt = db()->prepare('UPDATE recovery_codes SET used_at = ? WHERE id = ? AND used_at IS NULL');
    $stmt->execute([now_utc(), (int) $id]);

    return $stmt->rowCount() === 1;
}

function recovery_codes_remaining(int $userId): int
{
    $stmt = db()->prepare(
        'SELECT COUNT(*) FROM recovery_codes WHERE user_id = ? AND used_at IS NULL'
    );
    $stmt->execute([$userId]);

    return (int) $stmt->fetchColumn();
}
