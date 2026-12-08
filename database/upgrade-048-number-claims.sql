-- Existing-install upgrade from migration 047 to 048: HeroSMS activation claims.
-- BACK UP FIRST. Do not import marvysocials.sql over a live database.
-- Pause number purchases and workers on ALL nodes; upgrade all application nodes
-- before resuming. Older installations must reach 047 before running.
-- Preferred alternative: php index.php migrate latest
-- MySQL DDL auto-commits. Each operation is repeatable after partial failure.

SET @number_claims_db := DATABASE();
SET @number_claims_allowed := (SELECT COUNT(*) = 1 AND MIN(version) IN (47,48) FROM migrations);
SELECT IF(@number_claims_allowed, 'Applying number activation claims upgrade 048',
    'NOT APPLIED: migrate to 047 first (or this database is newer than 048)') AS number_claims_upgrade;

SET @number_claims_sql := IF(@number_claims_allowed,
    'CREATE TABLE IF NOT EXISTS number_activation_claims (
              id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
              provider_type VARCHAR(32) NOT NULL,
              activation_id VARCHAR(64) NOT NULL,
              service_transaction_id BIGINT UNSIGNED NOT NULL,
              created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              UNIQUE KEY uq_nac_activation (provider_type, activation_id),
              UNIQUE KEY uq_nac_transaction (service_transaction_id),
              CONSTRAINT fk_nac_transaction FOREIGN KEY (service_transaction_id) REFERENCES service_transactions(id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci', 'SELECT 1');
PREPARE number_claims_stmt FROM @number_claims_sql;
EXECUTE number_claims_stmt;
DEALLOCATE PREPARE number_claims_stmt;

SET @number_claims_sql := IF(@number_claims_allowed AND (SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA=@number_claims_db AND TABLE_NAME='virtual_numbers' AND INDEX_NAME='idx_vnum_provider_order') = 0,
    'ALTER TABLE virtual_numbers ADD INDEX idx_vnum_provider_order (provider_order_id)', 'SELECT 1');
PREPARE number_claims_stmt FROM @number_claims_sql;
EXECUTE number_claims_stmt;
DEALLOCATE PREPARE number_claims_stmt;

SET @number_claims_sql := IF(@number_claims_allowed AND (SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA=@number_claims_db AND TABLE_NAME='service_transactions' AND INDEX_NAME='idx_stx_domain_ref') = 0,
    'ALTER TABLE service_transactions ADD INDEX idx_stx_domain_ref (service_domain, provider_reference)', 'SELECT 1');
PREPARE number_claims_stmt FROM @number_claims_sql;
EXECUTE number_claims_stmt;
DEALLOCATE PREPARE number_claims_stmt;

UPDATE migrations SET version=48
 WHERE @number_claims_allowed AND version=47
   AND (SELECT COUNT(*) FROM information_schema.TABLES
        WHERE TABLE_SCHEMA=@number_claims_db AND TABLE_NAME='number_activation_claims')=1
   AND (SELECT COUNT(*) FROM information_schema.STATISTICS
        WHERE TABLE_SCHEMA=@number_claims_db AND TABLE_NAME='virtual_numbers' AND INDEX_NAME='idx_vnum_provider_order')=1
   AND (SELECT COUNT(*) FROM information_schema.STATISTICS
        WHERE TABLE_SCHEMA=@number_claims_db AND TABLE_NAME='service_transactions' AND INDEX_NAME='idx_stx_domain_ref')=2;
SELECT version AS resulting_migration_version FROM migrations;
