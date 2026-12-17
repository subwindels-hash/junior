-- Back up first. Adds a separate manual classification and permanent history.
-- This does not change payment, escrow workflow, delivery, shipment or refunds.
SET @shop_status_allowed := (SELECT COUNT(*)=1 AND MIN(version) IN (58,59) FROM migrations);
SET @shop_status_sql := IF(@shop_status_allowed AND NOT EXISTS (
 SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='marketplace_orders' AND COLUMN_NAME='manual_status'),
 'ALTER TABLE marketplace_orders ADD COLUMN manual_status VARCHAR(16) NULL COMMENT ''Super Admin classification; independent of escrow, payment and fulfilment''', 'SELECT 1');
PREPARE shop_status_stmt FROM @shop_status_sql;
EXECUTE shop_status_stmt;
DEALLOCATE PREPARE shop_status_stmt;
SET @shop_status_sql := IF(@shop_status_allowed,
'CREATE TABLE IF NOT EXISTS shop_order_status_overrides (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 order_id BIGINT UNSIGNED NOT NULL,
 actor_id BIGINT UNSIGNED NOT NULL,
 from_status VARCHAR(16) NOT NULL,
 to_status VARCHAR(16) NOT NULL,
 reason VARCHAR(500) NOT NULL,
 created_at DATETIME NOT NULL,
 INDEX idx_shop_override_order (order_id, id),
 CONSTRAINT fk_shop_override_order FOREIGN KEY (order_id) REFERENCES marketplace_orders(id),
 CONSTRAINT fk_shop_override_actor FOREIGN KEY (actor_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci', 'SELECT 1');
PREPARE shop_status_stmt FROM @shop_status_sql;
EXECUTE shop_status_stmt;
DEALLOCATE PREPARE shop_status_stmt;
UPDATE migrations SET version=59 WHERE @shop_status_allowed AND version=58
 AND EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='marketplace_orders' AND COLUMN_NAME='manual_status')
 AND (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='shop_order_status_overrides'
  AND COLUMN_NAME IN ('id','order_id','actor_id','from_status','to_status','reason','created_at'))=7;
SELECT version AS resulting_migration_version FROM migrations;
