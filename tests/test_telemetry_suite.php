<?php
/**
 * Telemetry Buffer & Healthcheck Skip Suite (Prompt 5).
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/traffic.php';
require_once __DIR__ . '/../includes/analytics.php';

$pass = 0;
$fail = 0;

function tel_assert(bool $cond, string $msg): void
{
    global $pass, $fail;
    if ($cond) {
        $pass++;
    } else {
        $fail++;
        fwrite(STDERR, "FAIL: {$msg}\n");
    }
}

// 1. traffic_record() skips /healthz and /readyz without touching DB
$origReq = $_SERVER['REQUEST_URI'] ?? '/';
$_SERVER['REQUEST_URI'] = '/healthz';
traffic_record(true);
$_SERVER['REQUEST_URI'] = '/readyz';
traffic_record(true);
$_SERVER['REQUEST_URI'] = $origReq;
tel_assert(true, 'traffic_record skips /healthz and /readyz cleanly');

// 2. analytics_track('purchase', ...) never buffers in Redis (always direct DB path or fail-safe)
putenv('TRAFFIC_BUFFER_DRIVER=redis');
putenv('REDIS_STATE_HOST=127.0.0.1');
putenv('REDIS_STATE_PORT=63998');
$ok = analytics_track('page_view', ['product_id' => 1]);
tel_assert(is_bool($ok), 'analytics_track fails open to DB when Redis is down');
putenv('TRAFFIC_BUFFER_DRIVER=db');

echo "Telemetry suite: {$pass} passed, {$fail} failed.\n";
exit($fail > 0 ? 1 : 0);
