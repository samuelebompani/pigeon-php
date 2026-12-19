<?php
declare(strict_types=1);

/**
 * Pigeon – bootstrap comune.
 * Carica la configurazione, apre la sessione, espone gli helper condivisi
 * e include le librerie dell'applicazione.
 */

if (defined('PIGEON_BOOTSTRAPPED')) {
    return;
}
define('PIGEON_BOOTSTRAPPED', true);

if (PHP_VERSION_ID < 80100) {
    http_response_code(500);
    exit('Pigeon richiede PHP 8.1 o superiore. / Pigeon requires PHP 8.1 or later.');
}

define('PIGEON_ROOT', dirname(__DIR__));

// Tutte le date sono in UTC, sia in PHP sia nella connessione MySQL.
date_default_timezone_set('UTC');

$configFile = PIGEON_ROOT . '/config.php';
if (!is_file($configFile)) {
    http_response_code(500);
    exit('File config.php mancante: copia config.sample.php in config.php e compila i valori. / '
        . 'Missing config.php: copy config.sample.php to config.php and fill in the values.');
}
require $configFile;

if (!defined('BASE_URL')) {
    define('BASE_URL', '');
}
if (!defined('APP_DEBUG')) {
    define('APP_DEBUG', false);
}
if (!defined('DB_PORT')) {
    define('DB_PORT', 3306);
}

ini_set('display_errors', APP_DEBUG ? '1' : '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

// Se l'app vive in una sottocartella (es. BASE_URL='/pigeon') e qualcuno apre
// la cartella senza slash finale, canonicalizza a '/pigeon/': così il cookie
// di sessione (path '/pigeon/') viene inviato anche alla prima richiesta.
if (BASE_URL !== '' && PHP_SAPI !== 'cli') {
    $requestMethod = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    if ($requestMethod === 'GET' || $requestMethod === 'HEAD') {
        $basePath = rtrim(BASE_URL, '/');
        $requestPath = parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
        if (is_string($requestPath) && $requestPath === $basePath) {
            $queryString = (string) ($_SERVER['QUERY_STRING'] ?? '');
            header('Location: ' . $basePath . '/' . ($queryString !== '' ? '?' . $queryString : ''), true, 302);
            exit;
        }
    }
}

// --- Eccezioni applicative ------------------------------------------------
class NotFoundException extends RuntimeException
{
}

class ConflictException extends RuntimeException
{
}

// --- Sessione -------------------------------------------------------------
require_once __DIR__ . '/security.php';
require_once __DIR__ . '/i18n.php';

$https = trusted_device_is_https();

if (PHP_SAPI !== 'cli' && session_status() === PHP_SESSION_NONE) {
    $sessionSavePath = pigeon_session_save_path();
    if ($sessionSavePath !== null) {
        session_save_path($sessionSavePath);
    }
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.use_trans_sid', '0');
    ini_set('session.cookie_httponly', '1');
    // I file di sessione devono sopravvivere a lungo quanto la sessione
    // persistente (altrimenti il gc predefinito di PHP li cancella).
    ini_set('session.gc_maxlifetime', (string) (SESSION_ABSOLUTE_S + 86400));
    ini_set('session.gc_probability', '1');
    ini_set('session.gc_divisor', '100');
    session_name('pigeonsid');
    session_set_cookie_params(session_cookie_options());
    session_start();
}

// --- Multilingua ----------------------------------------------------------
init_locale();

// --- Header di sicurezza --------------------------------------------------
security_headers($https);

// --- Errori non gestiti ---------------------------------------------------
set_exception_handler(static function (Throwable $e): void {
    error_log(sprintf(
        '[pigeon] %s: %s in %s:%d',
        $e::class,
        $e->getMessage(),
        $e->getFile(),
        $e->getLine()
    ));

    if (headers_sent()) {
        return;
    }

    http_response_code(500);
    $isApi = str_contains($_SERVER['SCRIPT_NAME'] ?? '', '/api/');

    if ($isApi) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['error' => t('errors.server')]);
        return;
    }

    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><html lang="' . e(current_locale()) . '"><head><meta charset="utf-8"><title>'
        . e(t('errors.server_title')) . '</title></head>';
    echo '<body><h1>' . e(t('errors.server_heading')) . '</h1><p>'
        . e(t('errors.server_body')) . '</p></body></html>';
});

// --- Database -------------------------------------------------------------
function db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $dsn = sprintf(
        'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
        DB_HOST,
        (int) DB_PORT,
        DB_NAME
    );

    $pdo = new PDO($dsn, DB_USER, DB_PASS, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    $pdo->exec("SET time_zone = '+00:00'");

    return $pdo;
}

