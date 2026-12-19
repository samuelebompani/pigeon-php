<?php
declare(strict_types=1);

// Copia questo file in config.php e compila i valori.
// config.php è escluso da git e va protetto (o tenuto fuori dalla document root).

define('DB_HOST', 'localhost');
define('DB_PORT', 3306);
define('DB_NAME', 'pigeon');
define('DB_USER', 'pigeon');
define('DB_PASS', 'cambiami');

// '' se l'app è nella radice del dominio, '/pigeon' se è in una sottocartella.
define('BASE_URL', '');

// true solo in locale: mostra gli errori PHP a schermo.
define('APP_DEBUG', false);

// Web Push (VAPID), facoltativo. Se non definisci le chiavi, Pigeon ne genera
// una coppia al primo uso e la salva nella tabella push_settings del DB.
// Per generarli: php cron/vapid-keys.php (poi incolla qui l'output).
// VAPID_SUBJECT deve essere un mailto: o un URL https del tuo sito.
// define('VAPID_PUBLIC_KEY', '');
// define('VAPID_PRIVATE_KEY', '');
// define('VAPID_SUBJECT', 'mailto:tua-email@esempio.it');
