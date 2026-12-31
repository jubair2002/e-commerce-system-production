<?php
/**
 * Create missing responsive WebP variants for images that are already stored.
 *
 * Safe to re-run: originals are never modified and complete images are skipped.
 *
 * Usage:
 *   php bin/backfill-image-variants.php --dry-run
 *   php bin/backfill-image-variants.php [--purpose=product|banner|branding] [--limit=100]
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Forbidden: CLI only.\n");
}

require_once dirname(__DIR__) . '/config/database.php';
require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/includes/FileCache.php';

use App\Storage\StorageManager;

$opts     = getopt('', ['dry-run', 'purpose:', 'limit:']);
$dryRun   = isset($opts['dry-run']);
$limit    = max(0, (int)($opts['limit'] ?? 0));
$purposes = array_keys(StorageManager::VARIANT_SIZES);

if (isset($opts['purpose'])) {
    if (!in_array($opts['purpose'], $purposes, true)) {
        fwrite(STDERR, 'Unknown purpose. Use one of: ' . implode(', ', $purposes) . "\n");
        exit(1);
    }
    $purposes = [$opts['purpose']];
}

$in   = implode(',', array_fill(0, count($purposes), '?'));
$stmt = db()->prepare(
    "SELECT * FROM files
     WHERE purpose IN ({$in}) AND status = 'ready' AND deleted_at IS NULL
       AND mime_type IN ('image/jpeg', 'image/png', 'image/webp', 'image/gif')
     ORDER BY id DESC" . ($limit > 0 ? " LIMIT {$limit}" : '')
);
$stmt->execute($purposes);

$complete = $fixed = $created = $failed = 0;
foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
    try {
        $res = storage()->backfillVariants($row, $dryRun);
        if (empty($res['missing'])) {
            $complete++;
            continue;
        }
        if (!$dryRun && $res['created'] === 0) {
            throw new RuntimeException('no variants could be generated');
        }
        $fixed++;
        $created += $res['created'];
        echo ($dryRun ? '[would create] ' : '[created] ') . $row['storage_key'] . ' (' . implode(', ', $res['missing']) . ")\n";
    } catch (Throwable $e) {
        $failed++;
        fwrite(STDERR, "[failed] {$row['storage_key']}: {$e->getMessage()}\n");
    }
}

echo $dryRun
    ? "Dry run: {$fixed} image(s) need variants, {$complete} already complete, {$failed} failed.\n"
    : "Done: {$created} variant(s) created for {$fixed} image(s), {$complete} already complete, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
