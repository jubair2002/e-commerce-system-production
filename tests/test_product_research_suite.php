<?php
/**
 * Automated Test Suite for Product Research & Evaluation Module.
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/shop_bootstrap.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/permissions.php';

$passCount = 0;
$failCount = 0;

function it(string $desc, callable $fn): void
{
    global $passCount, $failCount;
    try {
        $fn();
        echo "  [PASS] {$desc}\n";
        $passCount++;
    } catch (Throwable $e) {
        echo "  [FAIL] {$desc}: {$e->getMessage()}\n";
        $failCount++;
    }
}

function assert_true(bool $cond, string $msg): void
{
    if (!$cond) {
        throw new RuntimeException($msg);
    }
}

echo "==========================================================\n";
echo "Starting Product Research Test Suite\n";
echo "==========================================================\n\n";

$pdo = db();
research_ensure_tables();

$suffix    = 'rsc_' . bin2hex(random_bytes(4));
$resId1    = 0;
$resId2    = 0;
$prodId    = 0;

try {
    it('Permissions catalog includes research.view, research.manage, research.delete', function () {
        $keys = all_permission_keys();
        assert_true(in_array('research.view', $keys, true), 'Missing research.view');
        assert_true(in_array('research.manage', $keys, true), 'Missing research.manage');
        assert_true(in_array('research.delete', $keys, true), 'Missing research.delete');
    });

    it('research_calculate_economics computes RMB->BDT, landed cost, 50% markup, and manual override', function () {
        $e1 = research_calculate_economics([
            'original_price_rmb'      => 25,
            'exchange_rate'           => 19,
            'estimated_shipping_cost' => 100,
            'estimated_other_costs'   => 25,
            'target_markup_pct'       => 50,
            'proposed_selling_price'  => null,
        ]);
        assert_true(abs($e1['estimated_product_cost_bdt'] - 475.0) < 0.01, 'Expected product cost 475');
        assert_true(abs($e1['estimated_landed_cost'] - 600.0) < 0.01, 'Expected landed cost 600');
        assert_true(abs($e1['selling_price_bdt'] - 900.0) < 0.01, 'Expected 50% markup selling price 900');
        assert_true(abs($e1['estimated_profit'] - 300.0) < 0.01, 'Expected profit 300');
        assert_true(abs($e1['estimated_margin'] - 33.3) < 0.1, 'Expected margin 33.3%');

        $e2 = research_calculate_economics([
            'original_price_rmb'      => 25,
            'exchange_rate'           => 19,
            'estimated_shipping_cost' => 100,
            'estimated_other_costs'   => 25,
            'target_markup_pct'       => 50,
            'proposed_selling_price'  => 1000,
        ]);
        assert_true(abs($e2['selling_price_bdt'] - 1000.0) < 0.01, 'Expected manual override 1000');
        assert_true(abs($e2['estimated_profit'] - 400.0) < 0.01, 'Expected profit 400');
        assert_true(abs($e2['estimated_margin'] - 40.0) < 0.1, 'Expected margin 40.0%');
    });

    it('Creates research record, changes status with history, and links storefront product without duplicate links', function () use ($pdo, $suffix, &$resId1, &$resId2, &$prodId) {
        $code1 = research_generate_code();
        $code2 = research_generate_code();

        $pdo->prepare(
            "INSERT INTO product_research (research_code, product_name, source_marketplace, original_price_rmb, exchange_rate, status)
             VALUES (?, ?, '1688', 20.00, 19.00, 'research')"
        )->execute([$code1, 'Research Item 1 ' . $suffix]);
        $resId1 = (int)$pdo->lastInsertId();

        $pdo->prepare(
            "INSERT INTO product_research (research_code, product_name, source_marketplace, original_price_rmb, exchange_rate, status)
             VALUES (?, ?, 'Taobao', 30.00, 19.00, 'research')"
        )->execute([$code2, 'Research Item 2 ' . $suffix]);
        $resId2 = (int)$pdo->lastInsertId();

        $stRes = research_change_status($resId1, 'approved', 1, 'Margin looks strong');
        assert_true($stRes['ok'] === true, 'Status transition failed');

        $histCnt = (int)$pdo->query("SELECT COUNT(*) FROM product_research_history WHERE research_id = {$resId1} AND new_status = 'approved'")->fetchColumn();
        assert_true($histCnt === 1, 'Expected 1 history row for approved transition');

        // Create temporary storefront product to test linkage
        $pdo->prepare(
            "INSERT INTO products (name, slug, sku, price, stock, status)
             VALUES (?, ?, ?, 900.00, 5, 'draft')"
        )->execute(['Storefront Linked ' . $suffix, 'sf-linked-' . $suffix, 'SF-SKU-' . $suffix]);
        $prodId = (int)$pdo->lastInsertId();

        $link1 = research_link_product($resId1, $prodId, 1);
        assert_true($link1['ok'] === true, 'Expected link to succeed');

        $linkDup = research_link_product($resId2, $prodId, 1);
        assert_true($linkDup['ok'] === false, 'Expected duplicate product link to be blocked');
    });
} finally {
    if ($resId1) $pdo->prepare("DELETE FROM product_research WHERE id = ?")->execute([$resId1]);
    if ($resId2) $pdo->prepare("DELETE FROM product_research WHERE id = ?")->execute([$resId2]);
    if ($prodId) $pdo->prepare("DELETE FROM products WHERE id = ?")->execute([$prodId]);
}

echo "\n==========================================================\n";
echo "Results: {$passCount} passed, {$failCount} failed\n";
echo "==========================================================\n";
exit($failCount > 0 ? 1 : 0);
