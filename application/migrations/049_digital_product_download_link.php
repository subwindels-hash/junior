<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/**
 * Allow a digital product to be delivered by an external download link
 * (e.g. Google Drive) instead of an uploaded file stored on the server.
 */
class Migration_Digital_product_download_link extends CI_Migration {
    /**
     * ALTER-only: this migration relaxes columns on digital_products, which
     * 025_shop creates. tables() lists the tables a migration *creates*, and
     * down() deliberately drops nothing, so the list is empty.
     */
    public static function tables() { return array(); }
    public static function statements() {
        return array(
            "ALTER TABLE digital_products MODIFY COLUMN storage_key VARCHAR(255) NULL COMMENT 'path under the private storage/ directory, never web-accessible directly'",
            "ALTER TABLE digital_products MODIFY COLUMN original_filename VARCHAR(255) NULL",
            "ALTER TABLE digital_products MODIFY COLUMN mime_type VARCHAR(128) NULL",
            "ALTER TABLE digital_products MODIFY COLUMN size_bytes BIGINT UNSIGNED NULL",
            "ALTER TABLE digital_products ADD COLUMN download_url VARCHAR(2048) NULL COMMENT 'external download link (e.g. Google Drive) used when no stored file is attached' AFTER size_bytes",
        );
    }

    public function up() {
        $sql = self::statements();
        // Make file columns nullable (safe to re-run).
        if (!$this->db->query($sql[0])) throw new RuntimeException('Could not relax digital_products.storage_key');
        if (!$this->db->query($sql[1])) throw new RuntimeException('Could not relax digital_products.original_filename');
        if (!$this->db->query($sql[2])) throw new RuntimeException('Could not relax digital_products.mime_type');
        if (!$this->db->query($sql[3])) throw new RuntimeException('Could not relax digital_products.size_bytes');
        if (!$this->has_column('digital_products', 'download_url')) {
            if (!$this->db->query($sql[4])) {
                throw new RuntimeException('Could not add digital_products.download_url');
            }
        }
    }

    public function down() {
        if ($this->has_column('digital_products', 'download_url')) {
            $this->db->query('ALTER TABLE digital_products DROP COLUMN download_url');
        }
        // Not restoring NOT NULL on file columns: link-only rows may exist.
    }

    private function has_column($table, $column) {
        $result = $this->db->query(
            'SELECT COUNT(*) AS n FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=?',
            array($table, $column)
        );
        if (!$result || !($row = $result->row())) throw new RuntimeException('Could not inspect digital_products columns');
        return (int)$row->n > 0;
    }
}
