<?php
/**
 * Shared Product Normalization, Type Detection, Option Parsing & Variant Generation Pipeline.
 *
 * Reused by both manual CSV import (admin/product_import.php) and
 * Google Sheets synchronization (includes/product_sync/SyncService.php).
 */

declare(strict_types=1);

require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/catalog.php';

if (!function_exists('normalize_csv_header')) {
    /**
     * Normalize spreadsheet / CSV header names to canonical field keys.
     */
    function normalize_csv_header(string $header): string
    {
        $header = trim(strtolower($header));
        $header = preg_replace('/^\xEF\xBB\xBF/', '', $header); // Strip UTF-8 BOM
        $header = str_replace([' ', '-', '_'], '', $header);

        $aliasMap = [
            'name'                  => ['name', 'productname', 'title', 'itemname', 'producttitle', 'item'],
            'sku'                   => ['sku', 'productsku', 'itemsku', 'itemcode', 'code', 'barcode'],
            'testing_code'          => ['testingcode', 'testingid', 'testid', 'internalid', 'internalcode'],
            'testing_status'        => ['testingstatus', 'validationstatus', 'teststatus'],
            'cost_rmb'              => ['costrmb', 'rmbcost', 'sourcingcostrmb', 'sourcingrmb', 'rmb'],
            'rmb_exchange_rate'     => ['rmbexchangerate', 'exchangerate', 'rmbrate'],
            'cost_bdt'              => ['costbdt', 'bdtcost', 'purchasecost', 'purchasecostbdt'],
            'freight_customs_bdt'   => ['freightcustomsbdt', 'freightcustoms', 'freight', 'customs', 'freightbdt'],
            'product_type'          => ['producttype', 'type', 'itemtype', 'kind', 'productkind', 'productswithoption', 'productwithoptions', 'productswithoptions', 'productwithoption'],
            'category'              => ['category', 'categories', 'categoryname', 'cat', 'cats', 'collection', 'collections', 'department', 'departments', 'productcategory', 'productcategories', 'taxonomies'],
            'price'                 => ['price', 'regularprice', 'retailprice', 'cost', 'mrp', 'standardprice'],
            'sale_price'            => ['saleprice', 'discountprice', 'discountedprice', 'specialprice', 'offerprice'],
            'stock'                 => ['stock', 'quantity', 'qty', 'inventory', 'stockcount', 'amount'],
            'short_description'     => ['shortdescription', 'summary', 'brief', 'tagline', 'shortdesc'],
            'description'           => ['description', 'details', 'body', 'fulldescription', 'content', 'desc'],
            'brand'                 => ['brand', 'manufacturer', 'vendor', 'maker'],
            'tags'                  => ['tags', 'labels'],
            'weight_g'              => ['weight', 'weightg', 'weightinms', 'weightgrams'],
            'image'                 => ['image', 'imageurl', 'img', 'photo', 'picture', 'thumbnail'],
            'status'                => ['status', 'visibility', 'state'],
            'featured'              => ['featured', 'isfeatured', 'highlight', 'promoted'],
            'low_stock'             => ['lowstockthreshold', 'lowstock', 'alertstock'],
            'meta_title'            => ['metatitle', 'seotitle', 'pagetitle', 'headertitle', 'seometatitle'],
            'meta_description'      => ['metadescription', 'seodescription', 'metadesc', 'seodesc', 'meta_desc', 'seometadescription'],
            'meta_keywords'         => ['metakeywords', 'seokeywords', 'keywords', 'metatags', 'seometakeywords'],
            'parent'                => ['parent', 'parentsku', 'parentname', 'parentid'],
            'options'               => ['options', 'variants', 'attributes', 'variations', 'numberofvariants', 'variantcount', 'numvariants'],
            'color'                 => ['color', 'colour', 'colors', 'colours'],
            'size'                  => ['size', 'sizes'],
            'model'                 => ['model', 'models'],
            'storage'               => ['storage', 'capacity'],
            'option1_name'          => ['option1name', 'attribute1name'],
            'option1_value'         => ['option1value', 'attribute1value'],
            'option2_name'          => ['option2name', 'attribute2name'],
            'option2_value'         => ['option2value', 'attribute2value'],
            'option3_name'          => ['option3name', 'attribute3name'],
            'option3_value'         => ['option3value', 'attribute3value'],
            'original_product_link' => ['originalproductlink', 'sourcelink', 'productlink'],
        ];

        foreach ($aliasMap as $canonical => $aliases) {
            if (in_array($header, $aliases, true)) {
                return $canonical;
            }
        }

        return $header;
    }
}

