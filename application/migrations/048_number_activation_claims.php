<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/**
 * One upstream activation can belong to at most one panel transaction.
 * Claims are retained even after cancellation/refund: the vendor can still
 * retain messages for that activation. The key is global per vendor, not per
 * provider row or API key, so duplicate accounts and rotated keys cannot
 * assign the same activation to two customers.
 */
class Migration_Number_activation_claims extends CI_Migration {
    public static function tables() { return array('number_activation_claims'); }
    public static function statements() {
        return array(
            "CREATE TABLE IF NOT EXISTS number_activation_claims (
              id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
              provider_type VARCHAR(32) NOT NULL,
              activation_id VARCHAR(64) NOT NULL,
              service_transaction_id BIGINT UNSIGNED NOT NULL,
              created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              UNIQUE KEY uq_nac_activation (provider_type, activation_id),
              UNIQUE KEY uq_nac_transaction (service_transaction_id),
              CONSTRAINT fk_nac_transaction FOREIGN KEY (service_transaction_id) REFERENCES service_transactions(id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "ALTER TABLE virtual_numbers ADD INDEX idx_vnum_provider_order (provider_order_id)",
            "ALTER TABLE service_transactions ADD INDEX idx_stx_domain_ref (service_domain, provider_reference)",
        );
    }
    public function up() {
        $sql = self::statements();
        if (!$this->db->query($sql[0])) throw new RuntimeException('Could not create number activation claims');
        // MySQL DDL auto-commits. A restart after a partially applied upgrade
        // must not fail merely because an earlier index was already created.
        if (!$this->has_index('virtual_numbers', 'idx_vnum_provider_order') && !$this->db->query($sql[1])) {
            throw new RuntimeException('Could not index number references');
        }
        if (!$this->has_index('service_transactions', 'idx_stx_domain_ref') && !$this->db->query($sql[2])) {
            throw new RuntimeException('Could not index transaction references');
        }
    }
    public function down() {
        $this->db->query('DROP TABLE IF EXISTS number_activation_claims');
        if ($this->has_index('virtual_numbers', 'idx_vnum_provider_order')) {
            $this->db->query('ALTER TABLE virtual_numbers DROP INDEX idx_vnum_provider_order');
        }
        if ($this->has_index('service_transactions', 'idx_stx_domain_ref')) {
            $this->db->query('ALTER TABLE service_transactions DROP INDEX idx_stx_domain_ref');
        }
    }
    private function has_index($table, $index) {
        $result = $this->db->query('SELECT COUNT(*) AS n FROM information_schema.STATISTICS '
            .'WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND INDEX_NAME=?', array($table, $index));
        if (!$result || !($row = $result->row())) throw new RuntimeException('Could not inspect number claim indexes');
        return (int)$row->n > 0;
    }
}
