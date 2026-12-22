<?php
declare(strict_types=1);

require_once __DIR__ . '/i18n.php';

/**
 * Chat 1:1: richieste di conversazione, blocchi, segnalazioni, rate limit
 * anti-spam e lettura messaggi.
 */

const MESSAGE_MAX_PER_10S = 20;
const MESSAGE_MAX_PER_HOUR = 120;
const MESSAGE_MAX_PER_DAY = 300;
const NEW_CONTACT_MAX_PER_DAY = 5;
const NEW_ACCOUNT_AGE_S = 86400;
const NEW_ACCOUNT_NEW_CONTACTS_PER_DAY = 2;
const NEW_ACCOUNT_MESSAGES_PER_HOUR = 60;
const PENDING_MESSAGES_MAX = 1;
const REPORT_MAX_PER_HOUR = 5;
const REPORT_DETAILS_MAX = 1000;
const MESSAGE_EDIT_WINDOW_S = 900;
const MESSAGE_SEARCH_MAX = 50;
const TYPING_EXPIRY_S = 6;
const MESSAGE_STICKERS = [
    'idle', 'fly', 'peck', 'coo', 'turn', 'walk',
    'hop', 'sleep', 'happy', 'dance', 'read', 'sad', 'skate', 'eat', 'flies-around',
];
const DISAPPEARING_OPTIONS = [0, 300, 3600, 86400, 604800];

function message_reaction_emojis(): array
{
    return ['❤️', '😂', '😮', '😢', '👍', '🐦'];
}

function message_reaction_allowed(string $emoji): bool
{
    return in_array($emoji, message_reaction_emojis(), true);
}

function message_sticker_allowed(string $sticker): bool
{
    return in_array($sticker, MESSAGE_STICKERS, true);
}

function message_sticker_label(string $sticker): string
{
    return t('sticker.' . (message_sticker_allowed($sticker) ? $sticker : 'idle'));
}

function disappearing_options(): array
{
    return DISAPPEARING_OPTIONS;
}

function disappearing_option_allowed(int $seconds): bool
{
    return in_array($seconds, DISAPPEARING_OPTIONS, true);
}

function chat_disappearing_label(int $seconds): string
{
    return t('disappearing.' . (disappearing_option_allowed($seconds) ? $seconds : 0));
}

function message_deleted(array $message): bool
{
    $deleted = $message['deleted_at'] ?? null;

    return $deleted !== null && $deleted !== '';
}

function message_expired(array $message): bool
{
    $expired = $message['expired_at'] ?? null;

    return $expired !== null && $expired !== '';
}

function message_removed(array $message): bool
{
    return message_deleted($message) || message_expired($message);
}

function message_can_edit(array $message, int $userId, int $now): bool
{
    if ($message['user_id'] === null || (int) $message['user_id'] !== $userId) {
        return false;
    }
    if (message_removed($message)) {
        return false;
    }
    if (!empty($message['sticker'])) {
        return false;
    }

    $created = $message['created_at'] ?? null;
    if (!is_string($created) || $created === '') {
        return false;
    }

    return ($now - utc_ts($created)) <= MESSAGE_EDIT_WINDOW_S;
}

function message_can_delete(array $message, int $userId): bool
{
    return $message['user_id'] !== null
        && (int) $message['user_id'] === $userId
        && !message_removed($message);
}

