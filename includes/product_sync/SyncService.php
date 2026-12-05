<?php
/**
 * Controlled Google Sheets Product Synchronization Service.
 * Workflow: Fetch -> Validate -> Diff & Fingerprint -> Stage -> Admin Approval -> Existing DB.
 * Automatic inventory reconciliation is DISABLED by design.
 */

require_once __DIR__ . '/GoogleSheetsClient.php';
require_once dirname(__DIR__) . '/product_import_pipeline.php';

function sync_ensure_tables(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    try {
        $pdo = db();
        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS `product_sync_settings` (
              `id`                     TINYINT UNSIGNED NOT NULL DEFAULT 1,
              `spreadsheet_id`         VARCHAR(180) NULL DEFAULT NULL,
              `worksheet_name`         VARCHAR(120) NOT NULL DEFAULT 'Sheet1',
              `credentials_path`       VARCHAR(500) NULL DEFAULT NULL,
              `sync_enabled`           TINYINT(1) NOT NULL DEFAULT 0,
              `auto_sync_interval_min` SMALLINT UNSIGNED NOT NULL DEFAULT 15,
              `writeback_enabled`      TINYINT(1) NOT NULL DEFAULT 0,
              `last_sync_at`           DATETIME NULL DEFAULT NULL,
              `updated_by`             INT UNSIGNED NULL DEFAULT NULL,
              `updated_at`             DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
              PRIMARY KEY (`id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS `product_sync_runs` (
              `id`                 BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
              `trigger_type`       ENUM('manual','cron') NOT NULL DEFAULT 'manual',
              `status`             ENUM('running','completed','failed') NOT NULL DEFAULT 'running',
              `total_rows`         INT UNSIGNED NOT NULL DEFAULT 0,
              `created_candidates` INT UNSIGNED NOT NULL DEFAULT 0,
              `updated_candidates` INT UNSIGNED NOT NULL DEFAULT 0,
              `unchanged_rows`     INT UNSIGNED NOT NULL DEFAULT 0,
              `failed_rows`        INT UNSIGNED NOT NULL DEFAULT 0,
              `error_summary`      TEXT NULL DEFAULT NULL,
              `triggered_by`       INT UNSIGNED NULL DEFAULT NULL,
              `started_at`         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              `finished_at`        DATETIME NULL DEFAULT NULL,
              PRIMARY KEY (`id`),
              KEY `idx_psr_status` (`status`, `started_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS `product_sync_staging` (
              `id`                  BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
              `sku`                 VARCHAR(80) NOT NULL,
              `existing_product_id` INT UNSIGNED NULL DEFAULT NULL,
              `change_type`         ENUM('create','update') NOT NULL DEFAULT 'create',
              `proposed_json`       LONGTEXT NOT NULL,
              `previous_json`       LONGTEXT NULL DEFAULT NULL,
              `changed_fields_json` TEXT NULL DEFAULT NULL,
              `source_fingerprint`  CHAR(64) NOT NULL,
              `status`              ENUM('pending','approved','rejected','synced','failed') NOT NULL DEFAULT 'pending',
              `error_message`       VARCHAR(500) NULL DEFAULT NULL,
              `reviewed_by`         INT UNSIGNED NULL DEFAULT NULL,
              `reviewed_at`         DATETIME NULL DEFAULT NULL,
              `synced_at`           DATETIME NULL DEFAULT NULL,
              `created_at`          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              `updated_at`          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
              PRIMARY KEY (`id`),
              KEY `idx_pss_sku_status` (`sku`, `status`),
              KEY `idx_pss_status` (`status`, `created_at`),
              KEY `idx_pss_product` (`existing_product_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS `product_sync_items` (
              `id`                BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
              `run_id`            BIGINT UNSIGNED NOT NULL,
              `sheet_row`         INT UNSIGNED NOT NULL,
              `sku`               VARCHAR(80) NULL DEFAULT NULL,
              `processing_status` ENUM('staged_create','staged_update','no_change','error') NOT NULL,
              `error_message`     VARCHAR(500) NULL DEFAULT NULL,
              `staging_id`        BIGINT UNSIGNED NULL DEFAULT NULL,
              `created_at`        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              PRIMARY KEY (`id`),
              KEY `idx_psi_run` (`run_id`),
              KEY `idx_psi_sku` (`sku`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS `product_sync_logs` (
              `id`          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
              `run_id`      BIGINT UNSIGNED NULL DEFAULT NULL,
              `sku`         VARCHAR(80) NULL DEFAULT NULL,
              `event_type`  VARCHAR(60) NOT NULL,
              `description` VARCHAR(500) NOT NULL,
              `actor_id`    INT UNSIGNED NULL DEFAULT NULL,
              `created_at`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              PRIMARY KEY (`id`),
              KEY `idx_psl_run` (`run_id`),
              KEY `idx_psl_sku` (`sku`),
              KEY `idx_psl_created` (`created_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
    } catch (Throwable $e) {
    }
}

function sync_get_settings(): array
{
    sync_ensure_tables();
    $row = db()->query("SELECT * FROM product_sync_settings WHERE id = 1 LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $defaultCreds = is_file('/opt/jinispotro/secrets/google-service-account.json')
        ? '/opt/jinispotro/secrets/google-service-account.json'
        : '';
    if (!$row) {
        return [
            'id'                     => 1,
            'spreadsheet_id'         => '',
            'worksheet_name'         => 'Sheet1',
            'credentials_path'       => $defaultCreds,
            'sync_enabled'           => 0,
            'auto_sync_interval_min' => 15,
            'writeback_enabled'      => 0,
            'last_sync_at'           => null,
        ];
    }
    if (empty($row['credentials_path']) && $defaultCreds !== '') {
        $row['credentials_path'] = $defaultCreds;
    }
    return $row;
}

function sync_save_settings(array $in, int $adminId): void
{
    sync_ensure_tables();
    db()->prepare(
        "INSERT INTO product_sync_settings (id, spreadsheet_id, worksheet_name, credentials_path, sync_enabled, auto_sync_interval_min, writeback_enabled, updated_by)
         VALUES (1, ?, ?, ?, ?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE
           spreadsheet_id = VALUES(spreadsheet_id),
           worksheet_name = VALUES(worksheet_name),
           credentials_path = VALUES(credentials_path),
           sync_enabled = VALUES(sync_enabled),
           auto_sync_interval_min = VALUES(auto_sync_interval_min),
           writeback_enabled = VALUES(writeback_enabled),
           updated_by = VALUES(updated_by)"
    )->execute([
        trim((string)($in['spreadsheet_id'] ?? '')) ?: null,
        trim((string)($in['worksheet_name'] ?? 'Sheet1')) ?: 'Sheet1',
        trim((string)($in['credentials_path'] ?? '')) ?: null,
        !empty($in['sync_enabled']) ? 1 : 0,
        max(5, min(1440, (int)($in['auto_sync_interval_min'] ?? 15))),
        !empty($in['writeback_enabled']) ? 1 : 0,
        $adminId ?: null,
    ]);
}

function sync_log(?int $runId, ?string $sku, string $eventType, string $desc, ?int $actorId = null): void
{
    try {
        db()->prepare(
            "INSERT INTO product_sync_logs (run_id, sku, event_type, description, actor_id) VALUES (?, ?, ?, ?, ?)"
        )->execute([$runId, $sku, $eventType, mb_substr($desc, 0, 500), $actorId]);
    } catch (Throwable $e) {}
}

function sync_compute_fingerprint(array $normalized): string
{
    ksort($normalized);
    return hash('sha256', json_encode($normalized, JSON_UNESCAPED_UNICODE));
}

/**
 * Process raw 2D grid from Sheet1 (row 0 = headers) into staging records.
 * @return array{ok: bool, run_id: int, summary: array, message: string}
 */
function sync_stage_rows(array $grid, string $triggerType = 'manual', int $actorId = 0): array
{
    sync_ensure_tables();
    $pdo = db();

    $pdo->prepare("INSERT INTO product_sync_runs (trigger_type, status, triggered_by) VALUES (?, 'running', ?)")
        ->execute([$triggerType === 'cron' ? 'cron' : 'manual', $actorId ?: null]);
    $runId = (int)$pdo->lastInsertId();

    if (empty($grid) || !is_array($grid[0])) {
        $pdo->prepare("UPDATE product_sync_runs SET status='failed', error_summary='Empty worksheet or missing header row.', finished_at=NOW() WHERE id=?")
            ->execute([$runId]);
        return ['ok' => false, 'run_id' => $runId, 'summary' => [], 'message' => 'Empty worksheet or missing header row.'];
    }

    // Dynamic header mapping (case-insensitive, supports reordered columns & CSV aliases)
    $rawHeaders = $grid[0];
    $headerMap = [];
    foreach ($rawHeaders as $idx => $h) {
        $norm = normalize_csv_header((string)$h);
        if ($norm !== '' && !isset($headerMap[$norm])) {
            $headerMap[$norm] = $idx;
        }
    }

    foreach (['name', 'sku', 'price'] as $req) {
        if (!isset($headerMap[$req])) {
            $msg = "Missing required header column: {$req}";
            $pdo->prepare("UPDATE product_sync_runs SET status='failed', error_summary=?, finished_at=NOW() WHERE id=?")->execute([$msg, $runId]);
            sync_log($runId, null, 'sync.header_error', $msg, $actorId ?: null);
            return ['ok' => false, 'run_id' => $runId, 'summary' => [], 'message' => $msg];
        }
    }

    // Load categories map (case-insensitive) — never auto-create unknown categories
    $catMap = [];
    foreach ($pdo->query("SELECT id, name, slug FROM categories")->fetchAll(PDO::FETCH_ASSOC) ?: [] as $c) {
        $catMap[strtolower(trim($c['name']))] = ['id' => (int)$c['id'], 'name' => $c['name']];
        $catMap[strtolower(trim($c['slug']))] = ['id' => (int)$c['id'], 'name' => $c['name']];
    }

    $seenSkus = [];
    $total = 0; $stagedCreate = 0; $stagedUpdate = 0; $unchanged = 0; $failed = 0;

    $stItem = $pdo->prepare(
        "INSERT INTO product_sync_items (run_id, sheet_row, sku, processing_status, error_message, staging_id) VALUES (?, ?, ?, ?, ?, ?)"
    );

    for ($rIdx = 1; $rIdx < count($grid); $rIdx++) {
        $row = $grid[$rIdx];
        if (!is_array($row) || implode('', array_map('trim', $row)) === '') {
            continue; // skip empty row
        }
        $total++;
        $rowNum = $rIdx + 1;
        $get = function (string $col) use ($headerMap, $row): string {
            return isset($headerMap[$col], $row[$headerMap[$col]]) ? trim((string)$row[$headerMap[$col]]) : '';
        };

        $sku   = $get('sku');
        $name  = $get('name');
        $priceRaw = str_replace([',', '৳', '$', ' '], '', $get('price'));

        if ($sku === '') {
            $failed++;
            $stItem->execute([$runId, $rowNum, null, 'error', 'Blank SKU is not allowed.', null]);
            continue;
        }
        $skuKey = strtolower($sku);
        if (isset($seenSkus[$skuKey])) {
            $failed++;
            $stItem->execute([$runId, $rowNum, $sku, 'error', "Duplicate SKU in spreadsheet (first seen row {$seenSkus[$skuKey]}).", null]);
            continue;
        }
        $seenSkus[$skuKey] = $rowNum;

        if ($name === '' || $priceRaw === '' || !is_numeric($priceRaw) || (float)$priceRaw < 0) {
            $failed++;
            $stItem->execute([$runId, $rowNum, $sku, 'error', 'Invalid or missing product name / price.', null]);
            continue;
        }
        $price = round((float)$priceRaw, 2);

        $saleRaw = str_replace([',', '৳', '$', ' '], '', $get('sale_price'));
        $salePrice = null;
        if ($saleRaw !== '') {
            if (!is_numeric($saleRaw) || (float)$saleRaw < 0 || (float)$saleRaw > $price) {
                $failed++;
                $stItem->execute([$runId, $rowNum, $sku, 'error', 'Invalid sale_price (must be >= 0 and <= price).', null]);
                continue;
            }
            $salePrice = round((float)$saleRaw, 2);
        }

        $catName = $get('category');
        $catId   = null;
        if ($catName !== '') {
            $ck = strtolower($catName);
            if (!isset($catMap[$ck])) {
                $failed++;
                $stItem->execute([$runId, $rowNum, $sku, 'error', "Unknown category \"{$catName}\" (must match existing website category).", null]);
                continue;
            }
            $catId = $catMap[$ck]['id'];
        }

        $parsedOptions = product_import_parse_options([
            'options'       => $get('options'),
            'color'         => $get('color'),
            'size'          => $get('size'),
            'model'         => $get('model'),
            'storage'       => $get('storage'),
            'option1_name'  => $get('option1_name'),
            'option1_value' => $get('option1_value'),
            'option2_name'  => $get('option2_name'),
            'option2_value' => $get('option2_value'),
            'option3_name'  => $get('option3_name'),
            'option3_value' => $get('option3_value'),
        ]);
        $comboCount  = product_import_count_combinations($parsedOptions);
        $ptypeRaw    = $get('product_type');
        $productType = product_import_detect_product_type($ptypeRaw, $comboCount, $get('parent'));
        if ($productType === 'variant') {
            $failed++;
            $stItem->execute([$runId, $rowNum, $sku, 'error', 'Variant child rows without a parent product row are not supported in Sheet1 sync.', null]);
            continue;
        }

        $statusVal = strtolower($get('status'));
        $status    = in_array($statusVal, ['active', 'inactive', 'draft'], true) ? $statusVal : 'draft';
        $featured  = in_array(strtolower($get('featured')), ['1', 'yes', 'true'], true) ? 1 : 0;

        // Product data payload (automation metadata excluded from fingerprint)
        $proposed = [
            'sku'                   => $sku,
            'name'                  => $name,
            'product_type'          => $productType,
            'category_id'           => $catId,
            'category_name'         => $catName,
            'price'                 => $price,
            'sale_price'            => $salePrice,
            'color'                 => $get('color'),
            'size'                  => $get('size'),
            'model'                 => $get('model'),
            'storage'               => $get('storage'),
            'options_raw'           => $get('options'),
            'options'               => $parsedOptions,
            'combo_count'           => $comboCount,
            'short_description'     => $get('short_description'),
            'description'           => $get('description'),
            'brand'                 => $get('brand'),
            'tags'                  => $get('tags'),
            'meta_title'            => $get('meta_title'),
            'meta_description'      => $get('meta_description'),
            'meta_keywords'         => $get('meta_keywords'),
            'status'                => $status,
            'featured'              => $featured,
            'original_product_link' => $get('original_product_link'),
        ];
        $fingerprint = sync_compute_fingerprint($proposed);

        // Match existing product by SKU
        $stProd = $pdo->prepare("SELECT * FROM products WHERE sku = ? LIMIT 1");
        $stProd->execute([$sku]);
        $existing = $stProd->fetch(PDO::FETCH_ASSOC);

        if ($existing && !empty($existing['deleted_at'])) {
            $failed++;
            $stItem->execute([$runId, $rowNum, $sku, 'error', 'SKU belongs to a product in the Recycle Bin.', null]);
            continue;
        }

        $changeType = $existing ? 'update' : 'create';
        $previous   = null;
        $changed    = [];

        if ($existing) {
            // Preserve existing variable product_type if spreadsheet option cells and product_type are blank
            if ($ptypeRaw === '' && empty($parsedOptions) && ($existing['product_type'] ?? 'simple') === 'variable') {
                $proposed['product_type'] = 'variable';
                $fingerprint = sync_compute_fingerprint($proposed);
            }

            $previous = [
                'id'                => (int)$existing['id'],
                'sku'               => $existing['sku'],
                'name'              => $existing['name'],
                'product_type'      => (string)($existing['product_type'] ?? 'simple'),
                'category_id'       => $existing['category_id'] !== null ? (int)$existing['category_id'] : null,
                'price'             => round((float)$existing['price'], 2),
                'sale_price'        => $existing['sale_price'] !== null ? round((float)$existing['sale_price'], 2) : null,
                'short_description' => (string)($existing['short_description'] ?? ''),
                'description'       => (string)($existing['description'] ?? ''),
                'status'            => (string)$existing['status'],
                'featured'          => (int)$existing['featured'],
            ];
            foreach (['name', 'category_id', 'product_type', 'price', 'sale_price', 'short_description', 'description', 'status', 'featured'] as $f) {
                $newVal = $proposed[$f];
                $oldVal = $previous[$f];
                // Do not wipe existing non-empty optional text when spreadsheet cell is blank
                if (in_array($f, ['short_description', 'description'], true) && $newVal === '' && $oldVal !== '') {
                    continue;
                }
                if ($f === 'category_id' && $newVal === null && $oldVal !== null) {
                    continue;
                }
                if ($newVal !== $oldVal) {
                    $changed[$f] = ['from' => $oldVal, 'to' => $newVal];
                }
            }

            if ($proposed['product_type'] === 'variable' && !empty($parsedOptions)) {
                $missingVariants = product_import_count_missing_variants($pdo, (int)$existing['id'], $parsedOptions);
                if ($missingVariants > 0) {
                    $stVarCnt = $pdo->prepare("SELECT COUNT(*) FROM product_variants WHERE product_id = ?");
                    $stVarCnt->execute([(int)$existing['id']]);
                    $existingVarCnt = (int)$stVarCnt->fetchColumn();
                    $summaryParts = [];
                    foreach ($parsedOptions as $oName => $oVals) {
                        $summaryParts[] = $oName . ' (' . implode(', ', $oVals) . ')';
                    }
                    $changed['variants'] = [
                        'from' => "{$existingVarCnt} variant(s)",
                        'to'   => "{$comboCount} combination(s): " . implode('; ', $summaryParts),
                    ];
                }
            }

            if (empty($changed)) {
                $unchanged++;
                $stItem->execute([$runId, $rowNum, $sku, 'no_change', null, null]);
                continue;
            }
        } else {
            $changed = ['new_product' => ['from' => null, 'to' => $name]];
            if ($productType === 'variable' && !empty($parsedOptions)) {
                $summaryParts = [];
                foreach ($parsedOptions as $oName => $oVals) {
                    $summaryParts[] = $oName . ' (' . implode(', ', $oVals) . ')';
                }
                $changed['variants'] = [
                    'from' => '0',
                    'to'   => "{$comboCount} combination(s): " . implode('; ', $summaryParts),
                ];
            }
        }

        // Check existing pending staging for this SKU (stale-approval protection)
        $stPend = $pdo->prepare("SELECT id, source_fingerprint FROM product_sync_staging WHERE sku = ? AND status = 'pending' ORDER BY id DESC LIMIT 1");
        $stPend->execute([$sku]);
        $pend = $stPend->fetch(PDO::FETCH_ASSOC);

        if ($pend) {
            if ($pend['source_fingerprint'] === $fingerprint) {
                // Already staged with identical content
                $unchanged++;
                $stItem->execute([$runId, $rowNum, $sku, 'no_change', null, (int)$pend['id']]);
                continue;
            }
            // Supersede stale pending proposal with newer spreadsheet data
            $pdo->prepare(
                "UPDATE product_sync_staging
                 SET existing_product_id=?, change_type=?, proposed_json=?, previous_json=?, changed_fields_json=?, source_fingerprint=?, updated_at=NOW()
                 WHERE id=?"
            )->execute([
                $existing ? (int)$existing['id'] : null,
                $changeType,
                json_encode($proposed, JSON_UNESCAPED_UNICODE),
                $previous ? json_encode($previous, JSON_UNESCAPED_UNICODE) : null,
                json_encode($changed, JSON_UNESCAPED_UNICODE),
                $fingerprint,
                (int)$pend['id'],
            ]);
            $stagingId = (int)$pend['id'];
            sync_log($runId, $sku, 'staging.superseded', 'Updated pending staging proposal with newer sheet version.', $actorId ?: null);
        } else {
            $pdo->prepare(
                "INSERT INTO product_sync_staging (sku, existing_product_id, change_type, proposed_json, previous_json, changed_fields_json, source_fingerprint, status)
                 VALUES (?, ?, ?, ?, ?, ?, ?, 'pending')"
            )->execute([
                $sku,
                $existing ? (int)$existing['id'] : null,
                $changeType,
                json_encode($proposed, JSON_UNESCAPED_UNICODE),
                $previous ? json_encode($previous, JSON_UNESCAPED_UNICODE) : null,
                json_encode($changed, JSON_UNESCAPED_UNICODE),
                $fingerprint,
            ]);
            $stagingId = (int)$pdo->lastInsertId();
            sync_log($runId, $sku, 'staging.created', "Staged {$changeType} for SKU {$sku}.", $actorId ?: null);
        }

        if ($changeType === 'create') {
            $stagedCreate++;
            $stItem->execute([$runId, $rowNum, $sku, 'staged_create', null, $stagingId]);
        } else {
            $stagedUpdate++;
            $stItem->execute([$runId, $rowNum, $sku, 'staged_update', null, $stagingId]);
        }
    }

    $pdo->prepare(
        "UPDATE product_sync_runs
         SET status='completed', total_rows=?, created_candidates=?, updated_candidates=?, unchanged_rows=?, failed_rows=?, finished_at=NOW()
         WHERE id=?"
    )->execute([$total, $stagedCreate, $stagedUpdate, $unchanged, $failed, $runId]);
    $pdo->prepare("UPDATE product_sync_settings SET last_sync_at = NOW() WHERE id = 1")->execute();

    return [
        'ok'      => true,
        'run_id'  => $runId,
        'summary' => compact('total', 'stagedCreate', 'stagedUpdate', 'unchanged', 'failed'),
        'message' => "Sync run #{$runId}: {$total} rows ({$stagedCreate} new, {$stagedUpdate} updates, {$unchanged} unchanged, {$failed} errors).",
    ];
}

function sync_approve_staging(int $stagingId, int $adminId): array
{
    sync_ensure_tables();
    $pdo = db();
    $st = $pdo->prepare("SELECT * FROM product_sync_staging WHERE id = ? LIMIT 1");
    $st->execute([$stagingId]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row || $row['status'] !== 'pending') {
        return ['ok' => false, 'message' => 'Staging record not found or not pending.'];
    }

    $prop = json_decode($row['proposed_json'], true);
    if (!is_array($prop)) {
        return ['ok' => false, 'message' => 'Invalid proposed JSON payload.'];
    }

    $parsedOptions = (!empty($prop['options']) && is_array($prop['options']))
        ? $prop['options']
        : product_import_parse_options([
            'options' => $prop['options_raw'] ?? '',
            'color'   => $prop['color'] ?? '',
            'size'    => $prop['size'] ?? '',
            'model'   => $prop['model'] ?? '',
            'storage' => $prop['storage'] ?? '',
        ]);
    $comboCount = product_import_count_combinations($parsedOptions);
    $actualProductType = product_import_detect_product_type((string)($prop['product_type'] ?? ''), $comboCount);

    $pdo->beginTransaction();
    try {
        $prodCols = $pdo->query("SHOW COLUMNS FROM `products`")->fetchAll(PDO::FETCH_COLUMN) ?: [];
        $hasMetaKeywords = in_array('meta_keywords', $prodCols, true);

        if ($row['change_type'] === 'create') {
            $dup = $pdo->prepare("SELECT id FROM products WHERE sku = ? LIMIT 1");
            $dup->execute([$row['sku']]);
            if ($dup->fetch()) {
                throw new RuntimeException("SKU {$row['sku']} already exists in products.");
            }
            $baseSlug = function_exists('slugify') ? slugify($prop['name']) : strtolower(preg_replace('/[^a-z0-9]+/i', '-', $prop['name']));
            $slug = $baseSlug ?: ('product-' . time());
            $sChk = $pdo->prepare("SELECT COUNT(*) FROM products WHERE slug = ?");
            $sChk->execute([$slug]);
            if ((int)$sChk->fetchColumn() > 0) {
                $slug .= '-' . substr(md5($row['sku']), 0, 6);
            }

            // Stock starts at 0; automatic inventory reconciliation is disabled
            $cols = [
                'category_id', 'name', 'slug', 'product_type', 'sku',
                'short_description', 'description', 'price', 'sale_price',
                'brand', 'tags', 'meta_title', 'meta_description',
                'stock', 'status', 'featured',
            ];
            $vals = [
                $prop['category_id'] ?: null,
                $prop['name'],
                $slug,
                $actualProductType,
                $row['sku'],
                ($prop['short_description'] ?? '') !== '' ? $prop['short_description'] : null,
                ($prop['description'] ?? '') !== '' ? $prop['description'] : null,
                $prop['price'],
                $prop['sale_price'],
                ($prop['brand'] ?? '') !== '' ? $prop['brand'] : null,
                ($prop['tags'] ?? '') !== '' ? $prop['tags'] : null,
                ($prop['meta_title'] ?? '') !== '' ? $prop['meta_title'] : null,
                ($prop['meta_description'] ?? '') !== '' ? $prop['meta_description'] : null,
                0,
                $prop['status'] ?: 'draft',
                (int)($prop['featured'] ?? 0),
            ];
            if ($hasMetaKeywords) {
                $cols[] = 'meta_keywords';
                $vals[] = ($prop['meta_keywords'] ?? '') !== '' ? $prop['meta_keywords'] : null;
            }
            $placeholders = implode(', ', array_fill(0, count($cols), '?'));
            $pdo->prepare("INSERT INTO products (" . implode(', ', $cols) . ") VALUES ({$placeholders})")->execute($vals);
            $prodId = (int)$pdo->lastInsertId();
        } else {
            $prodId = (int)$row['existing_product_id'];
            $chk = $pdo->prepare("SELECT id, product_type FROM products WHERE id = ? AND deleted_at IS NULL LIMIT 1");
            $chk->execute([$prodId]);
            $existingRow = $chk->fetch(PDO::FETCH_ASSOC);
            if (!$existingRow) {
                throw new RuntimeException('Target website product no longer exists or is in Recycle Bin.');
            }
            // Never downgrade an existing variable product if no options were supplied in this proposal
            $targetProductType = $actualProductType;
            if (($existingRow['product_type'] ?? 'simple') === 'variable' && empty($parsedOptions) && empty($prop['product_type'])) {
                $targetProductType = 'variable';
            }

            // Update only approved catalog fields; never touch products.stock
            $pdo->prepare(
                "UPDATE products SET
                    name = ?,
                    category_id = COALESCE(?, category_id),
                    product_type = ?,
                    price = ?,
                    sale_price = ?,
                    short_description = CASE WHEN ? <> '' THEN ? ELSE short_description END,
                    description = CASE WHEN ? <> '' THEN ? ELSE description END,
                    brand = CASE WHEN ? <> '' THEN ? ELSE brand END,
                    tags = CASE WHEN ? <> '' THEN ? ELSE tags END,
                    meta_title = CASE WHEN ? <> '' THEN ? ELSE meta_title END,
                    meta_description = CASE WHEN ? <> '' THEN ? ELSE meta_description END,
                    status = ?,
                    featured = ?,
                    updated_at = NOW()
                 WHERE id = ?"
            )->execute([
                $prop['name'],
                $prop['category_id'] ?: null,
                $targetProductType,
                $prop['price'],
                $prop['sale_price'],
                (string)($prop['short_description'] ?? ''),
                (string)($prop['short_description'] ?? ''),
                (string)($prop['description'] ?? ''),
                (string)($prop['description'] ?? ''),
                (string)($prop['brand'] ?? ''),
                (string)($prop['brand'] ?? ''),
                (string)($prop['tags'] ?? ''),
                (string)($prop['tags'] ?? ''),
                (string)($prop['meta_title'] ?? ''),
                (string)($prop['meta_title'] ?? ''),
                (string)($prop['meta_description'] ?? ''),
                (string)($prop['meta_description'] ?? ''),
                $prop['status'] ?: 'draft',
                (int)($prop['featured'] ?? 0),
                $prodId,
            ]);
            $actualProductType = $targetProductType;
        }

        // Sync options and variant combinations using the same validated pipeline as CSV import
        // (stock starts at 0 and existing variants/stock/prices are preserved untouched).
        if ($actualProductType === 'variable' && !empty($parsedOptions)) {
            product_import_sync_variants($pdo, $prodId, $parsedOptions, [
                'parent_sku'        => (string)$row['sku'],
                'price'             => (float)$prop['price'],
                'sale_price'        => $prop['sale_price'],
                'initial_stock'     => 0,
                'adjust_stock'      => false,
                'stock_reason_note' => 'Variant created via Google Sheets sync',
            ]);
        }

        $pdo->prepare(
            "UPDATE product_sync_staging
             SET status='synced', existing_product_id=?, reviewed_by=?, reviewed_at=NOW(), synced_at=NOW(), error_message=NULL
             WHERE id=?"
        )->execute([$prodId, $adminId ?: null, $stagingId]);

        $pdo->commit();

        if (function_exists('cache_invalidate_product')) {
            cache_invalidate_product($prodId);
        }
        if (function_exists('cache_invalidate_category')) {
            cache_invalidate_category();
        }
        sync_log(null, $row['sku'], 'staging.approved', "Approved & applied {$row['change_type']} to product #{$prodId}.", $adminId ?: null);
        if (function_exists('log_activity')) {
            log_activity('sync.approve', "Approved Sheet sync {$row['change_type']} for SKU {$row['sku']} (product #{$prodId})");
        }
        return ['ok' => true, 'product_id' => $prodId, 'message' => "Approved & synced SKU {$row['sku']} (Product #{$prodId})."];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $pdo->prepare("UPDATE product_sync_staging SET status='failed', error_message=?, reviewed_by=?, reviewed_at=NOW() WHERE id=?")
            ->execute([mb_substr($e->getMessage(), 0, 500), $adminId ?: null, $stagingId]);
        sync_log(null, $row['sku'], 'staging.failed', $e->getMessage(), $adminId ?: null);
        return ['ok' => false, 'message' => 'Approval failed: ' . $e->getMessage()];
    }
}

function sync_reject_staging(int $stagingId, int $adminId, string $reason = ''): array
{
    sync_ensure_tables();
    $pdo = db();
    $st = $pdo->prepare("SELECT id, sku, status FROM product_sync_staging WHERE id = ? LIMIT 1");
    $st->execute([$stagingId]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row || $row['status'] !== 'pending') {
        return ['ok' => false, 'message' => 'Staging record not found or not pending.'];
    }
    $pdo->prepare("UPDATE product_sync_staging SET status='rejected', error_message=?, reviewed_by=?, reviewed_at=NOW() WHERE id=?")
        ->execute([$reason !== '' ? mb_substr($reason, 0, 500) : null, $adminId ?: null, $stagingId]);
    sync_log(null, $row['sku'], 'staging.rejected', "Rejected proposal" . ($reason ? ": {$reason}" : ''), $adminId ?: null);
    if (function_exists('log_activity')) {
        log_activity('sync.reject', "Rejected Sheet sync proposal for SKU {$row['sku']}");
    }
    return ['ok' => true, 'message' => "Rejected proposal for SKU {$row['sku']}."];
}
