<?php
/**
 * Checkout behaviour, driven over HTTP like a shopper's browser.
 * Run against the full schema: php tests/test_checkout_suite.php
 *
 * To compare two versions of the code, run each against its own copy of the same
 * database with --dump=FILE and diff the files. They hold every page and every
 * database row the checkout produced, with random values and times masked.
 */
declare(strict_types=1);
chdir(dirname(__DIR__));
$_SERVER['HTTP_HOST'] = $_SERVER['HTTP_HOST'] ?? 'localhost';
require_once 'includes/shop_bootstrap.php';
if (APP_ENV === 'production') {
    fwrite(STDERR, "This suite places orders and changes settings. Not for production.\n");
    exit(1);
}

$pass = 0;
$fail = 0;
function okCo(bool $cond, string $label, $got = null): void
{
    global $pass, $fail;
    $cond ? $pass++ : $fail++;
    echo ($cond ? '[PASS] ' : '[FAIL] ') . $label . "\n";
    if (!$cond && $got !== null) {
        echo '       got: ' . json_encode($got, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
    }
}

$dumpFile = null;
foreach ($argv as $arg) {
    if (str_starts_with($arg, '--dump=')) {
        $dumpFile = substr($arg, 7);
    }
}

preorder_ensure_columns();
$pdo = db();
$tag = 'cotest' . bin2hex(random_bytes(4));
$pages = [];
$ids = ['products' => [], 'shipping_methods' => [], 'coupons' => [], 'customers' => [], 'vendors' => []];

$insert = function (string $table, array $row) use ($pdo, &$ids): int {
    $pdo->prepare("INSERT INTO {$table} (" . implode(', ', array_keys($row)) . ') VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')')
        ->execute(array_values($row));
    $id = (int)$pdo->lastInsertId();
    if (isset($ids[$table])) {
        $ids[$table][] = $id;
    }
    return $id;
};
$rows = function (string $sql, array $args = []) use ($pdo): array {
    $st = $pdo->prepare($sql);
    $st->execute($args);
    return $st->fetchAll(PDO::FETCH_ASSOC);
};
$one = fn(string $sql, array $args = []) => ($r = $rows($sql, $args)) ? reset($r[0]) : null;
$product = function (string $name, array $row = []) use ($insert, $tag): int {
    return $insert('products', $row + [
        'name' => "{$name} {$tag}", 'slug' => strtolower($name) . "-{$tag}", 'sku' => strtoupper($name) . "-{$tag}",
        'product_type' => 'simple', 'price' => 1000, 'stock' => 10, 'low_stock_threshold' => 0,
        'status' => 'active', 'approval_status' => 'approved',
    ]);
};
$stock = fn(int $pid): int => (int)$one('SELECT stock FROM products WHERE id = ?', [$pid]);

// Settings are put back at the end, including the ones that did not exist
$savedSettings = [];
$set = function (array $pairs) use (&$savedSettings, $one): void {
    foreach ($pairs as $key => $value) {
        if (!array_key_exists($key, $savedSettings)) {
            $savedSettings[$key] = $one('SELECT value FROM settings WHERE key_name = ?', [$key]);
        }
        update_setting($key, (string)$value);
    }
};
$normal = [
    'guest_checkout' => 1, 'require_phone' => 1, 'require_email' => 0, 'maintenance_mode' => 0, 'pretty_urls' => 0,
    'cod_enabled' => 1, 'cod_fee' => 10, 'cod_min_order' => 0, 'cod_max_order' => 0, 'bank_transfer_enabled' => 1,
    'antispam_orders_limit' => 100000, 'order_number_prefix' => 'COT', 'marketplace_enabled' => 0,
    'mail_enabled' => 0, 'mail_host' => '', 'mail_username' => '', 'mail_admin_notify' => 1, 'mail_admin_recipients' => 'store@example.com', 'site_email' => 'store@example.com',
];

// Web servers of our own, running this copy of the code. Each answers one request at a
// time, so there are several, and shoppers are spread over them.
$sessionDir = sys_get_temp_dir() . "/{$tag}";
mkdir($sessionDir);
$servers = [];
for ($i = 0; $i < 8; $i++) {
    $probe = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int)substr(strrchr(stream_socket_get_name($probe, false), ':'), 1);
    fclose($probe);
    $servers[$port] = proc_open(
        [PHP_BINARY, '-d', "session.save_path={$sessionDir}", '-S', "127.0.0.1:{$port}", '-t', getcwd()],
        [1 => ['file', '/dev/null', 'w'], 2 => ['file', "{$sessionDir}/server-{$port}.log", 'w']],
        $pipes
    );
}
foreach (array_keys($servers) as $port) {
    for ($i = 0; $i < 100 && !@fsockopen('127.0.0.1', $port); $i++) {
        usleep(50000);
    }
}

