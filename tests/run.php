<?php
declare(strict_types=1);

/**
 * Test delle funzioni pure. Esecuzione: php tests/run.php
 * Nessuna dipendenza da database, config o PHPUnit.
 */

require_once __DIR__ . '/../src/pigeon.php';
require_once __DIR__ . '/../src/pigeon_art.php';
require_once __DIR__ . '/../src/auth.php';
require_once __DIR__ . '/../src/totp.php';
require_once __DIR__ . '/../src/i18n.php';
require_once __DIR__ . '/../src/chats.php';
require_once __DIR__ . '/../src/admin_stats.php';
require_once __DIR__ . '/../src/push.php';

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

// --- Aspetto di Pip: colori, occhi, accessori, cibo ------------------------

$styleDefaults = pigeon_style_defaults();
check('aspetto di default: grigio, occhi del piumaggio, panettone, nessun accessorio',
    $styleDefaults['color'] === 'grigio'
    && $styleDefaults['eyes'] === null
    && $styleDefaults['food'] === 'panettone'
    && $styleDefaults['accessories'] === []);

$styleNormalized = pigeon_normalize_style([
    'color' => 'menta',
    'eyes' => 'viola',
    'food' => 'pandoro',
    'accessories' => ['beanie', 'glasses', 'crown', 'santa_hat', 'bogus'],
]);
check('normalizzazione: un solo accessorio per zona e valori validi',
    $styleNormalized['color'] === 'menta'
    && $styleNormalized['eyes'] === 'viola'
    && $styleNormalized['food'] === 'pandoro'
    && $styleNormalized['accessories'] === ['beanie', 'glasses']);

$styleByZone = pigeon_normalize_style([
    'color' => 'sconosciuto',
    'eyes' => 'inventato',
    'food' => 'pietra',
    'accessory_head' => 'flower',
    'accessory_face' => '',
    'accessory_neck' => 'scarf',
    'accessory_feet' => 'skates',
    'accessory_bag' => 'tote',
]);
check('normalizzazione: campi per zona e fallback sui valori non validi',
    $styleByZone['color'] === 'grigio'
    && $styleByZone['eyes'] === null
    && $styleByZone['food'] === 'panettone'
    && $styleByZone['accessories'] === ['flower', 'scarf', 'skates', 'tote']);

$styleFromString = pigeon_normalize_style(['accessories' => 'tie,headphones,purse']);
$styleExplicitEmpty = pigeon_normalize_style([
    'accessories' => 'crown',
    'accessory_head' => '',
]);
check('accessori da stringa separata da virgole', $styleFromString['accessories'] === ['headphones', 'tie', 'purse']);
check('zona vuota esplicita rimuove l\'accessorio', $styleExplicitEmpty['accessories'] === []);

$legacyStyle = pigeon_style_from_row(['color' => null, 'eyes' => null, 'food' => null, 'accessories' => null]);
check('riga DB senza colonne look usa i default', $legacyStyle === $styleDefaults);
$savedStyle = pigeon_style_from_row([
    'color' => 'lilla', 'eyes' => 'rossa', 'food' => 'semi', 'accessories' => 'santa_hat,nocciola',
]);
check('riga DB con look valido viene riletta', $savedStyle['color'] === 'lilla'
    && $savedStyle['eyes'] === null
    && $savedStyle['food'] === 'semi'
    && $savedStyle['accessories'] === ['santa_hat']);

$animations = pigeon_lottie_animations();
$animationsOk = true;
foreach ($animations as $animation) {
    if (!is_file(__DIR__ . '/../assets/lottie/pip-' . $animation . '.json')) {
        $animationsOk = false;
    }
}
check('tutte le 15 animazioni Pip sono presenti', count($animations) === 15 && $animationsOk);

$styleKeysOk = true;
$styleKeySuffixes = array_merge(
    array_map(static fn (string $color): string => 'pip.color_' . $color, pigeon_colors()),
    array_map(static fn (string $eye): string => 'pip.eye_' . $eye, pigeon_eye_colors()),
    array_map(static fn (string $food): string => 'pip.food_' . $food, pigeon_foods()),
    array_map(static fn (string $accessory): string => 'pip.acc_' . $accessory, pigeon_accessories()),
    array_map(static fn (string $zone): string => 'nido.style_zone_' . $zone, array_keys(pigeon_accessory_zones())),
    ['nido.style_title', 'nido.style_intro', 'nido.style_color', 'nido.style_eyes',
        'nido.style_eyes_default', 'nido.style_none', 'nido.style_food', 'nido.style_save',
        'nido.flash_style']
);
foreach (['it', 'en'] as $locale) {
    foreach ($styleKeySuffixes as $key) {
        if (t_locale($locale, $key) === $key) {
            $styleKeysOk = false;
        }
    }
}
check('etichette aspetto Pip complete in italiano e inglese', $styleKeysOk);

$stickerKeysOk = true;
foreach (['it', 'en'] as $locale) {
    foreach (MESSAGE_STICKERS as $sticker) {
        if (t_locale($locale, 'sticker.' . $sticker) === 'sticker.' . $sticker) {
            $stickerKeysOk = false;
        }
    }
}
check('etichette sticker complete in italiano e inglese', $stickerKeysOk);

