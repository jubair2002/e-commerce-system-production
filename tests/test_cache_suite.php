<?php
/**
 * Cache Suite Tests (ArrayCache, NullCache, FileCacheDriver, FileCache facade,
 * RedisCache fail-open & live Redis when available, cache_lock/cache_unlock).
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/FileCache.php';

$pass = 0;
$fail = 0;

function assert_true(bool $cond, string $msg): void
{
    global $pass, $fail;
    if ($cond) {
        $pass++;
    } else {
        $fail++;
        fwrite(STDERR, "FAIL: {$msg}\n");
    }
}

// 1. ArrayCache (L1)
$arr = new ArrayCache();
$arr->set('products:1', ['id' => 1], 60);
assert_true($arr->has('products:1'), 'ArrayCache has');
assert_true($arr->get('products:1') === ['id' => 1], 'ArrayCache get/set');
$arr->delete('products:1');
assert_true($arr->get('products:1', 'miss') === 'miss', 'ArrayCache delete verified');
$arr->set('shop:a', 1, 60);
$arr->clear();
assert_true($arr->get('shop:a', 'miss') === 'miss', 'ArrayCache clear');

// 2. NullCache
$null = new NullCache();
assert_true($null->set('k', 'v', 60) === false, 'NullCache set returns false (no-op)');
assert_true($null->get('k', 'def') === 'def', 'NullCache get always misses');

// 3. FileCacheDriver & FileCache facade
$tmpDir = sys_get_temp_dir() . '/jp_test_cache_' . getmypid();
$fc = new FileCacheDriver($tmpDir);
FileCache::resetDriver($fc);
FileCache::set('settings:test_key', ['a' => 1, 'b' => 'hello'], 120);
assert_true(FileCache::get('settings:test_key') === ['a' => 1, 'b' => 'hello'], 'FileCache set/get');
assert_true(FileCache::delete('settings:test_key'), 'FileCache delete');
assert_true(FileCache::get('settings:test_key', null) === null, 'FileCache deleted');

$negCalls = 0;
$n1 = $fc->remember('neg:missing', 60, function () use (&$negCalls) { $negCalls++; return null; }, true);
$n2 = $fc->remember('neg:missing', 60, function () use (&$negCalls) { $negCalls++; return 'should_not_run'; }, true);
assert_true($n1 === null && $n2 === null && $negCalls === 1, 'FileCacheDriver negative caching');

$swr = $fc->rememberSwr('swr:1', 60, 120, fn() => ['ts' => 1]);
assert_true($swr === ['ts' => 1], 'FileCacheDriver rememberSwr');

assert_true(FileCache::flush(), 'FileCache flush');
@rmdir($tmpDir);

// 4. RedisCache fail-open when Redis is unreachable
putenv('CACHE_DRIVER=redis');
putenv('REDIS_CACHE_HOST=127.0.0.1');
putenv('REDIS_CACHE_PORT=63999'); // unreachable port
putenv('REDIS_STATE_HOST=127.0.0.1');
putenv('REDIS_STATE_PORT=63998'); // unreachable port
FileCache::resetDriver(null);
$driver = FileCache::driver();
assert_true($driver instanceof RedisCache, 'CACHE_DRIVER=redis selects RedisCache');
assert_true(FileCache::set('failopen:k1', 'fallback_ok', 60), 'RedisCache fail-open set succeeds via FileCacheDriver');
assert_true(FileCache::get('failopen:k1') === 'fallback_ok', 'RedisCache fail-open get returns fallback value');
assert_true(ConnectionManager::breakerState('cache') === 'open', 'RedisCache unreachable trips circuit breaker');

// 5. Distributed lock fallback
$tok = cache_lock('test_cron_lock', 5, 0);
assert_true(is_string($tok) && str_starts_with($tok, 'f:'), 'cache_lock falls back to flock');
assert_true(cache_unlock('test_cron_lock', $tok), 'cache_unlock releases flock');

// Restore default driver & cleanup
putenv('CACHE_DRIVER=file');
FileCache::resetDriver(null);
FileCache::delete('failopen:k1');

echo "Cache suite: {$pass} passed, {$fail} failed.\n";
exit($fail > 0 ? 1 : 0);
