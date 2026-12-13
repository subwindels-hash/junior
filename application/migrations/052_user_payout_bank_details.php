<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/**
 * Migration 052 — a bank account the customer can save themselves.
 *
 * Until now a customer could only store bank details in one of two ways:
 *
 *   - the Prestmit verification rail (`payout_bank_accounts`), which needs a
 *     partner account, an API key and three environment flags; or
 *   - retyping the bank, NUBAN and account name on every earnings withdrawal,
 *     which kept the details on that one payout request and nowhere else.
 *
 * On an install without the payout partner — the common case, since a deposit
 * gateway is not a payout rail — the dashboard's Payout account page had
 * nothing to offer: every customer was told bank payouts were off and could
 * not save an account at all. That is accurate about automatic transfers and
 * useless to the person who simply wants to be paid.
 *
 * These columns hold the typed (unverified) account on the user row, so the
 * page can save one, the earnings withdrawal can use it without a retype, and
 * staff paying by hand still confirm the holder name with the bank. The number
 * is encrypted at rest exactly like the verified one; only bank name, last four
 * and the typed holder name are ever rendered.
 *
 * Nothing here makes an automatic transfer possible: the verified rail keeps
 * its own table and its own checks.
 */
class Migration_User_payout_bank_details extends CI_Migration {

    public static function statements() {
        return array(
            "ALTER TABLE users
              ADD COLUMN payout_bank_name VARCHAR(120) NULL COMMENT 'typed bank name, unverified payout account',
              ADD COLUMN payout_account_last4 CHAR(4) NULL COMMENT 'last four digits, safe to render',
              ADD COLUMN payout_account_encrypted TEXT NULL COMMENT 'full NUBAN, encrypted at rest',
              ADD COLUMN payout_account_name VARCHAR(160) NULL COMMENT 'holder name exactly as the customer typed it',
              ADD COLUMN payout_details_updated_at DATETIME NULL COMMENT 'when the customer last changed these details'",
        );
    }

    /** No new tables; declared for the schema linter. */
    public static function tables() {
        return array();
    }

    public function up() {
        foreach (self::statements() as $sql) {
            $wanted = array();
            if (preg_match_all('/ADD COLUMN (\w+)/i', $sql, $m)) $wanted = $m[1];
            $missing = array();
            foreach ($wanted as $col) {
                if (!$this->column_exists('users', $col)) $missing[] = $col;
            }
            if (!$missing) continue;
            if (count($missing) === count($wanted)) {
                $this->db->query($sql);
                continue;
            }
            // A previous attempt added some of them; add the rest one by one.
            foreach ($missing as $col) {
                $this->db->query('ALTER TABLE users ADD COLUMN '.$this->column_ddl($col));
            }
        }
    }

    public function down() {
        foreach (array('payout_bank_name', 'payout_account_last4', 'payout_account_encrypted',
                       'payout_account_name', 'payout_details_updated_at') as $col) {
            if ($this->column_exists('users', $col)) {
                $this->db->query('ALTER TABLE users DROP COLUMN `'.$col.'`');
            }
        }
    }

    private function column_ddl($col) {
        $ddl = array(
            'payout_bank_name'           => "`payout_bank_name` VARCHAR(120) NULL COMMENT 'typed bank name, unverified payout account'",
            'payout_account_last4'       => "`payout_account_last4` CHAR(4) NULL COMMENT 'last four digits, safe to render'",
            'payout_account_encrypted'   => "`payout_account_encrypted` TEXT NULL COMMENT 'full NUBAN, encrypted at rest'",
            'payout_account_name'        => "`payout_account_name` VARCHAR(160) NULL COMMENT 'holder name exactly as the customer typed it'",
            'payout_details_updated_at'  => "`payout_details_updated_at` DATETIME NULL COMMENT 'when the customer last changed these details'",
        );
        return $ddl[$col];
    }

    /* CI_Migration has no column_exists; portable across MySQL and SQLite. */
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
}