$trimmedStyle = pigeon_normalize_style([
    'color' => ' menta ', 'eyes' => ' viola ', 'food' => ' pizza ',
]);
check('normalizzazione: spazi rimossi da colore, occhi e cibo',
    $trimmedStyle['color'] === 'menta'
    && $trimmedStyle['eyes'] === 'viola'
    && $trimmedStyle['food'] === 'pizza');
check('i nuovi sticker usano le animazioni disponibili',
    message_sticker_allowed('hop') && message_sticker_allowed('eat')
    && message_sticker_allowed('flies-around') && !message_sticker_allowed('boh'));
$stickersSorted = MESSAGE_STICKERS;
$animationsSorted = $animations;
sort($stickersSorted);
sort($animationsSorted);
check('sticker ammessi = animazioni Lottie del pacchetto', $stickersSorted === $animationsSorted);
check('pip-style.js presente per colorare a runtime', is_file(__DIR__ . '/../assets/vendor/pip-style.js'));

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

// --- Web Push -------------------------------------------------------------

check('base64url roundtrip binario', (static function (): bool {
    $data = '';
    for ($i = 0; $i < 256; $i++) {
        $data .= chr($i);
    }
    $encoded = push_base64url_encode($data);

    return !str_contains($encoded, '+') && !str_contains($encoded, '/') && !str_contains($encoded, '=')
        && push_base64url_decode($encoded) === $data;
})());
check('base64url non valido', push_base64url_decode('!!!') === null);

// RFC 5869, Test Case 1
$ikm = str_repeat("\x0b", 22);
$salt = hex2bin('000102030405060708090a0b0c');
$info = hex2bin('f0f1f2f3f4f5f6f7f8f9');
$prk = push_hkdf_extract($salt, $ikm);
$okm = push_hkdf_expand($prk, $info, 42);
check('HKDF extract RFC 5869', bin2hex($prk) === '077709362c2e32df0ddc3f0dc47bba6390b6c73bb50f9c3122ec844ad7c2b3e5');
check('HKDF expand RFC 5869', bin2hex($okm) === '3cb25f25faacd57a90434f64d0362f2a2d2d0a90cf1a5a4c5db02d56ecc4c5bf34007208d5b887185865');

$uaKey = push_generate_ec_key();
$uaPublic = push_ec_public_raw($uaKey);
check('chiave EC pubblica non compressa di 65 byte', is_string($uaPublic) && strlen($uaPublic) === 65 && ord($uaPublic[0]) === 0x04);
check('PEM pubblica creata dalla chiave grezza', push_ec_public_pem($uaPublic ?? '') !== null);

$authSecret = random_bytes(16);
$subscription = [
    'endpoint' => 'https://fcm.googleapis.com/fcm/send/abc123',
    'p256dh' => push_base64url_encode($uaPublic ?? ''),
    'auth' => push_base64url_encode($authSecret),
];
check('sottoscrizione valida accettata', push_valid_subscription(['endpoint' => $subscription['endpoint'], 'keys' => [
    'p256dh' => $subscription['p256dh'],
    'auth' => $subscription['auth'],
]]));
check('endpoint http rifiutato', !push_valid_subscription(['endpoint' => 'http://fcm.googleapis.com/x', 'keys' => [
    'p256dh' => $subscription['p256dh'],
    'auth' => $subscription['auth'],
]]));
check('endpoint localhost rifiutato', !push_valid_subscription(['endpoint' => 'https://localhost/x', 'keys' => [
    'p256dh' => $subscription['p256dh'],
    'auth' => $subscription['auth'],
]]));
check('chiave auth di lunghezza errata rifiutata', !push_valid_subscription(['endpoint' => $subscription['endpoint'], 'keys' => [
    'p256dh' => $subscription['p256dh'],
    'auth' => push_base64url_encode('corta'),
]]));

// Cifratura aes128gcm: verifica decifrando con la chiave privata del browser.
$senderKey = push_generate_ec_key();
$saltBytes = random_bytes(16);
$payloadJson = '{"title":"Ciao","body":"Prova"}';
$encrypted = push_encrypt_payload($subscription, $payloadJson, $saltBytes, $senderKey);
$decryptedOk = false;
if (is_string($encrypted) && strlen($encrypted) > 86 + 16) {
    $saltRead = substr($encrypted, 0, 16);
    $rs = unpack('N', substr($encrypted, 16, 4))[1] ?? 0;
    $idLen = ord($encrypted[20]);
    $asPublic = substr($encrypted, 21, $idLen);
    $rest = substr($encrypted, 21 + $idLen);
    $ciphertext = substr($rest, 0, -16);
    $tag = substr($rest, -16);
    $asPem = push_ec_public_pem($asPublic);
    $ecdh = is_string($asPem) ? openssl_pkey_derive($asPem, $uaKey, 32) : false;
    if (is_string($ecdh)) {
        $prkKey = push_hkdf_extract($authSecret, $ecdh);
        $ikm = push_hkdf_expand($prkKey, "WebPush: info\0" . $uaPublic . $asPublic, 32);
        $prkPayload = push_hkdf_extract($saltRead, $ikm);
        $cek = push_hkdf_expand($prkPayload, "Content-Encoding: aes128gcm\0", 16);
        $nonce = push_hkdf_expand($prkPayload, "Content-Encoding: nonce\0", 12);
        $plain = openssl_decrypt($ciphertext, 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag, '');
        $decryptedOk = $saltRead === $saltBytes && $rs === 4096 && $idLen === 65
            && $asPublic === push_ec_public_raw($senderKey)
            && $plain === $payloadJson . "\x02";
    }
}
check('payload aes128gcm cifrato e decifrabile', $decryptedOk);
check('payload rifiutato con chiave auth invalida', push_encrypt_payload(
    array_merge($subscription, ['auth' => push_base64url_encode('x')]),
    $payloadJson
) === null);

