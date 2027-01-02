-- 013_order_requests.up.sql
-- Remembers which request placed which order, so a repeated request cannot place it twice.
-- Only OrderPlacementService::placeOnce() uses it. The storefront checkout does not.

CREATE TABLE IF NOT EXISTS `order_requests` (
  `idempotency_key` VARCHAR(100) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `request_hash` CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `order_id` INT UNSIGNED NULL DEFAULT NULL COMMENT 'NULL once the order is deleted, so a late repeat does not place it again',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`idempotency_key`),
  KEY `idx_or_order` (`order_id`),
  CONSTRAINT `fk_or_order` FOREIGN KEY (`order_id`) REFERENCES `orders`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
