<?php

declare(strict_types=1);

namespace App\Domain\Catalog;

use PDO;
use RuntimeException;

/**
 * Handles vendor product lifecycle: submit for review, pause/unpause, archive,
 * post-approval change snapshotting, and admin approve/reject/revert/hold.
 */
final class VendorProductService
{
    public const TRACKED_FIELDS = [
        'category_id',
        'name',
        'slug',
        'sku',
        'short_description',
        'description',
        'brand',
        'weight_g',
    ];

    /**
     * Record a pending change snapshot when an already-approved product has non-price/stock fields modified.
     *
     * @param array<string, mixed> $previous
     * @param array<string, mixed> $current
     */
    public static function recordPostApprovalDiff(
        PDO $pdo,
        int $productId,
        int $vendorId,
        ?int $vendorUserId,
        array $previous,
        array $current
    ): ?int {
        $prevSnap = [];
        $newSnap  = [];
        foreach (self::TRACKED_FIELDS as $field) {
            $oldVal = $previous[$field] ?? null;
            $newVal = $current[$field] ?? null;
            if ((string)$oldVal !== (string)$newVal) {
                $prevSnap[$field] = $oldVal;
                $newSnap[$field]  = $newVal;
            }
        }
        if ($prevSnap === []) {
            return null;
        }

        $stmt = $pdo->prepare(
            "INSERT INTO vendor_product_changes
                (product_id, vendor_id, vendor_user_id, change_type, previous_json, new_json, review_status, created_at)
             VALUES
                (:pid, :vid, :vuid, 'update', :prev, :new, 'pending', NOW())"
        );
        $stmt->execute([
            ':pid'  => $productId,
            ':vid'  => $vendorId,
            ':vuid' => $vendorUserId,
            ':prev' => json_encode($prevSnap, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ':new'  => json_encode($newSnap, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);
        return (int)$pdo->lastInsertId();
    }

    public static function submitForReview(PDO $pdo, int $productId, int $vendorId): bool
    {
        $stmt = $pdo->prepare(
            "UPDATE products
             SET approval_status = 'pending_review', rejection_reason = NULL
             WHERE id = :id AND vendor_id = :vid AND deleted_at IS NULL
               AND approval_status IN ('draft', 'rejected')"
        );
        $stmt->execute([':id' => $productId, ':vid' => $vendorId]);
        return $stmt->rowCount() > 0;
    }

    public static function togglePause(PDO $pdo, int $productId, int $vendorId, string $targetStatus): array
    {
        if (!in_array($targetStatus, ['active', 'inactive'], true)) {
            return ['ok' => false, 'error' => 'Invalid status'];
        }
        $st = $pdo->prepare('SELECT id, approval_status, admin_hold, slug FROM products WHERE id = :id AND vendor_id = :vid AND deleted_at IS NULL LIMIT 1');
        $st->execute([':id' => $productId, ':vid' => $vendorId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new RuntimeException('Product not found.', 404);
        }
        if ((int)$row['admin_hold'] === 1 && $targetStatus === 'active') {
            return ['ok' => false, 'error' => 'This product is on admin hold and cannot be activated.'];
        }
        if ($row['approval_status'] !== 'approved' && $targetStatus === 'active') {
            return ['ok' => false, 'error' => 'Only approved products can be activated.'];
        }

        $pdo->prepare('UPDATE products SET status = :st WHERE id = :id AND vendor_id = :vid')
            ->execute([':st' => $targetStatus, ':id' => $productId, ':vid' => $vendorId]);

        if (function_exists('cache_invalidate_product')) {
            cache_invalidate_product($productId, (string)$row['slug']);
        }
        return ['ok' => true];
    }

    public static function archive(PDO $pdo, int $productId, int $vendorId): bool
    {
        $st = $pdo->prepare('SELECT slug FROM products WHERE id = :id AND vendor_id = :vid AND deleted_at IS NULL LIMIT 1');
        $st->execute([':id' => $productId, ':vid' => $vendorId]);
        $slug = $st->fetchColumn();
        if ($slug === false) {
            return false;
        }
        $pdo->prepare("UPDATE products SET deleted_at = NOW(), status = 'inactive' WHERE id = :id AND vendor_id = :vid")
            ->execute([':id' => $productId, ':vid' => $vendorId]);

        if (function_exists('cache_invalidate_product')) {
            cache_invalidate_product($productId, (string)$slug);
        }
        return true;
    }

    public static function approveProduct(PDO $pdo, int $productId, int $adminId): bool
    {
        $st = $pdo->prepare(
            "SELECT p.*, v.name AS vendor_name
             FROM products p
             INNER JOIN vendors v ON v.id = p.vendor_id
             WHERE p.id = :id AND p.deleted_at IS NULL
             LIMIT 1"
        );
        $st->execute([':id' => $productId]);
        $prod = $st->fetch(PDO::FETCH_ASSOC);
        if (!$prod) {
            return false;
        }

        $pdo->prepare(
            "UPDATE products
             SET approval_status = 'approved', status = 'active', admin_hold = 0,
                 approved_by = :aid, approved_at = NOW(), rejection_reason = NULL
             WHERE id = :id"
        )->execute([':aid' => $adminId, ':id' => $productId]);

        if (function_exists('hook_fire')) {
            hook_fire('vendor.product.approved', ['product_id' => $productId, 'vendor_id' => (int)$prod['vendor_id']]);
        }
        if (function_exists('cache_invalidate_product')) {
            cache_invalidate_product($productId, (string)$prod['slug']);
        }
        self::notifyOwners($pdo, (int)$prod['vendor_id'], 'vendor_product_approved', [
            'vendor_name'  => (string)$prod['vendor_name'],
            'product_name' => (string)$prod['name'],
            'product_url'  => function_exists('panel_absolute_url') ? panel_absolute_url('shop', 'product/' . $prod['slug']) : '',
        ], $productId);

        return true;
    }

    public static function rejectProduct(PDO $pdo, int $productId, string $reason, int $adminId): bool
    {
        $st = $pdo->prepare(
            "SELECT p.*, v.name AS vendor_name
             FROM products p
             INNER JOIN vendors v ON v.id = p.vendor_id
             WHERE p.id = :id AND p.deleted_at IS NULL
             LIMIT 1"
        );
        $st->execute([':id' => $productId]);
        $prod = $st->fetch(PDO::FETCH_ASSOC);
        if (!$prod) {
            return false;
        }

        $pdo->prepare(
            "UPDATE products
             SET approval_status = 'rejected', status = 'inactive',
                 approved_by = :aid, approved_at = NOW(), rejection_reason = :reason
             WHERE id = :id"
        )->execute([':aid' => $adminId, ':reason' => mb_substr($reason, 0, 255), ':id' => $productId]);

        if (function_exists('hook_fire')) {
            hook_fire('vendor.product.rejected', ['product_id' => $productId, 'vendor_id' => (int)$prod['vendor_id']]);
        }
        if (function_exists('cache_invalidate_product')) {
            cache_invalidate_product($productId, (string)$prod['slug']);
        }
        self::notifyOwners($pdo, (int)$prod['vendor_id'], 'vendor_product_rejected', [
            'vendor_name'      => (string)$prod['vendor_name'],
            'product_name'     => (string)$prod['name'],
            'rejection_reason' => $reason,
        ], $productId);

        return true;
    }

    public static function setAdminHold(PDO $pdo, int $productId, bool $hold): bool
    {
        $st = $pdo->prepare('SELECT vendor_id, slug FROM products WHERE id = :id AND deleted_at IS NULL LIMIT 1');
        $st->execute([':id' => $productId]);
        $prod = $st->fetch(PDO::FETCH_ASSOC);
        if (!$prod) {
            return false;
        }
        if ($hold) {
            $pdo->prepare("UPDATE products SET admin_hold = 1, status = 'inactive' WHERE id = :id")->execute([':id' => $productId]);
        } else {
            $pdo->prepare('UPDATE products SET admin_hold = 0 WHERE id = :id')->execute([':id' => $productId]);
        }
        if (function_exists('hook_fire')) {
            hook_fire('vendor.product.held', ['product_id' => $productId, 'vendor_id' => (int)$prod['vendor_id'], 'hold' => $hold]);
        }
        if (function_exists('cache_invalidate_product')) {
            cache_invalidate_product($productId, (string)$prod['slug']);
        }
        return true;
    }

    public static function revertChange(PDO $pdo, int $changeId, int $adminId): bool
    {
        $st = $pdo->prepare(
            "SELECT vpc.*, p.*
             FROM vendor_product_changes vpc
             INNER JOIN products p ON p.id = vpc.product_id
             WHERE vpc.id = :cid AND vpc.review_status = 'pending' AND p.deleted_at IS NULL
             LIMIT 1"
        );
        $st->execute([':cid' => $changeId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return false;
        }

        $prev = json_decode((string)$row['previous_json'], true);
        if (!is_array($prev)) {
            return false;
        }

        $payload = [
            'name'              => $prev['name'] ?? $row['name'],
            'slug'              => $prev['slug'] ?? $row['slug'],
            'sku'               => array_key_exists('sku', $prev) ? $prev['sku'] : $row['sku'],
            'category_id'       => array_key_exists('category_id', $prev) ? $prev['category_id'] : $row['category_id'],
            'short_description' => array_key_exists('short_description', $prev) ? $prev['short_description'] : $row['short_description'],
            'description'       => array_key_exists('description', $prev) ? $prev['description'] : $row['description'],
            'brand'             => array_key_exists('brand', $prev) ? $prev['brand'] : $row['brand'],
            'weight_g'          => array_key_exists('weight_g', $prev) ? $prev['weight_g'] : $row['weight_g'],
            'price'             => $row['price'],
            'sale_price'        => $row['sale_price'],
            'stock'             => $row['stock'],
            'product_type'      => $row['product_type'],
            'status'            => $row['status'],
            'track_inventory'   => $row['track_inventory'],
            'allow_backorder'   => $row['allow_backorder'],
            'low_stock_threshold' => $row['low_stock_threshold'],
        ];

        $writer = new ProductWriter($pdo);
        $res = $writer->save($payload, (int)$row['product_id'], ['actor_type' => 'admin']);
        if (!$res['ok']) {
            return false;
        }

        $pdo->prepare(
            "UPDATE vendor_product_changes
             SET review_status = 'reverted', reviewed_by = :aid, reviewed_at = NOW()
             WHERE id = :cid"
        )->execute([':aid' => $adminId, ':cid' => $changeId]);

        return true;
    }

    /**
     * @param array<string, string> $vars
     */
    private static function notifyOwners(PDO $pdo, int $vendorId, string $slug, array $vars, int $productId): void
    {
        if (!function_exists('mail_queue_template')) {
            return;
        }
        $st = $pdo->prepare(
            "SELECT email, name FROM vendor_users WHERE vendor_id = :vid AND role = 'owner' AND status = 'active'"
        );
        $st->execute([':vid' => $vendorId]);
        $vars['site_name'] = function_exists('setting') ? (string)setting('site_name', 'Jinishpotro') : 'Jinishpotro';
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $o) {
            mail_queue_template($slug, (string)$o['email'], (string)$o['name'], $vars, [
                'related_type' => 'product',
                'related_id'   => $productId,
            ]);
        }
    }
}
