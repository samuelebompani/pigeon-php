<?php
declare(strict_types=1);

/**
 * Statistiche aggregate e anonimizzate per la sezione admin.
 *
 * Tutte le query restituiscono solo conteggi: nessun username, contenuto dei
 * messaggi, indirizzo IP o identificativo di singoli utenti.
 */

function percent_of(int $part, int $total): int
{
    if ($total <= 0) {
        return 0;
    }

    return max(0, min(100, (int) round(($part / $total) * 100)));
}

function admin_dashboard_stats(): array
{
    $pdo = db();
    $now = time();
    $since24 = gmdate('Y-m-d H:i:s', $now - 86400);
    $since7 = gmdate('Y-m-d H:i:s', $now - 7 * 86400);
    $since30 = gmdate('Y-m-d H:i:s', $now - 30 * 86400);

    $row = static function (string $sql, array $params = []) use ($pdo): array {
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetch() ?: [];
    };

    $users = $row(
        'SELECT COUNT(*) AS total,
                COALESCE(SUM(created_at >= ?), 0) AS new_24h,
                COALESCE(SUM(created_at >= ?), 0) AS new_7d,
                COALESCE(SUM(created_at >= ?), 0) AS new_30d,
                COALESCE(SUM(totp_enabled = 1), 0) AS two_factor,
                COALESCE(SUM(read_receipts = 0), 0) AS receipts_off
           FROM users',
        [$since24, $since7, $since30]
    );

    $activeUsers = $row(
        'SELECT COUNT(DISTINCT CASE WHEN created_at >= ? THEN user_id END) AS active_7d,
                COUNT(DISTINCT CASE WHEN created_at >= ? THEN user_id END) AS active_30d
           FROM messages
          WHERE user_id IS NOT NULL',
        [$since7, $since30]
    );

    $chats = $row(
        'SELECT COUNT(*) AS total,
                COALESCE(SUM(status = \'accepted\'), 0) AS accepted,
                COALESCE(SUM(status = \'pending\'), 0) AS pending,
                COALESCE(SUM(status = \'declined\'), 0) AS declined
           FROM chats'
    );

    $activeChats = $row(
        'SELECT COUNT(DISTINCT CASE WHEN created_at >= ? THEN chat_id END) AS active_7d,
                COUNT(DISTINCT CASE WHEN created_at >= ? THEN chat_id END) AS active_30d
           FROM messages',
        [$since7, $since30]
    );

    $messages = $row(
        'SELECT COUNT(*) AS total,
                COALESCE(SUM(user_id IS NOT NULL), 0) AS human,
                COALESCE(SUM(user_id IS NULL), 0) AS pigeon,
                COALESCE(SUM(sticker IS NOT NULL), 0) AS stickers,
                COALESCE(SUM(reply_to_id IS NOT NULL), 0) AS replies,
                COALESCE(SUM(edited_at IS NOT NULL), 0) AS edited,
                COALESCE(SUM(expires_at IS NOT NULL), 0) AS ephemeral,
                COALESCE(SUM(created_at >= ?), 0) AS last_24h,
                COALESCE(SUM(created_at >= ?), 0) AS last_7d,
                COALESCE(SUM(created_at >= ?), 0) AS last_30d,
                COALESCE(SUM(deleted_at IS NOT NULL OR expired_at IS NOT NULL), 0) AS removed,
                COALESCE(ROUND(AVG(CASE
                    WHEN user_id IS NOT NULL AND deleted_at IS NULL AND expired_at IS NULL
                    THEN CHAR_LENGTH(content)
                END), 0), 0) AS avg_length
           FROM messages',
        [$since24, $since7, $since30]
    );

    $pigeons = $row(
        'SELECT COUNT(*) AS total,
                COALESCE(SUM(status = \'active\'), 0) AS active,
                COALESCE(SUM(status = \'pending\'), 0) AS pending
           FROM pigeons'
    );

    // Solo i nomi dei piccioni: nessun dato sugli utenti che li hanno adottati.
    $pigeonNames = [];
    $nameStmt = $pdo->query(
        "SELECT DISTINCT name
           FROM pigeons
          WHERE status = 'active' AND name IS NOT NULL AND name <> ''
          ORDER BY name ASC"
    );
    foreach ($nameStmt->fetchAll() as $item) {
        $pigeonNames[] = (string) $item['name'];
    }

    $safety = $row(
        'SELECT
            (SELECT COUNT(*) FROM blocks) AS blocks,
            (SELECT COUNT(*) FROM reports) AS reports_total,
            (SELECT COUNT(*) FROM reports WHERE status = \'open\') AS reports_open,
            (SELECT COUNT(*) FROM reports WHERE status = \'reviewed\') AS reports_reviewed,
            (SELECT COUNT(*) FROM reports WHERE status = \'dismissed\') AS reports_dismissed,
            (SELECT COUNT(*) FROM message_reactions) AS reactions,
            (SELECT COUNT(*) FROM chat_pins) AS pins,
            (SELECT COUNT(*) FROM message_bookmarks) AS bookmarks,
            (SELECT COUNT(*) FROM security_events WHERE created_at >= ?) AS security_events_30d,
            (SELECT COUNT(*) FROM login_attempts WHERE created_at >= ?) AS login_failures_30d',
        [$since30, $since30]
    );

    $personalityCounts = [];
    $stmt = $pdo->query(
        "SELECT personality, COUNT(*) AS cnt
           FROM pigeons
          WHERE status = 'active' AND personality IS NOT NULL
          GROUP BY personality"
    );
    foreach ($stmt->fetchAll() as $item) {
        $personalityCounts[(string) $item['personality']] = (int) $item['cnt'];
    }
    $personalities = [];
    foreach (pigeon_personalities() as $personality) {
        $personalities[] = [
            'key' => $personality,
            'label' => personality_label($personality),
            'count' => $personalityCounts[$personality] ?? 0,
        ];
    }

    $stickerCounts = [];
    $stickerStmt = $pdo->query(
        'SELECT sticker, COUNT(*) AS cnt FROM messages WHERE sticker IS NOT NULL GROUP BY sticker'
    );
    foreach ($stickerStmt->fetchAll() as $item) {
        $stickerCounts[(string) $item['sticker']] = (int) $item['cnt'];
    }
    $stickers = [];
    foreach (MESSAGE_STICKERS as $sticker) {
        $stickers[] = [
            'key' => $sticker,
            'label' => message_sticker_label($sticker),
            'count' => $stickerCounts[$sticker] ?? 0,
        ];
    }

    $reportsByReason = [];
    $reasonStmt = $pdo->query('SELECT reason, COUNT(*) AS cnt FROM reports GROUP BY reason');
    foreach ($reasonStmt->fetchAll() as $item) {
        $reportsByReason[(string) $item['reason']] = (int) $item['cnt'];
    }
    $reportReasons = [];
    foreach (report_reasons() as $key => $label) {
        $reportReasons[] = [
            'key' => $key,
            'label' => $label,
            'count' => $reportsByReason[$key] ?? 0,
        ];
    }

    $eventStmt = $pdo->prepare(
        'SELECT event, COUNT(*) AS cnt
           FROM security_events
          WHERE created_at >= ?
          GROUP BY event
          ORDER BY cnt DESC, event ASC'
    );
    $eventStmt->execute([$since30]);
    $securityEvents = [];
    foreach ($eventStmt->fetchAll() as $item) {
        $securityEvents[] = [
            'key' => (string) $item['event'],
            'count' => (int) $item['cnt'],
        ];
    }

    $int = static fn(array $data, string $key): int => (int) ($data[$key] ?? 0);

    $acceptedChats = $int($chats, 'accepted');
    $messagesTotal = $int($messages, 'total');
    $activePigeons = $int($pigeons, 'active');

    return [
        'users' => [
            'total' => $int($users, 'total'),
            'new_24h' => $int($users, 'new_24h'),
            'new_7d' => $int($users, 'new_7d'),
            'new_30d' => $int($users, 'new_30d'),
            'two_factor' => $int($users, 'two_factor'),
            'receipts_off' => $int($users, 'receipts_off'),
        ],
        'active_users' => [
            '7d' => $int($activeUsers, 'active_7d'),
            '30d' => $int($activeUsers, 'active_30d'),
        ],
        'chats' => [
            'total' => $int($chats, 'total'),
            'accepted' => $acceptedChats,
            'pending' => $int($chats, 'pending'),
            'declined' => $int($chats, 'declined'),
            'active_7d' => $int($activeChats, 'active_7d'),
            'active_30d' => $int($activeChats, 'active_30d'),
            'acceptance_rate' => percent_of($acceptedChats, $int($chats, 'total')),
            'avg_messages' => $acceptedChats > 0 ? (int) round($messagesTotal / $acceptedChats) : 0,
        ],
        'messages' => [
            'total' => $messagesTotal,
            'human' => $int($messages, 'human'),
            'pigeon' => $int($messages, 'pigeon'),
            'stickers' => $int($messages, 'stickers'),
            'replies' => $int($messages, 'replies'),
            'edited' => $int($messages, 'edited'),
            'ephemeral' => $int($messages, 'ephemeral'),
            'last_24h' => $int($messages, 'last_24h'),
            'last_7d' => $int($messages, 'last_7d'),
            'last_30d' => $int($messages, 'last_30d'),
            'removed' => $int($messages, 'removed'),
            'avg_length' => $int($messages, 'avg_length'),
        ],
        'pigeons' => [
            'total' => $int($pigeons, 'total'),
            'active' => $activePigeons,
            'pending' => $int($pigeons, 'pending'),
            'adoption_rate' => percent_of($activePigeons, $acceptedChats),
            'names' => $pigeonNames,
            'hunger' => admin_pigeon_hunger_distribution(),
        ],
        'interactions' => [
            'reactions' => $int($safety, 'reactions'),
            'pins' => $int($safety, 'pins'),
            'bookmarks' => $int($safety, 'bookmarks'),
        ],
        'safety' => [
            'blocks' => $int($safety, 'blocks'),
            'reports_total' => $int($safety, 'reports_total'),
            'reports_open' => $int($safety, 'reports_open'),
            'reports_reviewed' => $int($safety, 'reports_reviewed'),
            'reports_dismissed' => $int($safety, 'reports_dismissed'),
            'security_events_30d' => $int($safety, 'security_events_30d'),
            'login_failures_30d' => $int($safety, 'login_failures_30d'),
        ],
        'personalities' => $personalities,
        'stickers' => $stickers,
        'report_reasons' => $reportReasons,
        'security_events' => $securityEvents,
    ];
}

/**
 * Distribuzione aggregata delle personalità e della fame dei piccioni attivi.
 */
function admin_pigeon_hunger_distribution(): array
{
    $stmt = db()->query("SELECT hunger, hunger_updated_at FROM pigeons WHERE status = 'active'");
    $now = time();
    $counts = ['content' => 0, 'hungry' => 0, 'desperate' => 0];
    $total = 0;
    $sum = 0;

    foreach ($stmt->fetchAll() as $row) {
        $hunger = current_hunger($row, $now);
        $band = hunger_band($hunger);
        $counts[$band] = ($counts[$band] ?? 0) + 1;
        $sum += $hunger;
        $total++;
    }

    $labels = [
        'content' => t('pigeon.hunger_content'),
        'hungry' => t('pigeon.hunger_hungry'),
        'desperate' => t('pigeon.hunger_desperate'),
    ];
    $bands = [];
    foreach (['content', 'hungry', 'desperate'] as $band) {
        $bands[] = [
            'key' => $band,
            'label' => $labels[$band],
            'count' => $counts[$band] ?? 0,
        ];
    }

    return [
        'total' => $total,
        'avg_hunger' => $total > 0 ? (int) round($sum / $total) : 0,
        'bands' => $bands,
    ];
}

/**
 * Andamento aggregato dei messaggi negli ultimi $days giorni (UTC).
 *
 * @return list<array{date: string, timestamp: int, human: int, pigeon: int, total: int}>
 */
function admin_messages_daily(int $days = 14): array
{
    $days = max(1, min(90, $days));
    $today = strtotime(gmdate('Y-m-d') . ' 00:00:00 UTC');
    $startDay = gmdate('Y-m-d', $today - ($days - 1) * 86400);

    $stmt = db()->prepare(
        'SELECT DATE(created_at) AS day, COUNT(*) AS total,
                COALESCE(SUM(user_id IS NOT NULL), 0) AS human,
                COALESCE(SUM(user_id IS NULL), 0) AS pigeon
           FROM messages
          WHERE created_at >= ?
          GROUP BY DATE(created_at)'
    );
    $stmt->execute([$startDay . ' 00:00:00']);

    $byDay = [];
    foreach ($stmt->fetchAll() as $row) {
        $byDay[(string) $row['day']] = [
            'human' => (int) $row['human'],
            'pigeon' => (int) $row['pigeon'],
            'total' => (int) $row['total'],
        ];
    }

    $out = [];
    for ($i = $days - 1; $i >= 0; $i--) {
        $ts = $today - $i * 86400;
        $day = gmdate('Y-m-d', $ts);
        $entry = $byDay[$day] ?? ['human' => 0, 'pigeon' => 0, 'total' => 0];
        $out[] = [
            'date' => $day,
            'timestamp' => $ts,
            'human' => $entry['human'],
            'pigeon' => $entry['pigeon'],
            'total' => $entry['total'],
        ];
    }

    return $out;
}

/**
 * Andamento aggregato delle nuove registrazioni negli ultimi $days giorni (UTC).
 *
 * @return list<array{date: string, timestamp: int, count: int}>
 */
function admin_users_daily(int $days = 14): array
{
    $days = max(1, min(90, $days));
    $today = strtotime(gmdate('Y-m-d') . ' 00:00:00 UTC');
    $startDay = gmdate('Y-m-d', $today - ($days - 1) * 86400);

    $stmt = db()->prepare(
        'SELECT DATE(created_at) AS day, COUNT(*) AS total
           FROM users
          WHERE created_at >= ?
          GROUP BY DATE(created_at)'
    );
    $stmt->execute([$startDay . ' 00:00:00']);

    $byDay = [];
    foreach ($stmt->fetchAll() as $row) {
        $byDay[(string) $row['day']] = (int) $row['total'];
    }

    $out = [];
    for ($i = $days - 1; $i >= 0; $i--) {
        $ts = $today - $i * 86400;
        $day = gmdate('Y-m-d', $ts);
        $out[] = [
            'date' => $day,
            'timestamp' => $ts,
            'count' => $byDay[$day] ?? 0,
        ];
    }

    return $out;
}
