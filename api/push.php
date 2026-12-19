<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/bootstrap.php';

$me = require_login_api();
$meId = (int) $me['id'];
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if ($method === 'GET') {
    // Configurazione pubblica per il client e per il service worker
    // (pushsubscriptionchange): chiave pubblica VAPID e token CSRF.
    $keys = push_vapid_keys();
    json_response([
        'vapid_public' => $keys['public'],
        'csrf_token' => csrf_token(),
        'locale' => current_locale(),
    ]);
}

if ($method !== 'POST') {
    header('Allow: GET, POST');
    json_error(405, t('errors.method_not_allowed'));
}

require_csrf_api();
$body = json_input();
$action = param_string($body, 'action');

if ($action === 'subscribe') {
    $rawSubscription = $body['subscription'] ?? $body;
    if (!is_array($rawSubscription)
        || !push_valid_subscription($rawSubscription)
    ) {
        json_error(400, t('push.error_subscription'));
    }
    $locale = param_string($body, 'locale');
    if (!is_supported_locale($locale)) {
        $locale = current_locale();
    }
    // Assicura che le chiavi VAPID esistano già con il subject corretto
    // (ricavato dall'host web) prima di registrare la sottoscrizione.
    push_vapid_keys();
    $ok = push_subscribe(
        $meId,
        $rawSubscription,
        $locale,
        (string) ($_SERVER['HTTP_USER_AGENT'] ?? '')
    );
    if (!$ok) {
        json_error(400, t('push.error_subscription'));
    }
    json_response(['ok' => true]);
}

if ($action === 'unsubscribe') {
    $endpoint = trim(param_string($body, 'endpoint'));
    if ($endpoint === '') {
        json_error(400, t('push.error_endpoint'));
    }
    push_unsubscribe($meId, $endpoint);
    json_response(['ok' => true]);
}

if ($action === 'test') {
    $sent = push_send_test($meId);
    json_response(['ok' => true, 'sent' => $sent]);
}

json_error(400, t('errors.action_unknown'));
