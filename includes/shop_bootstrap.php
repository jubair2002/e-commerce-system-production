<?php
/**
 * Storefront bootstrap.
 * Reuses the admin panel's config/DB and adds a few shop-specific helpers.
 */
require_once __DIR__ . '/../config/env.php';
require_once __DIR__ . '/panel.php';
if (!defined('JP_PANEL_GUARDED')) {
    require_panel('shop');
}

require_once __DIR__ . '/traffic.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/crypto.php';
require_once __DIR__ . '/hooks.php';
require_once __DIR__ . '/catalog.php';
require_once __DIR__ . '/inventory.php';
require_once __DIR__ . '/orders.php';
require_once __DIR__ . '/mailer.php';
require_once __DIR__ . '/customer_auth.php';
require_once __DIR__ . '/images.php';
require_once __DIR__ . '/i18n_shop.php';
require_once __DIR__ . '/analytics.php';

// Silently restore customer session from remember-me token if present (never on admin panel)
if (PHP_SAPI !== 'cli' && !defined('JP_PRIVATE_API') && current_panel() !== 'admin' && function_exists('customer_remember_restore')) {
    customer_remember_restore();
}

// Mail queue processing is handled asynchronously via CLI cron (cron/process_mail_queue.php).
// Never runs during a web request to preserve visitor TTFB.

/**
 * Check maintenance mode for storefront.
 * When maintenance mode is active, the storefront is closed and displays maintenance.php.
 */
function check_storefront_maintenance(): void
{
    // The private API answers and logs this itself
    if (PHP_SAPI === 'cli' || defined('JP_PRIVATE_API') || current_panel() === 'admin') {
        return;
    }
    $script = $_SERVER['SCRIPT_NAME'] ?? '';
    if (str_contains($script, '/admin/') || basename($script) === 'maintenance.php') {
        return;
    }
    $isMaint = function_exists('setting') ? ((int)setting('maintenance_mode', '0') === 1) : false;
    $preview = !empty($_GET['preview_maintenance']);
    if (!$isMaint && !$preview) {
        return;
    }

    if (str_starts_with($_SERVER['REQUEST_URI'] ?? '', '/api/') || str_contains($script, '/api/')) {
        http_response_code(503);
        header('Content-Type: application/json');
        echo json_encode(['error' => 'Store is currently under scheduled maintenance.']);
        exit;
    }

    require __DIR__ . '/../storefront/errors/maintenance.php';
    exit;
}
check_storefront_maintenance();

/**
 * Build a URL relative to the storefront (project root).
 * Acts as a backward-compatible shim mapping legacy file names to central route().
 */
if (!function_exists('shop_url')) {
    function shop_url(string $path = ''): string
    {
        if ($path === '' || $path === '/') {
            return BASE_URL;
        }

        static $legacyMap = [
            'shop.php'                => 'shop',
            'category.php'            => 'category',
            'product.php'             => 'product',
            'cart.php'                => 'cart',
            'checkout.php'            => 'checkout',
            'order_confirmation.php'  => 'order_confirmation',
            'track.php'               => 'track',
            'login.php'               => 'login',
            'register.php'            => 'register',
            'logout.php'              => 'logout',
            'forgot_password.php'     => 'forgot_password',
            'reset_password.php'      => 'reset_password',
            'verify_email.php'        => 'verify_email',
            'resend_verification.php' => 'resend_verification',
            'maintenance.php'         => 'maintenance',
            '404.php'                 => '404',
            'sitemap.php'             => 'sitemap',
        ];

        $cleanPath = ltrim($path, '/');
        $parts = explode('?', $cleanPath, 2);
        $file = $parts[0];
        $queryString = $parts[1] ?? '';

        if (isset($legacyMap[$file])) {
            $params = [];
            if ($queryString !== '') {
                parse_str($queryString, $params);
            }
            return route($legacyMap[$file], $params);
        }

        return BASE_URL . $cleanPath;
    }
}

/** Ensure categories.parent_id column exists (self-healing for legacy DBs). */
function ensure_category_parent_column(): void
{
    static $checked = false;
    if ($checked) return;
    $checked = true;
    try {
        $col = db()->query("SHOW COLUMNS FROM categories LIKE 'parent_id'")->fetch();
        if (!$col) {
            db()->exec("ALTER TABLE `categories` ADD COLUMN `parent_id` INT NULL DEFAULT NULL AFTER `id`, ADD INDEX `idx_categories_parent` (`parent_id`)");
        }
    } catch (Throwable $e) {}
}

/** Active category list for the navbar (cached 15 min). */
function shop_active_categories(): array
{
    return FileCache::remember('categories:tree', 900, function () {
        try {
            ensure_category_parent_column();
            return db()->query(
                "SELECT id, parent_id, name, slug FROM categories
                 WHERE status = 'active'
                 ORDER BY name ASC"
            )->fetchAll() ?: [];
        } catch (Throwable $e) {
            return [];
        }
    });
}

