<?php
/**
 * Regression Test Suite: Manual CSV Import vs Google Sheets Variant Sync
 *
 * Verifies:
 * - Identical parent product, product_type, options, option values, and variant combinations
 *   between manual CSV import pipeline and Google Sheets sync (sync_stage_rows + sync_approve_staging)
 * - Simple products (0 options and 1 single option value)
 * - Multiple colors, multiple sizes, multiple models, and combined Color x Size x Model
 * - Repeated synchronization idempotency (no duplicate options, values, or variants)
 * - Existing products with variants (preserves IDs, live stock, custom variant prices, and order history)
 * - Upgrading an existing simple product to variable via Sheet sync
 */

declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/config/env.php';
require_once $root . '/config/database.php';
require_once $root . '/includes/functions.php';
require_once $root . '/includes/catalog.php';
require_once $root . '/includes/product_import_pipeline.php';
require_once $root . '/includes/product_sync/SyncService.php';
require_once $root . '/admin/product_import.php';

sync_ensure_tables();
$pdo = db();

$passed = 0;
$failed = 0;

function vs_assert(string $label, bool $cond, string $detail = ''): void
{
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "  [PASS] {$label}\n";
    } else {
        $failed++;
        echo "  [FAIL] {$label}" . ($detail !== '' ? " - {$detail}" : '') . "\n";
    }
}

function vs_snapshot_product(PDO $pdo, int $productId): array
{
    $p = $pdo->prepare("SELECT id, name, sku, product_type, price, sale_price, stock, status FROM products WHERE id = ? LIMIT 1");
    $p->execute([$productId]);
    $prod = $p->fetch(PDO::FETCH_ASSOC) ?: [];

    $opts = product_options_get($productId);
    $vars = variants_get($productId, false);

    $normOpts = [];
    foreach ($opts as $o) {
        $normOpts[] = [
            'name'         => $o['name'],
            'display_type' => $o['display_type'],
            'values'       => array_map(static fn($v) => $v['value'], $o['values'] ?? []),
        ];
    }

    $normVars = [];
    foreach ($vars as $v) {
        $normVars[] = [
            'label'      => $v['label'],
            'sku'        => $v['sku'],
            'price'      => $v['price'],
            'sale_price' => $v['sale_price'],
            'stock'      => (int)$v['stock'],
            'status'     => $v['status'],
        ];
    }
    usort($normVars, static fn($a, $b) => strcmp((string)$a['label'], (string)$b['label']));

    return [
        'product'  => $prod,
        'options'  => $normOpts,
        'variants' => $normVars,
    ];
}

echo "==========================================================\n";
echo "Google Sheets vs Manual CSV Variant Sync Regression Suite\n";
echo "==========================================================\n";

$uniq = (string)time() . '_' . random_int(100, 999);
$catName = 'SyncVarCat_' . $uniq;
$catSlug = 'sync-var-cat-' . $uniq;
$createdProductIds = [];
$createdSkus = [];
$createdOrderIds = [];
$catId = 0;

