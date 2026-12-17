-- Backup first. This only adds the review permission, without granting it to any role.
SET @bank_permission_allowed := (SELECT COUNT(*) = 1 AND MIN(version) IN (55,56) FROM migrations);
INSERT INTO permissions (perm_key, category, description, created_at)
SELECT 'users.verify_bank', 'users', 'Users verify bank', CURRENT_TIMESTAMP
WHERE @bank_permission_allowed AND NOT EXISTS (SELECT 1 FROM permissions WHERE perm_key='users.verify_bank');
UPDATE migrations SET version=56 WHERE @bank_permission_allowed AND version=55
  AND EXISTS (SELECT 1 FROM permissions WHERE perm_key='users.verify_bank');
SELECT version AS resulting_migration_version FROM migrations;
