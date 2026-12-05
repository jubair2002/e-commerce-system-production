<?php
/**
 * Unit Tests: Shared State Readiness (SHARED_STATE=0 vs SHARED_STATE=1)
 *
 * Covers every changed path:
 * - pretty_urls_active() with SHARED_STATE=0 (lockfile fallback) vs SHARED_STATE=1 (DB settings only)
 * - cron_record_heartbeat() & cron_get_heartbeats() with SHARED_STATE=0 (JSON file) vs SHARED_STATE=1 (DB/Redis)
 * - cache_lock() & cache_unlock() with SHARED_STATE=0 (temp flock) vs SHARED_STATE=1 (DB GET_LOCK when Redis down)
 * - RedisCache & FileCache::driver() with SHARED_STATE=1 (never reads/writes FileCache on disk)
 * - bin/check-shared-state.php evaluation & non-zero CLI exit when unsafe
 */

declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/config/env.php';
require_once $root . '/includes/functions.php';
require_once $root . '/includes/FileCache.php';
require_once $root . '/bin/check-shared-state.php';

$passed = 0;
$failed = 0;

function ss_assert(string $label, bool $cond, string $detail = ''): void
{
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "  [PASS] {$label}\n";
    } else {
        $failed++;
        echo "  [FAIL] {$label}" . ($detail !== '' ? " - {$detail}" : '') . "\n";
    }
}

function set_test_env(string $key, string $val): void
{
    $_ENV[$key] = $val;
    $_SERVER[$key] = $val;
    putenv("{$key}={$val}");
}

echo "==========================================================\n";
echo "Shared State Readiness Test Suite (SHARED_STATE=0 & 1)\n";
echo "==========================================================\n";

$pdo = db();
$lockFile = $root . '/storage/pretty_urls.on';
$hadLockFile = file_exists($lockFile);
$hbFile = $root . '/storage/cron_heartbeats.json';
$hbBackup = is_file($hbFile) ? file_get_contents($hbFile) : null;
$origPrettyDb = $pdo->query("SELECT `value` FROM `settings` WHERE `key_name` = 'pretty_urls' LIMIT 1")->fetchColumn();

