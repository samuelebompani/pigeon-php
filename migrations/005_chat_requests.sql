-- Migrazione per installazioni già esistenti (schema.sql aggiornato è per i nuovi setup).
-- Introduce le richieste di conversazione, i blocchi e le segnalazioni.
-- Applicare una sola volta, ad esempio con phpMyAdmin o:
--   mysql -u utente -p nome_db < migrations/005_chat_requests.sql

ALTER TABLE chats
  ADD COLUMN status ENUM('pending','accepted','declined') NOT NULL DEFAULT 'pending' AFTER user_b_id,
  ADD COLUMN requested_by INT UNSIGNED NULL AFTER status,
  ADD COLUMN accepted_at DATETIME NULL AFTER requested_by,
  ADD KEY idx_chats_requested (requested_by, created_at),
  ADD KEY idx_chats_status (status, user_a_id, user_b_id);

-- Le conversazioni già esistenti restano attive e vengono attribuite a user_a_id.
UPDATE chats
   SET status = 'accepted',
       requested_by = user_a_id,
       accepted_at = created_at
 WHERE requested_by IS NULL;

ALTER TABLE chats
  MODIFY COLUMN requested_by INT UNSIGNED NOT NULL,
  ADD CONSTRAINT fk_chats_requested_by FOREIGN KEY (requested_by) REFERENCES users(id) ON DELETE CASCADE;

ALTER TABLE messages
  ADD KEY idx_messages_user_time (user_id, created_at);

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