// --- Helper generali ------------------------------------------------------
function e(?string $value): string
{
    return htmlspecialchars($value ?? '', ENT_QUOTES, 'UTF-8');
}

/**
 * Legge un parametro stringa da $_GET/$_POST o dal corpo JSON, ignorando
 * array e altri tipi (evita warning "Array to string conversion").
 */
function param_string(array $source, string $key): string
{
    $value = $source[$key] ?? null;

    return is_string($value) ? $value : '';
}

function url(string $path = ''): string
{
    return rtrim(BASE_URL, '/') . '/' . ltrim($path, '/');
}

/**
 * URL di una risorsa statica con cache-busting basato sulla data di modifica.
 * Cambiando il file cambia l'URL, così browser e service worker non servono
 * una versione vecchia di CSS/JS dopo un deploy.
 */
function asset_url(string $path): string
{
    $path = ltrim($path, '/');
    $file = PIGEON_ROOT . '/' . $path;
    $version = is_file($file) ? (string) filemtime($file) : '';

    return url($path) . ($version !== '' ? '?v=' . rawurlencode($version) : '');
}

function now_utc(): string
{
    return gmdate('Y-m-d H:i:s');
}

function utc_to_iso(string $sqlDate): string
{
    return (new DateTimeImmutable($sqlDate, new DateTimeZone('UTC')))
        ->format('Y-m-d\TH:i:s\Z');
}

