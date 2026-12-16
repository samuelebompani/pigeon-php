<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/bootstrap.php';

$me = require_login_api();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    header('Allow: GET');
    json_error(405, t('errors.method_not_allowed'));
}

$chats = unread_counts((int) $me['id']);
$total = 0;
foreach ($chats as $chat) {
    $total += $chat['unread'];
}

json_response([
    'total' => $total,
    'chats' => $chats,
]);
