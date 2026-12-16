-- Migrazione per installazioni già esistenti (schema.sql aggiornato è per i nuovi setup).
-- Applicare una sola volta, ad esempio con phpMyAdmin o:
--   mysql -u utente -p nome_db < migrations/003_trusted_devices.sql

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