try {
    // 1. pretty_urls_active() with SHARED_STATE=0 vs SHARED_STATE=1
    $pdo->prepare("INSERT INTO `settings` (`key_name`, `value`) VALUES ('pretty_urls', '0') ON DUPLICATE KEY UPDATE `value` = '0'")->execute();
    if (function_exists('cache_bump')) {
        cache_bump('settings');
    }
    FileCache::delete('settings:all');
    @file_put_contents($lockFile, 'test');

    // In SHARED_STATE=0, when DB setting pretty_urls is '0', pretty_urls_active() returns false;
    // when DB setting row is absent, SHARED_STATE=0 falls back to storage/pretty_urls.on!
    set_test_env('SHARED_STATE', '0');
    $pdo->exec("DELETE FROM `settings` WHERE `key_name` = 'pretty_urls'");
    $sc = &setting_cache();
    unset($sc['pretty_urls']);
    FileCache::delete('settings:all');
    ss_assert('SHARED_STATE=0: pretty_urls_active() falls back to storage/pretty_urls.on when DB key missing',
        pretty_urls_active(true) === true);

    // With SHARED_STATE=1, missing DB key or DB=0 ignores storage/pretty_urls.on completely!
    set_test_env('SHARED_STATE', '1');
    ss_assert('SHARED_STATE=1: pretty_urls_active() ignores storage/pretty_urls.on when DB key missing',
        pretty_urls_active(true) === false);

    update_setting('pretty_urls', '1');
    @unlink($lockFile);
    ss_assert('SHARED_STATE=1: pretty_urls_active() reads 1 from settings table even without lockfile',
        pretty_urls_active(true) === true);

    // 2. cron_record_heartbeat() & cron_get_heartbeats() with SHARED_STATE=0 vs 1
    $testJob = 'ss_test_job_' . uniqid();
    set_test_env('SHARED_STATE', '0');
    cron_record_heartbeat($testJob, 'ok', 'local_mode');
    $hb0 = cron_get_heartbeats();
    ss_assert('SHARED_STATE=0: cron_record_heartbeat writes to storage/cron_heartbeats.json',
        isset($hb0[$testJob]) && ($hb0[$testJob]['note'] ?? '') === 'local_mode');

    set_test_env('SHARED_STATE', '1');
    cron_record_heartbeat($testJob, 'ok', 'shared_mode');
    $hb1 = cron_get_heartbeats();
    $dbRow = $pdo->query("SELECT `value` FROM `settings` WHERE `key_name` = " . $pdo->quote('cron_hb_' . $testJob))->fetchColumn();
    ss_assert('SHARED_STATE=1: cron_record_heartbeat persists to DB settings and cron_get_heartbeats reads it',
        isset($hb1[$testJob]) && ($hb1[$testJob]['note'] ?? '') === 'shared_mode' && is_string($dbRow) && str_contains($dbRow, 'shared_mode'));

    $pdo->prepare("DELETE FROM `settings` WHERE `key_name` = :k")->execute([':k' => 'cron_hb_' . $testJob]);

    // 3. cache_lock() / cache_unlock() with SHARED_STATE=0 vs 1
    $lockName = 'ss_lock_' . uniqid();
    set_test_env('SHARED_STATE', '0');
    $tok0 = cache_lock($lockName, 10, 0);
    ss_assert('SHARED_STATE=0: cache_lock uses local flock fallback (f:...) when Redis unavailable',
        is_string($tok0) && str_starts_with($tok0, 'f:') && cache_unlock($lockName, $tok0));

    set_test_env('SHARED_STATE', '1');
    $tok1 = cache_lock($lockName, 10, 0);
    ss_assert('SHARED_STATE=1: cache_lock uses MySQL GET_LOCK (db:...) when Redis unavailable',
        is_string($tok1) && str_starts_with($tok1, 'db:') && cache_unlock($lockName, $tok1));

    // 4. FileCache / RedisCache never uses local disk cache when SHARED_STATE=1
    $diskKey = 'ss_no_disk_' . uniqid();
    set_test_env('SHARED_STATE', '1');
    set_test_env('CACHE_DRIVER', 'redis');
    FileCache::resetDriver();
    FileCache::set($diskKey, 'val', 60);
    $diskFile = FileCache::getFilePath(FileCache::normalizeKey($diskKey));
    ss_assert('SHARED_STATE=1: RedisCache does NOT write fallback files to storage/cache', !file_exists($diskFile));

    set_test_env('CACHE_DRIVER', 'file');
    FileCache::resetDriver();
    ss_assert('SHARED_STATE=1: FileCache::driver() refuses local FileCacheDriver (uses NullCache)',
        FileCache::driver() instanceof NullCache);

    set_test_env('SHARED_STATE', '0');
    set_test_env('CACHE_DRIVER', 'file');
    FileCache::resetDriver();
    ss_assert('SHARED_STATE=0: FileCache::driver() preserves FileCacheDriver',
        FileCache::driver() instanceof FileCacheDriver);

    // 5. bin/check-shared-state.php checks
    set_test_env('CACHE_DRIVER', 'file');
    set_test_env('SESSION_DRIVER', 'files');
    set_test_env('RATE_LIMIT_DRIVER', 'file');
    set_test_env('APP_ROLE', 'all');
    set_test_env('TRUSTED_PROXIES', '');
    $unsafe = evaluate_shared_state_checks(static fn(string $role): bool => false);
    $failNames = array_column(array_filter($unsafe, static fn($c) => !$c['ok']), 'name');
    ss_assert('check-shared-state flags unsafe file drivers, missing TRUSTED_PROXIES, APP_ROLE=all, down Redis',
        in_array('CACHE_DRIVER=redis', $failNames, true)
        && in_array('SESSION_DRIVER=redis', $failNames, true)
        && in_array('RATE_LIMIT_DRIVER=redis', $failNames, true)
        && in_array('Redis reachable (cache + state)', $failNames, true)
        && in_array('TRUSTED_PROXIES set', $failNames, true)
        && in_array('APP_ROLE value', $failNames, true)
        && in_array('Single scheduler expected', $failNames, true)
    );

    set_test_env('CACHE_DRIVER', 'redis');
    set_test_env('SESSION_DRIVER', 'redis');
    set_test_env('RATE_LIMIT_DRIVER', 'redis');
    set_test_env('TRAFFIC_BUFFER_DRIVER', 'redis');
    set_test_env('STORAGE_PRIMARY', 's3');
    set_test_env('S3_BUCKET', 'test-bucket');
    set_test_env('AWS_ACCESS_KEY_ID', 'AKIA_TEST');
    set_test_env('AWS_SECRET_ACCESS_KEY', 'SECRET_TEST');
    set_test_env('STORAGE_FALLBACK', 'none');
    set_test_env('TRUSTED_PROXIES', '172.16.0.0/12');
    set_test_env('APP_ROLE', 'web');
    set_test_env('SCHEDULER_REPLICAS', '1');
    $safe = evaluate_shared_state_checks(static fn(string $role): bool => true);
    $safeFails = array_filter($safe, static fn($c) => !$c['ok']);
    ss_assert('check-shared-state passes all 10 checks when split config is safe', empty($safeFails));

    // Real CLI non-zero exit when unsafe
    $cliRc = 0;
    exec('CACHE_DRIVER=file APP_ROLE=all php ' . escapeshellarg($root . '/bin/check-shared-state.php') . ' >/dev/null 2>&1', $cliOut, $cliRc);
    ss_assert('bin/check-shared-state.php exits non-zero when split mode is unsafe', $cliRc !== 0);
} finally {
    // Restore original state
    set_test_env('SHARED_STATE', '0');
    FileCache::resetDriver();
    if ($origPrettyDb !== false) {
        $pdo->prepare("INSERT INTO `settings` (`key_name`, `value`) VALUES ('pretty_urls', :v) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)")
            ->execute([':v' => (string)$origPrettyDb]);
    } else {
        $pdo->exec("DELETE FROM `settings` WHERE `key_name` = 'pretty_urls'");
    }
    if ($hadLockFile) {
        @file_put_contents($lockFile, date('c'));
    } else {
        @unlink($lockFile);
    }
    if ($hbBackup !== null) {
        @file_put_contents($hbFile, $hbBackup);
    } else {
        @unlink($hbFile);
    }
    FileCache::delete('settings:all');
}

echo "==========================================================\n";
echo "Results: {$passed} passed, {$failed} failed\n";
echo "==========================================================\n";

exit($failed > 0 ? 1 : 0);
