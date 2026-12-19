<?php
declare(strict_types=1);

/**
 * Autenticazione: validazione, login, registrazione, rate limiting.
 * Le funzioni di validazione sono pure e testabili senza database.
 */

require_once __DIR__ . '/i18n.php';

const LOGIN_MAX_ATTEMPTS = 5;            // per IP e per username
const LOGIN_WINDOW_S = 900;              // 15 minuti
const LOGIN_ATTEMPT_RETENTION_S = 86400; // 1 giorno
const PASSWORD_MIN_CHARS = 8;
const PASSWORD_MAX_BYTES = 72;           // limite di bcrypt (compatibile con Argon2)
const USERNAME_PATTERN = '/^[a-zA-Z0-9_]{3,20}$/D';

// Hash di stringhe casuali: servono a uniformare i tempi di risposta quando
// lo username non esiste (evita user enumeration tramite timing). Ogni hash
// usa lo stesso algoritmo e gli stessi costi di preferred_password_options().
const DUMMY_PASSWORD_HASH_ARGON2ID = '$argon2id$v=19$m=65536,t=4,p=2$enp5dFRmZTdiRm4wcVNmTA$N/QiL3+ftQjsTatJAKDm7M2GLvB+EHPQMbORkutKeKs';
const DUMMY_PASSWORD_HASH_BCRYPT = '$2y$12$uG9s6D9zMjoVb8GYOTCur.8wNHGgbdEwDwXJU36dc0KKBT06DfwnO';

function dummy_password_hash(): string
{
    return defined('PASSWORD_ARGON2ID')
        ? DUMMY_PASSWORD_HASH_ARGON2ID
        : DUMMY_PASSWORD_HASH_BCRYPT;
}

/**
 * Preferisce Argon2id quando disponibile, con fallback a bcrypt.
 * Le opzioni restano conservative per funzionare anche su hosting condiviso.
 */
function preferred_password_algo(): string
{
    return defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT;
}

function preferred_password_options(): array
{
    if (defined('PASSWORD_ARGON2ID')) {
        return ['memory_cost' => 65536, 'time_cost' => 4, 'threads' => 2];
    }

    return ['cost' => 12];
}

function hash_password(string $password): string
{
    return password_hash($password, preferred_password_algo(), preferred_password_options());
}

function password_hash_needs_upgrade(string $hash): bool
{
    if ($hash === ''
        || $hash === DUMMY_PASSWORD_HASH_ARGON2ID
        || $hash === DUMMY_PASSWORD_HASH_BCRYPT) {
        return false;
    }

    return password_needs_rehash($hash, preferred_password_algo(), preferred_password_options());
}

function valid_username(string $username): bool
{
    return preg_match(USERNAME_PATTERN, $username) === 1;
}

function valid_password(string $password): bool
{
    $chars = function_exists('mb_strlen')
        ? mb_strlen($password, 'UTF-8')
        : strlen($password);

    return $chars >= PASSWORD_MIN_CHARS && strlen($password) <= PASSWORD_MAX_BYTES;
}

function find_user_by_username(string $username): ?array
{
    $stmt = db()->prepare(
        'SELECT id, username, password_hash, avatar_emoji, avatar_color,
                notify_messages, notify_pigeon, read_receipts, totp_secret, totp_enabled, totp_last_used,
                created_at
         FROM users WHERE username = ? LIMIT 1'
    );
    $stmt->execute([$username]);
    $row = $stmt->fetch();

    return $row ?: null;
}

function find_user_by_id(int $userId): ?array
{
    $stmt = db()->prepare(
        'SELECT id, username, password_hash, avatar_emoji, avatar_color,
                notify_messages, notify_pigeon, read_receipts, totp_secret, totp_enabled, totp_last_used,
                created_at
         FROM users WHERE id = ? LIMIT 1'
    );
    $stmt->execute([$userId]);
    $row = $stmt->fetch();

    return $row ?: null;
}

function login_rate_limited(string $ip, string $username): bool
{
    // Pulizia opportunistica: circa una richiesta su cento.
    if (random_int(1, 100) === 1) {
        cleanup_login_attempts();
    }

    $since = gmdate('Y-m-d H:i:s', time() - LOGIN_WINDOW_S);
    $stmt = db()->prepare(
        'SELECT
            COALESCE(SUM(ip = :ip), 0) AS ip_count,
            COALESCE(SUM(username = :username), 0) AS user_count
         FROM login_attempts
         WHERE created_at > :since'
    );
    $stmt->execute([
        ':ip' => $ip,
        ':username' => username_slice($username),
        ':since' => $since,
    ]);
    $row = $stmt->fetch();

    return (int) $row['ip_count'] >= LOGIN_MAX_ATTEMPTS
        || (int) $row['user_count'] >= LOGIN_MAX_ATTEMPTS;
}

