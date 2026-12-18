-- Back up first. This adds an OFF-by-default control; it does not send money.
SET @payout_control_allowed := (SELECT COUNT(*)=1 AND MIN(version) IN (64,65) FROM migrations);
SET @payout_control_sql := IF(@payout_control_allowed,
 'CREATE TABLE IF NOT EXISTS giftcard_payout_control (id TINYINT UNSIGNED NOT NULL PRIMARY KEY, enabled TINYINT(1) NOT NULL DEFAULT 0, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci', 'SELECT 1');
PREPARE payout_control_stmt FROM @payout_control_sql;
EXECUTE payout_control_stmt;
DEALLOCATE PREPARE payout_control_stmt;
SET @payout_control_sql := IF(@payout_control_allowed, 'INSERT IGNORE INTO giftcard_payout_control (id, enabled) VALUES (1, 0)', 'SELECT 1');
PREPARE payout_control_stmt FROM @payout_control_sql;
EXECUTE payout_control_stmt;
DEALLOCATE PREPARE payout_control_stmt;
SET @payout_control_sql := IF(@payout_control_allowed,
 'UPDATE migrations SET version=65 WHERE version=64 AND EXISTS (SELECT 1 FROM giftcard_payout_control WHERE id=1)', 'SELECT 1');
PREPARE payout_control_stmt FROM @payout_control_sql;
EXECUTE payout_control_stmt;
DEALLOCATE PREPARE payout_control_stmt;
SELECT version AS resulting_migration_version FROM migrations;
