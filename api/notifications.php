<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/bootstrap.php';

$me = require_login_api();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    header('Allow: GET');
    json_error(405, t('errors.method_not_allowed'));
}

$meId = (int) $me['id'];
$chats = unread_counts($meId);
$total = 0;
foreach ($chats as $chat) {
    $total += $chat['unread'];
}

$payload = [
    'total' => $total,
    'chats' => $chats,
];

if (param_string($_GET, 'activity') === '1') {
    $hasSince = array_key_exists('since_id', $_GET);
    $sinceId = 0;
    if ($hasSince) {
        $rawSince = $_GET['since_id'];
        $sinceId = is_scalar($rawSince)
            ? filter_var($rawSince, FILTER_VALIDATE_INT, [
                'options' => ['default' => 0, 'min_range' => 0],
            ])
            : false;
        if ($sinceId === false) {
            json_error(400, t('errors.since_invalid'));
        }
    }

    $payload['latest_message_id'] = latest_notification_message_id($meId);
    $payload['messages'] = $hasSince
        ? fetch_notification_activity(
            $meId,
            (int) $sinceId,
            (int) ($me['notify_messages'] ?? 1) === 1,
            (int) ($me['notify_pigeon'] ?? 1) === 1
        )
        : [];
}

json_response($payload);