function record_login_failure(string $ip, string $username): void
{
    $stmt = db()->prepare('INSERT INTO login_attempts (ip, username, created_at) VALUES (?, ?, ?)');
    $stmt->execute([$ip, username_slice($username), now_utc()]);
}

function clear_login_failures(string $username): void
{
    $stmt = db()->prepare('DELETE FROM login_attempts WHERE username = ?');
    $stmt->execute([username_slice($username)]);
}

function cleanup_login_attempts(): void
{
    $stmt = db()->prepare('DELETE FROM login_attempts WHERE created_at < ?');
    $stmt->execute([gmdate('Y-m-d H:i:s', time() - LOGIN_ATTEMPT_RETENTION_S)]);
}

/**
 * Verifica le credenziali e restituisce l'utente, senza aprire la sessione.
 * Il chiamante decide se serve il secondo fattore o se può accedere subito.
 */
function attempt_login(string $username, string $password): ?array
{
    $user = find_user_by_username($username);
    $hash = $user['password_hash'] ?? dummy_password_hash();
    $valid = password_verify($password, $hash);

    if ($user === null || !$valid) {
        return null;
    }

    // Aggiorna silenziosamente gli hash vecchi (bcrypt -> Argon2id).
    if (password_hash_needs_upgrade((string) $user['password_hash'])) {
        $newHash = hash_password($password);
        $stmt = db()->prepare('UPDATE users SET password_hash = ? WHERE id = ?');
        $stmt->execute([$newHash, (int) $user['id']]);
        $user['password_hash'] = $newHash;
    }

    clear_login_failures($username);

    return $user;
}

function register_user(string $username, string $password): int
{
    if (!valid_username($username)) {
        throw new InvalidArgumentException(t('auth.username_invalid'));
    }
    if (!valid_password($password)) {
        throw new InvalidArgumentException(t('auth.password_invalid'));
    }

    try {
        $stmt = db()->prepare(
            'INSERT INTO users (username, password_hash, created_at) VALUES (?, ?, ?)'
        );
        $stmt->execute([$username, hash_password($password), now_utc()]);
    } catch (PDOException $e) {
        if ($e->getCode() === '23000') {
            throw new InvalidArgumentException(t('auth.username_taken'));
        }
        throw $e;
    }

    $id = (int) db()->lastInsertId();
    login_session($id);

    return $id;
}

function session_epoch_for_user(int $userId): int
{
    $stmt = db()->prepare('SELECT session_epoch FROM users WHERE id = ?');
    $stmt->execute([$userId]);

    return (int) $stmt->fetchColumn();
}

/**
 * Incrementa la versione di autenticazione dell'utente: le altre sessioni
 * attive non supereranno più il controllo in current_user() e dovranno
 * rifare il login. La sessione corrente viene allineata al nuovo valore.
 */
function bump_session_epoch(int $userId): void
{
    $stmt = db()->prepare('UPDATE users SET session_epoch = session_epoch + 1 WHERE id = ?');
    $stmt->execute([$userId]);
    $_SESSION['session_epoch'] = session_epoch_for_user($userId);
}

function login_session(int $userId): void
{
    session_regenerate_id(true);
    $now = time();
    $locale = $_SESSION['locale'] ?? null;
    $_SESSION = [
        'user_id' => $userId,
        'csrf_token' => bin2hex(random_bytes(32)),
        'login_at' => $now,
        'last_seen' => $now,
        'last_regenerated' => $now,
        'last_cookie_refresh' => $now,
        'session_epoch' => session_epoch_for_user($userId),
    ];
    if (is_string($locale) && is_supported_locale($locale)) {
        $_SESSION['locale'] = $locale;
    }
    unset($_SESSION['pending_2fa'], $_SESSION['totp_setup'], $_SESSION['totp_new_codes']);

    try {
        remember_issue($userId);
    } catch (Throwable $e) {
        error_log('[pigeon] remember issue: ' . $e->getMessage());
    }
}

/**
 * Svuota la sessione corrente mantenendola attiva, così la pagina di login
 * può riusarla per il token CSRF. Il vecchio ID viene eliminato.
 */
function invalidate_session(): void
{
    $_SESSION = [];

    if (session_status() === PHP_SESSION_ACTIVE && !headers_sent()) {
        session_regenerate_id(true);
    }
}

