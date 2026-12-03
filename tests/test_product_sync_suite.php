<?php
/**
 * Integration & Unit Test Suite for Controlled Google Sheets Product Sync.
 * Tests dynamic headers, duplicate SKU rejection, unknown category rejection,
 * staging, stale-proposal superseding, approval (without overwriting stock),
 * repeated sync idempotency, and rejection.
 */
declare(strict_types=1);

require_once dirname(__DIR__) . '/config/env.php';
require_once dirname(__DIR__) . '/config/database.php';
require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/includes/product_sync/SyncService.php';

sync_ensure_tables();
$pdo = db();
$passed = 0;
$failed = 0;

function assert_sync(bool $cond, string $label): void
{
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "  [PASS] {$label}\n";
    } else {
        $failed++;
        echo "  [FAIL] {$label}\n";
    }
}

echo "==========================================================\n";
echo "Starting Google Sheets Product Sync Test Suite\n";
echo "==========================================================\n\n";

$testSku1 = 'JP-SYNC-TEST-' . time() . '-A';
$testSku2 = 'JP-SYNC-TEST-' . time() . '-B';

try {
    // 1. Dynamic reordered headers + duplicate SKU + unknown category + valid row
    $grid = [
        ['sku', 'price', 'name', 'category', 'status', 'sync_status'], // reordered + metadata col
        [$testSku1, '450', 'Sync Test Product A', 'Gadgets', 'draft', 'pending'],
        [$testSku1, '450', 'Duplicate SKU Row', 'Gadgets', 'draft', ''],
        [$testSku2, '300', 'Unknown Cat Row', 'NoSuchCategoryXYZ', 'draft', ''],
        ['', '100', 'Blank SKU Row', 'Gadgets', 'draft', ''],
    ];

    $res1 = sync_stage_rows($grid, 'manual', 1);
    assert_sync($res1['ok'] === true, 'sync_stage_rows succeeds with reordered headers');
    assert_sync(($res1['summary']['stagedCreate'] ?? 0) === 1, 'Stages 1 valid create candidate');
    assert_sync(($res1['summary']['failed'] ?? 0) === 3, 'Rejects duplicate SKU, unknown category, and blank SKU');

    // 2. Repeated sync with identical data produces no_change
    $res2 = sync_stage_rows([$grid[0], $grid[1]], 'manual', 1);
    assert_sync(($res2['summary']['unchanged'] ?? 0) === 1 && ($res2['summary']['stagedCreate'] ?? 0) === 0, 'Repeated sync is idempotent (no_change)');

    // 3. Stale-proposal superseding when price changes before approval
    $gridUpdated = [
        $grid[0],
        [$testSku1, '550', 'Sync Test Product A', 'Gadgets', 'draft', 'pending'],
    ];
    $res3 = sync_stage_rows($gridUpdated, 'manual', 1);
    assert_sync(($res3['summary']['stagedCreate'] ?? 0) === 1, 'Supersedes pending proposal when spreadsheet price changes');

    // 4. Approve staging creates product with price=550 and stock=0
    $stId = (int)$pdo->query("SELECT id FROM product_sync_staging WHERE sku = " . $pdo->quote($testSku1) . " AND status = 'pending' ORDER BY id DESC LIMIT 1")->fetchColumn();
    assert_sync($stId > 0, 'Found pending staging record');
    $appRes = sync_approve_staging($stId, 1);
    assert_sync($appRes['ok'] === true, 'sync_approve_staging creates live product transactionally');

    $prod = $pdo->query("SELECT id, price, stock, status FROM products WHERE sku = " . $pdo->quote($testSku1) . " LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    assert_sync((float)($prod['price'] ?? 0) === 550.0 && (int)($prod['stock'] ?? -1) === 0, 'Approved product has latest price 550 and stock 0');

    // 5. Update proposal & reject leaves live product unchanged
    $gridReject = [
        $grid[0],
        [$testSku1, '999', 'Sync Test Product A', 'Gadgets', 'active', ''],
    ];
    sync_stage_rows($gridReject, 'manual', 1);
    $stId2 = (int)$pdo->query("SELECT id FROM product_sync_staging WHERE sku = " . $pdo->quote($testSku1) . " AND status = 'pending' ORDER BY id DESC LIMIT 1")->fetchColumn();
    $rejRes = sync_reject_staging($stId2, 1, 'Test rejection');
    assert_sync($rejRes['ok'] === true, 'sync_reject_staging marks proposal rejected');
    $prodAfter = $pdo->query("SELECT price, status FROM products WHERE sku = " . $pdo->quote($testSku1) . " LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    assert_sync((float)$prodAfter['price'] === 550.0 && $prodAfter['status'] === 'draft', 'Rejected proposal does not alter live product');
} finally {
    // Cleanup test rows
    $pdo->prepare("DELETE FROM products WHERE sku IN (?, ?)")->execute([$testSku1, $testSku2]);
    $pdo->prepare("DELETE FROM product_sync_staging WHERE sku IN (?, ?)")->execute([$testSku1, $testSku2]);
    $pdo->prepare("DELETE FROM product_sync_items WHERE sku IN (?, ?)")->execute([$testSku1, $testSku2]);
    $pdo->prepare("DELETE FROM product_sync_logs WHERE sku IN (?, ?)")->execute([$testSku1, $testSku2]);
}

echo "\n==========================================================\n";
echo "Results: {$passed} passed, {$failed} failed\n";
echo "==========================================================\n";
exit($failed > 0 ? 1 : 0);
