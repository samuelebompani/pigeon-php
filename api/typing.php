<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/bootstrap.php';

$me = require_login_api();
$meId = (int) $me['id'];

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    header('Allow: POST');
    json_error(405, t('errors.method_not_allowed'));
}

require_csrf_api();
$body = json_input();

$with = trim(param_string($body, 'with'));
if ($with === '') {
    json_error(400, t('errors.with_missing'));
}

try {
    $other = find_chat_partner($with, $meId);
} catch (NotFoundException $e) {
    json_error(404, $e->getMessage());
} catch (InvalidArgumentException $e) {
    json_error(400, $e->getMessage());
}

$otherId = (int) $other['id'];
if (!is_blocked_between($meId, $otherId)) {
    $chat = find_chat_between($meId, $otherId);
    if ($chat !== null) {
        $status = (string) $chat['status'];
        $canType = $status === 'accepted'
            || ($status === 'pending' && (int) $chat['requested_by'] === $meId);
        if ($canType) {
            $typing = filter_var($body['typing'] ?? false, FILTER_VALIDATE_BOOLEAN);
            set_typing_state((int) $chat['id'], $meId, $typing, now_utc());
        }
    }
}

json_response(['ok' => true]);
