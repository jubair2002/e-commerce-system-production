<?php
/**
 * V5 Vendor Products, Stock, Approvals & IDOR Tests.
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

use App\Domain\Catalog\ProductMediaService;
use App\Domain\Catalog\ProductWriter;
use App\Domain\Catalog\VendorProductService;
use App\Domain\Catalog\Visibility;
use App\Seller\ScopedQuery;

$pass = 0;
$fail = 0;
function ok5(bool $cond, string $label): void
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

$pdo->prepare("INSERT INTO vendors (name, slug, status) VALUES (?, ?, 'active')")->execute(["V5A {$suffix}", "v5a-{$suffix}"]);
$vidA = (int)$pdo->lastInsertId();
$pdo->prepare("INSERT INTO vendors (name, slug, status) VALUES (?, ?, 'active')")->execute(["V5B {$suffix}", "v5b-{$suffix}"]);
$vidB = (int)$pdo->lastInsertId();

$pdo->prepare("INSERT INTO vendor_users (vendor_id, name, email, password_hash, role, status) VALUES (?, 'Owner A', ?, '', 'owner', 'active')")
    ->execute([$vidA, "v5a-{$suffix}@example.com"]);
$uidA = (int)$pdo->lastInsertId();

$writer = new ProductWriter($pdo);

// 1. Lifecycle: draft -> submit -> reject -> fix -> submit -> approve
$cRes = $writer->save([
    'name'  => "Lifecycle {$suffix}",
    'sku'   => "LC-{$suffix}",
    'price' => 300.00,
    'stock' => 10,
], 0, ['actor_type' => 'vendor', 'vendor_id' => $vidA, 'vendor_user_id' => $uidA]);
$pid = $cRes['product_id'];
ok5($pid > 0 && !product_is_publicly_visible(product_get($pid, true)), 'New draft product is not publicly visible');

ok5(VendorProductService::submitForReview($pdo, $pid, $vidA), 'Submit for review succeeds');
ok5(!product_is_publicly_visible(product_get($pid, true)), 'Pending review product is not publicly visible');

ok5(VendorProductService::rejectProduct($pdo, $pid, 'Need clearer title', 1), 'Admin rejects product with reason');
$pRej = product_get($pid, true);
ok5($pRej['approval_status'] === 'rejected' && $pRej['rejection_reason'] === 'Need clearer title', 'Rejection reason persisted');
ok5(!product_is_publicly_visible($pRej), 'Rejected product is not publicly visible');

$writer->save(['name' => "Lifecycle Fixed {$suffix}", 'sku' => "LC-{$suffix}", 'price' => 300.00, 'stock' => 10], $pid, ['actor_type' => 'vendor', 'vendor_id' => $vidA, 'vendor_user_id' => $uidA]);
ok5(VendorProductService::submitForReview($pdo, $pid, $vidA), 'Resubmit after rejection succeeds');

ok5(VendorProductService::approveProduct($pdo, $pid, 1), 'Admin approves product');
$pApp = product_get($pid, true);
ok5($pApp['approval_status'] === 'approved' && $pApp['status'] === 'active' && product_is_publicly_visible($pApp), 'Approved product becomes active and publicly visible');

// 2. Post-approval price edit (instant, no change row) vs title edit (instant + change row + revert)
$prev = product_get($pid, true);
$writer->save(['name' => "Lifecycle Fixed {$suffix}", 'sku' => "LC-{$suffix}", 'price' => 350.00, 'stock' => 10], $pid, ['actor_type' => 'vendor', 'vendor_id' => $vidA, 'vendor_user_id' => $uidA]);
$cur = product_get($pid, true);
$chPrice = VendorProductService::recordPostApprovalDiff($pdo, $pid, $vidA, $uidA, $prev, $cur);
ok5($chPrice === null && (float)$cur['price'] === 350.00, 'Post-approval price edit applies immediately without change review row');

$prev2 = $cur;
$writer->save(['name' => "Tampered Title {$suffix}", 'sku' => "LC-{$suffix}", 'price' => 350.00, 'stock' => 10], $pid, ['actor_type' => 'vendor', 'vendor_id' => $vidA, 'vendor_user_id' => $uidA]);
$cur2 = product_get($pid, true);
$chTitleId = VendorProductService::recordPostApprovalDiff($pdo, $pid, $vidA, $uidA, $prev2, $cur2);
ok5($chTitleId !== null && $cur2['name'] === "Tampered Title {$suffix}", 'Post-approval title edit applies immediately and logs vendor_product_changes');

ok5(VendorProductService::revertChange($pdo, (int)$chTitleId, 1), 'Admin one-click revert succeeds');
$pRev = product_get($pid, true);
ok5($pRev['name'] === "Lifecycle Fixed {$suffix}", 'Revert restores previous product title');

// 3. Admin hold blocks vendor unpause
VendorProductService::setAdminHold($pdo, $pid, true);
$unpause = VendorProductService::togglePause($pdo, $pid, $vidA, 'active');
ok5($unpause['ok'] === false && !product_is_publicly_visible(product_get($pid, true)), 'Admin hold prevents vendor from activating product');

// 4. IDOR matrix checks (Vendor B against Vendor A)
$scopeB = new ScopedQuery($pdo, $vidB);
ok5($scopeB->ownProduct($pid) === null, 'IDOR: Vendor B cannot read Vendor A product');
$idorSaveBlocked = false;
try {
    $writer->save(['name' => 'Hack', 'price' => 1], $pid, ['actor_type' => 'vendor', 'vendor_id' => $vidB]);
} catch (RuntimeException $e) {
    $idorSaveBlocked = ($e->getCode() === 404);
}
ok5($idorSaveBlocked, 'IDOR: Vendor B cannot edit Vendor A product');

// 5. Stock concurrency test (100 parallel order deductions on stock=10 -> exact 0, never negative)
$pdo->prepare("UPDATE products SET stock = 10, status = 'active', approval_status = 'approved', admin_hold = 0 WHERE id = ?")->execute([$pid]);
$workers = [];
$script = 'require "config/database.php"; require "includes/functions.php"; require "includes/catalog.php"; require "includes/inventory.php"; echo stock_adjust(' . $pid . ', null, -1, "order") ? "OK" : "FAIL";';
for ($i = 0; $i < 20; $i++) {
    $workers[] = proc_open('php -r ' . escapeshellarg($script), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $allPipes[] = $pipes;
}
$okCount = 0;
foreach ($workers as $idx => $proc) {
    $out = stream_get_contents($allPipes[$idx][1]);
    fclose($allPipes[$idx][1]);
    fclose($allPipes[$idx][2]);
    proc_close($proc);
    if (trim((string)$out) === 'OK') {
        $okCount++;
    }
}
$finalStock = (int)$pdo->query("SELECT stock FROM products WHERE id = {$pid}")->fetchColumn();
ok5($okCount === 10 && $finalStock === 0, "Stock concurrency: 20 parallel deductions on stock=10 -> {$okCount} succeeded, final stock={$finalStock}");

// Cleanup
$pdo->prepare("DELETE FROM vendor_product_changes WHERE product_id = ?")->execute([$pid]);
$pdo->prepare("DELETE FROM inventory_movements WHERE product_id = ?")->execute([$pid]);
$pdo->prepare("DELETE FROM products WHERE id = ?")->execute([$pid]);
$pdo->prepare("DELETE FROM email_queue WHERE related_type = 'product' AND related_id = ?")->execute([$pid]);
$pdo->prepare("DELETE FROM vendor_users WHERE vendor_id IN (?, ?)")->execute([$vidA, $vidB]);
$pdo->prepare("DELETE FROM vendors WHERE id IN (?, ?)")->execute([$vidA, $vidB]);

echo "\nV5 Vendor Products & Approvals Tests: {$pass} passed, {$fail} failed\n";
exit($fail > 0 ? 1 : 0);
