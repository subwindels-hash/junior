<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/** Hide removed/one-time addresses without deleting historical shipment FKs. */
class Migration_Customer_saved_addresses extends CI_Migration {
    public static function tables() { return array(); }
    public static function statements() { return array(
        "ALTER TABLE shipping_addresses ADD COLUMN is_saved TINYINT(1) NOT NULL DEFAULT 1"
    ); }
    public function up() {
        $has = false;
        foreach ($this->db->field_data('shipping_addresses') as $field) if ($field->name === 'is_saved') $has = true;
        if (!$has) $this->db->query(self::statements()[0]);
    }
    public function down() { throw new RuntimeException('Saved address history cannot be dropped automatically.'); }
}
