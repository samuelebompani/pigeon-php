<?php
declare(strict_types=1);

/**
 * Web App Manifest di Pigeon (PWA).
 * I percorsi sono costruiti con url() così funzionano sia in radice sia in
 * una sottocartella (BASE_URL).
 */

require_once __DIR__ . '/src/bootstrap.php';

header('Content-Type: application/manifest+json; charset=utf-8');
header('Cache-Control: public, max-age=300');

$manifest = [
    'id' => url('index.php'),
    'name' => 'Pigeon',
    'short_name' => 'Pigeon',
    'description' => t('meta.description'),
    'lang' => current_locale(),
    'start_url' => url('index.php'),
    'scope' => url(''),
    'display' => 'standalone',
    'background_color' => '#eef0f2',
    'theme_color' => '#eef0f2',
    'categories' => ['social', 'communication'],
    'icons' => [
        [
            'src' => url('assets/icon-192.png'),
            'sizes' => '192x192',
            'type' => 'image/png',
            'purpose' => 'any',
        ],
        [
            'src' => url('assets/icon-512.png'),
            'sizes' => '512x512',
            'type' => 'image/png',
            'purpose' => 'any',
        ],
        [
            'src' => url('assets/icon-maskable-512.png'),
            'sizes' => '512x512',
            'type' => 'image/png',
            'purpose' => 'maskable',
        ],
    ],
    'shortcuts' => [
        [
            'name' => t('nav.nests'),
            'url' => url('index.php'),
            'icons' => [['src' => url('assets/icon-192.png'), 'sizes' => '192x192', 'type' => 'image/png']],
        ],
        [
            'name' => t('nav.profile'),
            'url' => url('profile.php'),
            'icons' => [['src' => url('assets/icon-192.png'), 'sizes' => '192x192', 'type' => 'image/png']],
        ],
    ],
];

echo json_encode($manifest, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
