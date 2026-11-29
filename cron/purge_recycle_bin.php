<?php
/**
 * Product Recycle Bin Auto-Purge Cron Job.
 * CLI only. Purges trashed products older than recycle_bin_retention_days in batches of 50.
 *
 * Usage:
 *   php cron/purge_recycle_bin.php [--dry-run] [--verbose]
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Forbidden: CLI execution only.\n");
}

require_once __DIR__ . '/../includes/shop_bootstrap.php';
require_once __DIR__ . '/../includes/functions.php';

$opts    = getopt('', ['dry-run', 'verbose']);
$dryRun  = isset($opts['dry-run']);
$verbose = isset($opts['verbose']) || $dryRun;

$lockToken = function_exists('cache_lock') ? cache_lock('cron:purge_recycle_bin', 300, 0) : null;
if (function_exists('cache_lock') && $lockToken === null) {
    if ($verbose) {
        echo "purge_recycle_bin already running; skipping.\n";
    }
    exit(0);
}
if ($lockToken !== null && function_exists('cache_unlock')) {
    register_shutdown_function(static function () use ($lockToken): void {
        cache_unlock('cron:purge_recycle_bin', $lockToken);
    });
}

product_recycle_bin_ensure_columns();
$retentionDays = max(0, (int)setting('recycle_bin_retention_days', '30'));

if ($retentionDays === 0) {
    if ($verbose) {
        echo "Recycle bin auto-purge is disabled (retention_days = 0).\n";
    }
    if (function_exists('cron_record_heartbeat')) {
        cron_record_heartbeat('purge_recycle_bin', 'ok', 'disabled');
    }
    exit(0);
}

$pdo     = db();
$purged  = 0;
$failed  = 0;
$scanned = 0;

while (true) {
    $stmt = $pdo->prepare(
        "SELECT id, name, sku, deleted_at
         FROM products
         WHERE deleted_at IS NOT NULL
           AND deleted_at < DATE_SUB(NOW(), INTERVAL :days DAY)
         ORDER BY deleted_at ASC, id ASC
         LIMIT 50"
    );
    $stmt->bindValue(':days', $retentionDays, PDO::PARAM_INT);
    $stmt->execute();
    $batch = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

    if (empty($batch)) {
        break;
    }

    foreach ($batch as $row) {
        $scanned++;
        $pid = (int)$row['id'];
        if ($dryRun) {
            if ($verbose) {
                echo "[DRY-RUN] Would purge product #{$pid} ({$row['name']}, deleted_at={$row['deleted_at']})\n";
            }
            continue;
        }
        $res = product_purge($pid, 0);
        if ($res['ok']) {
            $purged++;
            if ($verbose) {
                echo "Purged product #{$pid} ({$row['name']})\n";
            }
        } else {
            $failed++;
            if ($verbose) {
                echo "Failed to purge product #{$pid}: {$res['message']}\n";
            }
        }
    }

    if ($dryRun || count($batch) < 50) {
        break;
    }
}

if (function_exists('cron_record_heartbeat')) {
    cron_record_heartbeat('purge_recycle_bin', 'ok', "scanned={$scanned} purged={$purged} failed={$failed}" . ($dryRun ? ' dry_run' : ''));
}

if ($verbose) {
    echo "[" . date('Y-m-d H:i:s') . "] Done. Scanned={$scanned}, Purged={$purged}, Failed={$failed}\n";
}
exit(0);
