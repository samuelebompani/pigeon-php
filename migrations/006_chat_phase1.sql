-- Migrazione per installazioni già esistenti (schema.sql aggiornato è per i nuovi setup).
-- Fase 1 chat: risposte, reazioni, modifica/eliminazione, conferme di lettura,
-- "sta scrivendo..." e ricerca nella chat.
-- Applicare una sola volta, ad esempio con phpMyAdmin o:
--   mysql -u utente -p nome_db < migrations/006_chat_phase1.sql

ALTER TABLE users
  ADD COLUMN read_receipts TINYINT(1) NOT NULL DEFAULT 1 AFTER notify_pigeon;

ALTER TABLE messages
  ADD COLUMN reply_to_id BIGINT UNSIGNED NULL AFTER user_id,
  ADD COLUMN updated_at DATETIME NULL AFTER created_at,
  ADD COLUMN edited_at DATETIME NULL AFTER updated_at,
  ADD COLUMN deleted_at DATETIME NULL AFTER edited_at,
  ADD KEY idx_messages_chat_updated (chat_id, updated_at);

UPDATE messages SET updated_at = created_at WHERE updated_at IS NULL;

ALTER TABLE messages
  MODIFY COLUMN updated_at DATETIME NOT NULL,
  ADD CONSTRAINT fk_messages_reply FOREIGN KEY (reply_to_id) REFERENCES messages(id) ON DELETE SET NULL;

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

CREATE TABLE IF NOT EXISTS chat_typing (
  chat_id    INT UNSIGNED NOT NULL,
  user_id    INT UNSIGNED NOT NULL,
  updated_at DATETIME NOT NULL,
  PRIMARY KEY (chat_id, user_id),
  CONSTRAINT fk_typing_chat FOREIGN KEY (chat_id) REFERENCES chats(id) ON DELETE CASCADE,
  CONSTRAINT fk_typing_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
