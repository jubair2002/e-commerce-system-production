<?php
/**
 * Redis Diagnostic & Health Check Tool (CLI).
 * Checks driver availability, ping latency per role, auth, eviction policy, and TTL coverage.
 * Exits non-zero if any configured Redis role fails.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

require_once dirname(__DIR__) . '/config/env.php';
$cmPath = dirname(__DIR__) . '/includes/cache/ConnectionManager.php';
if (!file_exists($cmPath)) {
    fwrite(STDERR, "ConnectionManager.php not yet installed.\n");
    exit(1);
}
require_once $cmPath;

$exitCode = 0;
echo "=== Jinishpotro Redis Diagnostic ===\n";
echo "ext-redis:    " . (extension_loaded('redis') ? phpversion('redis') : 'NOT INSTALLED') . "\n";
echo "ext-igbinary: " . (extension_loaded('igbinary') ? phpversion('igbinary') : 'NOT INSTALLED') . "\n";
echo "Predis:       " . (class_exists('Predis\\Client') ? 'available' : 'NOT INSTALLED') . "\n\n";

$roles = [
    'cache' => ['expected_policy' => ['allkeys-lru', 'volatile-lru']],
    'state' => ['expected_policy' => ['volatile-ttl', 'noeviction']],
];

foreach ($roles as $role => $meta) {
    echo "--- Role: {$role} ---\n";
    $t0 = microtime(true);
    try {
        $client = ConnectionManager::get($role);
        if (!$client) {
            echo "  [FAIL] Could not connect to '{$role}'\n";
            $exitCode = 1;
            continue;
        }
        $pong = $client->ping();
        $ms = round((microtime(true) - $t0) * 1000, 2);
        echo "  [OK] PING (" . (is_string($pong) ? $pong : 'PONG') . ") in {$ms} ms\n";

        $info = $client->info();
        $ver = $info['redis_version'] ?? ($info['Server']['redis_version'] ?? 'unknown');
        $policy = $info['maxmemory_policy'] ?? ($info['Memory']['maxmemory_policy'] ?? 'unknown');
        $usedMem = $info['used_memory_human'] ?? ($info['Memory']['used_memory_human'] ?? 'unknown');
        echo "  Version: {$ver} | Memory: {$usedMem} | Policy: {$policy}\n";

        if ($policy !== 'unknown' && !in_array($policy, $meta['expected_policy'], true)) {
            echo "  [WARN] Policy '{$policy}' does not match recommended: " . implode(', ', $meta['expected_policy']) . "\n";
        }

        if ($role === 'state') {
            $noTtl = 0;
            $sampled = 0;
            $prefix = (string)env('REDIS_PREFIX', 'jp:production:');
            foreach (ConnectionManager::scanKeys($role, $prefix . '*', 100) as $k) {
                $sampled++;
                if ($client->ttl($k) === -1) {
                    $noTtl++;
                }
                if ($sampled >= 200) break;
            }
            echo "  State TTL check: sampled {$sampled} keys, {$noTtl} without TTL\n";
        }
    } catch (Throwable $e) {
        echo "  [FAIL] Error: " . $e->getMessage() . "\n";
        $exitCode = 1;
    }
}

exit($exitCode);
