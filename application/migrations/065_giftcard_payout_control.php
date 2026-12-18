<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/** Explicit opt-in for customer gift-card bank payouts; never enables transfers. */
class Migration_Giftcard_payout_control extends CI_Migration {
    public static function tables() { return array('giftcard_payout_control'); }
    public static function statements() { return array(
        "CREATE TABLE IF NOT EXISTS giftcard_payout_control (
          id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
          enabled TINYINT(1) NOT NULL DEFAULT 0,
          updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "INSERT IGNORE INTO giftcard_payout_control (id, enabled) VALUES (1, 0)"
    ); }
    public function up() { foreach (self::statements() as $sql) $this->db->query($sql); }
    public function down() { throw new RuntimeException('Payout control cannot be removed automatically.'); }
}