/**
 * Split a comma-separated option value string into deduplicated (case-insensitive) trimmed values.
 *
 * @return string[]
 */
function product_import_split_option_values(string $raw): array
{
    $items = array_filter(array_map('trim', explode(',', $raw)), static fn(string $x): bool => $x !== '');
    $seen = [];
    $out = [];
    foreach ($items as $item) {
        $k = strtolower($item);
        if (!isset($seen[$k])) {
            $seen[$k] = true;
            $out[] = $item;
        }
    }
    return $out;
}

/**
 * Parse option columns (`options`, `color`, `size`, `model`, `storage`, `option1..3`)
 * using the canonical CSV importer rules.
 *
 * @param array<string, mixed> $fields
 * @return array<string, string[]>
 */
function product_import_parse_options(array $fields): array
{
    $parsedOptions = [];
    $optionsRaw = trim((string)($fields['options'] ?? ''));
    if ($optionsRaw !== '') {
        foreach (explode('|', $optionsRaw) as $p) {
            $p = trim($p);
            if ($p === '') {
                continue;
            }
            if (str_contains($p, ':')) {
                [$oName, $oVals] = explode(':', $p, 2);
                $oName = trim($oName);
                $vList = product_import_split_option_values($oVals);
                if ($oName !== '' && !empty($vList)) {
                    $parsedOptions[$oName] = $vList;
                }
            } else {
                $vList = product_import_split_option_values($p);
                if (!empty($vList)) {
                    $parsedOptions['Model'] = $vList;
                }
            }
        }
    }

    foreach (['color' => 'Color', 'size' => 'Size', 'model' => 'Model', 'storage' => 'Storage'] as $col => $optLabel) {
        $raw = trim((string)($fields[$col] ?? ''));
        if ($raw !== '') {
            $list = product_import_split_option_values($raw);
            if (!empty($list)) {
                $parsedOptions[$optLabel] = $list;
            }
        }
    }

    for ($i = 1; $i <= 3; $i++) {
        $oName = trim((string)($fields["option{$i}_name"] ?? ''));
        $oVal  = trim((string)($fields["option{$i}_value"] ?? ''));
        if ($oName !== '' && $oVal !== '') {
            $list = product_import_split_option_values($oVal);
            if (!empty($list)) {
                $parsedOptions[$oName] = $list;
            }
        }
    }

    return $parsedOptions;
}

/**
 * Compute Cartesian product count for parsed option groups.
 *
 * @param array<string, string[]> $parsedOptions
 */
function product_import_count_combinations(array $parsedOptions): int
{
    if (empty($parsedOptions)) {
        return 0;
    }
    $comboCount = 1;
    foreach ($parsedOptions as $optVals) {
        $cnt = count($optVals);
        if ($cnt > 0) {
            $comboCount *= $cnt;
        }
    }
    return $comboCount;
}

/**
 * Determine canonical product_type ('simple' | 'variable' | 'variant') using the CSV importer rules:
 * - variant row if product_type is variant/variation or parent ref is given
 * - variable if combination count > 1
 * - simple if combination count === 1
 * - variable if explicitly marked variable / "Products with option"
 * - simple otherwise
 */
function product_import_detect_product_type(string $productTypeRaw, int $comboCount, string $parentRef = ''): string
{
    $ptLower = strtolower(trim($productTypeRaw));
    $isExplicitlyVariable = in_array($ptLower, [
        'variable', 'configurable', 'config', 'var',
        'products with option', 'product with options', 'products with options', 'product with option',
        'options', 'with options', 'with option', 'has options',
    ], true);

    $isVariantRow = in_array($ptLower, ['variant', 'variation'], true) || trim($parentRef) !== '';

    if ($isVariantRow) {
        return 'variant';
    }
    if ($comboCount > 1) {
        return 'variable';
    }
    if ($comboCount === 1) {
        return 'simple';
    }
    if ($isExplicitlyVariable) {
        return 'variable';
    }
    return 'simple';
}

/**
 * Generate Cartesian option combinations in deterministic option order.
 *
 * @param array<string, string[]> $parsedOptions
 * @return array<int, array<string, string>>
 */
function product_import_cartesian_combinations(array $parsedOptions): array
{
    if (empty($parsedOptions)) {
        return [];
    }
    $arrays = array_values($parsedOptions);
    $keys   = array_keys($parsedOptions);
    $combos = [[]];

    foreach ($arrays as $idx => $values) {
        $newCombos = [];
        foreach ($combos as $combo) {
            foreach ($values as $val) {
                $newCombos[] = array_merge($combo, [$keys[$idx] => $val]);
            }
        }
        $combos = $newCombos;
    }

    return $combos;
}

