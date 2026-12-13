-- Existing-install upgrade from migration 051 to 052: customer-saved payout bank details.
-- BACK UP FIRST. Do not import marvysocials.sql over a live database.
-- Preferred alternative: php index.php migrate latest
-- MySQL DDL auto-commits. Each operation is repeatable after partial failure.

SET @pbd_db := DATABASE();
SET @pbd_allowed := (SELECT COUNT(*) = 1 AND MIN(version) IN (51,52) FROM migrations);
SELECT IF(@pbd_allowed, 'Applying customer payout bank details upgrade 052',
    'NOT APPLIED: migrate to 051 first (or this database is newer than 052)') AS user_payout_bank_details_upgrade;

SET @pbd_sql := IF(@pbd_allowed AND NOT EXISTS (
        SELECT 1 FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = @pbd_db AND TABLE_NAME = 'users' AND COLUMN_NAME = 'payout_bank_name'),
    'ALTER TABLE users
       ADD COLUMN payout_bank_name VARCHAR(120) NULL COMMENT ''typed bank name, unverified payout account'',
       ADD COLUMN payout_account_last4 CHAR(4) NULL COMMENT ''last four digits, safe to render'',
       ADD COLUMN payout_account_encrypted TEXT NULL COMMENT ''full NUBAN, encrypted at rest'',
       ADD COLUMN payout_account_name VARCHAR(160) NULL COMMENT ''holder name exactly as the customer typed it'',
       ADD COLUMN payout_details_updated_at DATETIME NULL COMMENT ''when the customer last changed these details''',
    'SELECT 1');
PREPARE pbd_stmt FROM @pbd_sql;
EXECUTE pbd_stmt;
DEALLOCATE PREPARE pbd_stmt;

UPDATE migrations SET version=52
 WHERE @pbd_allowed AND version=51
   AND (SELECT COUNT(*) FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA=@pbd_db AND TABLE_NAME='users' AND COLUMN_NAME='payout_bank_name')=1;
SELECT version AS resulting_migration_version FROM migrations;
