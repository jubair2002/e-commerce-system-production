<?php
/**
 * OrderPlacementService as an API would use it: no browser session, repeated requests.
 * The storefront's side is in test_checkout_suite.php.
 * Run against the full schema: php tests/test_order_placement_suite.php
 */
declare(strict_types=1);
chdir(dirname(__DIR__));
$_SERVER['HTTP_HOST'] = $_SERVER['HTTP_HOST'] ?? 'localhost';
require_once 'includes/shop_bootstrap.php';

use App\Domain\Order\OrderPlacementService;
use App\Domain\Order\OrderRejectedException;

if (APP_ENV === 'production') {
    fwrite(STDERR, "This suite places orders and changes settings. Not for production.\n");
    exit(1);
}

// Started by this suite itself, to place orders from many processes at once
if (($argv[1] ?? '') === '--place') {
    try {
        $placed = (new OrderPlacementService(db()))->placeOnce($argv[2], json_decode($argv[3], true), json_decode($argv[4], true));
        echo json_encode([$placed['order_id'], $placed['replayed']]);
    } catch (OrderRejectedException $e) {
        echo json_encode(['rejected', $e->errors]);
    }
    exit;
}

$pass = 0;
$fail = 0;
function okPl(bool $cond, string $label, $got = null): void
{
    global $pass, $fail;
    $cond ? $pass++ : $fail++;
    echo ($cond ? '[PASS] ' : '[FAIL] ') . $label . "\n";
    if (!$cond && $got !== null) {
        echo '       got: ' . json_encode($got, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
    }
}

preorder_ensure_columns();
$pdo = db();
$service = new OrderPlacementService($pdo);
$tag = 'pltest' . bin2hex(random_bytes(4));
$products = [];
$one = function (string $sql, array $args = []) use ($pdo) {
    $st = $pdo->prepare($sql);
    $st->execute($args);
    return $st->fetchColumn();
};
$product = function (int $stock, float $price = 500, string $status = 'active') use ($pdo, $tag, &$products): int {
    $n = count($products);
    $pdo->prepare("INSERT INTO products (name, slug, product_type, price, stock, low_stock_threshold, status, approval_status) VALUES (?, ?, 'simple', ?, ?, 0, ?, 'approved')")
        ->execute(["Item{$n} {$tag}", "{$tag}-{$n}", $price, $stock, $status]);
    return $products[] = (int)$pdo->lastInsertId();
};
$stock = fn(int $pid): int => (int)$one('SELECT stock FROM products WHERE id = ?', [$pid]);
$orders = fn(int $pid): int => (int)$one('SELECT COUNT(*) FROM order_items WHERE product_id = ?', [$pid]);
$keyKnown = fn(string $key): bool => (bool)$one('SELECT COUNT(*) FROM order_requests WHERE idempotency_key = ?', [$key]);
/** What the call threw: the reasons of a rejection, or the class of anything else. */
$thrown = function (callable $call) {
    try {
        $call();
        return null;
    } catch (OrderRejectedException $e) {
        return $e->errors;
    } catch (Throwable $e) {
        return get_class($e);
    }
};
$start = function (array $calls): array {
    $running = [];
    foreach ($calls as [$key, $quantities, $details]) {
        $process = proc_open([PHP_BINARY, __FILE__, '--place', $key, json_encode($quantities), json_encode($details)], [1 => ['pipe', 'w']], $pipes);
        $running[] = [$process, $pipes[1]];
    }
    return $running;
};
$finish = fn(array $running): array => array_map(function (array $run) {
    $out = json_decode((string)stream_get_contents($run[1]), true);
    proc_close($run[0]);
    return $out;
}, $running);
$together = fn(array $calls): array => $finish($start($calls));

$settings = [
    'require_phone' => 1, 'require_email' => 0, 'cod_enabled' => 1, 'cod_fee' => 10, 'cod_min_order' => 0, 'cod_max_order' => 0,
    'bank_transfer_enabled' => 0, 'marketplace_enabled' => 0, 'order_number_prefix' => 'PLT', 'mail_enabled' => 0, 'mail_host' => '',
    'mail_username' => '', 'mail_admin_notify' => 1, 'mail_admin_recipients' => 'store@example.com', 'site_email' => 'store@example.com',
];
$savedSettings = [];
foreach ($settings as $key => $value) {
    $savedSettings[$key] = $one('SELECT value FROM settings WHERE key_name = ?', [$key]);
    update_setting($key, (string)$value);
}
$pdo->prepare("INSERT INTO shipping_methods (name, cost, cod_allowed, position) VALUES (?, 60, 1, 900)")->execute([$tag]);
$shipping = (int)$pdo->lastInsertId();
$details = [
    'customer_name' => 'Api Test', 'customer_phone' => '01712345678', 'customer_email' => 'api@example.com', 'shipping_address' => 'House 1',
    'shipping_city' => 'Dhaka', 'shipping_method_id' => $shipping, 'payment_method' => 'cod', 'ip_address' => '10.0.0.1',
];

try {
    // ---------------------------------------------------------------- Without a shopper's session
    $a = $product(10);
    $key = "test:{$tag}:a";
    $_SESSION['cart'] = ['1:0' => 7];
    $session = $_SESSION;
    $first = $service->placeOnce($key, ["{$a}:0" => 2], $details);
    $service->announce($first);
    okPl($first['total'] === 1070.0 && !$first['replayed'] && $stock($a) === 8, 'An order from products and quantities alone, priced from the database', $first);
    okPl($_SESSION === $session, 'A shopper\'s session and cart are neither read nor changed');
    $mails = fn(): int => (int)$one("SELECT COUNT(*) FROM email_queue WHERE related_type = 'order' AND related_id = ?", [$first['order_id']]);
    okPl($mails() === 2, 'Announcing it emails the customer and the store', $mails());

    // ---------------------------------------------------------------- Prices cannot be passed in
    okPl($thrown(fn() => $service->placeOnce("test:{$tag}:p1", ["{$a}:0" => 1], $details + ['total' => 1])) === 'InvalidArgumentException', 'A total among the details is refused');
    okPl($thrown(fn() => $service->placeOnce("test:{$tag}:p2", ["{$a}:0" => ['qty' => 1, 'unit_price' => 1]], $details)) === 'InvalidArgumentException', 'A price among the quantities is refused');
    foreach (['1' => 1, "{$a}:0 " => 1, "0{$a}:0" => 1, "{$a}:0" => 0, "{$a}:1" => -1, "{$a}:2" => '1'] as $line => $quantity) {
        $bad[] = $thrown(fn() => $service->placeOnce("test:{$tag}:p3", [$line => $quantity], $details));
    }
    okPl(array_unique($bad) === ['InvalidArgumentException'], 'So are malformed lines and quantities', $bad);

    // ---------------------------------------------------------------- Repeated requests
    $pdo->prepare('UPDATE products SET price = 9999, stock = 0 WHERE id = ?')->execute([$a]);
    $again = $service->placeOnce($key, ["{$a}:0" => 2], ['ip_address' => '10.0.0.2'] + $details);
    $service->announce($again);
    okPl($again === array_replace($first, ['replayed' => true]), 'A repeat returns the first order, even after price and stock changed', $again);
    okPl($orders($a) === 1 && $stock($a) === 0 && $mails() === 2, 'and orders, stock and emails stay as they were');
    okPl($thrown(fn() => $service->placeOnce($key, ["{$a}:0" => 3], $details)) === ['This request key was already used for a different order.'], 'The same key with another quantity is refused');
    okPl($thrown(fn() => $service->placeOnce($key, ["{$a}:0" => 2], ['shipping_address' => 'House 2'] + $details)) === ['This request key was already used for a different order.'], 'or with another address');
    $b = $product(10);
    $lower = $service->placeOnce("test:{$tag}:case", ["{$b}:0" => 1], $details);
    $upper = $service->placeOnce("test:{$tag}:CASE", ["{$b}:0" => 1], $details);
    okPl($lower['order_id'] !== $upper['order_id'] && $stock($b) === 8, 'Another key is another order, and keys are case-sensitive');
    okPl($thrown(fn() => $service->placeOnce('short', ["{$b}:0" => 1], $details)) === 'InvalidArgumentException' && $thrown(fn() => $service->placeOnce("test:{$tag} x", ["{$b}:0" => 1], $details)) === 'InvalidArgumentException', 'Keys that are too short or hold spaces are refused');
    $pdo->prepare('DELETE FROM orders WHERE id = ?')->execute([$lower['order_id']]);
    okPl($thrown(fn() => $service->placeOnce("test:{$tag}:case", ["{$b}:0" => 1], $details)) === ['The order placed with this request key no longer exists.'] && $stock($b) === 8, 'A late repeat does not bring back a deleted order');

    // ---------------------------------------------------------------- Rejected whole, never in part
    $c = $product(2);
    $hidden = $product(5, 500, 'inactive');
    $key = "test:{$tag}:c";
    $why = $thrown(fn() => $service->placeOnce($key, ["{$b}:0" => 1, "{$c}:0" => 3], $details));
    okPl($why === ["Only 2 units of \"Item2 {$tag}\" are available. Cart quantity updated."] && $stock($b) === 8 && $stock($c) === 2, 'Too little stock for one line rejects the whole order', $why);
    okPl($thrown(fn() => $service->placeOnce($key, ["{$b}:0" => 1, "{$hidden}:0" => 1], $details)) !== null && $stock($b) === 8, 'So does a product that is not for sale');
    $pdo->prepare('UPDATE products SET stock = 3 WHERE id = ?')->execute([$c]);
    okPl(!$service->placeOnce($key, ["{$b}:0" => 1, "{$c}:0" => 3], $details)['replayed'] && $stock($c) === 0, 'After a rejection the same key can be tried again');
    $why = $thrown(fn() => $service->placeOnce("test:{$tag}:v", ["{$b}:0" => 1], ['customer_name' => ' ', 'payment_method' => 'bank_transfer'] + $details));
    okPl($why === ['Full name is required.', 'Please choose a valid and enabled payment method.'], 'The checkout rules apply here too', $why);
    $key = "test:{$tag}:long";
    okPl($thrown(fn() => $service->placeOnce($key, ["{$b}:0" => 1], ['customer_name' => str_repeat('x', 200)] + $details)) === 'PDOException' && !$keyKnown($key) && $stock($b) === 7 && !$pdo->inTransaction(), 'A database fault leaves no order, no used key and no open transaction');
    okPl((int)$one('SELECT IS_FREE_LOCK(?)', ['jp_order:' . sha1($key)]) === 1, 'and no lock');

    // place() checks for itself, also when the caller forgot validate()
    okPl($thrown(fn() => $service->place(cart_price_items(["{$b}:0" => 1]), ['shipping_city' => ''] + $details)) === ['City / District is required.'], 'place() cannot skip the checks');
    okPl($thrown(fn() => $service->place(cart_price_items(["{$b}:0" => 99]), $details)) !== null && $stock($b) === 7, 'place() refuses a cart that was cut down');
    okPl($thrown(fn() => $service->place(cart_price_items([]), $details)) === ['Your cart is empty.'], 'place() refuses an empty cart');

    // ---------------------------------------------------------------- At the same moment
    $d = $product(50);
    $results = $together(array_fill(0, 10, ["test:{$tag}:same", ["{$d}:0" => 1], $details]));
    okPl($orders($d) === 1 && $stock($d) === 49 && count(array_unique(array_column($results, 0))) === 1 && count(array_filter(array_column($results, 1))) === 9, 'Ten copies of one request at once: one order, and all ten learn its number', $results);
    $e = $product(3);
    $results = $together(array_map(fn(int $i): array => ["test:{$tag}:many{$i}", ["{$e}:0" => 1], $details], range(1, 10)));
    $rejected = count(array_keys(array_column($results, 0), 'rejected', true));
    okPl($orders($e) === 3 && $stock($e) === 0 && $rejected === 7, 'Ten requests for three units: three orders, seven rejections', $results);
    $f = $product(50);
    $results = $together(array_map(fn(int $i): array => ["test:{$tag}:crowd{$i}", ["{$f}:0" => 1], $details], range(1, 10)));
    okPl($orders($f) === 10 && $stock($f) === 40, 'Ten requests and enough for all: ten orders', $results);

    // Carts that share products, options and a coupon, listed in different orders
    $g = $product(50);
    $shirt = $product(0);
    $pdo->prepare("UPDATE products SET product_type = 'variable' WHERE id = ?")->execute([$shirt]);
    foreach (['S', 'M'] as $size) {
        $pdo->prepare('INSERT INTO product_variants (product_id, option_hash, sku, stock) VALUES (?, ?, ?, 50)')->execute([$shirt, md5($tag . $size), "{$size}-{$tag}"]);
        $sizes[] = (int)$pdo->lastInsertId();
    }
    $pdo->prepare("INSERT INTO coupons (code, type, value) VALUES (?, 'fixed', 10)")->execute([strtoupper($tag)]);
    $carts = [
        ["{$f}:0" => 1, "{$shirt}:{$sizes[1]}" => 1],
        ["{$shirt}:{$sizes[0]}" => 1, "{$shirt}:{$sizes[1]}" => 1, "{$g}:0" => 1],
        ["{$g}:0" => 1, "{$f}:0" => 1],
        ["{$shirt}:{$sizes[0]}" => 1, "{$f}:0" => 1],
    ];
    $results = $together(array_map(fn(int $i): array => ["test:{$tag}:mixed{$i}", $carts[$i % 4], ['coupon_code' => strtoupper($tag)] + $details], range(0, 11)));
    $left = [$stock($f), $stock($g), (int)$one('SELECT stock FROM product_variants WHERE id = ?', [$sizes[0]]), (int)$one('SELECT stock FROM product_variants WHERE id = ?', [$sizes[1]])];
    $uses = (int)$one('SELECT used_count FROM coupons WHERE code = ?', [strtoupper($tag)]);
    okPl($left === [31, 44, 44, 44] && $uses === 12, 'Twelve overlapping carts at once: twelve orders', [$left, $uses, $results]);

    // This process changes $h and then $g, while an order has locked $g and waits for this
    // process: a deadlock. The database undoes the one that wrote less, which is the order.
    $h = $product(5);
    $probe = new PDO('mysql:host=' . DB_HOST . ';port=' . DB_PORT . ';dbname=' . DB_NAME, DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $cross = function (string $name, array $quantities, string $alsoLock = '') use ($pdo, $probe, $start, $finish, $tag, $details, $g, $h): array {
        $pdo->beginTransaction();
        for ($i = 0; $i < 20; $i++) {
            $pdo->exec("UPDATE products SET sold_count = sold_count + 1 WHERE id = {$h}");
        }
        if ($alsoLock !== '') {
            $pdo->query($alsoLock)->fetchAll();
        }
        $running = $start([["test:{$tag}:{$name}", $quantities, $details]]);
        $locked = false;
        for ($i = 0; $i < 200 && !$locked; $i++) {
            usleep(50000);
            $probe->beginTransaction();
            $locked = !$probe->query("SELECT id FROM products WHERE id = {$g} FOR UPDATE SKIP LOCKED")->fetchColumn();
            $probe->rollBack();
        }
        try {
            $pdo->exec("UPDATE products SET sold_count = sold_count + 1 WHERE id = {$g}");
            $pdo->commit();
        } catch (PDOException $e) {
            $locked = $e->getMessage();
            $pdo->inTransaction() && $pdo->rollBack();
        }
        return [$locked, $finish($running)[0]];
    };
    $result = $cross('crossed', ["{$g}:0" => 1, "{$h}:0" => 1]);
    okPl($result[0] === true && $orders($h) === 1 && $stock($h) === 4 && $stock($g) === 43, 'An order undone by the database while it locks the stock is placed after all', $result);
    // Cancelling an order holds back new ones in this way
    $result = $cross('held', ["{$g}:0" => 1], 'SELECT id FROM orders WHERE id > ' . (int)$one('SELECT MAX(id) FROM orders') . ' FOR UPDATE');
    okPl($result[0] === true && $orders($g) === 8 && $stock($g) === 42, 'So is one undone while it is being saved', $result);
} finally {
    $in = implode(',', $products ?: [0]);
    $ids = $pdo->query("SELECT id FROM orders WHERE order_number LIKE 'PLT-%'")->fetchAll(PDO::FETCH_COLUMN);
    $orderIds = implode(',', $ids ?: [0]);
    $pdo->exec("DELETE FROM email_queue WHERE (related_type = 'order' AND related_id IN ({$orderIds})) OR (related_type = 'product' AND related_id IN ({$in}))");
    $pdo->exec("DELETE FROM analytics_events WHERE order_id IN ({$orderIds})");
    $pdo->exec("DELETE FROM inventory_movements WHERE product_id IN ({$in})");
    $pdo->prepare('DELETE FROM order_requests WHERE idempotency_key LIKE ?')->execute(["test:{$tag}:%"]);
    $pdo->exec("DELETE FROM orders WHERE id IN ({$orderIds})");
    $pdo->exec("DELETE FROM products WHERE id IN ({$in})");
    $pdo->prepare('DELETE FROM coupons WHERE code = ?')->execute([strtoupper($tag)]);
    $pdo->prepare('DELETE FROM shipping_methods WHERE id = ?')->execute([$shipping]);
    foreach ($savedSettings as $key => $value) {
        update_setting($key, (string)$value);
        if ($value === false) {
            $pdo->prepare('DELETE FROM settings WHERE key_name = ?')->execute([$key]);
        }
    }
    FileCache::delete('settings:all');
}

echo "\nOrder placement: {$pass} passed, {$fail} failed\n";
exit($fail > 0 ? 1 : 0);