// Firma ECDSA in formato JWS ES256 (R||S da 64 byte).
$probe = 'probe';
openssl_sign($probe, $probeDer, $uaKey, OPENSSL_ALGO_SHA256);
$probeRaw = push_der_to_raw_signature($probeDer);
check('firma DER convertita in R||S da 64 byte', is_string($probeRaw) && strlen($probeRaw) === 64);
check('firma DER malformata rifiutata', push_der_to_raw_signature("\x30\x01\x00") === null);

// Header VAPID: usa chiavi configurate per non toccare il database.
$vapidKey = push_generate_ec_key();
$vapidPublic = push_ec_public_raw($vapidKey) ?? '';
$vapidPrivatePem = push_export_private_key($vapidKey) ?? '';
define('VAPID_PUBLIC_KEY', push_base64url_encode($vapidPublic));
define('VAPID_PRIVATE_KEY', $vapidPrivatePem);
define('VAPID_SUBJECT', 'mailto:test@example.com');
$vapidPublicPem = push_ec_public_pem($vapidPublic) ?? '';
$vapidHeader = push_vapid_header('https://fcm.googleapis.com/fcm/send/abc123');
$vapidOk = false;
if (is_string($vapidHeader) && str_starts_with($vapidHeader, 'vapid t=')) {
    $parts = explode(', k=', substr($vapidHeader, 8), 2);
    $jwt = $parts[0] ?? '';
    $keyPart = $parts[1] ?? '';
    $segments = explode('.', $jwt);
    if (count($segments) === 3 && $keyPart === VAPID_PUBLIC_KEY) {
        $headerJson = json_decode((string) push_base64url_decode($segments[0]), true);
        $claimsJson = json_decode((string) push_base64url_decode($segments[1]), true);
        $rawSig = push_base64url_decode($segments[2]);
        if (is_array($headerJson) && is_array($claimsJson) && is_string($rawSig) && strlen($rawSig) === 64) {
            $r = ltrim(substr($rawSig, 0, 32), "\0");
            $s = ltrim(substr($rawSig, 32, 32), "\0");
            if ($r === '' || (ord($r[0]) & 0x80) !== 0) {
                $r = "\0" . $r;
            }
            if ($s === '' || (ord($s[0]) & 0x80) !== 0) {
                $s = "\0" . $s;
            }
            $seqBody = "\x02" . chr(strlen($r)) . $r . "\x02" . chr(strlen($s)) . $s;
            $der = "\x30" . chr(strlen($seqBody)) . $seqBody;
            $vapidOk = ($headerJson['alg'] ?? '') === 'ES256'
                && ($headerJson['typ'] ?? '') === 'JWT'
                && ($claimsJson['aud'] ?? '') === 'https://fcm.googleapis.com'
                && ($claimsJson['sub'] ?? '') === 'mailto:test@example.com'
                && ($claimsJson['exp'] ?? 0) > time()
                && openssl_verify($segments[0] . '.' . $segments[1], $der, $vapidPublicPem, OPENSSL_ALGO_SHA256) === 1;
        }
    }
}
check('header VAPID JWT ES256 valido', $vapidOk);

check('anteprima testo push compatta gli spazi', push_text_preview("ciao \n  mondo", 20) === 'ciao mondo');
check('anteprima testo push tronca con ellissi', push_text_preview('abcdefghij', 5) === 'abcd…');

// --- Multilingua ----------------------------------------------------------

$itKeys = array_keys(locale_catalog('it'));
$enKeys = array_keys(locale_catalog('en'));
sort($itKeys);
sort($enKeys);
check('stesse chiavi nei cataloghi italiano e inglese', $itKeys === $enKeys);
check('lingua predefinita italiano', current_locale() === 'it');
check('interpolazione segnaposto', t('home.greeting', ['username' => 'Ada']) === 'Ciao, Ada');
check('chiave mancante restituisce la chiave', t('chiave.inesistente') === 'chiave.inesistente');
check('t_locale sceglie la lingua senza cambiare quella corrente', t_locale('en', 'home.greeting', ['username' => 'Ada']) === 'Hi, Ada' && current_locale() === 'it');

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
