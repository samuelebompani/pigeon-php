<?php
declare(strict_types=1);

/**
 * Test delle funzioni pure. Esecuzione: php tests/run.php
 * Nessuna dipendenza da database, config o PHPUnit.
 */

require_once __DIR__ . '/../src/pigeon.php';
require_once __DIR__ . '/../src/auth.php';
require_once __DIR__ . '/../src/totp.php';
require_once __DIR__ . '/../src/i18n.php';
require_once __DIR__ . '/../src/chats.php';
require_once __DIR__ . '/../src/admin_stats.php';

$checks = 0;
$failures = 0;

function check(string $label, bool $condition): void
{
    global $checks, $failures;
    $checks++;

    if ($condition) {
        echo "ok   - {$label}\n";
        return;
    }

    $failures++;
    echo "FAIL - {$label}\n";
}

// --- current_hunger -------------------------------------------------------

$now = 1_800_000_000;

$base = [
    'hunger' => 30,
    'hunger_updated_at' => gmdate('Y-m-d H:i:s', $now),
];

check('fame invariata appena aggiornata', current_hunger($base, $now) === 30);

$oneStep = $base;
$oneStep['hunger_updated_at'] = gmdate('Y-m-d H:i:s', $now - HUNGER_INTERVAL_S);
check('+1 passo dopo un intervallo', current_hunger($oneStep, $now) === 35);

$almostThree = $base;
$almostThree['hunger_updated_at'] = gmdate('Y-m-d H:i:s', $now - (HUNGER_INTERVAL_S * 3 - 1));
check('passi incompleti arrotondati per difetto', current_hunger($almostThree, $now) === 40);

$capped = [
    'hunger' => 95,
    'hunger_updated_at' => gmdate('Y-m-d H:i:s', $now - 86400),
];
check('fame limitata a MAX_HUNGER', current_hunger($capped, $now) === MAX_HUNGER);

$future = $base;
$future['hunger_updated_at'] = gmdate('Y-m-d H:i:s', $now + 3600);
check('timestamp nel futuro non aumenta la fame', current_hunger($future, $now) === 30);

$noTimestamp = ['hunger' => 45, 'hunger_updated_at' => null];
check('senza timestamp torna il valore salvato', current_hunger($noTimestamp, $now) === 45);

// --- Alimentazione --------------------------------------------------------

check('nutrire riduce di FEED_AMOUNT', hunger_after_feed(90) === 50);
check('nutrire non scende sotto zero', hunger_after_feed(25) === 0);
check('nutrire un piccione sazio resta a zero', hunger_after_feed(0) === 0);

// --- Fasce di fame --------------------------------------------------------

check('0 è contento', hunger_band(0) === 'content');
check('39 è contento', hunger_band(39) === 'content');
check('40 è affamato', hunger_band(40) === 'hungry');
check('79 è affamato', hunger_band(79) === 'hungry');
check('80 è disperato', hunger_band(80) === 'desperate');
check('100 è disperato', hunger_band(100) === 'desperate');

// --- Ritmo dei versi ------------------------------------------------------

check('intervallo da tranquillo: 30–40 minuti', speak_gap_range('content') === [1800, 2400]);
check('intervallo da affamato: 20–25 minuti', speak_gap_range('hungry') === [1200, 1500]);
check('intervallo da disperato: 10–12 minuti', speak_gap_range('desperate') === [600, 720]);
check('fascia sconosciuta ricade su tranquillo', speak_gap_range('boh') === [1800, 2400]);

$gapOk = true;
foreach (['content', 'hungry', 'desperate'] as $band) {
    [$min, $max] = speak_gap_range($band);
    for ($i = 0; $i < 50; $i++) {
        $seed = 1_800_000_000 + $i * 12345;
        $gap = speak_gap_seconds($band, $seed);
        if ($gap < $min || $gap > $max || speak_gap_seconds($band, $seed) !== $gap) {
            $gapOk = false;
        }
    }
}
check('intervallo dentro la fascia, stabile a parità di seed', $gapOk);
check('seed negativo gestito', speak_gap_seconds('content', -1) >= 1800);

// --- Etichette ------------------------------------------------------------

check('fame 0: sazio', hunger_label(0) === 'Sazio');
check('fame 39: tranquillo', hunger_label(39) === 'Tranquillo');
check('fame 40: affamato', hunger_label(40) === 'Affamato');
check('fame 80: disperato', hunger_label(80) === 'Disperato');
check('personalità nota tradotta', personality_label('grumpy') === 'Scorbutico');
check('personalità sconosciuta', personality_label('boh') === 'Misterioso');
check('personalità null', personality_label(null) === 'Misterioso');

// --- Frasi ----------------------------------------------------------------

$personalities = pigeon_personalities();
check('cinque personalità', count($personalities) === 5);

