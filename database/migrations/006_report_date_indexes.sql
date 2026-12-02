-- Run in the selected application database. Safe to rerun on MySQL/MariaDB.
-- A leading created_at index supports global report date ranges.
SET @wbdv_order_date_index = (
    SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='orders'
      AND COLUMN_NAME='created_at' AND SEQ_IN_INDEX=1
);
SET @wbdv_index_sql = IF(@wbdv_order_date_index=0,
    'CREATE INDEX idx_orders_created_at ON orders (created_at)', 'SET @wbdv_index_exists = 1');
PREPARE wbdv_date_index FROM @wbdv_index_sql;
EXECUTE wbdv_date_index;
DEALLOCATE PREPARE wbdv_date_index;

SET @wbdv_audit_date_index = (
    SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='audit_logs'
      AND COLUMN_NAME='created_at' AND SEQ_IN_INDEX=1
);
SET @wbdv_index_sql = IF(@wbdv_audit_date_index=0,
    'CREATE INDEX idx_audit_logs_created_at ON audit_logs (created_at)', 'SET @wbdv_index_exists = 1');
PREPARE wbdv_date_index FROM @wbdv_index_sql;
EXECUTE wbdv_date_index;
DEALLOCATE PREPARE wbdv_date_index;
