<?php

declare(strict_types=1);

namespace App\Seller;

use PDO;
use RuntimeException;

/**
 * Central tenant-scoping gate for all seller-portal queries.
 * Constructed strictly from the authenticated session vendor_id.
 */
final class ScopedQuery
{
    private PDO $pdo;
    private int $vendorId;

    public function __construct(PDO $pdo, int $vendorId)
    {
        if ($vendorId <= 0) {
            throw new RuntimeException('Invalid vendor scope.');
        }
        $this->pdo = $pdo;
        $this->vendorId = $vendorId;
    }

    public function forVendor(): int
    {
        return $this->vendorId;
    }

    public function pdo(): PDO
    {
        return $this->pdo;
    }

    /**
     * Fetch a product owned by this vendor (not hard-deleted), or null.
     *
     * @return array<string, mixed>|null
     */
    public function ownProduct(int $productId, bool $includeDeleted = false): ?array
    {
        if ($productId <= 0) {
            return null;
        }
        $sql = 'SELECT * FROM products WHERE id = :id AND vendor_id = :vid';
        if (!$includeDeleted) {
            $sql .= ' AND deleted_at IS NULL';
        }
        $sql .= ' LIMIT 1';

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':id' => $productId, ':vid' => $this->vendorId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row !== false ? $row : null;
    }

    /**
     * Fetch a variant belonging to a product owned by this vendor, or null.
     *
     * @return array<string, mixed>|null
     */
    public function ownVariant(int $variantId): ?array
    {
        if ($variantId <= 0) {
            return null;
        }
        $stmt = $this->pdo->prepare(
            'SELECT pv.*, p.vendor_id
             FROM product_variants pv
             INNER JOIN products p ON p.id = pv.product_id
             WHERE pv.id = :id AND p.vendor_id = :vid AND p.deleted_at IS NULL
             LIMIT 1'
        );
        $stmt->execute([':id' => $variantId, ':vid' => $this->vendorId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row !== false ? $row : null;
    }

    /**
     * Fetch a vendor_order owned by this vendor, or null.
     *
     * @return array<string, mixed>|null
     */
    public function ownOrder(int $vendorOrderId): ?array
    {
        if ($vendorOrderId <= 0) {
            return null;
        }
        $stmt = $this->pdo->prepare(
            'SELECT * FROM vendor_orders WHERE id = :id AND vendor_id = :vid LIMIT 1'
        );
        $stmt->execute([':id' => $vendorOrderId, ':vid' => $this->vendorId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row !== false ? $row : null;
    }

    /**
     * Fetch a product image owned by this vendor, or null.
     *
     * @return array<string, mixed>|null
     */
    public function ownProductImage(int $imageId): ?array
    {
        if ($imageId <= 0) {
            return null;
        }
        $stmt = $this->pdo->prepare(
            'SELECT pi.*, p.vendor_id
             FROM product_images pi
             INNER JOIN products p ON p.id = pi.product_id
             WHERE pi.id = :id AND p.vendor_id = :vid AND p.deleted_at IS NULL
             LIMIT 1'
        );
        $stmt->execute([':id' => $imageId, ':vid' => $this->vendorId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row !== false ? $row : null;
    }

    /**
     * Assert that a row or resource belongs to this vendor.
     *
     * @param array<string, mixed>|null $row
     * @return array<string, mixed>
     */
    public function assertOwnership(?array $row, string $label = 'Resource'): array
    {
        if ($row === null || (int)($row['vendor_id'] ?? 0) !== $this->vendorId) {
            throw new RuntimeException($label . ' not found or access denied.', 404);
        }
        return $row;
    }
}
