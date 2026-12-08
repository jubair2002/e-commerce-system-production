<?php
/**
 * Business Expenses & Actual Profitability Helpers (Phase 9 / Section 13).
 * Avoids double-counting procurement, shipment, and operating expenses.
 */

function finance_ensure_tables(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    try {
        $pdo = db();
        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS `business_expenses` (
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
              KEY `idx_be_product` (`product_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
    } catch (Throwable $e) {
    }
}

function finance_expense_categories(): array
{
    return [
        'advertising'        => 'Advertising & Marketing',
        'packaging'          => 'Packaging Materials',
        'office_admin'       => 'Office & Administration',
        'software'           => 'Software & Subscriptions',
        'payment_processing' => 'Payment & COD Fees',
        'delivery_loss'      => 'Delivery-Related Losses',
        'returns_refunds'    => 'Returns & Refunds',
        'other'              => 'Other Operating Expenses',
    ];
}

function finance_profitability_report(string $fromDate, string $toDate): array
{
    finance_ensure_tables();
    $pdo = db();

    // 1. Order revenue & refunds/cancellations in period (exclude vendor net_payable so only store revenue + commission count)
    $stRev = $pdo->prepare(
        "SELECT
            COALESCE(SUM(CASE WHEN status NOT IN ('cancelled','refunded') THEN total ELSE 0 END), 0) AS net_sales,
            COALESCE(SUM(CASE WHEN status IN ('cancelled','refunded') THEN total ELSE 0 END), 0) AS cancelled_refunded,
            COUNT(CASE WHEN status NOT IN ('cancelled','refunded') THEN 1 END) AS active_orders,
            COUNT(CASE WHEN status IN ('cancelled','refunded') THEN 1 END) AS bad_orders
         FROM orders
         WHERE DATE(created_at) BETWEEN ? AND ?"
    );
    $stRev->execute([$fromDate, $toDate]);
    $rev = $stRev->fetch(PDO::FETCH_ASSOC) ?: ['net_sales' => 0, 'cancelled_refunded' => 0, 'active_orders' => 0, 'bad_orders' => 0];

    $vendorPayableInPeriod = 0.0;
    try {
        $stVp = $pdo->prepare(
            "SELECT COALESCE(SUM(vo.net_payable), 0)
             FROM vendor_orders vo
             INNER JOIN orders o ON o.id = vo.order_id
             WHERE o.status NOT IN ('cancelled','refunded') AND DATE(o.created_at) BETWEEN ? AND ?"
        );
        $stVp->execute([$fromDate, $toDate]);
        $vendorPayableInPeriod = (float)$stVp->fetchColumn();
    } catch (Throwable $e) {}

    // 2. Latest actual landed unit cost per product from shipment_items (with fallback to products.cost_price if column exists)
    $landedMap = [];
    try {
        $rowsL = $pdo->query(
            "SELECT si.product_id, si.actual_landed_unit_bdt
             FROM shipment_items si
             WHERE si.product_id IS NOT NULL AND si.actual_landed_unit_bdt > 0
             ORDER BY si.id DESC"
        )->fetchAll(PDO::FETCH_ASSOC) ?: [];
        foreach ($rowsL as $r) {
            $pid = (int)$r['product_id'];
            if (!isset($landedMap[$pid])) {
                $landedMap[$pid] = ['cost' => (float)$r['actual_landed_unit_bdt'], 'source' => 'shipment'];
            }
        }
    } catch (Throwable $e) {}

    // 3. Product-level sales & attributed direct business expenses
    $expByProduct = [];
    $stEp = $pdo->prepare(
        "SELECT product_id, COALESCE(SUM(amount_bdt), 0) AS total_exp
         FROM business_expenses
         WHERE product_id IS NOT NULL AND expense_date BETWEEN ? AND ?
         GROUP BY product_id"
    );
    $stEp->execute([$fromDate, $toDate]);
    foreach ($stEp->fetchAll(PDO::FETCH_ASSOC) ?: [] as $er) {
        $expByProduct[(int)$er['product_id']] = (float)$er['total_exp'];
    }

    $stProd = $pdo->prepare(
        "SELECT p.id, p.name, p.sku, p.price, p.sale_price, p.stock, p.vendor_id,
                COALESCE(SUM(CASE WHEN o.status NOT IN ('cancelled','refunded') THEN oi.quantity ELSE 0 END), 0) AS units_sold,
                COALESCE(SUM(CASE WHEN o.status NOT IN ('cancelled','refunded') THEN oi.line_total ELSE 0 END), 0) AS gross_revenue,
                COALESCE(SUM(CASE WHEN o.status NOT IN ('cancelled','refunded') THEN voi.commission_amount ELSE 0 END), 0) AS vendor_commission
         FROM order_items oi
         JOIN orders o ON o.id = oi.order_id
         JOIN products p ON p.id = oi.product_id
         LEFT JOIN vendor_order_items voi ON voi.order_item_id = oi.id
         WHERE DATE(o.created_at) BETWEEN ? AND ?
         GROUP BY p.id
         ORDER BY gross_revenue DESC
         LIMIT 100"
    );
    $stProd->execute([$fromDate, $toDate]);
    $productRows = [];
    $totalCogs = 0.0;
    foreach ($stProd->fetchAll(PDO::FETCH_ASSOC) ?: [] as $pr) {
        $pid = (int)$pr['id'];
        $units = (int)$pr['units_sold'];
        $isVendorItem = !empty($pr['vendor_id']);
        $gRev  = $isVendorItem ? (float)$pr['vendor_commission'] : (float)$pr['gross_revenue'];
        $unitCost = $isVendorItem ? 0.0 : ($landedMap[$pid]['cost'] ?? 0.0);
        $costSrc  = $isVendorItem ? 'vendor_commission' : ($landedMap[$pid]['source'] ?? 'none');
        $cogs     = $isVendorItem ? 0.0 : round($units * $unitCost, 2);
        $directEx = $expByProduct[$pid] ?? 0.0;
        $gProfit  = round($gRev - $cogs, 2);
        $contrib  = round($gProfit - $directEx, 2);
        $margin   = $gRev > 0 ? round(($contrib / $gRev) * 100, 1) : 0.0;
        $totalCogs += $cogs;

        $productRows[] = [
            'id'           => $pid,
            'name'         => $pr['name'],
            'sku'          => $pr['sku'],
            'units_sold'   => $units,
            'gross_rev'    => $gRev,
            'unit_cost'    => $unitCost,
            'cost_source'  => $costSrc,
            'cogs'         => $cogs,
            'direct_exp'   => $directEx,
            'gross_profit' => $gProfit,
            'contribution' => $contrib,
            'margin_pct'   => $margin,
        ];
    }

    // 4. Total Operating Business Expenses (all categories, separate from COGS/shipments)
    $stExp = $pdo->prepare("SELECT COALESCE(SUM(amount_bdt), 0) FROM business_expenses WHERE expense_date BETWEEN ? AND ?");
    $stExp->execute([$fromDate, $toDate]);
    $totalOpEx = (float)$stExp->fetchColumn();

    // 5. Reference totals for Procurement & Shipments in period
    $totalPoBdt = 0.0;
    $totalShpBdt = 0.0;
    try {
        $stPo = $pdo->prepare("SELECT COALESCE(SUM(total_bdt), 0) FROM purchase_orders WHERE status <> 'cancelled' AND order_date BETWEEN ? AND ?");
        $stPo->execute([$fromDate, $toDate]);
        $totalPoBdt = (float)$stPo->fetchColumn();

        $stShp = $pdo->prepare("SELECT COALESCE(SUM(amount_bdt), 0) FROM shipment_expenses WHERE DATE(created_at) BETWEEN ? AND ?");
        $stShp->execute([$fromDate, $toDate]);
        $totalShpBdt = (float)$stShp->fetchColumn();
    } catch (Throwable $e) {}

    $netSales  = max(0.0, round((float)$rev['net_sales'] - $vendorPayableInPeriod, 2));
    $grossProf = round($netSales - $totalCogs, 2);
    $netProfit = round($grossProf - $totalOpEx, 2);

    return [
        'from'               => $fromDate,
        'to'                 => $toDate,
        'net_sales'          => $netSales,
        'cancelled_refunded' => (float)$rev['cancelled_refunded'],
        'active_orders'      => (int)$rev['active_orders'],
        'bad_orders'         => (int)$rev['bad_orders'],
        'total_cogs'         => round($totalCogs, 2),
        'gross_profit'       => $grossProf,
        'operating_expenses' => round($totalOpEx, 2),
        'net_profit'         => $netProfit,
        'po_spend_bdt'       => round($totalPoBdt, 2),
        'shipment_spend_bdt' => round($totalShpBdt, 2),
        'products'           => $productRows,
    ];
}
