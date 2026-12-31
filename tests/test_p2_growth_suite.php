<?php
/**
 * P2 Growth & Usability Test Suite (P2.1 - P2.17).
 */

declare(strict_types=1);

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}

ob_start();
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/shop_bootstrap.php';
require_once __DIR__ . '/../includes/inventory.php';

$pass = 0;
$fail = 0;
function okP2(bool $cond, string $label): void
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

// P2.1 SEO
$robots = (string)file_get_contents(__DIR__ . '/../robots.txt');
okP2(str_contains($robots, 'https://jinishpotro.store/sitemap.xml'), 'robots.txt uses https sitemap URL');

$sitemapSrc = (string)file_get_contents(__DIR__ . '/../storefront/seo/sitemap.php');
okP2(str_contains($sitemapSrc, "'product/'") && str_contains($sitemapSrc, "'category/'"), 'sitemap.php emits clean URLs');

$headSrc = (string)file_get_contents(__DIR__ . '/../includes/layout/coza/head.php');
okP2(str_contains($headSrc, 'rel="canonical"') && str_contains($headSrc, 'og:title'), 'head.php includes canonical and Open Graph tags');

// P2.4 CSP Report-Only
$cfgSrc = (string)file_get_contents(__DIR__ . '/../config/config.php');
okP2(str_contains($cfgSrc, 'Content-Security-Policy-Report-Only:'), 'config.php emits CSP Report-Only header');

// P2.10 Persistent DB Cart
$tok = bin2hex(random_bytes(16));
$_COOKIE['jp_cart_tok'] = $tok;
$_SESSION['cart'] = ['999:0' => 2];
cart_persist_db();
$_SESSION['cart'] = [];
cart_restore_db();
okP2(($_SESSION['cart']['999:0'] ?? 0) === 2, 'Persistent DB cart saves and restores across empty session');

// Removed items must not come back from the saved copy
$_SESSION['cart'] = ['999:0' => 2, '998:0' => 1];
cart_persist_db();
cart_remove('999:0');
cart_remove('998:0');
okP2(cart_raw() === [], 'Removing the last cart item leaves the cart empty');
$_SESSION['cart'] = ['999:0' => 2];
cart_persist_db();
cart_clear();
unset($_SESSION['cart']);
okP2(cart_raw() === [], 'Cleared cart stays empty in a new session');
$_SESSION['cart'] = ['998:0' => 4];
cart_undo_remove(['999:0' => 2, '998:0' => 1, 'bad key' => 5, '997:0' => 0]);
okP2(cart_raw() === ['999:0' => 2, '998:0' => 4], 'Undo restores order, keeps newer quantities and ignores bad lines');
$apiSrc = (string)file_get_contents(__DIR__ . '/../api/cart_ajax.php');
okP2(!str_contains($apiSrc, "\$cart['items'];"), 'Cart API does not send raw product rows (they hold buying costs)');
$pdo->prepare('DELETE FROM customer_carts WHERE session_token = ?')->execute([$tok]);
$_SESSION['cart'] = [];

// P2.11 Bangla i18n
$_GET['lang'] = 'bn';
okP2(shop_t('checkout.title') === 'চেকআউট', 'shop_t() returns Bangla strings for lang=bn');
$_GET['lang'] = 'en';
okP2(shop_t('checkout.title') === 'Checkout', 'shop_t() returns English strings for lang=en');

// P2.13 Back-in-Stock Notify Me
$suffix = bin2hex(random_bytes(4));
$pdo->prepare("INSERT INTO products (name, slug, sku, price, stock, status, approval_status) VALUES (?, ?, ?, 150.00, 0, 'active', 'approved')")
    ->execute(["BIS Prod {$suffix}", "bis-{$suffix}", "BIS-{$suffix}"]);
$bisPid = (int)$pdo->lastInsertId();
$bisEmail = "bis-{$suffix}@example.com";
$pdo->prepare("INSERT INTO back_in_stock_requests (product_id, email) VALUES (?, ?)")->execute([$bisPid, $bisEmail]);
stock_adjust($bisPid, null, 5, 'restock', null, 'P2.13 restock test');
$notifiedAt = $pdo->query("SELECT notified_at FROM back_in_stock_requests WHERE product_id = {$bisPid}")->fetchColumn();
okP2(!empty($notifiedAt), 'stock_adjust(+5) notifies back_in_stock_requests and sets notified_at');
$pdo->prepare("DELETE FROM email_queue WHERE to_email = ?")->execute([$bisEmail]);
$pdo->prepare("DELETE FROM inventory_movements WHERE product_id = ?")->execute([$bisPid]);
$pdo->prepare("DELETE FROM products WHERE id = ?")->execute([$bisPid]);

// P2.17 FULLTEXT index & zero-result table
$ftExists = (bool)$pdo->query("SHOW INDEX FROM products WHERE Key_name = 'ft_products_search'")->fetchColumn();
$szrExists = (bool)$pdo->query("SHOW TABLES LIKE 'search_zero_results'")->fetchColumn();
okP2($ftExists && $szrExists, 'FULLTEXT index ft_products_search and search_zero_results table exist');

echo "\nP2 Growth & Usability Tests: {$pass} passed, {$fail} failed\n";
exit($fail > 0 ? 1 : 0);
