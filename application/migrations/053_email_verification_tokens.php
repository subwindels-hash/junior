<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/**
 * Migration 053 — email verification as a real, revocable credential.
 *
 * Before this migration a verification link was a signed token carrying the
 * user's public id: stateless, impossible to revoke, and reusable until it
 * expired. Nothing in the database said "this person still has to verify", so
 * the only thing that could answer that question was the link itself.
 *
 * The columns below move verification into the identity row, where every other
 * security decision already lives:
 *
 *   verification_token_hash        SHA-256 of the current token. Only the hash
 *                                  is stored, so a database read cannot mint a
 *                                  working link, and issuing a new token
 *                                  overwrites the old one — which is what makes
 *                                  "resend" invalidate the previous link.
 *   verification_token_expires_at  Independent of the five-day account
 *                                  deletion deadline: a link that has expired
 *                                  can be re-requested, an account that has
 *                                  aged out cannot.
 *   account_deletion_scheduled_at  When the sweep will remove this row. Written
 *                                  at registration (created_at + grace) so an
 *                                  operator can SEE the deadline and a support
 *                                  query can answer "when will this go?", and
 *                                  re-derived when the grace period changes.
 *   legal_hold / legal_hold_reason / legal_hold_at
 *                                  A hold the sweep must respect. A dispute, a
 *                                  law-enforcement request or an active
 *                                  investigation outranks a housekeeping rule;
 *                                  without this the sweep would destroy records
 *                                  somebody is entitled to keep.
 *
 * Deliberately NOT added:
 *   email_verified BOOLEAN  — `email_verified_at IS NULL` already answers it
 *                             and cannot drift out of sync with itself.
 *   status changes          — a pending account is still ACTIVE for sign-in;
 *                             verification gates ACCESS, not authentication.
 */
class Migration_Email_verification_tokens extends CI_Migration {

    public static function statements() {
        return array(
            "ALTER TABLE users
              ADD COLUMN verification_token_hash CHAR(64) NULL COMMENT 'sha256 of the current verification token; NULL = none outstanding',
              ADD COLUMN verification_token_expires_at DATETIME NULL COMMENT 'when the current token stops working',
              ADD COLUMN account_deletion_scheduled_at DATETIME NULL COMMENT 'created_at + grace; NULL once verified',
              ADD COLUMN legal_hold TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 = the sweep must never delete this account',
              ADD COLUMN legal_hold_reason VARCHAR(255) NULL COMMENT 'why the hold was placed',
              ADD COLUMN legal_hold_at DATETIME NULL COMMENT 'when the hold was placed'",

            // Finding the sweep's candidates is the one hot query here, and it
            // runs daily over the whole table.
            "CREATE INDEX idx_users_unverified_deletion
              ON users (email_verified_at, account_deletion_scheduled_at)",

            // Backfill: give every already-unverified account the deadline it
            // should have had on the day it registered, so the first sweep after
            // deploy does not delete a five-day-old account the instant it runs.
            "UPDATE users
                SET account_deletion_scheduled_at = DATE_ADD(created_at, INTERVAL 5 DAY)
              WHERE email_verified_at IS NULL
                AND account_deletion_scheduled_at IS NULL",
        );
    }

    /** No new tables; declared for the schema linter. */
    public static function tables() {
        return array();
    }

    public function up() {
        foreach (self::statements() as $sql) {
            // Every statement but the backfill is idempotent-guarded; the UPDATE
            // is naturally repeatable.
            if (stripos($sql, 'ADD COLUMN') !== false) {
                $missing = array();
                if (preg_match_all('/ADD COLUMN (\w+)/i', $sql, $m)) {
                    foreach ($m[1] as $col) {
                        if (!$this->column_exists('users', $col)) $missing[$col] = true;
                    }
                }
                if (!$missing) continue;
                if (count($missing) === count($this->columns_in($sql))) {
                    $this->db->query($sql);
                    continue;
                }
                foreach (array_keys($missing) as $col) {
                    $this->db->query('ALTER TABLE users ADD COLUMN '.$this->column_ddl($col));
                }
                continue;
            }
            if (stripos($sql, 'CREATE INDEX') !== false) {
                if ($this->index_exists('users', 'idx_users_unverified_deletion')) continue;
            }
            $this->db->query($sql);
        }
    }

    public function down() {
        // ALTER TABLE ... DROP INDEX is the form the rest of these migrations
        // use. Plain `DROP INDEX x ON t` is parsed inconsistently by the PDO
        // driver and silently leaves the index behind, which then makes the
        // DROP COLUMN below fail with a dangling-index error.
        if ($this->index_exists('users', 'idx_users_unverified_deletion')) {
            $this->db->query('ALTER TABLE users DROP INDEX idx_users_unverified_deletion');
        }
        foreach (array('verification_token_hash', 'verification_token_expires_at',
                       'account_deletion_scheduled_at', 'legal_hold',
                       'legal_hold_reason', 'legal_hold_at') as $col) {
            if (!$this->column_exists('users', $col)) continue;
            try {
                $this->db->query('ALTER TABLE users DROP COLUMN `'.$col.'`');
            } catch (Exception $e) {
                // An index still referencing the column aborts the drop. Drop
                // the index again and retry once, so an interrupted rollback
                // can always be finished by re-running it.
                $this->db->query('ALTER TABLE users DROP INDEX idx_users_unverified_deletion');
                $this->db->query('ALTER TABLE users DROP COLUMN `'.$col.'`');
            }
        }
    }

    /* ------------------------------ helpers ----------------------------- */

    private function columns_in($sql) {
        preg_match_all('/ADD COLUMN (\w+)/i', $sql, $m);
        return $m[1];
    }

    private function column_ddl($col) {
        $ddl = array(
            'verification_token_hash'
                => "`verification_token_hash` CHAR(64) NULL COMMENT 'sha256 of the current verification token; NULL = none outstanding'",
            'verification_token_expires_at'
                => "`verification_token_expires_at` DATETIME NULL COMMENT 'when the current token stops working'",
            'account_deletion_scheduled_at'
                => "`account_deletion_scheduled_at` DATETIME NULL COMMENT 'created_at + grace; NULL once verified'",
            'legal_hold'
                => "`legal_hold` TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 = the sweep must never delete this account'",
            'legal_hold_reason'
                => "`legal_hold_reason` VARCHAR(255) NULL COMMENT 'why the hold was placed'",
            'legal_hold_at'
                => "`legal_hold_at` DATETIME NULL COMMENT 'when the hold was placed'",
        );
        return $ddl[$col];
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
            return $row && (int)$row->n > 0;
        } catch (Exception $e) {
            return false;
        }
    }
}
