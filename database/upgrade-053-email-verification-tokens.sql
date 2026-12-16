-- Existing-install upgrade from migration 052 to 053: email verification as a
-- real, revocable credential (six new `users` columns + the sweep's index).
-- BACK UP FIRST. Do not import marvysocials.sql over a live database.
-- Preferred alternative: php index.php migrate latest
-- MySQL DDL auto-commits. Each operation is repeatable after partial failure.
-- Without this file an emailed verification link fails with HTTP 500: the
-- controller's lookup of users.verification_token_hash hits a missing column.

SET @evt_db := DATABASE();
SET @evt_allowed := (SELECT COUNT(*) = 1 AND MIN(version) IN (52,53) FROM migrations);
SELECT IF(@evt_allowed, 'Applying email verification upgrade 053',
    'NOT APPLIED: migrate to 052 first (or this database is newer than 053)') AS email_verification_upgrade;

SET @evt_sql := IF(@evt_allowed AND NOT EXISTS (
        SELECT 1 FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = @evt_db AND TABLE_NAME = 'users' AND COLUMN_NAME = 'verification_token_hash'),
    'ALTER TABLE users
       ADD COLUMN verification_token_hash CHAR(64) NULL COMMENT ''sha256 of the current verification token; NULL = none outstanding'',
       ADD COLUMN verification_token_expires_at DATETIME NULL COMMENT ''when the current token stops working'',
       ADD COLUMN account_deletion_scheduled_at DATETIME NULL COMMENT ''created_at + grace; NULL once verified'',
       ADD COLUMN legal_hold TINYINT(1) NOT NULL DEFAULT 0 COMMENT ''1 = the sweep must never delete this account'',
       ADD COLUMN legal_hold_reason VARCHAR(255) NULL COMMENT ''why the hold was placed'',
       ADD COLUMN legal_hold_at DATETIME NULL COMMENT ''when the hold was placed''',
    'SELECT 1');
PREPARE evt_stmt FROM @evt_sql;
EXECUTE evt_stmt;
DEALLOCATE PREPARE evt_stmt;

-- Finding the sweep's candidates is the one hot query here, and it runs daily
-- over the whole table. Guarded the same way as the columns above.
SET @evt_index_sql := IF(@evt_allowed AND NOT EXISTS (
        SELECT 1 FROM information_schema.STATISTICS
        WHERE TABLE_SCHEMA = @evt_db AND TABLE_NAME = 'users'
          AND INDEX_NAME = 'idx_users_unverified_deletion'),
    'CREATE INDEX idx_users_unverified_deletion
       ON users (email_verified_at, account_deletion_scheduled_at)',
    'SELECT 1');
PREPARE evt_idx_stmt FROM @evt_index_sql;
EXECUTE evt_idx_stmt;
DEALLOCATE PREPARE evt_idx_stmt;

-- Backfill: give every already-unverified account the deadline it should have
-- had on the day it registered, so the first sweep after deploy does not
-- delete a five-day-old account the instant it runs. Repeatable: it only
-- fills rows the registration path would have written itself.
UPDATE users
   SET account_deletion_scheduled_at = DATE_ADD(created_at, INTERVAL 5 DAY)
 WHERE @evt_allowed
   AND email_verified_at IS NULL
   AND account_deletion_scheduled_at IS NULL;

UPDATE migrations SET version=53
 WHERE @evt_allowed AND version=52
   AND (SELECT COUNT(*) FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA=@evt_db AND TABLE_NAME='users' AND COLUMN_NAME='verification_token_hash')=1;
SELECT version AS resulting_migration_version FROM migrations;
