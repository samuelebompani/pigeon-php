<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/bootstrap.php';

$me = require_login_api();
$meId = (int) $me['id'];
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if ($method === 'GET') {
    $with = trim(param_string($_GET, 'with'));
    if ($with === '') {
        json_error(400, t('errors.with_missing'));
    }

    $rawSince = $_GET['since_id'] ?? 0;
    $sinceId = is_scalar($rawSince)
        ? filter_var($rawSince, FILTER_VALIDATE_INT, [
            'options' => ['default' => 0, 'min_range' => 0],
        ])
        : 0;
    if ($sinceId === false) {
        json_error(400, t('errors.since_invalid'));
    }

    $rawAround = $_GET['around_id'] ?? 0;
    $aroundId = is_scalar($rawAround)
        ? filter_var($rawAround, FILTER_VALIDATE_INT, [
            'options' => ['default' => 0, 'min_range' => 0],
        ])
        : 0;
    $aroundId = $aroundId === false ? 0 : (int) $aroundId;

    try {
        $other = find_chat_partner($with, $meId);
    } catch (NotFoundException $e) {
        json_error(404, $e->getMessage());
    } catch (InvalidArgumentException $e) {
        json_error(400, $e->getMessage());
    }

    $otherId = (int) $other['id'];
    $chat = find_chat_between($meId, $otherId);
    $syncAt = gmdate('Y-m-d H:i:s');
    $emptyReceipts = ['enabled' => false, 'last_read_id' => 0];

    if ($chat === null) {
        $search = trim(param_string($_GET, 'search'));
        if ($search !== '') {
            json_response(['results' => []]);
        }
        json_response([
            'messages' => [],
            'changes' => [],
            'pigeon' => null,
            'chat' => empty_chat_state(),
            'receipts' => $emptyReceipts,
            'typing' => false,
            'sync_at' => $syncAt,
            'first_unread_id' => 0,
            'pinned' => null,
        ]);
    }

    $chatId = (int) $chat['id'];
    $blockFlags = block_flags_between($meId, $otherId);
    $blocked = $blockFlags['blocked'];
    $iBlocked = $blockFlags['blocked_by_me'];

    if ($blocked) {
        $search = trim(param_string($_GET, 'search'));
        if ($search !== '') {
            json_response(['results' => []]);
        }
        json_response([
            'messages' => [],
            'changes' => [],
            'pigeon' => null,
            'chat' => chat_state_payload($chat, $meId, true, $iBlocked, 0),
            'receipts' => $emptyReceipts,
            'typing' => false,
            'sync_at' => $syncAt,
            'first_unread_id' => 0,
            'pinned' => null,
        ]);
    }

    $search = trim(param_string($_GET, 'search'));
    if ($search !== '') {
        if (char_length($search) > 100) {
            $search = function_exists('mb_substr')
                ? mb_substr($search, 0, 100, 'UTF-8')
                : substr($search, 0, 100);
        }
        json_response(['results' => search_chat_messages($chatId, $search)]);
    }

    $accepted = (string) $chat['status'] === 'accepted';
    $now = time();
    expire_due_messages($chatId, gmdate('Y-m-d H:i:s', $now));
    $pigeon = null;

    if ($accepted) {
        maybe_run_maintenance($chatId);
        $pigeonRow = get_pigeon($chatId);
        if (maybe_pigeon_speak($chatId, $now, $pigeonRow)) {
            $pigeonRow = get_pigeon($chatId);
            try {
                push_notify_pigeon_coo($chatId, $meId);
            } catch (Throwable $e) {
                error_log('[pigeon] push coo: ' . $e->getMessage());
            }
        }
        $pigeon = pigeon_payload($pigeonRow, $meId, $now);
    }

    $firstUnreadId = $sinceId === 0 ? first_unread_message_id($chatId, $meId) : 0;
    $focusAround = $sinceId === 0 && $aroundId > 0 ? $aroundId : null;
    $messages = fetch_messages($chatId, (int) $sinceId, $focusAround, $meId);

    $sinceChange = trim(param_string($_GET, 'since_change'));
    if (!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $sinceChange)) {
        $sinceChange = '';
    }
    $changes = ($sinceId > 0 && $sinceChange !== '')
        ? fetch_changed_messages($chatId, $sinceChange, (int) $sinceId, $meId)
        : [];

    if ($accepted && param_string($_GET, 'mark_read') === '1' && $messages !== []) {
        mark_chat_read($chatId, $meId, (int) $messages[count($messages) - 1]['id']);
    }

    $receipts = partner_read_receipt($chatId, $otherId);
    $typing = $accepted ? is_user_typing($chatId, $otherId, $now) : false;

    // Il conteggio messaggi serve solo alle chat in attesa (limite di un
    // messaggio di presentazione): evitare COUNT(*) a ogni polling.
    $isPending = (string) $chat['status'] === 'pending';
    $messageCount = $isPending ? count_chat_messages($chatId) : 0;

    json_response([
        'messages' => $messages,
        'changes' => $changes,
        'pigeon' => $pigeon,
        'chat' => chat_state_payload(
            $chat,
            $meId,
            false,
            $iBlocked,
            $messageCount
        ),
        'receipts' => $receipts,
        'typing' => $typing,
        // Ora di inizio della richiesta: qualunque modifica avvenuta durante
        // (o dopo) questa risposta avrà updated_at >= sync_at e verrà quindi
        // recuperata al prossimo polling come "change".
        'sync_at' => $syncAt,
        'first_unread_id' => $firstUnreadId,
        'pinned' => pinned_message_payload($chatId, $meId),
    ]);
}

