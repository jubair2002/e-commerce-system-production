<?php
/**
 * Redis Failure Drills & Architecture Compliance Tests (Prompt 6).
 */
declare(strict_types=1);

require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../includes/functions.php';

$pass = 0;
$fail = 0;

function drill_assert(bool $cond, string $msg): void
{
    global $pass, $fail;
    if ($cond) {
        $pass++;
    } else {
        $fail++;
        fwrite(STDERR, "FAIL: {$msg}\n");
    }
}

// Drill 1: Circuit breaker opens on unreachable Redis and fails open cleanly
putenv('CACHE_DRIVER=redis');
putenv('REDIS_CACHE_HOST=127.0.0.1');
putenv('REDIS_CACHE_PORT=63999');
FileCache::resetDriver(null);

$val = FileCache::remember('drill:k1', 60, fn() => 'ok_via_fallback');
drill_assert($val === 'ok_via_fallback', 'Drill 1: Cache fail-open remember returns value');
drill_assert(ConnectionManager::breakerState('cache') === 'open', 'Drill 1: Breaker opens after unreachable Redis');

// Drill 2: RateLimiter fails open to file when Redis state is unreachable
putenv('RATE_LIMIT_DRIVER=redis');
putenv('REDIS_STATE_HOST=127.0.0.1');
putenv('REDIS_STATE_PORT=63998');
$rlKey = 'drill_rl_' . getmypid();
RateLimiter::clear($rlKey);
drill_assert(RateLimiter::attempt($rlKey, 2, 60) === true, 'Drill 2: RateLimiter fail-open attempt 1');
drill_assert(RateLimiter::attempt($rlKey, 2, 60) === true, 'Drill 2: RateLimiter fail-open attempt 2');
drill_assert(RateLimiter::attempt($rlKey, 2, 60) === false, 'Drill 2: RateLimiter fail-open blocks 3rd');
RateLimiter::clear($rlKey);

// Restore defaults
putenv('CACHE_DRIVER=file');
putenv('RATE_LIMIT_DRIVER=file');
FileCache::resetDriver(null);
FileCache::delete('drill:k1');

echo "Failure drills: {$pass} passed, {$fail} failed.\n";
exit($fail > 0 ? 1 : 0);
