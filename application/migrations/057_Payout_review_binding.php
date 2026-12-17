<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/** Payouts bind to a particular review event, not merely the current account. */
class Migration_Payout_review_binding extends CI_Migration {
    public static function tables() { return array(); }
    public static function statements() {
        return array(
            "ALTER TABLE payout_requests ADD COLUMN bank_review_history_id BIGINT UNSIGNED NULL COMMENT 'exact admin review event for bank payout'",
            "ALTER TABLE prestmit_payouts ADD COLUMN bank_review_history_id BIGINT UNSIGNED NULL COMMENT 'exact admin review event for customer payout'",
        );
    }
    public function up() {
        foreach (self::statements() as $sql) {
            preg_match('/ALTER TABLE (\\w+)/', $sql, $m);
            if (!$this->has_column($m[1])) $this->db->query($sql);
        }
    }
    public function down() {
        foreach (array('payout_requests', 'prestmit_payouts') as $table) {
            if ($this->has_column($table)) $this->db->query('ALTER TABLE '.$table.' DROP COLUMN bank_review_history_id');
        }
    }
    private function has_column($table) {
        foreach ($this->db->field_data($table) as $field) if ($field->name === 'bank_review_history_id') return true;
        return false;
    }
}
