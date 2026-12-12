-- Existing-install upgrade from migration 048 to 049: digital product external download links.
-- BACK UP FIRST. Do not import marvysocials.sql over a live database.
-- Preferred alternative: php index.php migrate latest
-- MySQL DDL auto-commits. Each operation is repeatable after partial failure.

SET @dp_db := DATABASE();
SET @dp_allowed := (SELECT COUNT(*) = 1 AND MIN(version) IN (48,49) FROM migrations);
SELECT IF(@dp_allowed, 'Applying digital product download link upgrade 049',
    'NOT APPLIED: migrate to 048 first (or this database is newer than 049)') AS digital_product_link_upgrade;

-- Relax file columns so a link-only digital product is valid.
SET @dp_sql := IF(@dp_allowed,
    'ALTER TABLE digital_products MODIFY COLUMN storage_key VARCHAR(255) NULL COMMENT ''path under the private storage/ directory, never web-accessible directly''',
    'SELECT 1');
PREPARE dp_stmt FROM @dp_sql;
EXECUTE dp_stmt;
DEALLOCATE PREPARE dp_stmt;

SET @dp_sql := IF(@dp_allowed,
    'ALTER TABLE digital_products MODIFY COLUMN original_filename VARCHAR(255) NULL',
    'SELECT 1');
PREPARE dp_stmt FROM @dp_sql;
EXECUTE dp_stmt;
DEALLOCATE PREPARE dp_stmt;

SET @dp_sql := IF(@dp_allowed,
    'ALTER TABLE digital_products MODIFY COLUMN mime_type VARCHAR(128) NULL',
    'SELECT 1');
PREPARE dp_stmt FROM @dp_sql;
EXECUTE dp_stmt;
DEALLOCATE PREPARE dp_stmt;

SET @dp_sql := IF(@dp_allowed,
    'ALTER TABLE digital_products MODIFY COLUMN size_bytes BIGINT UNSIGNED NULL',
    'SELECT 1');
PREPARE dp_stmt FROM @dp_sql;
EXECUTE dp_stmt;
DEALLOCATE PREPARE dp_stmt;

SET @dp_sql := IF(@dp_allowed AND (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA=@dp_db AND TABLE_NAME='digital_products' AND COLUMN_NAME='download_url') = 0,
    'ALTER TABLE digital_products ADD COLUMN download_url VARCHAR(2048) NULL COMMENT ''external download link (e.g. Google Drive) used when no stored file is attached'' AFTER size_bytes',
    'SELECT 1');
PREPARE dp_stmt FROM @dp_sql;
EXECUTE dp_stmt;
DEALLOCATE PREPARE dp_stmt;

UPDATE migrations SET version=49
 WHERE @dp_allowed AND version=48
   AND (SELECT COUNT(*) FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA=@dp_db AND TABLE_NAME='digital_products' AND COLUMN_NAME='download_url')=1;
SELECT version AS resulting_migration_version FROM migrations;
