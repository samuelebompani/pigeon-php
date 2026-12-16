-- Migrazione per installazioni già esistenti (schema.sql aggiornato è per i nuovi setup).
-- Applicare una sola volta, ad esempio con phpMyAdmin o:
--   mysql -u utente -p nome_db < migrations/001_profile_notifications.sql

ALTER TABLE users
  ADD COLUMN avatar_emoji VARCHAR(16) NOT NULL DEFAULT '🕊️' AFTER password_hash,
  ADD COLUMN avatar_color VARCHAR(16) NOT NULL DEFAULT 'amber' AFTER avatar_emoji,
  ADD COLUMN notify_messages TINYINT(1) NOT NULL DEFAULT 1 AFTER avatar_color,
  ADD COLUMN notify_pigeon TINYINT(1) NOT NULL DEFAULT 1 AFTER notify_messages;

CREATE TABLE IF NOT EXISTS chat_reads (
  chat_id              INT UNSIGNED NOT NULL,
  user_id              INT UNSIGNED NOT NULL,
  last_read_message_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
  updated_at           DATETIME NOT NULL,
  PRIMARY KEY (chat_id, user_id),
  CONSTRAINT fk_chat_reads_chat FOREIGN KEY (chat_id) REFERENCES chats(id) ON DELETE CASCADE,
  CONSTRAINT fk_chat_reads_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
