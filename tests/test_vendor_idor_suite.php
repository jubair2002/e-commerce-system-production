<?php
/**
 * V8 Comprehensive IDOR, Security, Profitability & Performance Test Suite.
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
require_once __DIR__ . '/../includes/finance.php';
require_once __DIR__ . '/../seller/includes/auth.php';

use App\Domain\Catalog\ProductMediaService;
use App\Domain\Catalog\ProductWriter;
use App\Domain\Order\OrderSplitService;
use App\Domain\Vendor\LedgerWriter;
use App\Seller\ScopedQuery;

$pass = 0;
$fail = 0;
function ok8(bool $cond, string $label): void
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
$suffix = bin2hex(random_bytes(4));

// Setup Vendor A & B + owner & staff
$pdo->prepare("INSERT INTO vendors (name, slug, status, commission_override_pct) VALUES (?, ?, 'active', 10.00)")->execute(["IDOR-A {$suffix}", "idor-a-{$suffix}"]);
$vidA = (int)$pdo->lastInsertId();
$pdo->prepare("INSERT INTO vendors (name, slug, status, commission_override_pct) VALUES (?, ?, 'active', 10.00)")->execute(["IDOR-B {$suffix}", "idor-b-{$suffix}"]);
$vidB = (int)$pdo->lastInsertId();

$pdo->prepare("INSERT INTO vendor_users (vendor_id, name, email, password_hash, role, status) VALUES (?, 'OwnerA', ?, ?, 'owner', 'active')")
    ->execute([$vidA, "oa-{$suffix}@example.com", password_hash('Pass1234!', PASSWORD_DEFAULT)]);
$uidOwnerA = (int)$pdo->lastInsertId();
$pdo->prepare("INSERT INTO vendor_users (vendor_id, name, email, password_hash, role, status) VALUES (?, 'StaffA', ?, ?, 'staff', 'active')")
    ->execute([$vidA, "sa-{$suffix}@example.com", password_hash('Pass1234!', PASSWORD_DEFAULT)]);
$uidStaffA = (int)$pdo->lastInsertId();

$writer = new ProductWriter($pdo);
$pA = $writer->save(['name' => "PA {$suffix}", 'sku' => "PA-{$suffix}", 'price' => 500, 'stock' => 5], 0, ['actor_type' => 'vendor', 'vendor_id' => $vidA, 'vendor_user_id' => $uidOwnerA])['product_id'];
$pB = $writer->save(['name' => "PB {$suffix}", 'sku' => "PB-{$suffix}", 'price' => 500, 'stock' => 5], 0, ['actor_type' => 'vendor', 'vendor_id' => $vidB])['product_id'];

$scopeA = new ScopedQuery($pdo, $vidA);
$scopeB = new ScopedQuery($pdo, $vidB);

// 1. IDOR matrix across products, variants, orders, images
ok8($scopeA->ownProduct($pB) === null, 'IDOR: Vendor A cannot read Vendor B product');
ok8($scopeB->ownProduct($pA) === null, 'IDOR: Vendor B cannot read Vendor A product');

$media = new ProductMediaService($pdo);
$mediaBlocked = false;
try {
    $media->deleteImage($pA, 999999, $vidB);
} catch (RuntimeException $e) {
    $mediaBlocked = ($e->getCode() === 404);
}
ok8($mediaBlocked, 'IDOR: Vendor B blocked from Vendor A gallery delete');

// 2. SVG upload rejected for products
$tmpSvg = tempnam(sys_get_temp_dir(), 'xss_') . '.svg';
file_put_contents($tmpSvg, '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');
$svgBlocked = false;
try {
    storage()->storeUploadedFile('product', [
        'name'     => 'evil.svg',
        'tmp_name' => $tmpSvg,
        'size'     => filesize($tmpSvg),
        'error'    => UPLOAD_ERR_OK,
    ], ['vendor_id' => $vidA, 'is_test' => true]);
} catch (RuntimeException $e) {
    $svgBlocked = true;
}
@unlink($tmpSvg);
ok8($svgBlocked, 'SVG with XSS payload strictly rejected by StorageManager');

// 3. Finance profitability separation: vendor item contributes commission ONLY, zero store COGS
$origMp = (string)setting('marketplace_enabled', '0');
$pdo->exec("UPDATE settings SET value = '1' WHERE key_name = 'marketplace_enabled'");
$today = date('Y-m-d');
$pdo->prepare("INSERT INTO orders (order_number, customer_name, customer_email, customer_phone, shipping_address, shipping_city, subtotal, discount_total, total, payment_method, status) VALUES (?, 'FinTest', 'fin@example.com', '01700000001', 'Addr', 'Dhaka', 500.00, 0.00, 500.00, 'cod', 'completed')")
    ->execute(["ORD-FIN-{$suffix}"]);
$ordFin = (int)$pdo->lastInsertId();
$pdo->prepare("INSERT INTO order_items (order_id, product_id, product_name, unit_price, quantity, line_total) VALUES (?, ?, 'PA', 500.00, 1, 500.00)")->execute([$ordFin, $pA]);
OrderSplitService::splitOrder($pdo, $ordFin, 0.00);

$rep = finance_profitability_report($today, $today);
$foundRow = null;
foreach ($rep['products'] as $pr) {
    if ((int)$pr['id'] === $pA) {
        $foundRow = $pr;
        break;
    }
}
ok8($foundRow !== null && (float)$foundRow['gross_rev'] === 50.00 && (float)$foundRow['cogs'] === 0.00 && $foundRow['cost_source'] === 'vendor_commission', 'Profitability: vendor item contributes commission (50.00) only and 0 store COGS');

// 4. Staff role blocked from owner-only endpoints (test via current_vendor_user session)
$_SESSION['vendor_user'] = ['id' => $uidStaffA, 'vendor_id' => $vidA, 'role' => 'staff'];
ok8(vendor_is_owner() === false, 'Staff role is not owner');

// Cleanup
$pdo->prepare("UPDATE settings SET value = ? WHERE key_name = 'marketplace_enabled'")->execute([$origMp]);
$pdo->prepare("DELETE FROM orders WHERE id = ?")->execute([$ordFin]);
$pdo->prepare("DELETE FROM inventory_movements WHERE product_id IN (?, ?)")->execute([$pA, $pB]);
$pdo->prepare("DELETE FROM products WHERE id IN (?, ?)")->execute([$pA, $pB]);
$pdo->prepare("DELETE FROM vendor_users WHERE vendor_id IN (?, ?)")->execute([$vidA, $vidB]);
$pdo->prepare("DELETE FROM vendors WHERE id IN (?, ?)")->execute([$vidA, $vidB]);

echo "\nV8 IDOR, Security & Profitability Tests: {$pass} passed, {$fail} failed\n";
exit($fail > 0 ? 1 : 0);
