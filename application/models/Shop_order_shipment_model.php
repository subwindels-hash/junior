<?php
defined('BASEPATH') OR exit('No direct script access allowed');

class Shop_order_shipment_model extends MY_Model {
    protected $table = 'shop_order_shipments';

    const STATUSES = array('PENDING', 'PROCESSING', 'READY_FOR_SHIPMENT', 'SHIPPED', 'OUT_FOR_DELIVERY', 'DELIVERED', 'CANCELLED', 'RETURNED');

    public function create(array $data) {
        $data['public_id'] = $this->new_public_id();
        $data['created_at'] = $this->now_utc();
        $data['updated_at'] = $this->now_utc();
        $this->db->insert($this->table, $data);
        return (int)$this->db->insert_id();
    }

    public function for_order($marketplace_order_id) {
        return $this->with_destination($this->db->where('marketplace_order_id', (int)$marketplace_order_id)->get($this->table)->row());
    }

    public function find_public($public_id) {
        $row = $this->db
            ->select($this->table.'.*, marketplace_orders.public_id AS order_public_id, '
                    .'marketplace_orders.buyer_id, marketplace_orders.status AS order_status, '
                    .'marketplace_orders.shipping_cost AS order_shipping_cost, marketplace_orders.gross_amount AS order_gross_amount, '
                    .'marketplace_orders.released_at AS order_released_at, '
                    .'marketplace_listings.title AS listing_title, '
                    .'physical_products.sku AS physical_sku, physical_products.weight_grams, '
                    .'physical_products.length_cm, physical_products.width_cm, physical_products.height_cm, '
                    .'shipping_methods.name AS shipping_method_name, shipping_methods.carrier AS method_carrier', false)
            ->from($this->table)
            ->join('marketplace_orders', 'marketplace_orders.id = '.$this->table.'.marketplace_order_id', 'left')
            ->join('marketplace_listings', 'marketplace_listings.id = marketplace_orders.listing_id', 'left')
            ->join('physical_products', 'physical_products.listing_id = marketplace_orders.listing_id', 'left')
            ->join('shipping_methods', 'shipping_methods.id = '.$this->table.'.shipping_method_id', 'left')
            ->where($this->table.'.public_id', $public_id)
            ->get()->row();
        return $this->with_destination($row);
    }

    /** An authenticated snapshot is authoritative. Never fall back to a mutable
     * address when a snapshot exists but cannot be decrypted. */
    private function with_destination($shipment) {
        if (!$shipment) return null;
        $shipment->destination = null;
        $shipment->destination_legacy = false;
        $shipment->destination_invalid = false;
        if (!empty($shipment->address_snapshot_encrypted)) {
            $ci =& get_instance();
            $ci->load->library('EncryptionService');
            $plain = $ci->encryptionservice->open($shipment->address_snapshot_encrypted);
            $destination = is_string($plain) ? json_decode($plain, true) : null;
            $fields = array('full_name', 'phone', 'line1', 'line2', 'city', 'state', 'postal_code', 'country_code');
            if (!is_array($destination)) $shipment->destination_invalid = true;
            else {
                foreach ($fields as $field) if (!isset($destination[$field]) || !is_string($destination[$field])) $shipment->destination_invalid = true;
                if (isset($destination['delivery_instructions']) && !is_string($destination['delivery_instructions'])) $shipment->destination_invalid = true;
                if (!$shipment->destination_invalid) $shipment->destination = (object)$destination;
            }
            if ($shipment->destination_invalid) log_message('error', 'A shipment destination snapshot could not be verified.');
        } else {
            // This is current saved data, not provably the original destination.
            $shipment->destination = $this->db->where('id', (int)$shipment->shipping_address_id)->get('shipping_addresses')->row();
            $shipment->destination_legacy = true;
        }
        return $shipment;
    }

    /** Compare-and-set shipment status used by ShopShippingService. */
    public function transition($id, $from, $to, array $extra = array()) {
        $from = strtoupper((string)$from);
        $to = strtoupper((string)$to);
        $fields = array_merge($extra, array('status' => $to, 'updated_at' => $this->now_utc()));
        $ok = $this->db->where('id', (int)$id)->where('status', $from)
            ->update($this->table, $fields);
        if (!$ok || $this->db->affected_rows() === 1) return $ok && $this->db->affected_rows() === 1;
        // MySQL reports zero affected rows when a same-state tracking edit
        // writes values identical to the current row. The compare-and-set is
        // still safe: confirm the row exists in the expected state rather than
        // treating every zero-row update as a successful race.
        if ($from !== $to) return false;
        $current = $this->db->where('id', (int)$id)->get($this->table)->row();
        return $current && strtoupper((string)$current->status) === $from;
    }

    /** Used only after the underlying marketplace order has been refunded. */
    public function cancel_after_refund($id) {
        $this->db->where('id', (int)$id)
            ->where('status !=', 'CANCELLED')
            ->update($this->table, array('status' => 'CANCELLED', 'updated_at' => $this->now_utc()));
        return $this->db->affected_rows() === 1;
    }

    public function update_status($id, $status, array $extra = array()) {
        $fields = array_merge($extra, array('status' => $status, 'updated_at' => $this->now_utc()));
        return $this->db->where('id', (int)$id)->update($this->table, $fields);
    }

    public function admin_search(array $filters = array(), $limit = 25, $offset = 0) {
        $this->db
            ->select($this->table.'.*, marketplace_orders.public_id AS order_public_id, '
                    .'marketplace_listings.title AS listing_title, users.username', false)
            ->from($this->table)
            ->join('marketplace_orders', 'marketplace_orders.id = '.$this->table.'.marketplace_order_id', 'left')
            ->join('marketplace_listings', 'marketplace_listings.id = marketplace_orders.listing_id', 'left')
            ->join('users', 'users.id = marketplace_orders.buyer_id', 'left');
        $this->admin_filters($filters);
        return $this->db
            ->order_by($this->table.'.created_at', 'DESC')
            ->limit($limit, $offset)->get()->result();
    }

    public function admin_count(array $filters = array()) {
        $this->db->from($this->table);
        $this->admin_filters($filters);
        return (int)$this->db->count_all_results();
    }

    private function admin_filters(array $f) {
        if (!empty($f['status'])) $this->db->where($this->table.'.status', strtoupper($f['status']));
    }
}
