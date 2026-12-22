<?php
declare(strict_types=1);

require_once __DIR__ . '/i18n.php';

/**
 * Tutta la logica del piccione. Non esiste un processo in background:
 * lo stato (fame, discorsi) viene calcolato al momento della lettura.
 *
 * Le funzioni pure in cima sono testate da tests/run.php.
 */

const HUNGER_STEP = 5;             // punti di fame
const HUNGER_INTERVAL_S = 2400;    // ogni 40 minuti (fame piena in ~13 ore)
const FEED_AMOUNT = 40;
const MAX_HUNGER = 100;
const PIGEON_START_HUNGER = 30;
const PIGEON_MSG_RETENTION_DAYS = 30;
const MESSAGES_PER_CHAT_MAX = 2000;
const PIGEON_MSGS_PER_HOUR = 4;    // tetto orario dei versi spontanei
const PIGEON_MSGS_PER_DAY = 12;    // tetto giornaliero dei versi spontanei
const FEED_MSG_MIN_GAP_S = 120;    // un solo "nom" ogni 2 minuti, anche cliccando più volte

// --- Funzioni pure --------------------------------------------------------

function utc_ts(string $sqlDate): int
{
    return (new DateTimeImmutable($sqlDate, new DateTimeZone('UTC')))->getTimestamp();
}

function current_hunger(array $pigeon, int $now): int
{
    $hunger = max(0, (int) ($pigeon['hunger'] ?? PIGEON_START_HUNGER));
    $updated = $pigeon['hunger_updated_at'] ?? null;

    if ($updated === null || $updated === '') {
        return min(MAX_HUNGER, $hunger);
    }

    $elapsed = $now - utc_ts((string) $updated);
    if ($elapsed <= 0) {
        return min(MAX_HUNGER, $hunger);
    }

    $steps = intdiv($elapsed, HUNGER_INTERVAL_S);

    return min(MAX_HUNGER, $hunger + $steps * HUNGER_STEP);
}

function hunger_after_feed(int $current): int
{
    return max(0, $current - FEED_AMOUNT);
}

function hunger_band(int $hunger): string
{
    if ($hunger >= 80) {
        return 'desperate';
    }
    if ($hunger >= 40) {
        return 'hungry';
    }

    return 'content';
}

function hunger_label(int $hunger): string
{
    if ($hunger >= 80) {
        return t('pigeon.hunger_desperate');
    }
    if ($hunger >= 40) {
        return t('pigeon.hunger_hungry');
    }
    if ($hunger > 0) {
        return t('pigeon.hunger_content');
    }

    return t('pigeon.hunger_full');
}

/**
 * Intervallo (min, max) in secondi tra due versi spontanei.
 * Più fame = più spesso.
 */
function speak_gap_range(string $band): array
{
    return match ($band) {
        'desperate' => [10 * 60, 12 * 60],
        'hungry' => [20 * 60, 25 * 60],
        default => [30 * 60, 40 * 60],
    };
}

/**
 * Intervallo deterministico per un dato ultimo verso: la stessa coppia
 * (fascia, seed) dà sempre lo stesso valore, così il ritmo non dipende
 * dalla frequenza di polling del client.
 */
function speak_gap_seconds(string $band, int $seed): int
{
    [$min, $max] = speak_gap_range($band);
    $span = $max - $min + 1;

    return $min + (abs($seed) % $span);
}

function personality_label(?string $personality): string
{
    $allowed = pigeon_personalities();
    $key = (string) ($personality ?? '');
    if (!in_array($key, $allowed, true)) {
        return t('pigeon.personality_unknown');
    }

    return t('pigeon.personality_' . $key);
}