$checkout = 'storefront/cart/checkout.php';
$request = function (array $shopper, string $path, ?array $post = null): array {
    $ch = $shopper['ch'];
    curl_setopt_array($ch, [
        CURLOPT_URL => "http://127.0.0.1:{$shopper['port']}/{$path}", CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true,
        CURLOPT_COOKIEFILE => '', CURLOPT_USERAGENT => 'Mozilla/5.0 (checkout test)', CURLOPT_TIMEOUT => 30,
    ]);
    curl_setopt_array($ch, $post === null ? [CURLOPT_HTTPGET => true] : [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($post)]);
    $raw = (string)curl_exec($ch);
    $split = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    $body = substr($raw, $split);
    preg_match('/^Location: (.*)$/mi', substr($raw, 0, $split), $loc);
    preg_match('/Please check the following:.*?<ul[^>]*>(.*?)<\/ul>/s', $body, $list);
    preg_match_all('/<li>(.*?)<\/li>/s', $list[1] ?? '', $errors);
    preg_match_all('/<div class="alert alert-\w+ alert-dismissible fade show p-lr-20[^>]*>\s*(.*?)\s*<button/s', $body, $flashes);
    $text = fn(array $found): array => array_map(fn($s) => html_entity_decode(trim($s), ENT_QUOTES), $found);
    return [
        'status' => (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE), 'location' => trim($loc[1] ?? ''),
        'errors' => $text($errors[1]), 'flashes' => $text($flashes[1]), 'body' => $body,
    ];
};
/** A shopper with their own cookies and cart, who has just opened the checkout page. */
$arrive = function (array $cart, ?int $customer = null) use ($insert, $request, $checkout, $tag, $servers): array {
    static $n = 0;
    $token = md5($tag) . sprintf('%08x', ++$n);
    // A signed-in customer gets their newest saved cart back, so each one is newer than the last
    $insert('customer_carts', ['session_token' => $token, 'customer_id' => $customer, 'cart_json' => json_encode($cart), 'updated_at' => date('Y-m-d H:i:s', time() + $n * 3600)]);
    $cookies = "jp_cart_tok={$token}";
    if ($customer !== null) {
        $selector = bin2hex(random_bytes(12));
        $insert('customer_tokens', ['customer_id' => $customer, 'type' => 'remember_me', 'selector' => $selector, 'token_hash' => hash('sha256', 'secret'), 'expires_at' => date('Y-m-d H:i:s', time() + 86400)]);
        $cookies .= "; customer_remember={$selector}.secret";
    }
    $shopper = ['ch' => curl_init(), 'cart_token' => $token, 'port' => array_keys($servers)[$n % count($servers)]];
    curl_setopt($shopper['ch'], CURLOPT_COOKIE, $cookies);
    $shopper['page'] = $request($shopper, $checkout);
    preg_match('/name="_csrf" value="([^"]+)"/', $shopper['page']['body'], $csrf);
    preg_match('/name="checkout_token" value="([^"]+)"/', $shopper['page']['body'], $tok);
    $shopper['hidden'] = ['_csrf' => $csrf[1] ?? '', 'checkout_token' => $tok[1] ?? ''];
    return $shopper;
};
$shipStd = $insert('shipping_methods', ['name' => "Standard {$tag}", 'cost' => 60, 'free_over' => 2000, 'cod_allowed' => 1, 'position' => 900]);
$shipPrepaid = $insert('shipping_methods', ['name' => "Prepaid {$tag}", 'cost' => 30, 'cod_allowed' => 0, 'position' => 901]);
$shipOff = $insert('shipping_methods', ['name' => "Off {$tag}", 'cost' => 1, 'cod_allowed' => 1, 'status' => 'inactive', 'position' => 902]);
$form = fn(array $shopper, array $changes = []): array => $changes + $shopper['hidden'] + [
    'checkout_rendered_at' => time() - 60, 'website_url' => '', 'customer_name' => 'Rahima Test', 'customer_phone' => '01712345678',
    'customer_email' => 'rahima@example.com', 'shipping_address' => 'House 1, Road 2', 'shipping_city' => 'Dhaka', 'shipping_zip' => '1207',
    'notes' => 'Call first', 'shipping_method_id' => $shipStd, 'payment_method' => 'cod',
];
$submit = function (string $name, array $shopper, array $changes = []) use ($request, $form, $checkout, &$pages): array {
    return $pages[$name] = $request($shopper, $checkout, $form($shopper, $changes));
};
$orderOf = function (array $page) use ($rows): ?array {
    return preg_match('/[?&]o=([^&]+)/', $page['location'], $m) ? ($rows('SELECT * FROM orders WHERE order_number = ?', [$m[1]])[0] ?? null) : null;
};
$itemsOf = fn(array $order): array => $rows('SELECT * FROM order_items WHERE order_id = ? ORDER BY id', [$order['id']]);
$money = fn(array $order): array => array_map(fn($k) => (float)$order[$k], ['subtotal', 'discount_total', 'shipping_fee', 'cod_fee', 'total']);
$orderCount = fn(): int => (int)$one("SELECT COUNT(*) FROM orders WHERE order_number LIKE 'COT-%'");
$savedCart = fn(array $shopper) => $one('SELECT cart_json FROM customer_carts WHERE session_token = ?', [$shopper['cart_token']]);
$refused = function (string $name, array $cart, array $changes, array $errors, string $label) use ($arrive, $submit, $orderCount): void {
    $before = $orderCount();
    $page = $submit($name, $arrive($cart), $changes);
    okCo($page['status'] === 200 && $page['errors'] === $errors && $orderCount() === $before, $label, $page['errors']);
};

