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
