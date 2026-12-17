<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/** A separate administrative classification, never an escrow or fulfilment command. */
class Migration_Shop_order_manual_status extends CI_Migration {
    public static function tables() { return array('shop_order_status_overrides'); }
    public static function statements() { return array(
        "ALTER TABLE marketplace_orders ADD COLUMN manual_status VARCHAR(16) NULL COMMENT 'Super Admin classification; independent of escrow, payment and fulfilment'",
        "CREATE TABLE IF NOT EXISTS shop_order_status_overrides (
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
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    ); }
    public function up() {
        $has = false;
        foreach ($this->db->field_data('marketplace_orders') as $field) if ($field->name === 'manual_status') $has = true;
        foreach (self::statements() as $i => $sql) if ($i !== 0 || !$has) $this->db->query($sql);
    }
    public function down() { throw new RuntimeException('Manual order status history cannot be dropped automatically.'); }
}
