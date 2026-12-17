-- Backup first. Adds nullable review-event bindings; no existing payout is approved or changed.
SET @bank_binding_allowed := (SELECT COUNT(*) = 1 AND MIN(version) IN (56,57) FROM migrations);
SET @bank_binding_sql := IF(@bank_binding_allowed AND NOT EXISTS (
 SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='payout_requests' AND COLUMN_NAME='bank_review_history_id'),
 'ALTER TABLE payout_requests ADD COLUMN bank_review_history_id BIGINT UNSIGNED NULL COMMENT ''exact admin review event for bank payout''', 'SELECT 1');
PREPARE bank_binding_stmt FROM @bank_binding_sql;
EXECUTE bank_binding_stmt;
DEALLOCATE PREPARE bank_binding_stmt;
SET @bank_binding_sql := IF(@bank_binding_allowed AND NOT EXISTS (
 SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='prestmit_payouts' AND COLUMN_NAME='bank_review_history_id'),
 'ALTER TABLE prestmit_payouts ADD COLUMN bank_review_history_id BIGINT UNSIGNED NULL COMMENT ''exact admin review event for customer payout''', 'SELECT 1');
PREPARE bank_binding_stmt FROM @bank_binding_sql;
EXECUTE bank_binding_stmt;
DEALLOCATE PREPARE bank_binding_stmt;
UPDATE migrations SET version=57 WHERE @bank_binding_allowed AND version=56
 AND (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()
  AND TABLE_NAME IN ('payout_requests', 'prestmit_payouts') AND COLUMN_NAME='bank_review_history_id')=2;
SELECT version AS resulting_migration_version FROM migrations;
