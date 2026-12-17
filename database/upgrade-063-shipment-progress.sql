-- Back up first. This only extends shipment progress and adds an optional estimate.
SET @ship_progress_allowed := (SELECT COUNT(*)=1 AND MIN(version) IN (62,63) FROM migrations);
SET @ship_progress_sql := IF(@ship_progress_allowed,
 'ALTER TABLE shop_order_shipments MODIFY COLUMN status VARCHAR(24) NOT NULL DEFAULT ''PENDING''', 'SELECT 1');
PREPARE ship_progress_stmt FROM @ship_progress_sql;
EXECUTE ship_progress_stmt;
DEALLOCATE PREPARE ship_progress_stmt;
SET @ship_eta_exists := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='shop_order_shipments' AND COLUMN_NAME='estimated_delivery_date');
SET @ship_progress_sql := IF(@ship_progress_allowed AND @ship_eta_exists=0,
 'ALTER TABLE shop_order_shipments ADD COLUMN estimated_delivery_date DATE NULL', 'SELECT 1');
PREPARE ship_progress_stmt FROM @ship_progress_sql;
EXECUTE ship_progress_stmt;
DEALLOCATE PREPARE ship_progress_stmt;
UPDATE migrations SET version=63 WHERE @ship_progress_allowed AND version=62
 AND EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='shop_order_shipments' AND COLUMN_NAME='status' AND CHARACTER_MAXIMUM_LENGTH>=24)
 AND EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='shop_order_shipments' AND COLUMN_NAME='estimated_delivery_date' AND DATA_TYPE='date');
SELECT version AS resulting_migration_version FROM migrations;
