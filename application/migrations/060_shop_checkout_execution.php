<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/** One durable execution claim per saved checkout, never automatically reset. */
class Migration_Shop_checkout_execution extends CI_Migration {
    public static function tables() { return array('shop_checkout_executions'); }
    public static function statements() { return array(
        "CREATE TABLE IF NOT EXISTS shop_checkout_executions (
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
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    ); }
    public function up() { foreach (self::statements() as $sql) $this->db->query($sql); }
    public function down() { throw new RuntimeException('Checkout execution history cannot be dropped automatically.'); }
}
