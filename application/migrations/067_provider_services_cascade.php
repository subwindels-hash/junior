<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/**
 * Migration 067 — cascade provider deletion to linked services and catalogue
 * products, and clean up already-orphaned imported rows across every domain.
 *
 * Historically fk_svc_provider, fk_vprod_provider, fk_nprod_provider,
 * fk_idprod_provider, and fk_gcprod_provider were created with ON DELETE SET
 * NULL. Any provider deleted directly in SQL or before this migration left
 * orphaned imported rows behind with provider_id = NULL and vendor metadata
 * still populated.
 *
 * This migration:
 *   1. Removes orphaned imported SMM services (provider_id IS NULL AND
 *      provider_service_id IS NOT NULL) that have no order, drip-feed, or
 *      subscription history (along with their pricing/favorite rows), and
 *      deactivates (INACTIVE, auto_price_sync = 0) any that still have history.
 *   2. Removes orphaned non-starter rows in number_products, giftcard_products,
 *      vtu_products, and identity_products that have no history/listings, and
 *      deactivates (is_active = 0) any that still carry history/listings.
 *      Genuine starter/seeded and manual rows are never touched.
 *   3. Switches all five provider_id foreign keys to ON DELETE CASCADE.
 */
class Migration_Provider_services_cascade extends CI_Migration {

    private static $fks = array(
        array('services',          'fk_svc_provider'),
        array('vtu_products',      'fk_vprod_provider'),
        array('number_products',   'fk_nprod_provider'),
        array('identity_products', 'fk_idprod_provider'),
        array('giftcard_products', 'fk_gcprod_provider'),
    );

    public static function tables() {
        return array();
    }

    public static function statements() {
        $out = array();
        foreach (self::$fks as $fk) {
            list($table, $constraint) = $fk;
            $out[] = "ALTER TABLE {$table} DROP FOREIGN KEY {$constraint}";
            $out[] = "ALTER TABLE {$table} ADD CONSTRAINT {$constraint} FOREIGN KEY (provider_id) REFERENCES providers(id) ON DELETE CASCADE";
        }
        return $out;
    }

    public function up() {
        $this->cleanup_orphaned_services();
        $this->cleanup_orphaned_catalogue();

        if (!$this->is_mysql()) return;
        foreach (self::$fks as $fk) {
            $this->replace_provider_fk($fk[0], $fk[1], 'CASCADE');
        }
    }

    public function down() {
        if (!$this->is_mysql()) return;
        foreach (self::$fks as $fk) {
            $this->replace_provider_fk($fk[0], $fk[1], 'SET NULL');
        }
    }

    /**
     * Delete orphaned imported SMM services with no history, and deactivate
     * any that still have orders, drip-feeds, or subscriptions. Manual services
     * (provider_id IS NULL AND provider_service_id IS NULL) are never touched.
     */
    public function cleanup_orphaned_services() {
        if (!$this->db->table_exists('services')) return;

        $orphans = $this->db->select('id')
            ->where('provider_id IS NULL', null, false)
            ->where('provider_service_id IS NOT NULL', null, false)
            ->get('services')->result();
        if (!$orphans) return;

        $deletable = array();
        $with_history = array();
        foreach ($orphans as $row) {
            $sid = (int)$row->id;
            $has_history = false;
            foreach (array('orders', 'dripfeed_orders', 'subscriptions') as $hist_table) {
                if (!$this->db->table_exists($hist_table)) continue;
                if ($this->db->where('service_id', $sid)->count_all_results($hist_table) > 0) {
                    $has_history = true;
                    break;
                }
            }
            if ($has_history) $with_history[] = $sid;
            else $deletable[] = $sid;
        }

        if (!empty($deletable)) {
            foreach (array('service_prices', 'user_service_prices', 'service_favorites') as $child_table) {
                if (!$this->db->table_exists($child_table)) continue;
                $this->db->where_in('service_id', $deletable)->delete($child_table);
            }
            $this->db->where_in('id', $deletable)->delete('services');
        }

        if (!empty($with_history)) {
            $this->db->where_in('id', $with_history)->update('services', array(
                'status'          => 'INACTIVE',
                'auto_price_sync' => 0,
            ));
        }
    }

    /**
     * Clean up orphaned vendor-synced rows across VTU, virtual numbers,
     * identity checks, and gift cards while preserving starter/seeded and
     * manually created rows.
     */
    public function cleanup_orphaned_catalogue() {
        $domains = array(
            array(
                'table'       => 'number_products',
                'orphan_sql'  => '(provider_country IS NOT NULL OR provider_product IS NOT NULL)',
                'seed_codes'  => array(),
                'refs'        => array(array('virtual_numbers', 'product_id')),
            ),
            array(
                'table'       => 'giftcard_products',
                'orphan_sql'  => 'provider_product_id IS NOT NULL',
                'seed_codes'  => array(),
                'refs'        => array(
                    array('giftcard_orders', 'product_id'),
                    array('marketplace_listings', 'giftcard_product_id'),
                ),
            ),
            array(
                'table'       => 'vtu_products',
                'orphan_sql'  => 'provider_code IS NOT NULL',
                'seed_codes'  => self::seeded_vtu_codes(),
                'refs'        => array(array('vtu_transactions', 'product_id')),
            ),
            array(
                'table'       => 'identity_products',
                'orphan_sql'  => 'provider_code IS NOT NULL',
                'seed_codes'  => array('NIN_BASIC', 'BVN_BASIC', 'NIN_PHONE'),
                'refs'        => array(array('identity_checks', 'product_id')),
            ),
        );

        foreach ($domains as $d) {
            if (!$this->db->table_exists($d['table'])) continue;

            $q = $this->db->select('id')
                ->where('provider_id IS NULL', null, false)
                ->where($d['orphan_sql'], null, false);
            if (!empty($d['seed_codes'])) {
                $q->where_not_in('code', $d['seed_codes']);
            }
            $rows = $q->get($d['table'])->result();
            if (!$rows) continue;

            $deletable = array();
            $with_history = array();
            foreach ($rows as $row) {
                $pid = (int)$row->id;
                $referenced = false;
                foreach ($d['refs'] as $ref) {
                    list($ref_table, $col) = $ref;
                    if (!$this->db->table_exists($ref_table)) continue;
                    if ($this->db->where($col, $pid)->count_all_results($ref_table) > 0) {
                        $referenced = true;
                        break;
                    }
                }
                if ($referenced) $with_history[] = $pid;
                else $deletable[] = $pid;
            }

            if (!empty($deletable)) {
                $this->db->where_in('id', $deletable)->delete($d['table']);
            }
            if (!empty($with_history)) {
                $this->db->where_in('id', $with_history)->update($d['table'], array('is_active' => 0));
            }
        }
    }

