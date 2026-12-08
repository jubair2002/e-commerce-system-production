<?php

declare(strict_types=1);

namespace App\Domain\Catalog;

use PDO;

/**
 * Store-wide slug and SKU uniqueness validator (including Recycle Bin awareness).
 */
final class SkuValidator
{
    public static function validateProductSlug(PDO $pdo, string $slug, int $excludeProductId = 0): ?string
    {
        $slug = trim($slug);
        if ($slug === '') {
            return null;
        }
        $stmt = $pdo->prepare('SELECT id, deleted_at FROM products WHERE slug = ? AND id <> ? LIMIT 1');
        $stmt->execute([$slug, $excludeProductId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            if (!empty($row['deleted_at'])) {
                return "The slug \"{$slug}\" is used by a product in the Recycle Bin: restore it or delete it permanently.";
            }
            return "The slug \"{$slug}\" is already in use by another product.";
        }
        return null;
    }

    public static function validateSku(PDO $pdo, string $sku, int $excludeProductId = 0): ?string
    {
        $sku = trim($sku);
        if ($sku === '') {
            return null;
        }
        $stmt = $pdo->prepare(
            'SELECT id, deleted_at FROM products WHERE sku = ? AND id <> ?
             UNION ALL
             SELECT p.id, p.deleted_at FROM product_variants pv
             JOIN products p ON p.id = pv.product_id
             WHERE pv.sku = ? AND pv.product_id <> ?
             LIMIT 1'
        );
        $stmt->execute([$sku, $excludeProductId, $sku, $excludeProductId]);
        $hit = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($hit) {
            if (!empty($hit['deleted_at'])) {
                return "The SKU \"{$sku}\" is used by a product in the Recycle Bin: restore it or delete it permanently.";
            }
            return "The SKU \"{$sku}\" is already in use by another product or variant.";
        }
        return null;
    }
}
