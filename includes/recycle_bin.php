<?php
/**
 * Product Recycle Bin Core Operations (Trash, Restore, Permanent Purge).
 *
 * Ensures transactional integrity, cache invalidation after commit,
 * activity logging, and hook firing.
 */

/**
 * Self-healing schema check for recycle bin columns on products.
 */
function product_recycle_bin_ensure_columns(): void
{
    static $checked = false;
    if ($checked) {
        return;
    }
    $checked = true;
    try {
        $pdo  = db();
        $cols = $pdo->query("SHOW COLUMNS FROM `products`")->fetchAll(PDO::FETCH_COLUMN) ?: [];
        if (!in_array('deleted_at', $cols, true)) {
            $pdo->exec("ALTER TABLE `products` ADD COLUMN `deleted_at` DATETIME NULL DEFAULT NULL AFTER `updated_at`");
        }
        if (!in_array('deleted_by', $cols, true)) {
            $pdo->exec("ALTER TABLE `products` ADD COLUMN `deleted_by` INT NULL DEFAULT NULL AFTER `deleted_at`");
        }
        if (!in_array('deleted_prev_status', $cols, true)) {
            $pdo->exec("ALTER TABLE `products` ADD COLUMN `deleted_prev_status` VARCHAR(20) NULL DEFAULT NULL AFTER `deleted_by`");
        }
        $idxStmt = $pdo->query("SHOW INDEX FROM `products` WHERE Key_name = 'idx_products_deleted_at'");
        if (!$idxStmt || !$idxStmt->fetch()) {
            $pdo->exec("CREATE INDEX `idx_products_deleted_at` ON `products` (`deleted_at`)");
        }
    } catch (Throwable $e) {
        // Non-fatal in read-only contexts
    }
}

/**
 * Return count of trashed products in the Recycle Bin.
 */
function product_recycle_bin_count(): int
{
    try {
        product_recycle_bin_ensure_columns();
        return (int)db()->query("SELECT COUNT(*) FROM products WHERE deleted_at IS NOT NULL")->fetchColumn();
    } catch (Throwable $e) {
        return 0;
    }
}

/**
 * Move an active/inactive/draft product to the Recycle Bin.
 * Preserves variants, options, images, files, stock, wishlist rows, and reviews.
 */
function product_trash(int $id, int $adminId): array
{
    product_recycle_bin_ensure_columns();
    $pdo = db();

    try {
        $pdo->beginTransaction();
        $stmt = $pdo->prepare("SELECT id, name, sku, slug, status, deleted_at FROM products WHERE id = :id FOR UPDATE");
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            $pdo->rollBack();
            return ['ok' => false, 'status' => 'not_found', 'message' => 'Product not found.'];
        }
        if (!empty($row['deleted_at'])) {
            $pdo->rollBack();
            return [
                'ok'      => false,
                'status'  => 'already_trashed',
                'name'    => $row['name'],
                'sku'     => $row['sku'] ?? '',
                'message' => 'Product is already in the Recycle Bin.',
            ];
        }

        // Count open orders referencing this product for admin awareness
        $openOrders = 0;
        try {
            $stOrd = $pdo->prepare(
                "SELECT COUNT(DISTINCT o.id)
                 FROM order_items oi
                 JOIN orders o ON o.id = oi.order_id
                 WHERE oi.product_id = :pid
                   AND o.status IN ('pending', 'processing', 'confirmed', 'shipped')"
            );
            $stOrd->execute([':pid' => $id]);
            $openOrders = (int)$stOrd->fetchColumn();
        } catch (Throwable $e) {
            $openOrders = 0;
        }

        $prevStatus = (string)($row['status'] ?? 'inactive');
        if (!in_array($prevStatus, ['active', 'inactive', 'draft'], true)) {
            $prevStatus = 'inactive';
        }

        $upd = $pdo->prepare(
            "UPDATE products
             SET deleted_prev_status = :prev,
                 status = 'inactive',
                 deleted_at = NOW(),
                 deleted_by = :admin_id
             WHERE id = :id AND deleted_at IS NULL"
        );
        $upd->execute([
            ':prev'     => $prevStatus,
            ':admin_id' => $adminId > 0 ? $adminId : null,
            ':id'       => $id,
        ]);

        if ($upd->rowCount() === 0) {
            $pdo->rollBack();
            return ['ok' => false, 'status' => 'already_trashed', 'message' => 'Product is already in the Recycle Bin.'];
        }

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        return ['ok' => false, 'status' => 'error', 'message' => $e->getMessage()];
    }

    // Post-commit side effects
    if (function_exists('cache_invalidate_product')) {
        cache_invalidate_product($id, $row['slug'] ?? null);
    } elseif (class_exists('FileCache')) {
        FileCache::deletePattern('products:*');
        FileCache::deletePattern('home:*');
        FileCache::deletePattern('shop:*');
    }
    if (function_exists('cache_invalidate_category')) {
        cache_invalidate_category();
    }
    if (function_exists('log_activity')) {
        log_activity('product.trash', "Moved product #{$id} ({$row['name']}) to Recycle Bin");
    }
    if (function_exists('hook_fire')) {
        hook_fire('product.trashed', [
            'id'       => $id,
            'sku'      => (string)($row['sku'] ?? ''),
            'admin_id' => $adminId,
        ]);
    }

    return [
        'ok'          => true,
        'status'      => 'trashed',
        'id'          => $id,
        'name'        => $row['name'],
        'sku'         => (string)($row['sku'] ?? ''),
        'open_orders' => $openOrders,
        'message'     => "Moved \"{$row['name']}\" to Recycle Bin.",
    ];
}

