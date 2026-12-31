<?php
/**
 * China Shipment Management & Bangladesh Receiving Helpers (Phase 8 & Section 11).
 * Uses existing stock_adjust() in includes/inventory.php — never duplicates inventory.
 */

function shipments_ensure_tables(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    try {
        $pdo = db();
        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS `shipments` (
              `id`                    INT UNSIGNED NOT NULL AUTO_INCREMENT,
              `shipment_code`         VARCHAR(40)  NOT NULL,
              `freight_forwarder`     VARCHAR(140) NULL DEFAULT NULL,
              `tracking_ref`          VARCHAR(140) NULL DEFAULT NULL,
              `origin_warehouse`      VARCHAR(120) NULL DEFAULT 'Guangzhou Warehouse',
              `destination_warehouse` VARCHAR(120) NULL DEFAULT 'Dhaka Warehouse',
              `dispatch_date`         DATE NULL DEFAULT NULL,
              `eta_date`              DATE NULL DEFAULT NULL,
              `actual_arrival_date`   DATE NULL DEFAULT NULL,
              `status`                ENUM('preparing','waiting_supplier','received_china','consolidating','dispatched','in_transit','arrived_bd','customs','delivered_bd','receiving_completed','closed') NOT NULL DEFAULT 'preparing',
              `total_weight_kg`       DECIMAL(10,3) NOT NULL DEFAULT 0.000,
              `total_volume_cbm`      DECIMAL(10,4) NOT NULL DEFAULT 0.0000,
              `allocation_method`     ENUM('weight','volume','quantity','manual') NOT NULL DEFAULT 'quantity',
              `notes`                 TEXT NULL DEFAULT NULL,
              `created_by`            INT UNSIGNED NULL DEFAULT NULL,
              `created_at`            DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              `updated_at`            DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
              PRIMARY KEY (`id`),
              UNIQUE KEY `uq_shipment_code` (`shipment_code`),
              KEY `idx_shp_status` (`status`),
              KEY `idx_shp_created` (`created_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS `shipment_items` (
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
              KEY `idx_si_product` (`product_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS `shipment_expenses` (
              `id`           INT UNSIGNED NOT NULL AUTO_INCREMENT,
              `shipment_id`  INT UNSIGNED NOT NULL,
              `expense_type` ENUM('freight','customs','handling','other') NOT NULL DEFAULT 'freight',
              `description`  VARCHAR(255) NOT NULL,
              `amount_bdt`   DECIMAL(12,2) NOT NULL DEFAULT 0.00,
              `created_by`   INT UNSIGNED NULL DEFAULT NULL,
              `created_at`   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              PRIMARY KEY (`id`),
              KEY `idx_se_shipment` (`shipment_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
    } catch (Throwable $e) {
    }
}

function shipments_next_code(): string
{
    shipments_ensure_tables();
    try {
        $maxId = (int)db()->query("SELECT COALESCE(MAX(id), 0) FROM shipments")->fetchColumn();
        return 'JP-SHP-' . str_pad((string)($maxId + 1), 4, '0', STR_PAD_LEFT);
    } catch (Throwable $e) {
        return 'JP-SHP-' . date('His');
    }
}

function shipments_statuses(): array
{
    return [
        'preparing'           => ['label' => 'Preparing', 'class' => 'bg-secondary'],
        'waiting_supplier'    => ['label' => 'Waiting for Supplier', 'class' => 'bg-warning text-dark'],
        'received_china'      => ['label' => 'Received at China WH', 'class' => 'bg-info text-dark'],
        'consolidating'       => ['label' => 'Consolidating', 'class' => 'bg-info text-dark'],
        'dispatched'          => ['label' => 'Dispatched', 'class' => 'bg-primary'],
        'in_transit'          => ['label' => 'In Transit', 'class' => 'bg-primary'],
        'arrived_bd'          => ['label' => 'Arrived in Bangladesh', 'class' => 'bg-primary'],
        'customs'             => ['label' => 'Customs Processing', 'class' => 'bg-warning text-dark'],
        'delivered_bd'        => ['label' => 'Delivered to BD WH', 'class' => 'bg-success'],
        'receiving_completed' => ['label' => 'Receiving Completed', 'class' => 'bg-success'],
        'closed'              => ['label' => 'Closed', 'class' => 'bg-dark'],
    ];
}

function shipments_allocate_expenses(int $shipmentId): void
{
    $pdo = db();
    $st = $pdo->prepare("SELECT allocation_method FROM shipments WHERE id = ? LIMIT 1");
    $st->execute([$shipmentId]);
    $method = (string)($st->fetchColumn() ?: 'quantity');

    $totalExpense = (float)$pdo->query("SELECT COALESCE(SUM(amount_bdt), 0) FROM shipment_expenses WHERE shipment_id = " . (int)$shipmentId)->fetchColumn();
    $items = $pdo->query("SELECT * FROM shipment_items WHERE shipment_id = " . (int)$shipmentId . " ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC) ?: [];
    if (empty($items)) {
        return;
    }

    if ($method === 'manual') {
        foreach ($items as $it) {
            $effQty = max(1, (int)$it['qty_received'] > 0 ? (int)$it['qty_received'] : (int)$it['qty_dispatched']);
            $landed = round((float)$it['unit_buy_bdt'] + ((float)$it['allocated_shipping_bdt'] / $effQty), 2);
            $pdo->prepare("UPDATE shipment_items SET actual_landed_unit_bdt = ? WHERE id = ?")->execute([$landed, (int)$it['id']]);
        }
        return;
    }

    $basisTotal = 0.0;
    foreach ($items as $it) {
        if ($method === 'weight') {
            $basisTotal += (float)$it['weight_kg'];
        } elseif ($method === 'volume') {
            $basisTotal += (float)$it['volume_cbm'];
        } else {
            $basisTotal += max(1, (int)$it['qty_dispatched']);
        }
    }
    if ($basisTotal <= 0) {
        $method = 'quantity';
        $basisTotal = 0.0;
        foreach ($items as $it) {
            $basisTotal += max(1, (int)$it['qty_dispatched']);
        }
    }

    $upd = $pdo->prepare("UPDATE shipment_items SET allocated_shipping_bdt = ?, actual_landed_unit_bdt = ? WHERE id = ?");
    foreach ($items as $it) {
        $basis = $method === 'weight'
            ? (float)$it['weight_kg']
            : ($method === 'volume' ? (float)$it['volume_cbm'] : (float)max(1, (int)$it['qty_dispatched']));
        $alloc = $basisTotal > 0 ? round($totalExpense * ($basis / $basisTotal), 2) : 0.00;
        $effQty = max(1, (int)$it['qty_received'] > 0 ? (int)$it['qty_received'] : (int)$it['qty_dispatched']);
        $landed = round((float)$it['unit_buy_bdt'] + ($alloc / $effQty), 2);
        $upd->execute([$alloc, $landed, (int)$it['id']]);
    }
}

function shipments_apply_receiving_to_inventory(int $shipmentId, int $adminId): array
{
    $pdo = db();
    $stS = $pdo->prepare("SELECT id, shipment_code FROM shipments WHERE id = ? LIMIT 1");
    $stS->execute([$shipmentId]);
    $shp = $stS->fetch(PDO::FETCH_ASSOC);
    if (!$shp) {
        return ['ok' => false, 'message' => 'Shipment not found.'];
    }

    $items = $pdo->query("SELECT * FROM shipment_items WHERE shipment_id = " . (int)$shipmentId)->fetchAll(PDO::FETCH_ASSOC) ?: [];
    $appliedCount = 0;
    $totalUnits   = 0;
    $withOptions  = [];
    $stType       = $pdo->prepare('SELECT product_type FROM products WHERE id = ?');

    $pdo->beginTransaction();
    try {
        foreach ($items as $it) {
            $qty = (int)$it['qty_received'];
            $pid = (int)($it['product_id'] ?? 0);
            if ($pid > 0 && $qty > 0 && (int)$it['inventory_applied'] === 0) {
                // Stock of a product with options belongs to one option, which a shipment line does not name
                $stType->execute([$pid]);
                if ($stType->fetchColumn() === 'variable') {
                    $withOptions[] = "{$it['item_label']} ({$qty})";
                    continue;
                }
                $ok = stock_adjust($pid, null, $qty, 'restock', null, "BD Receiving: {$shp['shipment_code']}");
                if ($ok) {
                    $pdo->prepare("UPDATE shipment_items SET inventory_applied = 1, applied_at = NOW(), applied_by = ? WHERE id = ?")
                        ->execute([$adminId ?: null, (int)$it['id']]);
                    $appliedCount++;
                    $totalUnits += $qty;
                }
            }
        }
        $pdo->prepare("UPDATE shipments SET status = 'receiving_completed', updated_at = NOW() WHERE id = ?")->execute([$shipmentId]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        return ['ok' => false, 'message' => 'Failed to apply receiving: ' . $e->getMessage()];
    }

    if (function_exists('log_activity')) {
        log_activity('shipment.receive', "Applied BD receiving for {$shp['shipment_code']}: {$appliedCount} line(s), {$totalUnits} units added to stock.");
    }
    $message = "Receiving approved: {$appliedCount} product line(s) (+{$totalUnits} units) updated in inventory.";
    if ($withOptions) {
        $message .= ' Not added, because these products have options: ' . implode(', ', $withOptions) . '. Add their units to the right option on the Inventory page.';
    }
    return ['ok' => true, 'message' => $message];
}
