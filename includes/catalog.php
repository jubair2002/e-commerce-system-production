<?php
/**
 * Catalog helpers: products, options, variants, pricing, and availability.
 */
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/FileCache.php';

/**
 * Fetch a single product by ID (any status).
 */
function product_get(int $id, bool $forceReload = false): ?array
{
    static $runtimeCache = [];
    if (!$forceReload && array_key_exists($id, $runtimeCache)) {
        return $runtimeCache[$id];
    }
    $stmt = db()->prepare("SELECT * FROM products WHERE id = :id LIMIT 1");
    $stmt->execute([':id' => $id]);
    $row = $stmt->fetch();
    $runtimeCache[$id] = $row ?: null;
    return $runtimeCache[$id];
}

function product_is_publicly_visible(?array $product): bool
{
    return \App\Domain\Catalog\Visibility::isPubliclyVisible($product, db());
}

/**
 * Fetch a product by slug for storefront (active, approved, non-deleted, active vendor).
 */
function product_get_by_slug(string $slug, bool $forceReload = false): ?array
{
    static $runtimeCache = [];
    if (!$forceReload && array_key_exists($slug, $runtimeCache)) {
        return $runtimeCache[$slug];
    }
    $fetcher = static function () use ($slug): ?array {
        $vis = \App\Domain\Catalog\Visibility::publicSql('p');
        $stmt = db()->prepare("SELECT p.* FROM products p WHERE p.slug = :slug AND {$vis} LIMIT 1");
        $stmt->execute([':slug' => $slug]);
        $row = $stmt->fetch();
        return $row ?: null;
    };
    $row = $forceReload
        ? $fetcher()
        : FileCache::driver()->remember('products:slug:' . sha1($slug), 120, $fetcher, true);
    $runtimeCache[$slug] = $row;
    return $row;
}

/**
 * Get all options with their values for a product (cached 10 min).
 * Returns: [ ['id','name','display_type','values'=>[['id','value','swatch_hex']]] ] ordered by position.
 */
function product_options_get(int $productId): array
{
    return FileCache::remember("products:options:{$productId}", 600, function () use ($productId) {
        $stmtOpt = db()->prepare(
            "SELECT id, name, display_type, position
             FROM product_options
             WHERE product_id = :pid
             ORDER BY position ASC, id ASC"
        );
        $stmtOpt->execute([':pid' => $productId]);
        $options = $stmtOpt->fetchAll();
        if (!$options) {
            return [];
        }

        $optIds = array_map('intval', array_column($options, 'id'));
        $placeholders = implode(',', array_fill(0, count($optIds), '?'));

        $stmtVal = db()->prepare(
            "SELECT id, option_id, value, swatch_hex, position
             FROM product_option_values
             WHERE option_id IN ($placeholders)
             ORDER BY position ASC, id ASC"
        );
        $stmtVal->execute($optIds);
        $allValues = $stmtVal->fetchAll();

        $valuesByOpt = [];
        foreach ($allValues as $val) {
            $hex = $val['swatch_hex'];
            $valuesByOpt[$val['option_id']][] = [
                'id'         => (int)$val['id'],
                'value'      => $val['value'],
                'swatch_hex' => $hex,
            ];
        }

        $result = [];
        foreach ($options as $opt) {
            $isSwatch = ($opt['display_type'] ?? '') === 'swatch';
            $optVals = $valuesByOpt[$opt['id']] ?? [];
            if ($isSwatch) {
                foreach ($optVals as &$ov) {
                    if (empty($ov['swatch_hex']) && function_exists('color_name_to_hex')) {
                        $ov['swatch_hex'] = color_name_to_hex($ov['value']) ?: '#3b82f6';
                    }
                }
                unset($ov);
            }
            $result[] = [
                'id'           => (int)$opt['id'],
                'name'         => $opt['name'],
                'display_type' => $opt['display_type'],
                'position'     => (int)$opt['position'],
                'values'       => $optVals,
            ];
        }

        return $result;
    });
}

/**
 * Get all variants for a product.
 * Each variant includes:
 * - option_value_ids: array map [option_id => value_id]
 * - label: formatted string, e.g. "Size: M / Color: Red"
 */