function message_search_like(string $query): string
{
    return '%' . strtr($query, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
}

function chat_order_ids(int $me, int $other): array
{
    return [min($me, $other), max($me, $other)];
}

function find_chat_by_id(int $chatId): ?array
{
    $stmt = db()->prepare('SELECT * FROM chats WHERE id = ? LIMIT 1');
    $stmt->execute([$chatId]);
    $row = $stmt->fetch();

    return $row ?: null;
}

function find_chat_between(int $me, int $other): ?array
{
    [$a, $b] = chat_order_ids($me, $other);
    $stmt = db()->prepare(
        'SELECT * FROM chats WHERE user_a_id = ? AND user_b_id = ? LIMIT 1'
    );
    $stmt->execute([$a, $b]);
    $row = $stmt->fetch();

    return $row ?: null;
}

/**
 * Recupera la coppia oppure la crea nello stato "pending", con $me come
 * richiedente. L'invio del primo messaggio è ciò che apre davvero la richiesta.
 */
function get_or_create_chat(int $me, int $other): int
{
    if ($me <= 0 || $other <= 0) {
        throw new NotFoundException(t('errors.user_not_found'));
    }
    if ($me === $other) {
        throw new InvalidArgumentException(t('errors.chat_self'));
    }

    [$a, $b] = chat_order_ids($me, $other);
    $pdo = db();

    // Rifiuta gli utenti inesistenti (404 lato chiamante).
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM users WHERE id IN (?, ?)');
    $stmt->execute([$a, $b]);
    if ((int) $stmt->fetchColumn() < 2) {
        throw new NotFoundException(t('errors.user_not_found'));
    }

    $existing = find_chat_between($me, $other);
    if ($existing !== null) {
        return (int) $existing['id'];
    }

    try {
        $stmt = $pdo->prepare(
            'INSERT INTO chats (user_a_id, user_b_id, status, requested_by, created_at)
             VALUES (?, ?, \'pending\', ?, ?)'
        );
        $stmt->execute([$a, $b, $me, now_utc()]);

        return (int) $pdo->lastInsertId();
    } catch (PDOException $e) {
        if ($e->getCode() !== '23000') {
            throw $e;
        }

        // Un'altra richiesta ha creato la stessa coppia nello stesso istante.
        $existing = find_chat_between($me, $other);
        if ($existing === null) {
            throw $e;
        }

        return (int) $existing['id'];
    }
}

function find_chat_partner(string $username, int $me): array
{
    if ($username === '') {
        throw new InvalidArgumentException(t('errors.with_missing'));
    }

    $user = find_user_by_username($username);
    if ($user === null) {
        throw new NotFoundException(t('errors.user_not_found'));
    }
    if ((int) $user['id'] === $me) {
        throw new InvalidArgumentException(t('errors.chat_self'));
    }

    return $user;
}

// --- Richieste di conversazione ------------------------------------------

function accept_chat_request(int $chatId, int $userId): void
{
    $chat = find_chat_by_id($chatId);
    if ($chat === null
        || ((int) $chat['user_a_id'] !== $userId && (int) $chat['user_b_id'] !== $userId)) {
        throw new NotFoundException(t('chat_request.error_not_found'));
    }
    if ((string) $chat['status'] !== 'pending') {
        throw new ConflictException(t('chat_request.error_closed'));
    }
    if ((int) $chat['requested_by'] === $userId) {
        throw new InvalidArgumentException(t('chat_request.error_accept_own'));
    }

    $otherId = (int) $chat['user_a_id'] === $userId
        ? (int) $chat['user_b_id']
        : (int) $chat['user_a_id'];
    if (is_blocked_between($userId, $otherId)) {
        throw new InvalidArgumentException(t('chat_request.error_accept_blocked'));
    }

    $stmt = db()->prepare(
        'UPDATE chats SET status = \'accepted\', accepted_at = ?
          WHERE id = ? AND status = \'pending\''
    );
    $stmt->execute([now_utc(), $chatId]);
    if ($stmt->rowCount() !== 1) {
        throw new ConflictException(t('chat_request.error_closed'));
    }
}

function decline_chat_request(int $chatId, int $userId): void
{
    $chat = find_chat_by_id($chatId);
    if ($chat === null
        || ((int) $chat['user_a_id'] !== $userId && (int) $chat['user_b_id'] !== $userId)) {
        throw new NotFoundException(t('chat_request.error_not_found'));
    }
    if ((string) $chat['status'] !== 'pending') {
        throw new ConflictException(t('chat_request.error_closed'));
    }
    if ((int) $chat['requested_by'] === $userId) {
        throw new InvalidArgumentException(t('chat_request.error_decline_own'));
    }

    $stmt = db()->prepare(
        'UPDATE chats SET status = \'declined\'
          WHERE id = ? AND status = \'pending\''
    );
    $stmt->execute([$chatId]);
    if ($stmt->rowCount() !== 1) {
        throw new ConflictException(t('chat_request.error_closed'));
    }
}

function cancel_chat_request(int $chatId, int $userId): void
{
    $chat = find_chat_by_id($chatId);
    if ($chat === null
        || ((int) $chat['user_a_id'] !== $userId && (int) $chat['user_b_id'] !== $userId)) {
        throw new NotFoundException(t('chat_request.error_not_found'));
    }
    if ((string) $chat['status'] !== 'pending') {
        throw new ConflictException(t('chat_request.error_closed'));
    }
    if ((int) $chat['requested_by'] !== $userId) {
        throw new InvalidArgumentException(t('chat_request.error_cancel_only_sender'));
    }

    // Eliminando la chat pendente spariscono anche i suoi messaggi (CASCADE).
    $stmt = db()->prepare(
        'DELETE FROM chats WHERE id = ? AND status = \'pending\' AND requested_by = ?'
    );
    $stmt->execute([$chatId, $userId]);
}

// --- Blocchi e segnalazioni ----------------------------------------------

function has_blocked(int $blockerId, int $blockedId): bool
{
    $stmt = db()->prepare(
        'SELECT COUNT(*) FROM blocks WHERE blocker_id = ? AND blocked_id = ?'
    );
    $stmt->execute([$blockerId, $blockedId]);

    return (int) $stmt->fetchColumn() > 0;
}

function is_blocked_between(int $a, int $b): bool
{
    $stmt = db()->prepare(
        'SELECT COUNT(*) FROM blocks
          WHERE (blocker_id = ? AND blocked_id = ?)
             OR (blocker_id = ? AND blocked_id = ?)'
    );
    $stmt->execute([$a, $b, $b, $a]);

    return (int) $stmt->fetchColumn() > 0;
}

/**
 * Stato dei blocchi tra due utenti in un'unica query:
 * ['blocked' => bool, 'blocked_by_me' => bool].
 */
function block_flags_between(int $me, int $other): array
{
    $stmt = db()->prepare(
        'SELECT COALESCE(SUM(blocker_id = ?), 0) AS by_me, COUNT(*) AS total
           FROM blocks
          WHERE (blocker_id = ? AND blocked_id = ?)
             OR (blocker_id = ? AND blocked_id = ?)'
    );
    $stmt->execute([$me, $me, $other, $other, $me]);
    $row = $stmt->fetch() ?: [];

    return [
        'blocked' => (int) ($row['total'] ?? 0) > 0,
        'blocked_by_me' => (int) ($row['by_me'] ?? 0) > 0,
    ];
}

function block_user(int $blockerId, int $blockedId): void
{
    if ($blockerId === $blockedId) {
        throw new InvalidArgumentException(t('chat_request.error_block_self'));
    }
    if (find_user_by_id($blockedId) === null) {
        throw new NotFoundException(t('errors.user_not_found'));
    }

    $stmt = db()->prepare(
        'INSERT IGNORE INTO blocks (blocker_id, blocked_id, created_at) VALUES (?, ?, ?)'
    );
    $stmt->execute([$blockerId, $blockedId, now_utc()]);
}

function unblock_user(int $blockerId, int $blockedId): void
{
    $stmt = db()->prepare(
        'DELETE FROM blocks WHERE blocker_id = ? AND blocked_id = ?'
    );
    $stmt->execute([$blockerId, $blockedId]);
}

function list_blocked_users(int $me): array
{
    $stmt = db()->prepare(
        'SELECT u.id, u.username, u.avatar_emoji, u.avatar_color, b.created_at AS blocked_at
           FROM blocks b
           JOIN users u ON u.id = b.blocked_id
          WHERE b.blocker_id = ?
          ORDER BY b.created_at DESC, u.username ASC'
    );
    $stmt->execute([$me]);

    return $stmt->fetchAll();
}

function report_reasons(): array
{
    return [
        'spam' => t('report.reason_spam'),
        'harassment' => t('report.reason_harassment'),
        'scam' => t('report.reason_scam'),
        'other' => t('report.reason_other'),
    ];
}

function report_user(
    int $reporterId,
    int $reportedId,
    string $reason,
    string $details = ''
): int {
    if ($reporterId === $reportedId) {
        throw new InvalidArgumentException(t('chat_request.error_report_self'));
    }
    if (!array_key_exists($reason, report_reasons())) {
        throw new InvalidArgumentException(t('chat_request.error_report_reason'));
    }
    if (find_user_by_id($reportedId) === null) {
        throw new NotFoundException(t('errors.user_not_found'));
    }

    $details = trim($details);
    if (char_length($details) > REPORT_DETAILS_MAX) {
        throw new InvalidArgumentException(t('chat_request.error_report_details_long'));
    }

    $since = gmdate('Y-m-d H:i:s', time() - 3600);
    $stmt = db()->prepare(
        'SELECT COUNT(*) FROM reports WHERE reporter_id = ? AND created_at > ?'
    );
    $stmt->execute([$reporterId, $since]);
    if ((int) $stmt->fetchColumn() >= REPORT_MAX_PER_HOUR) {
        throw new InvalidArgumentException(t('chat_request.error_report_limit'));
    }

    $chat = find_chat_between($reporterId, $reportedId);
    $stmt = db()->prepare(
        'INSERT INTO reports
            (reporter_id, reported_id, chat_id, message_id, reason, details, status, created_at)
         VALUES (?, ?, ?, NULL, ?, ?, \'open\', ?)'
    );
    $stmt->execute([
        $reporterId,
        $reportedId,
        $chat !== null ? (int) $chat['id'] : null,
        $reason,
        $details,
        now_utc(),
    ]);

    return (int) db()->lastInsertId();
}

// --- Stato e permessi della chat -----------------------------------------

/**
 * Regola pura di invio messaggi, testabile senza database.
 * Restituisce null se il messaggio è consentito, altrimenti il motivo del blocco.
 */
function chat_send_denied_reason(
    array $chat,
    int $senderId,
    int $messageCount,
    bool $blocked
): ?string {
    if ($blocked) {
        return t('chat_request.error_blocked_send');
    }

    $a = (int) ($chat['user_a_id'] ?? 0);
    $b = (int) ($chat['user_b_id'] ?? 0);
    if ($senderId !== $a && $senderId !== $b) {
        return t('chat_request.error_not_participant');
    }

    $status = (string) ($chat['status'] ?? '');
    if ($status === 'declined') {
        return t('chat_request.error_request_declined');
    }
    if ($status === 'pending') {
        if ((int) ($chat['requested_by'] ?? 0) !== $senderId) {
            return t('chat_request.error_accept_to_reply');
        }
        if ($messageCount >= PENDING_MESSAGES_MAX) {
            return t('chat_request.error_request_already_sent');
        }

        return null;
    }
    if ($status !== 'accepted') {
        return t('chat_request.error_unavailable');
    }

    return null;
}

function empty_chat_state(): array
{
    return [
        'status' => 'none',
        'is_requester' => false,
        'is_participant' => true,
        'can_send' => true,
        'send_block_reason' => null,
        'can_accept' => false,
        'can_decline' => false,
        'can_cancel' => false,
        'blocked' => false,
        'blocked_by_me' => false,
        'message_count' => 0,
    ];
}

function chat_state_payload(
    array $chat,
    int $userId,
    bool $blocked,
    bool $iBlocked,
    int $messageCount
): array {
    $isParticipant = (int) $chat['user_a_id'] === $userId
        || (int) $chat['user_b_id'] === $userId;
    $status = $blocked ? 'blocked' : (string) $chat['status'];
    $denied = chat_send_denied_reason($chat, $userId, $messageCount, $blocked);
    $pending = !$blocked && (string) $chat['status'] === 'pending';
    $isRequester = (int) $chat['requested_by'] === $userId;

    return [
        'status' => $status,
        'is_requester' => $isRequester,
        'is_participant' => $isParticipant,
        'can_send' => $isParticipant && $denied === null,
        'send_block_reason' => $denied,
        'can_accept' => $pending && $isParticipant && !$isRequester,
        'can_decline' => $pending && $isParticipant && !$isRequester,
        'can_cancel' => $pending && $isParticipant && $isRequester,
        'blocked' => $blocked,
        'blocked_by_me' => $iBlocked,
        'message_count' => $messageCount,
    ];
}

function count_chat_messages(int $chatId): int
{
    $stmt = db()->prepare(
        'SELECT COUNT(*) FROM messages WHERE chat_id = ? AND deleted_at IS NULL AND expired_at IS NULL'
    );
    $stmt->execute([$chatId]);

    return (int) $stmt->fetchColumn();
}

// --- Lettura messaggi, reazioni e ricerca --------------------------------

function message_select_sql(): string
{
    return 'SELECT m.id, m.chat_id, m.user_id, m.reply_to_id, m.sticker, m.content, m.created_at,
                   m.updated_at, m.edited_at, m.deleted_at, m.expires_at, m.expired_at,
                   u.username AS author,
                   r.id AS reply_exists, r.user_id AS reply_user_id, r.content AS reply_content,
                   r.sticker AS reply_sticker, r.deleted_at AS reply_deleted_at,
                   r.expired_at AS reply_expired_at, ru.username AS reply_author
            FROM messages m
            LEFT JOIN users u ON u.id = m.user_id
            LEFT JOIN messages r ON r.id = m.reply_to_id AND r.chat_id = m.chat_id
            LEFT JOIN users ru ON ru.id = r.user_id';
}

function fetch_reactions_for_messages(array $messageIds, int $viewerId): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $messageIds), static fn(int $id): bool => $id > 0)));
    if ($ids === []) {
        return [];
    }

    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $stmt = db()->prepare(
        "SELECT message_id, emoji, COUNT(*) AS cnt,
                MAX(CASE WHEN user_id = ? THEN 1 ELSE 0 END) AS mine,
                MIN(created_at) AS first_at
           FROM message_reactions
          WHERE message_id IN ($placeholders)
          GROUP BY message_id, emoji
          ORDER BY first_at ASC, emoji ASC"
    );
    $stmt->execute(array_merge([$viewerId], $ids));

    $grouped = [];
    foreach ($stmt->fetchAll() as $row) {
        $messageId = (int) $row['message_id'];
        $grouped[$messageId][] = [
            'emoji' => (string) $row['emoji'],
            'count' => (int) $row['cnt'],
            'mine' => (int) $row['mine'] === 1,
        ];
    }

    return $grouped;
}

