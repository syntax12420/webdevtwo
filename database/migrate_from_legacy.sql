-- One-time migration from the legacy database/schema.sql shipped in the original WBDV archive.
-- BACK UP wbdv_db first. Import the updated database/schema.sql before this file so new tables
-- (including product_variants, refund_requests and notification tables) exist. Then run this file
-- exactly once, followed by database/seed.sql. Do not run this against a fresh/already-migrated DB.
USE wbdv_db;
SET NAMES utf8mb4;

ALTER TABLE users
  ADD COLUMN department ENUM('Customer Support','Inventory / Products','Orders','Warehouse / Logistics') NULL AFTER role,
  ADD COLUMN job_title VARCHAR(120) NULL AFTER department;

ALTER TABLE products
  ADD COLUMN category_id BIGINT UNSIGNED NULL AFTER category,
  ADD KEY idx_products_category (category_id),
  ADD CONSTRAINT fk_products_category FOREIGN KEY (category_id) REFERENCES categories(id) ON DELETE SET NULL;

INSERT IGNORE INTO categories (name, slug, description)
SELECT DISTINCT TRIM(category), CONCAT('legacy-', SUBSTRING(SHA2(TRIM(category), 256), 1, 24)), 'Imported from the existing product catalog'
FROM products WHERE TRIM(category) <> '';
UPDATE products p JOIN categories c ON c.name=p.category SET p.category_id=c.id WHERE p.category_id IS NULL;

-- Preserve old cart rows and give the upgraded cart a separate line identity for variants.
ALTER TABLE cart_items
  DROP PRIMARY KEY,
  ADD COLUMN id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT FIRST,
  ADD COLUMN variant_id BIGINT UNSIGNED NULL AFTER product_id,
  ADD COLUMN variant_key VARCHAR(255) NOT NULL DEFAULT '' AFTER variant_id,
  ADD PRIMARY KEY (id),
  ADD UNIQUE KEY uq_cart_product_variant (cart_id,product_id,variant_key),
  ADD KEY idx_cart_items_variant (variant_id),
  ADD CONSTRAINT fk_cart_items_variant FOREIGN KEY (variant_id) REFERENCES product_variants(id) ON DELETE RESTRICT;

ALTER TABLE orders
  MODIFY payment_status ENUM('pending','awaiting_verification','approved','rejected','cod_pending','cod_collected','succeeded','failed','refunded_simulated') NOT NULL DEFAULT 'pending',
  MODIFY fulfillment_status ENUM('Order Received','Processing','Preparing for Shipment','Waiting for Courier Pickup','Shipped','In Transit','Delivered','Cancelled') NOT NULL DEFAULT 'Order Received';

ALTER TABLE order_items
  ADD COLUMN variant_id BIGINT UNSIGNED NULL AFTER product_name,
  ADD COLUMN variant_attributes_json JSON NULL AFTER variant_id,
  ADD COLUMN variant_label VARCHAR(255) NULL AFTER variant_attributes_json,
  ADD KEY idx_order_items_variant (variant_id),
  ADD CONSTRAINT fk_order_items_variant FOREIGN KEY (variant_id) REFERENCES product_variants(id) ON DELETE SET NULL;

ALTER TABLE order_status_history
  MODIFY status ENUM('Order Received','Processing','Preparing for Shipment','Waiting for Courier Pickup','Shipped','In Transit','Delivered','Cancelled') NOT NULL;

-- Preserve legacy ticket history while renaming the customer-facing category.
ALTER TABLE tickets MODIFY category ENUM('General Inquiry','General Support','Refund Request','Other') NOT NULL DEFAULT 'General Support';
UPDATE tickets SET category='General Support' WHERE category='General Inquiry';
ALTER TABLE tickets MODIFY category ENUM('General Support','Refund Request','Other') NOT NULL DEFAULT 'General Support';

ALTER TABLE category_routes MODIFY category ENUM('General Inquiry','General Support','Refund Request','Other') NOT NULL;
UPDATE category_routes SET category='General Support' WHERE category='General Inquiry';
ALTER TABLE category_routes MODIFY category ENUM('General Support','Refund Request','Other') NOT NULL;

ALTER TABLE payment_records
  MODIFY status ENUM('pending','awaiting_verification','approved','rejected','cod_pending','cod_collected','succeeded','failed','refunded_simulated') NOT NULL;

-- The legacy checkout let customers click a local "success" outcome. That is not verified payment.
-- Preserve orders and history, but make these online-payment records eligible for staff review.
INSERT INTO payment_review_events (order_id,payment_record_id,from_status,to_status,action_key,actor_user_id,created_at)
SELECT o.id, pr.id, 'succeeded', 'awaiting_verification', 'legacy_customer_outcome_reclassified', NULL, NOW()
FROM orders o LEFT JOIN payment_records pr ON pr.order_id=o.id AND pr.payment_method=o.payment_method
WHERE o.payment_method IN ('gcash','card') AND o.payment_status='succeeded';
UPDATE orders SET payment_status='awaiting_verification', updated_at=NOW()
WHERE payment_method IN ('gcash','card') AND payment_status='succeeded';
UPDATE payment_records SET status='awaiting_verification',
  safe_details_json=JSON_SET(COALESCE(safe_details_json,JSON_OBJECT()),'$.legacy_status_migrated_from','succeeded','$.provider_confirmation',FALSE),
  updated_at=NOW()
WHERE payment_method IN ('gcash','card') AND status='succeeded';

CREATE TABLE IF NOT EXISTS schema_migrations (
  version VARCHAR(80) PRIMARY KEY,
  applied_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  notes VARCHAR(500) NULL
) ENGINE=InnoDB;
INSERT INTO schema_migrations (version, notes)
VALUES ('2026-10-wbdv-v15-upgrade', 'Legacy WBDV schema upgraded for variants, permissions, payment review, logistics, refunds and notifications');
