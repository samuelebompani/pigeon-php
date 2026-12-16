<?php
declare(strict_types=1);

/**
 * TOTP (RFC 6238) e codici di recupero, senza dipendenze esterne.
 * Le funzioni di questa libreria sono pure e testabili senza database.
 */

const TOTP_ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
const TOTP_PERIOD = 30;
const TOTP_DIGITS = 6;
const TOTP_WINDOW = 1;
const TOTP_RECOVERY_COUNT = 8;

function base32_encode(string $data): string
{
    $bits = 0;
    $value = 0;
    $output = '';

    for ($i = 0, $length = strlen($data); $i < $length; $i++) {
        $value = ($value << 8) | ord($data[$i]);
        $bits += 8;

        while ($bits >= 5) {
            $bits -= 5;
            $output .= TOTP_ALPHABET[($value >> $bits) & 31];
        }
    }

    if ($bits > 0) {
        $output .= TOTP_ALPHABET[($value << (5 - $bits)) & 31];
    }

    return $output;
}

function base32_decode(string $encoded): ?string
{
    $encoded = strtoupper(preg_replace('/[^A-Z2-7]/i', '', $encoded) ?? '');
    if ($encoded === '') {
        return '';
    }

    $bits = 0;
    $value = 0;
    $output = '';

    for ($i = 0, $length = strlen($encoded); $i < $length; $i++) {
        $index = strpos(TOTP_ALPHABET, $encoded[$i]);
        if ($index === false) {
            return null;
        }

        $value = ($value << 5) | $index;
        $bits += 5;

        if ($bits >= 8) {
            $bits -= 8;
            $output .= chr(($value >> $bits) & 255);
        }
    }

    return $output;
}

function totp_generate_secret(int $bytes = 20): string
{
    return base32_encode(random_bytes($bytes));
}

function totp_code(string $secret, int $timeStep, int $digits = TOTP_DIGITS): string
{
    $key = base32_decode($secret);
    if ($key === null || $key === '' || $digits < 6 || $digits > 10) {
        return '';
    }

    $counter = pack('N2', 0, $timeStep);
    $hash = hash_hmac('sha1', $counter, $key, true);
    $offset = ord($hash[19]) & 0x0f;
    $binary = ((ord($hash[$offset]) & 0x7f) << 24)
        | ((ord($hash[$offset + 1]) & 0xff) << 16)
        | ((ord($hash[$offset + 2]) & 0xff) << 8)
        | (ord($hash[$offset + 3]) & 0xff);
    $modulo = 10 ** $digits;

    return str_pad((string) ($binary % $modulo), $digits, '0', STR_PAD_LEFT);
}

function totp_verify(string $secret, string $code, int $now, int $window = TOTP_WINDOW): ?int
{
    $code = preg_replace('/\s+/', '', $code) ?? '';
    $digits = strlen($code);

    if (!preg_match('/^\d{6,8}$/', $code)) {
        return null;
    }

    $step = intdiv($now, TOTP_PERIOD);
    for ($offset = -$window; $offset <= $window; $offset++) {
        $candidate = $step + $offset;
        if ($candidate < 0) {
            continue;
        }
        if (hash_equals(totp_code($secret, $candidate, $digits), $code)) {
            return $candidate;
        }
    }

    return null;
}

function totp_uri(string $secret, string $account, string $issuer = 'Pigeon'): string
{
    return 'otpauth://totp/' . rawurlencode($issuer . ':' . $account)
        . '?secret=' . rawurlencode($secret)
        . '&issuer=' . rawurlencode($issuer)
        . '&algorithm=SHA1&digits=' . TOTP_DIGITS . '&period=' . TOTP_PERIOD;
}

function totp_format_secret(string $secret): string
{
    return implode(' ', str_split($secret, 4));
}

function recovery_code_new(): string
{
    $raw = base32_encode(random_bytes(10));

    return implode('-', str_split($raw, 4));
}

function recovery_code_normalize(string $code): string
{
    return strtoupper(preg_replace('/[^A-Z2-7]/i', '', $code) ?? '');
}

function recovery_codes_generate(int $count = TOTP_RECOVERY_COUNT): array
{
    $codes = [];
    for ($i = 0; $i < $count; $i++) {
        $codes[] = recovery_code_new();
    }

    return $codes;
}