function map_message_row(array $row, array $reactions, bool $saved = false): array
{
    $isPigeon = $row['user_id'] === null;
    $expired = $row['expired_at'] !== null && $row['expired_at'] !== '';
    $deleted = ($row['deleted_at'] !== null && $row['deleted_at'] !== '') || $expired;
    $sticker = (!$deleted && $row['sticker'] !== null && message_sticker_allowed((string) $row['sticker']))
        ? (string) $row['sticker']
        : null;
    $reply = null;

    if (!empty($row['reply_exists'])) {
        $replyExpired = $row['reply_expired_at'] !== null && $row['reply_expired_at'] !== '';
        $replyDeleted = ($row['reply_deleted_at'] !== null && $row['reply_deleted_at'] !== '') || $replyExpired;
        $replyPigeon = $row['reply_user_id'] === null;
        $replySticker = (!$replyDeleted && $row['reply_sticker'] !== null
            && message_sticker_allowed((string) $row['reply_sticker']))
            ? (string) $row['reply_sticker']
            : null;
        $reply = [
            'id' => (int) $row['reply_exists'],
            'author' => $replyPigeon ? null : (string) $row['reply_author'],
            'is_pigeon' => $replyPigeon,
            'content' => $replyDeleted ? '' : (string) $row['reply_content'],
            'sticker' => $replySticker,
            'is_deleted' => $replyDeleted,
            'is_expired' => $replyExpired,
        ];
    }

    return [
        'id' => (int) $row['id'],
        'author' => $isPigeon ? null : (string) $row['author'],
        'is_pigeon' => $isPigeon,
        'content' => $deleted ? '' : (string) $row['content'],
        'sticker' => $sticker,
        'saved' => $saved,
        'created_at' => utc_to_iso((string) $row['created_at']),
        'edited_at' => (!$deleted && $row['edited_at'] !== null && $row['edited_at'] !== '')
            ? utc_to_iso((string) $row['edited_at'])
            : null,
        'expires_at' => (!$deleted && $row['expires_at'] !== null && $row['expires_at'] !== '')
            ? utc_to_iso((string) $row['expires_at'])
            : null,
        'is_deleted' => $deleted,
        'is_expired' => $expired,
        'reply_to' => $reply,
        'reactions' => $reactions,
    ];
}

