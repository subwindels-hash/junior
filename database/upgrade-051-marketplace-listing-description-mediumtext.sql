-- Existing-install upgrade from migration 050 to 051: allow longer marketplace listing descriptions.
-- BACK UP FIRST. Do not import marvysocials.sql over a live database.
-- Preferred alternative: php index.php migrate latest
-- MySQL DDL auto-commits.

SET @mpld_db := DATABASE();
SET @mpld_allowed := (SELECT COUNT(*) = 1 AND MIN(version) IN (50,51) FROM migrations);
SELECT IF(@mpld_allowed, 'Applying marketplace listing description size upgrade 051',
    'NOT APPLIED: migrate to 050 first (or this database is newer than 051)') AS marketplace_listing_description_upgrade;

SET @mpld_sql := IF(@mpld_allowed,
    'ALTER TABLE marketplace_listings MODIFY COLUMN description MEDIUMTEXT NOT NULL',
    'SELECT 1');
PREPARE mpld_stmt FROM @mpld_sql;
EXECUTE mpld_stmt;
DEALLOCATE PREPARE mpld_stmt;

UPDATE migrations SET version=51
 WHERE @mpld_allowed AND version=50;
SELECT version AS resulting_migration_version FROM migrations;
