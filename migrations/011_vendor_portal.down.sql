-- 011_vendor_portal.down.sql
-- Reverts 011_vendor_portal.up.sql cleanly.

DELETE FROM `email_templates` WHERE `slug` IN (
  'vendor_welcome_set_password',
  'vendor_password_reset',
  'vendor_product_approved',
  'vendor_product_rejected',
  'vendor_new_order',
  'vendor_payout_paid',
  'vendor_low_stock'
);

DELETE FROM `settings` WHERE `key_name` IN (
  'marketplace_enabled',
  'vendor_hold_days',
  'vendor_min_payout',
  'vendor_coupon_funding',
  'vendor_default_commission_pct',
  'vendor_pack_sla_hours',
  'vendor_block_ship_until_received'
);

ALTER TABLE `email_templates`
  MODIFY COLUMN `audience` ENUM('customer','admin') NOT NULL DEFAULT 'customer';

ALTER TABLE `files`
  DROP INDEX `idx_files_vendor`,
  DROP COLUMN `vendor_id`;

ALTER TABLE `inventory_movements`
  DROP INDEX `idx_im_vendor_user`,
  DROP COLUMN `vendor_user_id`,
  DROP COLUMN `actor_type`;

ALTER TABLE `order_items`
  DROP INDEX `idx_oi_vendor`,
  DROP COLUMN `vendor_order_id`,
  DROP COLUMN `vendor_id`;

ALTER TABLE `products`
  DROP FOREIGN KEY `fk_products_vendor`,
  DROP INDEX `idx_products_vendor_status`,
  DROP COLUMN `rejection_reason`,
  DROP COLUMN `approved_at`,
  DROP COLUMN `approved_by`,
  DROP COLUMN `admin_hold`,
  DROP COLUMN `approval_status`,
  DROP COLUMN `vendor_id`;

DROP TABLE IF EXISTS `vendor_activity_log`;
DROP TABLE IF EXISTS `vendor_product_changes`;
DROP TABLE IF EXISTS `vendor_ledger`;
DROP TABLE IF EXISTS `vendor_payouts`;
DROP TABLE IF EXISTS `vendor_order_items`;
DROP TABLE IF EXISTS `vendor_orders`;
DROP TABLE IF EXISTS `vendor_commission_rules`;
DROP TABLE IF EXISTS `vendor_user_tokens`;
DROP TABLE IF EXISTS `vendor_users`;
DROP TABLE IF EXISTS `vendors`;