$bands = ['content', 'hungry', 'desperate'];
$phraseBanksOk = true;
foreach ($personalities as $personality) {
    foreach ($bands as $band) {
        if (count(speech_phrases($personality, $band)) < 3) {
            $phraseBanksOk = false;
        }
    }
    if (count(fed_phrases($personality)) < 3) {
        $phraseBanksOk = false;
    }
}
check('almeno 3 frasi per personalità e fascia, e per il pasto', $phraseBanksOk);

$picksOk = true;
foreach ($personalities as $personality) {
    foreach ($bands as $band) {
        for ($i = 0; $i < 25; $i++) {
            if (!in_array(pick_speech_phrase($personality, $band), speech_phrases($personality, $band), true)) {
                $picksOk = false;
            }
        }
    }
    for ($i = 0; $i < 25; $i++) {
        if (!in_array(pick_fed_phrase($personality), fed_phrases($personality), true)) {
            $picksOk = false;
        }
    }
}
check('le frasi scelte appartengono alla banca corretta', $picksOk);

check('nomi dei piccioni unici', count(array_unique(pigeon_names())) === count(pigeon_names()));
check('almeno 20 nomi disponibili', count(pigeon_names()) >= 20);

// --- Validazione username -------------------------------------------------

check('"mario" valido', valid_username('mario'));
check('"mario_99" valido', valid_username('mario_99'));
check('3 caratteri validi', valid_username('abc'));
check('20 caratteri validi', valid_username(str_repeat('a', 20)));
check('21 caratteri rifiutati', !valid_username(str_repeat('a', 21)));
check('2 caratteri rifiutati', !valid_username('ab'));
check('spazi rifiutati', !valid_username('mario rossi'));
check('due punti rifiutati (anti dm:a:b)', !valid_username('dm:a:b'));
check('trattino rifiutato', !valid_username('mario-rossi'));
check('newline finale rifiutato', !valid_username("mario\n"));
check('stringa vuota rifiutata', !valid_username(''));

// --- Validazione password -------------------------------------------------

check('8 caratteri validi', valid_password('12345678'));
check('7 caratteri rifiutati', !valid_password('1234567'));
check('72 byte validi', valid_password(str_repeat('a', 72)));
check('73 byte rifiutati', !valid_password(str_repeat('a', 73)));
check('password vuota rifiutata', !valid_password(''));

// --- TOTP e hashing password ----------------------------------------------

$rfcSecret = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ'; // "12345678901234567890"
check('TOTP vettore RFC 6238 (T=59)', totp_code($rfcSecret, 1, 8) === '94287082');
check('TOTP vettore RFC 6238 (T=1111111109)', totp_code($rfcSecret, 37037036, 8) === '07081804');
check('TOTP verifica il passo corrente', totp_verify($rfcSecret, '94287082', 59) === 1);
check('TOTP rifiuta un codice sbagliato', totp_verify($rfcSecret, '000000', 59) === null);
check('TOTP rifiuta un codice non numerico', totp_verify($rfcSecret, 'abcdef', 59) === null);

$roundTrip = base32_decode(base32_encode('pigeon test 123'));
check('base32 andata e ritorno', $roundTrip === 'pigeon test 123');
check('URI otpauth contiene issuer e secret', str_contains(totp_uri($rfcSecret, 'samuele'), 'otpauth://totp/')
    && str_contains(totp_uri($rfcSecret, 'samuele'), 'secret=' . $rfcSecret));
check('codice di recupero normalizzato', recovery_code_normalize('abcd-efgh') === 'ABCDEFGH');
check('8 codici di recupero generati', count(recovery_codes_generate()) === 8);

$hash = hash_password('password-di-prova');
check('hash password verificato', password_verify('password-di-prova', $hash));
check('hash password rifiuta quella sbagliata', !password_verify('password-sbagliata', $hash));

$dummyInfo = password_get_info(dummy_password_hash());
$expectedDummyAlgo = defined('PASSWORD_ARGON2ID') ? 'argon2id' : 'bcrypt';
check('hash dummy usa l\'algoritmo preferito', ($dummyInfo['algoName'] ?? '') === $expectedDummyAlgo);
check('hash dummy non verifica password comuni', !password_verify('password', dummy_password_hash()));

// --- Richieste di conversazione -------------------------------------------

$pendingChat = [
    'user_a_id' => 1,
    'user_b_id' => 2,
    'status' => 'pending',
    'requested_by' => 1,
];
check(
    'richiesta pending: il mittente può inviare il primo messaggio',
    chat_send_denied_reason($pendingChat, 1, 0, false) === null
);
check(
    'richiesta pending: il mittente non può inviare un secondo messaggio',
    chat_send_denied_reason($pendingChat, 1, PENDING_MESSAGES_MAX, false) !== null
);
check(
    'richiesta pending: il destinatario deve accettare prima di rispondere',
    chat_send_denied_reason($pendingChat, 2, 0, false) !== null
);

