<?php

declare(strict_types=1);

namespace App\Domain\Catalog;

use PDO;
use RuntimeException;
use Throwable;

/**
 * Shared catalog writer for creating/updating simple and variable products.
 * Enforces store-wide SKU/slug uniqueness, variant matrix persistence, and
 * tenant ownership when a vendor_id context is provided.
 */
final class ProductWriter
{
    private PDO $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    /**
     * Validate product payload without mutating DB.
     *
     * @param array<string, mixed> $input
     * @return string[]
     */
    public function validate(array $input, int $productId = 0): array
    {
        $errors = [];
        $name = trim((string)($input['name'] ?? ''));
        $slug = trim((string)($input['slug'] ?? ''));
        $sku  = trim((string)($input['sku'] ?? ''));
        $price = $input['price'] ?? '';
        $salePrice = $input['sale_price'] ?? '';
        $productType = (($input['product_type'] ?? 'simple') === 'variable') ? 'variable' : 'simple';

        if ($name === '') {
            $errors[] = 'Product name is required.';
        }
        if ($price === '' || !is_numeric($price) || (float)$price < 0) {
            $errors[] = 'Valid price is required.';
        }
        if ($salePrice !== '' && $salePrice !== null) {
            if (!is_numeric($salePrice) || (float)$salePrice < 0) {
                $errors[] = 'Sale price must be a non-negative number.';
            } elseif (is_numeric($price) && (float)$salePrice >= (float)$price) {
                $errors[] = 'Sale price must be less than regular price.';
            }
        }

        if ($slug !== '') {
            $slugErr = SkuValidator::validateProductSlug($this->pdo, $slug, $productId);
            if ($slugErr !== null) {
                $errors[] = $slugErr;
            }
        }
        if ($sku !== '') {
            $skuErr = SkuValidator::validateSku($this->pdo, $sku, $productId);
            if ($skuErr !== null) {
                $errors[] = $skuErr;
            }
        }

        if ($productType === 'variable') {
            $variants = is_array($input['variants'] ?? null) ? $input['variants'] : [];
            $seenSkus = [];
            foreach ($variants as $v) {
                $vSku = trim((string)($v['sku'] ?? ''));
                if ($vSku === '') {
                    continue;
                }
                $low = strtolower($vSku);
                if (isset($seenSkus[$low])) {
                    $errors[] = "Duplicate variant SKU \"{$vSku}\" in submission.";
                }
                $seenSkus[$low] = true;
                if ($sku !== '' && strcasecmp($vSku, $sku) === 0) {
                    $errors[] = "Variant SKU \"{$vSku}\" matches parent product SKU.";
                }
                $vErr = SkuValidator::validateSku($this->pdo, $vSku, $productId);
                if ($vErr !== null) {
                    $errors[] = $vErr;
                }
            }
        }

        return $errors;
    }

