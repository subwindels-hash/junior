-- Back up first. Cleans up orphaned vendor-synced rows across SMM services,
-- VTU products (airtime/data/cable/electricity/PINs/etc.), virtual numbers,
-- identity checks, and gift cards (without touching starter/seeded rows,
-- manual rows, or rows with order history), and switches all five provider_id
-- foreign keys from ON DELETE SET NULL to ON DELETE CASCADE (migration 067).
SET @p067_allowed := (SELECT COUNT(*)=1 AND MIN(version) IN (66,67) FROM migrations);

-- 1. Remove pricing/favorite child rows for orphaned imported SMM services with no history.
SET @p067_sql := IF(@p067_allowed, 'DELETE sp FROM service_prices sp INNER JOIN services s ON s.id = sp.service_id WHERE s.provider_id IS NULL AND s.provider_service_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM orders o WHERE o.service_id = s.id) AND NOT EXISTS (SELECT 1 FROM dripfeed_orders d WHERE d.service_id = s.id) AND NOT EXISTS (SELECT 1 FROM subscriptions sub WHERE sub.service_id = s.id)', 'SELECT 1');
PREPARE p067_stmt FROM @p067_sql; EXECUTE p067_stmt; DEALLOCATE PREPARE p067_stmt;

SET @p067_sql := IF(@p067_allowed, 'DELETE usp FROM user_service_prices usp INNER JOIN services s ON s.id = usp.service_id WHERE s.provider_id IS NULL AND s.provider_service_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM orders o WHERE o.service_id = s.id) AND NOT EXISTS (SELECT 1 FROM dripfeed_orders d WHERE d.service_id = s.id) AND NOT EXISTS (SELECT 1 FROM subscriptions sub WHERE sub.service_id = s.id)', 'SELECT 1');
PREPARE p067_stmt FROM @p067_sql; EXECUTE p067_stmt; DEALLOCATE PREPARE p067_stmt;

SET @p067_sql := IF(@p067_allowed, 'DELETE sf FROM service_favorites sf INNER JOIN services s ON s.id = sf.service_id WHERE s.provider_id IS NULL AND s.provider_service_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM orders o WHERE o.service_id = s.id) AND NOT EXISTS (SELECT 1 FROM dripfeed_orders d WHERE d.service_id = s.id) AND NOT EXISTS (SELECT 1 FROM subscriptions sub WHERE sub.service_id = s.id)', 'SELECT 1');
PREPARE p067_stmt FROM @p067_sql; EXECUTE p067_stmt; DEALLOCATE PREPARE p067_stmt;

-- 2. Delete orphaned imported SMM services that have no history; deactivate those that do.
SET @p067_sql := IF(@p067_allowed, 'DELETE FROM services WHERE provider_id IS NULL AND provider_service_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM orders o WHERE o.service_id = services.id) AND NOT EXISTS (SELECT 1 FROM dripfeed_orders d WHERE d.service_id = services.id) AND NOT EXISTS (SELECT 1 FROM subscriptions sub WHERE sub.service_id = services.id)', 'SELECT 1');
PREPARE p067_stmt FROM @p067_sql; EXECUTE p067_stmt; DEALLOCATE PREPARE p067_stmt;

SET @p067_sql := IF(@p067_allowed, 'UPDATE services SET status = ''INACTIVE'', auto_price_sync = 0 WHERE provider_id IS NULL AND provider_service_id IS NOT NULL', 'SELECT 1');
PREPARE p067_stmt FROM @p067_sql; EXECUTE p067_stmt; DEALLOCATE PREPARE p067_stmt;

-- 3. Clean up orphaned virtual number products (no seeded rows exist).
SET @p067_sql := IF(@p067_allowed, 'DELETE FROM number_products WHERE provider_id IS NULL AND (provider_country IS NOT NULL OR provider_product IS NOT NULL) AND NOT EXISTS (SELECT 1 FROM virtual_numbers vn WHERE vn.product_id = number_products.id)', 'SELECT 1');
PREPARE p067_stmt FROM @p067_sql; EXECUTE p067_stmt; DEALLOCATE PREPARE p067_stmt;

SET @p067_sql := IF(@p067_allowed, 'UPDATE number_products SET is_active = 0 WHERE provider_id IS NULL AND (provider_country IS NOT NULL OR provider_product IS NOT NULL)', 'SELECT 1');
PREPARE p067_stmt FROM @p067_sql; EXECUTE p067_stmt; DEALLOCATE PREPARE p067_stmt;

