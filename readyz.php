<?php
/**
 * Readiness Probe (/readyz).
 * DB is required; Redis is reported as up|degraded|down (app stays ready when Redis is down due to fail-open).
 * No session, no traffic recording.
 */
require_once __DIR__ . '/config/database.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');

$dbOk = false;
try {
    db()->query('SELECT 1');
    $dbOk = true;
} catch (Throwable $e) {
    $dbOk = false;
}

$redisStatus = 'disabled';
$cacheDriver = env('CACHE_DRIVER', 'file');
$sessDriver  = env('SESSION_DRIVER', 'files');
$rlDriver    = env('RATE_LIMIT_DRIVER', 'file');
$tbDriver    = env('TRAFFIC_BUFFER_DRIVER', 'db');

if ($cacheDriver === 'redis' || $sessDriver === 'redis' || $rlDriver === 'redis' || $tbDriver === 'redis') {
    $cmFile = __DIR__ . '/includes/cache/ConnectionManager.php';
    if (file_exists($cmFile)) {
        require_once $cmFile;
        $cacheOk = ($cacheDriver !== 'redis') || ConnectionManager::isHealthy('cache');
        $stateOk = ($sessDriver !== 'redis' && $rlDriver !== 'redis' && $tbDriver !== 'redis') || ConnectionManager::isHealthy('state');
        if ($cacheOk && $stateOk) {
            $redisStatus = 'up';
        } elseif ($cacheOk || $stateOk) {
            $redisStatus = 'degraded';
        } else {
            $redisStatus = 'down';
        }
    } else {
        $redisStatus = 'down';
    }
}

http_response_code($dbOk ? 200 : 503);
echo json_encode([
    'status' => $dbOk ? 'ready' : 'unavailable',
    'db'     => $dbOk ? 'up' : 'down',
    'redis'  => $redisStatus,
    'ts'     => time(),
]);
