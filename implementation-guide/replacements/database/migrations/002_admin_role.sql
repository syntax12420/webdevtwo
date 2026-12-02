-- Back up wbdv_db before applying. This preserves all account IDs and related records.
-- Coordinate with the PHP role update while account management is unavailable.
USE wbdv_db;

START TRANSACTION;
UPDATE users SET role='admin',updated_at=NOW() WHERE role='superadmin';
COMMIT;

-- Separate DDL: MySQL/MariaDB ALTER TABLE implicitly commits.
ALTER TABLE users
    MODIFY role ENUM('customer','staff','admin') NOT NULL DEFAULT 'customer';

-- Admin now receives all known permissions from its role. Staff grants are unchanged.
SELECT role,is_active,COUNT(*) AS account_count FROM users GROUP BY role,is_active;
