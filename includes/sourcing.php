<?php
/**
 * Supplier & Procurement Management Helpers (Phase 7).
 */

function sourcing_ensure_tables(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    try {
        $pdo = db();
        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS `suppliers` (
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS `purchase_orders` (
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
              KEY `idx_po_date` (`order_date`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS `purchase_order_items` (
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
              KEY `idx_poi_product` (`product_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS `supplier_payments` (
              `id`             INT UNSIGNED NOT NULL AUTO_INCREMENT,
              `po_id`          INT UNSIGNED NOT NULL,
              `amount_rmb`     DECIMAL(12,2) NOT NULL DEFAULT 0.00,
              `exchange_rate`  DECIMAL(8,4)  NOT NULL DEFAULT 19.0000,
              `amount_bdt`     DECIMAL(12,2) NOT NULL DEFAULT 0.00,
              `payment_method` VARCHAR(60)   NULL DEFAULT 'Alipay / Bank / Agent',
              `reference`      VARCHAR(120)  NULL DEFAULT NULL,
              `paid_at`        DATE          NOT NULL,
              `notes`          VARCHAR(255)  NULL DEFAULT NULL,
              `recorded_by`    INT UNSIGNED  NULL DEFAULT NULL,
              `created_at`     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              PRIMARY KEY (`id`),
              KEY `idx_sp_po` (`po_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
    } catch (Throwable $e) {
    }
}

function sourcing_next_po_number(): string
{
    sourcing_ensure_tables();
    try {
        $maxId = (int)db()->query("SELECT COALESCE(MAX(id), 0) FROM purchase_orders")->fetchColumn();
        return 'JP-PO-' . str_pad((string)($maxId + 1), 4, '0', STR_PAD_LEFT);
    } catch (Throwable $e) {
        return 'JP-PO-' . date('His');
    }
}

function sourcing_po_statuses(): array
{
    return [
        'draft'                => ['label' => 'Draft', 'class' => 'bg-secondary'],
        'ordered'              => ['label' => 'Ordered', 'class' => 'bg-primary'],
        'shipped_to_warehouse' => ['label' => 'Shipped to China WH', 'class' => 'bg-info text-dark'],
        'received_china'       => ['label' => 'Received at China WH', 'class' => 'bg-success'],
        'cancelled'            => ['label' => 'Cancelled', 'class' => 'bg-danger'],
    ];
}

function sourcing_recalculate_po(int $poId): void
{
    $pdo = db();
    $st = $pdo->prepare("SELECT exchange_rate, domestic_shipping_rmb FROM purchase_orders WHERE id = ? LIMIT 1");
    $st->execute([$poId]);
    $po = $st->fetch(PDO::FETCH_ASSOC);
    if (!$po) {
        return;
    }

    $itemsRmb = (float)$pdo->query("SELECT COALESCE(SUM(line_total_rmb), 0) FROM purchase_order_items WHERE po_id = " . (int)$poId)->fetchColumn();
    $totalRmb = round($itemsRmb + (float)$po['domestic_shipping_rmb'], 2);
    $totalBdt = round($totalRmb * (float)$po['exchange_rate'], 2);

    $paidRmb = (float)$pdo->query("SELECT COALESCE(SUM(amount_rmb), 0) FROM supplier_payments WHERE po_id = " . (int)$poId)->fetchColumn();
    $payStatus = 'unpaid';
    if ($totalRmb > 0 && $paidRmb >= ($totalRmb - 0.01)) {
        $payStatus = 'paid';
    } elseif ($paidRmb > 0) {
        $payStatus = 'partial';
    }

    $pdo->prepare("UPDATE purchase_orders SET total_rmb = ?, total_bdt = ?, payment_status = ?, updated_at = NOW() WHERE id = ?")
        ->execute([$totalRmb, $totalBdt, $payStatus, $poId]);
}
