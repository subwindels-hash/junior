<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/**
 * Migration 054 — a human-facing purchase order number on every marketplace
 * order.
 *
 * The internal reference (public_id, a 26-character public id) is right for
 * URLs and deduplication and wrong for humans: buyers quote it in support
 * tickets, staff read it aloud over the phone, and receipts show it. A
 * purchase order number is the standard e-commerce answer:
 *
 *   PO-2026-000125   (PO - creation year - the order's own id, zero-padded)
 *
 * Derived from the primary key on purpose: it needs no sequence table, no
 * lock, and it can never collide — two orders cannot share an id, so two
 * orders cannot share a number, even if they are created in the same second.
 * The year is the creation year, so numbers read in the order they happened.
 *
 * The backfill runs per row in PHP rather than as one UPDATE: the format is
 * built from each row's own id and created_at, and PHP string formatting
 * behaves identically on MySQL and on the SQLite dev database, where
 * MySQL-only functions like LPAD would not.
 *
 * The UNIQUE index is the database's own guarantee behind that reasoning —
 * a future code path that writes a duplicate number is rejected at write
 * time instead of showing two identical receipts.
 */
class Migration_Marketplace_order_po_number extends CI_Migration {

    public static function statements() {
        return array(
            "ALTER TABLE marketplace_orders
              ADD COLUMN po_number VARCHAR(24) NULL COMMENT 'human-facing purchase order number: PO-YYYY-NNNNNN from the order id'",

            "CREATE UNIQUE INDEX uq_mporder_po_number
              ON marketplace_orders (po_number)",
        );
    }

    /** No new tables; declared for the schema linter. */
    public static function tables() {
        return array();
    }

    public function up() {
        foreach (self::statements() as $sql) {
            if (stripos($sql, 'ADD COLUMN') !== false) {
                if ($this->column_exists('marketplace_orders', 'po_number')) continue;
                $this->db->query($sql);
                continue;
            }
            if (stripos($sql, 'CREATE UNIQUE INDEX') !== false) {
                if ($this->index_exists('marketplace_orders', 'uq_mporder_po_number')) continue;
            }
            $this->db->query($sql);
        }

        // Backfill every order that predates the column. Idempotent: rows that
        // already carry a number are left exactly as they are, so re-running
        // after an interrupted migration cannot rewrite history.
        $this->db->select('id, created_at, po_number');
        foreach ($this->db->get('marketplace_orders')->result() as $row) {
            if (!empty($row->po_number)) continue;
            $this->db->where('id', (int) $row->id)->update('marketplace_orders', array(
                'po_number' => self::format((int) $row->id, (string) $row->created_at),
            ));
        }
    }

    public function down() {
        if ($this->index_exists('marketplace_orders', 'uq_mporder_po_number')) {
            $this->db->query('ALTER TABLE marketplace_orders DROP INDEX uq_mporder_po_number');
        }
        if ($this->column_exists('marketplace_orders', 'po_number')) {
            try {
                $this->db->query('ALTER TABLE marketplace_orders DROP COLUMN `po_number`');
            } catch (Exception $e) {
                $this->db->query('ALTER TABLE marketplace_orders DROP INDEX uq_mporder_po_number');
                $this->db->query('ALTER TABLE marketplace_orders DROP COLUMN `po_number`');
            }
        }
    }

    /** PO-YYYY-NNNNNN — shared with Marketplace_order_model so writes agree. */
    public static function format($id, $created_at) {
        $year = gmdate('Y', strtotime($created_at.' UTC'));
        return sprintf('PO-%s-%06d', $year, (int) $id);
    }

    private function column_exists($table, $column) {
        try {
            foreach ($this->db->field_data($table) as $field) {
                if ($field->name === $column) return true;
            }
        } catch (Exception $e) {
            return false;
        }
        return false;
    }

    private function index_exists($table, $index) {
        try {
            $sql = "SELECT COUNT(*) AS n FROM information_schema.STATISTICS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?";
            $row = $this->db->query($sql, array($table, $index))->row();
            return $row && (int) $row->n > 0;
        } catch (Exception $e) {
            return false;
        }
    }
}