function fetch_bookmarked_ids(array $messageIds, int $userId): array
{
    if ($userId <= 0) {
        return [];
    }
    $ids = array_values(array_unique(array_filter(array_map('intval', $messageIds), static fn(int $id): bool => $id > 0)));
    if ($ids === []) {
        return [];
    }
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $stmt = db()->prepare(
        "SELECT message_id FROM message_bookmarks WHERE user_id = ? AND message_id IN ($placeholders)"
    );
    $stmt->execute(array_merge([$userId], $ids));
    $saved = [];
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) {
        $saved[(int) $id] = true;
    }

    return $saved;
}

function map_message_rows(array $rows, int $viewerId): array
{
    if ($rows === []) {
        return [];
    }

    $ids = array_column($rows, 'id');
    $reactions = fetch_reactions_for_messages($ids, $viewerId);
    $saved = fetch_bookmarked_ids($ids, $viewerId);

    return array_map(
        static fn(array $row): array => map_message_row(
            $row,
            $reactions[(int) $row['id']] ?? [],
            isset($saved[(int) $row['id']])
        ),
        $rows
    );
}

/**
 * Ultimi 50 messaggi con since_id = 0 (o intorno a $aroundId), oppure al
 * massimo 100 nuovi.
 */
function fetch_messages(int $chatId, int $sinceId, ?int $aroundId = null, int $viewerId = 0): array
{
    $pdo = db();
    $sql = message_select_sql() . ' WHERE m.chat_id = ? AND m.expired_at IS NULL';

    if ($sinceId > 0) {
        $stmt = $pdo->prepare($sql . ' AND m.id > ? ORDER BY m.id ASC LIMIT 100');
        $stmt->execute([$chatId, $sinceId]);
        $rows = $stmt->fetchAll();
    } elseif ($aroundId !== null && $aroundId > 0) {
        $stmt = $pdo->prepare($sql . ' AND m.id <= ? ORDER BY m.id DESC LIMIT 50');
        $stmt->execute([$chatId, $aroundId]);
        $rows = array_reverse($stmt->fetchAll());
    } else {
        $stmt = $pdo->prepare($sql . ' ORDER BY m.id DESC LIMIT 50');
        $stmt->execute([$chatId]);
        $rows = array_reverse($stmt->fetchAll());
    }

    return map_message_rows($rows, $viewerId);
}

function fetch_changed_messages(int $chatId, string $sinceUtc, int $maxId, int $viewerId): array
{
    if ($maxId <= 0 || $sinceUtc === '') {
        return [];
    }

    $stmt = db()->prepare(
        message_select_sql()
        . ' WHERE m.chat_id = ? AND m.id <= ? AND m.updated_at >= ?'
        . ' ORDER BY m.updated_at ASC, m.id ASC LIMIT 100'
    );
    $stmt->execute([$chatId, $maxId, $sinceUtc]);

    return map_message_rows($stmt->fetchAll(), $viewerId);
}

function fetch_message_for_client(int $chatId, int $messageId, int $viewerId): ?array
{
    $stmt = db()->prepare(message_select_sql() . ' WHERE m.chat_id = ? AND m.id = ? LIMIT 1');
    $stmt->execute([$chatId, $messageId]);
    $rows = $stmt->fetchAll();

    return $rows === [] ? null : map_message_rows($rows, $viewerId)[0];
}

function find_message_in_chat(int $chatId, int $messageId): ?array
{
    $stmt = db()->prepare('SELECT * FROM messages WHERE id = ? AND chat_id = ? LIMIT 1');
    $stmt->execute([$messageId, $chatId]);
    $row = $stmt->fetch();

    return $row ?: null;
}

