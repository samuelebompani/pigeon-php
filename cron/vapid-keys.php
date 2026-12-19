#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * Genera una coppia di chiavi VAPID per il Web Push e stampa le righe da
 * copiare in config.php (non versionato).
 *
 * È facoltativo: senza chiavi in config.php Pigeon ne genera automaticamente
 * una coppia al primo uso e la conserva nella tabella push_settings.
 * Se aggiungi chiavi in config.php, fallo prima di raccogliere sottoscrizioni.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

require_once __DIR__ . '/../src/push.php';

try {
    $key = push_generate_ec_key();
    $raw = push_ec_public_raw($key);
    $privatePem = push_export_private_key($key);
    if ($raw === null || $privatePem === null) {
        throw new RuntimeException('Esportazione della chiave VAPID non riuscita.');
    }
    echo "// Aggiungi in config.php (file non versionato):\n";
    echo "define('VAPID_PUBLIC_KEY', '" . push_base64url_encode($raw) . "');\n";
    echo "define('VAPID_PRIVATE_KEY', " . var_export($privatePem, true) . ");\n";
    echo "define('VAPID_SUBJECT', 'mailto:tua-email@esempio.it');\n";
} catch (Throwable $e) {
    fwrite(STDERR, '[pigeon vapid] ' . $e->getMessage() . "\n");
    exit(1);
}
