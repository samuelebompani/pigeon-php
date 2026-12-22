-- Pigeon – schema MySQL 8 / MariaDB 10.5+
-- Importare con phpMyAdmin o: mysql -u utente -p nome_db < schema.sql

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS users (
  id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  username      VARCHAR(20)  NOT NULL UNIQUE,
  password_hash VARCHAR(255) NOT NULL,
  avatar_emoji  VARCHAR(16)  NOT NULL DEFAULT '🕊️',
  avatar_color  VARCHAR(16)  NOT NULL DEFAULT 'amber',
  notify_messages TINYINT(1) NOT NULL DEFAULT 1,
  notify_pigeon   TINYINT(1) NOT NULL DEFAULT 1,
  read_receipts   TINYINT(1) NOT NULL DEFAULT 1,
  is_admin        TINYINT(1) NOT NULL DEFAULT 0,
  totp_secret   VARCHAR(64)  NULL,
  totp_enabled  TINYINT(1)   NOT NULL DEFAULT 0,
  totp_last_used BIGINT UNSIGNED NULL,
  session_epoch INT UNSIGNED NOT NULL DEFAULT 0,
  created_at    DATETIME     NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Una riga per coppia di utenti. user_a_id < user_b_id (ordinati),
-- così la coppia è unica senza costruire stringhe tipo "dm:a:b".
-- Una chat nasce "pending": chi la apre invia al massimo un messaggio di
-- presentazione e l'altra persona deve accettarla o rifiutarla.
CREATE TABLE IF NOT EXISTS chats (
  id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_a_id    INT UNSIGNED NOT NULL,
  user_b_id    INT UNSIGNED NOT NULL,
  status       ENUM('pending','accepted','declined') NOT NULL DEFAULT 'pending',
  requested_by INT UNSIGNED NOT NULL,
  accepted_at  DATETIME NULL,
  disappearing_seconds INT UNSIGNED NOT NULL DEFAULT 0,
  created_at   DATETIME NOT NULL,
  UNIQUE KEY uniq_pair (user_a_id, user_b_id),
  KEY idx_chats_requested (requested_by, created_at),
  KEY idx_chats_status (status, user_a_id, user_b_id),
  CONSTRAINT fk_chats_user_a FOREIGN KEY (user_a_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_chats_user_b FOREIGN KEY (user_b_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_chats_requested_by FOREIGN KEY (requested_by) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT chk_chats_order CHECK (user_a_id < user_b_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Blocchi tra utenti: chi blocca non può più essere contattato e la coppia
-- sparisce dalla piccionaia e dalle richieste.
CREATE TABLE IF NOT EXISTS blocks (
  blocker_id INT UNSIGNED NOT NULL,
  blocked_id INT UNSIGNED NOT NULL,
  created_at DATETIME NOT NULL,
  PRIMARY KEY (blocker_id, blocked_id),
  KEY idx_blocks_blocked (blocked_id),
  CONSTRAINT fk_blocks_blocker FOREIGN KEY (blocker_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_blocks_blocked FOREIGN KEY (blocked_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT chk_blocks_not_self CHECK (blocker_id <> blocked_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS messages (
  id           BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  chat_id      INT UNSIGNED NOT NULL,
  user_id      INT UNSIGNED NULL,          -- NULL = messaggio del piccione
  reply_to_id  BIGINT UNSIGNED NULL,
  sticker      VARCHAR(24) NULL,
  content      VARCHAR(1000) NOT NULL,
  created_at   DATETIME NOT NULL,
  updated_at   DATETIME NOT NULL,
  edited_at    DATETIME NULL,
  deleted_at   DATETIME NULL,
  expires_at   DATETIME NULL,
  expired_at   DATETIME NULL,
  KEY idx_chat_id (chat_id, id),
  KEY idx_messages_chat_created (chat_id, created_at),
  KEY idx_messages_chat_updated (chat_id, updated_at),
  KEY idx_messages_expiry (chat_id, expires_at),
  KEY idx_messages_expired (expired_at),
  KEY idx_messages_user_time (user_id, created_at),
  CONSTRAINT fk_messages_chat FOREIGN KEY (chat_id) REFERENCES chats(id) ON DELETE CASCADE,
  CONSTRAINT fk_messages_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT fk_messages_reply FOREIGN KEY (reply_to_id) REFERENCES messages(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Reazioni emoji ai messaggi (una per utente per messaggio).
CREATE TABLE IF NOT EXISTS message_reactions (
  message_id BIGINT UNSIGNED NOT NULL,
  user_id    INT UNSIGNED NOT NULL,
  emoji      VARCHAR(16) NOT NULL,
  created_at DATETIME NOT NULL,
  PRIMARY KEY (message_id, user_id),
  KEY idx_reactions_user (user_id),
  CONSTRAINT fk_reactions_message FOREIGN KEY (message_id) REFERENCES messages(id) ON DELETE CASCADE,
  CONSTRAINT fk_reactions_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Stato "sta scrivendo..." effimero: scade lato applicazione dopo pochi secondi.
CREATE TABLE IF NOT EXISTS chat_typing (
  chat_id    INT UNSIGNED NOT NULL,
  user_id    INT UNSIGNED NOT NULL,
  updated_at DATETIME NOT NULL,
  PRIMARY KEY (chat_id, user_id),
  CONSTRAINT fk_typing_chat FOREIGN KEY (chat_id) REFERENCES chats(id) ON DELETE CASCADE,
  CONSTRAINT fk_typing_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Messaggio fissato in cima alla chat (al massimo uno per chat).
CREATE TABLE IF NOT EXISTS chat_pins (
  chat_id    INT UNSIGNED NOT NULL PRIMARY KEY,
  message_id BIGINT UNSIGNED NOT NULL,
  pinned_by  INT UNSIGNED NOT NULL,
  created_at DATETIME NOT NULL,
  KEY idx_pins_message (message_id),
  CONSTRAINT fk_pins_chat FOREIGN KEY (chat_id) REFERENCES chats(id) ON DELETE CASCADE,
  CONSTRAINT fk_pins_message FOREIGN KEY (message_id) REFERENCES messages(id) ON DELETE CASCADE,
  CONSTRAINT fk_pins_user FOREIGN KEY (pinned_by) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Messaggi salvati personalmente da un utente.
CREATE TABLE IF NOT EXISTS message_bookmarks (
  user_id    INT UNSIGNED NOT NULL,
  message_id BIGINT UNSIGNED NOT NULL,
  created_at DATETIME NOT NULL,
  PRIMARY KEY (user_id, message_id),
  KEY idx_bookmarks_message (message_id),
  CONSTRAINT fk_bookmarks_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_bookmarks_message FOREIGN KEY (message_id) REFERENCES messages(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Segnalazioni per moderazione (spam, molestie, truffe, altro).
CREATE TABLE IF NOT EXISTS reports (
  id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  reporter_id INT UNSIGNED NOT NULL,
  reported_id INT UNSIGNED NOT NULL,
  chat_id     INT UNSIGNED NULL,
  message_id  BIGINT UNSIGNED NULL,
  reason      VARCHAR(32) NOT NULL,
  details     VARCHAR(1000) NOT NULL DEFAULT '',
  status      ENUM('open','reviewed','dismissed') NOT NULL DEFAULT 'open',
  created_at  DATETIME NOT NULL,
  KEY idx_reports_reported (reported_id, status, created_at),
  KEY idx_reports_reporter (reporter_id, created_at),
  CONSTRAINT fk_reports_reporter FOREIGN KEY (reporter_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_reports_reported FOREIGN KEY (reported_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_reports_chat FOREIGN KEY (chat_id) REFERENCES chats(id) ON DELETE SET NULL,
  CONSTRAINT fk_reports_message FOREIGN KEY (message_id) REFERENCES messages(id) ON DELETE SET NULL,
  CONSTRAINT chk_reports_not_self CHECK (reporter_id <> reported_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS pigeons (
  id                INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  chat_id           INT UNSIGNED NOT NULL UNIQUE,     -- al massimo un piccione per chat
  status            ENUM('pending','active') NOT NULL,
  requested_by      INT UNSIGNED NOT NULL,
  name              VARCHAR(30) NULL,                 -- assegnato all'accettazione
  personality       ENUM('grumpy','affectionate','chaotic','lazy','dramatic') NULL,
  color             VARCHAR(16) NOT NULL DEFAULT 'grigio',
  eyes              VARCHAR(16) NULL,
  food              VARCHAR(16) NOT NULL DEFAULT 'panettone',
  accessories       VARCHAR(255) NULL,                -- es. santa_hat,sunglasses,scarf
  hunger            TINYINT UNSIGNED NOT NULL DEFAULT 30,  -- valore salvato a hunger_updated_at
  hunger_updated_at DATETIME NOT NULL,
  last_spoke_at     DATETIME NULL,
  created_at        DATETIME NOT NULL,
  CONSTRAINT fk_pigeons_chat FOREIGN KEY (chat_id) REFERENCES chats(id) ON DELETE CASCADE,
  CONSTRAINT fk_pigeons_user FOREIGN KEY (requested_by) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS login_attempts (
  id         BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  ip         VARCHAR(45) NOT NULL,
  username   VARCHAR(20) NOT NULL,
  created_at DATETIME NOT NULL,
  KEY idx_ip_time (ip, created_at),
  KEY idx_user_time (username, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Ultimo messaggio letto per utente e chat: serve per i badge "non letti".
CREATE TABLE IF NOT EXISTS chat_reads (
  chat_id              INT UNSIGNED NOT NULL,
  user_id              INT UNSIGNED NOT NULL,
  last_read_message_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
  updated_at           DATETIME NOT NULL,
  PRIMARY KEY (chat_id, user_id),
  CONSTRAINT fk_chat_reads_chat FOREIGN KEY (chat_id) REFERENCES chats(id) ON DELETE CASCADE,
  CONSTRAINT fk_chat_reads_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Codici di recupero per il 2FA: si conserva solo l'hash SHA-256.
CREATE TABLE IF NOT EXISTS recovery_codes (
  id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id    INT UNSIGNED NOT NULL,
  code_hash  CHAR(64) NOT NULL,
  used_at    DATETIME NULL,
  created_at DATETIME NOT NULL,
  KEY idx_recovery_user (user_id, used_at),
  CONSTRAINT fk_recovery_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Dispositivi fidati per il 2FA ("ricordami"): si conserva solo l'hash SHA-256
-- del token, mai il valore in chiaro. Il token vive in un cookie HttpOnly.
CREATE TABLE IF NOT EXISTS trusted_devices (
  id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id      INT UNSIGNED NOT NULL,
  token_hash   CHAR(64) NOT NULL,
  user_agent   VARCHAR(255) NOT NULL DEFAULT '',
  ip           VARCHAR(45) NOT NULL DEFAULT '',
  created_at   DATETIME NOT NULL,
  last_used_at DATETIME NULL,
  expires_at   DATETIME NOT NULL,
  UNIQUE KEY uniq_trusted_token (token_hash),
  KEY idx_trusted_user (user_id, expires_at),
  CONSTRAINT fk_trusted_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Eventi di sicurezza leggeri (registrazioni, errori 2FA) per i rate limit.
CREATE TABLE IF NOT EXISTS security_events (
  id         BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  event      VARCHAR(32) NOT NULL,
  ip         VARCHAR(45) NOT NULL,
  username   VARCHAR(20) NOT NULL DEFAULT '',
  created_at DATETIME NOT NULL,
  KEY idx_security_event_ip (event, ip, created_at),
  KEY idx_security_event_user (event, username, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Sottoscrizioni Web Push (una per browser/dispositivo dell'utente).
CREATE TABLE IF NOT EXISTS push_subscriptions (
  id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id         INT UNSIGNED NOT NULL,
  endpoint        VARCHAR(512) NOT NULL,
  endpoint_hash   CHAR(64) NOT NULL,
  p256dh          VARCHAR(128) NOT NULL,
  auth            VARCHAR(64) NOT NULL,
  locale          VARCHAR(5) NOT NULL DEFAULT 'it',
  user_agent      VARCHAR(255) NOT NULL DEFAULT '',
  created_at      DATETIME NOT NULL,
  updated_at      DATETIME NOT NULL,
  last_success_at DATETIME NULL,
  failure_count   SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  UNIQUE KEY uniq_push_endpoint (endpoint_hash),
  KEY idx_push_user (user_id),
  CONSTRAINT fk_push_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Chiavi VAPID generate automaticamente e altre impostazioni del Web Push.
CREATE TABLE IF NOT EXISTS push_settings (
  name  VARCHAR(64) NOT NULL PRIMARY KEY,
  value TEXT NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Cooldown dei promemoria "piccione affamato" inviati dal cron.
CREATE TABLE IF NOT EXISTS push_hunger_reminders (
  chat_id      INT UNSIGNED NOT NULL PRIMARY KEY,
  last_sent_at DATETIME NOT NULL,
  CONSTRAINT fk_push_hunger_chat FOREIGN KEY (chat_id) REFERENCES chats(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Accesso persistente "ricordami" (una riga per browser/dispositivo).
CREATE TABLE IF NOT EXISTS remember_tokens (
  id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id       INT UNSIGNED NOT NULL,
  token_hash    CHAR(64) NOT NULL,
  session_epoch INT UNSIGNED NOT NULL DEFAULT 0,
  user_agent    VARCHAR(255) NOT NULL DEFAULT '',
  ip            VARCHAR(45) NOT NULL DEFAULT '',
  created_at    DATETIME NOT NULL,
  last_used_at  DATETIME NOT NULL,
  expires_at    DATETIME NOT NULL,
  UNIQUE KEY uniq_remember_token (token_hash),
  KEY idx_remember_user (user_id, expires_at),
  CONSTRAINT fk_remember_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
