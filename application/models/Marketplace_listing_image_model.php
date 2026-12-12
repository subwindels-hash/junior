<?php
defined('BASEPATH') OR exit('No direct script access allowed');

class Marketplace_listing_image_model extends MY_Model {
    protected $table = 'marketplace_listing_images';

    public function for_listing($listing_id) {
        if (!$this->db->table_exists($this->table)) return array();
        return $this->db->where('listing_id', (int)$listing_id)
            ->order_by('sort_order', 'ASC')->order_by('id', 'ASC')
            ->get($this->table)->result();
    }

    /**
     * Gallery images for display, with backward compat for legacy listings
     * that only have `marketplace_listings.image` set.
     */
    public function for_listing_with_legacy($listing) {
        if (!$listing) return array();
        $rows = $this->for_listing($listing->id);
        if (!empty($rows)) return $rows;
        if (!empty($listing->image)) {
            return array((object)array(
                'id' => 0,
                'listing_id' => (int)$listing->id,
                'storage_key' => $listing->image,
                'sort_order' => 0,
            ));
        }
        return array();
    }

    public function create(array $data) {
        $data['created_at'] = $this->now_utc();
        $this->db->insert($this->table, $data);
        return (int)$this->db->insert_id();
    }

    public function delete_for_listing($listing_id) {
        return $this->db->where('listing_id', (int)$listing_id)->delete($this->table);
    }

    public function delete_id($id, $listing_id) {
        return $this->db->where('id', (int)$id)
            ->where('listing_id', (int)$listing_id)
            ->delete($this->table);
    }

    public function find_id($id) {
        return $this->db->where('id', (int)$id)->get($this->table)->row();
    }
}
