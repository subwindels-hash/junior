<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/** Retain listings referenced by orders while removing deleted items from sale. */
class Migration_Listing_soft_deletion extends CI_Migration {
    public static function tables() { return array(); }
    public static function statements() { return array(
        "ALTER TABLE marketplace_listings ADD COLUMN deleted_at DATETIME NULL"
    ); }
    public function up() {
        $has = false;
        foreach ($this->db->field_data('marketplace_listings') as $field) if ($field->name === 'deleted_at') $has = true;
        if (!$has) $this->db->query(self::statements()[0]);
    }
    public function down() { throw new RuntimeException('Listing deletion history cannot be dropped automatically.'); }
}
