-- Proposal: run only after backing up wbdv_db and preparing all PHP role changes.
-- Pause account/permission edits while applying and verifying the migration.
-- Keep this file outside public access when deploying.
USE wbdv_db;

-- Inspect this result first. An active admin/superadmin must remain available.
SELECT id, full_name, role, is_active
FROM users
WHERE role IN ('admin', 'superadmin')
ORDER BY id;

-- STEP 1: preserve the former superadmins' management rights, then convert.
-- Existing ordinary admins retain their existing business rights and grants.
-- Customer and staff roles/grants are unchanged.
START TRANSACTION;

INSERT IGNORE INTO user_permissions
    (user_id, permission_key, granted_by_user_id)
SELECT u.id, permissions.permission_key, NULL
FROM users u
CROSS JOIN (
    SELECT 'admins.accounts' AS permission_key
    UNION ALL SELECT 'permissions.manage'
    UNION ALL SELECT 'audit.view'
    UNION ALL SELECT 'customers.recovery'
) permissions
WHERE u.role = 'superadmin';

UPDATE users
SET role = 'admin', updated_at = NOW()
WHERE role = 'superadmin';

COMMIT;

-- STEP 2: this is separate DDL. ALTER TABLE implicitly commits in MySQL/MariaDB.
-- Do not expect a later ROLLBACK to undo the ENUM change.
ALTER TABLE users
MODIFY role ENUM('customer', 'staff', 'admin') NOT NULL DEFAULT 'customer';

-- STEP 3: verify accounts, then sign in with a converted administrator.
SELECT role, is_active, COUNT(*) AS accounts
FROM users
GROUP BY role, is_active;
