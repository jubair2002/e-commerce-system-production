<?php
/**
 * Session, RateLimiter, TRUSTED_PROXIES, and Temp State Suite Tests.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/cache/RedisSessionHandler.php';

$pass = 0;
$fail = 0;

function sr_assert(bool $cond, string $msg): void
{
    global $pass, $fail;
    if ($cond) {
        $pass++;
    } else {
        $fail++;
        fwrite(STDERR, "FAIL: {$msg}\n");
    }
}

// 1. RateLimiter (file fallback)
$bucket = 'test_rl_' . getmypid() . '_' . mt_rand(1000, 9999);
RateLimiter::clear($bucket);
sr_assert(RateLimiter::attempt($bucket, 3, 60) === true, 'RateLimiter attempt 1/3 allowed');
sr_assert(RateLimiter::attempt($bucket, 3, 60) === true, 'RateLimiter attempt 2/3 allowed');
sr_assert(RateLimiter::attempt($bucket, 3, 60) === true, 'RateLimiter attempt 3/3 allowed');
sr_assert(RateLimiter::attempt($bucket, 3, 60) === false, 'RateLimiter attempt 4/3 blocked');
RateLimiter::clear($bucket);
sr_assert(RateLimiter::tooManyAttempts($bucket, 3, 60) === false, 'RateLimiter clear resets count');

// 2. get_client_ip() & TRUSTED_PROXIES
$origServer = $_SERVER;
$_SERVER['REMOTE_ADDR'] = '203.0.113.50';
$_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.1';
putenv('TRUSTED_PROXIES=');
sr_assert(get_client_ip() === '203.0.113.50', 'Untrusted REMOTE_ADDR ignores X-Forwarded-For when TRUSTED_PROXIES is empty');

putenv('TRUSTED_PROXIES=10.0.0.0/8,172.16.0.0/12');
sr_assert(get_client_ip() === '203.0.113.50', 'Untrusted REMOTE_ADDR ignores X-Forwarded-For when not in TRUSTED_PROXIES');

$_SERVER['REMOTE_ADDR'] = '10.1.2.3';
$_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.99, 10.0.0.5';
sr_assert(get_client_ip() === '198.51.100.99', 'Trusted proxy extracts rightmost untrusted IP from X-Forwarded-For');
putenv('TRUSTED_PROXIES=');
$_SERVER = $origServer;

// 3. RedisSessionHandler fail-open fallback
putenv('REDIS_STATE_HOST=127.0.0.1');
putenv('REDIS_STATE_PORT=63998');
$handler = new RedisSessionHandler();
$sessDir = sys_get_temp_dir() . '/jp_test_sess_' . getmypid();
$sid = 'testsid' . bin2hex(random_bytes(8));
sr_assert($handler->open($sessDir, 'PHPSESSID') === true, 'RedisSessionHandler open');
sr_assert($handler->write($sid, 'customer_id|i:42;') === true, 'RedisSessionHandler write fallback');
sr_assert($handler->validateId($sid) === true, 'RedisSessionHandler validateId fallback');
sr_assert($handler->read($sid) === 'customer_id|i:42;', 'RedisSessionHandler read fallback');
sr_assert($handler->updateTimestamp($sid, 'customer_id|i:42;') === true, 'RedisSessionHandler updateTimestamp fallback');
sr_assert($handler->destroy($sid) === true, 'RedisSessionHandler destroy fallback');
sr_assert($handler->validateId($sid) === false, 'RedisSessionHandler validateId false after destroy');
@rmdir($sessDir);

// 4. state_temp_set / get / delete fallback
state_temp_set('unit_test_import', ['rows' => [1, 2, 3]], 60);
sr_assert(state_temp_get('unit_test_import') === ['rows' => [1, 2, 3]], 'state_temp_set/get fallback');
state_temp_delete('unit_test_import');
sr_assert(state_temp_get('unit_test_import') === null, 'state_temp_delete fallback');

echo "Session & RateLimit suite: {$pass} passed, {$fail} failed.\n";
exit($fail > 0 ? 1 : 0);
