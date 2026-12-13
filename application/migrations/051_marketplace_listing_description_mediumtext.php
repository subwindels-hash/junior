<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/**
 * Allow marketplace listing descriptions to be as long as the vendor needs.
 */
class Migration_Marketplace_listing_description_mediumtext extends CI_Migration {
    /** ALTER-only: the table is created by 017_marketplace_catalogue. */
    public static function tables() { return array(); }
    public static function statements() {
        return array(
            "ALTER TABLE marketplace_listings MODIFY COLUMN description MEDIUMTEXT NOT NULL",
        );
    }

    public function up() {
        $sql = self::statements();
        if (!$this->db->query($sql[0])) {
            throw new RuntimeException('Could not expand marketplace listing description column');
        }
    }

    public function down() {
        // No downsize: data may exceed TEXT length.
    }
}