/**
 * Count how many expected option combinations are missing from an existing product's DB state.
 *
 * @param array<string, string[]> $parsedOptions
 */
function product_import_count_missing_variants(PDO $pdo, int $productId, array $parsedOptions): int
{
    $combos = product_import_cartesian_combinations($parsedOptions);
    if (empty($combos)) {
        return 0;
    }

    $optRows = $pdo->prepare("SELECT id, name FROM product_options WHERE product_id = ?");
    $optRows->execute([$productId]);
    $optIdsByName = [];
    foreach ($optRows->fetchAll(PDO::FETCH_ASSOC) ?: [] as $or) {
        $optIdsByName[strtolower(trim((string)$or['name']))] = (int)$or['id'];
    }

    $valIdsByOptAndVal = [];
    if (!empty($optIdsByName)) {
        $placeholders = implode(',', array_fill(0, count($optIdsByName), '?'));
        $valStmt = $pdo->prepare("SELECT id, option_id, value FROM product_option_values WHERE option_id IN ($placeholders)");
        $valStmt->execute(array_values($optIdsByName));
        foreach ($valStmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $vr) {
            $valIdsByOptAndVal[(int)$vr['option_id']][strtolower(trim((string)$vr['value']))] = (int)$vr['id'];
        }
    }

    $hashStmt = $pdo->prepare("SELECT option_hash FROM product_variants WHERE product_id = ?");
    $hashStmt->execute([$productId]);
    $existingHashes = array_flip($hashStmt->fetchAll(PDO::FETCH_COLUMN) ?: []);

    $missing = 0;
    foreach ($combos as $combo) {
        $valIds = [];
        $allFound = true;
        foreach ($combo as $optName => $valStr) {
            $oid = $optIdsByName[strtolower(trim($optName))] ?? null;
            $vid = $oid ? ($valIdsByOptAndVal[$oid][strtolower(trim($valStr))] ?? null) : null;
            if (!$vid) {
                $allFound = false;
                break;
            }
            $valIds[] = $vid;
        }
        if (!$allFound || !isset($existingHashes[variant_hash($valIds)])) {
            $missing++;
        }
    }

    return $missing;
}

/**
 * Create/ensure product_options, product_option_values, product_variants, and product_variant_values
 * for a configurable ('variable') parent product.
 *
 * Existing variants matched by (product_id, option_hash) are preserved untouched (id, stock, price, sku).
 *
 * @param array<string, string[]> $options
 * @param array<string, mixed>    $config
 * @return array{created_variants:int, existing_variants:int, total_combinations:int}
 */
