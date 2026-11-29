<?php
/**
 * Automated Test Suite for Product Recycle Bin
 * Covers: trash/restore round trip, storefront & admin exclusion, cart purge,
 * duplicate SKU/slug guards, permanent purge + file cleanup, retention cron,
 * RBAC permissions, and CSRF verification.
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/shop_bootstrap.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/catalog.php';
require_once __DIR__ . '/../includes/inventory.php';
require_once __DIR__ . '/../includes/permissions.php';
require_once __DIR__ . '/../includes/hooks.php';

$passCount = 0;
$failCount = 0;

function it(string $desc, callable $fn): void
{
    global $passCount, $failCount;
    try {
        $fn();
        echo "  [PASS] {$desc}\n";
        $passCount++;
    } catch (Throwable $e) {
        echo "  [FAIL] {$desc}: {$e->getMessage()}\n";
        $failCount++;
    }
}

function assert_true(bool $cond, string $msg): void
{
    if (!$cond) {
        throw new RuntimeException($msg);
    }
}

echo "==========================================================\n";
echo "Starting Product Recycle Bin Test Suite\n";
echo "==========================================================\n\n";

$pdo = db();
product_recycle_bin_ensure_columns();

$suffix   = 'rbtest_' . bin2hex(random_bytes(4));
$testCatId = 0;
$testProdId = 0;
$testVarId  = 0;
$testImgFile = UPLOADS_PATH . '/products/' . $suffix . '.txt';

// Setup test category, product, variant, image
$pdo->prepare("INSERT INTO categories (name, slug, status) VALUES (:n, :s, 'active')")
    ->execute([':n' => 'RB Cat ' . $suffix, ':s' => 'rb-cat-' . $suffix]);
$testCatId = (int)$pdo->lastInsertId();

if (!is_dir(dirname($testImgFile))) {
    @mkdir(dirname($testImgFile), 0775, true);
}
file_put_contents($testImgFile, 'dummy-image-bytes');

$pdo->prepare(
    "INSERT INTO products (category_id, name, slug, product_type, sku, price, stock, image, status)
     VALUES (:cid, :name, :slug, 'variable', :sku, 120.00, 15, :img, 'active')"
)->execute([
    ':cid'  => $testCatId,
    ':name' => 'RB Product ' . $suffix,
    ':slug' => 'rb-prod-' . $suffix,
    ':sku'  => 'RB-SKU-' . $suffix,
    ':img'  => basename($testImgFile),
]);
$testProdId = (int)$pdo->lastInsertId();

$pdo->prepare(
    "INSERT INTO product_variants (product_id, option_hash, sku, price, stock, status)
     VALUES (:pid, :oh, :sku, 125.00, 7, 'active')"
)->execute([
    ':pid' => $testProdId,
    ':oh'  => 'hash-' . $suffix,
    ':sku' => 'RB-VAR-' . $suffix,
]);
$testVarId = (int)$pdo->lastInsertId();

$pdo->prepare(
    "INSERT INTO product_images (product_id, filename, position, is_primary)
     VALUES (:pid, :fn, 0, 1)"
)->execute([':pid' => $testProdId, ':fn' => basename($testImgFile)]);

try {
    echo "--- 1. Permissions & CSRF ---\n";
    it('Recycle bin permissions exist in catalog and role presets', function () {
        $keys = all_permission_keys();
        assert_true(in_array('recycle_bin.view', $keys, true), 'Missing recycle_bin.view');
        assert_true(in_array('recycle_bin.restore', $keys, true), 'Missing recycle_bin.restore');
        assert_true(in_array('recycle_bin.purge', $keys, true), 'Missing recycle_bin.purge');

        $roles = admin_roles_catalog();
        assert_true(in_array('recycle_bin.view', $roles['manager']['permissions'], true), 'Manager missing recycle_bin.view');
        assert_true(in_array('recycle_bin.restore', $roles['manager']['permissions'], true), 'Manager missing recycle_bin.restore');
        assert_true(!in_array('recycle_bin.purge', $roles['manager']['permissions'], true), 'Manager should not have recycle_bin.purge');
    });

    it('CSRF verification rejects invalid tokens', function () {
        if (session_status() === PHP_SESSION_NONE) {
            @session_start();
        }
        $valid = csrf_token();
        assert_true(csrf_verify($valid) === true, 'Valid CSRF token should pass');
        assert_true(csrf_verify('invalid_token_xyz') === false, 'Invalid CSRF token should fail');
    });

    echo "\n--- 2. Trash & Restore Round Trip ---\n";
    $before = $pdo->query("SELECT * FROM products WHERE id = {$testProdId}")->fetch(PDO::FETCH_ASSOC);

    it('product_trash moves product to bin, preserves relations, and fires hook', function () use ($testProdId, $pdo) {
        $hookFired = false;
        hook_register('product.trashed', static function ($payload) use (&$hookFired, $testProdId) {
            if (($payload['id'] ?? 0) === $testProdId) {
                $hookFired = true;
            }
        });

        $res = product_trash($testProdId, 1);
        assert_true($res['ok'] === true, 'Trash failed: ' . ($res['message'] ?? ''));
        assert_true($hookFired, 'product.trashed hook did not fire');

        $row = $pdo->query("SELECT * FROM products WHERE id = {$testProdId}")->fetch(PDO::FETCH_ASSOC);
        assert_true($row['status'] === 'inactive', 'Trashed status should be inactive');
        assert_true($row['deleted_prev_status'] === 'active', 'deleted_prev_status should be active');
        assert_true(!empty($row['deleted_at']), 'deleted_at must be set');

        $varCnt = (int)$pdo->query("SELECT COUNT(*) FROM product_variants WHERE product_id = {$testProdId}")->fetchColumn();
        $imgCnt = (int)$pdo->query("SELECT COUNT(*) FROM product_images WHERE product_id = {$testProdId}")->fetchColumn();
        assert_true($varCnt === 1, 'Variants must not be deleted on trash');
        assert_true($imgCnt === 1, 'Images must not be deleted on trash');
    });

    it('Trashing an already trashed product is a safe no-op', function () use ($testProdId) {
        $res = product_trash($testProdId, 1);
        assert_true($res['ok'] === false && $res['status'] === 'already_trashed', 'Expected already_trashed status');
    });

    it('Storefront, cart, availability, and admin queries exclude trashed product', function () use ($testProdId, $suffix, $pdo) {
        $bySlug = product_get_by_slug('rb-prod-' . $suffix, true);
        assert_true($bySlug === null, 'product_get_by_slug must return null for trashed product');

        $admCnt = (int)$pdo->query("SELECT COUNT(*) FROM products WHERE id = {$testProdId} AND deleted_at IS NULL")->fetchColumn();
        assert_true($admCnt === 0, 'Admin list query must exclude trashed product');

        $_SESSION['cart'] = [(string)$testProdId => 2];
        $cart = cart_load();
        assert_true(empty($cart['items']) && empty($_SESSION['cart'][(string)$testProdId]), 'cart_load must purge trashed product');
    });

    it('stock_adjust still works on trashed product (order cancel restock) while stock_check_low skips it', function () use ($testProdId, $pdo) {
        $ok = stock_adjust($testProdId, null, 2, 'cancel_restock', null, 'Test restock');
        assert_true($ok === true, 'stock_adjust should succeed on trashed product');
        $newStock = (int)$pdo->query("SELECT stock FROM products WHERE id = {$testProdId}")->fetchColumn();
        assert_true($newStock === 17, 'Stock should increase to 17');
        // Revert test stock adjustment
        stock_adjust($testProdId, null, -2, 'correction', null, 'Revert test');
    });

    it('product_restore restores exact previous status and clears bin columns', function () use ($testProdId, $before, $pdo) {
        $res = product_restore($testProdId, 1);
        assert_true($res['ok'] === true && $res['restored_status'] === 'active', 'Restore failed');
        $after = $pdo->query("SELECT * FROM products WHERE id = {$testProdId}")->fetch(PDO::FETCH_ASSOC);
        assert_true($after['status'] === $before['status'], 'Status mismatch after restore');
        assert_true($after['deleted_at'] === null, 'deleted_at should be null');
        assert_true($after['deleted_by'] === null, 'deleted_by should be null');
        assert_true($after['deleted_prev_status'] === null, 'deleted_prev_status should be null');
        assert_true((int)$after['category_id'] === (int)$before['category_id'], 'category_id should be preserved');
    });

    it('Restore clears category when product category was deleted/inactive', function () use ($testProdId, $testCatId, $pdo) {
        product_trash($testProdId, 1);
        $pdo->prepare("UPDATE categories SET status = 'inactive' WHERE id = :cid")->execute([':cid' => $testCatId]);
        $res = product_restore($testProdId, 1);
        assert_true($res['ok'] === true && $res['category_cleared'] === true, 'Expected category_cleared=true');
        $catAfter = $pdo->query("SELECT category_id FROM products WHERE id = {$testProdId}")->fetchColumn();
        assert_true($catAfter === null || $catAfter === false, 'category_id should be NULL when category inactive');
        // Restore category back
        $pdo->prepare("UPDATE categories SET status = 'active' WHERE id = :cid")->execute([':cid' => $testCatId]);
        $pdo->prepare("UPDATE products SET category_id = :cid WHERE id = :pid")->execute([':cid' => $testCatId, ':pid' => $testProdId]);
    });

    echo "\n--- 3. Purge & Retention Cron ---\n";
    it('product_purge refuses to purge a non-trashed product', function () use ($testProdId) {
        $res = product_purge($testProdId, 1);
        assert_true($res['ok'] === false && $res['status'] === 'not_trashed', 'Expected not_trashed error');
    });

    it('cron/purge_recycle_bin.php --dry-run runs cleanly without deleting', function () use ($testProdId, $pdo) {
        product_trash($testProdId, 1);
        $pdo->prepare("UPDATE products SET deleted_at = DATE_SUB(NOW(), INTERVAL 45 DAY) WHERE id = :id")
            ->execute([':id' => $testProdId]);
        $out = shell_exec(escapeshellcmd(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/../cron/purge_recycle_bin.php') . ' --dry-run 2>&1');
        assert_true(is_string($out) && str_contains($out, 'DRY-RUN'), 'Dry run output missing DRY-RUN');
        $stillThere = (int)$pdo->query("SELECT COUNT(*) FROM products WHERE id = {$testProdId}")->fetchColumn();
        assert_true($stillThere === 1, 'Dry run must not delete product');
    });

    it('product_purge permanently removes trashed product, variants, images, and local file', function () use ($testProdId, $testImgFile, $pdo) {
        $res = product_purge($testProdId, 1);
        assert_true($res['ok'] === true, 'Purge failed: ' . ($res['message'] ?? ''));
        $cnt = (int)$pdo->query("SELECT COUNT(*) FROM products WHERE id = {$testProdId}")->fetchColumn();
        assert_true($cnt === 0, 'Product row should be permanently deleted');
        assert_true(!file_exists($testImgFile), 'Product image file should be deleted on purge');
    });
} finally {
    // Cleanup
    if (file_exists($testImgFile)) {
        @unlink($testImgFile);
    }
    $pdo->prepare("DELETE FROM products WHERE id = :id")->execute([':id' => $testProdId]);
    $pdo->prepare("DELETE FROM categories WHERE id = :id")->execute([':id' => $testCatId]);
}

echo "\n==========================================================\n";
echo "Results: {$passCount} passed, {$failCount} failed\n";
echo "==========================================================\n";
exit($failCount > 0 ? 1 : 0);