try {
    $set($normal);
    $plain = $product('Plain', ['sale_price' => 800]);
    $low = $product('Low', ['stock' => 6, 'low_stock_threshold' => 5]);
    $pre = $product('Pre', ['is_preorder' => 1, 'stock' => 1, 'price' => 999]);
    $back = $product('Back', ['allow_backorder' => 1, 'stock' => 2]);
    $free = $product('Untracked', ['track_inventory' => 0, 'stock' => 0]);
    $shirt = $product('Shirt', ['product_type' => 'variable', 'stock' => 0, 'price' => 500]);
    $size = $insert('product_options', ['product_id' => $shirt, 'name' => 'Size', 'position' => 1]);
    $variants = [];
    foreach (['M' => [null, null], 'L' => [700, 650]] as $value => [$price, $sale]) {
        $valueId = $insert('product_option_values', ['option_id' => $size, 'value' => $value]);
        $variants[$value] = $insert('product_variants', [
            'product_id' => $shirt, 'option_hash' => variant_hash([$valueId]), 'sku' => "SHIRT-{$value}-{$tag}", 'price' => $price, 'sale_price' => $sale, 'stock' => 5,
        ]);
        $insert('product_variant_values', ['variant_id' => $variants[$value], 'option_id' => $size, 'option_value_id' => $valueId]);
    }
    $insert('coupons', ['code' => strtoupper("TEN{$tag}"), 'type' => 'percent', 'value' => 10, 'max_discount' => 150, 'min_subtotal' => 500]);
    $insert('coupons', ['code' => strtoupper("FIX{$tag}"), 'type' => 'fixed', 'value' => 100]);
    $insert('coupons', ['code' => strtoupper("OLD{$tag}"), 'type' => 'fixed', 'value' => 100, 'expires_at' => '2020-01-01 00:00:00']);
    $variantStock = fn(string $v): int => (int)$one('SELECT stock FROM product_variants WHERE id = ?', [$variants[$v]]);
    $couponUses = fn(string $c): int => (int)$one('SELECT used_count FROM coupons WHERE code = ?', [strtoupper($c . $tag)]);

    // ---------------------------------------------------------------- Orders that go through
    $s = $arrive(["{$plain}:0" => 2]);
    $page = $submit('cod', $s);
    $o = $orderOf($page);
    okCo($page['status'] === 302 && $o !== null, 'Cash on delivery: the shopper lands on the confirmation page', [$page['status'], $page['location'], $page['errors']]);
    okCo($money($o) === [1600.0, 0.0, 60.0, 10.0, 1670.0], 'Sale price, delivery and COD fee add up', $money($o));
    okCo([$o['customer_id'], $o['customer_name'], $o['customer_phone'], $o['customer_email'], $o['shipping_address'], $o['shipping_city'], $o['shipping_zip'], $o['shipping_country'], $o['notes']]
        === [null, 'Rahima Test', '01712345678', 'rahima@example.com', 'House 1, Road 2', 'Dhaka', '1207', 'Bangladesh', 'Call first'], 'Customer and delivery details are saved');
    okCo([$o['status'], $o['payment_method'], $o['payment_status'], (int)$o['shipping_method_id'], $o['shipping_method_name'], (int)$o['is_preorder'], $o['preorder_stage'], $o['ip_address']]
        === ['pending', 'cod', 'unpaid', $shipStd, "Standard {$tag}", 0, null, '127.0.0.1'], 'The order starts pending and unpaid');
    $it = $itemsOf($o);
    okCo(count($it) === 1 && [(int)$it[0]['product_id'], $it[0]['product_sku'], (float)$it[0]['unit_price'], (int)$it[0]['quantity'], (float)$it[0]['line_total']] === [$plain, "PLAIN-{$tag}", 800.0, 2, 1600.0], 'The order line holds product, price and quantity');
    $mv = $rows('SELECT change_qty, stock_after, reason, actor_type FROM inventory_movements WHERE order_id = ?', [$o['id']]);
    okCo($stock($plain) === 8 && count($mv) === 1 && [(int)$mv[0]['change_qty'], (int)$mv[0]['stock_after'], $mv[0]['reason'], $mv[0]['actor_type']] === [-2, 8, 'order', 'system'], 'Stock goes down and the ledger says why', $mv);
    okCo((int)$one('SELECT sold_count FROM products WHERE id = ?', [$plain]) === 2, 'The sold count goes up');
    okCo(array_map('array_values', $rows('SELECT status, note FROM order_status_history WHERE order_id = ?', [$o['id']])) === [['pending', 'Order placed by customer via Cash on Delivery']], 'The order history starts');
    $mails = array_column($rows("SELECT to_email FROM email_queue WHERE related_type = 'order' AND related_id = ? ORDER BY id", [$o['id']]), 'to_email');
    okCo($mails === ['rahima@example.com', 'store@example.com'], 'The customer and the store are emailed', $mails);
    okCo(array_map('array_values', $rows("SELECT product_id, qty FROM analytics_events WHERE event_type = 'purchase' AND order_id = ?", [$o['id']])) == [[$plain, 2]], 'The purchase is counted in analytics');
    okCo($savedCart($s) === '[]', 'The cart is emptied, including its saved copy');
    parse_str((string)parse_url($page['location'], PHP_URL_QUERY), $q);
    okCo(($q['t'] ?? '') === hash_hmac('sha256', $o['order_number'], APP_KEY), 'The confirmation link is signed');
    $conf = $request($s, ltrim($page['location'], '/'));
    okCo($conf['status'] === 200 && str_contains($conf['body'], $o['order_number']), 'The confirmation page shows the order');

    $before = $orderCount();
    $again = $submit('resubmit', $s);
    okCo($again['status'] === 302 && str_contains($again['location'], 'cart') && $orderCount() === $before, 'Sending the same form again places no second order', [$again['status'], $again['location']]);

    $o = $orderOf($submit('variants_coupon', $arrive(["{$shirt}:{$variants['L']}" => 2, "{$shirt}:{$variants['M']}" => 2]), ['coupon_code' => strtolower("ten{$tag}")]));
    okCo($money($o) === [2300.0, 150.0, 0.0, 10.0, 2160.0], 'Variant prices, a capped coupon and free delivery after the discount', $money($o));
    $it = $itemsOf($o);
    okCo(array_column($it, 'variant_label') === ['Size: M', 'Size: L'] && array_map('floatval', array_column($it, 'unit_price')) === [500.0, 650.0], 'Variant lines are saved in variant order with their labels', $it);
    okCo([$variantStock('M'), $variantStock('L'), $couponUses('TEN'), $o['coupon_code']] === [3, 3, 1, strtoupper("TEN{$tag}")], 'Variant stock and coupon use are updated');

    $o = $orderOf($submit('bank', $arrive(["{$plain}:0" => 1]), ['payment_method' => 'bank_transfer', 'shipping_method_id' => $shipPrepaid, 'customer_email' => '']));
    okCo($money($o) === [800.0, 0.0, 30.0, 0.0, 830.0] && $o['payment_method'] === 'bank_transfer', 'Bank transfer has no COD fee', $money($o));
    okCo($one('SELECT note FROM order_status_history WHERE order_id = ?', [$o['id']]) === 'Order placed by customer via Bank Transfer', 'The history names the bank transfer');
    okCo((int)$one("SELECT COUNT(*) FROM email_queue WHERE related_type = 'order' AND related_id = ?", [$o['id']]) === 1, 'Without an email address only the store is emailed');

    $o = $orderOf($submit('preorder', $arrive(["{$pre}:0" => 3, "{$plain}:0" => 1]), ['coupon_code' => "FIX{$tag}"]));
    okCo([(int)$o['is_preorder'], $o['preorder_stage'], (float)$o['advance_required']] === [1, 'awaiting_advance', ceil(round(2997 * (1 - 100 / 3797) / 2, 2))], 'A pre-order asks for half of its own items after the coupon', $o['advance_required']);
    okCo($stock($pre) === 0 && str_contains((string)$one('SELECT note FROM inventory_movements WHERE order_id = ? AND product_id = ?', [$o['id'], $pre]), '3 ordered, 1 taken from stock'), 'A pre-order takes only what is on the shelf');

    $o = $orderOf($submit('backorder', $arrive(["{$back}:0" => 5, "{$free}:0" => 40])));
    okCo($o !== null && $stock($back) === -3 && $stock($free) === -40, 'Back orders and untracked products can go below zero', [$stock($back), $stock($free)]);

    $o = $orderOf($submit('low_stock', $arrive(["{$low}:0" => 2])));
    okCo($o !== null && (int)$one("SELECT COUNT(*) FROM email_queue WHERE related_type = 'product' AND related_id = ?", [$low]) === 2, 'Running low emails the store (twice: once from stock_check_low(), once from the stock.low listener)');

    $o = $orderOf($submit('expired_coupon', $arrive(["{$plain}:0" => 1]), ['coupon_code' => "OLD{$tag}"]));
    okCo($o !== null && (float)$o['discount_total'] === 0.0 && $o['coupon_code'] === null, 'An expired coupon is left out and the order still goes through');

    // ---------------------------------------------------------------- Coupon buttons
    $s = $arrive(["{$plain}:0" => 1]);
    $page = $submit('coupon_apply', $s, ['checkout_action' => 'apply_coupon', 'coupon_code' => "FIX{$tag}"]);
    $shown = $request($s, $checkout);
    okCo($page['status'] === 302 && $shown['flashes'] === ['Coupon "' . strtoupper("FIX{$tag}") . '" applied successfully!'], 'Applying a coupon', $shown['flashes']);
    $submit('coupon_remove', $s, ['checkout_action' => 'remove_coupon']);
    $shown = $request($s, $checkout);
    okCo($shown['flashes'] === ['Coupon removed.'], 'Removing a coupon', $shown['flashes']);

    // ---------------------------------------------------------------- Signed-in customers
    $customer = $insert('customers', ['name' => 'Karim Test', 'email' => "karim-{$tag}@example.com", 'phone' => '01812345678', 'password_hash' => 'x', 'email_verified_at' => '2026-01-01 00:00:00']);
    $addresses = fn(): array => $rows('SELECT full_name, address, zip, is_default FROM customer_addresses WHERE customer_id = ? ORDER BY id', [$customer]);
    $o = $orderOf($submit('member_first', $arrive(["{$plain}:0" => 1], $customer), ['save_address' => 1, 'shipping_zip' => '']));
    okCo((int)($o['customer_id'] ?? 0) === $customer, 'The order belongs to the signed-in customer');
    $saved = $addresses();
    okCo(count($saved) === 1 && (int)$saved[0]['is_default'] === 1 && $saved[0]['zip'] === null, 'The first saved address becomes the default', $saved);
    $submit('member_second', $arrive(["{$plain}:0" => 1], $customer), ['save_address' => 1, 'saved_address_id' => 'new', 'shipping_address' => 'House 9']);
    okCo(array_map('intval', array_column($addresses(), 'is_default')) === [1, 0], 'The next one does not', $addresses());
    $o = $orderOf($submit('member_existing', $arrive(["{$plain}:0" => 1], $customer), ['save_address' => 1, 'saved_address_id' => 5]));
    okCo($o !== null && count($addresses()) === 2, 'Choosing a saved address adds no copy');
    for ($i = 0; $i < 8; $i++) {
        $insert('customer_addresses', ['customer_id' => $customer, 'full_name' => 'x', 'phone' => 'x', 'address' => 'x', 'city' => 'x']);
    }
    $o = $orderOf($submit('member_full_book', $arrive(["{$free}:0" => 1], $customer), ['save_address' => 1]));
    okCo($o !== null && count($addresses()) === 10, 'The address book stops at ten, the order does not');
    $set(['guest_checkout' => 0]);
    $s = $arrive(["{$free}:0" => 1]);
    okCo($s['page']['status'] === 302 && str_contains($s['page']['location'], 'login'), 'Guests are sent to sign in when guest checkout is off');
    $set($normal);

    // ---------------------------------------------------------------- Orders that are refused
    $any = ["{$free}:0" => 1];
    $refused('empty_form', $any, ['customer_name' => ' ', 'customer_phone' => '', 'shipping_address' => '', 'shipping_city' => '', 'shipping_method_id' => $shipOff, 'payment_method' => 'card'], [
        'Full name is required.', 'Phone number is required.', 'Delivery address is required.', 'City / District is required.',
        'Please select a valid delivery method.', 'Please choose a valid and enabled payment method.',
    ], 'Every missing field is listed, in order');
    $refused('bad_contact', $any, ['customer_phone' => '12345', 'customer_email' => 'nope'], [
        'Please enter a valid 11-digit Bangladesh phone number (e.g. 01712345678).', 'Please enter a valid email address.',
    ], 'A wrong phone number and email address');
    $set(['require_phone' => 0, 'require_email' => 1]);
    $refused('email_required', $any, ['customer_phone' => 'anything', 'customer_email' => ''], ['Email address is required.'], 'Phone optional, email required');
    $set($normal);
    $refused('cod_not_for_method', $any, ['shipping_method_id' => $shipPrepaid], ['The selected shipping method does not support Cash on Delivery.'], 'A delivery method without COD');
    $set(['cod_min_order' => 1500, 'cod_max_order' => 0]);
    $refused('cod_min', $any, [], ['Minimum order amount for Cash on Delivery is ' . format_price(1500) . '.'], 'Below the COD minimum');
    $set(['cod_min_order' => 0, 'cod_max_order' => 500]);
    $refused('cod_max', $any, [], ['Maximum order amount for Cash on Delivery is ' . format_price(500) . '.'], 'Above the COD maximum');
    $set(['cod_max_order' => 0, 'cod_enabled' => 0]);
    $refused('cod_off', $any, [], ['Please choose a valid and enabled payment method.', 'Cash on Delivery is currently disabled.'], 'COD switched off');
    $set($normal);
    $refused('bot', $any, ['website_url' => 'x', 'checkout_rendered_at' => time() + 5, 'checkout_token' => 'old', 'customer_name' => ''], [
        'Spam submission detected.', 'Submission was too fast. Please take a moment to review your details.',
        'This order has already been submitted. Please check your order confirmation.', 'Full name is required.',
    ], 'Spam checks come first, then the form');
    $set(['antispam_orders_limit' => 0]);
    $refused('too_many', $any, [], ['Order limit reached for your connection. Please wait before placing another order or contact support.'], 'Too many orders from one connection');
    $set($normal);
    okCo($submit('csrf', $arrive($any), ['_csrf' => 'wrong'])['status'] === 403, 'A forged form is refused');

    // ---------------------------------------------------------------- Stock changes under the shopper
    $few = $product('Few', ['stock' => 5]);
    $s = $arrive(["{$few}:0" => 4]);
    $pdo->prepare('UPDATE products SET stock = 3 WHERE id = ?')->execute([$few]);
    $page = $submit('stock_shrank', $s);
    okCo($page['errors'] === ['Your cart has just changed. Please check your order below and place it again.'] && $stock($few) === 3, 'Less stock than before: the shopper sees the new cart first', $page['errors']);
    $o = $orderOf($submit('stock_shrank_retry', $s));
    okCo($o !== null && (int)$itemsOf($o)[0]['quantity'] === 3 && $stock($few) === 0, 'The second try orders what is left');
    $gone = $product('Gone');
    $s = $arrive(["{$gone}:0" => 1]);
    $pdo->prepare("UPDATE products SET status = 'inactive' WHERE id = ?")->execute([$gone]);
    $page = $submit('unpublished', $s);
    okCo($page['status'] === 302 && str_contains($page['location'], 'cart'), 'An unpublished product empties the cart', [$page['status'], $page['location']]);

    // Two lines of one product, each in stock on its own but not together: the second
    // cannot be taken after the first already was, and after a low stock email was queued
    $half = $product('Half', ['low_stock_threshold' => 5]);
    $pdo->prepare('DELETE FROM customer_addresses WHERE customer_id = ?')->execute([$customer]);
    $counts = fn(): array => array_map(fn($t) => (int)$one("SELECT COUNT(*) FROM {$t}"), ['orders', 'order_items', 'order_status_history', 'inventory_movements', 'customer_addresses', 'email_queue']);
    $beforeCounts = $counts();
    $uses = $couponUses('FIX');
    $s = $arrive(["{$half}:0" => 6, "0{$half}:0" => 6], $customer);
    $page = $submit('fails_halfway', $s, ['save_address' => 1, 'coupon_code' => "FIX{$tag}"]);
    okCo($page['errors'] === ["Unable to reserve stock for \"Half {$tag}\". It may have just sold out."], 'An order that fails halfway says why', $page['errors']);
    okCo($counts() === $beforeCounts && $stock($half) === 10 && $couponUses('FIX') === $uses && (int)$one('SELECT sold_count FROM products WHERE id = ?', [$half]) === 0, 'and leaves nothing behind: no order, stock, coupon, address or email', [$beforeCounts, $counts()]);
    okCo(count((array)json_decode((string)$savedCart($s), true)) === 2, 'The cart is kept for another try', $savedCart($s));
    $page = $submit('name_too_long', $arrive(["{$half}:0" => 1]), ['customer_name' => str_repeat('x', 200)]);
    okCo($page['status'] === 200 && count($page['errors']) === 1 && $counts() === $beforeCounts, 'A database error places no order either', $page['errors']);

    // ---------------------------------------------------------------- Marketplace
    $set(['marketplace_enabled' => 1]);
    $vendor = $insert('vendors', ['name' => "Vendor {$tag}", 'slug' => "vendor-{$tag}", 'status' => 'active', 'commission_override_pct' => 10]);
    $insert('vendor_users', ['vendor_id' => $vendor, 'name' => 'Owner', 'email' => "owner-{$tag}@example.com", 'password_hash' => '', 'role' => 'owner', 'status' => 'active']);
    $theirs = $product('Theirs', ['vendor_id' => $vendor]);
    $o = $orderOf($submit('marketplace', $arrive(["{$theirs}:0" => 1, "{$free}:0" => 1]), ['coupon_code' => "FIX{$tag}"]));
    $vo = $rows('SELECT * FROM vendor_orders WHERE order_id = ?', [$o['id']]);
    okCo(count($vo) === 1 && [(float)$vo[0]['subtotal'], (float)$vo[0]['allocated_discount'], (float)$vo[0]['net_payable']] === [1000.0, 50.0, 900.0], 'A vendor gets their part of the order', $vo);
    okCo((int)$one("SELECT COUNT(*) FROM email_queue WHERE related_type = 'vendor_order' AND related_id = ?", [$vo[0]['id'] ?? 0]) === 1, 'and an email about it');
    $set($normal);

    // ---------------------------------------------------------------- Everything so far, for comparing versions
    if ($dumpFile !== null) {
        $skip = ['settings', 'schema_migrations', 'order_requests', 'api_clients', 'api_audit_log', 'customer_tokens', 'traffic_minute', 'slow_requests', 'network_samples', 'system_metrics', 'auth_attempts'];
        $tables = [];
        foreach ($rows("SELECT table_name AS t FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE' ORDER BY 1") as $row) {
            if (!in_array($row['t'], $skip, true)) {
                $tables[$row['t']] = $rows("SELECT * FROM `{$row['t']}` ORDER BY 1, 2");
            }
        }
        $json = json_encode(['pages' => $pages, 'tables' => $tables], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $seen = [];
        $json = preg_replace_callback('/COT-\d{6}-\d{5}/', function ($m) use (&$seen) {
            return $seen[$m[0]] ??= 'ORDER' . (count($seen) + 1);
        }, $json);
        $json = str_ireplace([$tag, md5($tag)], ['TAG', 'CARTTOKEN'], $json);
        $json = preg_replace('/:(' . implode('|', array_keys($servers)) . ')\b/', ':PORT', $json);
        $json = preg_replace(['/\b[0-9a-f]{32,64}\b/', '/\d{4}-\d\d-\d\d \d\d:\d\d:\d\d/', '/(checkout_rendered_at\\\\" value=\\\\")\d+/', '/(\.(?:css|js)\?v=)\d+/'], ['HEX', 'TIME', '$1NOW', '$1MTIME'], $json);
        file_put_contents($dumpFile, $json);
        echo "Wrote {$dumpFile}\n";
    }

    // ---------------------------------------------------------------- Many shoppers, one unit left
    $last = $product('Last', ['stock' => 1]);
    $multi = curl_multi_init();
    $crowd = [];
    for ($i = 0; $i < 8; $i++) {
        $s = $arrive(["{$last}:0" => 1]);
        curl_setopt_array($s['ch'], [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($form($s))]);
        $crowd[] = $s;
    }
    foreach ($crowd as $s) {
        curl_multi_add_handle($multi, $s['ch']);
    }
    do {
        curl_multi_exec($multi, $running);
        curl_multi_select($multi, 0.1);
    } while ($running > 0);
    $sold = (int)$one('SELECT COUNT(*) FROM order_items WHERE product_id = ?', [$last]);
    okCo($sold === 1 && $stock($last) === 0, 'Eight shoppers at once for the last unit: one gets it', [$sold, $stock($last)]);

    $log = implode('', array_map('file_get_contents', glob("{$sessionDir}/server-*.log") ?: []));
    $warned = preg_match('/PHP (Warning|Notice|Deprecated|Fatal error|Parse error).*/', $log, $m);
    okCo(!$warned, 'The pages raise no PHP warnings', $m[0] ?? null);
} finally {
    foreach ($servers as $server) {
        proc_terminate($server);
        proc_close($server);
    }
    array_map('unlink', glob("{$sessionDir}/*") ?: []);
    rmdir($sessionDir);

    $in = fn(array $list): string => implode(',', array_map('intval', $list ?: [0]));
    $orders = array_column($rows("SELECT id FROM orders WHERE order_number LIKE 'COT-%'"), 'id');
    $vendorOrders = array_column($rows("SELECT id FROM vendor_orders WHERE order_id IN ({$in($orders)})"), 'id');
    $pdo->exec("DELETE FROM email_queue WHERE (related_type = 'order' AND related_id IN ({$in($orders)}))
        OR (related_type = 'vendor_order' AND related_id IN ({$in($vendorOrders)})) OR (related_type = 'product' AND related_id IN ({$in($ids['products'])}))");
    $pdo->exec("DELETE FROM analytics_events WHERE order_id IN ({$in($orders)}) OR product_id IN ({$in($ids['products'])})");
    $pdo->exec("DELETE FROM inventory_movements WHERE product_id IN ({$in($ids['products'])})");
    $pdo->exec("DELETE FROM orders WHERE id IN ({$in($orders)})");
    $pdo->prepare('DELETE FROM customer_carts WHERE session_token LIKE ?')->execute([md5($tag) . '%']);
    $pdo->exec("DELETE FROM products WHERE id IN ({$in($ids['products'])})");
    $pdo->exec("DELETE FROM vendor_users WHERE vendor_id IN ({$in($ids['vendors'])})");
    foreach (['customers', 'vendors', 'coupons', 'shipping_methods'] as $table) {
        $pdo->exec("DELETE FROM {$table} WHERE id IN ({$in($ids[$table])})");
    }
    foreach ($savedSettings as $key => $value) {
        update_setting($key, (string)$value);
        if ($value === null) {
            $pdo->prepare('DELETE FROM settings WHERE key_name = ?')->execute([$key]);
        }
    }
    FileCache::delete('settings:all');
}

echo "\nCheckout: {$pass} passed, {$fail} failed\n";
exit($fail > 0 ? 1 : 0);