/**
 * Restore a product from the Recycle Bin back to its previous status.
 */
function product_restore(int $id, int $adminId): array
{
    product_recycle_bin_ensure_columns();
    $pdo = db();

    try {
        $pdo->beginTransaction();
        $stmt = $pdo->prepare(
            "SELECT id, name, sku, slug, category_id, deleted_at, deleted_prev_status
             FROM products WHERE id = :id FOR UPDATE"
        );
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            $pdo->rollBack();
            return ['ok' => false, 'status' => 'not_found', 'message' => 'Product no longer exists (may have been permanently purged).'];
        }
        if (empty($row['deleted_at'])) {
            $pdo->rollBack();
            return ['ok' => false, 'status' => 'not_trashed', 'message' => 'Product is not in the Recycle Bin.'];
        }

        $restoreStatus = trim((string)($row['deleted_prev_status'] ?? ''));
        if (!in_array($restoreStatus, ['active', 'inactive', 'draft'], true)) {
            $restoreStatus = 'inactive';
        }

        $categoryCleared = false;
        $catId = !empty($row['category_id']) ? (int)$row['category_id'] : null;
        if ($catId !== null) {
            $stCat = $pdo->prepare("SELECT status FROM categories WHERE id = :cid LIMIT 1");
            $stCat->execute([':cid' => $catId]);
            $catRow = $stCat->fetch(PDO::FETCH_ASSOC);
            if (!$catRow || ($catRow['status'] ?? '') !== 'active') {
                $catId = null;
                $categoryCleared = true;
            }
        }

        $upd = $pdo->prepare(
            "UPDATE products
             SET status = :st,
                 category_id = :cid,
                 deleted_at = NULL,
                 deleted_by = NULL,
                 deleted_prev_status = NULL
             WHERE id = :id AND deleted_at IS NOT NULL"
        );
        $upd->execute([
            ':st'  => $restoreStatus,
            ':cid' => $catId,
            ':id'  => $id,
        ]);

        if ($upd->rowCount() === 0) {
            $pdo->rollBack();
            return ['ok' => false, 'status' => 'not_trashed', 'message' => 'Product was already restored or purged.'];
        }

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        return ['ok' => false, 'status' => 'error', 'message' => $e->getMessage()];
    }

    if (function_exists('cache_invalidate_product')) {
        cache_invalidate_product($id, $row['slug'] ?? null);
    } elseif (class_exists('FileCache')) {
        FileCache::deletePattern('products:*');
        FileCache::deletePattern('home:*');
        FileCache::deletePattern('shop:*');
    }
    if (function_exists('cache_invalidate_category')) {
        cache_invalidate_category();
    }
    if (function_exists('log_activity')) {
        log_activity('product.restore', "Restored product #{$id} ({$row['name']}) with status {$restoreStatus}");
    }
    if (function_exists('hook_fire')) {
        hook_fire('product.restored', [
            'id'       => $id,
            'sku'      => (string)($row['sku'] ?? ''),
            'admin_id' => $adminId,
        ]);
    }

    $msg = "Product restored (status: " . ucfirst($restoreStatus) . ").";
    if ($categoryCleared) {
        $msg .= " Previous category was deleted or inactive, so category was cleared.";
    }

    return [
        'ok'               => true,
        'status'           => 'restored',
        'id'               => $id,
        'name'             => $row['name'],
        'sku'              => (string)($row['sku'] ?? ''),
        'restored_status'  => $restoreStatus,
        'category_cleared' => $categoryCleared,
        'message'          => $msg,
    ];
}