function variants_get(int $productId, bool $onlyActive = true): array
{
    $cacheKey = $onlyActive ? "products:variants:active:{$productId}" : null;
    if ($cacheKey !== null) {
        $cached = FileCache::get($cacheKey);
        if (is_array($cached)) {
            return $cached;
        }
    }

    $sql = "SELECT * FROM product_variants WHERE product_id = :pid";
    if ($onlyActive) {
        $sql .= " AND status = 'active'";
    }
    $sql .= " ORDER BY position ASC, id ASC";

    $stmt = db()->prepare($sql);
    $stmt->execute([':pid' => $productId]);
    $variants = $stmt->fetchAll();
    if (!$variants) {
        if ($cacheKey !== null) {
            FileCache::set($cacheKey, [], 600);
        }
        return [];
    }

    $variantIds = array_map('intval', array_column($variants, 'id'));
    $placeholders = implode(',', array_fill(0, count($variantIds), '?'));

    $valSql = "
        SELECT pvv.variant_id, pvv.option_id, pvv.option_value_id,
               po.name AS option_name, pov.value AS option_value
        FROM product_variant_values pvv
        JOIN product_options po ON po.id = pvv.option_id
        JOIN product_option_values pov ON pov.id = pvv.option_value_id
        WHERE pvv.variant_id IN ($placeholders)
        ORDER BY po.position ASC, po.id ASC
    ";
    $stmtVals = db()->prepare($valSql);
    $stmtVals->execute($variantIds);
    $rows = $stmtVals->fetchAll();

    $map = [];
    $labels = [];
    $combos = [];
    foreach ($rows as $r) {
        $vid  = (int)$r['variant_id'];
        $oid  = (int)$r['option_id'];
        $ovid = (int)$r['option_value_id'];
        $map[$vid][$oid] = $ovid;
        $labels[$vid][] = $r['option_name'] . ': ' . $r['option_value'];
        $combos[$vid][] = [
            'option_id'   => $oid,
            'option_name' => $r['option_name'],
            'value_id'    => $ovid,
            'value'       => $r['option_value'],
        ];
    }

    foreach ($variants as &$v) {
        $vid = (int)$v['id'];
        $v['id'] = $vid;
        $v['product_id'] = (int)$v['product_id'];
        $v['stock'] = (int)$v['stock'];
        $v['option_value_ids'] = $map[$vid] ?? [];
        $v['combo'] = $combos[$vid] ?? [];
        $v['label'] = !empty($labels[$vid]) ? implode(' / ', $labels[$vid]) : ($v['sku'] ?: 'Default');
    }
    unset($v);

    if ($cacheKey !== null) {
        FileCache::set($cacheKey, $variants, 600);
    }

    return $variants;
}

/**
 * Fetch a single variant by ID, including hydrated option_value_ids and label.
 */
function variant_get(int $variantId, bool $forceReload = false): ?array
{
    static $runtimeCache = [];
    if (!$forceReload && array_key_exists($variantId, $runtimeCache)) {
        return $runtimeCache[$variantId];
    }

    $stmt = db()->prepare("SELECT * FROM product_variants WHERE id = :id LIMIT 1");
    $stmt->execute([':id' => $variantId]);
    $v = $stmt->fetch();
    if (!$v) {
        $runtimeCache[$variantId] = null;
        return null;
    }

    $valSql = "
        SELECT pvv.option_id, pvv.option_value_id,
               po.name AS option_name, pov.value AS option_value
        FROM product_variant_values pvv
        JOIN product_options po ON po.id = pvv.option_id
        JOIN product_option_values pov ON pov.id = pvv.option_value_id
        WHERE pvv.variant_id = :vid
        ORDER BY po.position ASC, po.id ASC
    ";
    $stmtVals = db()->prepare($valSql);
    $stmtVals->execute([':vid' => $variantId]);
    $rows = $stmtVals->fetchAll();

    $map = [];
    $labels = [];
    foreach ($rows as $r) {
        $oid  = (int)$r['option_id'];
        $ovid = (int)$r['option_value_id'];
        $map[$oid] = $ovid;
        $labels[] = $r['option_name'] . ': ' . $r['option_value'];
    }

    $v['id'] = (int)$v['id'];
    $v['product_id'] = (int)$v['product_id'];
    $v['stock'] = (int)$v['stock'];
    $v['option_value_ids'] = $map;
    $v['label'] = !empty($labels) ? implode(' / ', $labels) : ($v['sku'] ?: 'Default');

    $runtimeCache[$variantId] = $v;
    return $v;
}

/**
 * Effective price for a variant in context of its product.
 * Hierarchy: variant sale_price -> variant price -> product sale_price -> product price.
 */
