USE wbdv_db;
INSERT INTO categories (name,slug,description) VALUES ('Uncategorized','uncategorized','Default category for existing catalog products.') ON DUPLICATE KEY UPDATE name=VALUES(name);
INSERT INTO products (slug,name,description,price,category,image_path,available,stock_qty) VALUES
('baby-pillow-blue','Baby Pillow and Bolster (Blue)','A soft, hypoallergenic pillow and bolster set designed to provide optimal comfort and support for your baby\'s delicate head and body.',120.00,'Uncategorized','images/boy-product1.png',1,20),
('baby-pillow-pink','Baby Pillow and Bolster (Pink)','Ensure your little one has the sweetest dreams with this cozy pink pillow and bolster set. Made with breathable, baby-safe cotton.',120.00,'Uncategorized','images/girl-product1.png',1,20),
('printed-mattress-blue','Printed Baby Mattress (Blue)','A lightweight and highly comfortable printed baby mattress. Features adorable patterns and a washable cover for easy cleaning.',250.00,'Uncategorized','images/boy-product2.png',1,20),
('printed-mattress-pink','Printed Baby Mattress (Pink)','This beautifully printed pink mattress provides a supportive sleeping surface for your baby, perfect for cribs or travel.',250.00,'Uncategorized','images/girl-product2.png',1,20),
('blue-baby-mattress','Blue Baby Mattress','A premium, solid blue baby mattress offering firm support to keep your baby safe and comfortable throughout the night.',400.00,'Uncategorized','images/boy-product5.png',1,20),
('pink-baby-mattress','Pink Baby Mattress','A lovely, soft pink mattress designed for gentle comfort and restful sleep. Features reinforced edges and breathable fabric.',170.00,'Uncategorized','images/girl-product4.png',1,20)
ON DUPLICATE KEY UPDATE name=VALUES(name),description=VALUES(description),price=VALUES(price),category=VALUES(category),image_path=VALUES(image_path);
UPDATE products p JOIN categories c ON c.name=p.category SET p.category_id=c.id WHERE p.category_id IS NULL;
INSERT INTO app_settings (setting_key,setting_value) VALUES ('shipped_to_transit_seconds','60'),('transit_to_delivered_seconds','120'),('business_name','Babies Baby Products Trading'),('business_address','834 Paliwas Rd, Obando, Bulacan'),('low_stock_threshold','5') ON DUPLICATE KEY UPDATE setting_key=VALUES(setting_key);
INSERT INTO category_routes (category,queue_label) VALUES ('General Support','General Support'),('Refund Request','Refund Requests'),('Other','General Support') ON DUPLICATE KEY UPDATE queue_label=VALUES(queue_label);
