-- 005_recycle_bin.up.sql
-- Additive soft-delete (Recycle Bin) columns for products.

SET @col_da = (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'products' AND COLUMN_NAME = 'deleted_at'
);
SET @sql = IF(@col_da = 0,
    'ALTER TABLE `products` ADD COLUMN `deleted_at` DATETIME NULL DEFAULT NULL AFTER `updated_at`',
    'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col_db = (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'products' AND COLUMN_NAME = 'deleted_by'
);
SET @sql = IF(@col_db = 0,
    'ALTER TABLE `products` ADD COLUMN `deleted_by` INT NULL DEFAULT NULL AFTER `deleted_at`',
    'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col_dps = (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'products' AND COLUMN_NAME = 'deleted_prev_status'
);
SET @sql = IF(@col_dps = 0,
    'ALTER TABLE `products` ADD COLUMN `deleted_prev_status` VARCHAR(20) NULL DEFAULT NULL AFTER `deleted_by`',
    'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @idx_da = (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'products' AND INDEX_NAME = 'idx_products_deleted_at'
);
SET @sql = IF(@idx_da = 0,
    'CREATE INDEX `idx_products_deleted_at` ON `products` (`deleted_at`)',
    'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