/**
 * Permanently delete a trashed product (ONLY if deleted_at IS NOT NULL).
 * Cleans up DB row and associated primary/gallery files in StorageManager & disk.
 */
function product_purge(int $id, int $adminId = 0): array
{
    product_recycle_bin_ensure_columns();
    $pdo = db();

    $filesToDelete = [];
    try {
        $pdo->beginTransaction();
        $stmt = $pdo->prepare("SELECT id, name, sku, slug, image, file_id, deleted_at FROM products WHERE id = :id FOR UPDATE");
        $stmt->execute([':id' => $id]);
        $p = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$p) {
            $pdo->rollBack();
            return ['ok' => false, 'status' => 'not_found', 'message' => 'Product not found.'];
        }
        if (empty($p['deleted_at'])) {
            $pdo->rollBack();
            return ['ok' => false, 'status' => 'not_trashed', 'message' => 'Only products in the Recycle Bin can be permanently purged.'];
        }

        if (!empty($p['file_id']) || !empty($p['image'])) {
            $filesToDelete[] = ['file_id' => $p['file_id'] ?? null, 'filename' => $p['image'] ?? null];
        }
        $stmtGal = $pdo->prepare("SELECT file_id, filename FROM product_images WHERE product_id = :id");
        $stmtGal->execute([':id' => $id]);
        while ($g = $stmtGal->fetch(PDO::FETCH_ASSOC)) {
            $filesToDelete[] = ['file_id' => $g['file_id'] ?? null, 'filename' => $g['filename'] ?? null];
        }

        // Clean any non-FK pivot tables
        try {
            $pdo->prepare("DELETE FROM homepage_section_products WHERE product_id = :id")->execute([':id' => $id]);
        } catch (Throwable $e) {}

        $del = $pdo->prepare("DELETE FROM products WHERE id = :id AND deleted_at IS NOT NULL");
        $del->execute([':id' => $id]);
        if ($del->rowCount() === 0) {
            $pdo->rollBack();
            return ['ok' => false, 'status' => 'not_trashed', 'message' => 'Product was already restored or purged.'];
        }

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        return ['ok' => false, 'status' => 'error', 'message' => $e->getMessage()];
    }

    // Delete files after commit
    foreach ($filesToDelete as $f) {
        if (!empty($f['file_id']) && function_exists('storage')) {
            try {
                storage()->deleteFile((int)$f['file_id']);
            } catch (Throwable $e) {}
        }
        if (!empty($f['filename']) && defined('UPLOADS_PATH')) {
            $localPath = UPLOADS_PATH . '/products/' . $f['filename'];
            if (file_exists($localPath)) {
                @unlink($localPath);
            }
        }
    }

    if (function_exists('cache_invalidate_product')) {
        cache_invalidate_product($id, $p['slug'] ?? null);
    } elseif (class_exists('FileCache')) {
        FileCache::deletePattern('products:*');
        FileCache::deletePattern('home:*');
        FileCache::deletePattern('shop:*');
    }
    if (function_exists('cache_invalidate_category')) {
        cache_invalidate_category();
    }
    if (function_exists('log_activity')) {
        $prefix = $adminId > 0 ? 'Permanently purged' : 'Auto-purged';
        log_activity('product.purge', "{$prefix} product #{$id} ({$p['name']})");
    }
    if (function_exists('hook_fire')) {
        hook_fire('product.purged', [
            'id'       => $id,
            'sku'      => (string)($p['sku'] ?? ''),
            'admin_id' => $adminId,
        ]);
    }

    return [
        'ok'      => true,
        'status'  => 'purged',
        'id'      => $id,
        'name'    => $p['name'],
        'sku'     => (string)($p['sku'] ?? ''),
        'message' => "Permanently deleted \"{$p['name']}\".",
    ];
}