function destroy_session(): void
{
    remember_forget_current();
    $_SESSION = [];

    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', [
            'expires' => time() - 42000,
            'path' => $params['path'],
            'domain' => $params['domain'],
            'secure' => $params['secure'],
            'httponly' => $params['httponly'],
            'samesite' => $params['samesite'] ?? 'Lax',
        ]);
    }

    session_destroy();
}

function username_slice(string $username): string
{
    return function_exists('mb_substr')
        ? mb_substr($username, 0, 20, 'UTF-8')
        : substr($username, 0, 20);
}

// --- Gestione profilo -----------------------------------------------------

function update_username(int $userId, string $username): void
{
    if (!valid_username($username)) {
        throw new InvalidArgumentException(t('auth.username_invalid'));
    }

    $stmt = db()->prepare('SELECT COUNT(*) FROM users WHERE username = ? AND id <> ?');
    $stmt->execute([$username, $userId]);
    if ((int) $stmt->fetchColumn() > 0) {
        throw new InvalidArgumentException(t('auth.username_taken'));
    }

    $stmt = db()->prepare('UPDATE users SET username = ? WHERE id = ?');
    try {
        $stmt->execute([$username, $userId]);
    } catch (PDOException $e) {
        if ($e->getCode() === '23000') {
            throw new InvalidArgumentException(t('auth.username_taken'));
        }
        throw $e;
    }
}

/**
 * Verifica la password corrente per un'azione sensibile del profilo,
 * applicando il rate limit sui tentativi falliti. Restituisce false se la
 * password non è corretta; lancia se l'utente è temporaneamente bloccato.
 */
function verify_current_password(int $userId, string $password): bool
{
    $stmt = db()->prepare('SELECT username, password_hash FROM users WHERE id = ?');
    $stmt->execute([$userId]);
    $row = $stmt->fetch();
    $username = (string) ($row['username'] ?? '');
    $hash = (string) ($row['password_hash'] ?? '');
    $ip = client_ip();

    if (reauthentication_rate_limited($ip, $username)) {
        throw new InvalidArgumentException(t('auth.too_many_attempts'));
    }

    if ($row === false || $hash === '' || !password_verify($password, $hash)) {
        record_reauthentication_failure($ip, $username);
        return false;
    }

    clear_reauthentication_failures($username);

    return true;
}

function update_password(int $userId, string $current, string $new, string $confirm): void
{
    if (!valid_password($new)) {
        throw new InvalidArgumentException(t('auth.new_password_invalid'));
    }
    if ($new !== $confirm) {
        throw new InvalidArgumentException(t('auth.passwords_mismatch'));
    }

    if (!verify_current_password($userId, $current)) {
        throw new InvalidArgumentException(t('auth.current_password_wrong'));
    }

    $stmt = db()->prepare('UPDATE users SET password_hash = ? WHERE id = ?');
    $stmt->execute([hash_password($new), $userId]);

    // Invalida le altre sessioni attive.
    bump_session_epoch($userId);

    // Un cambio password invalida anche i dispositivi fidati.
    trusted_device_forget_all($userId);

    session_regenerate_id(true);
}

function update_avatar(int $userId, string $emoji, string $color): void
{
    if (!in_array($emoji, avatar_symbols(), true) || !in_array($color, avatar_colors(), true)) {
        throw new InvalidArgumentException(t('auth.avatar_invalid'));
    }

    $stmt = db()->prepare('UPDATE users SET avatar_emoji = ?, avatar_color = ? WHERE id = ?');
    $stmt->execute([$emoji, $color, $userId]);
}

function update_notification_prefs(int $userId, bool $messages, bool $pigeon): void
{
    $stmt = db()->prepare(
        'UPDATE users SET notify_messages = ?, notify_pigeon = ? WHERE id = ?'
    );
    $stmt->execute([$messages ? 1 : 0, $pigeon ? 1 : 0, $userId]);
}

function update_read_receipts(int $userId, bool $enabled): void
{
    $stmt = db()->prepare('UPDATE users SET read_receipts = ? WHERE id = ?');
    $stmt->execute([$enabled ? 1 : 0, $userId]);
}

function delete_account(int $userId, string $password): void
{
    if (!verify_current_password($userId, $password)) {
        throw new InvalidArgumentException(t('auth.password_wrong'));
    }

    // Le righe spariscono anche via ON DELETE CASCADE; il cookie va ripulito.
    trusted_device_forget_all($userId);

    $stmt = db()->prepare('DELETE FROM users WHERE id = ?');
    $stmt->execute([$userId]);
}
