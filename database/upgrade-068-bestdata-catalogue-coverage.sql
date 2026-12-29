-- Back up first. Adds the bestdatanig catalogue networks that had no row here
-- and switches on the ones it publishes price lists for (migration 068).
-- No schema changes and no money moves: every added product stays is_active = 0.
SET @bd068_allowed := (SELECT COUNT(*)=1 AND MIN(version) IN (67,68) FROM migrations);

-- 1. Networks a fixed-price vendor publishes: Smile data and NBAIS PINs.
SET @bd068_sql := IF(@bd068_allowed, 'INSERT INTO vtu_networks (public_id, code, name, service_type, msisdn_prefixes, is_active, sorting, created_at, updated_at) SELECT ''SMLDATA000000000000000000A'', ''SMILE-DATA'', ''Smile Data'', ''DATA'', NULL, 1, 200, UTC_TIMESTAMP(), UTC_TIMESTAMP() FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM vtu_networks WHERE code = ''SMILE-DATA'')', 'SELECT 1');
PREPARE bd068_stmt FROM @bd068_sql; EXECUTE bd068_stmt; DEALLOCATE PREPARE bd068_stmt;

SET @bd068_sql := IF(@bd068_allowed, 'INSERT INTO vtu_networks (public_id, code, name, service_type, msisdn_prefixes, is_active, sorting, created_at, updated_at) SELECT ''NBA1S00000000000000000000A'', ''NBAIS'', ''NBAIS'', ''EXAM_PIN'', NULL, 1, 201, UTC_TIMESTAMP(), UTC_TIMESTAMP() FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM vtu_networks WHERE code = ''NBAIS'')', 'SELECT 1');
PREPARE bd068_stmt FROM @bd068_sql; EXECUTE bd068_stmt; DEALLOCATE PREPARE bd068_stmt;

-- 2. NABTEB was seeded switched off (migration 066); the sync skips those
--    entirely, so its PINs never came. Switch the network on; its products
--    stay inactive.
SET @bd068_sql := IF(@bd068_allowed, 'UPDATE vtu_networks SET is_active = 1, updated_at = UTC_TIMESTAMP() WHERE code = ''NABTEB''', 'SELECT 1');
PREPARE bd068_stmt FROM @bd068_sql; EXECUTE bd068_stmt; DEALLOCATE PREPARE bd068_stmt;

-- 3. Discos the vendor can pay but the panel did not carry. Added off, like
--    IBEDC/KEDCO: electricity is variable-amount and hand-priced.
SET @bd068_sql := IF(@bd068_allowed, 'INSERT INTO vtu_networks (public_id, code, name, service_type, msisdn_prefixes, is_active, sorting, created_at, updated_at) SELECT ''JEDELE0000000000000000000A'', ''JED'', ''Jos Electric'', ''ELECTRICITY'', NULL, 0, 202, UTC_TIMESTAMP(), UTC_TIMESTAMP() FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM vtu_networks WHERE code = ''JED'')', 'SELECT 1');
PREPARE bd068_stmt FROM @bd068_sql; EXECUTE bd068_stmt; DEALLOCATE PREPARE bd068_stmt;

SET @bd068_sql := IF(@bd068_allowed, 'INSERT INTO vtu_networks (public_id, code, name, service_type, msisdn_prefixes, is_active, sorting, created_at, updated_at) SELECT ''BEDCELE000000000000000000A'', ''BEDC'', ''Benin Electric'', ''ELECTRICITY'', NULL, 0, 203, UTC_TIMESTAMP(), UTC_TIMESTAMP() FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM vtu_networks WHERE code = ''BEDC'')', 'SELECT 1');
PREPARE bd068_stmt FROM @bd068_sql; EXECUTE bd068_stmt; DEALLOCATE PREPARE bd068_stmt;

SET @bd068_sql := IF(@bd068_allowed, 'INSERT INTO vtu_networks (public_id, code, name, service_type, msisdn_prefixes, is_active, sorting, created_at, updated_at) SELECT ''KAEDCOELE0000000000000000A'', ''KAEDCO'', ''Kaduna Electric'', ''ELECTRICITY'', NULL, 0, 204, UTC_TIMESTAMP(), UTC_TIMESTAMP() FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM vtu_networks WHERE code = ''KAEDCO'')', 'SELECT 1');
PREPARE bd068_stmt FROM @bd068_sql; EXECUTE bd068_stmt; DEALLOCATE PREPARE bd068_stmt;

-- 4. Starter variable-amount rows for those three discos (inactive).
SET @bd068_sql := IF(@bd068_allowed, 'INSERT INTO vtu_products (public_id, network_id, service_type, code, name, discount_percent, min_amount, max_amount, is_active, sorting, created_at, updated_at) SELECT ''JEDPRD0000000000000000000A'', n.id, ''ELECTRICITY'', ''JED-ELECTRICITY'', ''Jos Electric Units'', ''1.0000'', ''500.00000000'', ''100000.00000000'', 0, 300, UTC_TIMESTAMP(), UTC_TIMESTAMP() FROM vtu_networks n WHERE n.code = ''JED'' AND NOT EXISTS (SELECT 1 FROM vtu_products p WHERE p.network_id = n.id AND p.service_type = ''ELECTRICITY'' AND p.code = ''JED-ELECTRICITY'')', 'SELECT 1');
PREPARE bd068_stmt FROM @bd068_sql; EXECUTE bd068_stmt; DEALLOCATE PREPARE bd068_stmt;

SET @bd068_sql := IF(@bd068_allowed, 'INSERT INTO vtu_products (public_id, network_id, service_type, code, name, discount_percent, min_amount, max_amount, is_active, sorting, created_at, updated_at) SELECT ''BEDCPRD000000000000000000A'', n.id, ''ELECTRICITY'', ''BEDC-ELECTRICITY'', ''Benin Electric Units'', ''1.0000'', ''500.00000000'', ''100000.00000000'', 0, 301, UTC_TIMESTAMP(), UTC_TIMESTAMP() FROM vtu_networks n WHERE n.code = ''BEDC'' AND NOT EXISTS (SELECT 1 FROM vtu_products p WHERE p.network_id = n.id AND p.service_type = ''ELECTRICITY'' AND p.code = ''BEDC-ELECTRICITY'')', 'SELECT 1');
PREPARE bd068_stmt FROM @bd068_sql; EXECUTE bd068_stmt; DEALLOCATE PREPARE bd068_stmt;

SET @bd068_sql := IF(@bd068_allowed, 'INSERT INTO vtu_products (public_id, network_id, service_type, code, name, discount_percent, min_amount, max_amount, is_active, sorting, created_at, updated_at) SELECT ''KAEDCPRD00000000000000000A'', n.id, ''ELECTRICITY'', ''KAEDCO-ELECTRICITY'', ''Kaduna Electric Units'', ''1.0000'', ''500.00000000'', ''100000.00000000'', 0, 302, UTC_TIMESTAMP(), UTC_TIMESTAMP() FROM vtu_networks n WHERE n.code = ''KAEDCO'' AND NOT EXISTS (SELECT 1 FROM vtu_products p WHERE p.network_id = n.id AND p.service_type = ''ELECTRICITY'' AND p.code = ''KAEDCO-ELECTRICITY'')', 'SELECT 1');
PREPARE bd068_stmt FROM @bd068_sql; EXECUTE bd068_stmt; DEALLOCATE PREPARE bd068_stmt;

-- 5. Bookkeeping: mark 068 applied so the application never re-runs it.
UPDATE migrations SET version = 68 WHERE version = 67;
