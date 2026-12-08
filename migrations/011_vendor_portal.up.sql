-- 011_vendor_portal.up.sql
-- Additive schema for Vendor Portal MVP (vendor.jinishpotro.store, panel=vendor, folder=seller/).
-- Safe for both fresh installs (after schema.sql + 001..010) and production upgrades.

CREATE TABLE IF NOT EXISTS `vendors` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `name` VARCHAR(160) NOT NULL,
  `slug` VARCHAR(180) NOT NULL,
  `status` ENUM('pending','active','suspended') NOT NULL DEFAULT 'pending',
  `bkash_number` VARCHAR(30) NULL DEFAULT NULL,
  `bkash_changed_at` DATETIME NULL DEFAULT NULL,
  `commission_override_pct` DECIMAL(5,2) NULL DEFAULT NULL,
  `storage_quota_bytes` BIGINT UNSIGNED NOT NULL DEFAULT 524288000,
  `contact_email` VARCHAR(150) NULL DEFAULT NULL,
  `contact_phone` VARCHAR(30) NULL DEFAULT NULL,
  `pickup_address` TEXT NULL DEFAULT NULL,
  `logo_path` VARCHAR(500) NULL DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_vendor_slug` (`slug`),
  KEY `idx_vendor_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `vendor_users` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `vendor_id` INT UNSIGNED NOT NULL,
  `name` VARCHAR(120) NOT NULL,
  `email` VARCHAR(150) NOT NULL,
  `password_hash` VARCHAR(255) NOT NULL,
  `role` ENUM('owner','staff') NOT NULL DEFAULT 'staff',
  `permissions` JSON NULL DEFAULT NULL,
  `status` ENUM('active','inactive') NOT NULL DEFAULT 'active',
  `last_login_at` DATETIME NULL DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_vu_email` (`email`),
  KEY `idx_vu_vendor` (`vendor_id`, `status`),
  CONSTRAINT `fk_vu_vendor` FOREIGN KEY (`vendor_id`) REFERENCES `vendors`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `vendor_user_tokens` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `vendor_user_id` INT UNSIGNED NOT NULL,
  `type` ENUM('email_verify','password_reset') NOT NULL,
  `token_hash` CHAR(64) NOT NULL,
  `expires_at` DATETIME NOT NULL,
  `used_at` DATETIME NULL DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_vut_hash` (`token_hash`),
  KEY `idx_vut_user` (`vendor_user_id`, `type`),
  CONSTRAINT `fk_vut_user` FOREIGN KEY (`vendor_user_id`) REFERENCES `vendor_users`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `vendor_commission_rules` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `category_id` INT UNSIGNED NOT NULL,
  `commission_pct` DECIMAL(5,2) NOT NULL DEFAULT 10.00,
  `updated_by` INT UNSIGNED NULL DEFAULT NULL,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_vcr_cat` (`category_id`),
  CONSTRAINT `fk_vcr_cat` FOREIGN KEY (`category_id`) REFERENCES `categories`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `vendor_orders` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `order_id` INT UNSIGNED NOT NULL,
  `vendor_id` INT UNSIGNED NOT NULL,
  `subtotal` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `allocated_discount` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `commission_base` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `commission_amount` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `net_payable` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `fulfillment_status` ENUM('pending','accepted','packed','handed_over','delivered','cancelled') NOT NULL DEFAULT 'pending',
  `accepted_at` DATETIME NULL DEFAULT NULL,
  `packed_at` DATETIME NULL DEFAULT NULL,
  `handed_over_at` DATETIME NULL DEFAULT NULL,
  `received_at` DATETIME NULL DEFAULT NULL,
  `received_by` INT UNSIGNED NULL DEFAULT NULL,
  `delivered_at` DATETIME NULL DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_vo_order_vendor` (`order_id`, `vendor_id`),
  KEY `idx_vo_vendor_status` (`vendor_id`, `fulfillment_status`),
  CONSTRAINT `fk_vo_order` FOREIGN KEY (`order_id`) REFERENCES `orders`(`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_vo_vendor` FOREIGN KEY (`vendor_id`) REFERENCES `vendors`(`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `vendor_order_items` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `vendor_order_id` INT UNSIGNED NOT NULL,
  `order_item_id` INT UNSIGNED NOT NULL,
  `gross_amount` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `allocated_discount` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `commission_pct` DECIMAL(5,2) NOT NULL DEFAULT 0.00,
  `commission_amount` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `net_amount` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_voi_oi` (`order_item_id`),
  KEY `idx_voi_vo` (`vendor_order_id`),
  CONSTRAINT `fk_voi_vo` FOREIGN KEY (`vendor_order_id`) REFERENCES `vendor_orders`(`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_voi_oi` FOREIGN KEY (`order_item_id`) REFERENCES `order_items`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `vendor_payouts` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `payout_ref` VARCHAR(40) NOT NULL,
  `vendor_id` INT UNSIGNED NOT NULL,
  `amount_bdt` DECIMAL(12,2) NOT NULL,
  `bkash_number` VARCHAR(30) NOT NULL,
  `bkash_txn_id` VARCHAR(80) NULL DEFAULT NULL,
  `status` ENUM('pending','paid','failed') NOT NULL DEFAULT 'pending',
  `paid_by` INT UNSIGNED NULL DEFAULT NULL,
  `paid_at` DATETIME NULL DEFAULT NULL,
  `failure_reason` VARCHAR(255) NULL DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_vp_ref` (`payout_ref`),
  KEY `idx_vp_vendor_status` (`vendor_id`, `status`),
  CONSTRAINT `fk_vp_vendor` FOREIGN KEY (`vendor_id`) REFERENCES `vendors`(`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Append-only ledger: enforced by LedgerWriter + bin/vendor-lint.php + restricted DB user
-- (MySQL 8 with log_bin=1 & log_bin_trust_function_creators=0 rejects triggers without SUPER).
CREATE TABLE IF NOT EXISTS `vendor_ledger` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `vendor_id` INT UNSIGNED NOT NULL,
  `vendor_order_id` INT UNSIGNED NULL DEFAULT NULL,
  `payout_id` INT UNSIGNED NULL DEFAULT NULL,
  `entry_type` ENUM('order_credit','order_reversal','payout_debit','payout_reversal','adjustment') NOT NULL,
  `idempotency_key` VARCHAR(80) NOT NULL,
  `amount_bdt` DECIMAL(12,2) NOT NULL COMMENT 'positive=credit, negative=debit',
  `available_at` DATETIME NOT NULL,
  `note` VARCHAR(255) NULL DEFAULT NULL,
  `created_by` INT UNSIGNED NULL DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_vl_idempotency` (`idempotency_key`),
  KEY `idx_vl_vendor_avail` (`vendor_id`, `available_at`),
  KEY `idx_vl_vo` (`vendor_order_id`),
  KEY `idx_vl_payout` (`payout_id`),
  CONSTRAINT `fk_vl_vendor` FOREIGN KEY (`vendor_id`) REFERENCES `vendors`(`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_vl_vo` FOREIGN KEY (`vendor_order_id`) REFERENCES `vendor_orders`(`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_vl_payout` FOREIGN KEY (`payout_id`) REFERENCES `vendor_payouts`(`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `vendor_product_changes` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `product_id` INT UNSIGNED NOT NULL,
  `vendor_id` INT UNSIGNED NOT NULL,
  `vendor_user_id` INT UNSIGNED NULL DEFAULT NULL,
  `change_type` ENUM('create','update','revert') NOT NULL,
  `previous_json` LONGTEXT NULL DEFAULT NULL,
  `new_json` LONGTEXT NOT NULL,
  `review_status` ENUM('pending','approved','reverted') NOT NULL DEFAULT 'pending',
  `reviewed_by` INT UNSIGNED NULL DEFAULT NULL,
  `reviewed_at` DATETIME NULL DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_vpc_product` (`product_id`, `review_status`),
  KEY `idx_vpc_vendor` (`vendor_id`),
  CONSTRAINT `fk_vpc_prod` FOREIGN KEY (`product_id`) REFERENCES `products`(`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_vpc_vendor` FOREIGN KEY (`vendor_id`) REFERENCES `vendors`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `vendor_activity_log` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `vendor_id` INT UNSIGNED NOT NULL,
  `vendor_user_id` INT UNSIGNED NULL DEFAULT NULL,
  `action` VARCHAR(100) NOT NULL,
  `description` TEXT NULL DEFAULT NULL,
  `ip_address` VARCHAR(45) NULL DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_val_vendor` (`vendor_id`, `created_at`),
  CONSTRAINT `fk_val_vendor` FOREIGN KEY (`vendor_id`) REFERENCES `vendors`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE `products`
  ADD COLUMN `vendor_id` INT UNSIGNED NULL DEFAULT NULL AFTER `category_id`,
  ADD COLUMN `approval_status` ENUM('approved','draft','pending_review','rejected') NOT NULL DEFAULT 'approved' AFTER `status`,
  ADD COLUMN `admin_hold` TINYINT(1) NOT NULL DEFAULT 0 AFTER `approval_status`,
  ADD COLUMN `approved_by` INT UNSIGNED NULL DEFAULT NULL AFTER `admin_hold`,
  ADD COLUMN `approved_at` DATETIME NULL DEFAULT NULL AFTER `approved_by`,
  ADD COLUMN `rejection_reason` VARCHAR(255) NULL DEFAULT NULL AFTER `approved_at`,
  ADD KEY `idx_products_vendor_status` (`vendor_id`, `status`, `approval_status`, `deleted_at`),
  ADD CONSTRAINT `fk_products_vendor` FOREIGN KEY (`vendor_id`) REFERENCES `vendors`(`id`) ON DELETE RESTRICT;

ALTER TABLE `order_items`
  ADD COLUMN `vendor_id` INT UNSIGNED NULL DEFAULT NULL AFTER `product_id`,
  ADD COLUMN `vendor_order_id` INT UNSIGNED NULL DEFAULT NULL AFTER `vendor_id`,
  ADD KEY `idx_oi_vendor` (`vendor_id`, `vendor_order_id`);

ALTER TABLE `inventory_movements`
  ADD COLUMN `actor_type` ENUM('admin','vendor','system') NOT NULL DEFAULT 'admin' AFTER `user_id`,
  ADD COLUMN `vendor_user_id` INT UNSIGNED NULL DEFAULT NULL AFTER `actor_type`,
  ADD KEY `idx_im_vendor_user` (`vendor_user_id`);

ALTER TABLE `files`
  ADD COLUMN `vendor_id` INT UNSIGNED NULL DEFAULT NULL AFTER `id`,
  ADD KEY `idx_files_vendor` (`vendor_id`, `status`);

ALTER TABLE `email_templates`
  MODIFY COLUMN `audience` ENUM('customer','admin','vendor') NOT NULL DEFAULT 'customer';

INSERT IGNORE INTO `settings` (`key_name`, `value`) VALUES
  ('marketplace_enabled', '0'),
  ('vendor_hold_days', '7'),
  ('vendor_min_payout', '500'),
  ('vendor_coupon_funding', 'platform'),
  ('vendor_default_commission_pct', '10.00'),
  ('vendor_pack_sla_hours', '24'),
  ('vendor_block_ship_until_received', '0');

INSERT IGNORE INTO `email_templates` (`slug`, `name`, `audience`, `subject`, `body_html`, `variables`) VALUES
  ('vendor_welcome_set_password', 'Vendor Welcome & Set Password', 'vendor',
   'Welcome to {{site_name}} Seller Portal — Set Your Password',
   '<p>Hello {{vendor_user_name}},</p><p>Your vendor account for <strong>{{vendor_name}}</strong> has been created on {{site_name}}.</p><p>Please set your password within 72 hours using the link below:</p><p><a href="{{set_password_url}}">Set Your Password</a></p>',
   '{{site_name}}, {{vendor_name}}, {{vendor_user_name}}, {{set_password_url}}'),
  ('vendor_password_reset', 'Vendor Password Reset', 'vendor',
   'Reset Your {{site_name}} Seller Portal Password',
   '<p>Hello {{vendor_user_name}},</p><p>We received a request to reset your Seller Portal password. Use the link below (valid for 2 hours):</p><p><a href="{{reset_url}}">Reset Password</a></p>',
   '{{site_name}}, {{vendor_user_name}}, {{reset_url}}'),
  ('vendor_product_approved', 'Vendor Product Approved', 'vendor',
   'Product Approved: {{product_name}}',
   '<p>Hello {{vendor_name}},</p><p>Your product <strong>{{product_name}}</strong> has been approved and is now live on {{site_name}}.</p>',
   '{{site_name}}, {{vendor_name}}, {{product_name}}, {{product_url}}'),
  ('vendor_product_rejected', 'Vendor Product Rejected', 'vendor',
   'Product Needs Changes: {{product_name}}',
   '<p>Hello {{vendor_name}},</p><p>Your product <strong>{{product_name}}</strong> was not approved.</p><p><strong>Reason:</strong> {{rejection_reason}}</p><p>Please update the product and submit it again for review.</p>',
   '{{site_name}}, {{vendor_name}}, {{product_name}}, {{rejection_reason}}'),
  ('vendor_new_order', 'Vendor New Order Notification', 'vendor',
   'New Order #{{order_number}} — Action Required',
   '<p>Hello {{vendor_name}},</p><p>You have a new order <strong>#{{order_number}}</strong> to pack and hand over.</p>{{items_html}}<p>Please log in to the Seller Portal to accept and pack this order.</p>',
   '{{site_name}}, {{vendor_name}}, {{order_number}}, {{items_html}}'),
  ('vendor_payout_paid', 'Vendor Payout Paid', 'vendor',
   'Payout {{payout_ref}} Sent ({{amount_bdt}} BDT)',
   '<p>Hello {{vendor_name}},</p><p>Your payout <strong>{{payout_ref}}</strong> of <strong>{{amount_bdt}} BDT</strong> has been sent to bKash <strong>{{bkash_number}}</strong> (TrxID: {{bkash_txn_id}}).</p>',
   '{{site_name}}, {{vendor_name}}, {{payout_ref}}, {{amount_bdt}}, {{bkash_number}}, {{bkash_txn_id}}'),
  ('vendor_low_stock', 'Vendor Low Stock Alert', 'vendor',
   'Low Stock Alert: {{product_name}}',
   '<p>Hello {{vendor_name}},</p><p>Your product <strong>{{product_name}}</strong> (SKU: {{sku}}) is running low on stock ({{stock}} remaining).</p>',
   '{{site_name}}, {{vendor_name}}, {{product_name}}, {{sku}}, {{stock}}');