function pigeon_names(): array
{
    return [
        // Nomi "classici"
        'Archimede', 'Biscotto', 'Cleo', 'Dottie', 'Ernesto',
        'Frittella', 'Gnocchi', 'Orazio', 'Iggy', 'Ginepro',
        'Lenticchia', 'Mortimer', 'Noodle', 'Pretzel', 'Rabarbaro',
        'Vesper', 'Waffle', 'Serse', 'Yolanda', 'Zeppola',
        // Dolci
        'Babà', 'Bignè', 'Brioche', 'Brownie', 'Cannolo',
        'Cheesecake', 'Churro', 'Ciambella', 'Croissant', 'Cupcake',
        'Éclair', 'Gelato', 'Macaron', 'Maritozzo', 'Meringa',
        'Muffin', 'Panettone', 'Panna Cotta', 'Profiterole', 'Sfogliatella',
        'Sorbetto', 'Strudel', 'Tiramisù', 'Torta', 'Zabaione',
    ];
}

function pigeon_personalities(): array
{
    return ['grumpy', 'affectionate', 'chaotic', 'lazy', 'dramatic'];
}

function random_pigeon_name(): string
{
    $names = pigeon_names();

    return $names[random_int(0, count($names) - 1)];
}

function random_pigeon_personality(): string
{
    $personalities = pigeon_personalities();

    return $personalities[random_int(0, count($personalities) - 1)];
}

// --- Aspetto di Pip (colori, occhi, accessori, cibo) ----------------------
// Le varianti colore non vengono spedite come file duplicati: `pip-style.js`
// ricolora a runtime i Lottie base. Qui teniamo solo valori ammessi e le
// regole di normalizzazione, testabili senza database.

function pigeon_colors(): array
{
    return ['grigio', 'bianco', 'nero', 'marrone', 'crema', 'rosa', 'azzurro', 'menta', 'lilla'];
}

function pigeon_eye_colors(): array
{
    return ['arancio', 'giallo', 'verde', 'azzurro', 'blu', 'viola', 'rosa', 'rosso', 'nocciola'];
}

function pigeon_foods(): array
{
    return ['panettone', 'pandoro', 'pane', 'pizza', 'cornetto', 'biscotto', 'mais', 'semi'];
}

/**
 * Un solo accessorio per zona, come previsto dal pacchetto Pip.
 *
 * @return array<string, list<string>>
 */
function pigeon_accessory_zones(): array
{
    return [
        'head' => ['santa_hat', 'baseball_cap', 'beanie', 'crown', 'flower', 'headphones'],
        'face' => ['glasses', 'sunglasses'],
        'neck' => ['scarf', 'bow_tie', 'tie', 'pearls'],
        'feet' => ['shoes', 'skates', 'heels'],
        'bag' => ['mail_bag', 'purse', 'tote'],
    ];
}

function pigeon_accessories(): array
{
    $all = [];
    foreach (pigeon_accessory_zones() as $zone) {
        $all = array_merge($all, $zone);
    }

    return $all;
}

function pigeon_style_defaults(): array
{
    return [
        'color' => 'grigio',
        'eyes' => null,
        'food' => 'panettone',
        'accessories' => [],
    ];
}

/**
 * Normalizza l'aspetto del piccione: valori sconosciuti tornano ai default e
 * viene tenuto al massimo un accessorio per zona.
 *
 * @param array<string, mixed> $input
 * @return array{color:string, eyes:?string, food:string, accessories:list<string>}
 */
