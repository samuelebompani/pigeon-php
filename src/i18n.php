<?php
declare(strict_types=1);

/**
 * Multilingua: italiano (predefinito) e inglese.
 *
 * Il modulo è autonomo (non richiede bootstrap.php) così le funzioni pure di
 * auth.php e pigeon.php possono usare t() anche nei test CLI. La lingua
 * corrente viene da ?lang=..., dalla sessione o dal cookie `pigeon_lang`.
 */

const DEFAULT_LOCALE = 'it';
const LOCALE_COOKIE = 'pigeon_lang';
const LOCALE_COOKIE_DAYS = 30;

function supported_locales(): array
{
    return [
        'it' => 'Italiano',
        'en' => 'English',
    ];
}

function is_supported_locale(string $locale): bool
{
    return array_key_exists($locale, supported_locales());
}

function current_locale(): string
{
    $sessionLocale = $_SESSION['locale'] ?? null;
    if (is_string($sessionLocale) && is_supported_locale($sessionLocale)) {
        return $sessionLocale;
    }

    $cookieLocale = $_COOKIE[LOCALE_COOKIE] ?? null;
    if (is_string($cookieLocale) && is_supported_locale($cookieLocale)) {
        return $cookieLocale;
    }

    return DEFAULT_LOCALE;
}

function locale_catalog(string $locale): array
{
    static $catalogs = [];

    if (!is_supported_locale($locale)) {
        $locale = DEFAULT_LOCALE;
    }
    if (!isset($catalogs[$locale])) {
        /** @var array<string, string> $loaded */
        $loaded = require __DIR__ . '/lang/' . $locale . '.php';
        $catalogs[$locale] = $loaded;
    }

    return $catalogs[$locale];
}

/**
 * Traduce una chiave e sostituisce i segnaposto `:nome`.
 * Se la chiave manca nella lingua corrente usa l'italiano, poi la chiave.
 */
function t_locale(string $locale, string $key, array $params = []): string
{
    if (!is_supported_locale($locale)) {
        $locale = DEFAULT_LOCALE;
    }
    $catalog = locale_catalog($locale);
    $text = $catalog[$key] ?? null;

    if ($text === null && $locale !== DEFAULT_LOCALE) {
        $text = locale_catalog(DEFAULT_LOCALE)[$key] ?? null;
    }
    if ($text === null) {
        $text = $key;
    }

    if ($params === []) {
        return $text;
    }

    $replace = [];
    foreach ($params as $name => $value) {
        $replace[':' . (string) $name] = (string) $value;
    }

    return strtr($text, $replace);
}

function t(string $key, array $params = []): string
{
    return t_locale(current_locale(), $key, $params);
}

function set_locale(string $locale): bool
{
    if (!is_supported_locale($locale)) {
        return false;
    }

    if (isset($_SESSION) || session_status() === PHP_SESSION_ACTIVE) {
        $_SESSION['locale'] = $locale;
    }
    $_COOKIE[LOCALE_COOKIE] = $locale;

    if (PHP_SAPI !== 'cli' && !headers_sent()) {
        $https = (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off')
            || (($_SERVER['SERVER_PORT'] ?? '') === '443');
        $basePath = defined('BASE_URL') && BASE_URL !== ''
            ? rtrim(BASE_URL, '/') . '/'
            : '/';

        setcookie(LOCALE_COOKIE, $locale, [
            'expires' => time() + LOCALE_COOKIE_DAYS * 86400,
            'path' => $basePath,
            'secure' => $https,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }

    return true;
}

/**
 * Da chiamare in bootstrap.php dopo session_start(): applica ?lang=... e
 * ripristina la preferenza da sessione o cookie.
 */
function init_locale(): void
{
    $requested = $_GET['lang'] ?? null;
    if (is_string($requested) && set_locale($requested)) {
        return;
    }

    $locale = current_locale();
    if (session_status() === PHP_SESSION_ACTIVE) {
        $_SESSION['locale'] = $locale;
    }
}

function locale_switch_url(string $locale): string
{
    $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
    $parts = parse_url($uri);
    $path = is_array($parts) && isset($parts['path']) ? (string) $parts['path'] : '/';
    $query = [];
    if (is_array($parts) && isset($parts['query'])) {
        parse_str((string) $parts['query'], $query);
    }
    $query['lang'] = $locale;

    return $path . '?' . http_build_query($query);
}

/**
 * Link compatto per passare all'altra lingua mantenendo la pagina corrente.
 */
function locale_toggle_html(string $class = 'lang-toggle'): string
{
    $current = current_locale();
    $target = $current === 'it' ? 'en' : 'it';
    $languageName = supported_locales()[$target] ?? $target;
    $title = t('locale.switch_to', ['language' => $languageName]);

    return sprintf(
        '<a class="%s" href="%s" hreflang="%s" lang="%s" title="%s" aria-label="%s">%s</a>',
        e($class),
        e(locale_switch_url($target)),
        e($target),
        e($target),
        e($title),
        e($title),
        e(strtoupper($target))
    );
}

/**
 * Stringhe necessarie al client JavaScript (chiavi `js.*` e personalità).
 */
function js_i18n_payload(): array
{
    $locale = current_locale();
    $catalog = locale_catalog($locale);
    $strings = [];
    foreach ($catalog as $key => $value) {
        if (str_starts_with($key, 'js.') || str_starts_with($key, 'pigeon.personality_') || str_starts_with($key, 'sticker.')) {
            $strings[$key] = $value;
        }
    }

    return [
        'locale' => $locale,
        'strings' => $strings,
    ];
}
