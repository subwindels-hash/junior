<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/**
 * Migration 068 — bestdatanig catalogue coverage: the services that never came.
 *
 * `ProviderSyncService::sync_vtu_catalogue()` mirrors a vendor's price list
 * into `vtu_networks`, and `Vtu_network_model::active()` only returns the
 * networks an operator switched on. A service the vendor publishes for a
 * network this panel does not carry therefore could not be imported at all:
 * "Sync services" reported success, the network list looked fine, and the
 * services simply never appeared.
 *
 * Bestdatanig publishes three such groups:
 *   - Smile data (`SMILE_PLAN` in GET /api/network/),
 *   - NBAIS result-checker PINs (`exam_name: NBAIS` in GET /api/epin/),
 *   - NABTEB result-checker PINs — the network existed but was seeded off, so
 *     the sync never asked for its price list.
 *
 * Existing discos the adapter can pay (Jos, Benin, Kaduna) had no rows either;
 * they are added off, like the other extended discos, because electricity is a
 * variable-amount, hand-priced service.
 *
 * Data-only: no schema DDL. Existing rows are never overwritten, and every
 * imported product still arrives inactive and priced at vendor cost.
 */
class Migration_Bestdata_catalogue_coverage extends CI_Migration {

    /** Data-only migration: no DDL for the schema exporter to diff. */
    public static function tables() {
        return array();
    }

    public static function statements() {
        return array();
    }

    /** Networks a fixed-price vendor publishes, so they must be on. */
    private static function on_networks() {
        return array(
            // code, name, service_type
            array('SMILE-DATA', 'Smile Data', 'DATA'),
            array('NBAIS',      'NBAIS',      'EXAM_PIN'),
        );
    }

    /** Variable-amount networks added off, exactly like IBEDC/KEDCO. */
    private static function off_networks() {
        return array(
            array('JED',    'Jos Electric',    'ELECTRICITY'),
            array('BEDC',   'Benin Electric',  'ELECTRICITY'),
            array('KAEDCO', 'Kaduna Electric', 'ELECTRICITY'),
        );
    }

    public function up() {
        if (!$this->table_exists('vtu_networks') || !$this->table_exists('vtu_products')) return;

        require_once APPPATH.'libraries/Seeder.php';
        require_once APPPATH.'seeds/Core_seeder.php';

        $now = gmdate('Y-m-d H:i:s');
        $max_net = $this->db->select_max('sorting')->get('vtu_networks')->row();
        $net_sort = ($max_net && $max_net->sorting !== null) ? (int)$max_net->sorting + 1 : 0;

        $ids = array();
        foreach (array_merge(self::on_networks(), self::off_networks()) as $n) {
            list($code, $name, $service_type) = $n;
            $existing = $this->db->where('code', $code)->get('vtu_networks')->row();
            if ($existing) {
                $ids[$code] = (int)$existing->id;
                continue;
            }
            $this->db->insert('vtu_networks', array(
                'public_id'       => marvy_public_id(),
                'code'            => $code,
                'name'            => $name,
                'service_type'    => $service_type,
                'msisdn_prefixes' => null,
                'is_active'       => 0,
                'sorting'         => $net_sort++,
                'created_at'      => $now,
                'updated_at'      => $now,
            ));
            $ids[$code] = (int)$this->db->insert_id();
        }

        // Price lists the vendor actually publishes must be reachable by the
        // sync, so these two are switched on (their products still are not).
        foreach (self::on_networks() as $n) {
            if (empty($ids[$n[0]])) continue;
            $this->db->where('id', $ids[$n[0]])->update('vtu_networks', array(
                'is_active'  => 1,
                'updated_at' => $now,
            ));
        }

        // NABTEB was seeded inactive by migration 066; Bestdatanig carries its
        // PINs, and a switched-off network is skipped by the sync entirely.
        $nabteb = $this->db->where('code', 'NABTEB')->get('vtu_networks')->row();
        if ($nabteb) {
            $ids['NABTEB'] = (int)$nabteb->id;
            $this->db->where('id', $nabteb->id)->update('vtu_networks', array(
                'is_active'  => 1,
                'updated_at' => $now,
            ));
        }

        $max_prod = $this->db->select_max('sorting')->get('vtu_products')->row();
        $prod_sort = ($max_prod && $max_prod->sorting !== null) ? (int)$max_prod->sorting + 1 : 0;

        foreach (Core_seeder::standardvtu_products() as $p) {
            if (!in_array($p['network'], array('JED', 'BEDC', 'KAEDCO'), true)) continue;
            if (empty($ids[$p['network']])) continue;
            $exists = $this->db->where('network_id', $ids[$p['network']])
                               ->where('service_type', $p['service_type'])
                               ->where('code', $p['code'])
                               ->get('vtu_products')->row();
            if ($exists) continue;

            $this->db->insert('vtu_products', array(
                'public_id'        => marvy_public_id(),
                'network_id'       => $ids[$p['network']],
                'service_type'     => $p['service_type'],
                'code'             => $p['code'],
                'provider_code'    => $p['provider_code'] ?? null,
                'name'             => $p['name'],
                'validity'         => $p['validity'] ?? null,
                'face_value'       => $p['face_value'] ?? null,
                'price'            => $p['price'] ?? null,
                'provider_cost'    => $p['provider_cost'] ?? null,
                'discount_percent' => $p['discount_percent'] ?? '0.0000',
                'min_amount'       => $p['min_amount'] ?? null,
                'max_amount'       => $p['max_amount'] ?? null,
                'is_active'        => 0,
                'sorting'          => $prod_sort++,
                'created_at'       => $now,
                'updated_at'       => $now,
            ));
        }
    }

    public function down() {
        if (!$this->table_exists('vtu_products') || !$this->table_exists('vtu_networks')) return;

        require_once APPPATH.'seeds/Core_seeder.php';

        $starter = array();
        foreach (Core_seeder::standardvtu_products() as $p) {
            $starter[$p['network']][] = $p['code'];
        }

        foreach (array_merge(self::on_networks(), self::off_networks()) as $n) {
            $net = $this->db->where('code', $n[0])->get('vtu_networks')->row();
            if (!$net) continue;
            foreach (isset($starter[$n[0]]) ? $starter[$n[0]] : array() as $code) {
                $this->db->where('network_id', $net->id)->where('code', $code)
                         ->delete('vtu_products');
            }
            $remaining = $this->db->where('network_id', $net->id)->count_all_results('vtu_products');
            if ((int)$remaining === 0) {
                $this->db->where('id', $net->id)->delete('vtu_networks');
            }
        }
    }

    private function table_exists($table) {
        try {
            return $this->db->table_exists($table);
        } catch (Exception $e) {
            return true;
        }
    }
}