-- 4. Clean up orphaned gift card products (no seeded rows exist).
SET @p067_sql := IF(@p067_allowed, 'DELETE FROM giftcard_products WHERE provider_id IS NULL AND provider_product_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM giftcard_orders go WHERE go.product_id = giftcard_products.id) AND NOT EXISTS (SELECT 1 FROM marketplace_listings ml WHERE ml.giftcard_product_id = giftcard_products.id)', 'SELECT 1');
PREPARE p067_stmt FROM @p067_sql; EXECUTE p067_stmt; DEALLOCATE PREPARE p067_stmt;

SET @p067_sql := IF(@p067_allowed, 'UPDATE giftcard_products SET is_active = 0 WHERE provider_id IS NULL AND provider_product_id IS NOT NULL', 'SELECT 1');
PREPARE p067_stmt FROM @p067_sql; EXECUTE p067_stmt; DEALLOCATE PREPARE p067_stmt;

-- 5. Clean up orphaned non-starter VTU products (airtime, data, cable, electricity, PINs, etc.).
SET @p067_vtu_seeds := '''MTN-500MB'',''MTN-1GB'',''GLO-1GB'',''AIRTEL-1GB'',''9MOBILE-1GB'',''DSTV-PADI'',''DSTV-COMPACT'',''GOTV-SMALLIE'',''STARTIMES-BASIC'',''WAEC-PIN'',''NECO-PIN'',''JAMB-PIN'',''NABTEB-PIN'',''MTN-RPIN-50'',''MTN-RPIN-100'',''MTN-RPIN-200'',''MTN-RPIN-300'',''MTN-RPIN-500'',''MTN-RPIN-1000'',''GLO-RPIN-50'',''GLO-RPIN-100'',''GLO-RPIN-200'',''GLO-RPIN-300'',''GLO-RPIN-500'',''GLO-RPIN-1000'',''AIRTEL-RPIN-50'',''AIRTEL-RPIN-100'',''AIRTEL-RPIN-200'',''AIRTEL-RPIN-300'',''AIRTEL-RPIN-500'',''AIRTEL-RPIN-1000'',''9MOBILE-RPIN-50'',''9MOBILE-RPIN-100'',''9MOBILE-RPIN-200'',''9MOBILE-RPIN-300'',''9MOBILE-RPIN-500'',''9MOBILE-RPIN-1000'',''MTN-DPIN-1GB'',''GLO-DPIN-1GB'',''AIRTEL-DPIN-1GB'',''9MOBILE-DPIN-1GB'',''BULK-SMS-STD'',''SVT-IG-FOLLOWERS'',''SVT-IG-LIKES'',''SVT-IG-VIEWS'',''SVT-IG-SUBSCRIBERS'',''SVT-FB-FOLLOWERS'',''SVT-FB-LIKES'',''SVT-FB-VIEWS'',''SVT-FB-SUBSCRIBERS'',''SVT-YT-FOLLOWERS'',''SVT-YT-LIKES'',''SVT-YT-VIEWS'',''SVT-YT-SUBSCRIBERS'',''SVT-TT-FOLLOWERS'',''SVT-TT-LIKES'',''SVT-TT-VIEWS'',''SVT-TT-SUBSCRIBERS'',''BET9JA-FUND'',''SPORTYBET-FUND'',''1XBET-FUND'',''BETWAY-FUND'',''VCARD-USD-NEW'',''VCARD-NGN-NEW''';
SET @p067_sql := IF(@p067_allowed, CONCAT('DELETE FROM vtu_products WHERE provider_id IS NULL AND provider_code IS NOT NULL AND code NOT IN (', @p067_vtu_seeds, ') AND NOT EXISTS (SELECT 1 FROM vtu_transactions vt WHERE vt.product_id = vtu_products.id)'), 'SELECT 1');
PREPARE p067_stmt FROM @p067_sql; EXECUTE p067_stmt; DEALLOCATE PREPARE p067_stmt;

SET @p067_sql := IF(@p067_allowed, CONCAT('UPDATE vtu_products SET is_active = 0 WHERE provider_id IS NULL AND provider_code IS NOT NULL AND code NOT IN (', @p067_vtu_seeds, ')'), 'SELECT 1');
PREPARE p067_stmt FROM @p067_sql; EXECUTE p067_stmt; DEALLOCATE PREPARE p067_stmt;

-- 6. Clean up orphaned non-starter identity check products.
SET @p067_sql := IF(@p067_allowed, 'DELETE FROM identity_products WHERE provider_id IS NULL AND provider_code IS NOT NULL AND code NOT IN (''NIN_BASIC'',''BVN_BASIC'',''NIN_PHONE'') AND NOT EXISTS (SELECT 1 FROM identity_checks ic WHERE ic.product_id = identity_products.id)', 'SELECT 1');
PREPARE p067_stmt FROM @p067_sql; EXECUTE p067_stmt; DEALLOCATE PREPARE p067_stmt;

