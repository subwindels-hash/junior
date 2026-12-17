<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/** Immutable encrypted destination for new physical shipments. Legacy rows remain unbackfilled. */
class Migration_Shipment_address_snapshot extends CI_Migration {
    public static function tables() { return array(); }
    public static function statements() { return array(
        "ALTER TABLE shop_order_shipments ADD COLUMN address_snapshot_encrypted MEDIUMTEXT NULL"
    ); }
    public function up() {
        $has = false;
        foreach ($this->db->field_data('shop_order_shipments') as $field) if ($field->name === 'address_snapshot_encrypted') $has = true;
        if (!$has) $this->db->query(self::statements()[0]);
    }
    public function down() { throw new RuntimeException('Shipment address evidence cannot be dropped automatically.'); }
}
