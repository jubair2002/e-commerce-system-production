-- 008_sourcing_shipments_finance.up.sql
-- Adds Research Pricing History, Suppliers & Procurement, China Shipments & Receiving, and Business Expenses.

CREATE TABLE IF NOT EXISTS `product_research_pricing_history` (
  `id`                         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `research_id`                INT UNSIGNED NOT NULL,
  `original_price_rmb`         DECIMAL(10,2) NULL DEFAULT NULL,
  `exchange_rate`              DECIMAL(8,4)  NOT NULL DEFAULT 19.0000,
  `estimated_shipping_cost`    DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `estimated_other_costs`      DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `estimated_landed_cost_bdt`  DECIMAL(12,2) NULL DEFAULT NULL,
  `target_markup_pct`          DECIMAL(6,2)  NOT NULL DEFAULT 50.00,
  `proposed_selling_price`     DECIMAL(12,2) NULL DEFAULT NULL,
  `estimated_gross_profit`     DECIMAL(12,2) NULL DEFAULT NULL,
  `estimated_gross_margin_pct` DECIMAL(6,2)  NULL DEFAULT NULL,
  `calculated_by`              INT UNSIGNED  NULL DEFAULT NULL,
  `created_at`                 DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_prph_research` (`research_id`, `created_at`),
  CONSTRAINT `fk_prph_research` FOREIGN KEY (`research_id`) REFERENCES `product_research`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `suppliers` (
  `id`                 INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `name`               VARCHAR(160) NOT NULL,
  `marketplace`        VARCHAR(60)  NULL DEFAULT '1688',
  `profile_url`        VARCHAR(1000) NULL DEFAULT NULL,
  `contact_info`       VARCHAR(255) NULL DEFAULT NULL,
  `reliability_rating` TINYINT UNSIGNED NOT NULL DEFAULT 3,
  `notes`              TEXT NULL DEFAULT NULL,
  `status`             ENUM('active','inactive') NOT NULL DEFAULT 'active',
  `created_by`         INT UNSIGNED NULL DEFAULT NULL,
  `created_at`         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_sup_status` (`status`),
  KEY `idx_sup_name` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `purchase_orders` (
  `id`                    INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `po_number`             VARCHAR(40)  NOT NULL,
  `supplier_id`           INT UNSIGNED NOT NULL,
  `order_date`            DATE         NOT NULL,
  `exchange_rate`         DECIMAL(8,4) NOT NULL DEFAULT 19.0000,
  `domestic_shipping_rmb` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `total_rmb`             DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `total_bdt`             DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `payment_status`        ENUM('unpaid','partial','paid') NOT NULL DEFAULT 'unpaid',
  `supplier_order_ref`    VARCHAR(120) NULL DEFAULT NULL,
  `status`                ENUM('draft','ordered','shipped_to_warehouse','received_china','cancelled') NOT NULL DEFAULT 'ordered',
  `notes`                 TEXT NULL DEFAULT NULL,
  `created_by`            INT UNSIGNED NULL DEFAULT NULL,
  `created_at`            DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`            DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_po_number` (`po_number`),
  KEY `idx_po_supplier` (`supplier_id`),
  KEY `idx_po_status` (`status`),
  KEY `idx_po_date` (`order_date`),
  CONSTRAINT `fk_po_supplier` FOREIGN KEY (`supplier_id`) REFERENCES `suppliers`(`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `purchase_order_items` (
  `id`             INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `po_id`          INT UNSIGNED NOT NULL,
  `research_id`    INT UNSIGNED NULL DEFAULT NULL,
  `product_id`     INT UNSIGNED NULL DEFAULT NULL,
  `product_name`   VARCHAR(200) NOT NULL,
  `variant_label`  VARCHAR(120) NULL DEFAULT NULL,
  `quantity`       INT UNSIGNED NOT NULL DEFAULT 1,
  `unit_price_rmb` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `line_total_rmb` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `created_at`     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_poi_po` (`po_id`),
  KEY `idx_poi_research` (`research_id`),
  KEY `idx_poi_product` (`product_id`),
  CONSTRAINT `fk_poi_po` FOREIGN KEY (`po_id`) REFERENCES `purchase_orders`(`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_poi_research` FOREIGN KEY (`research_id`) REFERENCES `product_research`(`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_poi_product` FOREIGN KEY (`product_id`) REFERENCES `products`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `supplier_payments` (
  `id`             INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `po_id`          INT UNSIGNED NOT NULL,
  `amount_rmb`     DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `exchange_rate`  DECIMAL(8,4)  NOT NULL DEFAULT 19.0000,
  `amount_bdt`     DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `payment_method` VARCHAR(60)   NULL DEFAULT 'bKash / Bank / Alipay',
  `reference`      VARCHAR(120)  NULL DEFAULT NULL,
  `paid_at`        DATE          NOT NULL,
  `notes`          VARCHAR(255)  NULL DEFAULT NULL,
  `recorded_by`    INT UNSIGNED  NULL DEFAULT NULL,
  `created_at`     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_sp_po` (`po_id`),
  CONSTRAINT `fk_sp_po` FOREIGN KEY (`po_id`) REFERENCES `purchase_orders`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `shipments` (
  `id`                   INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `shipment_code`        VARCHAR(40)  NOT NULL,
  `freight_forwarder`    VARCHAR(140) NULL DEFAULT NULL,
  `tracking_ref`         VARCHAR(140) NULL DEFAULT NULL,
  `origin_warehouse`     VARCHAR(120) NULL DEFAULT 'Guangzhou Warehouse',
  `destination_warehouse` VARCHAR(120) NULL DEFAULT 'Dhaka Warehouse',
  `dispatch_date`        DATE NULL DEFAULT NULL,
  `eta_date`             DATE NULL DEFAULT NULL,
  `actual_arrival_date`  DATE NULL DEFAULT NULL,
  `status`               ENUM('preparing','waiting_supplier','received_china','consolidating','dispatched','in_transit','arrived_bd','customs','delivered_bd','receiving_completed','closed') NOT NULL DEFAULT 'preparing',
  `total_weight_kg`      DECIMAL(10,3) NOT NULL DEFAULT 0.000,
  `total_volume_cbm`     DECIMAL(10,4) NOT NULL DEFAULT 0.0000,
  `allocation_method`    ENUM('weight','volume','quantity','manual') NOT NULL DEFAULT 'quantity',
  `notes`                TEXT NULL DEFAULT NULL,
  `created_by`           INT UNSIGNED NULL DEFAULT NULL,
  `created_at`           DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`           DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_shipment_code` (`shipment_code`),
  KEY `idx_shp_status` (`status`),
  KEY `idx_shp_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `shipment_items` (
  `id`                     INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `shipment_id`            INT UNSIGNED NOT NULL,
  `po_item_id`             INT UNSIGNED NULL DEFAULT NULL,
  `research_id`            INT UNSIGNED NULL DEFAULT NULL,
  `product_id`             INT UNSIGNED NULL DEFAULT NULL,
  `item_label`             VARCHAR(200) NOT NULL,
  `variant_label`          VARCHAR(120) NULL DEFAULT NULL,
  `qty_dispatched`         INT UNSIGNED NOT NULL DEFAULT 0,
  `qty_received`           INT UNSIGNED NOT NULL DEFAULT 0,
  `qty_damaged`            INT UNSIGNED NOT NULL DEFAULT 0,
  `qty_missing`            INT UNSIGNED NOT NULL DEFAULT 0,
  `weight_kg`              DECIMAL(10,3) NOT NULL DEFAULT 0.000,
  `volume_cbm`             DECIMAL(10,4) NOT NULL DEFAULT 0.0000,
  `unit_buy_bdt`           DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `allocated_shipping_bdt` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `actual_landed_unit_bdt` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `inventory_applied`      TINYINT(1) NOT NULL DEFAULT 0,
  `applied_at`             DATETIME NULL DEFAULT NULL,
  `applied_by`             INT UNSIGNED NULL DEFAULT NULL,
  `created_at`             DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_si_shipment` (`shipment_id`),
  KEY `idx_si_po_item` (`po_item_id`),
  KEY `idx_si_research` (`research_id`),
  KEY `idx_si_product` (`product_id`),
  CONSTRAINT `fk_si_shipment` FOREIGN KEY (`shipment_id`) REFERENCES `shipments`(`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_si_po_item` FOREIGN KEY (`po_item_id`) REFERENCES `purchase_order_items`(`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_si_research` FOREIGN KEY (`research_id`) REFERENCES `product_research`(`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_si_product` FOREIGN KEY (`product_id`) REFERENCES `products`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `shipment_expenses` (
  `id`           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `shipment_id`  INT UNSIGNED NOT NULL,
  `expense_type` ENUM('freight','customs','handling','other') NOT NULL DEFAULT 'freight',
  `description`  VARCHAR(255) NOT NULL,
  `amount_bdt`   DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `created_by`   INT UNSIGNED NULL DEFAULT NULL,
  `created_at`   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_se_shipment` (`shipment_id`),
  CONSTRAINT `fk_se_shipment` FOREIGN KEY (`shipment_id`) REFERENCES `shipments`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `business_expenses` (
  `id`           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `category`     ENUM('advertising','packaging','office_admin','software','payment_processing','delivery_loss','returns_refunds','other') NOT NULL DEFAULT 'other',
  `title`        VARCHAR(200) NOT NULL,
  `amount_bdt`   DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `expense_date` DATE NOT NULL,
  `product_id`   INT UNSIGNED NULL DEFAULT NULL,
  `reference`    VARCHAR(120) NULL DEFAULT NULL,
  `notes`        TEXT NULL DEFAULT NULL,
  `created_by`   INT UNSIGNED NULL DEFAULT NULL,
  `created_at`   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_be_category` (`category`),
  KEY `idx_be_date` (`expense_date`),
  KEY `idx_be_product` (`product_id`),
  CONSTRAINT `fk_be_product` FOREIGN KEY (`product_id`) REFERENCES `products`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
