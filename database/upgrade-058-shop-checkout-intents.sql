-- Back up first. Records encrypted checkout evidence; no payments or orders are created.
-- Only apply after migration 057. A repeat at version 058 is harmless.
SET @shop_intents_allowed := (SELECT COUNT(*) = 1 AND MIN(version) IN (57,58) FROM migrations);
SET @shop_intents_sql := IF(@shop_intents_allowed,
'CREATE TABLE IF NOT EXISTS shop_checkout_intents (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  public_id CHAR(26) NOT NULL UNIQUE,
  user_id BIGINT UNSIGNED NOT NULL,
  payment_idempotency_key VARCHAR(128) NOT NULL UNIQUE,
  quote_fingerprint CHAR(64) NOT NULL,
  snapshot_hash CHAR(64) NOT NULL,
  snapshot_encrypted MEDIUMTEXT NOT NULL,
  total_base DECIMAL(20,8) NOT NULL,
  base_currency CHAR(3) NOT NULL,
  payment_method_code VARCHAR(64) NOT NULL,
  created_at DATETIME NOT NULL,
  INDEX idx_shop_intent_user (user_id, created_at),
  CONSTRAINT fk_shop_intent_user FOREIGN KEY (user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci', 'SELECT 1');
PREPARE shop_intents_stmt FROM @shop_intents_sql;
EXECUTE shop_intents_stmt;
DEALLOCATE PREPARE shop_intents_stmt;
UPDATE migrations SET version=58 WHERE @shop_intents_allowed AND version=57
 AND (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()
  AND TABLE_NAME='shop_checkout_intents' AND COLUMN_NAME IN ('id','public_id','user_id','payment_idempotency_key','quote_fingerprint','snapshot_hash','snapshot_encrypted','total_base','base_currency','payment_method_code','created_at'))=11
 AND EXISTS (SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='shop_checkout_intents' AND COLUMN_NAME='payment_idempotency_key' AND NON_UNIQUE=0);
SELECT version AS resulting_migration_version FROM migrations;