function variant_effective_price(array $variant, array $product): float
{
    if (isset($variant['sale_price']) && $variant['sale_price'] !== null && (float)$variant['sale_price'] > 0) {
        return (float)$variant['sale_price'];
    }
    if (isset($variant['price']) && $variant['price'] !== null && (float)$variant['price'] > 0) {
        return (float)$variant['price'];
    }
    if (isset($product['sale_price']) && $product['sale_price'] !== null && (float)$product['sale_price'] > 0) {
        return (float)$product['sale_price'];
    }
    return (float)($product['price'] ?? 0.0);
}

/** Products shoppers may order without limit: pre-orders, back orders and products whose stock is not tracked. */
function product_sells_without_stock(array $product): bool
{
    return !empty($product['is_preorder'])
        || !empty($product['allow_backorder'])
        || (isset($product['track_inventory']) && (int)$product['track_inventory'] === 0);
}

/** What shoppers are told: 'preorder', 'in_stock', 'backorder' or 'sold_out'. */
function product_sale_state(array $product, int $stock): string
{
    if (!empty($product['is_preorder'])) {
        return 'preorder';
    }
    if ($stock > 0 || (isset($product['track_inventory']) && (int)$product['track_inventory'] === 0)) {
        return 'in_stock';
    }
    return !empty($product['allow_backorder']) ? 'backorder' : 'sold_out';
}

/**
 * Available quantity for a variant.
 */
function variant_available_qty(array $variant, array $product): int
{
    if (product_sells_without_stock($product)) {
        return 999999;
    }
    return max(0, (int)($variant['stock'] ?? 0));
}

/**
 * Available quantity for a product using v_product_stock.
 */
function product_available_qty(int $productId): int
{
    $p = product_get($productId);
    if (!$p) {
        return 0;
    }
    if (product_sells_without_stock($p)) {
        return 999999;
    }

    try {
        $stmt = db()->prepare("SELECT total_stock FROM v_product_stock WHERE product_id = :pid LIMIT 1");
        $stmt->execute([':pid' => $productId]);
        $val = $stmt->fetchColumn();
        if ($val !== false && $val !== null) {
            return max(0, (int)$val);
        }
    } catch (Throwable $e) {
        // Fallback to product.stock if view query fails
    }

    return max(0, (int)($p['stock'] ?? 0));
}

/**
 * Compute the option hash for a combination of option value IDs.
 * Matches product_variants.option_hash: md5 of sorted option_value IDs.
 */
function variant_hash(array $optionValueIds): string
{
    $ids = array_values(array_map('intval', $optionValueIds));
    sort($ids, SORT_NUMERIC);
    return md5(implode('-', $ids));
}

/**
 * Get all gallery images for a product, sorted with primary first (cached 10 min).
 */
function product_gallery_images(int $productId): array
{
    return FileCache::remember("products:gallery:{$productId}", 600, function () use ($productId) {
        $stmt = db()->prepare(
            "SELECT * FROM product_images
             WHERE product_id = :pid
             ORDER BY is_primary DESC, position ASC, id ASC"
        );
        $stmt->execute([':pid' => $productId]);
        return $stmt->fetchAll() ?: [];
    });
}

/**
 * Get the second image filename for product card hover transition.
 */
function product_second_image(int $productId): ?string
{
    $stmt = db()->prepare(
        "SELECT filename FROM product_images
         WHERE product_id = :pid AND is_primary = 0
         ORDER BY position ASC, id ASC LIMIT 1"
    );
    $stmt->execute([':pid' => $productId]);
    $res = $stmt->fetchColumn();
    return $res ?: null;
}

/**
 * Get color swatches for product cards (up to 5 + count).
 */
function product_color_swatches(int $productId): array
{
    $stmt = db()->prepare(
        "SELECT pov.value, pov.swatch_hex
         FROM product_option_values pov
         JOIN product_options po ON po.id = pov.option_id
         WHERE po.product_id = :pid
           AND (po.display_type = 'color' OR LOWER(po.name) IN ('color', 'colour'))
         GROUP BY pov.value, pov.swatch_hex
         ORDER BY MIN(pov.position) ASC, MIN(pov.id) ASC"
    );
    $stmt->execute([':pid' => $productId]);
    return $stmt->fetchAll() ?: [];
}

/**
 * Increment product_sales_summary when an order is completed or paid.
 */