function client_ip(): string
{
    return substr((string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'), 0, 45);
}

function initial(string $value): string
{
    $value = trim($value);
    if ($value === '') {
        return '?';
    }
    $first = function_exists('mb_substr')
        ? mb_substr($value, 0, 1, 'UTF-8')
        : substr($value, 0, 1);

    return function_exists('mb_strtoupper')
        ? mb_strtoupper($first, 'UTF-8')
        : strtoupper($first);
}

function char_length(string $value): int
{
    return function_exists('mb_strlen') ? mb_strlen($value, 'UTF-8') : strlen($value);
}

// --- Avatar e flash -------------------------------------------------------

function avatar_emojis(): array
{
    return ['🕊️', '🐦', '🪶', '🥚', '🌿', '☕', '🎩', '🌙',
        '🦜', '🦉', '🦢', '🐣', '🦆', '🌻', '🍒', '🌈'];
}

function avatar_colors(): array
{
    return ['amber', 'clay', 'moss', 'sky', 'rose', 'teal', 'violet', 'slate',
        'mint', 'peach', 'ocean', 'sand'];
}

/**
 * Illustrazioni nostre selezionabili al posto delle emoji: la chiave viene
 * salvata in users.avatar_emoji e il file è disegnato dentro l'avatar.
 */
function avatar_art(): array
{
    return [
        'art-pip' => 'assets/pip.svg',
        'art-egg' => 'assets/avatars/egg.svg',
        'art-dovecote' => 'assets/avatars/dovecote.svg',
    ];
}

function avatar_symbols(): array
{
    return array_merge(avatar_emojis(), array_keys(avatar_art()));
}

function avatar_is_art(string $symbol): bool
{
    return array_key_exists($symbol, avatar_art());
}

function avatar_symbol_label(string $symbol): string
{
    return avatar_is_art($symbol) ? t('avatar.' . substr($symbol, 4)) : $symbol;
}

function avatar_color_labels(): array
{
    $labels = [];
    foreach (avatar_colors() as $color) {
        $labels[$color] = t('color.' . $color);
    }

    return $labels;
}

function avatar_color_label(string $color): string
{
    return avatar_color_labels()[$color] ?? t('color.amber');
}

function avatar_emoji(array $user): string
{
    $emoji = (string) ($user['avatar_emoji'] ?? '');

    if (avatar_is_art($emoji)) {
        return '';
    }

    return in_array($emoji, avatar_emojis(), true) ? $emoji : '🕊️';
}

function avatar_color(array $user): string
{
    $color = (string) ($user['avatar_color'] ?? '');

    return in_array($color, avatar_colors(), true) ? $color : 'amber';
}

function avatar_class(array $user): string
{
    $classes = 'avatar avatar-' . avatar_color($user);
    $symbol = (string) ($user['avatar_emoji'] ?? '');
    if (avatar_is_art($symbol)) {
        $classes .= ' avatar-art avatar-art-' . substr($symbol, 4);
    }

    return $classes;
}

function set_flash(string $type, string $message): void
{
    $_SESSION['flash'] = ['type' => $type, 'message' => $message];
}

function take_flash(): ?array
{
    $flash = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);

    return is_array($flash) && isset($flash['message']) ? $flash : null;
}

function redirect(string $path): never
{
    $target = url($path);

    // Le PWA in modalità app inviano i form via fetch con questo header:
    // restituire il redirect in JSON permette al client di sostituire la
    // voce di cronologia invece di aggiungerne una nuova.
    if (($_SERVER['HTTP_X_PIGEON_NAVIGATION'] ?? '') === 'replace') {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode(['redirect' => $target], JSON_UNESCAPED_SLASHES);
        exit;
    }

    header('Location: ' . $target);
    exit;
}

function render_error_page(int $status, string $title, string $message): never
{
    http_response_code($status);
    $pageTitle = $title;
    require PIGEON_ROOT . '/src/views/header.php';
    echo '<main class="page narrow">';
    echo '<div class="empty-state">';
    echo '<h1>' . e($title) . '</h1>';
    echo '<p class="muted">' . e($message) . '</p>';
    echo '<p><a class="btn btn-primary" href="' . e(url('index.php')) . '">' . e(t('error.home')) . '</a></p>';
    echo '</div></main>';
    require PIGEON_ROOT . '/src/views/footer.php';
    exit;
}

// --- CSRF -----------------------------------------------------------------
function csrf_token(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    return $_SESSION['csrf_token'];
}

function csrf_valid(mixed $token): bool
{
    return is_string($token)
        && $token !== ''
        && !empty($_SESSION['csrf_token'])
        && hash_equals($_SESSION['csrf_token'], $token);
}

function require_csrf_form(): void
{
    if (!csrf_valid($_POST['csrf_token'] ?? null)) {
        render_error_page(400, t('errors.csrf_form_title'), t('errors.csrf_form_message'));
    }
}

function require_csrf_api(): void
{
    if (!csrf_valid($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null)) {
        json_error(403, t('errors.csrf_api'));
    }
}

// --- JSON -----------------------------------------------------------------
function json_response(array $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function json_error(int $status, string $message): never
{
    json_response(['error' => $message], $status);
}

function json_input(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === false || trim($raw) === '') {
        return [];
    }

    $data = json_decode($raw, true);
    if (!is_array($data)) {
        json_error(400, t('errors.invalid_json'));
    }

    return $data;
}

// --- Utente corrente ------------------------------------------------------
function current_user(): ?array
{
    static $cached = false;
    if ($cached !== false) {
        return $cached;
    }

    $id = $_SESSION['user_id'] ?? null;
    if (!is_int($id) && !(is_string($id) && ctype_digit($id))) {
        return $cached = null;
    }

    $stmt = db()->prepare(
        'SELECT id, username, avatar_emoji, avatar_color, notify_messages, notify_pigeon,
                read_receipts, is_admin, totp_enabled, created_at, session_epoch
         FROM users WHERE id = ?'
    );
    $stmt->execute([(int) $id]);
    $row = $stmt->fetch();
    if (!$row) {
        return $cached = null;
    }

    // Se password o 2FA sono cambiati da un'altra sessione, questa sessione
    // ha una versione di autenticazione superata e va chiusa.
    $sessionEpoch = $_SESSION['session_epoch'] ?? null;
    if (!is_int($sessionEpoch) || $sessionEpoch !== (int) $row['session_epoch']) {
        invalidate_session();
        return $cached = null;
    }

    unset($row['session_epoch']);

    return $cached = $row;
}

function current_user_id(): ?int
{
    $user = current_user();

    return $user === null ? null : (int) $user['id'];
}

function require_login(): array
{
    $user = current_user();
    if ($user === null) {
        redirect('login.php');
    }

    return $user;
}

function require_login_api(): array
{
    $user = current_user();
    if ($user === null) {
        json_error(401, t('errors.login_required'));
    }

    return $user;
}

function is_admin_user(?array $user = null): bool
{
    $user = $user ?? current_user();

    return $user !== null && (int) ($user['is_admin'] ?? 0) === 1;
}

function require_admin(): array
{
    $user = require_login();
    if (!is_admin_user($user)) {
        render_error_page(403, t('errors.admin_required_title'), t('errors.admin_required_message'));
    }

    return $user;
}

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/chats.php';
require_once __DIR__ . '/pigeon.php';
require_once __DIR__ . '/pigeon_art.php';
require_once __DIR__ . '/push.php';
require_once __DIR__ . '/admin_stats.php';

check_session_security();