$acceptedChat = $pendingChat;
$acceptedChat['status'] = 'accepted';
check(
    'chat accettata: entrambi possono scrivere',
    chat_send_denied_reason($acceptedChat, 1, 10, false) === null
        && chat_send_denied_reason($acceptedChat, 2, 10, false) === null
);

$declinedChat = $pendingChat;
$declinedChat['status'] = 'declined';
check(
    'richiesta rifiutata: nessun messaggio consentito',
    chat_send_denied_reason($declinedChat, 1, 0, false) !== null
        && chat_send_denied_reason($declinedChat, 2, 0, false) !== null
);
check(
    'utente bloccato: nessun messaggio consentito',
    chat_send_denied_reason($acceptedChat, 1, 0, true) !== null
);
check(
    'estraneo: non può scrivere nella conversazione',
    chat_send_denied_reason($acceptedChat, 3, 0, false) !== null
);
check('quattro motivi di segnalazione', count(report_reasons()) === 4);

// --- Fase 1 chat: modifica, reazioni, ricerca -----------------------------

check('reazione consentita', message_reaction_allowed('❤️') && !message_reaction_allowed('<script>'));
$recentMessage = [
    'user_id' => 7,
    'created_at' => gmdate('Y-m-d H:i:s', $now - 60),
    'deleted_at' => null,
];
check('messaggio proprio recente modificabile', message_can_edit($recentMessage, 7, $now));
check('messaggio di un altro non modificabile', !message_can_edit($recentMessage, 8, $now));
check('messaggio oltre 15 minuti non modificabile', !message_can_edit($recentMessage, 7, $now + MESSAGE_EDIT_WINDOW_S));
check('messaggio eliminato non modificabile', !message_can_edit(array_merge($recentMessage, ['deleted_at' => gmdate('Y-m-d H:i:s', $now)]), 7, $now));
check('messaggio del piccione non modificabile', !message_can_edit(array_merge($recentMessage, ['user_id' => null]), 7, $now));
check('cancellazione solo dei propri messaggi', message_can_delete($recentMessage, 7)
    && !message_can_delete($recentMessage, 8)
    && !message_can_delete(array_merge($recentMessage, ['deleted_at' => '2026-01-01 00:00:00']), 7));
check('escape LIKE per la ricerca', message_search_like('50%_x!') === '%50!%!_x!!%');

// --- Fase 2 chat: sticker, effimeri ---------------------------------------

check('sticker consentito', message_sticker_allowed('fly') && !message_sticker_allowed('../x'));
check('durata effimeri consentita', disappearing_option_allowed(0)
    && disappearing_option_allowed(3600)
    && !disappearing_option_allowed(42));
check('sticker non modificabile', !message_can_edit(array_merge($recentMessage, ['sticker' => 'coo']), 7, $now));
check('messaggio scaduto non modificabile né cancellabile',
    !message_can_edit(array_merge($recentMessage, ['expired_at' => gmdate('Y-m-d H:i:s', $now)]), 7, $now)
    && !message_can_delete(array_merge($recentMessage, ['expired_at' => gmdate('Y-m-d H:i:s', $now)]), 7)
    && message_removed(['expired_at' => gmdate('Y-m-d H:i:s', $now)]));

check('percentuale arrotondata e limitata', percent_of(1, 3) === 33
    && percent_of(5, 0) === 0
    && percent_of(9, 4) === 100);

// --- Multilingua ----------------------------------------------------------

$itKeys = array_keys(locale_catalog('it'));
$enKeys = array_keys(locale_catalog('en'));
sort($itKeys);
sort($enKeys);
check('stesse chiavi nei cataloghi italiano e inglese', $itKeys === $enKeys);
check('lingua predefinita italiano', current_locale() === 'it');
check('interpolazione segnaposto', t('home.greeting', ['username' => 'Ada']) === 'Ciao, Ada');
check('chiave mancante restituisce la chiave', t('chiave.inesistente') === 'chiave.inesistente');

$previousLocale = $_SESSION['locale'] ?? null;
$_SESSION['locale'] = 'en';
check('inglese: saluto interpolato', t('home.greeting', ['username' => 'Ada']) === 'Hi, Ada');
check('inglese: etichette piccione', hunger_label(40) === 'Hungry' && personality_label('grumpy') === 'Grumpy');
check('inglese: payload JS completo', js_i18n_payload()['locale'] === 'en'
    && isset(js_i18n_payload()['strings']['js.connection_lost'], js_i18n_payload()['strings']['pigeon.personality_lazy']));
if ($previousLocale === null) {
    unset($_SESSION['locale']);
} else {
    $_SESSION['locale'] = $previousLocale;
}

// --- Riepilogo ------------------------------------------------------------

echo "\n{$checks} controlli, {$failures} falliti.\n";
exit($failures === 0 ? 0 : 1);