if ($method === 'POST') {
    require_csrf_api();
    $body = json_input();

    $with = trim(param_string($body, 'with'));
    if ($with === '') {
        json_error(400, t('errors.with_missing'));
    }

    $action = param_string($body, 'action');
    if ($action === '') {
        $action = 'send';
    }

    if ($action === 'send') {
        $content = trim(param_string($body, 'content'));
        $sticker = trim(param_string($body, 'sticker'));

        if ($sticker !== '') {
            if (!message_sticker_allowed($sticker)) {
                json_error(400, t('chat.error_sticker_invalid'));
            }
            $content = '';
        } else {
            if ($content === '') {
                json_error(400, t('errors.message_empty'));
            }
            if (char_length($content) > 1000) {
                json_error(400, t('errors.message_too_long'));
            }
        }

        $rateMessage = message_rate_limit_message($meId);
        if ($rateMessage !== null) {
            json_error(429, $rateMessage);
        }

        try {
            $other = find_chat_partner($with, $meId);
        } catch (NotFoundException $e) {
            json_error(404, $e->getMessage());
        } catch (InvalidArgumentException $e) {
            json_error(400, $e->getMessage());
        }

        $otherId = (int) $other['id'];
        if (is_blocked_between($meId, $otherId)) {
            json_error(403, t('chat_request.error_blocked_send'));
        }

        $chat = find_chat_between($meId, $otherId);
        if ($chat === null) {
            if (new_contact_rate_limited($meId, (string) $me['username'])) {
                json_error(429, t('chat_request.rate_new_contacts'));
            }

            $chatId = get_or_create_chat($meId, $otherId);
            record_security_event('chat_request', client_ip(), (string) $me['username']);
            $chat = find_chat_by_id($chatId);
            if ($chat === null) {
                json_error(500, t('chat_request.error_open_chat'));
            }
        } else {
            $chatId = (int) $chat['id'];
        }

        $isPending = (string) $chat['status'] === 'pending';
        $messageCount = $isPending ? count_chat_messages($chatId) : 0;
        $denied = chat_send_denied_reason($chat, $meId, $messageCount, false);
        if ($denied !== null) {
            json_error(409, $denied);
        }

        $replyToId = null;
        $rawReply = $body['reply_to_id'] ?? null;
        if ($rawReply !== null && $rawReply !== '' && $rawReply !== 0 && $rawReply !== '0') {
            $replyId = filter_var($rawReply, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($replyId === false || find_message_in_chat($chatId, (int) $replyId) === null) {
                json_error(400, t('chat.error_reply_not_found'));
            }
            $replyToId = (int) $replyId;
        }

        $now = now_utc();
        $seconds = (int) ($chat['disappearing_seconds'] ?? 0);
        $expiresAt = disappearing_option_allowed($seconds) && $seconds > 0
            ? gmdate('Y-m-d H:i:s', utc_ts($now) + $seconds)
            : null;
        $messageId = send_user_message(
            $chatId,
            $meId,
            $content,
            $now,
            $replyToId,
            $sticker !== '' ? $sticker : null,
            $expiresAt
        );
        set_typing_state($chatId, $meId, false, $now);

        try {
            push_notify_new_message(
                $chatId,
                $meId,
                (string) $me['username'],
                (string) $content,
                $sticker !== '' ? $sticker : null,
                $isPending
            );
        } catch (Throwable $e) {
            error_log('[pigeon] push message: ' . $e->getMessage());
        }

        json_response([
            'ok' => true,
            'id' => $messageId,
            'created_at' => utc_to_iso($now),
            'chat' => chat_state_payload(
                $chat,
                $meId,
                false,
                false,
                $isPending ? $messageCount + 1 : 0
            ),
        ]);
    }

    try {
        $other = find_chat_partner($with, $meId);
    } catch (NotFoundException $e) {
        json_error(404, $e->getMessage());
    } catch (InvalidArgumentException $e) {
        json_error(400, $e->getMessage());
    }

    $otherId = (int) $other['id'];
    if (is_blocked_between($meId, $otherId)) {
        json_error(403, t('chat_request.error_blocked_send'));
    }

    $chat = find_chat_between($meId, $otherId);
    if ($chat === null) {
        json_error(404, t('chat_request.error_chat_not_found'));
    }
    if ((string) $chat['status'] === 'declined') {
        json_error(409, t('chat_request.error_unavailable'));
    }
    $chatId = (int) $chat['id'];

    if (!in_array($action, ['edit', 'delete', 'react', 'pin', 'unpin', 'bookmark'], true)) {
        json_error(400, t('errors.action_unknown'));
    }

    $messageId = 0;
    if ($action !== 'unpin') {
        $rawMessageId = $body['message_id'] ?? null;
        $parsedMessageId = filter_var($rawMessageId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($parsedMessageId === false) {
            json_error(400, t('chat.error_message_not_found'));
        }
        $messageId = (int) $parsedMessageId;
    }

    try {
        if ($action === 'edit') {
            $content = trim(param_string($body, 'content'));
            if ($content === '') {
                json_error(400, t('errors.message_empty'));
            }
            if (char_length($content) > 1000) {
                json_error(400, t('errors.message_too_long'));
            }
            $message = edit_user_message($chatId, (int) $messageId, $meId, $content, now_utc());
            json_response(['ok' => true, 'message' => $message]);
        }

        if ($action === 'delete') {
            $message = delete_user_message($chatId, (int) $messageId, $meId, now_utc());
            json_response(['ok' => true, 'message' => $message]);
        }

        if ($action === 'react') {
            $emoji = param_string($body, 'emoji');
            set_message_reaction($chatId, (int) $messageId, $meId, $emoji, now_utc());
            $message = fetch_message_for_client($chatId, (int) $messageId, $meId);
            json_response(['ok' => true, 'message' => $message]);
        }

        if ($action === 'pin') {
            $pinned = pin_message($chatId, (int) $messageId, $meId, now_utc());
            json_response(['ok' => true, 'message' => $pinned, 'pinned' => $pinned]);
        }

        if ($action === 'unpin') {
            unpin_message($chatId);
            json_response(['ok' => true, 'pinned' => null]);
        }

        if ($action === 'bookmark') {
            $message = toggle_message_bookmark($chatId, (int) $messageId, $meId, now_utc());
            json_response(['ok' => true, 'message' => $message]);
        }
    } catch (NotFoundException $e) {
        json_error(404, $e->getMessage());
    } catch (ConflictException $e) {
        json_error(409, $e->getMessage());
    } catch (InvalidArgumentException $e) {
        json_error(400, $e->getMessage());
    }

    json_error(400, t('errors.action_unknown'));
}

header('Allow: GET, POST');
json_error(405, t('errors.method_not_allowed'));
