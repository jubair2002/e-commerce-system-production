-- 012_growth_usability.down.sql
ALTER TABLE `products` DROP INDEX `ft_products_search`;
DROP TABLE IF EXISTS `search_zero_results`;
DROP TABLE IF EXISTS `back_in_stock_requests`;
DROP TABLE IF EXISTS `customer_carts`;