function product_import_sync_variants(PDO $pdo, int $productId, array $options, array $config = []): array
{
    if ($productId <= 0 || empty($options)) {
        return ['created_variants' => 0, 'existing_variants' => 0, 'total_combinations' => 0];
    }

    $parentSku   = trim((string)($config['parent_sku'] ?? ''));
    $price       = isset($config['price']) && $config['price'] !== null ? number_format((float)$config['price'], 2, '.', '') : null;
    $salePrice   = isset($config['sale_price']) && $config['sale_price'] !== null ? number_format((float)$config['sale_price'], 2, '.', '') : null;
    $initStock   = max(0, (int)($config['initial_stock'] ?? 0));
    $adjustStock = !empty($config['adjust_stock']);
    $stockNote   = (string)($config['stock_reason_note'] ?? 'Initial variant stock from CSV import');

    // 1. Upsert options and option values
    $optPos = 0;
    $valueMap = [];
    $optIdMap = [];

    $stmtCheckOpt = $pdo->prepare("SELECT id FROM product_options WHERE product_id = :pid AND LOWER(name) = :n LIMIT 1");
    $stmtInsOpt   = $pdo->prepare("INSERT INTO product_options (product_id, name, display_type, position) VALUES (:pid, :n, :dt, :pos)");
    $stmtCheckVal = $pdo->prepare("SELECT id FROM product_option_values WHERE option_id = :oid AND LOWER(value) = :v LIMIT 1");
    $stmtInsVal   = $pdo->prepare("INSERT INTO product_option_values (option_id, value, swatch_hex, position) VALUES (:oid, :v, :hex, :pos)");

    foreach ($options as $optName => $optVals) {
        $optPos++;
        $isColor = (bool)preg_match('/colou?r/i', $optName);
        $dispType = $isColor ? 'swatch' : 'button';

        $stmtCheckOpt->execute([':pid' => $productId, ':n' => strtolower($optName)]);
        $optId = $stmtCheckOpt->fetchColumn();
        if (!$optId) {
            $stmtInsOpt->execute([':pid' => $productId, ':n' => $optName, ':dt' => $dispType, ':pos' => $optPos]);
            $optId = (int)$pdo->lastInsertId();
        } else {
            $optId = (int)$optId;
        }
        $optIdMap[$optName] = $optId;

        $valPos = 0;
        foreach ($optVals as $valStr) {
            $valPos++;
            $hex = ($isColor && function_exists('color_name_to_hex')) ? color_name_to_hex($valStr) : null;

            $stmtCheckVal->execute([':oid' => $optId, ':v' => strtolower($valStr)]);
            $valId = $stmtCheckVal->fetchColumn();
            if (!$valId) {
                $stmtInsVal->execute([':oid' => $optId, ':v' => $valStr, ':hex' => $hex, ':pos' => $valPos]);
                $valId = (int)$pdo->lastInsertId();
            } else {
                $valId = (int)$valId;
            }
            $valueMap[$optName][$valStr] = $valId;
        }
    }

    // 2. Generate Cartesian combinations and upsert missing variants
    $combos = product_import_cartesian_combinations($options);
    $comboCount = count($combos);
    $perVariantStock = ($adjustStock && $comboCount > 0) ? (int)floor($initStock / $comboCount) : 0;
    $stockRemainder  = ($adjustStock && $comboCount > 0) ? ($initStock % $comboCount) : 0;

    $stmtCheckVar = $pdo->prepare("SELECT id, stock FROM product_variants WHERE product_id = :pid AND option_hash = :hash LIMIT 1");
    $stmtInsVar   = $pdo->prepare("
        INSERT INTO product_variants
            (product_id, option_hash, sku, price, sale_price, stock, status, position)
        VALUES
            (:pid, :hash, :sku, :price, :sp, :stock, 'active', :pos)
    ");
    $stmtLink = $pdo->prepare("INSERT IGNORE INTO product_variant_values (variant_id, option_id, option_value_id) VALUES (?, ?, ?)");

    $createdCount = 0;
    $existingCount = 0;
    $vPosition = 0;

    foreach ($combos as $cIdx => $combo) {
        $vPosition++;
        $valIds = [];
        $comboSlugs = [];
        foreach ($combo as $optName => $valStr) {
            $vId = $valueMap[$optName][$valStr] ?? null;
            if ($vId) {
                $valIds[] = $vId;
                $comboSlugs[] = slugify($valStr);
            }
        }
        if (empty($valIds)) {
            continue;
        }

        $optionHash = variant_hash($valIds);
        $stmtCheckVar->execute([':pid' => $productId, ':hash' => $optionHash]);
        $existingVar = $stmtCheckVar->fetch(PDO::FETCH_ASSOC);

        if ($existingVar) {
            $existingCount++;
            // Ensure product_variant_values mapping rows exist without altering price/stock/sku
            $existingVarId = (int)$existingVar['id'];
            foreach ($combo as $optName => $valStr) {
                $stmtLink->execute([$existingVarId, $optIdMap[$optName], $valueMap[$optName][$valStr]]);
            }
            continue;
        }

        $vSku = $parentSku !== '' ? ($parentSku . '-' . implode('-', $comboSlugs)) : null;
        $vStock = $adjustStock ? ($perVariantStock + ($cIdx === 0 ? $stockRemainder : 0)) : 0;

        $stmtInsVar->execute([
            ':pid'   => $productId,
            ':hash'  => $optionHash,
            ':sku'   => $vSku,
            ':price' => $price,
            ':sp'    => $salePrice,
            ':stock' => $vStock,
            ':pos'   => $vPosition,
        ]);
        $variantId = (int)$pdo->lastInsertId();
        $createdCount++;

        foreach ($combo as $optName => $valStr) {
            $stmtLink->execute([$variantId, $optIdMap[$optName], $valueMap[$optName][$valStr]]);
        }

        if ($adjustStock && $vStock > 0 && function_exists('stock_adjust')) {
            stock_adjust($productId, $variantId, $vStock, 'restock', null, $stockNote);
        }
    }

    return [
        'created_variants'   => $createdCount,
        'existing_variants'  => $existingCount,
        'total_combinations' => $comboCount,
    ];
}
