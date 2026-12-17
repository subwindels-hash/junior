-- Upgrade 054 to 055. BACK UP FIRST; do not import the fresh-install SQL.
-- This adds review storage only. No existing account is approved by this upgrade.
SET @bank_allowed := (SELECT COUNT(*) = 1 AND MIN(version) IN (54,55) FROM migrations);
SELECT IF(@bank_allowed, 'Applying bank review schema 055', 'NOT APPLIED: expected migration 054 or 055') AS bank_review_upgrade;
SET @bank_sql := IF(@bank_allowed, 'CREATE TABLE IF NOT EXISTS payout_bank_verifications (
              id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
              user_id BIGINT UNSIGNED NOT NULL UNIQUE,
              account_source VARCHAR(16) NOT NULL COMMENT ''PROVIDER or TYPED'',
              bank_account_id BIGINT UNSIGNED NULL COMMENT ''provider account id; NULL for typed details'',
              status VARCHAR(24) NOT NULL DEFAULT ''PENDING'' COMMENT ''PENDING|VERIFIED|REJECTED|REQUIRES_REVIEW|REVOKED'',
              reviewed_fingerprint CHAR(64) NULL COMMENT ''keyed fingerprint of the exact reviewed details'',
              reviewed_by_id BIGINT UNSIGNED NULL,
              reviewed_at DATETIME NULL,
              reason TEXT NULL,
              created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
              CONSTRAINT fk_pbv_user FOREIGN KEY (user_id) REFERENCES users(id),
              CONSTRAINT fk_pbv_account FOREIGN KEY (bank_account_id) REFERENCES payout_bank_accounts(id),
              CONSTRAINT fk_pbv_reviewer FOREIGN KEY (reviewed_by_id) REFERENCES users(id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci', 'SELECT 1');
PREPARE bank_stmt FROM @bank_sql;
EXECUTE bank_stmt;
DEALLOCATE PREPARE bank_stmt;
SET @bank_sql := IF(@bank_allowed, 'CREATE TABLE IF NOT EXISTS payout_bank_verification_history (
              id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
              user_id BIGINT UNSIGNED NOT NULL,
              account_source VARCHAR(16) NOT NULL,
              bank_account_id BIGINT UNSIGNED NULL,
              action VARCHAR(32) NOT NULL,
              previous_status VARCHAR(24) NULL,
              new_status VARCHAR(24) NOT NULL,
              actor_id BIGINT UNSIGNED NULL,
              reason TEXT NULL,
              reviewed_fingerprint CHAR(64) NULL,
              request_id VARCHAR(128) NULL,
              created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              INDEX idx_pbvh_user (user_id, created_at),
              CONSTRAINT fk_pbvh_user FOREIGN KEY (user_id) REFERENCES users(id),
              CONSTRAINT fk_pbvh_account FOREIGN KEY (bank_account_id) REFERENCES payout_bank_accounts(id),
              CONSTRAINT fk_pbvh_actor FOREIGN KEY (actor_id) REFERENCES users(id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci', 'SELECT 1');
PREPARE bank_stmt FROM @bank_sql;
EXECUTE bank_stmt;
DEALLOCATE PREPARE bank_stmt;
UPDATE migrations SET version=55 WHERE @bank_allowed AND version=54
  AND (SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()
       AND TABLE_NAME IN ('payout_bank_verifications','payout_bank_verification_history'))=2;
SELECT version AS resulting_migration_version FROM migrations;
