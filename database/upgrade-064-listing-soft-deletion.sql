-- Back up first. Retain orders and listings; add a nullable deletion marker.
SET @listing_delete_allowed := (SELECT COUNT(*)=1 AND MIN(version) IN (63,64) FROM migrations);
SET @listing_delete_exists := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='marketplace_listings' AND COLUMN_NAME='deleted_at');
SET @listing_delete_sql := IF(@listing_delete_allowed AND @listing_delete_exists=0,
 'ALTER TABLE marketplace_listings ADD COLUMN deleted_at DATETIME NULL', 'SELECT 1');
PREPARE listing_delete_stmt FROM @listing_delete_sql;
EXECUTE listing_delete_stmt;
DEALLOCATE PREPARE listing_delete_stmt;
UPDATE migrations SET version=64 WHERE @listing_delete_allowed AND version=63
 AND EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='marketplace_listings' AND COLUMN_NAME='deleted_at' AND DATA_TYPE='datetime' AND IS_NULLABLE='YES');
SELECT version AS resulting_migration_version FROM migrations;