try {
    $pdo->prepare("INSERT INTO categories (name, slug, created_at, updated_at) VALUES (?, ?, NOW(), NOW())")
        ->execute([$catName, $catSlug]);
    $catId = (int)$pdo->lastInsertId();

    $headers = ['name', 'sku', 'product_type', 'category', 'price', 'sale_price', 'color', 'size', 'model', 'status'];

    // -------------------------------------------------------------------------
    // 1. Exact parity test: Manual CSV import pipeline vs Google Sheets sync
    //    Example: SHOE-001, Products with option, Color: Black, White, Size: 40, 41, 42, Model: Standard
    // -------------------------------------------------------------------------
    $csvSku   = 'SHOE-CSV-' . $uniq;
    $sheetSku = 'SHOE-SHT-' . $uniq;
    $createdSkus[] = $csvSku;
    $createdSkus[] = $sheetSku;

    // 1a. Simulate manual CSV pipeline on CSV file
    $csvTmp = tempnam(sys_get_temp_dir(), 'csv_var_parity_');
    $fp = fopen($csvTmp, 'w');
    fputcsv($fp, array_merge($headers, ['stock']));
    fputcsv($fp, ['Runner Shoe', $csvSku, 'Products with option', $catName, '1200.00', '999.00', 'Black, White', '40, 41, 42', 'Standard', 'draft', '0']);
    fclose($fp);

    $delim = detect_csv_delimiter($csvTmp);
    $fpRead = fopen($csvTmp, 'r');
    $rawH = fgetcsv($fpRead, 0, $delim, '"', '\\');
    $hMap = [];
    foreach ($rawH as $idx => $h) {
        $hMap[normalize_csv_header((string)$h)] = $idx;
    }
    $csvRow = fgetcsv($fpRead, 0, $delim, '"', '\\');
    fclose($fpRead);
    @unlink($csvTmp);

    $csvGet = static fn(string $k): string => isset($hMap[$k], $csvRow[$hMap[$k]]) ? trim((string)$csvRow[$hMap[$k]]) : '';
    $csvOpts = product_import_parse_options([
        'color' => $csvGet('color'),
        'size'  => $csvGet('size'),
        'model' => $csvGet('model'),
    ]);
    $csvCombos = product_import_count_combinations($csvOpts);
    $csvPtype  = product_import_detect_product_type($csvGet('product_type'), $csvCombos);

    $pdo->prepare("INSERT INTO products (category_id, name, slug, product_type, sku, price, sale_price, stock, status) VALUES (?, ?, ?, ?, ?, ?, ?, 0, ?)")
        ->execute([$catId, $csvGet('name'), 'runner-shoe-csv-' . $uniq, $csvPtype, $csvSku, 1200.00, 999.00, 'draft']);
    $csvProdId = (int)$pdo->lastInsertId();
    $createdProductIds[] = $csvProdId;

    product_import_sync_variants($pdo, $csvProdId, $csvOpts, [
        'parent_sku'    => $csvSku,
        'price'         => 1200.00,
        'sale_price'    => 999.00,
        'initial_stock' => 0,
        'adjust_stock'  => false,
    ]);

    // 1b. Run exact same product data through Google Sheets sync_stage_rows + sync_approve_staging
    $gridShoe = [
        $headers,
        ['Runner Shoe', $sheetSku, 'Products with option', $catName, '1200.00', '999.00', 'Black, White', '40, 41, 42', 'Standard', 'draft'],
    ];
    $stageRes = sync_stage_rows($gridShoe, 'manual', 1);
    vs_assert('Sheets sync stages SHOE-001 variable product', $stageRes['ok'] && ($stageRes['summary']['stagedCreate'] ?? 0) === 1);

    $stgId = (int)$pdo->query("SELECT id FROM product_sync_staging WHERE sku = " . $pdo->quote($sheetSku) . " AND status = 'pending' ORDER BY id DESC LIMIT 1")->fetchColumn();
    $appRes = sync_approve_staging($stgId, 1);
    vs_assert('Sheets sync approval creates SHOE-001 product + variants', $appRes['ok'] === true, $appRes['message'] ?? '');
    $sheetProdId = (int)($appRes['product_id'] ?? 0);
    $createdProductIds[] = $sheetProdId;

    FileCache::resetDriver();
    $snapCsv   = vs_snapshot_product($pdo, $csvProdId);
    $snapSheet = vs_snapshot_product($pdo, $sheetProdId);

    vs_assert('Parity: both CSV and Sheets produce product_type=variable and 6 combinations',
        ($snapCsv['product']['product_type'] ?? '') === 'variable'
        && ($snapSheet['product']['product_type'] ?? '') === 'variable'
        && count($snapCsv['variants']) === 6
        && count($snapSheet['variants']) === 6
    );
    vs_assert('Parity: options & display_types match identically between CSV and Sheets',
        $snapCsv['options'] === $snapSheet['options']);

    // Compare normalized variant combinations (substituting parent SKU prefix)
    $normalizeSkus = static function (array $vars, string $prefix): array {
        return array_map(static function (array $v) use ($prefix): array {
            $v['sku'] = str_replace($prefix, 'PARENT', (string)$v['sku']);
            return $v;
        }, $vars);
    };
    vs_assert('Parity: generated variant combinations, derived SKUs, prices, and stock=0 match identically',
        $normalizeSkus($snapCsv['variants'], $csvSku) === $normalizeSkus($snapSheet['variants'], $sheetSku));

    // -------------------------------------------------------------------------
    // 2. Repeated synchronization idempotency (no duplicate variants)
    // -------------------------------------------------------------------------
    $repeatRes = sync_stage_rows($gridShoe, 'manual', 1);
    vs_assert('Repeated sync with identical Sheet1 data reports no_change (0 staged)',
        ($repeatRes['summary']['unchanged'] ?? 0) === 1
        && ($repeatRes['summary']['stagedCreate'] ?? 0) === 0
        && ($repeatRes['summary']['stagedUpdate'] ?? 0) === 0
    );
    $varCountAfterRepeat = (int)$pdo->query("SELECT COUNT(*) FROM product_variants WHERE product_id = {$sheetProdId}")->fetchColumn();
    vs_assert('Repeated sync leaves exact 6 variants (no duplicates)', $varCountAfterRepeat === 6);

    // -------------------------------------------------------------------------
    // 3. Simple products, Multiple colors, Multiple sizes, Multiple models
    // -------------------------------------------------------------------------
    $skuSimple0  = 'SIMPLE0-' . $uniq;
    $skuSimple1  = 'SIMPLE1-' . $uniq;
    $skuColors   = 'COLORS-' . $uniq;
    $skuSizes    = 'SIZES-' . $uniq;
    $skuModels   = 'MODELS-' . $uniq;
    array_push($createdSkus, $skuSimple0, $skuSimple1, $skuColors, $skuSizes, $skuModels);

    $gridMatrix = [
        $headers,
        ['Plain Mug',       $skuSimple0, 'simple',               $catName, '350',  '',    '',                   '',         '',                              'draft'],
        ['Brown Wallet',    $skuSimple1, 'Products with option', $catName, '850',  '750', 'Brown',              '',         '',                              'draft'],
        ['Polo Shirt',      $skuColors,  '',                     $catName, '950',  '',    'Red, Blue, Green',   '',         '',                              'draft'],
        ['Denim Jeans',     $skuSizes,   '',                     $catName, '1800', '',    '',                   '30,32,34,36', '',                           'draft'],
        ['MagSafe Case',    $skuModels,  'Products with option', $catName, '650',  '600', 'Black, Navy Blue',   '',         'iPhone 13, iPhone 14, iPhone 15 Pro', 'draft'],
    ];

    $mStage = sync_stage_rows($gridMatrix, 'manual', 1);
    vs_assert('Stages all 5 matrix products', ($mStage['summary']['stagedCreate'] ?? 0) === 5);

    foreach ([$skuSimple0, $skuSimple1, $skuColors, $skuSizes, $skuModels] as $mSku) {
        $idStg = (int)$pdo->query("SELECT id FROM product_sync_staging WHERE sku = " . $pdo->quote($mSku) . " AND status = 'pending' ORDER BY id DESC LIMIT 1")->fetchColumn();
        $r = sync_approve_staging($idStg, 1);
        if (!empty($r['product_id'])) {
            $createdProductIds[] = (int)$r['product_id'];
        }
    }

    $pSimple0 = $pdo->query("SELECT id, product_type FROM products WHERE sku = " . $pdo->quote($skuSimple0))->fetch(PDO::FETCH_ASSOC);
    $pSimple1 = $pdo->query("SELECT id, product_type FROM products WHERE sku = " . $pdo->quote($skuSimple1))->fetch(PDO::FETCH_ASSOC);
    $pColors  = $pdo->query("SELECT id, product_type FROM products WHERE sku = " . $pdo->quote($skuColors))->fetch(PDO::FETCH_ASSOC);
    $pSizes   = $pdo->query("SELECT id, product_type FROM products WHERE sku = " . $pdo->quote($skuSizes))->fetch(PDO::FETCH_ASSOC);
    $pModels  = $pdo->query("SELECT id, product_type FROM products WHERE sku = " . $pdo->quote($skuModels))->fetch(PDO::FETCH_ASSOC);

    vs_assert('Simple product (0 options) stays simple with 0 variants',
        ($pSimple0['product_type'] ?? '') === 'simple'
        && count(variants_get((int)$pSimple0['id'], false)) === 0
    );
    vs_assert('Single-option product (1 color) treated as simple per CSV rule with 0 variants',
        ($pSimple1['product_type'] ?? '') === 'simple'
        && count(variants_get((int)$pSimple1['id'], false)) === 0
    );
    vs_assert('Multiple colors creates variable product with 3 variants',
        ($pColors['product_type'] ?? '') === 'variable'
        && count(variants_get((int)$pColors['id'], false)) === 3
    );
    vs_assert('Multiple sizes creates variable product with 4 variants',
        ($pSizes['product_type'] ?? '') === 'variable'
        && count(variants_get((int)$pSizes['id'], false)) === 4
    );
    vs_assert('Multiple models x colors creates variable product with 6 variants',
        ($pModels['product_type'] ?? '') === 'variable'
        && count(variants_get((int)$pModels['id'], false)) === 6
    );

    // -------------------------------------------------------------------------
    // 4. Existing product with variants: add new option value, preserve live stock,
    //    custom variant price, parent product ID, and historical order data
    // -------------------------------------------------------------------------
    // Set custom stock & price on one existing variant of $sheetProdId and create a historical order item
    $firstVar = $pdo->query("SELECT id, sku, price, stock FROM product_variants WHERE product_id = {$sheetProdId} ORDER BY id ASC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $firstVarId = (int)$firstVar['id'];
    $pdo->prepare("UPDATE product_variants SET stock = 15, price = 1350.00 WHERE id = ?")->execute([$firstVarId]);

    $ordNum = 'ORD-HIST-' . $uniq;
    $pdo->prepare("INSERT INTO orders (order_number, customer_name, customer_email, shipping_address, subtotal, shipping_fee, total, status) VALUES (?, 'Test Buyer', 'buyer@example.com', 'Dhaka', 1350.00, 60.00, 1410.00, 'completed')")
        ->execute([$ordNum]);
    $ordId = (int)$pdo->lastInsertId();
    $createdOrderIds[] = $ordId;
    $pdo->prepare("INSERT INTO order_items (order_id, product_id, product_name, product_sku, unit_price, quantity, line_total) VALUES (?, ?, 'Runner Shoe', ?, 1350.00, 1, 1350.00)")
        ->execute([$ordId, $sheetProdId, $firstVar['sku']]);

    // Now Sheet1 adds a 3rd color "Red" -> 3 * 3 * 1 = 9 combinations (3 new variants)
    $gridAddRed = [
        $headers,
        ['Runner Shoe', $sheetSku, 'Products with option', $catName, '1200.00', '999.00', 'Black, White, Red', '40, 41, 42', 'Standard', 'draft'],
    ];
    $updStage = sync_stage_rows($gridAddRed, 'manual', 1);
    vs_assert('Adding Red to existing variable product stages an update', ($updStage['summary']['stagedUpdate'] ?? 0) === 1);

    $updStgId = (int)$pdo->query("SELECT id FROM product_sync_staging WHERE sku = " . $pdo->quote($sheetSku) . " AND status = 'pending' ORDER BY id DESC LIMIT 1")->fetchColumn();
    $updApp = sync_approve_staging($updStgId, 1);
    vs_assert('Approving variant update succeeds', $updApp['ok'] === true && (int)$updApp['product_id'] === $sheetProdId);

    $afterVarCount = (int)$pdo->query("SELECT COUNT(*) FROM product_variants WHERE product_id = {$sheetProdId}")->fetchColumn();
    $firstVarAfter = $pdo->query("SELECT id, stock, price FROM product_variants WHERE id = {$firstVarId}")->fetch(PDO::FETCH_ASSOC);
    $histOrderItem = $pdo->query("SELECT product_id, product_sku, unit_price FROM order_items WHERE order_id = {$ordId}")->fetch(PDO::FETCH_ASSOC);

    vs_assert('Existing product now has 9 total variants (6 preserved + 3 new)', $afterVarCount === 9);
    vs_assert('Existing variant preserves its ID, live stock=15, and custom price=1350.00',
        (int)($firstVarAfter['id'] ?? 0) === $firstVarId
        && (int)($firstVarAfter['stock'] ?? -1) === 15
        && (float)($firstVarAfter['price'] ?? 0) === 1350.00
    );
    vs_assert('Historical order item remains completely intact',
        (int)($histOrderItem['product_id'] ?? 0) === $sheetProdId
        && (float)($histOrderItem['unit_price'] ?? 0) === 1350.00
    );

    // -------------------------------------------------------------------------
    // 5. Upgrading a previously broken simple product (created as simple) to variable
    // -------------------------------------------------------------------------
    $brokenSku = 'BROKEN-' . $uniq;
    $createdSkus[] = $brokenSku;
    $pdo->prepare("INSERT INTO products (category_id, name, slug, product_type, sku, price, stock, status) VALUES (?, 'Legacy Bug Shoe', ?, 'simple', ?, 1100.00, 7, 'active')")
        ->execute([$catId, 'legacy-bug-shoe-' . $uniq, $brokenSku]);
    $brokenProdId = (int)$pdo->lastInsertId();
    $createdProductIds[] = $brokenProdId;

    $gridFix = [
        $headers,
        ['Legacy Bug Shoe', $brokenSku, 'Products with option', $catName, '1100.00', '', 'Black, White', '40, 41', '', 'active'],
    ];
    $fixStage = sync_stage_rows($gridFix, 'manual', 1);
    vs_assert('Sync detects upgrade from simple -> variable with missing variants', ($fixStage['summary']['stagedUpdate'] ?? 0) === 1);
    $fixStgId = (int)$pdo->query("SELECT id FROM product_sync_staging WHERE sku = " . $pdo->quote($brokenSku) . " AND status = 'pending' ORDER BY id DESC LIMIT 1")->fetchColumn();
    $fixApp = sync_approve_staging($fixStgId, 1);
    vs_assert('Approving upgrade preserves parent ID and creates 4 variants',
        $fixApp['ok'] === true && (int)$fixApp['product_id'] === $brokenProdId);

    $fixedRow = $pdo->query("SELECT id, product_type, stock FROM products WHERE id = {$brokenProdId}")->fetch(PDO::FETCH_ASSOC);
    $fixedVars = variants_get($brokenProdId, false);
    vs_assert('Upgraded product keeps same ID & parent stock=7, product_type=variable, and 4 variants with stock=0',
        (int)$fixedRow['id'] === $brokenProdId
        && $fixedRow['product_type'] === 'variable'
        && (int)$fixedRow['stock'] === 7
        && count($fixedVars) === 4
        && (int)$fixedVars[0]['stock'] === 0
    );
} finally {
    foreach ($createdOrderIds as $oid) {
        $pdo->prepare("DELETE FROM order_items WHERE order_id = ?")->execute([$oid]);
        $pdo->prepare("DELETE FROM orders WHERE id = ?")->execute([$oid]);
    }
    foreach ($createdProductIds as $pid) {
        $pdo->prepare("DELETE FROM product_variant_values WHERE variant_id IN (SELECT id FROM product_variants WHERE product_id = ?)")->execute([$pid]);
        $pdo->prepare("DELETE FROM product_variants WHERE product_id = ?")->execute([$pid]);
        $pdo->prepare("DELETE FROM product_option_values WHERE option_id IN (SELECT id FROM product_options WHERE product_id = ?)")->execute([$pid]);
        $pdo->prepare("DELETE FROM product_options WHERE product_id = ?")->execute([$pid]);
        $pdo->prepare("DELETE FROM products WHERE id = ?")->execute([$pid]);
    }
    if (!empty($createdSkus)) {
        $ph = implode(',', array_fill(0, count($createdSkus), '?'));
        $pdo->prepare("DELETE FROM product_sync_staging WHERE sku IN ($ph)")->execute($createdSkus);
        $pdo->prepare("DELETE FROM product_sync_items WHERE sku IN ($ph)")->execute($createdSkus);
        $pdo->prepare("DELETE FROM product_sync_logs WHERE sku IN ($ph)")->execute($createdSkus);
    }
    if ($catId > 0) {
        $pdo->prepare("DELETE FROM categories WHERE id = ?")->execute([$catId]);
    }
}

echo "==========================================================\n";
echo "Results: {$passed} passed, {$failed} failed\n";
echo "==========================================================\n";

exit($failed > 0 ? 1 : 0);
