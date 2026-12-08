<?php

declare(strict_types=1);

namespace App\Domain\Catalog;

use PDO;

/**
 * Central public visibility gate for catalog products.
 * A product is publicly visible iff:
 *   - status = 'active'
 *   - deleted_at IS NULL
 *   - approval_status = 'approved'
 *   - vendor_id IS NULL OR vendor's status = 'active'
 */
final class Visibility
{
    /**
     * SQL predicate for public-facing product queries.
     */
    public static function publicSql(string $alias = 'p'): string
    {
        $a = $alias !== '' ? (rtrim($alias, '.') . '.') : '';
        return "({$a}status = 'active' AND {$a}deleted_at IS NULL AND {$a}approval_status = 'approved' AND ({$a}vendor_id IS NULL OR EXISTS (SELECT 1 FROM vendors _vis_v WHERE _vis_v.id = {$a}vendor_id AND _vis_v.status = 'active')))";
    }

    /**
     * Single-row PHP check matching publicSql().
     *
     * @param array<string, mixed>|null $product
     */
    public static function isPubliclyVisible(?array $product, ?PDO $pdo = null): bool
    {
        if (!$product) {
            return false;
        }
        if (($product['status'] ?? '') !== 'active') {
            return false;
        }
        if (!empty($product['deleted_at'])) {
            return false;
        }
        if (($product['approval_status'] ?? 'approved') !== 'approved') {
            return false;
        }

        $vendorId = isset($product['vendor_id']) && $product['vendor_id'] !== null && $product['vendor_id'] !== ''
            ? (int)$product['vendor_id']
            : 0;
        if ($vendorId <= 0) {
            return true;
        }

        if (isset($product['vendor_status'])) {
            return $product['vendor_status'] === 'active';
        }

        $db = $pdo ?? (function_exists('db') ? db() : null);
        if ($db === null) {
            return false;
        }
        $stmt = $db->prepare('SELECT status FROM vendors WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $vendorId]);
        return $stmt->fetchColumn() === 'active';
    }
}