function product_sales_summary_record_order(int $orderId, ?PDO $pdo = null): void
{
    $pdo = $pdo ?: db();
    try {
        $stmt = $pdo->prepare(
            "INSERT INTO product_sales_summary (product_id, variant_id, variant_label, units, revenue, orders_count, last_sale)
             SELECT oi.product_id, COALESCE(oi.variant_id, 0), MAX(oi.variant_label),
                    COALESCE(SUM(oi.quantity), 0), COALESCE(SUM(oi.line_total), 0.00), 1, MAX(o.created_at)
             FROM order_items oi
             JOIN orders o ON o.id = oi.order_id
             WHERE oi.order_id = :oid AND oi.product_id IS NOT NULL
             GROUP BY oi.product_id, COALESCE(oi.variant_id, 0)
             ON DUPLICATE KEY UPDATE
                units        = product_sales_summary.units + VALUES(units),
                revenue      = product_sales_summary.revenue + VALUES(revenue),
                orders_count = product_sales_summary.orders_count + 1,
                last_sale    = GREATEST(COALESCE(product_sales_summary.last_sale, '1970-01-01'), VALUES(last_sale))"
        );
        $stmt->execute([':oid' => $orderId]);
    } catch (Throwable $e) {
        error_log("Failed to record product_sales_summary for order #{$orderId}: " . $e->getMessage());
    }
}

/**
 * Decrement product_sales_summary if a completed order is cancelled.
 */
function product_sales_summary_reverse_order(int $orderId, ?PDO $pdo = null): void
{
    $pdo = $pdo ?: db();
    try {
        $stmt = $pdo->prepare(
            "UPDATE product_sales_summary pss
             JOIN (
                 SELECT product_id, COALESCE(variant_id, 0) AS vid,
                        SUM(quantity) AS units, SUM(line_total) AS revenue
                 FROM order_items
                 WHERE order_id = :oid AND product_id IS NOT NULL
                 GROUP BY product_id, COALESCE(variant_id, 0)
             ) oi ON oi.product_id = pss.product_id AND oi.vid = pss.variant_id
             SET pss.units = GREATEST(0, CAST(pss.units AS SIGNED) - oi.units),
                 pss.revenue = GREATEST(0.00, pss.revenue - oi.revenue),
                 pss.orders_count = GREATEST(0, CAST(pss.orders_count AS SIGNED) - 1)"
        );
        $stmt->execute([':oid' => $orderId]);
    } catch (Throwable $e) {
        error_log("Failed to reverse product_sales_summary for order #{$orderId}: " . $e->getMessage());
    }
}

/**
 * Get active storefront banners for a given placement (cached 15 min).
 */
function storefront_banners_get(string $placement = 'hero'): array
{
    return FileCache::remember("banners:{$placement}", 900, function () use ($placement) {
        $now = date('Y-m-d H:i:s');
        $stmt = db()->prepare(
            "SELECT * FROM storefront_banners
             WHERE placement = :plc
               AND status = 'active'
               AND (starts_at IS NULL OR starts_at <= :n1)
               AND (ends_at IS NULL OR ends_at >= :n2)
             ORDER BY position ASC, id ASC"
        );
        $stmt->execute([':plc' => $placement, ':n1' => $now, ':n2' => $now]);
        return $stmt->fetchAll() ?: [];
    });
}

/**
 * Get delivery estimate string from active shipping methods (cached 60 min).
 */
function shipping_delivery_estimate(): ?string
{
    return FileCache::remember('shipping:delivery_estimate', 3600, function () {
        try {
            $stmt = db()->query(
                "SELECT MIN(min_days) AS min_d, MAX(max_days) AS max_d
                 FROM shipping_methods
                 WHERE status = 'active'"
            );
            $row = $stmt->fetch();
            if ($row && !empty($row['max_d'])) {
                $min = (int)($row['min_d'] ?: 1);
                $max = (int)$row['max_d'];
                return "{$min}–{$max} business days";
            }
        } catch (Throwable $e) {}
        return '2–4 business days';
    });
}

/**
 * Get available option values across all active products for shop filters (cached 15 min).
 */
function storefront_filter_options(): array
{
    return FileCache::remember('filters:options', 900, function () {
        try {
            $stmt = db()->query(
                "SELECT po.name AS option_name, po.display_type, pov.id AS value_id, pov.value, pov.swatch_hex
                 FROM product_option_values pov
                 JOIN product_options po ON po.id = pov.option_id
                 JOIN products p ON p.id = po.product_id
                 WHERE " . \App\Domain\Catalog\Visibility::publicSql('p') . "
                 GROUP BY po.name, pov.value
                 ORDER BY po.name ASC, pov.position ASC, pov.value ASC"
            );
            $rows = $stmt->fetchAll() ?: [];
            $grouped = [];
            foreach ($rows as $r) {
                $name = $r['option_name'];
                if (!isset($grouped[$name])) {
                    $grouped[$name] = [
                        'name'         => $name,
                        'display_type' => $r['display_type'],
                        'values'       => [],
                    ];
                }
                $grouped[$name]['values'][] = [
                    'id'         => (int)$r['value_id'],
                    'value'      => $r['value'],
                    'swatch_hex' => $r['swatch_hex'],
                ];
            }
            return $grouped;
        } catch (Throwable $e) {
            return [];
        }
    });
}

