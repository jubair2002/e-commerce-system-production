-- 009_product_sync.up.sql
-- Controlled Google Sheets Product Synchronization tables (staging + approval workflow).

CREATE TABLE IF NOT EXISTS `product_sync_settings` (
  `id`                     TINYINT UNSIGNED NOT NULL DEFAULT 1,
  `spreadsheet_id`         VARCHAR(180) NULL DEFAULT NULL,
  `worksheet_name`         VARCHAR(120) NOT NULL DEFAULT 'Sheet1',
  `credentials_path`       VARCHAR(500) NULL DEFAULT NULL,
  `sync_enabled`           TINYINT(1) NOT NULL DEFAULT 0,
  `auto_sync_interval_min` SMALLINT UNSIGNED NOT NULL DEFAULT 15,
  `writeback_enabled`      TINYINT(1) NOT NULL DEFAULT 0,
  `last_sync_at`           DATETIME NULL DEFAULT NULL,
  `updated_by`             INT UNSIGNED NULL DEFAULT NULL,
  `updated_at`             DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `product_sync_runs` (
  `id`                 BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `trigger_type`       ENUM('manual','cron') NOT NULL DEFAULT 'manual',
  `status`             ENUM('running','completed','failed') NOT NULL DEFAULT 'running',
  `total_rows`         INT UNSIGNED NOT NULL DEFAULT 0,
  `created_candidates` INT UNSIGNED NOT NULL DEFAULT 0,
  `updated_candidates` INT UNSIGNED NOT NULL DEFAULT 0,
  `unchanged_rows`     INT UNSIGNED NOT NULL DEFAULT 0,
  `failed_rows`        INT UNSIGNED NOT NULL DEFAULT 0,
  `error_summary`      TEXT NULL DEFAULT NULL,
  `triggered_by`       INT UNSIGNED NULL DEFAULT NULL,
  `started_at`         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `finished_at`        DATETIME NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_psr_status` (`status`, `started_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `product_sync_staging` (
  `id`                  BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `sku`                 VARCHAR(80) NOT NULL,
  `existing_product_id` INT UNSIGNED NULL DEFAULT NULL,
  `change_type`         ENUM('create','update') NOT NULL DEFAULT 'create',
  `proposed_json`       LONGTEXT NOT NULL,
  `previous_json`       LONGTEXT NULL DEFAULT NULL,
  `changed_fields_json` TEXT NULL DEFAULT NULL,
  `source_fingerprint`  CHAR(64) NOT NULL,
  `status`              ENUM('pending','approved','rejected','synced','failed') NOT NULL DEFAULT 'pending',
  `error_message`       VARCHAR(500) NULL DEFAULT NULL,
  `reviewed_by`         INT UNSIGNED NULL DEFAULT NULL,
  `reviewed_at`         DATETIME NULL DEFAULT NULL,
  `synced_at`           DATETIME NULL DEFAULT NULL,
  `created_at`          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_pss_sku_status` (`sku`, `status`),
  KEY `idx_pss_status` (`status`, `created_at`),
  KEY `idx_pss_product` (`existing_product_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `product_sync_items` (
  `id`                BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `run_id`            BIGINT UNSIGNED NOT NULL,
  `sheet_row`         INT UNSIGNED NOT NULL,
  `sku`               VARCHAR(80) NULL DEFAULT NULL,
  `processing_status` ENUM('staged_create','staged_update','no_change','error') NOT NULL,
  `error_message`     VARCHAR(500) NULL DEFAULT NULL,
  `staging_id`        BIGINT UNSIGNED NULL DEFAULT NULL,
  `created_at`        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_psi_run` (`run_id`),
  KEY `idx_psi_sku` (`sku`),
  CONSTRAINT `fk_psi_run` FOREIGN KEY (`run_id`) REFERENCES `product_sync_runs`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `product_sync_logs` (
  `id`          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `run_id`      BIGINT UNSIGNED NULL DEFAULT NULL,
  `sku`         VARCHAR(80) NULL DEFAULT NULL,
  `event_type`  VARCHAR(60) NOT NULL,
  `description` VARCHAR(500) NOT NULL,
  `actor_id`    INT UNSIGNED NULL DEFAULT NULL,
  `created_at`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_psl_run` (`run_id`),
  KEY `idx_psl_sku` (`sku`),
  KEY `idx_psl_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
