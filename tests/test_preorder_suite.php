<?php
/**
 * Pre-orders, back orders and order status changes.
 * Run against the full schema: php tests/test_preorder_suite.php
 */
declare(strict_types=1);
chdir(dirname(__DIR__));
$_SERVER['HTTP_HOST'] = $_SERVER['HTTP_HOST'] ?? 'localhost';
require_once 'includes/shop_bootstrap.php';

$pass = 0;
$fail = 0;
function okPre(bool $cond, string $label): void
{
    global $pass, $fail;
    $cond ? $pass++ : $fail++;
    echo ($cond ? '[PASS] ' : '[FAIL] ') . $label . "\n";
}

preorder_ensure_columns();
$pdo = db();
$tag = 'pretest-' . bin2hex(random_bytes(4));
$products = [];
$orders = [];

$makeProduct = function (int $stock, int $preorder, int $backorder, int $track) use ($pdo, $tag, &$products): int {
    $n = count($products);
    $pdo->prepare(
        "INSERT INTO products (name, slug, product_type, price, stock, status, approval_status, is_preorder, allow_backorder, track_inventory)
         VALUES (?, ?, 'simple', 100, ?, 'active', 'approved', ?, ?, ?)"
    )->execute(["Pretest {$n}", "{$tag}-{$n}", $stock, $preorder, $backorder, $track]);
    return $products[] = (int)$pdo->lastInsertId();
};
$makeOrder = function (int $pid, int $qty, int $isPreorder) use ($pdo, $tag, &$orders): int {
    $pdo->prepare(
        "INSERT INTO orders (order_number, customer_name, customer_email, customer_phone, shipping_address, shipping_city, subtotal, total, payment_method, payment_status, status, is_preorder, preorder_stage)
         VALUES (?, 'Pretest', '', '', 'x', 'x', ?, ?, 'cod', 'unpaid', 'pending', ?, ?)"
    )->execute([$tag . '-' . count($orders), 100 * $qty, 100 * $qty, $isPreorder, $isPreorder ? 'awaiting_advance' : null]);
    $oid = $orders[] = (int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO order_items (order_id, product_id, product_name, unit_price, quantity, line_total) VALUES (?, ?, 'Pretest', 100, ?, ?)")
        ->execute([$oid, $pid, $qty, 100 * $qty]);
    stock_adjust($pid, null, -$qty, 'order', $oid, 'test');
    $pdo->prepare('UPDATE products SET sold_count = sold_count + ? WHERE id = ?')->execute([$qty, $pid]);
    return $oid;
};
$one = function (string $sql, array $args) use ($pdo) {
    $st = $pdo->prepare($sql);
    $st->execute($args);
    return $st->fetchColumn();
};
$stock = fn(int $pid): int => (int)$one('SELECT stock FROM products WHERE id = ?', [$pid]);
$order = function (int $oid) use ($pdo): array {
    $st = $pdo->prepare('SELECT * FROM orders WHERE id = ?');
    $st->execute([$oid]);
    return $st->fetch(PDO::FETCH_ASSOC);
};

try {
    // How much may be ordered, and what shoppers are told
    $pre0 = $makeProduct(0, 1, 0, 1);
    $pre1 = $makeProduct(1, 1, 0, 1);
    $back = $makeProduct(2, 0, 1, 1);
    $free = $makeProduct(0, 0, 0, 0);
    $norm = $makeProduct(3, 0, 0, 1);
    $none = $makeProduct(0, 0, 0, 1);
    okPre(min(array_map('product_available_qty', [$pre0, $pre1, $back, $free])) >= 999, 'Pre-order, back order and untracked products have no stock limit');
    okPre(product_available_qty($norm) === 3 && product_available_qty($none) === 0, 'Normal products are still limited by stock');
    $states = array_map(fn($p) => product_sale_state(product_get($p), $stock($p)), [$pre0, $pre1, $back, $free, $norm, $none]);
    okPre($states === ['preorder', 'preorder', 'in_stock', 'in_stock', 'in_stock', 'sold_out'], 'Labels: ' . implode(', ', $states));
    okPre(product_sale_state(product_get($back), 0) === 'backorder', 'Back order label once stock runs out');
    $cards = [['id' => $pre0, 'image' => null, 'stock' => 0]];
    products_attach_card_data($cards);
    okPre(($cards[0]['is_preorder'] ?? 0) === 1, 'Product cards know about pre-orders without selecting the column');

    // Cancelling gives back exactly what the order took
    foreach ([[$pre0, 1, 0, 0], [$pre1, 1, 0, 1], [$back, 0, -3, 2]] as $i => [$pid, $isPre, $during, $after]) {
        $oid = $makeOrder($pid, 5, $isPre);
        $held = $stock($pid);
        $error = order_change_status($oid, 'cancelled');
        $again = order_change_status($oid, 'cancelled');
        okPre($held === $during && $error === null && $again !== null && $stock($pid) === $after, ['Pre-order with none in stock', 'Pre-order with one in stock', 'Back order'][$i] . ": cancelling returns stock to {$after}, once");
    }
    okPre((int)$one('SELECT sold_count FROM products WHERE id = ?', [$pre0]) === 0, 'Cancelled orders no longer count as sold');
    okPre(stock_adjust($norm, null, -4, 'order') === false && $stock($norm) === 3, 'A normal product cannot be oversold');

    // Status rules
    $n = $makeOrder($norm, 1, 0);
    okPre(order_change_status($n, 'shipped') !== null && $order($n)['status'] === 'pending', 'A normal order cannot skip steps');
    $p = $makeOrder($pre0, 2, 1);
    okPre(order_change_status($p, 'shipped') === null && $order($p)['preorder_stage'] === 'shipped', 'A pre-order can go straight to shipped and its stage follows');
    okPre(order_change_status($p, 'cancelled', '', null, 'pending') !== null, 'A customer cannot cancel once it has moved on');

    // Money left to collect
    $pdo->prepare("UPDATE orders SET advance_paid = 50, payment_status = 'partial' WHERE id = ?")->execute([$p]);
    okPre(order_amount_due($order($p)) === 150.0, 'The advance is taken off the amount to collect');
    order_change_status($p, 'completed');
    okPre(order_amount_due($order($p)) === 0.0 && $order($p)['payment_status'] === 'paid', 'Nothing is due once completed');

    // Changing the product later must not rewrite its past orders
    $pdo->prepare('UPDATE products SET is_preorder = 1 WHERE id = ?')->execute([$norm]);
    $pdo->prepare('UPDATE products SET is_preorder = 0 WHERE id = ?')->execute([$pre0]);
    okPre(!preorder_is_order_preorder($order($n)) && preorder_is_order_preorder($order($p)), 'An order keeps its type when the product changes');

    // Advance: half of the pre-order items, after the coupon, in whole taka
    $line = fn(float $total, int $isPre): array => ['line_total' => $total, 'product' => ['is_preorder' => $isPre]];
    okPre(preorder_advance([$line(1000, 1), $line(400, 0)], 1400, 0) === 500.0, 'The advance is 50% of the pre-order items only');
    okPre(preorder_advance([$line(999, 1)], 999, 99.9) === 450.0, 'A coupon lowers the advance, rounded up to a whole taka');
    okPre(preorder_advance([$line(400, 0)], 400, 0) === 0.0, 'No advance without a pre-order item');
    $a = ['status' => 'pending', 'preorder_stage' => 'awaiting_advance', 'payment_status' => 'unpaid', 'total' => 1060, 'advance_required' => 500, 'advance_paid' => 0];
    okPre(order_advance_due($a) === 500.0 && order_advance_due(['advance_paid' => 200] + $a) === 300.0 && order_advance_due(['advance_paid' => 500] + $a) === 0.0
        && order_advance_due(['preorder_stage' => 'advance_confirmed'] + $a) === 0.0 && order_advance_due(['payment_status' => 'paid'] + $a) === 0.0, 'The advance is asked for until it is in');

    // New stock goes to waiting pre-orders: advance first, then the oldest
    $wait = $makeProduct(0, 1, 0, 1);
    $taken = fn(int $oid): int => (int)$one("SELECT COALESCE(-SUM(change_qty), 0) FROM inventory_movements WHERE order_id = ? AND reason = 'order'", [$oid]);
    [$gone, $old, $paid, $new] = [$makeOrder($wait, 1, 1), $makeOrder($wait, 3, 1), $makeOrder($wait, 2, 1), $makeOrder($wait, 2, 1)];
    order_change_status($gone, 'shipped');
    $pdo->prepare("UPDATE orders SET advance_paid = 100, payment_status = 'partial' WHERE id = ?")->execute([$paid]);
    $pdo->prepare('UPDATE products SET is_preorder = 0 WHERE id = ?')->execute([$wait]);
    stock_adjust($wait, null, 4, 'restock');
    okPre([$taken($gone), $taken($old), $taken($paid), $taken($new), $stock($wait)] === [0, 2, 2, 0, 0], 'New stock is reserved: advance first, then the oldest, none for sale yet');
    order_change_status($old, 'cancelled');
    okPre([$taken($new), $stock($wait)] === [2, 0], 'Units of a cancelled pre-order go to the next one waiting');
    stock_adjust($wait, null, 5, 'manual_adjust');
    okPre([$taken($paid), $taken($new), $stock($wait)] === [2, 2, 5], 'Once nobody waits, new stock is for sale');
    stock_restore_for_order($new); // an admin deletes the order
    okPre($stock($wait) === 7, 'A deleted pre-order releases its units and does not take them again');

    // Pre-orders from before the real amount was written down
    $was = $makeProduct(1, 1, 0, 1);
    $pdo->prepare("INSERT INTO inventory_movements (product_id, change_qty, stock_after, reason) VALUES (?, 1, 1, 'restock')")->execute([$was]);
    $before = $makeOrder($was, 3, 1);
    $pdo->prepare('UPDATE inventory_movements SET change_qty = -3 WHERE order_id = ?')->execute([$before]);
    preorder_correct_old_ledger($pdo);
    preorder_correct_old_ledger($pdo);
    stock_adjust($was, null, 5, 'restock');
    okPre($taken($before) === 3 && $stock($was) === 3, 'An older pre-order waits for the units it did not get');
} finally {
    foreach ($orders as $oid) {
        $pdo->prepare("DELETE FROM email_queue WHERE related_type = 'order' AND related_id = ?")->execute([$oid]);
        $pdo->prepare('DELETE FROM orders WHERE id = ?')->execute([$oid]);
    }
    foreach ($products as $pid) {
        $pdo->prepare("DELETE FROM email_queue WHERE related_type = 'product' AND related_id = ?")->execute([$pid]);
        $pdo->prepare('DELETE FROM inventory_movements WHERE product_id = ?')->execute([$pid]);
        $pdo->prepare('DELETE FROM products WHERE id = ?')->execute([$pid]);
    }
}

echo "\nPre-order tests: {$pass} passed, {$fail} failed\n";
exit($fail > 0 ? 1 : 0);
