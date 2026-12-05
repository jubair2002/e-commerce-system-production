<?php
/**
 * Multi-Container Shared-State Readiness Check (CLI)
 *
 * Verifies all runtime state drivers, Redis reachability, storage sharing,
 * trusted proxy configuration, container role, and single-scheduler invariant
 * before starting Level 2 split containers.
 *
 * Usage:
 *   php bin/check-shared-state.php
 *   docker compose -f docker-compose.split.yml run --rm app-shop php bin/check-shared-state.php
 */

declare(strict_types=1);

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    echo "Forbidden: CLI only.\n";
    exit(1);
}

require_once dirname(__DIR__) . '/config/env.php';
require_once dirname(__DIR__) . '/includes/cache/ConnectionManager.php';

/**
 * Evaluate all multi-container shared-state readiness checks.
 *
 * @return array<int, array{name:string, ok:bool, detail:string}>
 */
function evaluate_shared_state_checks(?callable $redisProbe = null): array
{
    $getEnv = static function (string $key, string $default = ''): string {
        $v = function_exists('env') ? env($key, $default) : (getenv($key) ?: $default);
        if (is_bool($v)) {
            return $v ? 'true' : 'false';
        }
        return trim((string)$v);
    };

    $boolEnv = static function (string $key) use ($getEnv): bool {
        return in_array(strtolower($getEnv($key, '')), ['1', 'true', 'yes'], true);
    };

    $checks = [];

    // 1. CACHE_DRIVER=redis
    $cacheDriver = strtolower($getEnv('CACHE_DRIVER', 'file'));
    $checks[] = [
        'name'   => 'CACHE_DRIVER=redis',
        'ok'     => $cacheDriver === 'redis',
        'detail' => "CACHE_DRIVER={$cacheDriver}",
    ];

    // 2. SESSION_DRIVER=redis
    $sessDriver = strtolower($getEnv('SESSION_DRIVER', 'files'));
    $checks[] = [
        'name'   => 'SESSION_DRIVER=redis',
        'ok'     => $sessDriver === 'redis',
        'detail' => "SESSION_DRIVER={$sessDriver}",
    ];

    // 3. RATE_LIMIT_DRIVER=redis
    $rlDriver = strtolower($getEnv('RATE_LIMIT_DRIVER', 'file'));
    $checks[] = [
        'name'   => 'RATE_LIMIT_DRIVER=redis',
        'ok'     => $rlDriver === 'redis',
        'detail' => "RATE_LIMIT_DRIVER={$rlDriver}",
    ];

    // 4. TRAFFIC_BUFFER_DRIVER
    $tbDriver = strtolower($getEnv('TRAFFIC_BUFFER_DRIVER', 'db'));
    $checks[] = [
        'name'   => 'TRAFFIC_BUFFER_DRIVER',
        'ok'     => in_array($tbDriver, ['redis', 'db'], true),
        'detail' => "TRAFFIC_BUFFER_DRIVER={$tbDriver} (expected redis or db)",
    ];

    // 5. Redis reachable for both roles (cache and state)
    $probeFn = $redisProbe ?? static function (string $role): bool {
        ConnectionManager::resetBreaker($role);
        return ConnectionManager::isHealthy($role);
    };
    $cacheReachable = (bool)$probeFn('cache');
    $stateReachable = (bool)$probeFn('state');
    $checks[] = [
        'name'   => 'Redis reachable (cache + state)',
        'ok'     => $cacheReachable && $stateReachable,
        'detail' => 'cache=' . ($cacheReachable ? 'up' : 'down') . ', state=' . ($stateReachable ? 'up' : 'down'),
    ];

    // 6. STORAGE_PRIMARY=s3 with credentials present or a shared volume mounted
    $storagePrimary = strtolower($getEnv('STORAGE_PRIMARY', 'local'));
    $sharedVol      = $boolEnv('SHARED_STORAGE_VOLUME');
    $s3Bucket       = $getEnv('S3_BUCKET', '');
    $s3Key          = $getEnv('AWS_ACCESS_KEY_ID', '');
    $s3Secret       = $getEnv('AWS_SECRET_ACCESS_KEY', '');
    $s3Iam          = $boolEnv('S3_USE_IAM_ROLE') || $getEnv('AWS_CONTAINER_CREDENTIALS_RELATIVE_URI', '') !== '';
    $s3Ready        = ($storagePrimary === 's3' && $s3Bucket !== '' && (($s3Key !== '' && $s3Secret !== '') || $s3Iam));
    $checks[] = [
        'name'   => 'STORAGE_PRIMARY=s3 (credentials) or shared volume',
        'ok'     => $s3Ready || $sharedVol,
        'detail' => "STORAGE_PRIMARY={$storagePrimary}, bucket=" . ($s3Bucket !== '' ? $s3Bucket : '(empty)')
            . ', creds=' . (($s3Key !== '' && $s3Secret !== '') ? 'static' : ($s3Iam ? 'iam' : 'none'))
            . ', shared_volume=' . ($sharedVol ? 'yes' : 'no'),
    ];

    // 7. STORAGE_FALLBACK
    $storageFallback = strtolower($getEnv('STORAGE_FALLBACK', 'local'));
    $fallbackSafe = ($storageFallback === 'none') || ($storageFallback === 'local' && $sharedVol);
    $checks[] = [
        'name'   => 'STORAGE_FALLBACK',
        'ok'     => $fallbackSafe,
        'detail' => "STORAGE_FALLBACK={$storageFallback}, shared_volume=" . ($sharedVol ? 'yes' : 'no'),
    ];

    // 8. TRUSTED_PROXIES set
    $trustedProxies = $getEnv('TRUSTED_PROXIES', '');
    $checks[] = [
        'name'   => 'TRUSTED_PROXIES set',
        'ok'     => $trustedProxies !== '',
        'detail' => $trustedProxies !== '' ? $trustedProxies : '(empty)',
    ];

    // 9. APP_ROLE value (web or scheduler, never all in split mode)
    $appRole = strtolower($getEnv('APP_ROLE', 'all'));
    $checks[] = [
        'name'   => 'APP_ROLE value',
        'ok'     => in_array($appRole, ['web', 'scheduler'], true),
        'detail' => "APP_ROLE={$appRole} (expected web or scheduler)",
    ];

    // 10. Exactly one scheduler expected
    $schedReplicasRaw = $getEnv('SCHEDULER_REPLICAS', '1');
    $schedReplicas = ctype_digit($schedReplicasRaw) ? (int)$schedReplicasRaw : 0;
    $singleSchedOk = ($schedReplicas === 1) && ($appRole !== 'all');
    $checks[] = [
        'name'   => 'Single scheduler expected',
        'ok'     => $singleSchedOk,
        'detail' => "SCHEDULER_REPLICAS={$schedReplicasRaw}, APP_ROLE={$appRole}",
    ];

    return $checks;
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    $results = evaluate_shared_state_checks();
    $failures = 0;

    echo "=== Multi-Container Shared-State Readiness Check ===\n";
    foreach ($results as $c) {
        $status = $c['ok'] ? 'OK' : 'FAIL';
        if (!$c['ok']) {
            $failures++;
        }
        printf("%-4s %-48s %s\n", $status, $c['name'], $c['detail']);
    }

    echo str_repeat('-', 72) . "\n";
    if ($failures > 0) {
        echo "RESULT: FAIL ({$failures} unsafe setting(s) for multi-container split mode)\n";
        exit(1);
    }

    echo "RESULT: OK (all shared-state prerequisites satisfied)\n";
    exit(0);
}
