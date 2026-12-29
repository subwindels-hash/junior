<?php
defined('BASEPATH') OR exit('No direct script access allowed');

class Vtu_network_model extends MY_Model {
    protected $table = 'vtu_networks';

    public function active($service_type = null){
        $this->db->where('is_active',1);
        if ($service_type) $this->db->where('service_type',$service_type);
        return $this->db->order_by('sorting','ASC')->get($this->table)->result();
    }

    /** Every network, switched on or not — the admin catalogue picker. */
    public function all_networks(){
        return $this->db->order_by('service_type','ASC')->order_by('sorting','ASC')
                        ->get($this->table)->result();
    }

    public function find_by_code($code){
        return $this->db->where('code',$code)->get($this->table)->row();
    }

    /**
     * Switch a whole network on or off for customers.
     *
     * ProviderSyncService reports a vendor network it could not import because
     * the network is switched off, and a disco the vendor pays may be seeded
     * off — without this there was no screen that could switch either back on,
     * so "some service didn't come" had no cure short of hand-written SQL.
     */
    public function set_active($id, $active){
        return $this->db->where('id', (int)$id)->update($this->table, array(
            'is_active'  => $active ? 1 : 0,
            'updated_at' => $this->now_utc(),
        ));
    }

    /**
     * Find, or create, the network row for a vendor catalogue code.
     *
     * A provider sync mirrors a price list into `vtu_networks`, and
     * `active()` only returns networks an operator switched on — so a vendor
     * that publishes a service for a network with no row here (Smile data,
     * NBAIS result-checker PINs) could never be imported: the sync asked
     * nothing, found nothing and still reported success. This is the missing
     * row, created on demand by ProviderSyncService.
     *
     * A new row is active so the products imported into it are reachable at
     * once; every imported product still arrives inactive and at cost, so
     * nothing becomes buyable until an admin prices and enables it.
     *
     * @return array array(0 => row|null, 1 => bool created)
     */
    public function ensure($code, $name, $service_type, $sorting = 0){
        $code = strtoupper(trim((string)$code));
        if ($code === '') return array(null, false);

        $row = $this->find_by_code($code);
        if ($row) return array($row, false);

        $label = trim((string)$name);
        $now   = $this->now_utc();
        $this->db->insert($this->table, array(
            'public_id'    => $this->new_public_id(),
            'code'         => $code,
            'name'         => $label !== '' ? substr($label, 0, 64) : substr($code, 0, 64),
            'service_type' => strtoupper(trim((string)$service_type)),
            'is_active'    => 1,
            'sorting'      => (int)$sorting,
            'created_at'   => $now,
            'updated_at'   => $now,
        ));

        return array($this->find_by_code($code), true);
    }
}
