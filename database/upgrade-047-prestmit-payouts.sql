-- Windels Social Panel: existing-install upgrade from version 046 to 047 (Prestmit bank payouts).
-- BACK UP FIRST. For new installations use marvysocials.sql instead.
-- Pause requests/workers during upgrade. Run this in the selected database.
-- Older databases MUST reach 046 first (database/upgrade-046-prestmit.sql).
-- The preferred upgrade remains: php index.php migrate latest
-- Every statement below is a no-op unless migrations contains exactly one
-- version row with value 46 or 47. Safe to rerun after partial DDL failure.
-- DDL auto-commits in MySQL: never rely on wrapping this file in a transaction.

SET @payouts_db := DATABASE();
SET @payouts_allowed := (SELECT COUNT(*) = 1 AND MIN(version) IN (46,47) FROM migrations);
SELECT IF(@payouts_allowed, 'Applying Prestmit payouts upgrade 047',
    'NOT APPLIED: migrate this database to version 046 first (or it is newer than 047)') AS payouts_upgrade;

SET @payouts_sql := IF(@payouts_allowed,
    'CREATE TABLE IF NOT EXISTS payout_bank_accounts (
              id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
              public_id CHAR(26) NOT NULL UNIQUE,
              user_id BIGINT UNSIGNED NOT NULL,
              provider_id BIGINT UNSIGNED NOT NULL,
              bank_code VARCHAR(16) NOT NULL COMMENT ''Prestmit Nigerian bank id'',
              bank_name VARCHAR(120) NOT NULL,
              account_last4 CHAR(4) NOT NULL,
              account_number_encrypted TEXT NOT NULL,
              account_fingerprint CHAR(64) NOT NULL,
              verified_name VARCHAR(160) NULL COMMENT ''holder name resolved by Prestmit'',
              provider_bank_account_id VARCHAR(64) NOT NULL,
              status VARCHAR(16) NOT NULL DEFAULT ''VERIFIED'' COMMENT ''VERIFIED|RETIRED'',
              created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
              INDEX idx_pba_user (user_id, status, created_at),
              INDEX idx_pba_fingerprint (account_fingerprint),
              CONSTRAINT fk_pba_user FOREIGN KEY (user_id) REFERENCES users(id),
              CONSTRAINT fk_pba_provider FOREIGN KEY (provider_id) REFERENCES providers(id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci', 'SELECT 1');
PREPARE payouts_stmt FROM @payouts_sql;
EXECUTE payouts_stmt;
DEALLOCATE PREPARE payouts_stmt;

SET @payouts_sql := IF(@payouts_allowed,
    'CREATE TABLE IF NOT EXISTS prestmit_payouts (
              id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
              public_id CHAR(26) NOT NULL UNIQUE,
              kind VARCHAR(16) NOT NULL COMMENT ''CUSTOMER|TREASURY'',
              provider_id BIGINT UNSIGNED NOT NULL,
              provider_url VARCHAR(255) NOT NULL,
              user_id BIGINT UNSIGNED NULL COMMENT ''CUSTOMER payouts only'',
              giftcard_sale_id BIGINT UNSIGNED NULL UNIQUE,
              bank_account_id BIGINT UNSIGNED NULL,
              provider_bank_account_id VARCHAR(64) NOT NULL,
              bank_label VARCHAR(160) NOT NULL,
              amount DECIMAL(20,8) NOT NULL COMMENT ''whole naira'',
              currency CHAR(3) NOT NULL DEFAULT ''NGN'',
              status VARCHAR(24) NOT NULL DEFAULT ''DUE'' COMMENT ''DUE|SENDING|PROCESSING|PAID|RETURNED|FAILED|MANUAL_PAID|WALLET_CREDITED'',
              request_key VARCHAR(64) NULL UNIQUE COMMENT ''uniqueIdentifier of the latest send attempt'',
              attempts SMALLINT UNSIGNED NOT NULL DEFAULT 0,
              provider_payout_id VARCHAR(64) NULL,
              provider_status VARCHAR(32) NULL,
              last_error VARCHAR(255) NULL,
              manual_reference VARCHAR(128) NULL,
              created_by_id BIGINT UNSIGNED NULL,
              sent_by_id BIGINT UNSIGNED NULL,
              sent_at DATETIME NULL,
              last_checked_at DATETIME NULL,
              completed_at DATETIME NULL,
              created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
              UNIQUE KEY uq_pp_provider_payout (provider_id, provider_payout_id),
              INDEX idx_pp_status (status, last_checked_at),
              INDEX idx_pp_kind (kind, created_at),
              INDEX idx_pp_user (user_id, created_at),
              CONSTRAINT fk_pp_provider FOREIGN KEY (provider_id) REFERENCES providers(id),
              CONSTRAINT fk_pp_user FOREIGN KEY (user_id) REFERENCES users(id),
              CONSTRAINT fk_pp_sale FOREIGN KEY (giftcard_sale_id) REFERENCES giftcard_sales(id),
              CONSTRAINT fk_pp_bank FOREIGN KEY (bank_account_id) REFERENCES payout_bank_accounts(id),
              CONSTRAINT fk_pp_creator FOREIGN KEY (created_by_id) REFERENCES users(id) ON DELETE SET NULL,
              CONSTRAINT fk_pp_sender FOREIGN KEY (sent_by_id) REFERENCES users(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci', 'SELECT 1');
PREPARE payouts_stmt FROM @payouts_sql;
EXECUTE payouts_stmt;
DEALLOCATE PREPARE payouts_stmt;

SET @payouts_sql := IF(@payouts_allowed AND (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@payouts_db AND TABLE_NAME='giftcard_sales' AND COLUMN_NAME='payout_method') = 0,
    'ALTER TABLE giftcard_sales ADD COLUMN payout_method VARCHAR(16) NOT NULL DEFAULT ''WALLET''', 'SELECT 1');
PREPARE payouts_stmt FROM @payouts_sql;
EXECUTE payouts_stmt;
DEALLOCATE PREPARE payouts_stmt;

SET @payouts_sql := IF(@payouts_allowed AND (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@payouts_db AND TABLE_NAME='giftcard_sales' AND COLUMN_NAME='payout_bank_account_id') = 0,
    'ALTER TABLE giftcard_sales ADD COLUMN payout_bank_account_id BIGINT UNSIGNED NULL', 'SELECT 1');
PREPARE payouts_stmt FROM @payouts_sql;
EXECUTE payouts_stmt;
DEALLOCATE PREPARE payouts_stmt;

-- Advance bookkeeping only after both tables and both new columns exist.
UPDATE migrations SET version=47
 WHERE @payouts_allowed AND version=46
   AND (SELECT COUNT(*) FROM information_schema.TABLES
        WHERE TABLE_SCHEMA=@payouts_db AND TABLE_NAME IN ('payout_bank_accounts','prestmit_payouts'))=2
   AND (SELECT COUNT(*) FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA=@payouts_db AND TABLE_NAME='giftcard_sales'
          AND COLUMN_NAME IN ('payout_method','payout_bank_account_id'))=2;
SELECT version AS resulting_migration_version FROM migrations;
