-- Migrazione per installazioni già esistenti (schema.sql aggiornato è per i nuovi setup).
-- Applicare una sola volta, ad esempio con phpMyAdmin o:
--   mysql -u utente -p nome_db < migrations/002_security_2fa.sql

ALTER TABLE users
  ADD COLUMN totp_secret VARCHAR(64) NULL AFTER notify_pigeon,
  ADD COLUMN totp_enabled TINYINT(1) NOT NULL DEFAULT 0 AFTER totp_secret,
  ADD COLUMN totp_last_used BIGINT UNSIGNED NULL AFTER totp_enabled;

CREATE TABLE IF NOT EXISTS recovery_codes (
  id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id    INT UNSIGNED NOT NULL,
  code_hash  CHAR(64) NOT NULL,
  used_at    DATETIME NULL,
  created_at DATETIME NOT NULL,
  KEY idx_recovery_user (user_id, used_at),
  CONSTRAINT fk_recovery_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS security_events (
  id         BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  event      VARCHAR(32) NOT NULL,
  ip         VARCHAR(45) NOT NULL,
  username   VARCHAR(20) NOT NULL DEFAULT '',
  created_at DATETIME NOT NULL,
  KEY idx_security_event_ip (event, ip, created_at),
  KEY idx_security_event_user (event, username, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
