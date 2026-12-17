-- Back up first. Adds durable execution claims; this SQL moves no money.
SET @shop_execution_allowed := (SELECT COUNT(*)=1 AND MIN(version) IN (59,60) FROM migrations);
SET @shop_execution_sql := IF(@shop_execution_allowed,
'CREATE TABLE IF NOT EXISTS shop_checkout_executions (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 intent_id BIGINT UNSIGNED NOT NULL UNIQUE,
 payment_transaction_id BIGINT UNSIGNED NOT NULL UNIQUE,
 status VARCHAR(24) NOT NULL,
 order_id BIGINT UNSIGNED NULL,
 reason_code VARCHAR(64) NULL,
 created_at DATETIME NOT NULL,
 updated_at DATETIME NOT NULL,
 INDEX idx_shop_execution_status (status, updated_at),
 CONSTRAINT fk_shop_execution_intent FOREIGN KEY (intent_id) REFERENCES shop_checkout_intents(id),
 CONSTRAINT fk_shop_execution_payment FOREIGN KEY (payment_transaction_id) REFERENCES payment_transactions(id),
 CONSTRAINT fk_shop_execution_order FOREIGN KEY (order_id) REFERENCES marketplace_orders(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci', 'SELECT 1');
PREPARE shop_execution_stmt FROM @shop_execution_sql;
EXECUTE shop_execution_stmt;
DEALLOCATE PREPARE shop_execution_stmt;
UPDATE migrations SET version=60 WHERE @shop_execution_allowed AND version=59
 AND (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='shop_checkout_executions'
  AND COLUMN_NAME IN ('id','intent_id','payment_transaction_id','status','order_id','reason_code','created_at','updated_at'))=8
 AND EXISTS (SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='shop_checkout_executions' AND COLUMN_NAME='intent_id' AND NON_UNIQUE=0)
 AND EXISTS (SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='shop_checkout_executions' AND COLUMN_NAME='payment_transaction_id' AND NON_UNIQUE=0);
SELECT version AS resulting_migration_version FROM migrations;
