-- Existing-install upgrade from migration 049 to 050: marketplace listing gallery images.
-- BACK UP FIRST. Do not import marvysocials.sql over a live database.
-- Preferred alternative: php index.php migrate latest
-- MySQL DDL auto-commits. Each operation is repeatable after partial failure.

SET @mpli_db := DATABASE();
SET @mpli_allowed := (SELECT COUNT(*) = 1 AND MIN(version) IN (49,50) FROM migrations);
SELECT IF(@mpli_allowed, 'Applying marketplace listing images upgrade 050',
    'NOT APPLIED: migrate to 049 first (or this database is newer than 050)') AS marketplace_listing_images_upgrade;

SET @mpli_sql := IF(@mpli_allowed,
    'CREATE TABLE IF NOT EXISTS marketplace_listing_images (
      id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
      listing_id BIGINT UNSIGNED NOT NULL,
      storage_key VARCHAR(255) NOT NULL,
      sort_order INT NOT NULL DEFAULT 0,
      created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      INDEX idx_mpli_listing_sort (listing_id, sort_order),
      CONSTRAINT fk_mpli_listing FOREIGN KEY (listing_id) REFERENCES marketplace_listings(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
    'SELECT 1');
PREPARE mpli_stmt FROM @mpli_sql;
EXECUTE mpli_stmt;
DEALLOCATE PREPARE mpli_stmt;

-- Backfill legacy primary images into the gallery table (idempotent).
SET @mpli_sql := IF(@mpli_allowed,
    'INSERT INTO marketplace_listing_images (listing_id, storage_key, sort_order, created_at)
     SELECT l.id, l.image, 0, COALESCE(l.created_at, UTC_TIMESTAMP())
     FROM marketplace_listings l
     WHERE l.image IS NOT NULL AND l.image <> ''''
       AND NOT EXISTS (
           SELECT 1 FROM marketplace_listing_images m WHERE m.listing_id = l.id AND m.storage_key = l.image
       )',
    'SELECT 1');
PREPARE mpli_stmt FROM @mpli_sql;
EXECUTE mpli_stmt;
DEALLOCATE PREPARE mpli_stmt;

UPDATE migrations SET version=50
 WHERE @mpli_allowed AND version=49
   AND (SELECT COUNT(*) FROM information_schema.TABLES
        WHERE TABLE_SCHEMA=@mpli_db AND TABLE_NAME='marketplace_listing_images')=1;
SELECT version AS resulting_migration_version FROM migrations;