    /**
     * Save (create or update) a product and optional options/variants.
     *
     * @param array<string, mixed> $input
     * @param array{actor_type?: string, vendor_id?: ?int, vendor_user_id?: ?int} $context
     * @return array{ok: bool, product_id: int, errors: string[], previous?: ?array<string, mixed>}
     */
    public function save(array $input, int $productId = 0, array $context = []): array
    {
        $actorType    = $context['actor_type'] ?? 'admin';
        $vendorId     = isset($context['vendor_id']) && $context['vendor_id'] !== null ? (int)$context['vendor_id'] : null;
        $vendorUserId = isset($context['vendor_user_id']) && $context['vendor_user_id'] !== null ? (int)$context['vendor_user_id'] : null;

        $existing = null;
        if ($productId > 0) {
            $st = $this->pdo->prepare('SELECT * FROM products WHERE id = :id AND deleted_at IS NULL LIMIT 1');
            $st->execute([':id' => $productId]);
            $existing = $st->fetch(PDO::FETCH_ASSOC);
            if (!$existing) {
                return ['ok' => false, 'product_id' => 0, 'errors' => ['Product not found.']];
            }
            if ($vendorId !== null && (int)$existing['vendor_id'] !== $vendorId) {
                throw new RuntimeException('Product not found or access denied.', 404);
            }
        }

        $errors = $this->validate($input, $productId);
        if ($errors !== []) {
            return ['ok' => false, 'product_id' => $productId, 'errors' => $errors];
        }

        $name        = trim((string)$input['name']);
        $rawSlug     = trim((string)($input['slug'] ?? ''));
        $baseSlug    = function_exists('slugify') ? slugify($rawSlug !== '' ? $rawSlug : $name) : strtolower(trim((string)preg_replace('/[^a-z0-9]+/i', '-', $rawSlug !== '' ? $rawSlug : $name), '-'));
        $finalSlug   = function_exists('unique_slug') ? unique_slug($baseSlug, 'products', $productId) : $baseSlug;
        $productType = (($input['product_type'] ?? 'simple') === 'variable') ? 'variable' : 'simple';
        $categoryId  = !empty($input['category_id']) ? (int)$input['category_id'] : null;
        $sku         = trim((string)($input['sku'] ?? ''));
        $price       = number_format((float)$input['price'], 2, '.', '');
        $salePrice   = (isset($input['sale_price']) && $input['sale_price'] !== '' && $input['sale_price'] !== null)
            ? number_format((float)$input['sale_price'], 2, '.', '')
            : null;
        $stock       = max(0, (int)($input['stock'] ?? 0));
        $shortDesc   = trim((string)($input['short_description'] ?? ''));
        $desc        = trim((string)($input['description'] ?? ''));
        if ($actorType === 'vendor') {
            $shortDesc = HtmlSanitizer::sanitize($shortDesc);
            $desc      = HtmlSanitizer::sanitize($desc);
        }
        $brand       = trim((string)($input['brand'] ?? ''));
        $weightG     = isset($input['weight_g']) && $input['weight_g'] !== '' ? (int)$input['weight_g'] : null;
        $lowThresh   = isset($input['low_stock_threshold']) ? max(0, (int)$input['low_stock_threshold']) : 5;
        $trackInv    = isset($input['track_inventory']) ? (int)(bool)$input['track_inventory'] : 1;
        $allowBo     = isset($input['allow_backorder']) ? (int)(bool)$input['allow_backorder'] : 0;

        // Status & approval rules
        if ($actorType === 'vendor') {
            if ($existing === null) {
                $status = 'draft';
                $approvalStatus = 'draft';
            } else {
                $approvalStatus = (string)$existing['approval_status'];
                $reqStatus = (string)($input['status'] ?? $existing['status']);
                if (!empty($existing['admin_hold'])) {
                    $status = 'inactive';
                } elseif ($approvalStatus === 'approved') {
                    $status = in_array($reqStatus, ['active', 'inactive'], true) ? $reqStatus : (string)$existing['status'];
                } else {
                    $status = (string)$existing['status'];
                }
            }
        } else {
            $status = in_array($input['status'] ?? '', ['active', 'inactive', 'draft'], true) ? (string)$input['status'] : 'active';
            $approvalStatus = $existing ? (string)$existing['approval_status'] : 'approved';
        }

        $ownTx = !$this->pdo->inTransaction();
        if ($ownTx) {
            $this->pdo->beginTransaction();
        }
        try {
            $oldStock = $existing ? (int)$existing['stock'] : 0;

            if ($existing) {
                $this->pdo->prepare(
                    'UPDATE products SET
                        category_id = :cid, name = :name, slug = :slug, product_type = :ptype, sku = :sku,
                        short_description = :sd, description = :d, price = :price, sale_price = :sp,
                        status = :st, approval_status = :app_st,
                        track_inventory = :ti, allow_backorder = :ab, low_stock_threshold = :lst,
                        weight_g = :wg, brand = :brand
                     WHERE id = :id'
                )->execute([
                    ':cid'    => $categoryId,
                    ':name'   => $name,
                    ':slug'   => $finalSlug,
                    ':ptype'  => $productType,
                    ':sku'    => $sku !== '' ? $sku : null,
                    ':sd'     => $shortDesc !== '' ? $shortDesc : null,
                    ':d'      => $desc !== '' ? $desc : null,
                    ':price'  => $price,
                    ':sp'     => $salePrice,
                    ':st'     => $status,
                    ':app_st' => $approvalStatus,
                    ':ti'     => $trackInv,
                    ':ab'     => $allowBo,
                    ':lst'    => $lowThresh,
                    ':wg'     => $weightG,
                    ':brand'  => $brand !== '' ? $brand : null,
                    ':id'     => $productId,
                ]);
            } else {
                $this->pdo->prepare(
                    'INSERT INTO products
                        (category_id, vendor_id, name, slug, product_type, sku,
                         short_description, description, price, sale_price, stock,
                         status, approval_status, track_inventory, allow_backorder, low_stock_threshold,
                         weight_g, brand)
                     VALUES
                        (:cid, :vid, :name, :slug, :ptype, :sku,
                         :sd, :d, :price, :sp, 0,
                         :st, :app_st, :ti, :ab, :lst,
                         :wg, :brand)'
                )->execute([
                    ':cid'    => $categoryId,
                    ':vid'    => $vendorId,
                    ':name'   => $name,
                    ':slug'   => $finalSlug,
                    ':ptype'  => $productType,
                    ':sku'    => $sku !== '' ? $sku : null,
                    ':sd'     => $shortDesc !== '' ? $shortDesc : null,
                    ':d'      => $desc !== '' ? $desc : null,
                    ':price'  => $price,
                    ':sp'     => $salePrice,
                    ':st'     => $status,
                    ':app_st' => $approvalStatus,
                    ':ti'     => $trackInv,
                    ':ab'     => $allowBo,
                    ':lst'    => $lowThresh,
                    ':wg'     => $weightG,
                    ':brand'  => $brand !== '' ? $brand : null,
                ]);
                $productId = (int)$this->pdo->lastInsertId();
            }

            if ($productType === 'simple') {
                $delta = $stock - $oldStock;
                if ($delta !== 0 && function_exists('stock_adjust')) {
                    $reason = ($oldStock === 0) ? 'restock' : 'manual_adjust';
                    stock_adjust(
                        $productId,
                        null,
                        $delta,
                        $reason,
                        null,
                        $actorType === 'vendor' ? 'Vendor product stock update' : 'Product stock update',
                        ['actor_type' => $actorType, 'vendor_user_id' => $vendorUserId]
                    );
                }
                $this->pdo->prepare("UPDATE product_variants SET status = 'inactive' WHERE product_id = :pid")
                    ->execute([':pid' => $productId]);
            } else {
                $this->pdo->prepare('UPDATE products SET stock = 0 WHERE id = :id')->execute([':id' => $productId]);
                $this->saveVariableMatrix($productId, $input, $actorType, $vendorUserId);
            }

            if ($ownTx) {
                $this->pdo->commit();
            }
            if (function_exists('cache_invalidate_product')) {
                cache_invalidate_product($productId, $finalSlug);
            }

            return [
                'ok'         => true,
                'product_id' => $productId,
                'errors'     => [],
                'previous'   => $existing,
            ];
        } catch (Throwable $e) {
            if ($ownTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * @param array<string, mixed> $input
     */
    private function saveVariableMatrix(int $productId, array $input, string $actorType, ?int $vendorUserId): void
    {
        $optionsInput = is_array($input['options'] ?? null) ? $input['options'] : [];
        $variantsInput = is_array($input['variants'] ?? null) ? $input['variants'] : [];
        if ($optionsInput === [] && $variantsInput === []) {
            return;
        }

        $valueMap = [];
        $activeOptIds = [];
        $pos = 0;

        $selOpt = $this->pdo->prepare('SELECT id FROM product_options WHERE product_id = :pid AND LOWER(name) = :ln LIMIT 1');
        $insOpt = $this->pdo->prepare('INSERT INTO product_options (product_id, name, display_type, position) VALUES (:pid, :n, :dt, :pos)');
        $selVal = $this->pdo->prepare('SELECT id FROM product_option_values WHERE option_id = :oid AND LOWER(value) = :lv LIMIT 1');
        $insVal = $this->pdo->prepare('INSERT INTO product_option_values (option_id, value, position) VALUES (:oid, :v, :pos)');

        foreach ($optionsInput as $opt) {
            $oName = trim((string)($opt['name'] ?? ''));
            if ($oName === '') {
                continue;
            }
            $selOpt->execute([':pid' => $productId, ':ln' => strtolower($oName)]);
            $oid = $selOpt->fetchColumn();
            if (!$oid) {
                $insOpt->execute([
                    ':pid' => $productId,
                    ':n'   => $oName,
                    ':dt'  => (string)($opt['display_type'] ?? 'button'),
                    ':pos' => $pos++,
                ]);
                $oid = (int)$this->pdo->lastInsertId();
            } else {
                $oid = (int)$oid;
            }
            $activeOptIds[] = $oid;
            $vPos = 0;
            foreach ((array)($opt['values'] ?? []) as $valStr) {
                $valStr = trim((string)$valStr);
                if ($valStr === '') {
                    continue;
                }
                $selVal->execute([':oid' => $oid, ':lv' => strtolower($valStr)]);
                $vid = $selVal->fetchColumn();
                if (!$vid) {
                    $insVal->execute([':oid' => $oid, ':v' => $valStr, ':pos' => $vPos++]);
                    $vid = (int)$this->pdo->lastInsertId();
                } else {
                    $vid = (int)$vid;
                }
                $valueMap[$oName][$valStr] = ['option_id' => $oid, 'value_id' => $vid];
            }
        }

        $insVar = $this->pdo->prepare(
            'INSERT INTO product_variants (product_id, sku, price, sale_price, stock, option_hash, status)
             VALUES (:pid, :sku, :p, :sp, 0, :ohash, :st)'
        );
        $updVar = $this->pdo->prepare(
            'UPDATE product_variants SET sku = :sku, price = :p, sale_price = :sp, status = :st WHERE id = :id AND product_id = :pid'
        );
        $selVarByHash = $this->pdo->prepare('SELECT id, stock FROM product_variants WHERE product_id = :pid AND option_hash = :ohash LIMIT 1');
        $insPvv = $this->pdo->prepare('INSERT IGNORE INTO product_variant_values (variant_id, option_id, option_value_id) VALUES (:vid, :oid, :ovid)');

        foreach ($variantsInput as $v) {
            $pairs = is_array($v['options'] ?? null) ? $v['options'] : [];
            $pairIds = [];
            foreach ($pairs as $optName => $valName) {
                if (isset($valueMap[$optName][$valName])) {
                    $pairIds[] = $valueMap[$optName][$valName];
                }
            }
            $valIds = array_map(static fn ($x) => (int)$x['value_id'], $pairIds);
            sort($valIds, SORT_NUMERIC);
            $optHash = function_exists('variant_option_hash')
                ? variant_option_hash($valIds)
                : md5(implode(',', $valIds));

            $vSku = trim((string)($v['sku'] ?? ''));
            $vPrice = isset($v['price']) && $v['price'] !== '' ? number_format((float)$v['price'], 2, '.', '') : null;
            $vSale  = isset($v['sale_price']) && $v['sale_price'] !== '' ? number_format((float)$v['sale_price'], 2, '.', '') : null;
            $vStock = max(0, (int)($v['stock'] ?? 0));
            $rawSt  = (string)($v['status'] ?? 'active');
            $vStatus = in_array($rawSt, ['active', 'inactive'], true) ? $rawSt : 'active';

            $selVarByHash->execute([':pid' => $productId, ':ohash' => $optHash]);
            $existingVar = $selVarByHash->fetch(PDO::FETCH_ASSOC);

            if ($existingVar) {
                $variantId = (int)$existingVar['id'];
                $oldVarStock = (int)$existingVar['stock'];
                $updVar->execute([
                    ':sku' => $vSku !== '' ? $vSku : null,
                    ':p'   => $vPrice,
                    ':sp'  => $vSale,
                    ':st'  => $vStatus,
                    ':id'  => $variantId,
                    ':pid' => $productId,
                ]);
            } else {
                $insVar->execute([
                    ':pid'   => $productId,
                    ':sku'   => $vSku !== '' ? $vSku : null,
                    ':p'     => $vPrice,
                    ':sp'    => $vSale,
                    ':ohash' => $optHash,
                    ':st'    => $vStatus,
                ]);
                $variantId = (int)$this->pdo->lastInsertId();
                $oldVarStock = 0;
                foreach ($pairIds as $p) {
                    $insPvv->execute([':vid' => $variantId, ':oid' => $p['option_id'], ':ovid' => $p['value_id']]);
                }
            }

            $delta = $vStock - $oldVarStock;
            if ($delta !== 0 && function_exists('stock_adjust')) {
                $reason = ($oldVarStock === 0) ? 'restock' : 'manual_adjust';
                stock_adjust(
                    $productId,
                    $variantId,
                    $delta,
                    $reason,
                    null,
                    $actorType === 'vendor' ? 'Vendor variant stock update' : 'Variant stock update',
                    ['actor_type' => $actorType, 'vendor_user_id' => $vendorUserId]
                );
            }
        }
    }
}
