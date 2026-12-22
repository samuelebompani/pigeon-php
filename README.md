# Pigeon (PHP)

Chat privata 1:1 con un piccione virtuale condiviso. Riscrittura in **PHP 8.1+ e MySQL/MariaDB** della versione Elixir/Phoenix: niente framework, niente Composer, niente WebSocket. Pensata per un hosting condiviso classico (Apache + FTP + phpMyAdmin).

## Funzioni

- Registrazione e login con username e password (Argon2id, con fallback bcrypt).
- **Autenticazione a due fattori (TOTP)** con app di autenticazione e codici di recupero monouso;
  opzione "ricordami su questo dispositivo" per 30 giorni, revocabile dal profilo.
- Home con ricerca esatta per username, richieste di conversazione in arrivo/inviate,
  elenco delle conversazioni attive, anteprima del nido e **badge dei messaggi non letti**.
- Chat 1:1 aggiornata con polling ogni 2,5 secondi, con bolle in stile app di
  messaggistica e un nido compatto in cima alla conversazione.
- **Conversazione**: risposte con citazione, reazioni emoji, modifica entro 15 minuti,
  eliminazione per tutti, conferme di lettura (disattivabili dal profilo), "sta scrivendo…",
  formattazione base (`**grassetto**`, `*corsivo*`, `` `codice` ``, `~barrato~`), link
  cliccabili, ricerca nella chat con salto al messaggio e bozze locali.
- **Fase 2 chat**: sticker animati di Pip, messaggi effimeri con durata per chat,
  messaggio fissato in cima, messaggi salvati personali, divisore "Nuovi messaggi" e
  elenco dei dispositivi fidati con revoca singola dal profilo.
- **Notifiche Web Push reali** per nuovi messaggi, richieste di chat, versi del piccione e
  promemoria "piccione affamato", anche con l'app completamente chiusa (con fallback al
  polling del browser nelle schede aperte).
- Adozione condivisa di un piccione: richiesta, accettazione, rifiuto, annullamento.
- Piccione **Pip** animato con Lottie: 15 animazioni (fermo, cammina, becca, tuba, vola, si gira,
  saltella, dorme, felice, balla, legge, triste, pattina, mangia e "vola e ritorna"), nome e
  personalità casuali, fame che cresce col tempo, nutrimento e versi spontanei. Niente frasi
  umane: solo versi da piccione.
- **Aspetto personalizzabile di Pip**: piumaggio (9 colori), occhi (9 colori), un accessorio per
  zona (testa, viso, collo, zampe, borsa) e cibo preferito tra 8 cibi. La scelta è condivisa
  dalla coppia e colora/veste Pip a runtime in chat e nel nido, senza spedire varianti dei file.
- Pagina **Il nido** dedicata al piccione, con cura dell'aspetto, e pannello compatto nella chat.
- **Profilo** con cambio username, cambio password, avatar personalizzato, preferenze notifiche,
  sicurezza/2FA, utenti bloccati ed eliminazione dell'account.
- **Multilingua**: italiano (predefinito) e inglese, con selettore in ogni pagina; testi
  dell'interfaccia, messaggi API e stringhe JavaScript tradotti.
- **Sezione admin** (`admin.php`, solo utenti con `users.is_admin = 1`): statistiche
  anonimizzate e aggregate su utenti, conversazioni, messaggi, piccioni, trend ultimi
  14 giorni, personalità e sicurezza/moderazione. Nessun username, contenuto o IP.
- Hardening: CSP, header di sicurezza, timeout e rotazione di sessione, rate limit su login,
  registrazione e codici 2FA, CSRF, prepared statement.
- Font locali (Inter, Space Grotesk, Space Mono): nessuna richiesta a CDN esterni.
- **PWA installabile**: manifest, icone, service worker, pagina offline e prompt di
  installazione (Android/desktop con prompt nativo, iOS con istruzioni "Aggiungi a Home").

## Design

L'interfaccia riprende i canoni delle app di messaggistica — elenco delle
corrispondenze, bolle, composer fisso — ma mette il piccione al centro: la home ha
una vetrina dedicata al volatile, la chat un pannello-nido compatto e la pagina
**Il nido** un ritratto animato con fame, personalità e versi. La palette è quella
del piccione stesso: ardesia, verde iridescente, viola del collo e arancio del becco,
su un fondo cielo chiaro. Il layout è a due colonne su desktop e a colonna singola
su mobile; i contrasti sono verificati e i font restano locali.

## Multilingua

L'interfaccia è disponibile in **italiano** (predefinito) e **inglese**. Il selettore
`IT`/`EN` compare nella barra di navigazione, nella testata della chat e nelle pagine di
accesso; la scelta viene salvata in sessione e nel cookie `pigeon_lang` (30 giorni) e
resta attiva anche dopo login, logout o cambio pagina. Si può forzare la lingua anche
con `?lang=en` / `?lang=it` nell'URL.

