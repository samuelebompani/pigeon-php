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
$action = param_string($body, 'action');

if ($with === '') {
    json_error(400, t('errors.with_missing'));
}
if ($action === '') {
    json_error(400, t('errors.action_missing'));
}

try {
    $other = find_chat_partner($with, $meId);
    $otherId = (int) $other['id'];
    $chat = find_chat_between($meId, $otherId);
    if ($chat === null) {
        throw new NotFoundException(t('chat_request.error_chat_not_found'));
    }
    if (is_blocked_between($meId, $otherId)) {
        throw new InvalidArgumentException(t('chat_request.error_unavailable'));
    }
    if ((string) $chat['status'] !== 'accepted') {
        throw new ConflictException(t('chat_request.error_pigeon_locked'));
    }
    $chatId = (int) $chat['id'];

    switch ($action) {
        case 'request':
            pigeon_request($chatId, $meId);
            break;
        case 'accept':
            pigeon_accept($chatId, $meId);
            break;
        case 'decline':
        case 'cancel':
            pigeon_cancel_request($chatId, $meId, $action);
            break;
        case 'feed':
            pigeon_feed($chatId, $meId);
            break;
        case 'style':
            $styleInput = isset($body['style']) && is_array($body['style'])
                ? $body['style']
                : $body;
            pigeon_update_style($chatId, $styleInput);
            break;
        default:
            json_error(400, t('errors.action_unknown'));
    }
} catch (ConflictException $e) {
    json_error(409, $e->getMessage());
} catch (NotFoundException $e) {
    json_error(404, $e->getMessage());
} catch (InvalidArgumentException $e) {
    json_error(400, $e->getMessage());
}

$now = time();
json_response([
    'ok' => true,
    'pigeon' => pigeon_payload(get_pigeon($chatId), $meId, $now),
]);
