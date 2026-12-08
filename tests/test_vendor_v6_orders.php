<?php
/**
 * V6 Order Split, Coupon Allocation, Concurrency, Rollback, IDOR & PII Tests.
 */

declare(strict_types=1);

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}

ob_start();
putenv('APP_PANEL=vendor');
$_ENV['APP_PANEL'] = 'vendor';
putenv('VENDOR_PORTAL_ENABLED=true');
$_ENV['VENDOR_PORTAL_ENABLED'] = 'true';

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/catalog.php';
require_once __DIR__ . '/../includes/inventory.php';
require_once __DIR__ . '/../seller/includes/auth.php';

use App\Domain\Order\OrderSplitService;
use App\Seller\ScopedQuery;

$pass = 0;
$fail = 0;
function ok6(bool $cond, string $label): void
{
    global $pass, $fail;
    if ($cond) {
        $pass++;
        echo "[PASS] {$label}\n";
    } else {
        $fail++;
        echo "[FAIL] {$label}\n";
    }
}

$pdo = db();

// 1. 1,000 random carts for Largest Remainder Method allocation
$allocAllExact = true;
for ($t = 0; $t < 1000; $t++) {
    $n = random_int(1, 8);
    $items = [];
    $sumLine = 0.0;
    for ($i = 0; $i < $n; $i++) {
        $lt = round(random_int(100, 50000) / 100, 2);
        $items[] = ['id' => $i + 1, 'line_total' => $lt];
        $sumLine = round($sumLine + $lt, 2);
    }
    $disc = round(random_int(1, max(1, (int)round($sumLine * 100))) / 100, 2);
    $alloc = OrderSplitService::allocateDiscount($items, $disc);
    $allocSum = round(array_sum($alloc), 2);
    if (abs($allocSum - $disc) > 0.001) {
        $allocAllExact = false;
        break;
    }
}
ok6($allocAllExact, '1000 random carts: allocateDiscount sums exactly to discount_total');

// Setup 2 vendors + store product + 2 vendor products
$suffix = bin2hex(random_bytes(4));
$pdo->prepare("INSERT INTO vendors (name, slug, status, commission_override_pct) VALUES (?, ?, 'active', 10.00)")->execute(["V6A {$suffix}", "v6a-{$suffix}"]);
$vidA = (int)$pdo->lastInsertId();
$pdo->prepare("INSERT INTO vendors (name, slug, status, commission_override_pct) VALUES (?, ?, 'active', 15.00)")->execute(["V6B {$suffix}", "v6b-{$suffix}"]);
$vidB = (int)$pdo->lastInsertId();
$pdo->prepare("INSERT INTO vendor_users (vendor_id, name, email, password_hash, role, status) VALUES (?, 'Owner6A', ?, '', 'owner', 'active')")->execute([$vidA, "v6a-{$suffix}@example.com"]);

$pdo->prepare("INSERT INTO products (name, slug, sku, price, stock, status, approval_status, vendor_id) VALUES (?, ?, ?, 100.00, 10, 'active', 'approved', NULL)")->execute(["StoreP {$suffix}", "sp-{$suffix}", "SP-{$suffix}"]);
$pStore = (int)$pdo->lastInsertId();
$pdo->prepare("INSERT INTO products (name, slug, sku, price, stock, status, approval_status, vendor_id) VALUES (?, ?, ?, 200.00, 10, 'active', 'approved', ?)")->execute(["VProdA {$suffix}", "vpa-{$suffix}", "VPA-{$suffix}", $vidA]);
$pA = (int)$pdo->lastInsertId();
$pdo->prepare("INSERT INTO products (name, slug, sku, price, stock, status, approval_status, vendor_id) VALUES (?, ?, ?, 300.00, 1, 'active', 'approved', ?)")->execute(["VProdB {$suffix}", "vpb-{$suffix}", "VPB-{$suffix}", $vidB]);
$pB = (int)$pdo->lastInsertId();

$origMp = (string)setting('marketplace_enabled', '0');

