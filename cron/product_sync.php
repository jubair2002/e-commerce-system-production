<?php
/**
 * Scheduled Google Sheets Product Sync CLI entrypoint.
 * Uses flock() to prevent overlapping runs; only executes when sync_enabled=1.
 */
declare(strict_types=1);

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

require_once dirname(__DIR__) . '/config/env.php';
require_once dirname(__DIR__) . '/config/database.php';
require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/includes/product_sync/SyncService.php';

$sharedToken = null;
$fp = null;

if (function_exists('shared_state_enabled') && shared_state_enabled()) {
    $sharedToken = cache_lock('product_sync', 300, 0);
    if ($sharedToken === null) {
        echo "[" . date('Y-m-d H:i:s') . "] Sync already running; skipping.\n";
        exit(0);
    }
} else {
    $lockPath = dirname(__DIR__) . '/storage/product_sync.lock';
    @mkdir(dirname($lockPath), 0775, true);
    $fp = fopen($lockPath, 'c+');
    if (!$fp || !flock($fp, LOCK_EX | LOCK_NB)) {
        echo "[" . date('Y-m-d H:i:s') . "] Sync already running; skipping.\n";
        exit(0);
    }
}

try {
    $cfg = sync_get_settings();
    if (empty($cfg['sync_enabled'])) {
        echo "[" . date('Y-m-d H:i:s') . "] Scheduled sync is disabled in settings.\n";
        exit(0);
    }
    $client = new GoogleSheetsClient((string)($cfg['credentials_path'] ?? ''));
    $grid   = $client->fetchValues((string)($cfg['spreadsheet_id'] ?? ''), (string)($cfg['worksheet_name'] ?? 'Sheet1'));
    $res    = sync_stage_rows($grid, 'cron', 0);
    echo "[" . date('Y-m-d H:i:s') . "] " . $res['message'] . "\n";
} catch (Throwable $e) {
    sync_log(null, null, 'cron.error', $e->getMessage(), null);
    fwrite(STDERR, "[" . date('Y-m-d H:i:s') . "] ERROR: " . $e->getMessage() . "\n");
    exit(1);
} finally {
    if ($sharedToken !== null) {
        cache_unlock('product_sync', $sharedToken);
    }
    if ($fp) {
        flock($fp, LOCK_UN);
        fclose($fp);
    }
}
