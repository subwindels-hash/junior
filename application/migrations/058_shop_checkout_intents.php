<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/** Durable evidence of the customer's gateway checkout, before provider contact. */
class Migration_Shop_checkout_intents extends CI_Migration {
    public static function tables() { return array('shop_checkout_intents'); }
    public static function statements() { return array(
        "CREATE TABLE IF NOT EXISTS shop_checkout_intents (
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
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    ); }
    public function up() { foreach (self::statements() as $sql) $this->db->query($sql); }
    // Financial history must not disappear on a migration rollback.
    public function down() { throw new RuntimeException('Shop checkout intent history cannot be dropped automatically.'); }
}
