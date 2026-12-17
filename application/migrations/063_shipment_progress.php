<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/** Extend carrier progress without changing payment or marketplace order status. */
class Migration_Shipment_progress extends CI_Migration {
    public static function tables() { return array(); }
    public static function statements() { return array(
        "ALTER TABLE shop_order_shipments MODIFY COLUMN status VARCHAR(24) NOT NULL DEFAULT 'PENDING'",
        "ALTER TABLE shop_order_shipments ADD COLUMN estimated_delivery_date DATE NULL"
    ); }
    public function up() {
        // MODIFY is idempotent; the new date is added only once on retry.
        $this->db->query(self::statements()[0]);
        $has = false;
        foreach ($this->db->field_data('shop_order_shipments') as $field) if ($field->name === 'estimated_delivery_date') $has = true;
        if (!$has) $this->db->query(self::statements()[1]);
    }
    public function down() { throw new RuntimeException('Shipment progress and dates cannot be dropped automatically.'); }
}