SET @p067_sql := IF(@p067_allowed, 'UPDATE identity_products SET is_active = 0 WHERE provider_id IS NULL AND provider_code IS NOT NULL AND code NOT IN (''NIN_BASIC'',''BVN_BASIC'',''NIN_PHONE'')', 'SELECT 1');
PREPARE p067_stmt FROM @p067_sql; EXECUTE p067_stmt; DEALLOCATE PREPARE p067_stmt;

-- 7. Switch provider_id FKs to ON DELETE CASCADE (safe/idempotent if re-run).
SET @fk_name := NULL, @fk_rule := NULL;
SELECT k.CONSTRAINT_NAME, r.DELETE_RULE INTO @fk_name, @fk_rule FROM information_schema.KEY_COLUMN_USAGE k LEFT JOIN information_schema.REFERENTIAL_CONSTRAINTS r ON r.CONSTRAINT_SCHEMA = k.TABLE_SCHEMA AND r.TABLE_NAME = k.TABLE_NAME AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME WHERE k.TABLE_SCHEMA = DATABASE() AND k.TABLE_NAME = 'services' AND k.COLUMN_NAME = 'provider_id' AND k.REFERENCED_TABLE_NAME = 'providers' LIMIT 1;
SET @p067_sql := IF(@p067_allowed AND @fk_name IS NOT NULL AND NOT (@fk_name = 'fk_svc_provider' AND @fk_rule = 'CASCADE'), CONCAT('ALTER TABLE services DROP FOREIGN KEY `', @fk_name, '`'), 'SELECT 1');
PREPARE p067_stmt FROM @p067_sql; EXECUTE p067_stmt; DEALLOCATE PREPARE p067_stmt;
SET @p067_sql := IF(@p067_allowed AND NOT (@fk_name <=> 'fk_svc_provider' AND @fk_rule <=> 'CASCADE'), 'ALTER TABLE services ADD CONSTRAINT fk_svc_provider FOREIGN KEY (provider_id) REFERENCES providers(id) ON DELETE CASCADE', 'SELECT 1');
PREPARE p067_stmt FROM @p067_sql; EXECUTE p067_stmt; DEALLOCATE PREPARE p067_stmt;

SET @fk_name := NULL, @fk_rule := NULL;
SELECT k.CONSTRAINT_NAME, r.DELETE_RULE INTO @fk_name, @fk_rule FROM information_schema.KEY_COLUMN_USAGE k LEFT JOIN information_schema.REFERENTIAL_CONSTRAINTS r ON r.CONSTRAINT_SCHEMA = k.TABLE_SCHEMA AND r.TABLE_NAME = k.TABLE_NAME AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME WHERE k.TABLE_SCHEMA = DATABASE() AND k.TABLE_NAME = 'vtu_products' AND k.COLUMN_NAME = 'provider_id' AND k.REFERENCED_TABLE_NAME = 'providers' LIMIT 1;
SET @p067_sql := IF(@p067_allowed AND @fk_name IS NOT NULL AND NOT (@fk_name = 'fk_vprod_provider' AND @fk_rule = 'CASCADE'), CONCAT('ALTER TABLE vtu_products DROP FOREIGN KEY `', @fk_name, '`'), 'SELECT 1');
PREPARE p067_stmt FROM @p067_sql; EXECUTE p067_stmt; DEALLOCATE PREPARE p067_stmt;
SET @p067_sql := IF(@p067_allowed AND NOT (@fk_name <=> 'fk_vprod_provider' AND @fk_rule <=> 'CASCADE'), 'ALTER TABLE vtu_products ADD CONSTRAINT fk_vprod_provider FOREIGN KEY (provider_id) REFERENCES providers(id) ON DELETE CASCADE', 'SELECT 1');
PREPARE p067_stmt FROM @p067_sql; EXECUTE p067_stmt; DEALLOCATE PREPARE p067_stmt;

