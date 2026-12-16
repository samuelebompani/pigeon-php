# Security review — Pigeon (PHP)

**Data:** 16 dicembre 2026  
**Oggetto:** revisione statica di sicurezza dell'applicazione Pigeon in `/home/samuele/code/pigeon-php`  
**Ambito:** tutti i file PHP (`*.php`, `src/`, `api/`), `assets/app.js`, `.htaccess`, schema SQL, configurazione e file di deploy (`config.php`, `.env`, `docker-compose.yml`, `migrations/`, `tests/`).  
**Metodologia:** analisi manuale del codice (threat model: attaccante remoto non autenticato, utente autenticato malevolo, sessione rubata, deploy su hosting condiviso/VPS). Non sono stati eseguiti test dinamici o penetration test.

---

## Esito sintetico

Non sono state trovate vulnerabilità critiche sfruttabili da remoto senza credenziali (SQL injection, XSS, CSRF o bypass di autorizzazione). I controlli applicativi principali sono ben implementati.

Sono emersi alcuni punti da sistemare, soprattutto in ambito deploy, 2FA/sessioni e timing del login.

| # | Gravità | Problema | Stato |
|---|---|---|---|
| 1 | Media | MySQL di `docker-compose.yml` esposto su tutte le interfacce con credenziali deboli di default | Aperto |
| 2 | Media | User enumeration via timing: hash dummy bcrypt vs hash reali Argon2id | Risolto |
| 3 | Media | Nessun rate limit sulle verifiche password nelle azioni autenticate + sessioni non invalidate dopo cambio password/2FA | Risolto |
| 4 | Bassa | Replay/race condition del codice TOTP e codice di conferma riutilizzabile per il login | Aperto |
| 5 | Bassa | Protezione file sensibili affidata solo a `.htaccess`; file non coperti in document root | Aperto |
| 6 | Bassa | Rilevamento HTTPS basato solo su `$_SERVER['HTTPS']`/porta 443 | Aperto |
| 7 | Bassa | GET con effetti collaterali (creazione chat, manutenzione, `mark_read`) | Aperto |
| 8 | Informativa | Dettagli minori: lockout username, policy password, dati sensibili nelle query, `preview.html` | Aperto |

---

## Dettaglio dei findings

### 1. MySQL esposto con credenziali di default — Gravità Media

**Dove:** `docker-compose.yml:8-14`, `.env`, `.env.example`

```yaml
ports:
  - "${PIGEON_DB_PORT:-3307}:3306"
environment:
  MYSQL_PASSWORD: ${PIGEON_DB_PASSWORD:-pigeon}
  MYSQL_ROOT_PASSWORD: ${PIGEON_DB_ROOT_PASSWORD:-root}
```

`ports: "3307:3306"` pubblica MySQL su `0.0.0.0:3307`, quindi su tutte le interfacce della macchina, non solo su localhost. Le credenziali di fallback (`pigeon/pigeon`, `root/root`) sono note e presenti anche nel file `.env` attuale. Su un server condiviso o un VPS dove viene lanciato `docker compose up -d`, il database è raggiungibile dalla rete con password banali. Inoltre la password root viene passata sulla riga di comando dell'healthcheck (`docker-compose.yml:23`), visibile con `ps`.

**Impatto:** accesso completo o parziale al database con credenziali note; possibile lettura/modifica di utenti, hash password, segreti TOTP, messaggi e sessioni.

**Fix:**
- bind solo su loopback: `127.0.0.1:${PIGEON_DB_PORT:-3307}:3306`;
- rimuovere i default deboli o obbligare variabili d'ambiente forti (`.env` con password casuali);
- evitare `-p"$MYSQL_ROOT_PASSWORD"` nell'healthcheck (usare `MYSQL_PWD` o un file `--defaults-extra-file`);
- non esporre il servizio DB in produzione, o metterlo in una rete Docker interna.

---

### 2. User enumeration via timing nel login — Gravità Media

**Dove:** `src/auth.php:18`, `src/auth.php:142-147`, `src/auth.php:35-49`

Il commento dichiara di uniformare i tempi di risposta quando lo username non esiste, ma l'hash dummy è bcrypt cost 10:

```php
const DUMMY_PASSWORD_HASH = '$2y$10$...';
...
$hash = $user['password_hash'] ?? DUMMY_PASSWORD_HASH;
$valid = password_verify($password, $hash);
```

Se Argon2id è disponibile (quasi sempre su PHP 8.1+), gli utenti reali hanno hash Argon2id con `memory_cost = 65536`, `time_cost = 4`, molto più lenti da verificare di un bcrypt cost 10. Un utente inesistente risponde molto più velocemente di uno esistente, annullando la mitigazione contro la user enumeration. L'enumerazione è già possibile anche dal messaggio di registrazione ("username già in uso") e dalla lista utenti in home, ma questo vanifica esplicitamente la mitigazione del login.

