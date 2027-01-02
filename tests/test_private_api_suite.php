<?php
/**
 * The private API (api/v1), driven over HTTP like another system would.
 * Run against the full schema: php tests/test_private_api_suite.php
 *
 * Starts its own web servers. To test another one that uses the same database, such as
 * Apache, give its address: --url=http://127.0.0.1:8081
 */
declare(strict_types=1);
chdir(dirname(__DIR__));
$_SERVER['HTTP_HOST'] = $_SERVER['HTTP_HOST'] ?? 'localhost';
require_once 'includes/shop_bootstrap.php';

use App\Domain\Order\OrderPlacementService;
use App\Support\Api\ApiClients;
use App\Support\Api\PrivateApi;

if (APP_ENV === 'production') {
    fwrite(STDERR, "This suite places orders and changes settings. Not for production.\n");
    exit(1);
}

$pass = 0;
$fail = 0;
function okApi(bool $cond, string $label, $got = null): void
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
$clients = new ApiClients($pdo);
$tag = 'apitest' . bin2hex(random_bytes(4));
$products = $clientIds = [];
$rows = function (string $sql, array $args = []) use ($pdo): array {
    $st = $pdo->prepare($sql);
    $st->execute($args);
    return $st->fetchAll(PDO::FETCH_ASSOC);
};
$one = fn(string $sql, array $args = []) => ($r = $rows($sql, $args)) ? reset($r[0]) : null;
$product = function (string $name, array $row = []) use ($pdo, $tag, &$products): int {
    $row += ['name' => "{$name} {$tag}", 'slug' => strtolower($name) . "-{$tag}", 'product_type' => 'simple', 'price' => 500, 'stock' => 10,
        'low_stock_threshold' => 0, 'status' => 'active', 'approval_status' => 'approved'];
    $pdo->prepare('INSERT INTO products (' . implode(', ', array_keys($row)) . ') VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')')->execute(array_values($row));
    return $products[] = (int)$pdo->lastInsertId();
};
$stock = fn(int $pid): int => (int)$one('SELECT stock FROM products WHERE id = ?', [$pid]);
$orders = fn(int $pid): int => (int)$one('SELECT COUNT(*) FROM order_items WHERE product_id = ?', [$pid]);
$key = function (array $scopes = ['orders.create'], array $ips = [], int $rate = 6000) use ($clients, $tag, &$clientIds): string {
    $created = $clients->create("Bot {$tag} " . (count($clientIds) + 1), $scopes, $ips, $rate);
    $clientIds[] = $created['id'];
    RateLimiter::clear("api:client:{$created['id']}");
    return $created['key'];
};
$savedSettings = [];
$set = function (array $pairs) use (&$savedSettings, $one): void {
    foreach ($pairs as $name => $value) {
        if (!array_key_exists($name, $savedSettings)) {
            $savedSettings[$name] = $one('SELECT value FROM settings WHERE key_name = ?', [$name]);
        }
        update_setting($name, (string)$value);
    }
};

$url = null;
foreach ($argv as $arg) {
    if (str_starts_with($arg, '--url=')) {
        $url = rtrim(substr($arg, 6), '/');
    }
}
$sessionDir = sys_get_temp_dir() . "/{$tag}";
mkdir($sessionDir);
$servers = [];
for ($i = 0; $url === null && $i < 6; $i++) {
    $probe = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int)substr(strrchr(stream_socket_get_name($probe, false), ':'), 1);
    fclose($probe);
    $servers["http://127.0.0.1:{$port}"] = proc_open(
        [PHP_BINARY, '-d', "session.save_path={$sessionDir}", '-S', "127.0.0.1:{$port}", '-t', getcwd()],
        [1 => ['file', '/dev/null', 'w'], 2 => ['file', "{$sessionDir}/server-{$port}.log", 'w']],
        $pipes
    );
}
foreach (array_keys($servers) as $server) {
    for ($i = 0; $i < 100 && !@fsockopen('127.0.0.1', (int)parse_url($server, PHP_URL_PORT)); $i++) {
        usleep(50000);
    }
}
$hosts = $url !== null ? [$url] : array_keys($servers);

