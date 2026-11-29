<?php
/**
 * Cron Job: Flush Redis-buffered traffic_minute & analytics_events to MySQL.
 *
 * Usage:
 *   php cron/flush_telemetry.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "Access denied: CLI execution only.\n";
    exit(1);
}

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/functions.php';

$lockToken = cache_lock('cron:flush_telemetry', 55, 0);
if ($lockToken === null) {
    exit(0);
}
register_shutdown_function(static function () use ($lockToken): void {
    cache_unlock('cron:flush_telemetry', $lockToken);
});

$client = ConnectionManager::get('state');
if ($client === null) {
    exit(0);
}

$pdo = db();
$prefix = ConnectionManager::prefix() . '{telemetry}:';
$flushedTraffic = 0;
$flushedAnalytics = 0;

// 1. Flush traffic_minute buckets
try {
    $dirtyKey = $prefix . 'traffic:dirty';
    $entries = $client->smembers($dirtyKey);
    if (is_array($entries) && !empty($entries)) {
        $stmtTraffic = $pdo->prepare(
            "INSERT INTO traffic_minute
              (bucket, area, requests, bytes_out, bytes_in, total_ms, max_ms, s2xx, s3xx, s4xx, s5xx)
             VALUES
              (:bucket, :area, :req, :bout, :bin, :tms, :mms, :s2, :s3, :s4, :s5)
             ON DUPLICATE KEY UPDATE
              requests  = requests + VALUES(requests),
              bytes_out = bytes_out + VALUES(bytes_out),
              bytes_in  = bytes_in + VALUES(bytes_in),
              total_ms  = total_ms + VALUES(total_ms),
              max_ms    = GREATEST(max_ms, VALUES(max_ms)),
              s2xx      = s2xx + VALUES(s2xx),
              s3xx      = s3xx + VALUES(s3xx),
              s4xx      = s4xx + VALUES(s4xx),
              s5xx      = s5xx + VALUES(s5xx)"
        );

        foreach ($entries as $entry) {
            $parts = explode('|', (string)$entry, 2);
            if (count($parts) !== 2) {
                $client->srem($dirtyKey, $entry);
                continue;
            }
            [$bucket, $area] = $parts;
            $hKey = $prefix . 'traffic:' . $bucket . ':' . $area;
            $fields = $client->hgetall($hKey);
            if (!is_array($fields) || empty($fields)) {
                $client->srem($dirtyKey, $entry);
                continue;
            }

            $stmtTraffic->execute([
                ':bucket' => $bucket,
                ':area'   => $area,
                ':req'    => (int)($fields['requests'] ?? 0),
                ':bout'   => (int)($fields['bytes_out'] ?? 0),
                ':bin'    => (int)($fields['bytes_in'] ?? 0),
                ':tms'    => (int)($fields['total_ms'] ?? 0),
                ':mms'    => (int)($fields['max_ms'] ?? 0),
                ':s2'     => (int)($fields['s2xx'] ?? 0),
                ':s3'     => (int)($fields['s3xx'] ?? 0),
                ':s4'     => (int)($fields['s4xx'] ?? 0),
                ':s5'     => (int)($fields['s5xx'] ?? 0),
            ]);

            ConnectionManager::unlinkKeys('state', [$hKey]);
            $client->srem($dirtyKey, $entry);
            $flushedTraffic++;
        }
    }
} catch (Throwable $e) {
    error_log('[flush_telemetry] Traffic flush error: ' . $e->getMessage());
}

// 2. Flush analytics_events in batches of 500 (at-least-once via processing list)
try {
    $qKey = $prefix . 'analytics:queue';
    $pKey = $prefix . 'analytics:processing';

    $insSql = "INSERT INTO analytics_events
        (event_type, product_id, variant_id, order_id, visitor_hash, qty, value, referrer_host, utm_source, utm_campaign, device, created_at)
        VALUES (:type, :pid, :vid, :oid, :vhash, :qty, :val, :ref, :utms, :utmc, :device, :created_at)";
    $stmtAnalytics = $pdo->prepare($insSql);

    $maxBatches = 20; // up to 10,000 events per minute run
    for ($b = 0; $b < $maxBatches; $b++) {
        $batch = [];
        // First drain any leftover processing items from an interrupted run
        $existing = $client->lrange($pKey, 0, 499);
        if (is_array($existing) && !empty($existing)) {
            $batch = $existing;
        } else {
            for ($i = 0; $i < 500; $i++) {
                $item = ConnectionManager::evalLua(
                    'state',
                    "return redis.call('lmove', KEYS[1], KEYS[2], 'LEFT', 'RIGHT')",
                    [$qKey, $pKey],
                    []
                );
                if ($item === null || $item === false) {
                    break;
                }
                $batch[] = (string)$item;
            }
        }

        if (empty($batch)) {
            break;
        }

        $pdo->beginTransaction();
        foreach ($batch as $raw) {
            $row = @json_decode((string)$raw, true);
            if (!is_array($row) || empty($row['event_type'])) {
                continue;
            }
            $stmtAnalytics->execute([
                ':type'       => $row['event_type'],
                ':pid'        => $row['product_id'] ?? null,
                ':vid'        => $row['variant_id'] ?? null,
                ':oid'        => $row['order_id'] ?? null,
                ':vhash'      => $row['visitor_hash'] ?? '',
                ':qty'        => $row['qty'] ?? null,
                ':val'        => $row['value'] ?? null,
                ':ref'        => $row['referrer_host'] ?? null,
                ':utms'       => $row['utm_source'] ?? null,
                ':utmc'       => $row['utm_campaign'] ?? null,
                ':device'     => $row['device'] ?? 'desktop',
                ':created_at' => $row['created_at'] ?? date('Y-m-d H:i:s'),
            ]);
            $flushedAnalytics++;
        }
        $pdo->commit();
        ConnectionManager::unlinkKeys('state', [$pKey]);
    }
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('[flush_telemetry] Analytics flush error: ' . $e->getMessage());
}

if (function_exists('cron_record_heartbeat')) {
    cron_record_heartbeat('flush_telemetry', 'ok', "traffic={$flushedTraffic} analytics={$flushedAnalytics}");
}

if (in_array('--verbose', $argv ?? [], true)) {
    echo "Flushed {$flushedTraffic} traffic buckets and {$flushedAnalytics} analytics events.\n";
}
exit(0);
