<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/**
 * Listings are platform-owned: there is no seller join anywhere in this
 * model, on purpose. The storefront shelf is created, priced and fulfilled
 * by staff from the admin panel.
 */
class Marketplace_listing_model extends MY_Model {
    protected $table = 'marketplace_listings';

    private $deletion_schema_ready = null;

    /** Migration 064 is optional for reading legacy listings, not for deleting. */
    public function deletion_schema_ready() {
        if ($this->deletion_schema_ready !== null) return $this->deletion_schema_ready;
        $fields = $this->db->field_data($this->table);
        // An unavailable table or failed metadata read is not evidence that
        // the column is absent. Fail closed rather than reveal deleted rows.
        if (!is_array($fields) || !$fields) throw new RuntimeException('Marketplace listing schema could not be inspected.');
        foreach ($fields as $field) {
            $name = is_object($field) ? ($field->name ?? '') : ($field['name'] ?? '');
            if (strtolower((string)$name) === 'deleted_at') return $this->deletion_schema_ready = true;
        }
        return $this->deletion_schema_ready = false;
    }

    public function create(array $data) {
        if (!$this->db->insert($this->table, $data)) return false;
        return (int)$this->db->insert_id();
    }

    public function find_id($id) {
        return $this->db->where('id', (int)$id)->get($this->table)->row();
    }

    public function find_public($public_id, $active_only = false) {
        $ready = $this->deletion_schema_ready();
        $this->db->where('public_id', $public_id);
        if ($ready) $this->db->where('deleted_at IS NULL', null, false);
        if ($active_only) $this->db->where('status', 'ACTIVE');
        return $this->db->get($this->table)->row();
    }

    public function catalogue(array $filters = array(), $limit = 24, $offset = 0) {
        $this->catalogue_filters($filters);
        return $this->db
            ->select('marketplace_listings.*', false)
            ->order_by('marketplace_listings.created_at', 'DESC')
            ->limit($limit, $offset)->get()->result();
    }

    public function catalogue_count(array $filters = array()) {
        $this->catalogue_filters($filters);
        return (int)$this->db->count_all_results();
    }

    /** Featured shelf picks for the storefront header. */
    public function featured($limit = 6) {
        return $this->db
            ->where('status', 'ACTIVE')
            ->where('is_featured', 1)
            ->where("(marketplace_listings.product_type <> 'PHYSICAL' OR EXISTS (SELECT 1 FROM physical_products WHERE physical_products.listing_id = marketplace_listings.id AND physical_products.sku <> '' AND physical_products.requires_shipping = 1))", null, false)
            ->order_by('created_at', 'DESC')
            ->limit((int)$limit)->get($this->table)->result();
    }

    private function catalogue_filters(array $filters) {
        $this->db->from($this->table)
            ->where('status', 'ACTIVE')
            // An incomplete physical row may remain visible to staff while it
            // is being prepared, but must not appear on a customer shelf.
            ->where("(marketplace_listings.product_type <> 'PHYSICAL' OR EXISTS (SELECT 1 FROM physical_products WHERE physical_products.listing_id = marketplace_listings.id AND physical_products.sku <> '' AND physical_products.requires_shipping = 1))", null, false);
        if (!empty($filters['category'])) {
            $this->db->where('category', $filters['category']);
        }
        if (!empty($filters['type']) && in_array($filters['type'], array('DIGITAL', 'PHYSICAL'), true)) {
            $this->db->where('product_type', $filters['type']);
        }
        if (!empty($filters['search'])) {
            $term = trim($filters['search']);
            $this->db->group_start()
                ->like('title', $term)
                ->or_like('description', $term)
                ->group_end();
        }
    }

    public function update_fields($id, array $fields) {
        $fields['updated_at'] = $this->now_utc();
        $ready = $this->deletion_schema_ready();
        $this->db->where('id', (int)$id);
        if ($ready) $this->db->where('deleted_at IS NULL', null, false);
        return $this->db->update($this->table, $fields);
    }

    /** Atomically withdraw a listing without deleting order and delivery evidence. */
    public function soft_delete($id) {
        if (!$this->deletion_schema_ready()) return false;
        $now = $this->now_utc();
        $this->db->where('id', (int)$id)->where('deleted_at IS NULL', null, false)->update($this->table, array(
            'status' => 'ARCHIVED', 'is_featured' => 0, 'deleted_at' => $now, 'updated_at' => $now,
        ));
        return $this->db->affected_rows() === 1;
    }

    public function decrement_stock($id, $quantity) {
        $listing = $this->find_id($id);
        if (!$listing) return false;
        if ($listing->stock === null) return true;
        if ((int)$listing->stock < (int)$quantity) return false;
        // Optimistic compare-and-swap: two buyers who both saw the last unit
        // cannot both decrement it. This avoids a raw expression while keeping
        // the stock mutation atomic.
        $before = (int)$listing->stock;
        $this->db->where('id', (int)$id)->where('stock', $before)
            ->update($this->table, array(
                'stock' => $before - (int)$quantity,
                'updated_at' => $this->now_utc(),
            ));
        return $this->db->affected_rows() === 1;
    }

    public function restore_stock($id, $quantity) {
        $listing = $this->find_id($id);
        if (!$listing || $listing->stock === null) return true;
        $before = (int)$listing->stock;
        $this->db->where('id', (int)$id)->where('stock', $before)
            ->update($this->table, array(
                'stock' => $before + (int)$quantity,
                'updated_at' => $this->now_utc(),
            ));
        return $this->db->affected_rows() === 1;
    }

    public function admin_search(array $filters = array(), $limit = 25, $offset = 0) {
        $this->admin_filters($filters);
        return $this->db
            ->select('marketplace_listings.*', false)
            ->order_by('marketplace_listings.created_at', 'DESC')
            ->limit($limit, $offset)->get()->result();
    }

    public function admin_count(array $filters = array()) {
        $this->admin_filters($filters);
        return (int)$this->db->count_all_results();
    }

    private function admin_filters(array $filters) {
        $ready = $this->deletion_schema_ready();
        $this->db->from($this->table);
        if ($ready) $this->db->where('deleted_at IS NULL', null, false);
        if (!empty($filters['status'])) {
            $this->db->where('status', strtoupper($filters['status']));
        }
        if (!empty($filters['search'])) {
            $term = trim($filters['search']);
            $this->db->group_start()
                ->like('title', $term)
                ->or_like('public_id', $term)
                ->group_end();
        }
    }
}