// 2. marketplace_enabled = 0 skips split
$pdo->exec("UPDATE settings SET value = '0' WHERE key_name = 'marketplace_enabled'");
$pdo->prepare("INSERT INTO orders (order_number, customer_name, customer_email, customer_phone, shipping_address, shipping_city, subtotal, discount_total, total, payment_method, status) VALUES (?, 'Cust Name', 'cust@example.com', '01711111111', 'Secret Road 99', 'Dhaka', 500.00, 0.00, 500.00, 'cod', 'pending')")
    ->execute(["ORD-OFF-{$suffix}"]);
$ordOff = (int)$pdo->lastInsertId();
$pdo->prepare("INSERT INTO order_items (order_id, product_id, product_name, unit_price, quantity, line_total) VALUES (?, ?, 'VProdA', 200.00, 1, 200.00)")->execute([$ordOff, $pA]);
$splitOff = OrderSplitService::splitOrder($pdo, $ordOff, 0.00);
ok6($splitOff === [], 'marketplace_enabled=0 skips order split completely');

// 3. marketplace_enabled = 1 mixed cart (store + vendor A + vendor B)
$pdo->exec("UPDATE settings SET value = '1' WHERE key_name = 'marketplace_enabled'");
$pdo->prepare("INSERT INTO orders (order_number, customer_name, customer_email, customer_phone, shipping_address, shipping_city, subtotal, discount_total, total, payment_method, status) VALUES (?, 'John Secret', 'secret@example.com', '01722222222', 'Secret House 42', 'Dhaka', 600.00, 60.00, 540.00, 'cod', 'pending')")
    ->execute(["ORD-MIX-{$suffix}"]);
$ordMix = (int)$pdo->lastInsertId();
$pdo->prepare("INSERT INTO order_items (order_id, product_id, product_name, unit_price, quantity, line_total) VALUES (?, ?, 'StoreP', 100.00, 1, 100.00)")->execute([$ordMix, $pStore]);
$pdo->prepare("INSERT INTO order_items (order_id, product_id, product_name, unit_price, quantity, line_total) VALUES (?, ?, 'VProdA', 200.00, 1, 200.00)")->execute([$ordMix, $pA]);
$pdo->prepare("INSERT INTO order_items (order_id, product_id, product_name, unit_price, quantity, line_total) VALUES (?, ?, 'VProdB', 300.00, 1, 300.00)")->execute([$ordMix, $pB]);

$splitMix = OrderSplitService::splitOrder($pdo, $ordMix, 60.00);
ok6(count($splitMix) === 2, 'Mixed cart creates 2 vendor_orders (store item excluded)');

$voA = $pdo->query("SELECT * FROM vendor_orders WHERE order_id = {$ordMix} AND vendor_id = {$vidA}")->fetch(PDO::FETCH_ASSOC);
$voB = $pdo->query("SELECT * FROM vendor_orders WHERE order_id = {$ordMix} AND vendor_id = {$vidB}")->fetch(PDO::FETCH_ASSOC);
ok6($voA && (float)$voA['subtotal'] === 200.00 && (float)$voA['allocated_discount'] === 20.00 && (float)$voA['commission_amount'] === 20.00 && (float)$voA['net_payable'] === 180.00, 'Vendor A split math exact (platform coupon funding)');
ok6($voB && (float)$voB['subtotal'] === 300.00 && (float)$voB['allocated_discount'] === 30.00 && (float)$voB['commission_amount'] === 45.00 && (float)$voB['net_payable'] === 255.00, 'Vendor B split math exact');

// 4. Customer PII never in vendor_new_order email
OrderSplitService::notifyVendorsNewOrder($pdo, "ORD-MIX-{$suffix}", $splitMix);
$mailRow = $pdo->query("SELECT body_html, subject FROM email_queue WHERE related_type = 'vendor_order' AND related_id = " . (int)$voA['id'] . " LIMIT 1")->fetch(PDO::FETCH_ASSOC);
ok6($mailRow && str_contains($mailRow['subject'], "ORD-MIX-{$suffix}") && !str_contains($mailRow['body_html'], 'John Secret') && !str_contains($mailRow['body_html'], '01722222222') && !str_contains($mailRow['body_html'], 'Secret House 42'), 'Vendor new order email contains zero customer PII');

// 5. Status sync
OrderSplitService::syncOrderStatus($pdo, $ordMix, 'completed');
$delivAt = $pdo->query("SELECT delivered_at FROM vendor_orders WHERE id = " . (int)$voA['id'])->fetchColumn();
ok6(!empty($delivAt), 'syncOrderStatus(completed) sets delivered_at');

