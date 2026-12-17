<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/** Add the separately delegable bank review permission; no role gains it. */
class Migration_Bank_review_permission extends CI_Migration {
    public static function tables() { return array(); }
    public static function statements() { return array(); }
    public function up() {
        $this->db->query("INSERT INTO permissions (perm_key, category, description, created_at)
            SELECT 'users.verify_bank', 'users', 'Users verify bank', CURRENT_TIMESTAMP
            WHERE NOT EXISTS (SELECT 1 FROM permissions WHERE perm_key = 'users.verify_bank')");
    }
    // Preserve explicit grants on rollback; removing a permission can destroy
    // role configuration and the super-admin bypass does not depend on it.
    public function down() {}
}
