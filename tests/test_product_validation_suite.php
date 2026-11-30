<?php
/**
 * Automated Test Suite for Product Validation & Unit Economics.
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/shop_bootstrap.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/analytics.php';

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
echo "Starting Product Validation & Unit Economics Test Suite\n";
echo "==========================================================\n\n";

$pdo = db();
product_validation_ensure_columns();

$suffix     = 'pv_' . bin2hex(random_bytes(4));
$testProdId = 0;
$testOrdId1 = 0;
$testOrdId2 = 0;

try {
    it('product_unit_economics computes RMB->BDT, landed cost, and gross margin accurately', function () {
        $econ = product_unit_economics([
            'cost_rmb'            => 50.00,
            'rmb_exchange_rate'   => 17.00,
            'freight_customs_bdt' => 150.00,
            'price'               => 1500.00,
            'sale_price'          => 1250.00,
        ]);
        assert_true(abs($econ['cost_bdt'] - 850.00) < 0.01, 'Expected cost_bdt 850.00');
        assert_true(abs($econ['landed_cost_bdt'] - 1000.00) < 0.01, 'Expected landed_cost_bdt 1000.00');
        assert_true(abs($econ['selling_price_bdt'] - 1250.00) < 0.01, 'Expected selling_price_bdt 1250.00');
        assert_true(abs($econ['gross_margin_bdt'] - 250.00) < 0.01, 'Expected gross_margin_bdt 250.00');
        assert_true(abs($econ['gross_margin_pct'] - 20.0) < 0.1, 'Expected gross_margin_pct 20.0%');
    });

    it('analytics_query_validation_scorecard aggregates views, ATC, checkout, orders, and cancel/return rate', function () use ($pdo, $suffix, &$testProdId, &$testOrdId1, &$testOrdId2) {
        $tCode = product_generate_testing_code();
        $pdo->prepare(
            "INSERT INTO products (name, slug, sku, testing_code, testing_status, price, sale_price, cost_rmb, rmb_exchange_rate, cost_bdt, freight_customs_bdt, stock, status)
             VALUES (:n, :s, :sku, :tc, 'testing', 1200.00, 1000.00, 30.00, 16.50, 495.00, 105.00, 20, 'active')"
        )->execute([
            ':n'   => 'PV Test ' . $suffix,
            ':s'   => 'pv-test-' . $suffix,
            ':sku' => 'PV-SKU-' . $suffix,
            ':tc'  => $tCode,
        ]);
        $testProdId = (int)$pdo->lastInsertId();

        // Insert 4 views, 2 ATC, 2 checkout_start
        $insEv = $pdo->prepare(
            "INSERT INTO analytics_events (event_type, product_id, visitor_hash, created_at)
             VALUES (:et, :pid, :vh, NOW())"
        );
        for ($i = 0; $i < 4; $i++) {
            $insEv->execute([':et' => 'product_view', ':pid' => $testProdId, ':vh' => 'v_' . $suffix . '_' . $i]);
        }
        for ($i = 0; $i < 2; $i++) {
            $insEv->execute([':et' => 'add_to_cart', ':pid' => $testProdId, ':vh' => 'v_' . $suffix . '_' . $i]);
            $insEv->execute([':et' => 'checkout_start', ':pid' => $testProdId, ':vh' => 'v_' . $suffix . '_' . $i]);
        }

        // Insert 1 completed order and 1 cancelled order
        $insOrd = $pdo->prepare(
            "INSERT INTO orders (order_number, customer_name, customer_email, shipping_address, subtotal, shipping_fee, total, status, created_at)
             VALUES (:onum, 'Test Buyer', 'buyer@example.com', 'Dhaka', 1000.00, 60.00, 1060.00, :st, NOW())"
        );
        $insOrd->execute([':onum' => 'ORD-PV1-' . $suffix, ':st' => 'completed']);
        $testOrdId1 = (int)$pdo->lastInsertId();
        $insOrd->execute([':onum' => 'ORD-PV2-' . $suffix, ':st' => 'cancelled']);
        $testOrdId2 = (int)$pdo->lastInsertId();

        $insOi = $pdo->prepare(
            "INSERT INTO order_items (order_id, product_id, product_name, product_sku, unit_price, quantity, line_total)
             VALUES (:oid, :pid, :pname, :sku, 1000.00, 1, 1000.00)"
        );
        $insOi->execute([':oid' => $testOrdId1, ':pid' => $testProdId, ':pname' => 'PV Test', ':sku' => 'PV-SKU-' . $suffix]);
        $insOi->execute([':oid' => $testOrdId2, ':pid' => $testProdId, ':pname' => 'PV Test', ':sku' => 'PV-SKU-' . $suffix]);

        $today = date('Y-m-d');
        $rows = analytics_query_validation_scorecard($today, $today, ['q' => $tCode]);
        assert_true(count($rows) === 1, 'Expected exactly 1 scorecard row for testing_code');
        $r = $rows[0];
        assert_true((int)$r['views'] === 4, 'Expected 4 views');
        assert_true(abs($r['add_to_cart_rate'] - 50.0) < 0.1, 'Expected 50% ATC rate');
        assert_true(abs($r['checkout_conversion'] - 50.0) < 0.1, 'Expected 50% checkout conversion');
        assert_true((int)$r['actual_orders'] === 1, 'Expected 1 actual order');
        assert_true(abs($r['cancel_return_rate'] - 50.0) < 0.1, 'Expected 50% cancel/return rate');
        assert_true(abs($r['gross_margin_bdt'] - 400.0) < 0.01, 'Expected 400.00 gross margin');
    });
} finally {
    if ($testOrdId1) $pdo->prepare("DELETE FROM orders WHERE id = ?")->execute([$testOrdId1]);
    if ($testOrdId2) $pdo->prepare("DELETE FROM orders WHERE id = ?")->execute([$testOrdId2]);
    if ($testProdId) {
        $pdo->prepare("DELETE FROM analytics_events WHERE product_id = ?")->execute([$testProdId]);
        $pdo->prepare("DELETE FROM products WHERE id = ?")->execute([$testProdId]);
    }
}

echo "\n==========================================================\n";
echo "Results: {$passCount} passed, {$failCount} failed\n";
echo "==========================================================\n";
exit($failCount > 0 ? 1 : 0);