/** Send requests at the same moment. Each is [method, path, key, body]; an array becomes JSON. */
$sendAll = function (array $requests) use ($hosts): array {
    $multi = curl_multi_init();
    $handles = [];
    foreach (array_values($requests) as $i => [$method, $path, $key, $body]) {
        $ch = curl_init($hosts[$i % count($hosts)] . '/api/v1' . $path);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 30, CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => array_merge(['Content-Type: application/json'], $key === null ? [] : ["Authorization: Bearer {$key}"]),
        ]);
        if (in_array(parse_url($hosts[0], PHP_URL_HOST), ['127.0.0.1', 'localhost'], true)) {
            curl_setopt_array($ch, [CURLOPT_SSL_VERIFYPEER => false, CURLOPT_SSL_VERIFYHOST => 0]); // a local server signs its own certificate
        }
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, is_array($body) ? json_encode($body) : $body);
        }
        curl_multi_add_handle($multi, $ch);
        $handles[] = $ch;
    }
    do {
        curl_multi_exec($multi, $running);
        curl_multi_select($multi, 0.05);
    } while ($running);
    return array_map(function ($ch): array {
        $raw = (string)curl_multi_getcontent($ch);
        $split = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        $json = json_decode(substr($raw, $split), true);
        return [
            'status' => (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE), 'headers' => strtolower(substr($raw, 0, $split)),
            'data' => $json['data'] ?? null, 'code' => $json['error']['code'] ?? null, 'error' => $json['error'] ?? null, 'raw' => substr($raw, $split, 300),
        ];
    }, $handles);
};
$send = fn(string $method, string $path, ?string $key, $body = null): array => $sendAll([[$method, $path, $key, $body]])[0];
$is = fn(array $answer, int $status, ?string $code): bool => $answer['status'] === $status && $answer['code'] === $code;
$lastEntry = fn(): array => $rows('SELECT * FROM api_audit_log ORDER BY id DESC LIMIT 1')[0] ?? [];
/** Ask for a quote and order it. $change may alter what is sent in the second step. */
$buy = function (string $key, array $order, ?callable $change = null) use ($send): array {
    $quote = $send('POST', '/quotes', $key, $order);
    $request = ['quote_token' => $quote['data']['quote_token'] ?? '', 'confirmation_id' => 'wamid.ABC123', 'order' => $order];
    $request = $change ? $change($request) : $request;
    return [$send('POST', '/orders', $key, $request), $request, $quote];
};
$forget = function () use ($hosts): void {
    foreach (['127.0.0.1', '::1', '203.0.113.50'] as $ip) {
        RateLimiter::clear("api:refused:{$ip}");
    }
};