**Impatto:** scoperta di username validi tramite misura dei tempi di risposta del login, con successivo targeting di password/2FA.

**Fix:**
- generare un hash dummy con lo stesso algoritmo e gli stessi parametri correnti (`password_hash(random_bytes(16), preferred_password_algo(), preferred_password_options())`), oppure conservarne uno precalcolato Argon2id con quegli stessi costi;
- verificare sempre con lo stesso percorso, senza differenze tra utente esistente e non esistente.

**Stato: risolto.** In `src/auth.php` sono presenti due hash dummy precalcolati, uno Argon2id con gli stessi costi di `preferred_password_options()` e uno bcrypt cost 12 per il fallback; `dummy_password_hash()` sceglie quello dell'algoritmo attivo e `attempt_login()` lo usa per gli username inesistenti. `password_hash_needs_upgrade()` ignora entrambi i dummy.

---

### 3. Verifica password senza rate limit nelle azioni autenticate e sessioni non revocate — Gravità Media

**Dove:** `src/auth.php:263-305` (`update_password`), `src/auth.php:308-321` (`delete_account`), `src/security.php:454-476` (`totp_disable`), `profile.php`

Dopo il login, le azioni che richiedono la password attuale (`update_password`, `delete_account`, `totp_disable`) non hanno alcun rate limit o blocco dopo tentativi falliti. In caso di sessione rubata o computer lasciato incustodito, un attaccante può provare password in modo illimitato tramite `POST /profile.php` (il token CSRF è nella pagina) fino a trovare quella corretta, cambiare password o eliminare l'account. Inoltre `delete_account` e `update_password` non richiedono un secondo fattore anche se il 2FA è attivo.

Correlato: il cambio password, la disattivazione del 2FA e la revoca dei dispositivi fidati non invalidano le **altre sessioni attive** dell'utente. Le sessioni contengono solo `user_id` (`src/auth.php:186-197`) e vengono ricaricate da DB a ogni richiesta; una sessione rubata resta valida fino a scadenza (30 min / 12 h) anche dopo che la vittima ha cambiato password o disattivato il 2FA.

**Impatto:** con una sessione rubata (o un dispositivo lasciato sbloccato), brute-force illimitato della password attuale; permanenza dell'accesso anche dopo cambio password/2FA.

**Fix:**
- aggiungere un rate limit (es. riusando `security_events` o una tabella dedicata) sui tentativi falliti in `update_password`, `delete_account`, `totp_disable`, per utente e IP;
- valutare di richiedere password + codice 2FA (o almeno una riautenticazione recente) per cambio password ed eliminazione account;
- introdurre una colonna `users.session_epoch` (o `auth_version`) incrementata su cambio password/cambio 2FA e salvata in `$_SESSION` al login, verificata in `current_user()`; in alternativa una tabella sessioni server-side con revoca. In questo modo il cambio password invalida tutte le sessioni altrui.

**Stato: risolto.**
- `verify_current_password()` (`src/auth.php`) centralizza la verifica della password corrente con rate limit basato su `security_events` (`reauth_fail`, 5 tentativi ogni 15 minuti per IP e username) ed è usata da `update_password()` e `delete_account()`; `totp_disable()` applica lo stesso limite e registra anche i codici 2FA errati.
- È stata aggiunta `users.session_epoch` (`schema.sql`, `migrations/004_session_epoch.sql`), salvata in sessione da `login_session()`. `current_user()` la confronta a ogni richiesta e distrugge la sessione se non coincide. `bump_session_epoch()` viene chiamata da cambio password, attivazione 2FA e disattivazione 2FA, così le altre sessioni vengono invalidate mentre quella corrente resta allineata.

---

### 4. Replay/race del TOTP e codice di conferma riutilizzabile — Gravità Bassa

**Dove:** `src/security.php:354-370`, `src/security.php:418-436`, `src/security.php:454-464`

1. **Conferma setup:** `totp_setup_confirm()` imposta `totp_last_used = max(0, $step - 1)`. Il codice usato per confermare l'attivazione resta quindi valido anche per il primo login successivo (il commento dice che è voluto). Un codice TOTP visto/intercettato in fase di setup è riutilizzabile per un login.
2. **Race condition:** in `complete_two_factor()` la lettura di `totp_last_used` e l'aggiornamento non sono atomici:
   ```php
   if ($step !== null && $step > (int) ($user['totp_last_used'] ?? 0)) {
       $stmt = db()->prepare('UPDATE users SET totp_last_used = ? WHERE id = ?');
   ```
   Due richieste concorrenti con lo stesso codice possono superare entrambe il controllo e aprire due sessioni. Stesso schema in `totp_disable()`.
