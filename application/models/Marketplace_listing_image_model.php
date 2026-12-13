<?php
defined('BASEPATH') OR exit('No direct script access allowed');

class Marketplace_listing_image_model extends MY_Model {
    protected $table = 'marketplace_listing_images';

    /**
     * Self-heal: create the gallery table if the migration hasn't been run yet.
     *
     * The DDL is a constant and the table name is the class's own property, but
     * neither is ever interpolated into a query: query() gets the finished
     * string, and CI3's escaping never runs on it. Everything dynamic here is
     * either a literal (the CREATE) or a bound parameter (the backfill), so a
     * value can never become SQL.
     */
    public function ensure_table() {
        if ($this->db->table_exists($this->table)) return true;
        try {
            $this->db->query(
                'CREATE TABLE IF NOT EXISTS marketplace_listing_images (
                    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    listing_id BIGINT UNSIGNED NOT NULL,
                    storage_key VARCHAR(255) NOT NULL,
                    sort_order INT NOT NULL DEFAULT 0,
                    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    INDEX idx_mpli_listing_sort (listing_id, sort_order),
                    CONSTRAINT fk_mpli_listing FOREIGN KEY (listing_id) REFERENCES marketplace_listings(id) ON DELETE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
            );
        } catch (Throwable $e) {
            log_message('error', 'marketplace_listing_images ensure_table failed: ' . $e->getMessage());
            return false;
        }

        // Backfill legacy primary images so existing listings keep their image.
        if ($this->db->table_exists($this->table)) {
            try {
                $this->db->query(
                    'INSERT INTO marketplace_listing_images (listing_id, storage_key, sort_order, created_at)
                     SELECT l.id, l.image, 0, COALESCE(l.created_at, UTC_TIMESTAMP())
                     FROM marketplace_listings l
                     WHERE l.image IS NOT NULL AND l.image <> \'\'
                       AND NOT EXISTS (
                           SELECT 1 FROM marketplace_listing_images m
                           WHERE m.listing_id = l.id AND m.storage_key = l.image
                       )'
                );
            } catch (Throwable $e) {
                log_message('error', 'marketplace_listing_images backfill failed: ' . $e->getMessage());
            }
        }
        return $this->db->table_exists($this->table);
    }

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
