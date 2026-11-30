-- 006_product_validation.up.sql
-- Internal testing identity and unit economics columns for products (admin-only).

SET @c1 = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'products' AND COLUMN_NAME = 'testing_code');
SET @sql = IF(@c1 = 0, 'ALTER TABLE `products` ADD COLUMN `testing_code` VARCHAR(64) NULL DEFAULT NULL AFTER `sku`', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @c2 = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'products' AND COLUMN_NAME = 'testing_status');
SET @sql = IF(@c2 = 0, 'ALTER TABLE `products` ADD COLUMN `testing_status` VARCHAR(24) NOT NULL DEFAULT ''testing'' AFTER `testing_code`', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @c3 = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'products' AND COLUMN_NAME = 'cost_rmb');
SET @sql = IF(@c3 = 0, 'ALTER TABLE `products` ADD COLUMN `cost_rmb` DECIMAL(10,2) NULL DEFAULT NULL AFTER `sale_price`', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @c4 = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'products' AND COLUMN_NAME = 'rmb_exchange_rate');
SET @sql = IF(@c4 = 0, 'ALTER TABLE `products` ADD COLUMN `rmb_exchange_rate` DECIMAL(8,4) NULL DEFAULT NULL AFTER `cost_rmb`', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @c5 = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'products' AND COLUMN_NAME = 'cost_bdt');
SET @sql = IF(@c5 = 0, 'ALTER TABLE `products` ADD COLUMN `cost_bdt` DECIMAL(10,2) NULL DEFAULT NULL AFTER `rmb_exchange_rate`', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @c6 = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'products' AND COLUMN_NAME = 'freight_customs_bdt');
SET @sql = IF(@c6 = 0, 'ALTER TABLE `products` ADD COLUMN `freight_customs_bdt` DECIMAL(10,2) NOT NULL DEFAULT 0.00 AFTER `cost_bdt`', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @idx = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'products' AND INDEX_NAME = 'idx_products_testing_code');
SET @sql = IF(@idx = 0, 'CREATE INDEX `idx_products_testing_code` ON `products` (`testing_code`)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
