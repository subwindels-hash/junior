-- Back up first. Existing rows remain visible; removed addresses are retained for shipment history.
SET @saved_address_allowed := (SELECT COUNT(*)=1 AND MIN(version) IN (61,62) FROM migrations);
SET @saved_address_exists := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='shipping_addresses' AND COLUMN_NAME='is_saved');
SET @saved_address_sql := IF(@saved_address_allowed AND @saved_address_exists=0,
 'ALTER TABLE shipping_addresses ADD COLUMN is_saved TINYINT(1) NOT NULL DEFAULT 1', 'SELECT 1');
PREPARE saved_address_stmt FROM @saved_address_sql;
EXECUTE saved_address_stmt;
DEALLOCATE PREPARE saved_address_stmt;
UPDATE migrations SET version=62 WHERE @saved_address_allowed AND version=61
 AND (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='shipping_addresses' AND COLUMN_NAME='is_saved')=1;
SELECT version AS resulting_migration_version FROM migrations;
