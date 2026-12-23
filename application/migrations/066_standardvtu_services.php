<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/**
 * Migration 066 — seed StandardVTU extended services catalogue (inactive).
 *
 * Adds the missing electricity discos (IBEDC, KEDCO), NABTEB exam PIN, and the
 * six customer-facing StandardVTU service families: RECHARGE_PIN, DATA_PIN,
 * BULK_SMS, SMM, BETTING, and VIRTUAL_CARD. No schema DDL is required because
 * vtu_networks/vtu_products/service_transactions already use VARCHAR(32) for
 * service_type and JSON for vtu_transactions.extra.
 *
 * Every row is seeded with is_active = 0 so operators confirm vendor pricing
 * and enable each service deliberately under Admin -> Catalogue. Insert-or-leave:
 * existing operator-edited rows are never overwritten.
 */
class Migration_Standardvtu_services extends CI_Migration {

    /** Data-only migration: no DDL for the schema exporter to diff. */
    public static function tables() {
        return array();
    }

    public static function statements() {
        return array();
    }

    public function up() {
        if (!$this->table_exists('vtu_networks') || !$this->table_exists('vtu_products')) return;

        require_once APPPATH.'libraries/Seeder.php';
        require_once APPPATH.'seeds/Core_seeder.php';

        $now = gmdate('Y-m-d H:i:s');
        $max_net = $this->db->select_max('sorting')->get('vtu_networks')->row();
        $net_sort = ($max_net && $max_net->sorting !== null) ? (int)$max_net->sorting + 1 : 0;

        $ids = array();
        foreach (Core_seeder::standardvtu_networks() as $n) {
            list($code, $name, $service_type, $prefixes) = $n;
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
                'msisdn_prefixes' => $prefixes,
                'is_active'       => 0,
                'sorting'         => $net_sort++,
                'created_at'      => $now,
                'updated_at'      => $now,
            ));
            $ids[$code] = (int)$this->db->insert_id();
        }

        $max_prod = $this->db->select_max('sorting')->get('vtu_products')->row();
        $prod_sort = ($max_prod && $max_prod->sorting !== null) ? (int)$max_prod->sorting + 1 : 0;

        foreach (Core_seeder::standardvtu_products() as $p) {
            $net_code = $p['network'];
            if (empty($ids[$net_code])) {
                $net_row = $this->db->where('code', $net_code)->get('vtu_networks')->row();
                if (!$net_row) continue;
                $ids[$net_code] = (int)$net_row->id;
            }
            $exists = $this->db->where('network_id', $ids[$net_code])
                               ->where('service_type', $p['service_type'])
                               ->where('code', $p['code'])
                               ->get('vtu_products')->row();
            if ($exists) continue;

            $this->db->insert('vtu_products', array(
                'public_id'        => marvy_public_id(),
                'network_id'       => $ids[$net_code],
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

        require_once APPPATH.'libraries/Seeder.php';
        require_once APPPATH.'seeds/Core_seeder.php';

        foreach (Core_seeder::standardvtu_products() as $p) {
            $this->db->where('service_type', $p['service_type'])
                     ->where('code', $p['code'])
                     ->delete('vtu_products');
        }
        foreach (Core_seeder::standardvtu_networks() as $n) {
            $net = $this->db->where('code', $n[0])->get('vtu_networks')->row();
            if (!$net) continue;
            $remaining = $this->db->where('network_id', $net->id)->count_all_results('vtu_products');
            if ((int)$remaining === 0) {
                $this->db->where('id', $net->id)->delete('vtu_networks');
            }
        }
    }

    private function table_exists($table) {
        try {
            return (bool)$this->db->table_exists($table);
        } catch (Exception $e) {
            return false;
        }
    }
}