function send_user_message(
    int $chatId,
    int $userId,
    string $content,
    string $nowSql,
    ?int $replyToId = null,
    ?string $sticker = null,
    ?string $expiresAtSql = null
): int {
    $stmt = db()->prepare(
        'INSERT INTO messages (chat_id, user_id, reply_to_id, sticker, content, created_at, updated_at, expires_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $stmt->execute([$chatId, $userId, $replyToId, $sticker, $content, $nowSql, $nowSql, $expiresAtSql]);

    return (int) db()->lastInsertId();
}

function edit_user_message(int $chatId, int $messageId, int $userId, string $content, string $nowSql): array
{
    $message = find_message_in_chat($chatId, $messageId);
    if ($message === null) {
        throw new NotFoundException(t('chat.error_message_not_found'));
    }
    if (message_removed($message)) {
        throw new InvalidArgumentException(t('chat.error_message_deleted'));
    }
    if ($message['sticker'] !== null) {
        throw new InvalidArgumentException(t('chat.error_sticker_edit'));
    }
    if ($message['user_id'] === null || (int) $message['user_id'] !== $userId) {
        throw new InvalidArgumentException(t('chat.error_not_own_message'));
    }
    if (!message_can_edit($message, $userId, utc_ts($nowSql))) {
        throw new InvalidArgumentException(t('chat.error_edit_window'));
    }

    $stmt = db()->prepare(
        'UPDATE messages SET content = ?, edited_at = ?, updated_at = ? WHERE id = ? AND chat_id = ?'
    );
    $stmt->execute([$content, $nowSql, $nowSql, $messageId, $chatId]);

    return fetch_message_for_client($chatId, $messageId, $userId)
        ?? throw new RuntimeException(t('chat.error_message_not_found'));
}

function delete_user_message(int $chatId, int $messageId, int $userId, string $nowSql): array
{
    $message = find_message_in_chat($chatId, $messageId);
    if ($message === null) {
        throw new NotFoundException(t('chat.error_message_not_found'));
    }
    if (message_removed($message)) {
        throw new InvalidArgumentException(t('chat.error_message_deleted'));
    }
    if ($message['user_id'] === null || (int) $message['user_id'] !== $userId) {
        throw new InvalidArgumentException(t('chat.error_not_own_message'));
    }

    $stmt = db()->prepare(
        'UPDATE messages SET content = \'\', sticker = NULL, edited_at = NULL, deleted_at = ?, updated_at = ?
          WHERE id = ? AND chat_id = ?'
    );
    $stmt->execute([$nowSql, $nowSql, $messageId, $chatId]);
    $deleteReactions = db()->prepare('DELETE FROM message_reactions WHERE message_id = ?');
    $deleteReactions->execute([$messageId]);
    $deletePin = db()->prepare('DELETE FROM chat_pins WHERE message_id = ?');
    $deletePin->execute([$messageId]);

    return fetch_message_for_client($chatId, $messageId, $userId)
        ?? throw new RuntimeException(t('chat.error_message_not_found'));
}

function set_message_reaction(int $chatId, int $messageId, int $userId, string $emoji, string $nowSql): array
{
    $message = find_message_in_chat($chatId, $messageId);
    if ($message === null) {
        throw new NotFoundException(t('chat.error_message_not_found'));
    }
    if (message_removed($message)) {
        throw new InvalidArgumentException(t('chat.error_message_deleted'));
    }
    if (!message_reaction_allowed($emoji)) {
        throw new InvalidArgumentException(t('chat.error_reaction_invalid'));
    }

    $stmt = db()->prepare('SELECT emoji FROM message_reactions WHERE message_id = ? AND user_id = ?');
    $stmt->execute([$messageId, $userId]);
    $existing = $stmt->fetchColumn();

    if ($existing !== false && (string) $existing === $emoji) {
        $delete = db()->prepare('DELETE FROM message_reactions WHERE message_id = ? AND user_id = ?');
        $delete->execute([$messageId, $userId]);
    } else {
        $upsert = db()->prepare(
            'INSERT INTO message_reactions (message_id, user_id, emoji, created_at)
             VALUES (?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE emoji = VALUES(emoji), created_at = VALUES(created_at)'
        );
        $upsert->execute([$messageId, $userId, $emoji, $nowSql]);
    }

    $touch = db()->prepare('UPDATE messages SET updated_at = ? WHERE id = ? AND chat_id = ?');
    $touch->execute([$nowSql, $messageId, $chatId]);

    return fetch_reactions_for_messages([$messageId], $userId)[$messageId] ?? [];
}

function search_chat_messages(int $chatId, string $query): array
{
    $query = trim($query);
    if ($query === '') {
        return [];
    }

    $stmt = db()->prepare(
        'SELECT m.id, m.user_id, m.content, m.created_at, u.username AS author
           FROM messages m
           LEFT JOIN users u ON u.id = m.user_id
          WHERE m.chat_id = ?
            AND m.deleted_at IS NULL
            AND m.expired_at IS NULL
            AND m.content LIKE ? ESCAPE \'!\'
          ORDER BY m.id DESC
          LIMIT ' . MESSAGE_SEARCH_MAX
    );
    $stmt->execute([$chatId, message_search_like($query)]);

    return array_map(static function (array $row): array {
        $isPigeon = $row['user_id'] === null;

        return [
            'id' => (int) $row['id'],
            'author' => $isPigeon ? null : (string) $row['author'],
            'is_pigeon' => $isPigeon,
            'content' => (string) $row['content'],
            'created_at' => utc_to_iso((string) $row['created_at']),
        ];
    }, $stmt->fetchAll());
}

// --- Presenza: digitazione e conferme di lettura --------------------------

function set_typing_state(int $chatId, int $userId, bool $typing, string $nowSql): void
{
    if ($typing) {
        $stmt = db()->prepare(
            'INSERT INTO chat_typing (chat_id, user_id, updated_at) VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE updated_at = VALUES(updated_at)'
        );
        $stmt->execute([$chatId, $userId, $nowSql]);

        if (random_int(1, 20) === 1) {
            $cleanup = db()->prepare('DELETE FROM chat_typing WHERE updated_at < ?');
            $cleanup->execute([gmdate('Y-m-d H:i:s', time() - 300)]);
        }
        return;
    }

    $stmt = db()->prepare('DELETE FROM chat_typing WHERE chat_id = ? AND user_id = ?');
    $stmt->execute([$chatId, $userId]);
}

function is_user_typing(int $chatId, int $userId, int $now): bool
{
    $stmt = db()->prepare(
        'SELECT 1 FROM chat_typing WHERE chat_id = ? AND user_id = ? AND updated_at >= ? LIMIT 1'
    );
    $stmt->execute([$chatId, $userId, gmdate('Y-m-d H:i:s', $now - TYPING_EXPIRY_S)]);

    return (bool) $stmt->fetchColumn();
}

function partner_read_receipt(int $chatId, int $otherId): array
{
    // Una sola query: preferenza dell'altro utente e suo ultimo messaggio letto.
    $stmt = db()->prepare(
        'SELECT u.read_receipts, r.last_read_message_id
           FROM users u
           LEFT JOIN chat_reads r ON r.chat_id = ? AND r.user_id = u.id
          WHERE u.id = ?'
    );
    $stmt->execute([$chatId, $otherId]);
    $row = $stmt->fetch();
    if (!$row || (int) $row['read_receipts'] !== 1) {
        return ['enabled' => false, 'last_read_id' => 0];
    }

    return [
        'enabled' => true,
        'last_read_id' => $row['last_read_message_id'] === null
            ? 0
            : (int) $row['last_read_message_id'],
    ];
}

// --- Effimeri, fissati, salvati e nuovi messaggi -------------------------

function chat_disappearing_seconds(int $chatId): int
{
    $stmt = db()->prepare('SELECT disappearing_seconds FROM chats WHERE id = ?');
    $stmt->execute([$chatId]);
    $seconds = (int) $stmt->fetchColumn();

    return disappearing_option_allowed($seconds) ? $seconds : 0;
}

function set_chat_disappearing(int $chatId, int $seconds): void
{
    if (!disappearing_option_allowed($seconds)) {
        throw new InvalidArgumentException(t('chat.error_disappearing_invalid'));
    }

    $stmt = db()->prepare('UPDATE chats SET disappearing_seconds = ? WHERE id = ?');
    $stmt->execute([$seconds, $chatId]);
}

/**
 * Marca come scaduti i messaggi arrivati a expires_at. Il contenuto viene
 * svuotato; il client li rimuove dalla conversazione quando arrivano in changes.
 */
function expire_due_messages(int $chatId, string $nowSql): void
{
    $select = db()->prepare(
        'SELECT id FROM messages
          WHERE chat_id = ?
            AND expires_at IS NOT NULL
            AND expires_at <= ?
            AND expired_at IS NULL
            AND deleted_at IS NULL
          ORDER BY id ASC
          LIMIT 500'
    );
    $select->execute([$chatId, $nowSql]);
    $ids = array_map('intval', $select->fetchAll(PDO::FETCH_COLUMN));
    if ($ids === []) {
        return;
    }

    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $update = db()->prepare(
        "UPDATE messages
            SET content = '', sticker = NULL, edited_at = NULL, expired_at = ?, updated_at = ?
          WHERE id IN ($placeholders)"
    );
    $update->execute(array_merge([$nowSql, $nowSql], $ids));

    $deleteReactions = db()->prepare("DELETE FROM message_reactions WHERE message_id IN ($placeholders)");
    $deleteReactions->execute($ids);
    $deletePins = db()->prepare("DELETE FROM chat_pins WHERE message_id IN ($placeholders)");
    $deletePins->execute($ids);
}

function pinned_message_payload(int $chatId, int $viewerId): ?array
{
    $stmt = db()->prepare('SELECT message_id FROM chat_pins WHERE chat_id = ? LIMIT 1');
    $stmt->execute([$chatId]);
    $pinnedId = $stmt->fetchColumn();
    if ($pinnedId === false) {
        return null;
    }

    $message = fetch_message_for_client($chatId, (int) $pinnedId, $viewerId);
    if ($message === null || $message['is_deleted'] || $message['is_expired']) {
        $delete = db()->prepare('DELETE FROM chat_pins WHERE chat_id = ?');
        $delete->execute([$chatId]);
        return null;
    }

    return $message;
}

function pin_message(int $chatId, int $messageId, int $userId, string $nowSql): ?array
{
    $message = find_message_in_chat($chatId, $messageId);
    if ($message === null) {
        throw new NotFoundException(t('chat.error_message_not_found'));
    }
    if (message_removed($message)) {
        throw new InvalidArgumentException(t('chat.error_message_deleted'));
    }

    $stmt = db()->prepare(
        'INSERT INTO chat_pins (chat_id, message_id, pinned_by, created_at)
         VALUES (?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE
           message_id = VALUES(message_id),
           pinned_by = VALUES(pinned_by),
           created_at = VALUES(created_at)'
    );
    $stmt->execute([$chatId, $messageId, $userId, $nowSql]);

    return fetch_message_for_client($chatId, $messageId, $userId);
}

function unpin_message(int $chatId): void
{
    $stmt = db()->prepare('DELETE FROM chat_pins WHERE chat_id = ?');
    $stmt->execute([$chatId]);
}

function toggle_message_bookmark(int $chatId, int $messageId, int $userId, string $nowSql): array
{
    $message = find_message_in_chat($chatId, $messageId);
    if ($message === null) {
        throw new NotFoundException(t('chat.error_message_not_found'));
    }
    if (message_removed($message)) {
        throw new InvalidArgumentException(t('chat.error_message_deleted'));
    }

    $stmt = db()->prepare('SELECT 1 FROM message_bookmarks WHERE user_id = ? AND message_id = ?');
    $stmt->execute([$userId, $messageId]);
    if ($stmt->fetchColumn() !== false) {
        $delete = db()->prepare('DELETE FROM message_bookmarks WHERE user_id = ? AND message_id = ?');
        $delete->execute([$userId, $messageId]);
    } else {
        $insert = db()->prepare(
            'INSERT INTO message_bookmarks (user_id, message_id, created_at) VALUES (?, ?, ?)'
        );
        $insert->execute([$userId, $messageId, $nowSql]);
    }

    return fetch_message_for_client($chatId, $messageId, $userId)
        ?? throw new RuntimeException(t('chat.error_message_not_found'));
}

function list_saved_messages(int $userId): array
{
    $stmt = db()->prepare(
        'SELECT m.id, m.user_id, m.content, m.sticker, m.created_at,
                author.username AS author, partner.username AS partner
           FROM message_bookmarks b
           JOIN messages m ON m.id = b.message_id
           JOIN chats c ON c.id = m.chat_id
           LEFT JOIN users author ON author.id = m.user_id
           JOIN users partner
             ON partner.id = CASE WHEN c.user_a_id = ? THEN c.user_b_id ELSE c.user_a_id END
          WHERE b.user_id = ?
            AND m.deleted_at IS NULL
            AND m.expired_at IS NULL
            AND (c.user_a_id = ? OR c.user_b_id = ?)
          ORDER BY b.created_at DESC, m.id DESC
          LIMIT 100'
    );
    $stmt->execute([$userId, $userId, $userId, $userId]);

    return array_map(static function (array $row) use ($userId): array {
        $isPigeon = $row['user_id'] === null;
        return [
            'id' => (int) $row['id'],
            'partner' => (string) $row['partner'],
            'author' => $isPigeon ? null : (string) $row['author'],
            'is_pigeon' => $isPigeon,
            'is_mine' => !$isPigeon && (int) $row['user_id'] === $userId,
            'content' => (string) $row['content'],
            'sticker' => $row['sticker'] !== null && message_sticker_allowed((string) $row['sticker'])
                ? (string) $row['sticker']
                : null,
            'created_at' => utc_to_iso((string) $row['created_at']),
        ];
    }, $stmt->fetchAll());
}

function first_unread_message_id(int $chatId, int $userId): int
{
    $read = db()->prepare('SELECT last_read_message_id FROM chat_reads WHERE chat_id = ? AND user_id = ?');
    $read->execute([$chatId, $userId]);
    $lastRead = $read->fetchColumn();
    $lastReadId = $lastRead === false ? 0 : (int) $lastRead;

    // Ricerca per intervallo su idx_chat_id (chat_id, id): si ferma al primo
    // messaggio non letto senza scorrere tutta la cronologia della chat.
    $stmt = db()->prepare(
        'SELECT id FROM messages FORCE INDEX (idx_chat_id)
          WHERE chat_id = ?
            AND id > ?
            AND deleted_at IS NULL
            AND expired_at IS NULL
            AND (user_id IS NULL OR user_id <> ?)
          ORDER BY id ASC
          LIMIT 1'
    );
    $stmt->execute([$chatId, $lastReadId, $userId]);
    $first = $stmt->fetchColumn();

    return $first === false ? 0 : (int) $first;
}

/**
 * Conversazioni accettate e non bloccate, per la piccionaia.
 */
function list_chats_with_status(int $me): array
{
    $stmt = db()->prepare(
        'SELECT c.id AS chat_id, u.id, u.username, u.avatar_emoji, u.avatar_color,
                p.status AS pigeon_status,
                p.name AS pigeon_name,
                p.personality AS pigeon_personality,
                p.hunger AS pigeon_hunger,
                p.hunger_updated_at AS pigeon_hunger_updated_at,
                (SELECT COUNT(*)
                   FROM messages m
                  WHERE m.chat_id = c.id
                    AND m.deleted_at IS NULL
                    AND m.expired_at IS NULL
                    AND m.id > COALESCE(r.last_read_message_id, 0)
                    AND (m.user_id IS NULL OR m.user_id <> ?)) AS unread,
                COALESCE(
                    (SELECT MAX(m2.created_at)
                       FROM messages m2
                      WHERE m2.chat_id = c.id
                        AND m2.user_id IS NOT NULL
                        AND m2.deleted_at IS NULL
                        AND m2.expired_at IS NULL),
                    c.created_at
                ) AS last_activity
           FROM chats c
           JOIN users u
             ON u.id = CASE WHEN c.user_a_id = ? THEN c.user_b_id ELSE c.user_a_id END
           LEFT JOIN pigeons p ON p.chat_id = c.id
           LEFT JOIN chat_reads r ON r.chat_id = c.id AND r.user_id = ?
          WHERE c.status = \'accepted\'
            AND (c.user_a_id = ? OR c.user_b_id = ?)
            AND NOT EXISTS (
                SELECT 1 FROM blocks b
                 WHERE (b.blocker_id = ? AND b.blocked_id = u.id)
                    OR (b.blocker_id = u.id AND b.blocked_id = ?)
            )
          ORDER BY last_activity DESC, u.username ASC
          LIMIT 100'
    );
    $stmt->execute([$me, $me, $me, $me, $me, $me, $me]);

    return $stmt->fetchAll();
}

/**
 * Richieste ricevute in attesa di risposta.
 */
function list_incoming_requests(int $me): array
{
    $stmt = db()->prepare(
        'SELECT c.id AS chat_id, u.id, u.username, u.avatar_emoji, u.avatar_color,
                c.created_at AS requested_at,
                (SELECT m.content FROM messages m
                  WHERE m.chat_id = c.id AND m.deleted_at IS NULL AND m.expired_at IS NULL
                  ORDER BY m.id ASC LIMIT 1) AS preview
           FROM chats c
           JOIN users u ON u.id = c.requested_by
          WHERE c.status = \'pending\'
            AND c.requested_by <> ?
            AND (c.user_a_id = ? OR c.user_b_id = ?)
            AND NOT EXISTS (
                SELECT 1 FROM blocks b
                 WHERE (b.blocker_id = ? AND b.blocked_id = u.id)
                    OR (b.blocker_id = u.id AND b.blocked_id = ?)
            )
          ORDER BY c.created_at DESC
          LIMIT 50'
    );
    $stmt->execute([$me, $me, $me, $me, $me]);

    return $stmt->fetchAll();
}

/**
 * Richieste inviate e ancora in attesa.
 */
function list_outgoing_requests(int $me): array
{
    $stmt = db()->prepare(
        'SELECT c.id AS chat_id, u.id, u.username, u.avatar_emoji, u.avatar_color,
                c.created_at AS requested_at,
                (SELECT m.content FROM messages m
                  WHERE m.chat_id = c.id AND m.deleted_at IS NULL AND m.expired_at IS NULL
                  ORDER BY m.id ASC LIMIT 1) AS preview
           FROM chats c
           JOIN users u
             ON u.id = CASE WHEN c.user_a_id = ? THEN c.user_b_id ELSE c.user_a_id END
          WHERE c.status = \'pending\'
            AND c.requested_by = ?
            AND (c.user_a_id = ? OR c.user_b_id = ?)
            AND NOT EXISTS (
                SELECT 1 FROM blocks b
                 WHERE (b.blocker_id = ? AND b.blocked_id = u.id)
                    OR (b.blocker_id = u.id AND b.blocked_id = ?)
            )
          ORDER BY c.created_at DESC
          LIMIT 50'
    );
    $stmt->execute([$me, $me, $me, $me, $me, $me]);

    return $stmt->fetchAll();
}

/**
 * Ricerca esatta per username, escludendo se stessi e gli utenti bloccati.
 */
function search_chat_candidate(int $me, string $username): ?array
{
    if ($username === '' || !valid_username($username)) {
        return null;
    }

    $stmt = db()->prepare(
        'SELECT u.id, u.username, u.avatar_emoji, u.avatar_color,
                c.id AS chat_id, c.status AS chat_status, c.requested_by
           FROM users u
           LEFT JOIN chats c
             ON c.user_a_id = LEAST(u.id, ?)
            AND c.user_b_id = GREATEST(u.id, ?)
          WHERE u.username = ?
            AND u.id <> ?
            AND NOT EXISTS (
                SELECT 1 FROM blocks b
                 WHERE (b.blocker_id = ? AND b.blocked_id = u.id)
                    OR (b.blocker_id = u.id AND b.blocked_id = ?)
            )
          LIMIT 1'
    );
    $stmt->execute([$me, $me, $username, $me, $me, $me]);
    $row = $stmt->fetch();

    return $row ?: null;
}

/**
 * Numero di messaggi non letti per ogni conversazione accettata.
 *
 * @return list<array{username: string, unread: int}>
 */
function unread_counts(int $me): array
{
    $stmt = db()->prepare(
        'SELECT u.username,
                (SELECT COUNT(*)
                   FROM messages m
                  WHERE m.chat_id = c.id
                    AND m.deleted_at IS NULL
                    AND m.expired_at IS NULL
                    AND m.id > COALESCE(r.last_read_message_id, 0)
                    AND (m.user_id IS NULL OR m.user_id <> ?)) AS unread
           FROM chats c
           JOIN users u
             ON u.id = CASE WHEN c.user_a_id = ? THEN c.user_b_id ELSE c.user_a_id END
           LEFT JOIN chat_reads r ON r.chat_id = c.id AND r.user_id = ?
          WHERE c.status = \'accepted\'
            AND (c.user_a_id = ? OR c.user_b_id = ?)
            AND NOT EXISTS (
                SELECT 1 FROM blocks b
                 WHERE (b.blocker_id = ? AND b.blocked_id = u.id)
                    OR (b.blocker_id = u.id AND b.blocked_id = ?)
            )'
    );
    $stmt->execute([$me, $me, $me, $me, $me, $me, $me]);

    $result = [];
    foreach ($stmt->fetchAll() as $row) {
        $unread = (int) $row['unread'];
        if ($unread > 0) {
            $result[] = ['username' => (string) $row['username'], 'unread' => $unread];
        }
    }

    return $result;
}

/**
 * Ultimo id di messaggio visibile all'utente nelle chat attive e non bloccate.
 */
function latest_notification_message_id(int $me): int
{
    $stmt = db()->prepare(
        'SELECT c.id
           FROM chats c
           JOIN users partner
             ON partner.id = CASE WHEN c.user_a_id = ? THEN c.user_b_id ELSE c.user_a_id END
          WHERE c.status = \'accepted\'
            AND (c.user_a_id = ? OR c.user_b_id = ?)
            AND NOT EXISTS (
                SELECT 1 FROM blocks b
                 WHERE (b.blocker_id = ? AND b.blocked_id = partner.id)
                    OR (b.blocker_id = partner.id AND b.blocked_id = ?)
            )'
    );
    $stmt->execute([$me, $me, $me, $me, $me]);
    $chatIds = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));

    // MAX(id) con FORCE INDEX su (chat_id, id) è una lookup O(log n) per chat,
    // invece di scorrere tutti i messaggi delle conversazioni dell'utente.
    $maxStmt = db()->prepare(
        'SELECT MAX(id) FROM messages FORCE INDEX (idx_chat_id) WHERE chat_id = ?'
    );
    $latest = 0;
    foreach ($chatIds as $chatId) {
        $maxStmt->execute([$chatId]);
        $id = (int) $maxStmt->fetchColumn();
        if ($id > $latest) {
            $latest = $id;
        }
    }

    return $latest;
}

/**
 * Nuovi messaggi ricevuti dopo $sinceId nelle chat attive e non bloccate,
 * filtrati in base alle preferenze di notifica dell'utente.
 */
function fetch_notification_activity(
    int $me,
    int $sinceId,
    bool $notifyMessages,
    bool $notifyPigeon
): array {
    if (!$notifyMessages && !$notifyPigeon) {
        return [];
    }

    $stmt = db()->prepare(
        'SELECT m.id, m.chat_id, m.user_id, m.content, m.sticker, m.created_at,
                author.username AS author, partner.username AS partner
           FROM messages m
           JOIN chats c ON c.id = m.chat_id
           JOIN users partner
             ON partner.id = CASE WHEN c.user_a_id = ? THEN c.user_b_id ELSE c.user_a_id END
           LEFT JOIN users author ON author.id = m.user_id
          WHERE (c.user_a_id = ? OR c.user_b_id = ?)
            AND c.status = \'accepted\'
            AND m.id > ?
            AND m.deleted_at IS NULL
            AND m.expired_at IS NULL
            AND (m.expires_at IS NULL OR m.expires_at > ?)
            AND (m.user_id IS NULL OR m.user_id <> ?)
            AND NOT EXISTS (
                SELECT 1 FROM blocks b
                 WHERE (b.blocker_id = ? AND b.blocked_id = partner.id)
                    OR (b.blocker_id = partner.id AND b.blocked_id = ?)
            )
          ORDER BY m.id DESC
          LIMIT 50'
    );
    $stmt->execute([$me, $me, $me, $sinceId, now_utc(), $me, $me, $me]);

    $messages = [];
    foreach (array_reverse($stmt->fetchAll()) as $row) {
        $isPigeon = $row['user_id'] === null;
        if ($isPigeon && !$notifyPigeon) {
            continue;
        }
        if (!$isPigeon && !$notifyMessages) {
            continue;
        }
        $sticker = $row['sticker'] !== null && message_sticker_allowed((string) $row['sticker'])
            ? (string) $row['sticker']
            : null;
        $messages[] = [
            'id' => (int) $row['id'],
            'chat_with' => (string) $row['partner'],
            'author' => $isPigeon ? null : (string) $row['author'],
            'is_pigeon' => $isPigeon,
            'content' => (string) $row['content'],
            'sticker' => $sticker,
            'created_at' => utc_to_iso((string) $row['created_at']),
        ];
    }

    return $messages;
}

/**
 * Segna come letti i messaggi fino a $lastMessageId (o fino all'ultimo
 * messaggio della chat se non specificato).
 */
function mark_chat_read(int $chatId, int $userId, ?int $lastMessageId = null): void
{
    if ($lastMessageId === null) {
        $stmt = db()->prepare('SELECT COALESCE(MAX(id), 0) FROM messages WHERE chat_id = ?');
        $stmt->execute([$chatId]);
        $lastMessageId = (int) $stmt->fetchColumn();
    }
    if ($lastMessageId <= 0) {
        return;
    }

    $stmt = db()->prepare(
        'INSERT INTO chat_reads (chat_id, user_id, last_read_message_id, updated_at)
         VALUES (?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE last_read_message_id = GREATEST(last_read_message_id, ?), updated_at = ?'
    );
    $now = now_utc();
    $stmt->execute([$chatId, $userId, $lastMessageId, $now, $lastMessageId, $now]);
}

// --- Anti-spam ------------------------------------------------------------

function account_is_new(int $userId): bool
{
    $stmt = db()->prepare('SELECT created_at FROM users WHERE id = ?');
    $stmt->execute([$userId]);
    $created = $stmt->fetchColumn();
    if ($created === false) {
        return false;
    }

    $ts = strtotime((string) $created . ' UTC');

    return $ts !== false && (time() - $ts) < NEW_ACCOUNT_AGE_S;
}

/**
 * Restituisce il motivo del rate limit oppure null se l'utente può scrivere.
 */
function message_rate_limit_message(int $userId): ?string
{
    $pdo = db();
    $statement = static function (string $sql, int $seconds) use ($pdo, $userId): int {
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$userId, gmdate('Y-m-d H:i:s', time() - $seconds)]);

        return (int) $stmt->fetchColumn();
    };

    if ($statement(
        'SELECT COUNT(*) FROM messages WHERE user_id = ? AND created_at > ?',
        10
    ) >= MESSAGE_MAX_PER_10S) {
        return t('errors.message_rate_limited');
    }

    $hourLimit = account_is_new($userId)
        ? NEW_ACCOUNT_MESSAGES_PER_HOUR
        : MESSAGE_MAX_PER_HOUR;
    if ($statement(
        'SELECT COUNT(*) FROM messages WHERE user_id = ? AND created_at > ?',
        3600
    ) >= $hourLimit) {
        return t('chat_request.rate_hour');
    }

    if ($statement(
        'SELECT COUNT(*) FROM messages WHERE user_id = ? AND created_at > ?',
        86400
    ) >= MESSAGE_MAX_PER_DAY) {
        return t('chat_request.rate_day');
    }

    return null;
}

/**
 * Messaggi utente troppo frequenti: max 20 ogni 10 secondi, più tetti orari
 * e giornalieri.
 */
function message_rate_limited(int $userId): bool
{
    return message_rate_limit_message($userId) !== null;
}

/**
 * Nuove richieste di conversazione nelle ultime 24 ore. Gli account creati da
 * meno di 24 ore hanno un limite più stretto.
 */
function new_contact_rate_limited(int $userId, string $username): bool
{
    $limit = account_is_new($userId)
        ? NEW_ACCOUNT_NEW_CONTACTS_PER_DAY
        : NEW_CONTACT_MAX_PER_DAY;
    $stmt = db()->prepare(
        'SELECT COUNT(*) FROM security_events
          WHERE event = \'chat_request\' AND username = ? AND created_at > ?'
    );
    $stmt->execute([username_slice($username), gmdate('Y-m-d H:i:s', time() - 86400)]);

    return (int) $stmt->fetchColumn() >= $limit;
}