SET @fk_name := NULL, @fk_rule := NULL;
SELECT k.CONSTRAINT_NAME, r.DELETE_RULE INTO @fk_name, @fk_rule FROM information_schema.KEY_COLUMN_USAGE k LEFT JOIN information_schema.REFERENTIAL_CONSTRAINTS r ON r.CONSTRAINT_SCHEMA = k.TABLE_SCHEMA AND r.TABLE_NAME = k.TABLE_NAME AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME WHERE k.TABLE_SCHEMA = DATABASE() AND k.TABLE_NAME = 'number_products' AND k.COLUMN_NAME = 'provider_id' AND k.REFERENCED_TABLE_NAME = 'providers' LIMIT 1;
SET @p067_sql := IF(@p067_allowed AND @fk_name IS NOT NULL AND NOT (@fk_name = 'fk_nprod_provider' AND @fk_rule = 'CASCADE'), CONCAT('ALTER TABLE number_products DROP FOREIGN KEY `', @fk_name, '`'), 'SELECT 1');
PREPARE p067_stmt FROM @p067_sql; EXECUTE p067_stmt; DEALLOCATE PREPARE p067_stmt;
SET @p067_sql := IF(@p067_allowed AND NOT (@fk_name <=> 'fk_nprod_provider' AND @fk_rule <=> 'CASCADE'), 'ALTER TABLE number_products ADD CONSTRAINT fk_nprod_provider FOREIGN KEY (provider_id) REFERENCES providers(id) ON DELETE CASCADE', 'SELECT 1');
PREPARE p067_stmt FROM @p067_sql; EXECUTE p067_stmt; DEALLOCATE PREPARE p067_stmt;

SET @fk_name := NULL, @fk_rule := NULL;
SELECT k.CONSTRAINT_NAME, r.DELETE_RULE INTO @fk_name, @fk_rule FROM information_schema.KEY_COLUMN_USAGE k LEFT JOIN information_schema.REFERENTIAL_CONSTRAINTS r ON r.CONSTRAINT_SCHEMA = k.TABLE_SCHEMA AND r.TABLE_NAME = k.TABLE_NAME AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME WHERE k.TABLE_SCHEMA = DATABASE() AND k.TABLE_NAME = 'identity_products' AND k.COLUMN_NAME = 'provider_id' AND k.REFERENCED_TABLE_NAME = 'providers' LIMIT 1;
SET @p067_sql := IF(@p067_allowed AND @fk_name IS NOT NULL AND NOT (@fk_name = 'fk_idprod_provider' AND @fk_rule = 'CASCADE'), CONCAT('ALTER TABLE identity_products DROP FOREIGN KEY `', @fk_name, '`'), 'SELECT 1');
PREPARE p067_stmt FROM @p067_sql; EXECUTE p067_stmt; DEALLOCATE PREPARE p067_stmt;
SET @p067_sql := IF(@p067_allowed AND NOT (@fk_name <=> 'fk_idprod_provider' AND @fk_rule <=> 'CASCADE'), 'ALTER TABLE identity_products ADD CONSTRAINT fk_idprod_provider FOREIGN KEY (provider_id) REFERENCES providers(id) ON DELETE CASCADE', 'SELECT 1');
PREPARE p067_stmt FROM @p067_sql; EXECUTE p067_stmt; DEALLOCATE PREPARE p067_stmt;

SET @fk_name := NULL, @fk_rule := NULL;
SELECT k.CONSTRAINT_NAME, r.DELETE_RULE INTO @fk_name, @fk_rule FROM information_schema.KEY_COLUMN_USAGE k LEFT JOIN information_schema.REFERENTIAL_CONSTRAINTS r ON r.CONSTRAINT_SCHEMA = k.TABLE_SCHEMA AND r.TABLE_NAME = k.TABLE_NAME AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME WHERE k.TABLE_SCHEMA = DATABASE() AND k.TABLE_NAME = 'giftcard_products' AND k.COLUMN_NAME = 'provider_id' AND k.REFERENCED_TABLE_NAME = 'providers' LIMIT 1;
SET @p067_sql := IF(@p067_allowed AND @fk_name IS NOT NULL AND NOT (@fk_name = 'fk_gcprod_provider' AND @fk_rule = 'CASCADE'), CONCAT('ALTER TABLE giftcard_products DROP FOREIGN KEY `', @fk_name, '`'), 'SELECT 1');
PREPARE p067_stmt FROM @p067_sql; EXECUTE p067_stmt; DEALLOCATE PREPARE p067_stmt;
SET @p067_sql := IF(@p067_allowed AND NOT (@fk_name <=> 'fk_gcprod_provider' AND @fk_rule <=> 'CASCADE'), 'ALTER TABLE giftcard_products ADD CONSTRAINT fk_gcprod_provider FOREIGN KEY (provider_id) REFERENCES providers(id) ON DELETE CASCADE', 'SELECT 1');
PREPARE p067_stmt FROM @p067_sql; EXECUTE p067_stmt; DEALLOCATE PREPARE p067_stmt;

SET @p067_sql := IF(@p067_allowed, 'UPDATE migrations SET version=67 WHERE version=66', 'SELECT 1');
PREPARE p067_stmt FROM @p067_sql; EXECUTE p067_stmt; DEALLOCATE PREPARE p067_stmt;
SELECT version AS resulting_migration_version FROM migrations;