function pigeon_normalize_style(array $input): array
{
    $defaults = pigeon_style_defaults();

    $color = is_string($input['color'] ?? null) ? trim($input['color']) : $defaults['color'];
    if (!in_array($color, pigeon_colors(), true)) {
        $color = $defaults['color'];
    }

    $eyes = is_string($input['eyes'] ?? null) ? trim((string) $input['eyes']) : '';
    if ($eyes === '' || !in_array($eyes, pigeon_eye_colors(), true)) {
        $eyes = null;
    }

    $food = is_string($input['food'] ?? null) ? trim($input['food']) : $defaults['food'];
    if (!in_array($food, pigeon_foods(), true)) {
        $food = $defaults['food'];
    }

    $requested = $input['accessories'] ?? [];
    if (is_string($requested)) {
        $requested = array_map('trim', explode(',', $requested));
    }
    if (!is_array($requested)) {
        $requested = [];
    }

    $accessories = [];
    foreach (pigeon_accessory_zones() as $zone => $options) {
        $zoneKey = 'accessory_' . $zone;
        $value = '';
        if (array_key_exists($zoneKey, $input)) {
            $value = is_string($input[$zoneKey]) ? trim((string) $input[$zoneKey]) : '';
        } else {
            foreach ($requested as $item) {
                if (is_string($item) && in_array($item, $options, true)) {
                    $value = $item;
                    break;
                }
            }
        }
        if ($value !== '' && in_array($value, $options, true)) {
            $accessories[] = $value;
        }
    }

    return [
        'color' => $color,
        'eyes' => $eyes,
        'food' => $food,
        'accessories' => $accessories,
    ];
}

/**
 * Legge l'aspetto da una riga di `pigeons` (anche prima della migrazione
 * automatica delle colonne: in quel caso valgono i default).
 *
 * @param array<string, mixed> $pigeon
 * @return array{color:string, eyes:?string, food:string, accessories:list<string>}
 */
function pigeon_style_from_row(array $pigeon): array
{
    return pigeon_normalize_style([
        'color' => $pigeon['color'] ?? null,
        'eyes' => $pigeon['eyes'] ?? null,
        'food' => $pigeon['food'] ?? null,
        'accessories' => $pigeon['accessories'] ?? null,
    ]);
}

/**
 * Crea le colonne dell'aspetto sui database già installati. `schema.sql`
 * le contiene già per le installazioni nuove.
 */
function pigeon_ensure_schema(): void
{
    static $done = false;
    if ($done) {
        return;
    }

    $pdo = db();
    $columns = [];
    $stmt = $pdo->query('SHOW COLUMNS FROM pigeons');
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        if (isset($row['Field'])) {
            $columns[(string) $row['Field']] = true;
        }
    }

    $definitions = [
        'color' => "VARCHAR(16) NOT NULL DEFAULT 'grigio'",
        'eyes' => 'VARCHAR(16) NULL',
        'food' => "VARCHAR(16) NOT NULL DEFAULT 'panettone'",
        'accessories' => 'VARCHAR(255) NULL',
    ];
    foreach ($definitions as $column => $sql) {
        if (isset($columns[$column])) {
            continue;
        }
        try {
            $pdo->exec('ALTER TABLE pigeons ADD COLUMN `' . $column . '` ' . $sql);
        } catch (PDOException $e) {
            // Due richieste possono migrare insieme: la colonna aggiunta
            // dall'altra va bene, altri errori vanno propagati.
            $driverCode = $e->errorInfo[1] ?? null;
            if ($driverCode !== 1060 && $e->getCode() !== '42S21') {
                throw $e;
            }
        }
    }

    $done = true;
}

/**
 * Versi per personalità e fascia di fame: niente frasi, solo suoni da piccione.
 */