try {
    $forget();
    $set([
        'guest_checkout' => 1, 'require_phone' => 1, 'require_email' => 0, 'maintenance_mode' => 0, 'cod_enabled' => 1, 'cod_fee' => 10, 'cod_min_order' => 0,
        'cod_max_order' => 0, 'bank_transfer_enabled' => 0, 'antispam_orders_limit' => 100000, 'order_number_prefix' => 'APT', 'marketplace_enabled' => 0,
        'mail_enabled' => 0, 'mail_host' => '', 'mail_username' => '', 'mail_admin_notify' => 1, 'mail_admin_recipients' => 'store@example.com', 'site_email' => 'store@example.com',
    ]);
    $pdo->prepare('INSERT INTO shipping_methods (name, cost, cod_allowed, position) VALUES (?, 60, 1, 900), (?, 5, 1, 901)')->execute([$tag, "{$tag} off"]);
    $shipping = (int)$pdo->lastInsertId();
    $pdo->prepare("UPDATE shipping_methods SET status = 'inactive' WHERE name = ?")->execute(["{$tag} off"]);
    $mug = $product('Mug');
    $bot = $key();
    $botId = end($clientIds);
    $order = fn(array $items, array $changes = []): array => $changes + [
        'items' => $items,
        'customer' => ['name' => 'রহিমা Secretname', 'phone' => '01798765432', 'email' => 'rahima@example.com'],
        'shipping' => ['address' => 'House 1, Hidden Road', 'city' => 'Dhaka', 'method_id' => $shipping],
        'payment_method' => 'cod',
    ];
    $mugs = fn(int $quantity = 1): array => [['product_id' => $mug, 'quantity' => $quantity]];

    // ---------------------------------------------------------------- Who may call
    $answer = $send('GET', '/checkout-options', null);
    okApi($is($answer, 401, 'UNAUTHORIZED') && $lastEntry()['detail'] === 'There is no key, or it is malformed.' && $lastEntry()['client_id'] === null, 'Without a key: refused and logged', $answer);
    $answer = $send('GET', '/checkout-options', substr($bot, 0, -1) . ($bot[-1] === 'a' ? 'b' : 'a'));
    okApi($is($answer, 401, 'UNAUTHORIZED') && $lastEntry()['detail'] === 'The key is wrong.' && $lastEntry()['key_id'] === substr($bot, 3, 16), 'A wrong secret: refused, and the log says which key was tried', $lastEntry());
    okApi($is($send('GET', '/nothing', null), 401, 'UNAUTHORIZED'), 'Without a key nothing is said about which addresses exist');
    $old = $key();
    okApi($send('GET', '/checkout-options', $old)['status'] === 200 && $clients->revoke(end($clientIds)) && $is($send('GET', '/checkout-options', $old), 401, 'UNAUTHORIZED') && $lastEntry()['detail'] === 'The key is revoked.', 'A revoked key stops working at once', $lastEntry());
    okApi(!$clients->revoke(end($clientIds)), 'and cannot be revoked twice');
    okApi($is($send('GET', '/checkout-options', $key(['orders.quote'], ['203.0.113.7', '198.51.100.0/24'])), 403, 'IP_NOT_ALLOWED'), 'A key from an address it is not meant for is refused');
    if ($url === null) {
        okApi($send('GET', '/checkout-options', $key(['orders.quote'], ['127.0.0.0/8']))['status'] === 200, 'and works from one in its range');
    }
    $reader = $key(['orders.quote']);
    [$answer, , $quote] = $buy($reader, $order($mugs()));
    okApi($quote['status'] === 200 && $is($answer, 403, 'FORBIDDEN') && $orders($mug) === 0, 'A key for quotes cannot place orders', $answer);
    $stored = json_encode($rows('SELECT * FROM api_clients WHERE id = ?', [$botId]));
    okApi(!str_contains($stored, substr($bot, 20)) && str_contains($stored, hash('sha256', substr($bot, 20))), 'The store keeps a hash, not the key');
    $wrong = 0;
    foreach ([['', ['orders.quote'], [], 60], ['x', [], [], 60], ['x', ['orders.refund'], [], 60], ['x', ['orders.quote'], ['10.0.0.0/33'], 60], ['x', ['orders.quote'], ['example.com'], 60],
        ['x', ['orders.quote'], ['10.0.0.1/8/8'], 60], ['x', ['orders.quote'], ['10.0.0.1/'], 60], ['x', ['orders.quote'], ['*'], 60], ['x', ['orders.quote'], [], 0]] as $args) {
        try {
            $clientIds[] = $clients->create(...$args)['id'];
        } catch (InvalidArgumentException) {
            $wrong++;
        }
    }
    okApi($wrong === 9, 'Keys without a name, a valid permission, valid addresses or a limit are not created', $wrong);

    // ---------------------------------------------------------------- What it says
    $answer = $send('GET', '/checkout-options?x=1', $bot);
    $methods = array_column($answer['data']['shipping_methods'] ?? [], null, 'id');
    okApi(($methods[$shipping]['cost'] ?? null) === '60.00' && !in_array("{$tag} off", array_column($methods, 'name'), true) && array_column($answer['data']['payment_methods'], 'id') === ['cod'] && $answer['data']['accepts_orders'], 'Delivery and payment methods in use', $answer['raw']);
    okApi(!str_contains($answer['headers'], 'set-cookie') && !str_contains($answer['headers'], 'access-control') && str_contains($answer['headers'], 'no-store') && str_contains($answer['headers'], 'application/json'), 'No cookies, no access for browsers of other sites, not cached', $answer['headers']);
    okApi($url !== null || glob("{$sessionDir}/sess_*") === [], 'and no session is started');
    okApi($is($send('GET', '/nothing', $bot), 404, 'NOT_FOUND') && $is($send('GET', '/orders', $bot), 405, 'METHOD_NOT_ALLOWED') && $is($send('GET', '/index.php', $bot), 404, 'NOT_FOUND'), 'Unknown addresses and methods');

    // ---------------------------------------------------------------- Quotes
    $quote = $send('POST', '/quotes', $bot, $order($mugs(2)));
    okApi($quote['status'] === 200 && $quote['data']['total'] === '1070.00' && $quote['data']['items'][0]['unit_price'] === '500.00' && $quote['data']['cod_fee'] === '10.00' && $quote['data']['advance_required'] === '0.00', 'A quote is priced from the database', $quote['raw']);
    okApi($stock($mug) === 10 && $orders($mug) === 0, 'and changes nothing in the store');
    $bad = [];
    foreach ([
        'items[0].unit_price' => $order([['product_id' => $mug, 'quantity' => 1, 'unit_price' => 1]]),
        'total' => $order($mugs(), ['total' => 1]),
        'customer.customer_id' => $order($mugs(), ['customer' => ['name' => 'A', 'phone' => '01798765432', 'customer_id' => 1]]),
        'items[0].quantity ' => $order([['product_id' => $mug, 'quantity' => '2']]),
        'items[0].quantity' => $order([['product_id' => $mug, 'quantity' => -1]]),
        'items[0].quantity  ' => $order([['product_id' => $mug, 'quantity' => 1000]]),
        'items[0].product_id' => $order([['product_id' => '1 OR 1=1', 'quantity' => 1]]),
        'items[1]' => $order([...$mugs(), ...$mugs()]),
        'items' => $order([]),
        'customer' => $order($mugs(), ['customer' => 'Rahima']),
        'customer.name' => $order($mugs(), ['customer' => ['name' => str_repeat('র', 151), 'phone' => '01798765432']]),
        'shipping.city' => $order($mugs(), ['shipping' => ['address' => 'A', 'method_id' => 1]]),
        'The request body' => 'not json',
        'The request body ' => '[1,2]',
        'The request body  ' => '"text"',
    ] as $start => $body) {
        $answer = $send('POST', '/quotes', $bot, $body);
        if (!$is($answer, 400, 'INVALID_REQUEST') || !str_starts_with($answer['error']['message'], trim($start))) {
            $bad[$start] = $answer['raw'];
        }
    }
    okApi($bad === [], 'Prices, totals, account ids and malformed requests are refused by name', $bad);
    okApi($is($send('POST', '/quotes', $bot, '{"notes":"' . str_repeat('x', 70000) . '"}'), 413, 'REQUEST_TOO_LARGE'), 'So is a very large request');

    $shirt = $product('Shirt', ['product_type' => 'variable', 'stock' => 0]);
    $pdo->prepare('INSERT INTO product_variants (product_id, option_hash, sku, price, stock) VALUES (?, ?, ?, 700, 5)')->execute([$shirt, md5($tag), "M-{$tag}"]);
    $medium = (int)$pdo->lastInsertId();
    $hidden = $product('Hidden', ['status' => 'inactive']);
    $pre = $product('Pre', ['is_preorder' => 1, 'stock' => 0]);
    $reasons = [];
    foreach ([
        'short' => $order($mugs(11)),
        'hidden' => $order([['product_id' => $hidden, 'quantity' => 1]]),
        'no option' => $order([['product_id' => $shirt, 'quantity' => 1]]),
        'wrong option' => $order([['product_id' => $mug, 'variant_id' => $medium, 'quantity' => 1]]),
        'coupon' => $order($mugs(), ['coupon_code' => 'NOPE']),
        'phone' => $order($mugs(), ['customer' => ['name' => 'A', 'phone' => '12345']]),
        'delivery' => $order($mugs(), ['shipping' => ['address' => 'A', 'city' => 'B', 'method_id' => $shipping + 1]]),
    ] as $case => $body) {
        $answer = $send('POST', '/quotes', $bot, $body);
        $reasons[$case] = $is($answer, 422, 'ORDER_REJECTED') ? implode('|', $answer['error']['details']) : $answer['raw'];
    }
    okApi($reasons === [
        'short' => "Only 10 units of \"Mug {$tag}\" are available.",
        'hidden' => 'An item is no longer available.',
        'no option' => "\"Shirt {$tag}\" requires an option selection.",
        'wrong option' => "\"Mug {$tag}\" has no options to choose from.",
        'coupon' => 'Invalid or inactive coupon code.',
        'phone' => 'Please enter a valid 11-digit Bangladesh phone number (e.g. 01712345678).',
        'delivery' => 'Please select a valid delivery method.',
    ], 'What cannot be ordered is refused with a reason for the customer', $reasons);
    $quote = $send('POST', '/quotes', $bot, $order([['product_id' => $shirt, 'variant_id' => $medium, 'quantity' => 1], ['product_id' => $pre, 'quantity' => 2]]));
    okApi($quote['data']['subtotal'] === '1700.00' && $quote['data']['advance_required'] === '500.00' && array_column($quote['data']['items'], 'is_preorder', 'product_id') === [$shirt => false, $pre => true], 'Options and the advance for pre-orders', $quote['raw']);

    // ---------------------------------------------------------------- Orders
    [$answer, $request] = $buy($bot, $order($mugs(2), ['notes' => 'Call first']));
    $row = $rows('SELECT * FROM orders WHERE order_number = ?', [$answer['data']['order_number'] ?? ''])[0] ?? [];
    okApi($answer['status'] === 201 && $answer['data']['total'] === '1070.00' && !$answer['data']['already_placed'] && abs(strtotime($answer['data']['placed_at']) - time()) < 60, 'The quoted order is placed', $answer['raw']);
    okApi($stock($mug) === 8 && $orders($mug) === 1 && [(float)$row['total'], $row['customer_name'], $row['customer_id'], $row['notes'], $row['status']] === [1070.0, 'রহিমা Secretname', null, 'Call first', 'pending'], 'with the customer\'s details, as a guest order, and takes the stock', $row);
    okApi($one('SELECT note FROM order_status_history WHERE order_id = ?', [$row['id']]) === "Order placed by customer via Cash on Delivery (through Bot {$tag} 1)", 'Its history says which system placed it');
    $mails = fn(): int => (int)$one("SELECT COUNT(*) FROM email_queue WHERE related_type = 'order' AND related_id = ?", [$row['id']]);
    okApi($mails() === 2, 'The customer and the store are emailed', $mails());
    $entry = $lastEntry();
    okApi([(int)$entry['client_id'], (int)$entry['order_id'], (int)$entry['status'], $entry['path'], $entry['detail']] === [$botId, (int)$row['id'], 201, '/orders', "Customer's confirmation: wamid.ABC123"] && $entry['error_code'] === null, 'The log has the key, the order and the confirmation', $entry);

    $pdo->prepare('UPDATE products SET price = 9999, stock = 0 WHERE id = ?')->execute([$mug]);
    $again = $send('POST', '/orders', $bot, $request);
    okApi($again['status'] === 200 && $again['data'] === array_replace($answer['data'], ['already_placed' => true]), 'A repeat gets the same order, even after price and stock changed', $again['raw']);
    $proof = fn(int $order): array => array_column($rows('SELECT confirmation_id FROM order_requests WHERE order_id = ?', [$order]), 'confirmation_id');
    $send('POST', '/orders', $bot, ['confirmation_id' => 'another'] + $request);
    okApi($proof((int)$row['id']) === ['wamid.ABC123'], 'The first confirmation is kept with the order, outside the log', $proof((int)$row['id']));
    okApi($orders($mug) === 1 && $stock($mug) === 0 && $mails() === 2 && str_starts_with($lastEntry()['detail'], 'Repeat, already placed.'), 'and places, takes and sends nothing');
    $pdo->prepare('UPDATE products SET price = 500, stock = 50 WHERE id = ?')->execute([$mug]);

    $quote = $send('POST', '/quotes', $bot, $order($mugs()));
    $request = ['quote_token' => $quote['data']['quote_token'], 'confirmation_id' => 'm-1', 'order' => $order($mugs())];
    $answers = $sendAll(array_fill(0, 10, ['POST', '/orders', $bot, $request]));
    okApi($orders($mug) === 2 && $stock($mug) === 49 && count(array_unique(array_column(array_column($answers, 'data'), 'order_number'))) === 1 && count(array_keys(array_column($answers, 'status'), 201, true)) === 1, 'One request ten times at once: one order', array_column($answers, 'raw'));

    $quote = $send('POST', '/quotes', $bot, $order($mugs()));
    $request = ['quote_token' => $quote['data']['quote_token'], 'confirmation_id' => 'm-lost', 'order' => $order($mugs())];
    $json = json_encode($request);
    $target = parse_url($hosts[0]);
    $secure = $target['scheme'] === 'https';
    $socket = stream_socket_client(($secure ? 'ssl' : 'tcp') . "://{$target['host']}:" . ($target['port'] ?? ($secure ? 443 : 80)), $errno, $error, 5, STREAM_CLIENT_CONNECT,
        stream_context_create(['ssl' => ['verify_peer' => false, 'verify_peer_name' => false]]));
    fwrite($socket, "POST /api/v1/orders HTTP/1.1\r\nHost: {$target['host']}\r\nAuthorization: Bearer {$bot}\r\nContent-Type: application/json\r\nContent-Length: " . strlen($json) . "\r\n\r\n{$json}");
    for ($i = 0; $i < 100 && $orders($mug) < 3; $i++) {
        usleep(50000);
    }
    $placedUnseen = $orders($mug) === 3;
    fclose($socket); // hangs up without having read the answer
    $again = $send('POST', '/orders', $bot, $request);
    okApi($placedUnseen && $again['status'] === 200 && $again['data']['already_placed'] && $orders($mug) === 3 && $stock($mug) === 48, 'The answer never arrived: the order is there, and a repeat finds it', [$placedUnseen, $again['raw']]);

    // ---------------------------------------------------------------- Only what the customer agreed to
    $changed = [
        'quantity' => fn(array $r): array => array_replace_recursive($r, ['order' => ['items' => [['quantity' => 5]]]]),
        'address'  => fn(array $r): array => array_replace_recursive($r, ['order' => ['shipping' => ['address' => 'Elsewhere']]]),
        'phone'    => fn(array $r): array => array_replace_recursive($r, ['order' => ['customer' => ['phone' => '01812345678']]]),
        'notes'    => fn(array $r): array => array_replace_recursive($r, ['order' => ['notes' => 'Something else']]),
    ];
    $codes = array_map(fn(callable $change): ?string => $buy($bot, $order($mugs()), $change)[0]['code'], $changed);
    okApi(array_unique(array_values($codes)) === ['QUOTE_MISMATCH'] && $orders($mug) === 3, 'An order that differs from its quote is refused', $codes);
    [$answer, $request] = $buy($bot, $order($mugs()), function (array $r) use ($pdo, $mug): array {
        $pdo->prepare('UPDATE products SET price = 501 WHERE id = ?')->execute([$mug]);
        return $r;
    });
    okApi($is($answer, 409, 'PRICE_CHANGED') && $orders($mug) === 3 && $stock($mug) === 48, 'So is one whose price has changed since', $answer['raw']);
    $pdo->prepare('UPDATE products SET price = 500 WHERE id = ?')->execute([$mug]);
    okApi($send('POST', '/orders', $bot, $request)['status'] === 201 && $orders($mug) === 4, 'and it can be placed once the price is what was agreed');
    $pdo->prepare("INSERT INTO coupons (code, type, value) VALUES (?, 'fixed', 100)")->execute([strtoupper($tag)]);
    [$answer, , $quote] = $buy($bot, $order($mugs(), ['coupon_code' => $tag]), function (array $r) use ($pdo, $tag): array {
        $pdo->prepare("UPDATE coupons SET expires_at = '2020-01-01' WHERE code = ?")->execute([strtoupper($tag)]);
        return $r;
    });
    okApi($quote['data']['discount'] === '100.00' && $is($answer, 409, 'PRICE_CHANGED') && $orders($mug) === 4, 'A coupon that ran out in between does not silently raise the total', $answer['raw']);

    $changedPrice = function (array $items, callable $change, callable $undo) use ($buy, $bot, $order): ?string {
        $code = $buy($bot, $order($items), function (array $r) use ($change): array {
            $change();
            return $r;
        })[0]['code'];
        $undo();
        return $code;
    };
    $price = fn(int $pid, string $column, $value) => fn() => $pdo->prepare("UPDATE products SET {$column} = ? WHERE id = ?")->execute([$value, $pid]);
    $plate = $product('Plate');
    $both = [['product_id' => $mug, 'quantity' => 1], ['product_id' => $plate, 'quantity' => 1]];
    $codes = [
        'two prices' => $changedPrice($both, fn() => [$price($mug, 'price', 510)(), $price($plate, 'price', 490)()], fn() => [$price($mug, 'price', 500)(), $price($plate, 'price', 500)()]),
        'two fees'   => $changedPrice($both, function () use ($set, $pdo, $shipping): void {
            $set(['cod_fee' => 20]);
            $pdo->prepare('UPDATE shipping_methods SET cost = 50 WHERE id = ?')->execute([$shipping]);
        }, function () use ($set, $pdo, $shipping): void {
            $set(['cod_fee' => 10]);
            $pdo->prepare('UPDATE shipping_methods SET cost = 60 WHERE id = ?')->execute([$shipping]);
        }),
        'an advance' => $changedPrice($both, $price($plate, 'is_preorder', 1), $price($plate, 'is_preorder', 0)),
    ];
    okApi(array_unique(array_values($codes)) === ['PRICE_CHANGED'] && $orders($plate) === 0, 'Changed amounts are noticed even when the total is the same', $codes);

    $service = new OrderPlacementService($pdo);
    $api = new PrivateApi($pdo, $clients, new OrderPlacementService($pdo), APP_KEY);
    $token = function (array $changes) use ($api, $service, $botId, $order, $mugs): string {
        $order = $order($mugs());
        [$quantities, $details] = (new ReflectionMethod($api, 'orderFrom'))->invoke($api, $order);
        $print = (new ReflectionMethod($api, 'fingerprint'))->invoke(null, $quantities, $details);
        return (new ReflectionMethod($api, 'sign'))->invoke($api, $changes + ['client' => $botId, 'id' => bin2hex(random_bytes(16)), 'expires' => time() + 60, 'order' => $print, 'price' => $service->quote($quantities, $details)['price_hash']]);
    };
    $place = fn(string $token, ?string $key = null): array => $send('POST', '/orders', $key ?? $bot, ['quote_token' => $token, 'confirmation_id' => 'm-2', 'order' => $order($mugs())]);
    $expired = $token(['expires' => time() - 1]);
    okApi($is($place($expired), 409, 'QUOTE_EXPIRED') && $orders($mug) === 4, 'An expired quote is refused');
    $id = bin2hex(random_bytes(16));
    okApi($place($token(['id' => $id]))['status'] === 201 && $place($token(['id' => $id, 'expires' => time() - 1]))['status'] === 200 && $orders($mug) === 5, 'but a late repeat still learns of its order');
    $valid = $token([]);
    [$text, $signature] = explode('.', $valid);
    $forged = rtrim(strtr(base64_encode(preg_replace('/"expires":\d+/', '"expires":4000000000', (string)base64_decode(strtr($text, '-_', '+/')))), '+/', '-_'), '=');
    okApi($is($place("{$forged}.{$signature}"), 422, 'QUOTE_INVALID') && $is($place($text), 422, 'QUOTE_INVALID') && $is($place('x'), 422, 'QUOTE_INVALID') && $is($place($valid, $key()), 422, 'QUOTE_INVALID') && $orders($mug) === 5, 'Forged quotes, and quotes given to another key, are refused');
    okApi($is($send('POST', '/orders', $bot, ['quote_token' => $valid, 'order' => $order($mugs())]), 400, 'INVALID_REQUEST') && array_filter(['', ' ', 'yes please', null, 5], fn($id): bool => !$is($send('POST', '/orders', $bot, ['quote_token' => $valid, 'confirmation_id' => $id, 'order' => $order($mugs())]), 400, 'INVALID_REQUEST')) === [] && $orders($mug) === 5, 'Without the id of the customer\'s confirmation there is no order');
    $pdo->prepare('UPDATE products SET stock = 0 WHERE id = ?')->execute([$mug]);
    $answer = $place($valid);
    okApi($is($answer, 422, 'ORDER_REJECTED') && $answer['error']['details'] === ["\"Mug {$tag}\" is currently out of stock."], 'Sold out since the quote', $answer['raw']);
    $pdo->prepare('UPDATE products SET stock = 50 WHERE id = ?')->execute([$mug]);

    // ---------------------------------------------------------------- Rules of the store
    $set(['guest_checkout' => 0]);
    okApi($is($send('POST', '/quotes', $bot, $order($mugs())), 403, 'ACCOUNT_REQUIRED') && $is($place($valid), 403, 'ACCOUNT_REQUIRED') && !$send('GET', '/checkout-options', $bot)['data']['accepts_orders'], 'No guest orders when the store does not take them');
    $set(['guest_checkout' => 1, 'maintenance_mode' => 1]);
    $answer = $place($valid);
    okApi($is($answer, 503, 'STORE_CLOSED') && $lastEntry()['error_code'] === 'STORE_CLOSED', 'No orders during maintenance', $answer['raw']);
    $set(['maintenance_mode' => 0, 'antispam_orders_limit' => $orders($mug)]);
    $answer = $buy($bot, $order($mugs(), ['customer' => ['name' => 'A', 'phone' => '+8801798765432']]))[0];
    okApi($is($answer, 429, 'ORDER_LIMIT_REACHED') && str_contains($answer['headers'], 'retry-after: 1800'), 'A phone number has a limit of orders, however it is written', $answer['raw']);
    okApi($buy($bot, $order($mugs(), ['customer' => ['name' => 'A', 'phone' => '01912345678']]))[0]['status'] === 201 && $place($token(['id' => $id]))['status'] === 200, 'which affects neither others nor repeats');
    $set(['antispam_orders_limit' => 100000]);
    $slow = $key(['orders.quote'], [], 3);
    $slowId = end($clientIds);
    $statuses = array_map(fn(): int => $send('GET', '/checkout-options', $slow)['status'], range(1, 6));
    okApi($statuses === [200, 200, 200, 429, 429, 429] && (int)$one('SELECT COUNT(*) FROM api_audit_log WHERE client_id = ?', [$slowId]) === 4, 'A key has a limit of requests, and the log is not filled by going over it', $statuses);

    // ---------------------------------------------------------------- Faults
    $set(['order_number_prefix' => str_repeat('APT', 20)]);
    $answer = $place($valid);
    okApi($is($answer, 500, 'INTERNAL_ERROR') && !preg_match('/sql|column|orders/i', $answer['raw']) && $lastEntry()['detail'] === $answer['error']['message'], 'A fault says nothing about the inside', $answer['raw']);
    $set(['order_number_prefix' => 'APT']);
    okApi($place($valid)['status'] === 201, 'and the same request works once it is fixed');
    $plain = $api->handle(['method' => 'GET', 'path' => '/checkout-options', 'authorization' => "Bearer {$bot}", 'body' => '', 'ip' => '203.0.113.50', 'secure' => false]);
    okApi($plain[0] === 403 && $plain[1]['error']['code'] === 'HTTPS_REQUIRED', 'Without https it refuses, even with a valid key');
    $log = json_encode($rows('SELECT * FROM api_audit_log WHERE client_id IN (' . implode(',', $clientIds) . ')'), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    okApi(!preg_match('/Secretname|রহিমা|Hidden Road|rahima@|1798765432|' . substr($bot, 20) . '/u', $log), 'The log holds no customer details and no secrets');
    $forget();
    $before = (int)$one('SELECT COUNT(*) FROM api_audit_log');
    $statuses = array_count_values(array_map(fn(): int => $send('GET', '/checkout-options', 'jp_guess')['status'], range(1, 25)));
    okApi($statuses === [401 => 20, 429 => 5] && (int)$one('SELECT COUNT(*) FROM api_audit_log') === $before + 20, 'Guessing keys is cut off and cannot fill the log', $statuses);
    okApi($send('GET', '/checkout-options', $bot)['status'] === 200, 'while a valid key from the same address keeps working');

    $errors = '';
    foreach (glob("{$sessionDir}/server-*.log") as $file) {
        $errors .= implode('', preg_grep('/PHP (Warning|Notice|Deprecated|Fatal)/', file($file)));
    }
    okApi($errors === '', 'No PHP warnings', $errors);
} finally {
    foreach ($servers as $process) {
        proc_terminate($process);
        proc_close($process);
    }
    array_map('unlink', glob("{$sessionDir}/*"));
    rmdir($sessionDir);
    $forget();

    $in = implode(',', $products ?: [0]);
    $clientsIn = implode(',', $clientIds ?: [0]);
    $orderIds = implode(',', array_column($rows("SELECT id FROM orders WHERE order_number LIKE 'APT-%'"), 'id') ?: [0]);
    $pdo->exec("DELETE FROM email_queue WHERE (related_type = 'order' AND related_id IN ({$orderIds})) OR (related_type = 'product' AND related_id IN ({$in}))");
    $pdo->exec("DELETE FROM analytics_events WHERE order_id IN ({$orderIds})");
    $pdo->exec("DELETE FROM inventory_movements WHERE product_id IN ({$in})");
    foreach ($clientIds as $id) {
        $pdo->prepare('DELETE FROM order_requests WHERE idempotency_key LIKE ?')->execute(["api:{$id}:%"]);
        RateLimiter::clear("api:client:{$id}");
    }
    $pdo->exec("DELETE FROM orders WHERE id IN ({$orderIds})");
    $pdo->exec("DELETE FROM products WHERE id IN ({$in})");
    $pdo->prepare('DELETE FROM coupons WHERE code = ?')->execute([strtoupper($tag)]);
    $pdo->prepare('DELETE FROM shipping_methods WHERE name LIKE ?')->execute(["{$tag}%"]);
    $pdo->exec("DELETE FROM api_audit_log WHERE client_id IN ({$clientsIn}) OR (client_id IS NULL AND ip_address IN ('127.0.0.1', '::1', '203.0.113.50'))");
    $pdo->exec("DELETE FROM api_clients WHERE id IN ({$clientsIn})");
    foreach ($savedSettings as $name => $value) {
        update_setting($name, (string)$value);
        if ($value === null) {
            $pdo->prepare('DELETE FROM settings WHERE key_name = ?')->execute([$name]);
        }
    }
    FileCache::delete('settings:all');
}

echo "\nPrivate API: {$pass} passed, {$fail} failed\n";
exit($fail > 0 ? 1 : 0);