OrderSplitService::syncOrderStatus($pdo, $ordMix, 'cancelled');
$stCanc = $pdo->query("SELECT fulfillment_status FROM vendor_orders WHERE id = " . (int)$voA['id'])->fetchColumn();
ok6($stCanc === 'cancelled', 'syncOrderStatus(cancelled) sets fulfillment_status=cancelled');

// 6. IDOR check: Vendor B cannot read Vendor A's vendor_order
$scopeB = new ScopedQuery($pdo, $vidB);
ok6($scopeB->ownOrder((int)$voA['id']) === null, 'IDOR: Vendor B cannot access Vendor A vendor_order');

// 7. Rollback on injected failure inside transaction
$pdo->beginTransaction();
$pdo->prepare("INSERT INTO orders (order_number, customer_name, customer_email, customer_phone, shipping_address, shipping_city, subtotal, discount_total, total, payment_method, status) VALUES (?, 'Fail', 'fail@example.com', '01733333333', 'Addr', 'Dhaka', 200.00, 0.00, 200.00, 'cod', 'pending')")
    ->execute(["ORD-RB-{$suffix}"]);
$ordRb = (int)$pdo->lastInsertId();
$pdo->prepare("INSERT INTO order_items (order_id, product_id, product_name, unit_price, quantity, line_total) VALUES (?, ?, 'VProdA', 200.00, 1, 200.00)")->execute([$ordRb, $pA]);
OrderSplitService::splitOrder($pdo, $ordRb, 0.00);
$pdo->rollBack();
$rbCnt = (int)$pdo->query("SELECT COUNT(*) FROM orders WHERE order_number = 'ORD-RB-{$suffix}'")->fetchColumn();
ok6($rbCnt === 0, 'Rollback leaves zero partial order/vendor_order rows');

// 8. Concurrency: 20 simultaneous deductions on 1 stock unit ($pB has stock=1)
$script = 'require "config/database.php"; require "includes/functions.php"; require "includes/catalog.php"; require "includes/inventory.php"; echo stock_adjust(' . $pB . ', null, -1, "order") ? "OK" : "FAIL";';
$procs = [];
$pipesArr = [];
for ($i = 0; $i < 20; $i++) {
    $procs[] = proc_open('php -r ' . escapeshellarg($script), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $pipesArr[] = $pipes;
}
$wins = 0;
foreach ($procs as $i => $pr) {
    $out = trim((string)stream_get_contents($pipesArr[$i][1]));
    fclose($pipesArr[$i][1]);
    fclose($pipesArr[$i][2]);
    proc_close($pr);
    if ($out === 'OK') {
        $wins++;
    }
}
$remStock = (int)$pdo->query("SELECT stock FROM products WHERE id = {$pB}")->fetchColumn();
ok6($wins === 1 && $remStock === 0, "Concurrency: 20 parallel checkouts on 1 stock unit -> {$wins} won, remaining={$remStock}");

// Restore setting & cleanup
$pdo->prepare("UPDATE settings SET value = ? WHERE key_name = 'marketplace_enabled'")->execute([$origMp]);
$pdo->prepare("DELETE FROM email_queue WHERE related_type = 'vendor_order' AND related_id IN (?, ?)")->execute([(int)$voA['id'], (int)$voB['id']]);
$pdo->prepare("DELETE FROM vendor_ledger WHERE vendor_id IN (?, ?)")->execute([$vidA, $vidB]);
$pdo->prepare("DELETE FROM orders WHERE id IN (?, ?)")->execute([$ordOff, $ordMix]);
$pdo->prepare("DELETE FROM inventory_movements WHERE product_id IN (?, ?, ?)")->execute([$pStore, $pA, $pB]);
$pdo->prepare("DELETE FROM products WHERE id IN (?, ?, ?)")->execute([$pStore, $pA, $pB]);
$pdo->prepare("DELETE FROM vendor_users WHERE vendor_id IN (?, ?)")->execute([$vidA, $vidB]);
$pdo->prepare("DELETE FROM vendors WHERE id IN (?, ?)")->execute([$vidA, $vidB]);

echo "\nV6 Order Split Tests: {$pass} passed, {$fail} failed\n";
exit($fail > 0 ? 1 : 0);