/**
 * Attach second_image + swatches to a list of product rows (in place).
 * Executes exactly 2 batch queries for any number of products to eliminate N+1 overhead.
 */
function products_attach_card_data(array &$products): void
{
    if (!$products) return;
    $ids = array_values(array_unique(array_filter(array_map('intval', array_column($products, 'id')))));
    if (!$ids) return;
    $in  = implode(',', array_fill(0, count($ids), '?'));

    $second = [];
    $primaryGallery = [];
    try {
        $st = db()->prepare(
            "SELECT product_id, filename, is_primary FROM product_images
             WHERE product_id IN ($in)
             ORDER BY product_id, is_primary DESC, position, id"
        );
        $st->execute($ids);
        foreach ($st->fetchAll() as $r) {
            $pId = (int)$r['product_id'];
            if (!empty($r['is_primary']) && !isset($primaryGallery[$pId])) {
                $primaryGallery[$pId] = $r['filename'];
            }
            if (empty($r['is_primary']) && !isset($second[$pId])) {
                $second[$pId] = $r['filename'];
            }
        }
    } catch (Throwable $e) {}

    $sw = [];
    try {
        $st = db()->prepare(
            "SELECT po.product_id, pov.value, pov.swatch_hex
             FROM product_option_values pov
             JOIN product_options po ON po.id = pov.option_id
             WHERE po.product_id IN ($in)
               AND (po.display_type IN ('color','swatch') OR LOWER(po.name) IN ('color','colour'))
             ORDER BY po.product_id, pov.position, pov.id"
        );
        $st->execute($ids);
        foreach ($st->fetchAll() as $r) {
            $sw[$r['product_id']][] = ['value' => $r['value'], 'swatch_hex' => $r['swatch_hex']];
        }
    } catch (Throwable $e) {}

    // Attach accurate variant stock totals from v_product_stock
    $stockData = [];
    try {
        $st = db()->prepare(
            "SELECT s.product_id, s.total_stock, s.variant_count, p.is_preorder
             FROM v_product_stock s JOIN products p ON p.id = s.product_id
             WHERE s.product_id IN ($in)"
        );
        $st->execute($ids);
        foreach ($st->fetchAll() as $r) {
            $stockData[(int)$r['product_id']] = [
                'total_stock'   => (int)$r['total_stock'],
                'variant_count' => (int)$r['variant_count'],
                'is_preorder'   => (int)$r['is_preorder'],
            ];
        }
    } catch (Throwable $e) {}

    foreach ($products as &$p) {
        $pid = (int)$p['id'];
        if (empty($p['image']) && !empty($primaryGallery[$pid])) {
            $p['image'] = $primaryGallery[$pid];
        }
        $p['second_image'] = $second[$pid] ?? ''; // '' (not null) so the card won't re-query
        $p['swatches']     = $sw[$pid] ?? [];
        if (isset($stockData[$pid])) {
            $p['calculated_stock'] = $stockData[$pid]['total_stock'];
            $p['variant_count']    = $stockData[$pid]['variant_count'];
            $p['is_preorder']      = $stockData[$pid]['is_preorder'];
        } else {
            $p['calculated_stock'] = (int)($p['stock'] ?? 0);
            $p['variant_count']    = 0;
        }
    }
    unset($p);
}

/**
 * Recalculate average rating and review count for a product.
 */
function product_recalculate_rating(int $productId): void
{
    try {
        $stmt = db()->prepare("
            SELECT COUNT(*) as cnt, AVG(rating) as avg_score 
            FROM product_reviews 
            WHERE product_id = ? AND status = 'approved'
        ");
        $stmt->execute([$productId]);
        $res = $stmt->fetch(PDO::FETCH_ASSOC);
        $cnt = (int)($res['cnt'] ?? 0);
        $avg = $cnt > 0 ? round((float)$res['avg_score'], 2) : 0.00;

        $upd = db()->prepare("UPDATE products SET rating_count = ?, rating_avg = ? WHERE id = ?");
        $upd->execute([$cnt, $avg, $productId]);
        if (function_exists('cache_invalidate_reviews')) {
            cache_invalidate_reviews($productId);
        }
    } catch (Throwable $e) {}
}


