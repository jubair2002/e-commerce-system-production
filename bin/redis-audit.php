<?php
/**
 * CLI Redis Key & TTL Auditor (Cluster-safe SCAN).
 * Usage: php bin/redis-audit.php
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit(1);
}

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/FileCache.php';

$prefix = ConnectionManager::prefix();
echo "=== Redis Audit (prefix: {$prefix}) ===\n";

foreach (['cache', 'state'] as $role) {
    $client = ConnectionManager::get($role);
    if ($client === null) {
        echo "[{$role}] Unavailable (breaker: " . ConnectionManager::breakerState($role) . ")\n";
        continue;
    }

    $keys = ConnectionManager::scanKeys($role, $prefix . '*', 200);
    $noTtl = 0;
    $oversize = 0;
    foreach ($keys as $k) {
        $ttl = (int)$client->ttl($k);
        if ($ttl === -1 && !str_ends_with($k, ':ver')) {
            $noTtl++;
        }
        $type = (string)$client->type($k);
        if ($type === 'string' || $type === '1') {
            $len = (int)$client->strlen($k);
            if ($len > 524288) {
                $oversize++;
                echo "  [WARN] Oversize key ({$len} bytes): {$k}\n";
            }
        }
    }
    echo "[{$role}] Keys: " . count($keys) . ", Missing TTL (non-:ver): {$noTtl}, >512KB: {$oversize}\n";
}
exit(0);