/** Active category tree (top-level categories with nested 'children' subcategories). */
function shop_category_tree(): array
{
    $flat = shop_active_categories();
    if (!$flat) return [];
    $byId = [];
    foreach ($flat as $c) {
        $c['children'] = [];
        $byId[(int)$c['id']] = $c;
    }
    $tree = [];
    foreach ($byId as $cid => $c) {
        $pid = !empty($c['parent_id']) ? (int)$c['parent_id'] : 0;
        if ($pid > 0 && isset($byId[$pid])) {
            $byId[$pid]['children'][] = &$byId[$cid];
        } else {
            $tree[] = &$byId[$cid];
        }
    }
    return $tree;
}

/** Effective price for a product (sale_price if set, otherwise price). */
function product_effective_price(array $p): float
{
    if (isset($p['sale_price']) && $p['sale_price'] !== null
        && (float)$p['sale_price'] > 0) {
        return (float)$p['sale_price'];
    }
    return (float)($p['price'] ?? 0);
}

/** True if the product is on sale. */
function product_is_on_sale(array $p): bool
{
    return isset($p['sale_price']) && $p['sale_price'] !== null
        && (float)$p['sale_price'] > 0
        && (float)$p['sale_price'] < (float)($p['price'] ?? 0);
}

/** % off for a sale product. */
function product_discount_percent(array $p): int
{
    if (!product_is_on_sale($p)) return 0;
    $price = (float)$p['price'];
    $sale  = (float)$p['sale_price'];
    return (int) round((($price - $sale) / $price) * 100);
}

// ----------------------------------------------------------------
// Shopping cart (session-based, variant-aware)
// Cart shape: $_SESSION['cart'] = ["productId:variantId" => quantity, ...]
// where variantId is 0 for simple products.
// ----------------------------------------------------------------

/**
 * Build a normalized cart key string: "productId:variantId" (0 for simple products).
 */
function cart_key(int $productId, ?int $variantId = null): string
{
    $vid = ($variantId !== null && $variantId > 0) ? $variantId : 0;
    return "{$productId}:{$vid}";
}

/**
 * Parse a cart key back into product_id and optional variant_id (null if 0).
 */
function cart_parse_key(string $key): array
{
    $parts = explode(':', (string)$key, 2);
    $pid   = (int)($parts[0] ?? 0);
    $vid   = isset($parts[1]) ? (int)$parts[1] : 0;
    return [
        'product_id' => $pid,
        'variant_id' => ($vid > 0 ? $vid : null),
    ];
}

