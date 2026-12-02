<?php
/**
 * Product Research & Evaluation Backend Helpers.
 * Completely independent of storefront products & CSV import.
 */

function research_ensure_tables(): void
{
    static $checked = false;
    if ($checked) {
        return;
    }
    $checked = true;
    try {
        $pdo = db();
        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS `product_research` (
              `id`                      INT UNSIGNED NOT NULL AUTO_INCREMENT,
              `research_code`           VARCHAR(40)  NOT NULL,
              `product_name`            VARCHAR(200) NOT NULL,
              `source_marketplace`      VARCHAR(60)  NULL DEFAULT NULL,
              `original_product_link`   VARCHAR(1000) NULL DEFAULT NULL,
              `original_price_rmb`      DECIMAL(10,2) NULL DEFAULT NULL,
              `exchange_rate`           DECIMAL(8,4) NOT NULL DEFAULT 19.0000,
              `estimated_shipping_cost` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
              `estimated_other_costs`   DECIMAL(10,2) NOT NULL DEFAULT 0.00,
              `target_markup_pct`       DECIMAL(6,2) NOT NULL DEFAULT 50.00,
              `proposed_selling_price`  DECIMAL(10,2) NULL DEFAULT NULL,
              `category_id`             INT UNSIGNED NULL DEFAULT NULL,
              `brand`                   VARCHAR(100) NULL DEFAULT NULL,
              `product_notes`           TEXT NULL DEFAULT NULL,
              `image_path`              VARCHAR(500) NULL DEFAULT NULL,
              `file_id`                 INT UNSIGNED NULL DEFAULT NULL,
              `supplier_notes`          TEXT NULL DEFAULT NULL,
              `demand_assessment`       TEXT NULL DEFAULT NULL,
              `risk_assessment`         TEXT NULL DEFAULT NULL,
              `priority`                ENUM('low','medium','high') NOT NULL DEFAULT 'medium',
              `status`                  ENUM('research','shortlisted','approved','testing','promising','scaling','discontinued','rejected') NOT NULL DEFAULT 'research',
              `admin_notes`             TEXT NULL DEFAULT NULL,
              `linked_product_id`       INT UNSIGNED NULL DEFAULT NULL,
              `linked_sku`              VARCHAR(80)  NULL DEFAULT NULL,
              `linked_at`               DATETIME     NULL DEFAULT NULL,
              `linked_by`               INT UNSIGNED NULL DEFAULT NULL,
              `created_by`              INT UNSIGNED NULL DEFAULT NULL,
              `created_at`              DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              `updated_at`              DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
              PRIMARY KEY (`id`),
              UNIQUE KEY `uq_pr_research_code` (`research_code`),
              KEY `idx_pr_status` (`status`),
              KEY `idx_pr_category` (`category_id`),
              KEY `idx_pr_priority` (`priority`),
              KEY `idx_pr_marketplace` (`source_marketplace`),
              KEY `idx_pr_linked_product` (`linked_product_id`),
              KEY `idx_pr_created_at` (`created_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS `product_research_history` (
              `id`          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
              `research_id` INT UNSIGNED NOT NULL,
              `old_status`  VARCHAR(30) NULL DEFAULT NULL,
              `new_status`  VARCHAR(30) NOT NULL,
              `note`        VARCHAR(255) NULL DEFAULT NULL,
              `changed_by`  INT UNSIGNED NULL DEFAULT NULL,
              `created_at`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              PRIMARY KEY (`id`),
              KEY `idx_prh_research` (`research_id`, `created_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS `product_research_pricing_history` (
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
              KEY `idx_prph_research` (`research_id`, `created_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
    } catch (Throwable $e) {
        // Non-fatal in read-only contexts
    }
}

function research_record_pricing_snapshot(int $researchId, array $record, int $adminId): void
{
    research_ensure_tables();
    $econ = research_calculate_economics($record);
    try {
        $pdo = db();
        $stLast = $pdo->prepare(
            "SELECT original_price_rmb, exchange_rate, estimated_shipping_cost, estimated_other_costs,
                    target_markup_pct, proposed_selling_price
             FROM product_research_pricing_history
             WHERE research_id = ?
             ORDER BY id DESC LIMIT 1"
        );
        $stLast->execute([$researchId]);
        $last = $stLast->fetch(PDO::FETCH_ASSOC);
        $curRmb   = ($record['original_price_rmb'] !== null && $record['original_price_rmb'] !== '') ? round((float)$record['original_price_rmb'], 2) : null;
        $curRate  = round((float)($record['exchange_rate'] ?? 19), 4);
        $curShip  = round((float)($record['estimated_shipping_cost'] ?? 0), 2);
        $curOther = round((float)($record['estimated_other_costs'] ?? 0), 2);
        $curMkp   = round((float)($record['target_markup_pct'] ?? 50), 2);
        $curSell  = $econ['selling_price'] !== null ? round((float)$econ['selling_price'], 2) : null;

        if ($last) {
            $same = ($last['original_price_rmb'] === null ? null : (float)$last['original_price_rmb']) === $curRmb
                && (float)$last['exchange_rate'] === $curRate
                && (float)$last['estimated_shipping_cost'] === $curShip
                && (float)$last['estimated_other_costs'] === $curOther
                && (float)$last['target_markup_pct'] === $curMkp
                && ($last['proposed_selling_price'] === null ? null : (float)$last['proposed_selling_price']) === $curSell;
            if ($same) {
                return;
            }
        }

        $pdo->prepare(
            "INSERT INTO product_research_pricing_history
                (research_id, original_price_rmb, exchange_rate, estimated_shipping_cost, estimated_other_costs,
                 estimated_landed_cost_bdt, target_markup_pct, proposed_selling_price,
                 estimated_gross_profit, estimated_gross_margin_pct, calculated_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
        )->execute([
            $researchId,
            $curRmb,
            $curRate,
            $curShip,
            $curOther,
            $econ['estimated_landed_cost'],
            $curMkp,
            $curSell,
            $econ['estimated_profit'],
            $econ['estimated_margin'],
            $adminId ?: null,
        ]);
    } catch (Throwable $e) {
    }
}

function research_statuses(): array
{
    return [
        'research'     => ['label' => 'Research',     'badge' => 'text-bg-secondary'],
        'shortlisted'  => ['label' => 'Shortlisted',  'badge' => 'text-bg-info'],
        'approved'     => ['label' => 'Approved',     'badge' => 'text-bg-primary'],
        'testing'      => ['label' => 'Testing',      'badge' => 'text-bg-warning text-dark'],
        'promising'    => ['label' => 'Promising',    'badge' => 'text-bg-success'],
        'scaling'      => ['label' => 'Scaling',      'badge' => 'text-bg-success'],
        'discontinued' => ['label' => 'Discontinued', 'badge' => 'text-bg-dark'],
        'rejected'     => ['label' => 'Rejected',     'badge' => 'text-bg-danger'],
    ];
}

function research_priorities(): array
{
    return [
        'high'   => ['label' => 'High',   'badge' => 'text-bg-danger'],
        'medium' => ['label' => 'Medium', 'badge' => 'text-bg-warning text-dark'],
        'low'    => ['label' => 'Low',    'badge' => 'text-bg-secondary'],
    ];
}

function research_marketplaces(): array
{
    return ['1688', 'Pinduoduo', 'Taobao', 'Alibaba', 'AliExpress', 'Temu', 'Other'];
}

function research_generate_code(): string
{
    research_ensure_tables();
    $pdo = db();
    for ($i = 0; $i < 10; $i++) {
        $code = 'RSC-' . date('ymd') . '-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 4));
        $st = $pdo->prepare("SELECT id FROM product_research WHERE research_code = ? LIMIT 1");
        $st->execute([$code]);
        if (!$st->fetch()) {
            return $code;
        }
    }
    return 'RSC-' . time();
}

/**
 * Derive all financial calculations from source inputs (never stored independently).
 */
function research_calculate_economics(array $r): array
{
    $rmb      = isset($r['original_price_rmb']) && $r['original_price_rmb'] !== null && $r['original_price_rmb'] !== ''
        ? (float)$r['original_price_rmb'] : null;
    $rate     = isset($r['exchange_rate']) && (float)$r['exchange_rate'] > 0
        ? (float)$r['exchange_rate'] : 19.0;
    $shipping = isset($r['estimated_shipping_cost']) && $r['estimated_shipping_cost'] !== ''
        ? (float)$r['estimated_shipping_cost'] : 0.0;
    $other    = isset($r['estimated_other_costs']) && $r['estimated_other_costs'] !== ''
        ? (float)$r['estimated_other_costs'] : 0.0;
    $markup   = isset($r['target_markup_pct']) && $r['target_markup_pct'] !== ''
        ? (float)$r['target_markup_pct'] : 50.0;

    $productCostBdt = $rmb !== null ? round($rmb * $rate, 2) : null;
    $landedCostBdt  = $productCostBdt !== null ? round($productCostBdt + $shipping + $other, 2) : null;
    $suggestedPrice = $landedCostBdt !== null ? round($landedCostBdt * (1 + ($markup / 100)), 2) : null;

    $manualSell = isset($r['proposed_selling_price']) && $r['proposed_selling_price'] !== null && $r['proposed_selling_price'] !== ''
        ? (float)$r['proposed_selling_price'] : null;
    $sellingPrice = $manualSell ?? $suggestedPrice;

    $profit = ($sellingPrice !== null && $landedCostBdt !== null) ? round($sellingPrice - $landedCostBdt, 2) : null;
    $margin = ($profit !== null && $sellingPrice > 0) ? round(($profit / $sellingPrice) * 100, 1) : null;

    return [
        'exchange_rate'              => round($rate, 4),
        'estimated_product_cost_bdt' => $productCostBdt,
        'estimated_landed_cost'      => $landedCostBdt,
        'suggested_selling_price'    => $suggestedPrice,
        'selling_price_bdt'          => $sellingPrice,
        'estimated_profit'           => $profit,
        'estimated_margin'           => $margin,
    ];
}

/**
 * Simple evaluation indicators (advisory only, never auto-rejects).
 */
function research_evaluation_indicators(array $r, array $econ): array
{
    $indicators = [];
    $margin = $econ['estimated_margin'];
    $profit = $econ['estimated_profit'];
    $landed = $econ['estimated_landed_cost'];
    $ship   = (float)($r['estimated_shipping_cost'] ?? 0);

    if ($margin !== null && $profit !== null) {
        if ($margin >= 30 && $profit > 0) {
            $indicators[] = ['label' => 'Attractive pricing', 'class' => 'text-bg-success'];
        } elseif ($margin < 20) {
            $indicators[] = ['label' => 'Low estimated margin', 'class' => 'text-bg-warning text-dark'];
        }
    }
    if ($landed !== null && $landed >= 2500) {
        $indicators[] = ['label' => 'High sourcing cost', 'class' => 'text-bg-warning text-dark'];
    }
    if ($ship <= 0) {
        $indicators[] = ['label' => 'Missing shipping estimate', 'class' => 'text-bg-secondary'];
    }
    if (empty($r['source_marketplace']) || empty($r['original_product_link']) || $econ['estimated_product_cost_bdt'] === null || empty($r['category_id'])) {
        $indicators[] = ['label' => 'Incomplete research', 'class' => 'text-bg-info'];
    }
    $riskText = strtolower(trim((string)($r['risk_assessment'] ?? '')));
    if ($riskText !== '' && preg_match('/\b(high|fragile|battery|liquid|restricted|customs|delay|defective)\b/i', $riskText)) {
        $indicators[] = ['label' => 'High-risk sourcing', 'class' => 'text-bg-danger'];
    }
    return $indicators;
}

function research_image_url(?string $imagePath): ?string
{
    if (empty($imagePath)) {
        return null;
    }
    if (str_starts_with($imagePath, 'http://') || str_starts_with($imagePath, 'https://')) {
        return $imagePath;
    }
    if (function_exists('storage')) {
        try {
            $u = storage()->getUrl($imagePath);
            if (!empty($u) && str_starts_with($u, 'http')) {
                return $u;
            }
        } catch (Throwable $e) {}
    }
    $clean = ltrim($imagePath, '/');
    if (defined('UPLOADS_PATH') && file_exists(UPLOADS_PATH . '/research/' . $clean)) {
        return UPLOADS_URL . 'research/' . $clean;
    }
    if (defined('UPLOADS_PATH') && file_exists(UPLOADS_PATH . '/' . $clean)) {
        return UPLOADS_URL . $clean;
    }
    if (defined('ROOT_PATH') && file_exists(ROOT_PATH . '/assets/uploads/research/' . $clean)) {
        return BASE_URL . 'assets/uploads/research/' . $clean;
    }
    return null;
}

function research_status_counts(): array
{
    research_ensure_tables();
    $counts = ['total' => 0];
    foreach (array_keys(research_statuses()) as $k) {
        $counts[$k] = 0;
    }
    try {
        $rows = db()->query("SELECT status, COUNT(*) AS cnt FROM product_research GROUP BY status")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $row) {
            $st = (string)$row['status'];
            $c  = (int)$row['cnt'];
            $counts[$st] = $c;
            $counts['total'] += $c;
        }
    } catch (Throwable $e) {}
    return $counts;
}

function research_change_status(int $id, string $newStatus, int $adminId, string $note = ''): array
{
    research_ensure_tables();
    $statuses = research_statuses();
    if (!isset($statuses[$newStatus])) {
        return ['ok' => false, 'message' => 'Invalid research status.'];
    }
    $pdo = db();
    $st = $pdo->prepare("SELECT id, product_name, status FROM product_research WHERE id = ? LIMIT 1");
    $st->execute([$id]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        return ['ok' => false, 'message' => 'Research record not found.'];
    }
    $oldStatus = (string)$row['status'];
    if ($oldStatus === $newStatus) {
        return ['ok' => true, 'message' => 'Status unchanged.'];
    }
    $pdo->prepare("UPDATE product_research SET status = :st, updated_at = NOW() WHERE id = :id")
        ->execute([':st' => $newStatus, ':id' => $id]);
    $pdo->prepare("INSERT INTO product_research_history (research_id, old_status, new_status, note, changed_by) VALUES (?, ?, ?, ?, ?)")
        ->execute([$id, $oldStatus, $newStatus, $note !== '' ? $note : null, $adminId ?: null]);

    if (function_exists('log_activity')) {
        log_activity('research.status', "Changed research #{$id} ({$row['product_name']}) status from {$oldStatus} to {$newStatus}");
    }
    return ['ok' => true, 'message' => "Status updated to {$statuses[$newStatus]['label']}."];
}

function research_link_product(int $researchId, int $productId, int $adminId): array
{
    research_ensure_tables();
    $pdo = db();
    $stR = $pdo->prepare("SELECT id, product_name FROM product_research WHERE id = ? LIMIT 1");
    $stR->execute([$researchId]);
    $resRow = $stR->fetch(PDO::FETCH_ASSOC);
    if (!$resRow) {
        return ['ok' => false, 'message' => 'Research record not found.'];
    }

    $stP = $pdo->prepare("SELECT id, name, sku, deleted_at FROM products WHERE id = ? LIMIT 1");
    $stP->execute([$productId]);
    $prod = $stP->fetch(PDO::FETCH_ASSOC);
    if (!$prod || !empty($prod['deleted_at'])) {
        return ['ok' => false, 'message' => 'Storefront product not found or is in Recycle Bin.'];
    }

    // Prevent duplicate link to another research record
    $stDup = $pdo->prepare("SELECT id, research_code FROM product_research WHERE linked_product_id = ? AND id <> ? LIMIT 1");
    $stDup->execute([$productId, $researchId]);
    if ($dup = $stDup->fetch(PDO::FETCH_ASSOC)) {
        return ['ok' => false, 'message' => "This product is already linked to research record {$dup['research_code']}."];
    }

    $pdo->prepare(
        "UPDATE product_research
         SET linked_product_id = :pid, linked_sku = :sku, linked_at = NOW(), linked_by = :aid
         WHERE id = :rid"
    )->execute([
        ':pid' => $productId,
        ':sku' => $prod['sku'] ?: null,
        ':aid' => $adminId ?: null,
        ':rid' => $researchId,
    ]);

    if (function_exists('log_activity')) {
        log_activity('research.link', "Linked research #{$researchId} to product #{$productId} (SKU: " . ($prod['sku'] ?: 'N/A') . ")");
    }
    return ['ok' => true, 'message' => "Linked to storefront product \"{$prod['name']}\"."];
}