- `src/i18n.php` espone `t()`, `current_locale()`, `locale_toggle_html()` e
  `js_i18n_payload()`; il bootstrap applica la lingua prima di qualsiasi output.
- I testi sono in `src/lang/it.php` e `src/lang/en.php` (stesse chiavi, verificate dai
  test). Le stringhe dinamiche di `assets/app.js` arrivano dal meta `pigeon-i18n`
  generato da `js_i18n_payload()`.
- Anche i messaggi delle API e degli errori di validazione usano `t()`, quindi seguono
  la lingua della sessione. Per aggiungere una lingua: crea
  `src/lang/<codice>.php` con le stesse chiavi, aggiungila a `supported_locales()` e
  ricontrolla i test.

## Struttura

```
index.php            home (richiede login)
admin.php            sezione admin: statistiche aggregate e anonimizzate (solo is_admin)
login.php            form + gestione login
register.php         form + gestione registrazione
logout.php           solo POST, con CSRF
chat.php             chat (?with=username)
nido.php             pagina dedicata al piccione (?with=username)
profile.php          profilo: username, password, avatar, notifiche, eliminazione
manifest.php         Web App Manifest della PWA (percorsi basati su BASE_URL)
sw.js                service worker: cache delle risorse statiche e fallback offline
offline.html         pagina mostrata quando si naviga senza rete
api/messages.php     GET poll/ricerca / POST invio, modifica, elimina, reazioni
api/typing.php       POST stato "sta scrivendo..."
api/pigeon.php       POST request|accept|decline|cancel|feed|style
api/notifications.php  conteggi dei messaggi non letti
api/push.php         configurazione VAPID, subscribe/unsubscribe e notifica di prova
cron/pigeon-reminders.php  cron: versi del piccione e promemoria piccione affamato
cron/vapid-keys.php  generatore facoltativo di chiavi VAPID per config.php
assets/app.js        polling, rendering, notifiche push, pannello piccione, QR e volo
assets/style.css     tutto lo stile
assets/fonts/        font locali e relative licenze
assets/vendor/       qrcode-generator e lottie-web locali (MIT), pip-style.js per colorare Pip
assets/lottie/       le 15 animazioni Lottie base di Pip (JSON, colorate a runtime da pip-style.js)
assets/pip.svg       simbolo di Pip come fallback statico senza JavaScript
assets/favicon.svg   favicon di Pip (icona app su sfondo giallo)
assets/favicon-32.png e assets/apple-touch-icon.png  fallback e icona iOS
assets/icon-192.png, assets/icon-512.png, assets/icon-maskable-512.png  icone PWA
src/bootstrap.php    sessione, config, PDO, helper, error handler
src/i18n.php         multilingua: lingua corrente, t(), selettore, payload JS
src/lang/            cataloghi it.php e en.php
src/security.php     header, timeout di sessione, rate limit, flusso 2FA
src/totp.php         TOTP RFC 6238 e codici di recupero (funzioni pure)
src/auth.php         login, registrazione, validazione, rate limit, profilo
src/chats.php        richieste, blocchi, segnalazioni, messaggi, reazioni, ricerca, typing
src/admin_stats.php  query aggregate per le statistiche anonimizzate dell'admin
src/pigeon.php       logica e versi del piccione
src/pigeon_art.php   markup del piccione, Lottie, piccionaia e uovo
src/push.php         Web Push: crittografia aes128gcm, VAPID, invio e promemoria
src/views/           header, footer, topbar e menu sicurezza/privacy della chat
config.sample.php    modello di configurazione
docker-compose.yml   MySQL 8 locale (solo database)
.env.example         variabili per docker compose
schema.sql           schema completo del database (unico file, nessuna migrazione separata)
tests/run.php        test delle funzioni pure
```

## Installazione

1. **Database**: crea un database MySQL dal pannello e importa `schema.sql` con phpMyAdmin
   (oppure `mysql -u utente -p nome_db < schema.sql`).
2. **Configurazione**: copia `config.sample.php` in `config.php` e compila host, porta, nome
   database, utente, password e `BASE_URL` (`''` se l'app è nella radice del sito,
   `'/pigeon'` se è in una sottocartella).
3. **Upload**: carica tutti i file via FTP. Se l'hosting lo permette, tieni `src/` e
   `config.php` fuori dalla document root; altrimenti il `.htaccess` incluso li protegge.
4. **Verifica**: apri `https://tuodominio.it/src/bootstrap.php` e
   `https://tuodominio.it/config.php`: devono restituire **403**.