3. I codici di recupero sono invece consumati in modo atomico (`UPDATE ... WHERE used_at IS NULL` + `rowCount`) e il rate limit globale per IP/username sui fallimenti TOTP è corretto.

**Impatto:** riuso limitato di un codice TOTP (finestra di 30-90 secondi); in caso di race, due login con lo stesso codice.

**Fix:**
- usare un `UPDATE` condizionale atomico: `UPDATE users SET totp_last_used = ? WHERE id = ? AND (totp_last_used IS NULL OR totp_last_used < ?)` e verificare `rowCount() === 1` prima di aprire la sessione;
- impostare `totp_last_used = $step` (non `$step - 1`) alla conferma, accettando che l'utente attenda il codice successivo per il primo login;
- applicare la stessa condizione atomica in `totp_disable`.

---

### 5. File sensibili in document root protetti solo da `.htaccess` — Gravità Bassa

**Dove:** `.htaccess:4-10`, `docker-compose.yml`, `.env`, `preview.html`, `tests/run.php`

Il `.htaccess` protegge `config.php`, `schema.sql`, `README.md`, `.env`, `.gitignore` e `*.sql`, e `src/`, `migrations/`, `tests/` hanno il proprio `.htaccess`. Restano però nella document root file non bloccati o potenzialmente interessanti:

- `docker-compose.yml` è servibile dal web: rivela stack, nomi servizi/volumi e credenziali di default;
- `.env.example`, `config.sample.php` (non segreti, ma informazioni di deploy);
- `preview.html` è un artefatto di sviluppo con script inline e senza CSP; andrebbe rimosso in produzione;
- `tests/run.php` è protetto solo se `tests/.htaccess` viene letto e `AllowOverride` consente `Require`; in caso contrario è eseguibile dal web;
- se `AllowOverride` non è abilitato o il server ignora `.htaccess`, `.env` (con `PIGEON_DB_ROOT_PASSWORD=root`) e `schema.sql` diventano scaricabili. Il `.htaccess` usa blocchi `Require` senza fallback nel root e può causare 500 su Apache 2.2.

**Impatto:** disclosure di credenziali DB/schema e informazioni di infrastruttura in caso di configurazione Apache non ideale o file non coperti.

**Fix:**
- tenere `config.php`, `.env`, `src/`, `migrations/`, `tests/`, `README.md`, `docker-compose.yml` **fuori dalla document root** (la difesa principale deve essere la struttura delle directory, non `.htaccess`);
- in `.htaccess` bloccare anche `docker-compose.yml`, `*.md`, `*.example`, `preview.html` e i dotfile (`^\.`), e usare il pattern con fallback `mod_authz_core`/`mod_access_compat` anche nel root;
- verificare in deploy che `config.php`, `.env`, `src/bootstrap.php` restituiscano 403 (come già suggerisce il README) e rimuovere `preview.html` dalla produzione.

---

### 6. Rilevamento HTTPS dietro proxy — Gravità Bassa

**Dove:** `src/bootstrap.php:56-71`, `src/security.php:21-33`, `src/security.php:180-184`

`$https` viene determinato solo da `$_SERVER['HTTPS']` o `SERVER_PORT === '443'`. Se l'app è dietro un reverse proxy/load balancer che termina TLS e inoltra HTTP (`X-Forwarded-Proto`), l'app vede HTTP: il cookie di sessione e il cookie `pigeon_trusted` vengono emessi senza `Secure`, e HSTS non viene inviato. Inoltre il redirect HTTPS in `.htaccess` è commentato.

**Impatto:** cookie di sessione e token "ricordami" trasmissibili in chiaro se il traffico client-proxy non viene forzato su HTTPS; assenza di HSTS.

**Fix:**
- forzare HTTPS a livello web server/redirect e attivare HSTS;
- se c'è un proxy fidato, leggere `X-Forwarded-Proto` solo da proxy configurati esplicitamente (non dal client), oppure forzare `secure => true` dietro HTTPS terminato.

---

### 7. GET con effetti collaterali — Gravità Bassa

**Dove:** `api/messages.php:15-50`, `src/chats.php:121-146`, `src/pigeon.php` (`maybe_run_maintenance`, `maybe_pigeon_speak`)

Una GET a `api/messages.php` può:
- creare una riga in `chats` (`get_or_create_chat`);
- far parlare il piccione;
- eseguire manutenzione distruttiva (cancellazione messaggi);
- segnare messaggi come letti con `?mark_read=1`.

