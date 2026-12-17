-- 012_growth_usability.up.sql
-- P2.10 Persistent DB Cart, P2.13 Back-in-Stock Notify Me, P2.17 Search FULLTEXT & Zero-Result Log.

CREATE TABLE IF NOT EXISTS `customer_carts` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `customer_id` INT UNSIGNED NULL DEFAULT NULL,
  `session_token` VARCHAR(64) NOT NULL,
  `cart_json` LONGTEXT NOT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_cc_session` (`session_token`),
  KEY `idx_cc_customer` (`customer_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `back_in_stock_requests` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `product_id` INT UNSIGNED NOT NULL,
  `variant_id` INT UNSIGNED NULL DEFAULT NULL,
  `email` VARCHAR(190) NOT NULL,
  `notified_at` DATETIME NULL DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_bis_req` (`product_id`, `variant_id`, `email`),
  KEY `idx_bis_pending` (`product_id`, `notified_at`),
  CONSTRAINT `fk_bis_product` FOREIGN KEY (`product_id`) REFERENCES `products`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `search_zero_results` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `query_text` VARCHAR(190) NOT NULL,
  `hit_count` INT UNSIGNED NOT NULL DEFAULT 1,
  `last_searched_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_szr_q` (`query_text`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE `products`
  ADD FULLTEXT KEY `ft_products_search` (`name`, `sku`, `short_description`);