5. **HTTPS**: attiva un certificato (es. Let's Encrypt dal pannello) e decommenta il blocco
   di redirect HTTPS in `.htaccess`.

Requisiti PHP: `pdo_mysql`, `mbstring` consigliato. `display_errors` è disattivato quando
`APP_DEBUG` è `false`; gli errori finiscono nel log del server.

### Schema del database

Lo schema è consolidato in un unico file `schema.sql`: non ci sono migrazioni separate.
Per una nuova installazione importalo con phpMyAdmin o `mysql -u utente -p nome_db <
schema.sql`. Per ripartire da zero in sviluppo, ricrea le tabelle e reimporta lo stesso
file.

Se aggiorni un database già esistente, aggiungi gli indici più recenti per tenere veloci
le chat lunghe:

```sql
ALTER TABLE messages
  ADD KEY idx_messages_chat_created (chat_id, created_at),
  ADD KEY idx_messages_expired (expired_at);
```

### Sezione admin

Gli utenti con `users.is_admin = 1` vedono il link **Admin** nella barra di navigazione e
possono aprire `admin.php`. Per promuovere un amministratore:

```sql
UPDATE users SET is_admin = 1 WHERE username = 'samuele';
```

La dashboard è divisa in sezioni con navigazione rapida (panoramica, utenti, conversazioni,
messaggi, nidi e piccioni, sicurezza) e mostra solo **statistiche anonimizzate e aggregate**
(nessun username, contenuto dei messaggi, IP o identificativo utente): utenti
registrati/attivi, 2FA, conversazioni per stato, messaggi umani/piccione/sticker, andamenti
degli ultimi 14 giorni per messaggi e registrazioni, fame, personalità e nomi dei piccioni,
blocchi, segnalazioni per motivo ed eventi di sicurezza per tipo. Gli utenti non
amministratori ricevono un errore 403.

### Anti-spam e richieste di conversazione

- La piccionaia mostra solo le conversazioni accettate e non bloccate; per iniziare si
  cerca uno username esatto dalla home.
- Il primo messaggio apre una richiesta: il mittente può inviare un solo biglietto di
  presentazione e il destinatario deve accettare o rifiutare prima di poter rispondere.
- Le conferme di lettura si possono disattivare dal profilo (sezione Privacy): l'altra
  persona continuerà a non vedere quando hai letto i suoi messaggi.
- Dalla sezione **Sicurezza e privacy** della chat si sceglie la durata dei messaggi
  effimeri (5 minuti, 1 ora, 24 ore, 7 giorni): si applica ai nuovi messaggi, che vengono
  svuotati e rimossi dalla conversazione alla scadenza (pulizia opportunistica lato server
  durante il polling, senza cron).
- Limiti: 5 nuove richieste al giorno per account (2 nei primi 24 ore), 20 messaggi
  ogni 10 secondi, 120 l'ora (60 per i nuovi account) e 300 al giorno.
- In ogni chat si può **bloccare** un utente (scompare dalla piccionaia e non può più
  scrivere) e **segnalarlo** con un motivo; gli utenti bloccati si gestiscono dal
  profilo.

## Sviluppo locale con Docker (solo database)

Nel repo c'è un `docker-compose.yml` che avvia solo MySQL 8 e importa `schema.sql`
automaticamente al primo avvio. L'app PHP resta fuori da Docker (Apache/PHP locale o
`php -S`).

```bash
cp .env.example .env        # opzionale: cambia porta e credenziali
docker compose up -d
docker compose ps           # attendere lo stato "healthy"
```

La porta predefinita sull'host è **3307** (la 3306 è spesso già occupata da un MySQL
locale); si cambia con `PIGEON_DB_PORT` in `.env`.

Usa `127.0.0.1`, non `localhost`: con `localhost` PDO MySQL prova il socket Unix e ignora
la porta, causando `SQLSTATE[HY000] [2002] No such file or directory`.

Configurazione corrispondente in `config.php`:

```php
define('DB_HOST', '127.0.0.1');
define('DB_PORT', 3307);
define('DB_NAME', 'pigeon');
define('DB_USER', 'pigeon');
define('DB_PASS', 'pigeon');
```

Lo schema viene importato **solo quando il volume è vuoto**. Per ripartire da zero:

```bash
docker compose down -v
docker compose up -d
```

Se cambi utente, password o nome del database dopo il primo avvio, MySQL li ignora finché
non elimini il volume con `down -v`.

## Deploy automatico con GitHub Actions

Il workflow `.github/workflows/deploy.yml` esegue i test e carica l'app via FTP a ogni push
su `main`, oppure manualmente da **Actions → Deploy → Run workflow**.

Imposta in **Settings → Secrets and variables → Actions**:

**Secrets**

- `FTP_SERVER` — host FTP (es. `ftp.miodominio.ext`);
- `FTP_USERNAME`;
- `FTP_PASSWORD`.

**Variables** (opzionali)

- `FTP_SERVER_DIR` — cartella remota, predefinita `public_html/pigeon/`;
- `FTP_PORT` — predefinita `21`;
- `FTP_PROTOCOL` — `ftps` (predefinito), `ftp` o `ftps-legacy`;
- `FTP_SECURITY` — `strict` (predefinito) oppure `loose` se il certificato FTP
  dell'hosting non è valido.

L'app vive in `https://miodominio.ext/pigeon`, quindi `config.php` **sul server** deve
avere:

```php
define('BASE_URL', '/pigeon');
```

Il workflow non carica `config.php` (né `.env`, `tests/`, `schema.sql`,
`docker-compose.yml` e gli altri file di sviluppo): la configurazione resta sul server e
non viene mai sovrascritta. Se l'FTP è già chrootato sulla radice del sito, imposta
`FTP_SERVER_DIR` a `pigeon/`.

## Come funziona il piccione

Non c'è alcun processo in background: la fame si calcola leggendo `hunger` e
`hunger_updated_at`:

```
current = min(100, hunger + floor((now - hunger_updated_at) / 600) * 5)
```

- Ogni 10 minuti la fame sale di 5 punti, fino a 100.
- Nutrire toglie 40 punti (minimo 0) e il piccione manda un messaggio, al massimo uno
  ogni 2 minuti anche cliccando più volte.
- Durante il polling il piccione può parlare: più fame = più spesso. L'intervallo tra due
  versi è casuale ma stabile (non dipende dalla frequenza di polling): 30–40 minuti da
  tranquillo, 20–25 da affamato, 10–12 da disperato. Tetti di 4 versi l'ora e 12 al
  giorno per chat. Un `UPDATE` condizionale evita doppi messaggi se entrambi gli utenti
  stanno facendo polling.
- I versi dipendono da personalità (`grumpy`, `affectionate`, `chaotic`, `lazy`,
  `dramatic`) e fascia di fame (0–39, 40–79, 80–100). Il piccione non parla: emette solo
  versi (`coo`, `cu-cu`, `grr-coo`, `nom`…), con intensità diversa per personalità e fame.
- Nella chat il piccione vive in una **piccionaia a una sola apertura** e non resta fermo
  nel pannello: vola sopra i messaggi, sia dal pulsante **Fai volare** sia ogni tanto da solo.
  Tra un volo e l'altro resta **appollaiato sul tetto della piccionaia**, ben visibile,
  e riparte dopo pochi secondi. Ogni volo è diverso: può fare un giro libero con più tappe,
  posarsi e beccare, camminare, tubare o starsene in ozio, oppure fare una breve scorribanda.
  Le traiettorie sono curve casuali con inversioni di marcia animate, e gli intervalli tra un
  volo e l'altro sono variabili.
  Nel nido il pulsante **Fai volare** fa spiccare il volo al piccione; ogni tanto lo fa
  anche da solo.
- Le animazioni del piccione sono i 15 file **Lottie** locali di Pip in `assets/lottie/`,
  riprodotti con `lottie-web` (MIT, in `assets/vendor/`): `idle`/`eat`/`sad` nel nido e
  `idle`, `walk`, `peck`, `coo`, `fly`, `turn`, `hop`, `sleep`, `happy`, `dance`, `read`,
  `sad`, `skate`, `eat`, `flies-around` come sticker e azioni di terra in chat. I JSON sono
  caricati via `fetch` e messi in cache dal service worker; ogni animazione ha un livello
  già caricato e i cambi sono istantanei, senza distruggere e ricreare il canvas (niente
  lampeggi). I JSON base non contengono varianti colore né file separati per ogni cibo:
  `assets/vendor/pip-style.js` applica a runtime piumaggio, occhi, accessori e cibo
  (`color`, `eyes`, `food`, `accessories`) prima di passare `animationData` a Lottie. Se
  JavaScript o Lottie non sono disponibili resta visibile il simbolo statico
  `assets/pip.svg`. Con `prefers-reduced-motion: reduce` i voli si riducono a un piccolo
  salto e le animazioni Lottie non vengono avviate.

Le costanti principali sono in cima a `src/pigeon.php`. La manutenzione opportunistica
(circa un poll su 200) elimina i messaggi del piccione più vecchi di 30 giorni e riporta la
chat corrente a 2.000 messaggi: prima cancella i versi del piccione, poi, solo se non
bastano, i messaggi umani più vecchi.

## Profilo e personalizzazione

Da `profile.php` l'utente può:

