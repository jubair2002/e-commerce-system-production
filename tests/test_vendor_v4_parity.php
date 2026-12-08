<?php
/**
 * V4 Shared Catalog Services, StorageManager Vendor Prefix & Quota, and Parity Tests.
 */

declare(strict_types=1);

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/catalog.php';
require_once __DIR__ . '/../includes/inventory.php';

use App\Domain\Catalog\ProductMediaService;
use App\Domain\Catalog\ProductWriter;
use App\Domain\Catalog\SkuValidator;

$pass = 0;
$fail = 0;
function ok4(bool $cond, string $label): void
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

$pdo->prepare("INSERT INTO vendors (name, slug, status, storage_quota_bytes) VALUES (?, ?, 'active', 50000)")
    ->execute(["MediaV {$suffix}", "mediav-{$suffix}"]);
$vid = (int)$pdo->lastInsertId();
$pdo->prepare("INSERT INTO vendor_users (vendor_id, name, email, password_hash, role, status) VALUES (?, 'VOwner', ?, '', 'owner', 'active')")
    ->execute([$vid, "vo-{$suffix}@example.com"]);
$vuid = (int)$pdo->lastInsertId();

$writer = new ProductWriter($pdo);
$media  = new ProductMediaService($pdo);

// 1. Simple product create & edit (vendor context -> draft)
$res1 = $writer->save([
    'name'         => "Simple V4 {$suffix}",
    'sku'          => "V4S-{$suffix}",
    'price'        => 250.00,
    'sale_price'   => 200.00,
    'stock'        => 12,
    'product_type' => 'simple',
], 0, ['actor_type' => 'vendor', 'vendor_id' => $vid, 'vendor_user_id' => $vuid]);
ok4($res1['ok'] === true && $res1['product_id'] > 0, 'ProductWriter creates simple vendor product');
$pid1 = $res1['product_id'];
$pRow = product_get($pid1, true);
ok4($pRow['approval_status'] === 'draft' && $pRow['status'] === 'draft' && (int)$pRow['stock'] === 12, 'Vendor product starts as draft with stock 12');

// Check inventory_movements recorded actor_type=vendor, vendor_user_id=$vuid
$mov = $pdo->query("SELECT actor_type, vendor_user_id, change_qty FROM inventory_movements WHERE product_id = {$pid1} ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
ok4($mov && $mov['actor_type'] === 'vendor' && (int)$mov['vendor_user_id'] === $vuid && (int)$mov['change_qty'] === 12, 'inventory_movements attributes stock_adjust to vendor_user_id');

// 2. Variable product with options & variants
$res2 = $writer->save([
    'name'         => "Var V4 {$suffix}",
    'sku'          => "V4V-{$suffix}",
    'price'        => 500.00,
    'product_type' => 'variable',
    'options'      => [
        ['name' => 'Size', 'display_type' => 'button', 'values' => ['S', 'M']],
    ],
    'variants'     => [
        ['options' => ['Size' => 'S'], 'sku' => "V4V-{$suffix}-S", 'price' => 500.00, 'stock' => 5],
        ['options' => ['Size' => 'M'], 'sku' => "V4V-{$suffix}-M", 'price' => 520.00, 'stock' => 7],
    ],
], 0, ['actor_type' => 'admin']);
ok4($res2['ok'] === true && $res2['product_id'] > 0, 'ProductWriter creates variable product');
$pid2 = $res2['product_id'];
$vars = variants_get($pid2);
ok4(count($vars) === 2, 'Variable product has 2 variants');

// 3. SKU uniqueness & validation errors
$dupRes = $writer->save([
    'name'  => 'Dup SKU',
    'sku'   => "V4V-{$suffix}-S",
    'price' => 100.00,
], 0, ['actor_type' => 'admin']);
ok4($dupRes['ok'] === false && !empty($dupRes['errors']), 'SkuValidator rejects variant SKU collision store-wide');

// 4. StorageManager vendor key prefix & quota check
$tmpImg = tempnam(sys_get_temp_dir(), 'v4img_');
$im = imagecreatetruecolor(10, 10);
imagepng($im, $tmpImg);
imagedestroy($im);

$upRes = $media->uploadProductImage($pid1, [
    'name'     => 'sample.png',
    'tmp_name' => $tmpImg,
    'size'     => filesize($tmpImg),
    'error'    => UPLOAD_ERR_OK,
], $vid, true, true);
ok4($upRes['ok'] === true && str_starts_with($upRes['storage_key'], "vendors/{$vid}/products/"), 'StorageManager uses vendors/{vendor_id}/products/ key prefix');

// Quota exceeded check (vendor quota is 50000 bytes, try uploading 60000 bytes)
$quotaBlocked = false;
try {
    storage()->storeUploadedFile('product', [
        'name'     => 'big.png',
        'tmp_name' => $tmpImg,
        'size'     => 60000,
        'error'    => UPLOAD_ERR_OK,
    ], ['vendor_id' => $vid, 'is_test' => true]);
} catch (RuntimeException $e) {
    $quotaBlocked = str_contains($e->getMessage(), 'quota');
}
ok4($quotaBlocked, 'StorageManager enforces per-vendor storage_quota_bytes');
@unlink($tmpImg);

// Gallery reorder & delete
$delRes = $media->deleteImage($pid1, $upRes['image_id'], $vid);
ok4($delRes['ok'] === true, 'ProductMediaService deletes vendor image');

// Cross-vendor ownership check on media
$crossBlocked = false;
try {
    $media->reorderImages($pid1, [1], $vid + 999);
} catch (RuntimeException $e) {
    $crossBlocked = ($e->getCode() === 404);
}
ok4($crossBlocked, 'ProductMediaService blocks cross-vendor gallery reorder');

// Cleanup
$pdo->prepare("DELETE FROM product_images WHERE product_id IN (?, ?)")->execute([$pid1, $pid2]);
$pdo->prepare("DELETE FROM inventory_movements WHERE product_id IN (?, ?)")->execute([$pid1, $pid2]);
$pdo->prepare("DELETE FROM product_variants WHERE product_id IN (?, ?)")->execute([$pid1, $pid2]);
$pdo->prepare("DELETE FROM product_options WHERE product_id IN (?, ?)")->execute([$pid1, $pid2]);
$pdo->prepare("DELETE FROM products WHERE id IN (?, ?)")->execute([$pid1, $pid2]);
$pdo->prepare("DELETE FROM files WHERE vendor_id = ?")->execute([$vid]);
$pdo->prepare("DELETE FROM vendor_users WHERE vendor_id = ?")->execute([$vid]);
$pdo->prepare("DELETE FROM vendors WHERE id = ?")->execute([$vid]);

echo "\nV4 Shared Catalog Tests: {$pass} passed, {$fail} failed\n";
exit($fail > 0 ? 1 : 0);