function speech_phrases(string $personality, string $band): array
{
    static $bank = [
        'grumpy' => [
            'content' => [
                'coo.',
                'coo... coo.',
                'grr-coo.',
            ],
            'hungry' => [
                'coo coo. coo!',
                'grrr... coo coo.',
                'coo?? coo.',
            ],
            'desperate' => [
                'GRRR-COO-COO!',
                'coo coo coo coo!!',
                'grr... grr... coo!!',
            ],
        ],
        'affectionate' => [
            'content' => [
                'coo coo~',
                'cu-cuuu',
                'coo... coo~',
            ],
            'hungry' => [
                'coo coo coo?',
                'cu-cu-cuuu!',
                'coo... coooo',
            ],
            'desperate' => [
                'COO COO COO!!',
                'cuuuuuu-coo!!',
                'coo coo coo coo!!',
            ],
        ],
        'chaotic' => [
            'content' => [
                'COO?!',
                'coo-coo-CAAW!',
                'coo? coo? coo?',
            ],
            'hungry' => [
                'COO! COO! COO!',
                'ca-ca-coo-coo!',
                'COOOOO?!',
            ],
            'desperate' => [
                'COOCOOCOOCOO!!!',
                'CAAW-COO-CAAW!',
                'COO! COO! COOOOO!',
            ],
        ],
        'lazy' => [
            'content' => [
                '...coo',
                'coooo...',
                'cu... co...',
            ],
            'hungry' => [
                'coo... coo...',
                '...coo? coo...',
                'coooo... coo!',
            ],
            'desperate' => [
                'coo... coo... coo...',
                'cuuu... cooo...',
                '...coo!! ...coo...',
            ],
        ],
        'dramatic' => [
            'content' => [
                'COOOO!',
                'coo... coo...',
                'cu-coo!',
            ],
            'hungry' => [
                'COO COO... COO!',
                'cooooo... coo!',
                'cu-coo-cooo!',
            ],
            'desperate' => [
                'COOOOOOO!!!',
                'coo... COO... COOOO!',
                'CU-COO-AAAH!',
            ],
        ],
    ];

    return $bank[$personality][$band] ?? $bank['chaotic']['content'];
}

function fed_phrases(string $personality): array
{
    static $bank = [
        'grumpy' => ['nom... coo.', 'coo. coo.', 'gulp. grr-coo.'],
        'affectionate' => ['coo~ coo~', 'nom nom... cu-cuuu', 'coo~ coo~ coo~'],
        'chaotic' => ['NOM NOM COO!', 'coo-coo-NOM!', 'COOOOO-nom!'],
        'lazy' => ['nom... coo...', 'coo... nom...', '...nom...'],
        'dramatic' => ['NOM! COOOO!', 'coo... nom... coo!', 'nom-nom... COO!'],
    ];

    return $bank[$personality] ?? $bank['chaotic'];
}

function pick_speech_phrase(string $personality, string $band): string
{
    $phrases = speech_phrases($personality, $band);

    return $phrases[random_int(0, count($phrases) - 1)];
}

function pick_fed_phrase(string $personality): string
{
    $phrases = fed_phrases($personality);

    return $phrases[random_int(0, count($phrases) - 1)];
}

// --- Lettura e stato ------------------------------------------------------

function get_pigeon(int $chatId): ?array
{
    $stmt = db()->prepare('SELECT * FROM pigeons WHERE chat_id = ?');
    $stmt->execute([$chatId]);
    $row = $stmt->fetch();

    return $row ?: null;
}

function pigeon_payload(?array $pigeon, int $me, int $now): ?array
{
    if ($pigeon === null) {
        return null;
    }

    return [
        'status' => (string) $pigeon['status'],
        'requested_by_me' => (int) $pigeon['requested_by'] === $me,
        'name' => $pigeon['name'] !== null ? (string) $pigeon['name'] : null,
        'personality' => $pigeon['personality'] !== null ? (string) $pigeon['personality'] : null,
        'hunger' => current_hunger($pigeon, $now),
        'style' => pigeon_style_from_row($pigeon),
    ];
}

function insert_pigeon_message(int $chatId, string $content, string $nowSql): int
{
    $secondsStmt = db()->prepare('SELECT disappearing_seconds FROM chats WHERE id = ?');
    $secondsStmt->execute([$chatId]);
    $seconds = (int) $secondsStmt->fetchColumn();
    $expiresAt = $seconds > 0
        ? gmdate('Y-m-d H:i:s', utc_ts($nowSql) + $seconds)
        : null;

    $stmt = db()->prepare(
        'INSERT INTO messages (chat_id, user_id, content, created_at, updated_at, expires_at)
         VALUES (?, NULL, ?, ?, ?, ?)'
    );
    $stmt->execute([$chatId, $content, $nowSql, $nowSql, $expiresAt]);

    return (int) db()->lastInsertId();
}

