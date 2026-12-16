-- Migrazione per installazioni già esistenti (schema.sql aggiornato è per i nuovi setup).
-- Applicare una sola volta, ad esempio con phpMyAdmin o:
--   mysql -u utente -p nome_db < migrations/004_session_epoch.sql

ALTER TABLE users
  ADD COLUMN session_epoch INT UNSIGNED NOT NULL DEFAULT 0 AFTER totp_last_used;
