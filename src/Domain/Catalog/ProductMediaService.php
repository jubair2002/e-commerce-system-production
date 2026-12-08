<?php

declare(strict_types=1);

namespace App\Domain\Catalog;

use PDO;
use RuntimeException;
use Throwable;

/**
 * Shared product gallery & media operations with optional vendor ownership enforcement.
 */
final class ProductMediaService
{
    private PDO $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    public function assertOwnership(int $productId, ?int $vendorId): void
    {
        if ($productId <= 0) {
            throw new RuntimeException('Invalid product ID', 400);
        }
        if ($vendorId === null) {
            return;
        }
        $stmt = $this->pdo->prepare('SELECT vendor_id FROM products WHERE id = :id AND deleted_at IS NULL LIMIT 1');
        $stmt->execute([':id' => $productId]);
        $ownerVid = $stmt->fetchColumn();
        if ($ownerVid === false || (int)$ownerVid !== $vendorId) {
            throw new RuntimeException('Product not found or access denied', 404);
        }
    }

    /**
     * @return array{ok: bool, message?: string, error?: string, new_primary?: ?string}
     */
    public function deleteImage(int $productId, int $imgId, ?int $vendorId = null): array
    {
        $this->assertOwnership($productId, $vendorId);
        if ($imgId <= 0) {
            return ['ok' => false, 'error' => 'Invalid image ID'];
        }

        $stmt = $this->pdo->prepare('SELECT filename, file_id, is_primary FROM product_images WHERE id = :img_id AND product_id = :pid');
        $stmt->execute([':img_id' => $imgId, ':pid' => $productId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return ['ok' => false, 'error' => 'Image not found'];
        }

        $filename = (string)$row['filename'];
        $fileId = $row['file_id'] ? (int)$row['file_id'] : null;
        $wasPrimary = (int)$row['is_primary'] === 1;

        $this->pdo->prepare('DELETE FROM product_images WHERE id = :img_id AND product_id = :pid')
            ->execute([':img_id' => $imgId, ':pid' => $productId]);

        if ($fileId !== null && function_exists('storage')) {
            try {
                storage()->deleteFile($fileId);
            } catch (Throwable $e) {
            }
        }

        $prodStmt = $this->pdo->prepare('SELECT image FROM products WHERE id = :pid');
        $prodStmt->execute([':pid' => $productId]);
        $curProdImg = $prodStmt->fetchColumn();

        $newPrimaryFilename = null;
        if ($wasPrimary || $curProdImg === $filename) {
            $nextStmt = $this->pdo->prepare('SELECT filename, file_id FROM product_images WHERE product_id = :pid ORDER BY is_primary DESC, position ASC LIMIT 1');
            $nextStmt->execute([':pid' => $productId]);
            $nextRow = $nextStmt->fetch(PDO::FETCH_ASSOC);
            if ($nextRow) {
                $newPrimaryFilename = (string)$nextRow['filename'];
                $newPrimaryFid = $nextRow['file_id'];
                $this->pdo->prepare('UPDATE product_images SET is_primary = 1 WHERE product_id = :pid AND filename = :fn')
                    ->execute([':pid' => $productId, ':fn' => $newPrimaryFilename]);
                $this->pdo->prepare('UPDATE products SET image = :img, file_id = :fid WHERE id = :pid')
                    ->execute([':img' => $newPrimaryFilename, ':fid' => $newPrimaryFid, ':pid' => $productId]);
            } else {
                $this->pdo->prepare('UPDATE products SET image = NULL, file_id = NULL WHERE id = :pid')
                    ->execute([':pid' => $productId]);
            }
        }

        $refStmt = $this->pdo->prepare('SELECT COUNT(*) FROM product_images WHERE filename = :fn');
        $refStmt->execute([':fn' => $filename]);
        if ((int)$refStmt->fetchColumn() === 0 && defined('UPLOADS_PATH')) {
            $filePath = UPLOADS_PATH . '/products/' . $filename;
            if (is_file($filePath)) {
                @unlink($filePath);
            }
        }

        if (function_exists('cache_invalidate_product')) {
            cache_invalidate_product($productId);
        }

        return [
            'ok'          => true,
            'message'     => 'Image deleted successfully',
            'new_primary' => $newPrimaryFilename,
        ];
    }

    /**
     * @param array<int|string> $order
     * @return array{ok: bool, message?: string, error?: string}
     */
    public function reorderImages(int $productId, array $order, ?int $vendorId = null): array
    {
        $this->assertOwnership($productId, $vendorId);
        if (empty($order)) {
            return ['ok' => false, 'error' => 'No order provided'];
        }
        $stmtPos = $this->pdo->prepare('UPDATE product_images SET position = :pos WHERE id = :img_id AND product_id = :pid');
        $pos = 1;
        foreach ($order as $imgId) {
            $imgId = (int)$imgId;
            if ($imgId > 0) {
                $stmtPos->execute([':pos' => $pos++, ':img_id' => $imgId, ':pid' => $productId]);
            }
        }
        if (function_exists('cache_invalidate_product')) {
            cache_invalidate_product($productId);
        }
        return ['ok' => true, 'message' => 'Gallery order updated'];
    }

    /**
     * @return array{ok: bool, message?: string, error?: string}
     */
    public function setPrimaryImage(int $productId, int $imgId, ?int $vendorId = null): array
    {
        $this->assertOwnership($productId, $vendorId);
        $stmt = $this->pdo->prepare('SELECT filename, file_id FROM product_images WHERE id = :img_id AND product_id = :pid');
        $stmt->execute([':img_id' => $imgId, ':pid' => $productId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return ['ok' => false, 'error' => 'Image not found'];
        }

        $this->pdo->prepare('UPDATE product_images SET is_primary = IF(id = :img_id, 1, 0) WHERE product_id = :pid')
            ->execute([':img_id' => $imgId, ':pid' => $productId]);
        $this->pdo->prepare('UPDATE products SET image = :img, file_id = :fid WHERE id = :pid')
            ->execute([':img' => $row['filename'], ':fid' => $row['file_id'], ':pid' => $productId]);

        if (function_exists('cache_invalidate_product')) {
            cache_invalidate_product($productId);
        }
        return ['ok' => true, 'message' => 'Primary image set'];
    }

    /**
     * Upload a product image through StorageManager and attach to product_images.
     *
     * @param array<string, mixed> $file
     * @return array{ok: bool, file_id: int, image_id: int, storage_key: string, url: string}
     */
    public function uploadProductImage(int $productId, array $file, ?int $vendorId = null, bool $isPrimary = false, bool $isTest = false): array
    {
        $this->assertOwnership($productId, $vendorId);
        if (!function_exists('storage')) {
            throw new RuntimeException('Storage subsystem is not available.');
        }

        $stored = storage()->storeUploadedFile('product', $file, [
            'owner_type' => 'product',
            'owner_id'   => $productId,
            'vendor_id'  => $vendorId,
            'visibility' => 'public',
            'is_test'    => $isTest,
        ]);

        if ($isPrimary) {
            $this->pdo->prepare('UPDATE product_images SET is_primary = 0 WHERE product_id = :pid')->execute([':pid' => $productId]);
            $this->pdo->prepare('UPDATE products SET image = :img, file_id = :fid WHERE id = :pid')
                ->execute([':img' => $stored['storage_key'], ':fid' => $stored['id'], ':pid' => $productId]);
        }

        $posStmt = $this->pdo->prepare('SELECT COALESCE(MAX(position), 0) + 1 FROM product_images WHERE product_id = :pid');
        $posStmt->execute([':pid' => $productId]);
        $nextPos = (int)$posStmt->fetchColumn();

        $this->pdo->prepare(
            'INSERT INTO product_images (product_id, filename, file_id, position, is_primary)
             VALUES (:pid, :fn, :fid, :pos, :prim)'
        )->execute([
            ':pid'  => $productId,
            ':fn'   => $stored['storage_key'],
            ':fid'  => $stored['id'],
            ':pos'  => $isPrimary ? 0 : $nextPos,
            ':prim' => $isPrimary ? 1 : 0,
        ]);

        return [
            'ok'          => true,
            'file_id'     => (int)$stored['id'],
            'image_id'    => (int)$this->pdo->lastInsertId(),
            'storage_key' => (string)$stored['storage_key'],
            'url'         => (string)($stored['url'] ?? ''),
        ];
    }
}
