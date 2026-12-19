#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * Cron Pigeon: versi del piccione e promemoria "piccione affamato".
 *
 * Da eseguire ogni 15-30 minuti via cron dell'hosting, ad esempio:
 *   * /15 * * * * /usr/bin/php /percorso/pigeon/cron/pigeon-reminders.php
 *
 * È idempotente: i versi rispettano gli intervalli e i tetti orari/giornalieri
 * del piccione, i promemoria hanno un cooldown per chat.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

require_once __DIR__ . '/../src/bootstrap.php';

try {
    $arg = $argv[1] ?? '';
    $now = is_string($arg) && ctype_digit($arg) ? (int) $arg : time();
    $coos = push_run_pigeon_coos($now);
    $reminders = push_run_hunger_reminders($now);
    echo gmdate('Y-m-d H:i:s', $now) . " UTC: versi={$coos} promemoria={$reminders}\n";
} catch (Throwable $e) {
    fwrite(STDERR, '[pigeon cron] ' . $e->getMessage() . "\n");
    exit(1);
}