- cambiare username (3–20 caratteri, lettere/numeri/underscore, unicità verificata);
- cambiare password (password attuale + nuova password ripetuta, poi rigenerazione della
  sessione);
- scegliere un avatar tra otto simboli e otto colori, usato in home, chat e nido;
- attivare/disattivare le notifiche per messaggi e per il piccione;
- eliminare l'account inserendo password e conferma. Le chat collegate e i piccioni vengono
  eliminati in cascata.

Tutte le azioni sono POST con token CSRF e validazione lato server.

## Sicurezza

- **Password**: Argon2id dove disponibile, con fallback bcrypt; gli hash vecchi vengono
  aggiornati automaticamente al primo login riuscito. Limite di 72 byte per compatibilità.
- **Sessione persistente (stile app)**: cookie `HttpOnly`, `SameSite=Lax` e `Secure` sotto
  HTTPS, con scadenza scorrevole di **30 giorni** di inattività (rinnovata a ogni attività) e
  durata massima di 180 giorni; chiudere browser o PWA non fa più perdere il login. L'ID viene
  rigenerato al login e ogni 24 ore. I file di sessione usano una directory dedicata con
  `session.gc_maxlifetime` allineato, così il garbage collector predefinito di PHP non li
  cancella dopo pochi minuti.
- **Ricordami di accesso**: oltre alla sessione, Pigeon mette un cookie `pigeon_remember`
  (HttpOnly, `Secure` sotto HTTPS, 30 giorni scorrevoli, massimo 180) con un token casuale
  ruotato a ogni ripristino e salvato solo come hash SHA-256 in `remember_tokens`. Se il file
  di sessione sparisce (chiusura app, pulizia dell'hosting) il login viene ripristinato in
  automatico senza password. Logout, cambio password e variazioni 2FA lo revocano.
  La tabella viene creata automaticamente anche su installazioni esistenti.
- Il cambio password o della configurazione 2FA invalida le altre sessioni attive.
- **Riautenticazione**: le azioni sensibili del profilo verificano la password corrente con
  rate limit (5 tentativi ogni 15 minuti per IP e username); la disattivazione del 2FA
  richiede anche un codice TOTP o di recupero.
- **Header**: CSP restrittiva (`default-src 'self'`), `X-Frame-Options`, `nosniff`,
  `Referrer-Policy`, `Permissions-Policy`, `Cross-Origin-*` e HSTS in HTTPS. Le pagine
  private non vengono messe in cache.
- **Rate limit**: login per IP e username, registrazione per IP, tentativi TOTP errati.
- **2FA**: TOTP RFC 6238 (SHA-1, 6 cifre, finestra ±30 secondi) con protezione dal replay;
  otto codici di recupero monouso salvati solo come hash SHA-256. Si attiva dal profilo,
  mostrando il QR generato in locale dall'URI `otpauth://`, la chiave testuale e il link
  all'app; i codici di recupero sono visibili una sola volta.
- **Ricordami**: dopo un accesso 2FA si può salvare il dispositivo per 30 giorni. Il token
  casuale viaggia solo in un cookie `HttpOnly`, `SameSite=Lax` e `Secure` sotto HTTPS; nel
  database resta il suo hash SHA-256. Il cambio password, la disattivazione del 2FA o
  "Dimentica tutti i dispositivi" nel profilo revocano subito tutti i token.
- Le richieste di stato, i messaggi e le azioni sul piccione sono sempre validate lato
  server; la UI non è considerata affidabile.

## Notifiche e messaggi non letti

- La home mostra un badge accanto a ogni persona con messaggi non letti e aggiorna il titolo
  della scheda con il totale, ad esempio `(3) Nido comune · Pigeon`.
- In chat, quando la scheda è visibile, i messaggi vengono segnati come letti mentre arrivano.
- **Web Push reale** (`src/push.php`, `api/push.php`, handler `push` in `sw.js`): i nuovi
  messaggi, le nuove richieste di chat, i versi del piccione e i promemoria del piccione
  affamato arrivano anche con Pigeon chiusa. Non servono Composer né servizi esterni:
  crittografia aes128gcm (RFC 8291), VAPID ES256 (RFC 8292) e invio HTTPS via cURL sono
  implementati in PHP puro con OpenSSL.
- Le notifiche si attivano dal pulsante 🔔 (home/chat) o dalla sezione Notifiche del profilo:
  il browser chiede il permesso e registra la sottoscrizione (`PushManager.subscribe`) in
  `push_subscriptions`, una riga per dispositivo. La sottoscrizione viene risincronizzata se
  cambia lingua/dispositivo, e `pushsubscriptionchange` la rinnova se il push service la
  ruota. Il click sulla notifica apre o riporta in primo piano la chat; se la chat è già
  visibile in primo piano la notifica ridondante viene soppressa.
- Requisiti: **HTTPS**. Su Android/Chrome e desktop funziona dal browser o dalla PWA; su
  iPhone/iPad (iOS 16.4+) funziona solo con la PWA installata dalla schermata Home. Se il
  browser non supporta `PushManager`, resta il polling del browser nelle schede aperte.
- Le preferenze *Avvisami dei nuovi messaggi* e *Avvisami quando il piccione tuba* si
  gestiscono dal profilo e valgono sia per il Web Push sia per il fallback. Il promemoria
  del piccione affamato usa la preferenza del piccione.
- Il polling globale (`api/notifications.php?activity=1`) resta come fallback per i
  dispositivi senza sottoscrizione push; su un dispositivo con push attiva il polling delle
  notifiche si ferma.
- Dal profilo si può inviare una **notifica di prova** per verificare il funzionamento.
- **Chiavi VAPID**: se non sono definite in `config.php` (`VAPID_PUBLIC_KEY`,
  `VAPID_PRIVATE_KEY`, `VAPID_SUBJECT`), Pigeon genera automaticamente una coppia al primo
  uso e la conserva nella tabella `push_settings`; `VAPID_SUBJECT` predefinito è l'host web.
  Per usarle in `config.php` (file non versionato): `php cron/vapid-keys.php` stampa le righe
  da copiare. Le tabelle `push_subscriptions`, `push_settings` e `push_hunger_reminders`
  vengono create automaticamente anche su installazioni esistenti.
- **Cron** (`cron/pigeon-reminders.php`): fa tubare i piccioni attivi e invia i promemoria
  del piccione affamato (fame ≥ 80, cooldown 12 ore per chat). Conviene eseguirlo ogni
  15–30 minuti dallo scheduler dell'hosting, ad esempio:
  `*/15 * * * * /usr/bin/php /percorso/pigeon/cron/pigeon-reminders.php`
  Lo script funziona solo da CLI (il web restituisce 403) e non richiede sessioni o browser
  aperti.

## PWA (app installabile)

Pigeon è una PWA: dal browser si può "Installare" o "Aggiungere a Home" e si apre a
schermo intero come un'app.

- `manifest.php` genera il Web App Manifest con percorsi basati su `BASE_URL`
  (nome, colori, icone 192/512 e maskable, scorciatoie Nidi/Profilo).
- `sw.js` è il service worker: mette in cache **solo risorse statiche** (CSS, JS, font,
  icone, JSON Lottie) e mostra `offline.html` se la navigazione fallisce senza rete.
  Pagine PHP e API non vengono mai messe in cache, quindi i dati privati non restano
  sul dispositivo.
- Le icone sono `assets/icon-192.png`, `assets/icon-512.png`,
  `assets/icon-maskable-512.png` e `assets/apple-touch-icon.png`, ricavate dalla nuova icona
  di Pip; la maskable ha Pip ridimensionato dentro l'area sicura. La pagina offline è
  `offline.html` nella radice del progetto.
- `assets/app.js` registra il service worker e mostra un banner di installazione:
  compare sempre finché non viene chiuso; se il browser emette `beforeinstallprompt`
  (Android/desktop) mostra il pulsante **Installa** con il prompt nativo, altrimenti
  mostra le istruzioni per il menu del browser (oppure quelle di iOS Safari con
  Condividi → Aggiungi a Home). Il banner è richiudibile per 30 giorni.
- La PWA richiede **HTTPS** (o `localhost`) in produzione. Senza HTTPS il service
  worker non viene registrato, ma l'app continua a funzionare normalmente.
- Nell'app installata il tasto/gesto **Indietro** si comporta come in un'app di
  messaggistica: chiude prima gli overlay della chat (reazioni, menu messaggio, sticker,
  ricerca, risposta/modifica), poi dai dettagli (chat, nido, profilo, admin) torna alla
  lista chat/home; da home e dalle schermate di accesso esce dall'app. Link e form interni
  sostituiscono la voce corrente invece di accumulare cronologia; nel browser normale la
  cronologia resta invariata.
- Strategia di aggiornamento: JS e CSS sono network-first, quindi dopo un deploy si
  scarica subito la nuova versione; se si cambia l'elenco di file precache in `sw.js`,
  incrementare `VERSION`.

## API

Tutte le risposte sono JSON. Le POST richiedono l'header `X-CSRF-Token`.

`GET api/messages.php?with=<username>&since_id=<int>&mark_read=1`

- `since_id=0`: ultimi 50 messaggi; con `around_id=<id>` carica la finestra che termina
  su quel messaggio (usato dalla ricerca per saltare a un risultato).
- `since_id>0`: solo i messaggi con id maggiore, massimo 100; con
  `since_change=<YYYY-MM-DD HH:MM:SS>` restituisce in `changes` i messaggi modificati,
  eliminati o con reazioni aggiornate.
- Con `mark_read=1` i messaggi restituiti vengono segnati come letti (la chat lo usa solo
  quando la scheda è visibile).
- `search=<testo>` restituisce `{"results": [...]}` con i messaggi della chat che
  contengono il testo (esclusi quelli eliminati).
- Restituisce anche `chat`, `pigeon`, `receipts` (conferme di lettura dell'altro),
  `typing`, `sync_at`, `first_unread_id` (per il divisore "Nuovi messaggi") e `pinned`
  (messaggio fissato o `null`). I messaggi scaduti vengono segnalati in `changes` con
  `is_expired: true`.

`GET api/notifications.php`

- Restituisce `{"total": n, "chats": [{"username": "...", "unread": n}]}` per i soli
  interlocutori con messaggi non letti.

`GET api/push.php?action=config`

- Restituisce la chiave pubblica VAPID, il token CSRF e la lingua corrente; serve al client
  e al service worker (`pushsubscriptionchange`).

`POST api/push.php` (CSRF)

- `{"action": "subscribe", "subscription": {"endpoint": "...", "keys": {"p256dh": "...", "auth": "..."}}}`
  registra o aggiorna la sottoscrizione del dispositivo per l'utente corrente (max 10 per
  utente). Endpoint HTTPS pubblici, chiavi P-256 e auth da 16 byte sono validati dal server.
- `{"action": "unsubscribe", "endpoint": "..."}` rimuove la sottoscrizione dell'utente.
- `{"action": "test"}` invia una notifica di prova a tutte le sottoscrizioni dell'utente e
  restituisce `{"ok": true, "sent": n}`.

`POST api/messages.php` con `{"with": "...", "content": "...", "reply_to_id": <id|null>}`

- Invio messaggio: massimo 20 messaggi per utente ogni 10 secondi (429 oltre).
- `{"with": "...", "action": "edit", "message_id": <id>, "content": "..."}`: modifica un
  proprio messaggio entro 15 minuti.
- `{"with": "...", "action": "delete", "message_id": <id>}`: elimina per tutti un proprio
  messaggio (resta il segnaposto "Messaggio eliminato").
- `{"with": "...", "action": "react", "message_id": <id>, "emoji": "..."}`: aggiunge,
  cambia o toglie la propria reazione (una per utente per messaggio).
- `{"with": "...", "action": "send", "sticker": "idle|fly|peck|coo|turn|walk|hop|sleep|happy|dance|read|sad|skate|eat|flies-around"}`:
  invia uno sticker animato di Pip (stessi limiti dell'invio messaggi; non modificabile).
- `{"with": "...", "action": "pin", "message_id": <id>}` / `"action": "unpin"`: fissa o
  toglie il messaggio fissato della chat (uno per chat, visibile a entrambi).
- `{"with": "...", "action": "bookmark", "message_id": <id>}`: aggiunge o toglie il
  messaggio dai propri salvati (visibili nel profilo).

`POST api/typing.php` con `{"with": "...", "typing": true|false}`

- Aggiorna lo stato effimero "sta scrivendo..." (scade dopo pochi secondi).

`POST api/pigeon.php` con `{"with": "...", "action": "..."}`

| azione | consentita se | effetto |
|---|---|---|
| `request` | nessun piccione nella chat | crea richiesta `pending` |
| `accept` | `pending` e richiesta dell'altro | attiva il piccione, nome e personalità casuali |
| `decline` | `pending` e richiesta dell'altro | elimina la richiesta |
| `cancel` | `pending` e richiesta mia | elimina la richiesta |
| `feed` | `active` | riduce la fame e genera un messaggio (max uno ogni 2 minuti) |
| `style` | `active` | aggiorna colore, occhi, accessori (uno per zona) e cibo preferito; accetta `{"style": {...}}` o i campi direttamente nel corpo |

Gli stati non validi restituiscono 409. Tutte le azioni sono validate sul server: la UI non
è considerata affidabile. I valori sconosciuti di stile tornano ai default; le colonne
`pigeons.color`, `eyes`, `food`, `accessories` sono in `schema.sql` e vengono aggiunte
automaticamente anche sui database esistenti.

## Test

```
php tests/run.php
```

Testa `current_hunger`, il calcolo dopo il pasto, le fasce e le etichette del piccione, i versi
per personalità, la normalizzazione dell'aspetto di Pip, la lista di animazioni/sticker, la
validazione di username/password, TOTP (vettori RFC 6238), base32, codici di recupero,
hashing delle password e Web Push (HKDF RFC 5869, cifratura/decifratura aes128gcm, firma
ES256 e header VAPID, validazione sottoscrizioni). Non richiede database né configurazione.

### Verifica manuale

Con due browser e due utenti:

- [ ] Registrazione, login, logout; l'id di sessione cambia dopo il login. Chiudendo e
      riaprendo il browser (o la PWA) si resta connessi; la sessione scade dopo 30 giorni
      di inattività. Cancellando il cookie di sessione ma tenendo `pigeon_remember`, il
      primo caricamento ripristina il login e ruota il token; il logout revoca il token.
- [ ] Username con `:` o spazi rifiutato; `chat.php?with=inesistente` → 404; `with=` se
      stessi → errore.
- [ ] I messaggi compaiono all'altro entro circa 3 secondi; l'HTML è mostrato come testo.
- [ ] Chi richiede l'adozione non può accettarla nemmeno con una richiesta `curl`;
      `decline` su un piccione attivo restituisce 409.
- [ ] Due `request` simultanee producono un solo piccione (vincolo `UNIQUE`).
- [ ] La fame sale anche a chat chiusa; "Nutri" la riduce di 40.
- [ ] Con entrambi gli utenti in chat non arrivano due messaggi spontanei nello stesso
      cooldown.
- [ ] Dopo 6 login errati il login risponde 429.
- [ ] Attivando il 2FA dal profilo compare il QR (scansionabile), la chiave e il link
      `otpauth://`; la conferma con codice funziona e i codici di recupero sono mostrati una
      sola volta; al login successivo viene chiesto il codice e un codice di recupero
      funziona una sola volta.
- [ ] Con "Ricordami su questo dispositivo" il login successivo chiede solo la password;
      il profilo mostra il dispositivo fidato e "Dimentica tutti i dispositivi" lo revoca.
      Un cambio password o la disattivazione del 2FA invalidano i dispositivi fidati.
- [ ] Nella chat la piccionaia ha una sola apertura e il piccione Lottie vola sopra i
      messaggi invece di restare nel pannello; tra un volo e l'altro resta appollaiato sul
      tetto della piccionaia, visibile. Parte con "Fai volare" e poi ogni tanto, con traiettorie e
      pause casuali. A ogni volo cambia percorso; quando cambia verso usa `pip-turn`, e ogni
      tanto si posa per beccare, camminare, tubare o restare fermo. I cambi di animazione
      non lampeggiano (nessun canvas svuotato).
- [ ] Nel nido il pulsante "Fai volare" anima il piccione e lo riporta al posatoio; con
      movimento ridotto l'animazione è solo un piccolo salto. Dopo il pasto Pip mostra
      `pip-eat` una volta e torna fermo; ad alta fame mostra `pip-sad`.
- [ ] Dal nido si cambiano piumaggio, occhi, accessori e cibo: l'anteprima si aggiorna
      subito, il look resta dopo il reload, si riflette su chat, volo, sticker e (dove
      presente) sugli sticker del partner, e non vengono richiesti file duplicati per
      colore o cibo.
- [ ] Con l'app di autenticazione, un codice già usato viene rifiutato (anti-replay).
- [ ] Una POST senza token CSRF viene rifiutata.
- [ ] Con la scheda nascosta il polling si ferma (scheda Network del browser) e riparte
      tornando sulla scheda. Sul dispositivo senza push, con le notifiche autorizzate, il
      polling globale continua ogni 10 secondi e compare la notifica del browser.
- [ ] Attivando le notifiche push dal profilo (serve HTTPS o localhost) il permesso viene
      chiesto una volta, la sottoscrizione compare in `push_subscriptions` e la notifica di
      prova arriva. Con una seconda scheda o PWA chiusa, un nuovo messaggio, un verso del
      piccione o una richiesta di chat fanno comparire la notifica di sistema; il click apre
      la chat. Con la chat già visibile in primo piano non arriva una notifica doppia.
- [ ] Eseguendo `php cron/pigeon-reminders.php` con un piccione attivo affamato viene creato
      il promemoria (e la riga in `push_hunger_reminders`) e arriva la push; una seconda
      esecuzione ravvicinata non lo duplica.
- [ ] Un messaggio dell'altro utente produce un badge in home e il conteggio nel titolo; aprendo
      la chat il badge sparisce.
- [ ] Dal profilo cambiano username, password e avatar; le preferenze notifiche restano dopo
      il logout; l'eliminazione dell'account richiede password e conferma.
- [ ] `nido.php?with=...` mostra stato, fame, personalità, versi recenti e azioni coerenti con
      la chat.



https://marketplace.canva.com/HyErc/MAGZL5HyErc/1/tl/canva-pigeon-funny-cute-kawaii-cartoon-character-MAGZL5HyErc.png