function pigeon_messages_since(int $chatId, int $since): int
{
    $stmt = db()->prepare(
        'SELECT COUNT(*) FROM messages WHERE chat_id = ? AND user_id IS NULL AND created_at >= ?'
    );
    $stmt->execute([$chatId, gmdate('Y-m-d H:i:s', $since)]);

    return (int) $stmt->fetchColumn();
}

/**
 * Forse il piccione parla. Il ritmo dipende dalla fame (intervallo fra i versi)
 * e da due tetti, orario e giornaliero. L'update condizionale evita doppi
 * messaggi quando entrambi gli utenti fanno poll nello stesso istante.
 */
function maybe_pigeon_speak(int $chatId, int $now, ?array $pigeon = null): bool
{
    // Il chiamante può passare il piccione già letto per la risposta, evitando
    // una seconda SELECT identica a ogni polling.
    if ($pigeon === null) {
        $stmt = db()->prepare("SELECT * FROM pigeons WHERE chat_id = ? AND status = 'active'");
        $stmt->execute([$chatId]);
        $pigeon = $stmt->fetch() ?: null;
    }
    if (!$pigeon || (string) ($pigeon['status'] ?? '') !== 'active') {
        return false;
    }
    $pdo = db();

    $hunger = current_hunger($pigeon, $now);
    $band = hunger_band($hunger);

    $lastSpoke = $pigeon['last_spoke_at'] !== null ? (string) $pigeon['last_spoke_at'] : null;

    // Distanza minima dall'ultimo verso, decisa in base alla fame.
    if ($lastSpoke !== null) {
        $last = utc_ts($lastSpoke);
        if ($now - $last < speak_gap_seconds($band, $last)) {
            return false;
        }
    }

    // Tetti orari e giornalieri: la query gira solo quando l'intervallo è scaduto.
    if (pigeon_messages_since($chatId, $now - 3600) >= PIGEON_MSGS_PER_HOUR) {
        return false;
    }
    if (pigeon_messages_since($chatId, $now - 86400) >= PIGEON_MSGS_PER_DAY) {
        return false;
    }

    $nowSql = gmdate('Y-m-d H:i:s', $now);

    $sql = "UPDATE pigeons
            SET last_spoke_at = :now_spoke, hunger = :hunger, hunger_updated_at = :now_hunger
            WHERE id = :id
              AND status = 'active'";
    $params = [
        ':now_spoke' => $nowSql,
        ':hunger' => $hunger,
        ':now_hunger' => $nowSql,
        ':id' => (int) $pigeon['id'],
    ];

    // Vince un solo processo: la condizione replica lo stato appena letto.
    if ($lastSpoke === null) {
        $sql .= ' AND last_spoke_at IS NULL';
    } else {
        $sql .= ' AND last_spoke_at = :last_spoke';
        $params[':last_spoke'] = $lastSpoke;
    }

    $update = $pdo->prepare($sql);
    $update->execute($params);

    if ($update->rowCount() !== 1) {
        return false;
    }

    insert_pigeon_message(
        $chatId,
        pick_speech_phrase((string) $pigeon['personality'], $band),
        $nowSql
    );

    return true;
}

// --- Azioni ---------------------------------------------------------------

function pigeon_lock(PDO $pdo, int $chatId): ?array
{
    $stmt = $pdo->prepare('SELECT * FROM pigeons WHERE chat_id = ? FOR UPDATE');
    $stmt->execute([$chatId]);
    $row = $stmt->fetch();

    return $row ?: null;
}

