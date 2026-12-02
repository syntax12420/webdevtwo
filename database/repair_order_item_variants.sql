-- WBDV v1.5: safe, repeatable repair for order-item variant snapshot columns.
-- Use only after selecting the correct wbdv_db database and taking a backup.
-- This file changes no existing rows and never drops or renames a column.
-- It is NOT a substitute for migrate_from_legacy.sql when upgrading the original legacy schema.
USE wbdv_db;
SET NAMES utf8mb4;
SET @wbdv_schema_name := DATABASE();

-- Add variant_id only if absent.
SET @wbdv_sql := IF(
  EXISTS(SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=@wbdv_schema_name AND TABLE_NAME='order_items' AND COLUMN_NAME='variant_id'),
  'SELECT ''order_items.variant_id already exists'' AS repair_status',
  'ALTER TABLE order_items ADD COLUMN variant_id BIGINT UNSIGNED NULL AFTER product_name'
);
PREPARE wbdv_repair_stmt FROM @wbdv_sql;
EXECUTE wbdv_repair_stmt;
DEALLOCATE PREPARE wbdv_repair_stmt;

-- Add the preserved attribute snapshot only if absent.
SET @wbdv_sql := IF(
  EXISTS(SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=@wbdv_schema_name AND TABLE_NAME='order_items' AND COLUMN_NAME='variant_attributes_json'),
  'SELECT ''order_items.variant_attributes_json already exists'' AS repair_status',
  'ALTER TABLE order_items ADD COLUMN variant_attributes_json JSON NULL AFTER variant_id'
);
PREPARE wbdv_repair_stmt FROM @wbdv_sql;
EXECUTE wbdv_repair_stmt;
DEALLOCATE PREPARE wbdv_repair_stmt;

-- Add the variant label snapshot required by the cart/order/admin queries.
SET @wbdv_sql := IF(
  EXISTS(SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=@wbdv_schema_name AND TABLE_NAME='order_items' AND COLUMN_NAME='variant_label'),
  'SELECT ''order_items.variant_label already exists'' AS repair_status',
  'ALTER TABLE order_items ADD COLUMN variant_label VARCHAR(255) NULL AFTER variant_attributes_json'
);
PREPARE wbdv_repair_stmt FROM @wbdv_sql;
EXECUTE wbdv_repair_stmt;
DEALLOCATE PREPARE wbdv_repair_stmt;

-- Add the lookup index only if missing.
SET @wbdv_sql := IF(
  EXISTS(SELECT 1 FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA=@wbdv_schema_name AND TABLE_NAME='order_items' AND INDEX_NAME='idx_order_items_variant'),
  'SELECT ''idx_order_items_variant already exists'' AS repair_status',
  'ALTER TABLE order_items ADD KEY idx_order_items_variant (variant_id)'
);
PREPARE wbdv_repair_stmt FROM @wbdv_sql;
EXECUTE wbdv_repair_stmt;
DEALLOCATE PREPARE wbdv_repair_stmt;

-- Add the foreign key only when its target table exists and existing IDs are valid.
SET @wbdv_has_variants_table := EXISTS(
  SELECT 1 FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA=@wbdv_schema_name AND TABLE_NAME='product_variants'
);
SET @wbdv_has_variant_fk := EXISTS(
  SELECT 1 FROM INFORMATION_SCHEMA.KEY_COLUMN_USAGE
  WHERE TABLE_SCHEMA=@wbdv_schema_name AND TABLE_NAME='order_items' AND COLUMN_NAME='variant_id'
    AND REFERENCED_TABLE_NAME='product_variants' AND REFERENCED_COLUMN_NAME='id'
);
SET @wbdv_orphan_variant_count := 0;
SET @wbdv_sql := IF(
  @wbdv_has_variants_table,
  'SELECT COUNT(*) INTO @wbdv_orphan_variant_count FROM order_items oi LEFT JOIN product_variants pv ON pv.id=oi.variant_id WHERE oi.variant_id IS NOT NULL AND pv.id IS NULL',
  'SELECT 0 INTO @wbdv_orphan_variant_count'
);
PREPARE wbdv_repair_stmt FROM @wbdv_sql;
EXECUTE wbdv_repair_stmt;
DEALLOCATE PREPARE wbdv_repair_stmt;
SET @wbdv_sql := IF(
  @wbdv_has_variants_table AND NOT @wbdv_has_variant_fk AND @wbdv_orphan_variant_count=0,
  'ALTER TABLE order_items ADD CONSTRAINT fk_order_items_variant FOREIGN KEY (variant_id) REFERENCES product_variants(id) ON DELETE SET NULL',
  IF(NOT @wbdv_has_variants_table,
    'SELECT ''product_variants table was not found; import the current schema and apply the correct database migration'' AS repair_status',
    IF(@wbdv_orphan_variant_count>0,
      'SELECT ''Foreign key not added: orphan order_items.variant_id values exist. Review those IDs before adding the constraint.'' AS repair_status',
      'SELECT ''order_items variant foreign key already exists'' AS repair_status'))
);
PREPARE wbdv_repair_stmt FROM @wbdv_sql;
EXECUTE wbdv_repair_stmt;
DEALLOCATE PREPARE wbdv_repair_stmt;

-- Final verification: this should list all three columns.
SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE
FROM INFORMATION_SCHEMA.COLUMNS
WHERE TABLE_SCHEMA=@wbdv_schema_name AND TABLE_NAME='order_items'
  AND COLUMN_NAME IN ('variant_id','variant_attributes_json','variant_label')
ORDER BY FIELD(COLUMN_NAME,'variant_id','variant_attributes_json','variant_label');