function cart_db_token(): string
{
    if (!empty($_COOKIE['jp_cart_tok']) && preg_match('/^[a-f0-9]{32,64}$/', (string)$_COOKIE['jp_cart_tok'])) {
        return (string)$_COOKIE['jp_cart_tok'];
    }
    $tok = bin2hex(random_bytes(24));
    if (PHP_SAPI !== 'cli' && !headers_sent()) {
        setcookie('jp_cart_tok', $tok, [
            'expires'  => time() + 30 * 86400,
            'path'     => '/',
            'secure'   => function_exists('is_https') ? is_https() : false,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }
    $_COOKIE['jp_cart_tok'] = $tok;
    return $tok;
}

function cart_persist_db(): void
{
    try {
        $tok = cart_db_token();
        $cid = !empty($_SESSION['customer']['id']) ? (int)$_SESSION['customer']['id'] : null;
        $json = json_encode($_SESSION['cart'] ?? []);
        db()->prepare(
            "INSERT INTO customer_carts (customer_id, session_token, cart_json)
             VALUES (:cid, :tok, :json)
             ON DUPLICATE KEY UPDATE customer_id = COALESCE(:cid2, customer_id), cart_json = :json2, updated_at = NOW()"
        )->execute([':cid' => $cid, ':tok' => $tok, ':json' => $json, ':cid2' => $cid, ':json2' => $json]);
    } catch (Throwable $e) {
        // A stale saved copy brings removed items back, so leave a trace
        error_log('cart_persist_db failed: ' . $e->getMessage());
    }
}

function cart_restore_db(): void
{
    if (!empty($_SESSION['cart'])) {
        return;
    }
    try {
        $cid = !empty($_SESSION['customer']['id']) ? (int)$_SESSION['customer']['id'] : null;
        $tok = $_COOKIE['jp_cart_tok'] ?? '';
        $row = null;
        if ($cid !== null) {
            $st = db()->prepare('SELECT cart_json FROM customer_carts WHERE customer_id = :cid ORDER BY updated_at DESC LIMIT 1');
            $st->execute([':cid' => $cid]);
            $row = $st->fetchColumn();
        }
        if (!$row && $tok !== '' && preg_match('/^[a-f0-9]{32,64}$/', (string)$tok)) {
            $st = db()->prepare('SELECT cart_json FROM customer_carts WHERE session_token = :tok LIMIT 1');
            $st->execute([':tok' => $tok]);
            $row = $st->fetchColumn();
        }
        if (is_string($row) && $row !== '') {
            $decoded = json_decode($row, true);
            if (is_array($decoded) && !empty($decoded)) {
                $_SESSION['cart'] = $decoded;
            }
        }
    } catch (Throwable $e) {
    }
}

/**
 * One-time migration for legacy session carts [pid => qty] to ["pid:0" => qty].
 */
function cart_migrate(): void
{
    cart_restore_db();
    if (!isset($_SESSION['cart']) || !is_array($_SESSION['cart'])) {
        return;
    }
    $newCart = [];
    foreach ($_SESSION['cart'] as $k => $qty) {
        $k = (string)$k;
        $q = max(1, (int)$qty);
        if (!str_contains($k, ':')) {
            $newCart[$k . ':0'] = $q;
        } else {
            $newCart[$k] = $q;
        }
    }
    $_SESSION['cart'] = $newCart;
}

/**
 * Add or increment an item in the cart.
 * Supports signatures:
 *   cart_add($productId, $variantId, $qty)
 *   cart_add($productId, $qty, $variantId)
 * Returns updated line quantity.
 */
function cart_add(int $productId, $arg2 = 1, $arg3 = null): int
{
    cart_migrate();
    $_SESSION['cart'] = $_SESSION['cart'] ?? [];

    $product = product_get($productId);
    $isVariable = ($product && ($product['product_type'] ?? '') === 'variable');

    $variantId = null;
    $qty = 1;

    if ($isVariable) {
        $v2 = ($arg2 !== null && is_numeric($arg2) && (int)$arg2 > 0) ? variant_get((int)$arg2) : null;
        $isV2 = ($v2 && (int)($v2['product_id'] ?? 0) === $productId);

        $v3 = ($arg3 !== null && is_numeric($arg3) && (int)$arg3 > 0) ? variant_get((int)$arg3) : null;
        $isV3 = ($v3 && (int)($v3['product_id'] ?? 0) === $productId);

        if ($isV2 && !$isV3) {
            // cart_add($productId, $variantId, $qty)
            $variantId = (int)$v2['id'];
            $qty = ($arg3 !== null && is_numeric($arg3)) ? max(1, (int)$arg3) : 1;
        } elseif ($isV3 && !$isV2) {
            // cart_add($productId, $qty, $variantId)
            $variantId = (int)$v3['id'];
            $qty = ($arg2 !== null && is_numeric($arg2)) ? max(1, (int)$arg2) : 1;
        } elseif ($isV2 && $isV3) {
            // Both IDs happen to belong to variants of this product. Standard convention ($pid, $variantId, $qty)
            $variantId = (int)$v2['id'];
            $qty = max(1, (int)$arg3);
        } else {
            // Neither belongs to this product.
            if ($arg3 !== null && is_numeric($arg3)) {
                if ($arg2 === null || (int)$arg2 <= 0) {
                    $variantId = null;
                    $qty = max(1, (int)$arg3);
                } else {
                    $variantId = (int)$arg2;
                    $qty = max(1, (int)$arg3);
                }
            } else {
                $variantId = null;
                $qty = ($arg2 !== null && is_numeric($arg2)) ? max(1, (int)$arg2) : 1;
            }
        }
    } else {
        $variantId = null;
        if ($arg3 !== null && is_numeric($arg3)) {
            $qty = max(1, (int)$arg3);
        } elseif ($arg2 !== null && is_numeric($arg2)) {
            $qty = max(1, (int)$arg2);
        } else {
            $qty = 1;
        }
    }

    $key = cart_key($productId, $variantId);
    $current = (int)($_SESSION['cart'][$key] ?? 0);
    $newQty = $current + $qty;

    // Defense-in-depth: cap to available stock
    $avail = ($variantId !== null)
        ? variant_available_qty(variant_get($variantId) ?: [], $product)
        : product_available_qty($productId);
    if ($avail > 0 && $newQty > $avail) {
        $newQty = $avail;
    }

    $_SESSION['cart'][$key] = $newQty;
    cart_persist_db();

    hook_fire('cart.added', [
        'product_id' => $productId,
        'variant_id' => $variantId,
        'qty'        => $qty,
        'cart_key'   => $key,
    ]);

    return $newQty;
}

/**
 * Set quantity for an item.
 * Supports:
 *   cart_set('12:55', 3)
 *   cart_set(12, 3, 55)
 */
function cart_set($keyOrPid, int $qty, ?int $variantId = null): void
{
    cart_migrate();
    $_SESSION['cart'] = $_SESSION['cart'] ?? [];

    if (is_string($keyOrPid) && (str_contains($keyOrPid, ':') || !is_numeric($keyOrPid))) {
        $key = $keyOrPid;
    } else {
        $key = cart_key((int)$keyOrPid, $variantId);
    }

    if ($qty <= 0) {
        unset($_SESSION['cart'][$key]);
    } else {
        $_SESSION['cart'][$key] = $qty;
    }
    cart_persist_db();
}

/** Alias for setting by key */
function cart_set_key(string $key, int $qty): void
{
    cart_set($key, $qty);
}

/**
 * Remove an item from the cart.
 * Supports:
 *   cart_remove('12:55')
 *   cart_remove(12, 55)
 */
function cart_remove($keyOrPid, ?int $variantId = null): void
{
    cart_migrate();
    if (is_string($keyOrPid) && (str_contains($keyOrPid, ':') || !is_numeric($keyOrPid))) {
        $key = $keyOrPid;
    } else {
        $key = cart_key((int)$keyOrPid, $variantId);
    }

    $parsed = cart_parse_key($key);
    unset($_SESSION['cart'][$key]);
    // Without this, emptying the cart restores the old saved copy (see cart_restore_db)
    cart_persist_db();

    hook_fire('cart.removed', [
        'product_id' => $parsed['product_id'],
        'variant_id' => $parsed['variant_id'],
        'cart_key'   => $key,
    ]);
}

/** Alias for removing by key */
function cart_remove_key(string $key): void
{
    cart_remove($key);
}

/** Wipe the cart, including the saved copy that would otherwise be restored */
function cart_clear(): void
{
    $_SESSION['cart'] = [];
    cart_persist_db();
}

/**
 * Undo a removal: put back lines the shopper just removed, in their original order.
 * Lines still in the cart keep their current quantity. cart_load() then applies the
 * usual availability and stock checks.
 *
 * @param array $lines ["productId:variantId" => qty] as the cart was before the removal
 */
function cart_undo_remove(array $lines): void
{
    $current = cart_raw();
    $merged = [];
    foreach (array_slice($lines, 0, 200, true) as $key => $qty) {
        $key = (string)$key;
        if (preg_match('/^[1-9]\d*:\d+$/', $key) && (int)$qty > 0) {
            $merged[$key] = $current[$key] ?? min((int)$qty, 9999);
        }
    }
    $_SESSION['cart'] = $merged + $current;
    cart_persist_db();
}

/** Return raw cart array ["productId:variantId" => qty] */
function cart_raw(): array
{
    cart_migrate();
    return $_SESSION['cart'] ?? [];
}

/** Total number of items in the cart (sum of quantities) */
function cart_count(): int
{
    return array_sum(cart_raw());
}

/**
 * Check and price cart lines against the database. Does not touch the session, so it
 * also works for callers that are not a shopper's browser.
 *
 * @param array $quantities ["productId:variantId" => qty]
 * @return array [
 *   'items'    => [
 *      ['cart_key' => '12:5', 'product_id' => 12, 'variant_id' => 5,
 *       'product' => row, 'variant' => row|null,
 *       'qty' => n, 'unit_price' => x, 'line_total' => y, 'available_qty' => a,
 *       'product_name' => str, 'variant_label' => str, 'sku' => str, 'image' => str], ...
 *   ],
 *   'subtotal'   => float,
 *   'alerts'     => string[], // lines that were dropped or reduced, and why
 *   'quantities' => array,    // $quantities without the dropped lines, reduced to what is available
 * ]
 */
function cart_price_items(array $quantities): array
{
    $parsedItems = [];
    $pids = [];
    $vids = [];

    foreach ($quantities as $cartKey => $qty) {
        $parsed = cart_parse_key((string)$cartKey);
        $pid    = $parsed['product_id'];
        $vid    = $parsed['variant_id'];
        $qty    = (int)$qty;

        if ($qty < 1 || $pid <= 0) {
            unset($quantities[$cartKey]);
            continue;
        }

        $parsedItems[] = [
            'cart_key'   => (string)$cartKey,
            'product_id' => $pid,
            'variant_id' => $vid,
            'qty'        => $qty,
        ];
        $pids[] = $pid;
        if ($vid !== null && $vid > 0) {
            $vids[] = $vid;
        }
    }

    if (!$parsedItems) {
        return ['items' => [], 'subtotal' => 0.0, 'alerts' => [], 'quantities' => []];
    }

    $pids = array_values(array_unique($pids));
    $vids = array_values(array_unique($vids));

    // Batch fetch all products in cart (1 query)
    $productsById = [];
    if ($pids) {
        $inP = implode(',', array_fill(0, count($pids), '?'));
        $stP = db()->prepare("SELECT p.*, v.status AS vendor_status FROM products p LEFT JOIN vendors v ON v.id = p.vendor_id WHERE p.id IN ($inP)");
        $stP->execute($pids);
        foreach ($stP->fetchAll() as $p) {
            $productsById[(int)$p['id']] = $p;
        }
    }

    // Batch fetch all variants in cart (max 2 queries total)
    $variantsById = [];
    if ($vids) {
        $inV = implode(',', array_fill(0, count($vids), '?'));
        $stV = db()->prepare("SELECT * FROM product_variants WHERE id IN ($inV)");
        $stV->execute($vids);
        foreach ($stV->fetchAll() as $v) {
            $v['id'] = (int)$v['id'];
            $v['product_id'] = (int)$v['product_id'];
            $v['stock'] = (int)$v['stock'];
            $v['option_value_ids'] = [];
            $v['label_parts'] = [];
            $variantsById[$v['id']] = $v;
        }

        // Batch fetch all variant value labels
        $stVal = db()->prepare(
            "SELECT pvv.variant_id, pvv.option_id, pvv.option_value_id,
                    po.name AS option_name, pov.value AS option_value
             FROM product_variant_values pvv
             JOIN product_options po ON po.id = pvv.option_id
             JOIN product_option_values pov ON pov.id = pvv.option_value_id
             WHERE pvv.variant_id IN ($inV)
             ORDER BY pvv.variant_id, po.position ASC, po.id ASC"
        );
        $stVal->execute($vids);
        foreach ($stVal->fetchAll() as $r) {
            $vid = (int)$r['variant_id'];
            if (isset($variantsById[$vid])) {
                $oid  = (int)$r['option_id'];
                $ovid = (int)$r['option_value_id'];
                $variantsById[$vid]['option_value_ids'][$oid] = $ovid;
                $variantsById[$vid]['label_parts'][] = $r['option_name'] . ': ' . $r['option_value'];
            }
        }
        foreach ($variantsById as &$vRef) {
            $vRef['label'] = !empty($vRef['label_parts'])
                ? implode(' / ', $vRef['label_parts'])
                : ($vRef['sku'] ?: 'Default');
            unset($vRef['label_parts']);
        }
        unset($vRef);
    }

    $items    = [];
    $subtotal = 0.0;
    $alerts   = [];

    foreach ($parsedItems as $itemMeta) {
        $cartKey = $itemMeta['cart_key'];
        $pid     = $itemMeta['product_id'];
        $vid     = $itemMeta['variant_id'];
        $qty     = $itemMeta['qty'];

        $product = $productsById[$pid] ?? null;
        if (!product_is_publicly_visible($product)) {
            unset($quantities[$cartKey]);
            $alerts[] = 'An item in your cart is no longer available and was removed.';
            continue;
        }

        // Variable product validation
        if (($product['product_type'] ?? 'simple') === 'variable') {
            if ($vid === null || $vid <= 0) {
                unset($quantities[$cartKey]);
                $alerts[] = '"' . $product['name'] . '" requires an option selection and was removed.';
                continue;
            }
            $variant = $variantsById[$vid] ?? null;
            if (!$variant || (int)$variant['product_id'] !== $pid || $variant['status'] !== 'active') {
                unset($quantities[$cartKey]);
                $alerts[] = 'The selected combination for "' . $product['name'] . '" is no longer available and was removed.';
                continue;
            }
        } else {
            $variant = null;
        }

        // Available quantity check
        $availQty = ($variant !== null)
            ? variant_available_qty($variant, $product)
            : product_available_qty($pid);

        if ($availQty <= 0) {
            unset($quantities[$cartKey]);
            $label = $product['name'] . ($variant ? ' (' . $variant['label'] . ')' : '');
            $alerts[] = '"' . $label . '" is currently out of stock and was removed from your cart.';
            continue;
        }

        if ($qty > $availQty) {
            $qty = $availQty;
            $quantities[$cartKey] = $qty;
            $label = $product['name'] . ($variant ? ' (' . $variant['label'] . ')' : '');
            $alerts[] = 'Only ' . $availQty . ' units of "' . $label . '" are available. Cart quantity updated.';
        }

        $unitPrice = ($variant !== null)
            ? variant_effective_price($variant, $product)
            : product_effective_price($product);

        $lineTotal = round($unitPrice * $qty, 2);
        $subtotal += $lineTotal;

        $items[] = [
            'cart_key'       => (string)$cartKey,
            'product_id'     => $pid,
            'variant_id'     => $vid,
            'product'        => $product,
            'variant'        => $variant,
            'qty'            => $qty,
            'unit_price'     => $unitPrice,
            'line_total'     => $lineTotal,
            'available_qty'  => $availQty,
            'product_name'   => $product['name'],
            'variant_label'  => $variant ? $variant['label'] : '',
            'sku'            => $variant ? ($variant['sku'] ?: $product['sku']) : $product['sku'],
            'image'          => ($variant && $variant['image']) ? $variant['image'] : $product['image'],
        ];
    }

    $subtotal = round($subtotal, 2);

    return [
        'items'      => $items,
        'subtotal'   => $subtotal,
        'alerts'     => $alerts,
        'quantities' => $quantities,
    ];
}

/**
 * The shopper's cart with fresh product and variant data directly from DB.
 * Revalidates stock and prices on every call to prevent overselling, and drops or
 * reduces lines in the session to match.
 *
 * Returns 'items', 'subtotal' and 'alerts' of cart_price_items(), and 'warnings', an alias of 'alerts'.
 */
function cart_load(bool $forceReload = false): array
{
    static $staticMemo = null;
    static $staticMemoHash = null;

    $rawCart = cart_raw();
    if (!$rawCart) {
        $staticMemo = null;
        $staticMemoHash = null;
        return ['items' => [], 'subtotal' => 0.0, 'alerts' => [], 'warnings' => []];
    }

    $cartHash = md5(serialize($rawCart));
    if (!$forceReload && $staticMemo !== null && $staticMemoHash === $cartHash) {
        return $staticMemo;
    }

    $priced = cart_price_items($rawCart);
    $_SESSION['cart'] = $priced['quantities'];

    // Lines were dropped or reduced above: save that too, or they come back later
    if ($priced['alerts']) {
        cart_persist_db();
    }

    $staticMemo = [
        'items'    => $priced['items'],
        'subtotal' => $priced['subtotal'],
        'alerts'   => $priced['alerts'],
        'warnings' => $priced['alerts'],
    ];
    $staticMemoHash = $cartHash;

    return $staticMemo;
}

/**
 * Quantity control shared by the cart drawer and the cart page.
 */
function cart_stepper_html(array $item): string
{
    $qty  = (int)$item['qty'];
    $max  = max(1, (int)$item['available_qty']);
    $name = htmlspecialchars((string)$item['product_name'], ENT_QUOTES, 'UTF-8');
    $key  = htmlspecialchars((string)$item['cart_key'], ENT_QUOTES, 'UTF-8');

    return '<div class="cart-stepper">'
        . '<button type="button" class="cart-stepper-btn" data-cart-step="-1" aria-label="Decrease quantity of ' . $name . '"' . ($qty <= 1 ? ' disabled' : '') . '><i class="zmdi zmdi-minus"></i></button>'
        . '<input class="cart-stepper-input" data-cart-qty type="number" inputmode="numeric" name="qty[' . $key . ']" value="' . $qty . '" min="1" max="' . $max . '" aria-label="Quantity of ' . $name . '">'
        . '<button type="button" class="cart-stepper-btn" data-cart-step="1" aria-label="Increase quantity of ' . $name . '"' . ($qty >= $max ? ' disabled' : '') . '><i class="zmdi zmdi-plus"></i></button>'
        . '</div>';
}

/**
 * Render the slide-out mini-cart drawer content for Cozastore.
 */
function coza_render_mini_cart(array $cart, bool $showAlerts = false): string
{
    $items = $cart['items'] ?? [];
    $subtotal = (float)($cart['subtotal'] ?? 0.0);
    $alerts = $showAlerts ? ($cart['alerts'] ?? []) : [];

    ob_start();
    foreach ($alerts as $alert): ?>
        <p class="jp-cart-alert"><?= htmlspecialchars($alert, ENT_QUOTES, 'UTF-8') ?></p>
    <?php endforeach;
    if (empty($items)): ?>
        <div class="jp-cart-empty">
            <i class="zmdi zmdi-shopping-cart-plus"></i>
            <p>Your cart is empty.</p>
            <a href="<?= htmlspecialchars(route('shop'), ENT_QUOTES, 'UTF-8') ?>" class="jp-cart-btn jp-cart-btn-main">Start Shopping</a>
        </div>
    <?php else: ?>
        <ul class="jp-cart-lines" id="cozaMiniCartList">
            <?php foreach ($items as $item):
                $name = htmlspecialchars((string)$item['product_name'], ENT_QUOTES, 'UTF-8');
                $slug = (string)($item['product']['slug'] ?? '');
                $pUrl = htmlspecialchars($slug !== '' ? route('product', ['slug' => $slug]) : route('cart'), ENT_QUOTES, 'UTF-8');
                $pImg = product_image_url($item['image'] ?? null, 'thumbnail', (int)$item['product_id']);
            ?>
                <li class="jp-cart-line" data-cart-row="<?= htmlspecialchars((string)$item['cart_key'], ENT_QUOTES, 'UTF-8') ?>" data-cart-name="<?= $name ?>">
                    <a href="<?= $pUrl ?>" class="jp-cart-thumb" tabindex="-1" aria-hidden="true">
                        <img src="<?= htmlspecialchars($pImg, ENT_QUOTES, 'UTF-8') ?>" alt="" width="64" height="64">
                    </a>
                    <div class="jp-cart-info">
                        <a href="<?= $pUrl ?>" class="jp-cart-name"><?= $name ?></a>
                        <?php if (!empty($item['variant_label'])): ?>
                            <span class="jp-cart-variant"><?= htmlspecialchars($item['variant_label'], ENT_QUOTES, 'UTF-8') ?></span>
                        <?php endif; ?>
                        <div class="jp-cart-controls">
                            <?= cart_stepper_html($item) ?>
                            <strong class="jp-cart-price"><?= price((float)$item['line_total']) ?></strong>
                        </div>
                    </div>
                    <button type="button" class="jp-cart-remove" data-cart-remove aria-label="Remove <?= $name ?>" title="Remove">
                        <i class="zmdi zmdi-delete"></i>
                    </button>
                </li>
            <?php endforeach; ?>
        </ul>

        <div class="jp-cart-foot">
            <div class="jp-cart-subtotal">
                <span>Subtotal</span>
                <strong id="cozaMiniCartTotal"><?= price($subtotal) ?></strong>
            </div>
            <a href="<?= htmlspecialchars(route('checkout'), ENT_QUOTES, 'UTF-8') ?>" class="jp-cart-btn jp-cart-btn-main" data-cart-go>Checkout</a>
            <a href="<?= htmlspecialchars(route('cart'), ENT_QUOTES, 'UTF-8') ?>" class="jp-cart-btn" data-cart-go>View Cart</a>
        </div>
    <?php endif;
    return ob_get_clean();
}

/**
 * Render the cart page body: lines, coupon box and order summary.
 * Used for the full page and for every live update, so the two never disagree.
 */
function coza_render_cart_page(array $cart, bool $showAlerts = false): string
{
    $shippingMethods = [];
    try {
        $shippingMethods = db()->query(
            "SELECT * FROM shipping_methods WHERE status = 'active' ORDER BY position ASC, id ASC"
        )->fetchAll();
    } catch (Throwable $e) {
        $shippingMethods = [];
    }

    $selectedShippingId = isset($_SESSION['shipping_method_id']) ? (int)$_SESSION['shipping_method_id'] : ($shippingMethods[0]['id'] ?? null);
    $totals = cart_totals($cart, $selectedShippingId, $_SESSION['applied_coupon'] ?? null, 'cod');
    $alerts = $showAlerts ? ($cart['alerts'] ?? []) : [];

    $freeShippingThreshold = null;
    foreach ($shippingMethods as $sm) {
        if ($sm['free_over'] !== null && (float)$sm['free_over'] > 0) {
            if ($freeShippingThreshold === null || (float)$sm['free_over'] < $freeShippingThreshold) {
                $freeShippingThreshold = (float)$sm['free_over'];
            }
        }
    }

    ob_start();
    include __DIR__ . '/partials/cart_page.php';
    return ob_get_clean();
}

/**
 * Cart state returned by every cart request made from a page.
 * Holds rendered HTML only: product rows carry buying costs and must not leave the server.
 */
function cart_live_state(array $cart, bool $withPage): array
{
    $state = [
        'cart_count'   => cart_count(),
        'subtotal'     => $cart['subtotal'],
        'subtotal_fmt' => price($cart['subtotal']),
        'alerts'       => $cart['alerts'],
        'coza_html'    => coza_render_mini_cart($cart),
    ];
    if ($withPage) {
        $state['page_html'] = coza_render_cart_page($cart);
    }
    return $state;
}

/** What the "Added to your cart" pop-up shows about the product that was just added. */
function cart_added_state(array $cart, string $cartKey, int $qty): array
{
    foreach ($cart['items'] as $item) {
        if ($item['cart_key'] === $cartKey) {
            return ['added' => [
                'name'    => (string)$item['product_name'],
                'variant' => (string)($item['variant_label'] ?? ''),
                'image'   => product_image_url($item['image'] ?? null, 'thumbnail', (int)$item['product_id']),
                'qty'     => $qty,
                'price'   => price((float)$item['unit_price'] * $qty),
            ]];
        }
    }
    return [];
}

/**
 * Validate coupon code against coupons table.
 *
 * @param string $code
 * @param float $subtotal
 * @return array ['valid' => bool, 'coupon' => ?array, 'discount' => float, 'error' => ?string]
 */
function coupon_validate(string $code, float $subtotal): array
{
    $code = strtoupper(trim($code));
    if ($code === '') {
        return ['valid' => false, 'coupon' => null, 'discount' => 0.0, 'error' => 'Please enter a coupon code.'];
    }

    try {
        $stmt = db()->prepare("SELECT * FROM coupons WHERE UPPER(code) = :c LIMIT 1");
        $stmt->execute([':c' => $code]);
        $coupon = $stmt->fetch();

        if (!$coupon || $coupon['status'] !== 'active') {
            return ['valid' => false, 'coupon' => null, 'discount' => 0.0, 'error' => 'Invalid or inactive coupon code.'];
        }

        $now = time();
        if (!empty($coupon['starts_at']) && strtotime($coupon['starts_at']) > $now) {
            return ['valid' => false, 'coupon' => null, 'discount' => 0.0, 'error' => 'This coupon is not active yet.'];
        }

        if (!empty($coupon['expires_at']) && strtotime($coupon['expires_at']) < $now) {
            return ['valid' => false, 'coupon' => null, 'discount' => 0.0, 'error' => 'This coupon has expired.'];
        }

        if ($coupon['usage_limit'] !== null && (int)$coupon['usage_limit'] > 0 && (int)$coupon['used_count'] >= (int)$coupon['usage_limit']) {
            return ['valid' => false, 'coupon' => null, 'discount' => 0.0, 'error' => 'This coupon has reached its maximum usage limit.'];
        }

        $minSubtotal = (float)($coupon['min_subtotal'] ?? 0);
        if ($subtotal < $minSubtotal) {
            return [
                'valid'    => false,
                'coupon'   => null,
                'discount' => 0.0,
                'error'    => 'Minimum order amount for this coupon is ' . format_price($minSubtotal) . '.',
            ];
        }

        $val = (float)$coupon['value'];
        $discount = 0.0;
        if ($coupon['type'] === 'percent') {
            $discount = round($subtotal * ($val / 100), 2);
            if ($coupon['max_discount'] !== null && (float)$coupon['max_discount'] > 0) {
                $discount = min($discount, (float)$coupon['max_discount']);
            }
        } else {
            // Fixed discount
            $discount = min($val, $subtotal);
        }

        $discount = round($discount, 2);

        return [
            'valid'    => true,
            'coupon'   => $coupon,
            'discount' => $discount,
            'error'    => null,
        ];
    } catch (Throwable $e) {
        return ['valid' => false, 'coupon' => null, 'discount' => 0.0, 'error' => 'Coupon lookup error.'];
    }
}

/**
 * Calculate cart totals: subtotal, coupon discount, shipping fee, COD fee, and grand total.
 */
function cart_totals(
    array $cart,
    ?int $shippingMethodId = null,
    ?string $couponCode = null,
    string $paymentMethod = 'cod'
): array {
    $subtotal = (float)($cart['subtotal'] ?? 0.0);
    $discount = 0.0;
    $coupon = null;
    $couponError = null;

    if (!empty($couponCode)) {
        $cRes = coupon_validate($couponCode, $subtotal);
        if ($cRes['valid']) {
            $coupon = $cRes['coupon'];
            $discount = $cRes['discount'];
        } else {
            $couponError = $cRes['error'];
        }
    }

    $discountedSubtotal = max(0.0, round($subtotal - $discount, 2));

    // Shipping methods from DB
    $shippingMethod = null;
    $shippingFee = 0.0;

    try {
        $methods = db()->query(
            "SELECT * FROM shipping_methods WHERE status = 'active' ORDER BY position ASC, id ASC"
        )->fetchAll();

        if ($methods) {
            if ($shippingMethodId !== null) {
                foreach ($methods as $m) {
                    if ((int)$m['id'] === $shippingMethodId) {
                        $shippingMethod = $m;
                        break;
                    }
                }
            }
            if (!$shippingMethod) {
                $shippingMethod = $methods[0];
            }

            $shippingFee = (float)$shippingMethod['cost'];
            // Free shipping threshold crossing computed on subtotal AFTER discount
            if ($shippingMethod['free_over'] !== null && (float)$shippingMethod['free_over'] > 0) {
                if ($discountedSubtotal >= (float)$shippingMethod['free_over']) {
                    $shippingFee = 0.0;
                }
            }
        }
    } catch (Throwable $e) {
        $shippingFee = (float)setting('shipping_fee', '0');
    }

    // COD fee
    $codFee = 0.0;
    if ($paymentMethod === 'cod') {
        $codEnabled = (int)setting('cod_enabled', '1') === 1;
        if ($codEnabled) {
            $codFee = (float)setting('cod_fee', '0.00');
        }
    }

    $total = round($discountedSubtotal + $shippingFee + $codFee, 2);

    return [
        'subtotal'            => $subtotal,
        'discount'            => $discount,
        'discounted_subtotal' => $discountedSubtotal,
        'coupon'              => $coupon,
        'coupon_error'        => $couponError,
        'shipping_method'     => $shippingMethod,
        'shipping_fee'        => $shippingFee,
        'cod_fee'             => $codFee,
        'total'               => $total,
    ];
}

/** Generate a unique order number with prefix setting e.g. ORD-202605-0007 */
function generate_order_number(): string
{
    $prefix = setting('order_number_prefix', 'ORD');
    if ($prefix === '') $prefix = 'ORD';
    $monthPrefix = $prefix . '-' . date('Ym') . '-';

    try {
        $stmt = db()->prepare(
            "SELECT order_number FROM orders
             WHERE order_number LIKE :p
             ORDER BY id DESC LIMIT 1"
        );
        $stmt->execute([':p' => $monthPrefix . '%']);
        $last = $stmt->fetchColumn();
        $nextNum = 1;
        if ($last && preg_match('/-(\d+)$/', $last, $m)) {
            $nextNum = (int)$m[1] + 1;
        }
        return $monthPrefix . str_pad((string)$nextNum, 4, '0', STR_PAD_LEFT);
    } catch (Throwable $e) {
        return $monthPrefix . strtoupper(bin2hex(random_bytes(2)));
    }
}

