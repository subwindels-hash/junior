-- Back up first. Existing shipment addresses are not assumed to be original snapshots.
SET @shipment_snapshot_allowed := (SELECT COUNT(*)=1 AND MIN(version) IN (60,61) FROM migrations);
SET @shipment_snapshot_exists := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='shop_order_shipments' AND COLUMN_NAME='address_snapshot_encrypted');
SET @shipment_snapshot_sql := IF(@shipment_snapshot_allowed AND @shipment_snapshot_exists=0,
 'ALTER TABLE shop_order_shipments ADD COLUMN address_snapshot_encrypted MEDIUMTEXT NULL', 'SELECT 1');
PREPARE shipment_snapshot_stmt FROM @shipment_snapshot_sql;
EXECUTE shipment_snapshot_stmt;
DEALLOCATE PREPARE shipment_snapshot_stmt;
UPDATE migrations SET version=61 WHERE @shipment_snapshot_allowed AND version=60
 AND (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='shop_order_shipments' AND COLUMN_NAME='address_snapshot_encrypted')=1;
SELECT version AS resulting_migration_version FROM migrations;
