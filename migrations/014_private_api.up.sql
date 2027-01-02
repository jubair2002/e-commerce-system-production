-- 014_private_api.up.sql
-- Keys for other systems that may use the private API (api/v1), and a log of every request.
-- There are no keys at first, so the API refuses everyone until an admin creates one.

CREATE TABLE IF NOT EXISTS `api_clients` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `name` VARCHAR(100) NOT NULL,
  `key_id` CHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL COMMENT 'The part of the key that is not secret',
  `secret_hash` CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL COMMENT 'SHA-256. The key itself is shown once and not kept',
  `scopes` VARCHAR(255) NOT NULL COMMENT 'What the key may do, separated by commas',
  `allowed_ips` VARCHAR(500) NOT NULL DEFAULT '' COMMENT 'Addresses or CIDR ranges separated by commas, empty for any',
  `rate_per_minute` SMALLINT UNSIGNED NOT NULL DEFAULT 60,
  `created_by` INT UNSIGNED NULL DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `revoked_at` DATETIME NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_api_key_id` (`key_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- No foreign keys: entries stay as they were written, whatever happens to the order
CREATE TABLE IF NOT EXISTS `api_audit_log` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `request_id` CHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `client_id` INT UNSIGNED NULL DEFAULT NULL COMMENT 'NULL when the key was missing or wrong',
  `key_id` CHAR(16) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL COMMENT 'As sent, also when the key was wrong',
  `method` VARCHAR(10) NOT NULL,
  `path` VARCHAR(100) NOT NULL,
  `status` SMALLINT UNSIGNED NOT NULL,
  `error_code` VARCHAR(40) NULL DEFAULT NULL,
  `order_id` INT UNSIGNED NULL DEFAULT NULL,
  `detail` VARCHAR(500) NULL DEFAULT NULL COMMENT 'Why it was refused, or the confirmation the caller gave. No customer details',
  `ip_address` VARCHAR(45) NOT NULL DEFAULT '',
  `duration_ms` INT UNSIGNED NOT NULL DEFAULT 0,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_aal_client` (`client_id`, `id`),
  KEY `idx_aal_order` (`order_id`),
  KEY `idx_aal_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Saved together with the order and not cleaned up, unlike the log
ALTER TABLE `order_requests`
  ADD COLUMN `confirmation_id` VARCHAR(200) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL
  COMMENT 'Id of the message in which the customer agreed, as the caller gave it. Not checked by the store' AFTER `order_id`;
