<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/**
 * Gallery images for marketplace listings (multiple shelf images per listing).
 * The denormalized `marketplace_listings.image` column remains the primary/cover image.
 */
class Migration_Marketplace_listing_images extends CI_Migration {
    public static function tables() { return array('marketplace_listing_images'); }
    public static function statements() {
        return array(
            "CREATE TABLE IF NOT EXISTS marketplace_listing_images (
              id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
              listing_id BIGINT UNSIGNED NOT NULL,
              storage_key VARCHAR(255) NOT NULL,
              sort_order INT NOT NULL DEFAULT 0,
              created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              INDEX idx_mpli_listing_sort (listing_id, sort_order),
              CONSTRAINT fk_mpli_listing FOREIGN KEY (listing_id) REFERENCES marketplace_listings(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        );
    }

    public function up() {
        $sql = self::statements();
        if (!$this->db->query($sql[0])) throw new RuntimeException('Could not create marketplace listing images table');

        // Backfill: seed a gallery row for existing listings that already have a
        // primary image, so the gallery and the denormalized cover stay in sync.
        $this->db->query(
            "INSERT INTO marketplace_listing_images (listing_id, storage_key, sort_order, created_at)
             SELECT l.id, l.image, 0, COALESCE(l.created_at, UTC_TIMESTAMP())
             FROM marketplace_listings l
             WHERE l.image IS NOT NULL AND l.image <> ''
               AND NOT EXISTS (
                   SELECT 1 FROM marketplace_listing_images m WHERE m.listing_id = l.id AND m.storage_key = l.image
               )"
        );
    }

    public function down() {
        $this->db->query('DROP TABLE IF EXISTS marketplace_listing_images');
    }
}
