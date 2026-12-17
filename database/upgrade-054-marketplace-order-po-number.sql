-- Existing-install upgrade from migration 053 to 054: the human-facing
-- purchase-order number on every marketplace order.
-- BACK UP FIRST. Do not import marvysocials.sql over a live database.
-- Preferred alternative: php index.php migrate latest
-- MySQL DDL auto-commits. Each operation is repeatable after partial failure.
-- Without this file every marketplace order page fails with HTTP 500: the
-- orders list, order detail, receipt and admin queue all SELECT
-- marketplace_orders.po_number, and a database still at 053 has no such
-- column ("A Database Error Occurred ... no such column: po_number").

SET @po_db := DATABASE();
SET @po_allowed := (SELECT COUNT(*) = 1 AND MIN(version) IN (53,54) FROM migrations);
SELECT IF(@po_allowed, 'Applying purchase-order number upgrade 054',
    'NOT APPLIED: migrate to 053 first (or this database is newer than 054)') AS po_number_upgrade;

SET @po_sql := IF(@po_allowed AND NOT EXISTS (
        SELECT 1 FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = @po_db AND TABLE_NAME = 'marketplace_orders' AND COLUMN_NAME = 'po_number'),
    'ALTER TABLE marketplace_orders
       ADD COLUMN po_number VARCHAR(24) NULL COMMENT ''human-facing purchase order number: PO-YYYY-NNNNNN from the order id''',
    'SELECT 1');
PREPARE po_stmt FROM @po_sql;
EXECUTE po_stmt;
DEALLOCATE PREPARE po_stmt;

-- Two orders can never share an id, so they can never share a number; this
-- index is the database's own guarantee behind that reasoning. MySQL allows
-- multiple NULLs in a UNIQUE index, so creating it before the backfill is
-- safe: every pre-existing row is still NULL at that point.
SET @po_index_sql := IF(@po_allowed AND NOT EXISTS (
        SELECT 1 FROM information_schema.STATISTICS
        WHERE TABLE_SCHEMA = @po_db AND TABLE_NAME = 'marketplace_orders'
          AND INDEX_NAME = 'uq_mporder_po_number'),
    'CREATE UNIQUE INDEX uq_mporder_po_number
       ON marketplace_orders (po_number)',
    'SELECT 1');
PREPARE po_idx_stmt FROM @po_index_sql;
EXECUTE po_idx_stmt;
DEALLOCATE PREPARE po_idx_stmt;

-- Backfill every order that predates the column, in the exact format
-- Migration_Marketplace_order_po_number::format() and
-- Marketplace_order_model::po_format() write: PO-{creation year}-{id:06d}.
-- The year is YEAR(created_at) because the application stores UTC, which is
-- what gmdate() in the PHP formatter reads. Repeatable: rows that already
-- carry a number are left exactly as they are, so re-running after an
-- interrupted upgrade cannot rewrite history.
UPDATE marketplace_orders
   SET po_number = CONCAT('PO-', YEAR(created_at), '-', LPAD(id, 6, '0'))
 WHERE @po_allowed
   AND po_number IS NULL;

UPDATE migrations SET version=54
 WHERE @po_allowed AND version=53
   AND (SELECT COUNT(*) FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA=@po_db AND TABLE_NAME='marketplace_orders' AND COLUMN_NAME='po_number')=1;
SELECT version AS resulting_migration_version FROM migrations;