function pigeon_request(int $chatId, int $me): void
{
    $now = now_utc();

    try {
        $stmt = db()->prepare(
            "INSERT INTO pigeons (chat_id, status, requested_by, hunger, hunger_updated_at, created_at)
             VALUES (?, 'pending', ?, ?, ?, ?)"
        );
        $stmt->execute([$chatId, $me, PIGEON_START_HUNGER, $now, $now]);
    } catch (PDOException $e) {
        if ($e->getCode() === '23000') {
            throw new ConflictException(t('pigeon.conflict_exists'));
        }
        throw $e;
    }
}

function pigeon_accept(int $chatId, int $me): array
{
    $pdo = db();
    $pdo->beginTransaction();

    try {
        $pigeon = pigeon_lock($pdo, $chatId);
        if ($pigeon === null || $pigeon['status'] !== 'pending') {
            throw new ConflictException(t('pigeon.conflict_no_request_accept'));
        }
        if ((int) $pigeon['requested_by'] === $me) {
            throw new ConflictException(t('pigeon.conflict_own_request_accept'));
        }

        $name = random_pigeon_name();
        $personality = random_pigeon_personality();
        $now = now_utc();

        $stmt = $pdo->prepare(
            "UPDATE pigeons
             SET status = 'active', name = ?, personality = ?, hunger = ?,
                 hunger_updated_at = ?, last_spoke_at = ?
             WHERE id = ?"
        );
        $stmt->execute([
            $name, $personality, PIGEON_START_HUNGER, $now, $now, (int) $pigeon['id'],
        ]);

        insert_pigeon_message(
            $chatId,
            pick_speech_phrase($personality, 'content'),
            $now
        );

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    $activePigeon = get_pigeon($chatId)
        ?? throw new RuntimeException(t('pigeon.runtime_not_found_accept'));
    try {
        push_notify_pigeon_coo($chatId, $me);
    } catch (Throwable $e) {
        error_log('[pigeon] push accept: ' . $e->getMessage());
    }

    return $activePigeon;
}

/**
 * @param string $action 'decline' oppure 'cancel'
 */
function pigeon_cancel_request(int $chatId, int $me, string $action): void
{
    $pdo = db();
    $pdo->beginTransaction();

    try {
        $pigeon = pigeon_lock($pdo, $chatId);
        if ($pigeon === null || $pigeon['status'] !== 'pending') {
            throw new ConflictException(t('pigeon.conflict_no_pending'));
        }

        $requestedByMe = (int) $pigeon['requested_by'] === $me;

        if ($action === 'cancel' && !$requestedByMe) {
            throw new ConflictException(t('pigeon.conflict_cancel_only_own'));
        }
        if ($action === 'decline' && $requestedByMe) {
            throw new ConflictException(t('pigeon.conflict_decline_only_other'));
        }

        $stmt = $pdo->prepare('DELETE FROM pigeons WHERE id = ?');
        $stmt->execute([(int) $pigeon['id']]);

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * Aggiorna l'aspetto del piccione attivo della chat.
 *
 * @param array<string, mixed> $input
 */
function pigeon_update_style(int $chatId, array $input): array
{
    $style = pigeon_normalize_style($input);
    pigeon_ensure_schema();

    $pdo = db();
    $pdo->beginTransaction();

    try {
        $pigeon = pigeon_lock($pdo, $chatId);
        if ($pigeon === null || $pigeon['status'] !== 'active') {
            throw new ConflictException(t('pigeon.conflict_no_active_style'));
        }

        $stmt = $pdo->prepare(
            'UPDATE pigeons SET color = ?, eyes = ?, food = ?, accessories = ? WHERE id = ?'
        );
        $stmt->execute([
            $style['color'],
            $style['eyes'],
            $style['food'],
            $style['accessories'] === [] ? null : implode(',', $style['accessories']),
            (int) $pigeon['id'],
        ]);

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    return get_pigeon($chatId) ?? throw new RuntimeException(t('pigeon.runtime_not_found_style'));
}

function pigeon_feed(int $chatId, ?int $actorId = null): array
{
    $pdo = db();
    $pdo->beginTransaction();
    $inserted = false;

    try {
        $pigeon = pigeon_lock($pdo, $chatId);
        if ($pigeon === null || $pigeon['status'] !== 'active') {
            throw new ConflictException(t('pigeon.conflict_no_active_feed'));
        }

        $nowTs = time();
        $now = gmdate('Y-m-d H:i:s', $nowTs);
        $newHunger = hunger_after_feed(current_hunger($pigeon, $nowTs));
        $previousSpoke = $pigeon['last_spoke_at'] !== null ? (string) $pigeon['last_spoke_at'] : null;

        $stmt = $pdo->prepare(
            'UPDATE pigeons SET hunger = ?, hunger_updated_at = ?, last_spoke_at = ? WHERE id = ?'
        );
        $stmt->execute([$newHunger, $now, $now, (int) $pigeon['id']]);

        // Il "nom" non si ripete a raffica se si clicca più volte, e rispetta
        // il tetto giornaliero; la fame scende comunque.
        $tooSoon = $previousSpoke !== null
            && $nowTs - utc_ts($previousSpoke) < FEED_MSG_MIN_GAP_S;
        $atDailyCap = pigeon_messages_since($chatId, $nowTs - 86400) >= PIGEON_MSGS_PER_DAY;

        if (!$tooSoon && !$atDailyCap) {
            insert_pigeon_message(
                $chatId,
                pick_fed_phrase((string) $pigeon['personality']),
                $now
            );
            $inserted = true;
        }

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    $fedPigeon = get_pigeon($chatId) ?? throw new RuntimeException(t('pigeon.runtime_not_found_feed'));
    if ($inserted) {
        try {
            push_notify_pigeon_coo($chatId, $actorId ?? 0);
        } catch (Throwable $e) {
            error_log('[pigeon] push feed: ' . $e->getMessage());
        }
    }

    return $fedPigeon;
}

// --- Manutenzione ---------------------------------------------------------

/**
 * Pulizia opportunistica (circa un poll su 200):
 * - elimina i messaggi del piccione più vecchi di 30 giorni;
 * - riporta la chat corrente a 2.000 messaggi, eliminando prima i versi del
 *   piccione e solo se non bastano i messaggi umani più vecchi.
 */
function maybe_run_maintenance(int $chatId): void
{
    if (random_int(1, 200) !== 1) {
        return;
    }

    $pdo = db();

    $stmt = $pdo->prepare('DELETE FROM messages WHERE user_id IS NULL AND created_at < ?');
    $stmt->execute([gmdate('Y-m-d H:i:s', time() - PIGEON_MSG_RETENTION_DAYS * 86400)]);

    $expiredPurge = $pdo->prepare('DELETE FROM messages WHERE expired_at IS NOT NULL AND expired_at < ?');
    $expiredPurge->execute([gmdate('Y-m-d H:i:s', time() - PIGEON_MSG_RETENTION_DAYS * 86400)]);

    $count = $pdo->prepare('SELECT COUNT(*) FROM messages WHERE chat_id = ?');
    $count->execute([$chatId]);
    $excess = (int) $count->fetchColumn() - MESSAGES_PER_CHAT_MAX;

    if ($excess <= 0) {
        return;
    }

    // Prima i versi del piccione, dal più vecchio.
    $deletePigeon = $pdo->prepare(
        'DELETE FROM messages WHERE chat_id = ? AND user_id IS NULL ORDER BY id ASC LIMIT ' . $excess
    );
    $deletePigeon->execute([$chatId]);
    $excess -= $deletePigeon->rowCount();

    if ($excess <= 0) {
        return;
    }

    // Poi, solo se serve, i messaggi umani più vecchi.
    $deleteOldest = $pdo->prepare(
        'DELETE FROM messages WHERE chat_id = ? ORDER BY id ASC LIMIT ' . $excess
    );
    $deleteOldest->execute([$chatId]);
}