Con `SameSite=Lax`, una navigazione top-level cross-site invia il cookie di sessione: un link/redirect verso `api/messages.php?with=...&mark_read=1` può segnare messaggi come letti (impatto minimo) e innescare effetti collaterali. Non è un CSRF grave, ma viola l'idempotenza di GET.

**Fix:** spostare `mark_read` in una POST con CSRF (o almeno su un endpoint dedicato POST); valutare se `get_or_create_chat` debba avvenire solo su azione esplicita.

---

### 8. Note informative e hardening minore

- **Lockout username:** `login_rate_limited()` conta i fallimenti per IP **e** per username; un attaccante può bloccare per 15 minuti l'account di una vittima con 5 tentativi falliti. È un tradeoff comune, ma valutare limiti meno aggressivi per username o delay progressivo.
- **Policy password:** solo lunghezza minima 8 caratteri e massima 72 byte, senza controllo su password compromesse/dizionario. Valutare il controllo contro liste di password comuni.
- **Dati sensibili restituiti dalle query:** `find_chat_partner()` (`src/chats.php:60-73`) usa `find_user_by_username()` che seleziona e restituisce anche `password_hash`, `totp_secret`, `totp_enabled`, `totp_last_used`. Oggi quei campi non vengono stampati, ma è meglio una query dedicata con soli `id, username, avatar_emoji, avatar_color` per ridurre l'esposizione accidentale.
- **`client_ip()`:** usa correttamente solo `REMOTE_ADDR` (niente spoofing di `X-Forwarded-For`), ma dietro proxy tutti gli utenti condividono lo stesso IP e i rate limit diventano globali per il proxy.
- **Messaggi del piccione / contenuti:** resi con `textContent` in JS e `e()` in PHP, nessun sink HTML non sicuro salvo `innerHTML` per il QR SVG (`assets/app.js:367`), dove il label deriva da username vincolato a `[A-Za-z0-9_]{3,20}`: sicuro.
- **`preview.html`:** ha script inline e inline style, non riceve la CSP dell'app (essendo statico) e non fa parte dell'applicazione: rimuoverlo dal deploy.

---

## Controlli risultati corretti

- Query SQL tutte parametrizzate; uniche interpolazioni dinamiche sono `LIMIT/OFFSET` con costanti o placeholder generati da interi (`src/security.php:216-219`, `src/pigeon.php:445-450`). `PDO::ATTR_EMULATE_PREPARES => false`.
- Output HTML escape con `e()` e `ENT_QUOTES/UTF-8`; JS usa `textContent`/DOM API; JSON con `json_encode`.
- CSRF presente su tutti i form POST e sulle API (`X-CSRF-Token`), confronto con `hash_equals`; login, registrazione, logout e azioni profilo protetti.
- Sessioni: `use_strict_mode`, cookie `HttpOnly`/`SameSite=Lax`, rigenerazione ID al login e ogni 15 minuti, timeout inattività/assoluto, distruzione al logout.
- Autorizzazione chat/piccione: il `chat_id` è sempre derivato dalla coppia `(utente corrente, altro utente)`; nessun IDOR nelle API; `accept`/`decline`/`cancel` controllano `requested_by`; `feed` richiede piccione attivo.
- 2FA: segreto TOTP casuale (20 byte), finestra ±1 step, codici di recupero monouso con hash SHA-256 e 80 bit di entropia, rate limit fallimenti TOTP, token dispositivo fidato 256 bit salvato solo come hash SHA-256, revoca su cambio password/disattivazione 2FA.
- Header di sicurezza buoni: CSP restrittiva senza `unsafe-inline`, `X-Frame-Options: DENY`, `nosniff`, `Referrer-Policy`, `Permissions-Policy`, COOP/CORP, HSTS su HTTPS, `Cache-Control: no-store`.
- Error handler che non espone dettagli (`APP_DEBUG` è `false` in `config.php`).

---

## Piano di remediamento consigliato

1. **Subito (deploy):** chiudere MySQL su loopback, sostituire credenziali di default, rimuovere `docker-compose.yml`, `.env`, `preview.html`, `tests/` e `migrations/` dalla document root; forzare HTTPS e HSTS.
2. **Breve termine (codice):** hash dummy Argon2id nel login; rate limit sulle verifiche password del profilo; invalidazione delle altre sessioni su cambio password/2FA; `UPDATE` atomico su `totp_last_used` e nessun riuso del codice di conferma.
3. **Miglioramenti:** spostare `mark_read` su POST, rimuovere i campi sensibili dalle query usate nelle view, policy password più robusta con controllo password comuni.