    /** Exact starter vtu_products codes seeded with provider_code != NULL. */
    public static function seeded_vtu_codes() {
        return array(
            'MTN-500MB', 'MTN-1GB', 'GLO-1GB', 'AIRTEL-1GB', '9MOBILE-1GB',
            'DSTV-PADI', 'DSTV-COMPACT', 'GOTV-SMALLIE', 'STARTIMES-BASIC',
            'WAEC-PIN', 'NECO-PIN', 'JAMB-PIN', 'NABTEB-PIN',
            'MTN-RPIN-50', 'MTN-RPIN-100', 'MTN-RPIN-200', 'MTN-RPIN-300', 'MTN-RPIN-500', 'MTN-RPIN-1000',
            'GLO-RPIN-50', 'GLO-RPIN-100', 'GLO-RPIN-200', 'GLO-RPIN-300', 'GLO-RPIN-500', 'GLO-RPIN-1000',
            'AIRTEL-RPIN-50', 'AIRTEL-RPIN-100', 'AIRTEL-RPIN-200', 'AIRTEL-RPIN-300', 'AIRTEL-RPIN-500', 'AIRTEL-RPIN-1000',
            '9MOBILE-RPIN-50', '9MOBILE-RPIN-100', '9MOBILE-RPIN-200', '9MOBILE-RPIN-300', '9MOBILE-RPIN-500', '9MOBILE-RPIN-1000',
            'MTN-DPIN-1GB', 'GLO-DPIN-1GB', 'AIRTEL-DPIN-1GB', '9MOBILE-DPIN-1GB',
            'BULK-SMS-STD',
            'SVT-IG-FOLLOWERS', 'SVT-IG-LIKES', 'SVT-IG-VIEWS', 'SVT-IG-SUBSCRIBERS',
            'SVT-FB-FOLLOWERS', 'SVT-FB-LIKES', 'SVT-FB-VIEWS', 'SVT-FB-SUBSCRIBERS',
            'SVT-YT-FOLLOWERS', 'SVT-YT-LIKES', 'SVT-YT-VIEWS', 'SVT-YT-SUBSCRIBERS',
            'SVT-TT-FOLLOWERS', 'SVT-TT-LIKES', 'SVT-TT-VIEWS', 'SVT-TT-SUBSCRIBERS',
            'BET9JA-FUND', 'SPORTYBET-FUND', '1XBET-FUND', 'BETWAY-FUND',
            'VCARD-USD-NEW', 'VCARD-NGN-NEW',
        );
    }

    private function is_mysql() {
        return isset($this->db->dbdriver) && strpos(strtolower((string)$this->db->dbdriver), 'mysql') !== false;
    }

    private function replace_provider_fk($table, $constraint, $on_delete) {
        if (!$this->db->table_exists($table)) return;

        $existing = $this->db->query(
            "SELECT k.CONSTRAINT_NAME AS name, r.DELETE_RULE AS delete_rule
             FROM information_schema.KEY_COLUMN_USAGE k
             LEFT JOIN information_schema.REFERENTIAL_CONSTRAINTS r
               ON r.CONSTRAINT_SCHEMA = k.TABLE_SCHEMA
              AND r.TABLE_NAME = k.TABLE_NAME
              AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME
             WHERE k.TABLE_SCHEMA = DATABASE()
               AND k.TABLE_NAME = ?
               AND k.COLUMN_NAME = 'provider_id'
               AND k.REFERENCED_TABLE_NAME = 'providers'",
            array($table)
        )->result();

        $already_target = false;
        foreach ($existing as $fk) {
            if ($fk->name === $constraint && strtoupper((string)$fk->delete_rule) === $on_delete) {
                $already_target = true;
                continue;
            }
            $safe_name = preg_replace('/[^A-Za-z0-9_]/', '', (string)$fk->name);
            if ($safe_name !== '') {
                $this->db->query(sprintf('ALTER TABLE `%s` DROP FOREIGN KEY `%s`', $table, $safe_name));
            }
        }
        if (!$already_target) {
            $this->db->query(sprintf(
                'ALTER TABLE `%s` ADD CONSTRAINT `%s` FOREIGN KEY (`provider_id`) REFERENCES `providers`(`id`) ON DELETE %s',
                $table, $constraint, $on_delete
            ));
        }
    }
}
