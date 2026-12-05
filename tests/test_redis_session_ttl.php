<?php
/**
 * Unit Tests: RedisSessionHandler TTL classification & state_temp_key actor ID
 */

declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/config/config.php';
require_once $root . '/includes/cache/ConnectionManager.php';
require_once $root . '/includes/cache/RedisSessionHandler.php';
require_once $root . '/includes/cache/helpers.php';

$passed = 0;
$failed = 0;

function ttl_assert(string $label, bool $cond, string $detail = ''): void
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

echo "==========================================================\n";
echo "Redis Session TTL & State Key Test Suite\n";
echo "==========================================================\n";

$ttlAdmin = max(300, (int)env('SESSION_TTL_ADMIN', '28800'));
$ttlUser  = max(300, (int)env('SESSION_TTL', '86400'));
$ttlAnon  = max(60, (int)env('SESSION_TTL_ANON', '1800'));

$handler = new RedisSessionHandler();

// Helper to produce real PHP session serialization strings via session_encode()
$encodeSession = static function (array $vars): string {
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    $tmpSave = sys_get_temp_dir() . '/jp_sess_enc_' . getmypid();
    @mkdir($tmpSave, 0770, true);
    ini_set('session.save_handler', 'files');
    ini_set('session.save_path', $tmpSave);
    ini_set('session.serialize_handler', 'php');
    @session_start();
    $_SESSION = $vars;
    $encoded = (string)session_encode();
    $_SESSION = [];
    session_destroy();
    @rmdir($tmpSave);
    return $encoded;
};

// 1. Admin session ($_SESSION['user'])
$adminSerialized = $encodeSession([
    'csrf_token' => 'abc123token',
    'user' => ['id' => 7, 'name' => 'Admin', 'email' => 'admin@example.com', 'role' => 'admin'],
]);
ttl_assert('Real serialized admin session classifies as SESSION_TTL_ADMIN',
    str_contains($adminSerialized, 'user|a:') && $handler->ttlForData($adminSerialized) === $ttlAdmin,
    'got=' . $handler->ttlForData($adminSerialized));

// 2. Customer with cart ($_SESSION['customer'] + $_SESSION['cart'])
$customerSerialized = $encodeSession([
    'csrf_token' => 'custtoken',
    'customer' => ['id' => 42, 'email' => 'c@example.com'],
    'cart' => ['10:0' => 2],
]);
ttl_assert('Real serialized customer+cart session classifies as SESSION_TTL',
    str_contains($customerSerialized, 'customer|a:') && $handler->ttlForData($customerSerialized) === $ttlUser,
    'got=' . $handler->ttlForData($customerSerialized));

// 3. Guest cart / coupon / checkout_token / last_placed_order
foreach (['cart' => ['3:0' => 1], 'applied_coupon' => ['code' => 'SAVE10'], 'checkout_token' => 'tok_123', 'last_placed_order' => ['id' => 99]] as $k => $v) {
    $s = $encodeSession([$k => $v]);
    ttl_assert("Real serialized session with {$k} classifies as SESSION_TTL",
        $handler->ttlForData($s) === $ttlUser,
        'got=' . $handler->ttlForData($s));
}

// 4. Anonymous session with only csrf_token
$anonSerialized = $encodeSession(['csrf_token' => 'only_csrf_token_here']);
ttl_assert('Real serialized anonymous session (csrf_token only) classifies as SESSION_TTL_ANON',
    $handler->ttlForData($anonSerialized) === $ttlAnon,
    'got=' . $handler->ttlForData($anonSerialized));

// 5. Session with BOTH admin user and customer/cart (admin TTL wins)
$bothSerialized = $encodeSession([
    'customer' => ['id' => 42, 'email' => 'c@example.com'],
    'cart' => ['10:0' => 1],
    'user' => ['id' => 7, 'role' => 'admin'],
]);
ttl_assert('Session with both admin user and customer+cart classifies as SESSION_TTL_ADMIN',
    $handler->ttlForData($bothSerialized) === $ttlAdmin,
    'got=' . $handler->ttlForData($bothSerialized));

// 6. False-positive boundary checks (other_user|a: or embedded string)
$otherUserSerialized = $encodeSession(['other_user' => ['id' => 1], 'note' => 'user|a:1:{}']);
ttl_assert('Key prefix other_user and string literal do not trigger admin TTL',
    $handler->ttlForData($otherUserSerialized) === $ttlAnon,
    'got=' . $handler->ttlForData($otherUserSerialized));

// 7. state_temp_key uses $_SESSION['user']['id']
$_SESSION = ['user' => ['id' => 314]];
$tempKey = state_temp_key('import_preview');
ttl_assert('state_temp_key uses real $_SESSION["user"]["id"]', str_contains($tempKey, '{import}:314:import_preview'), "key={$tempKey}");
$_SESSION = [];

// 8. RedisSessionHandler local file fallback works cleanly
$fbDir = sys_get_temp_dir() . '/jp_redis_fb_' . uniqid();
$fbId  = 'testfb' . bin2hex(random_bytes(10));
ttl_assert('RedisSessionHandler::open creates fallback dir', $handler->open($fbDir, 'PHPSESSID'));
ttl_assert('RedisSessionHandler::write falls back to local file', $handler->write($fbId, $adminSerialized));
ttl_assert('RedisSessionHandler::validateId detects fallback file', $handler->validateId($fbId));
ttl_assert('RedisSessionHandler::read returns fallback file content', $handler->read($fbId) === $adminSerialized);
ttl_assert('RedisSessionHandler::updateTimestamp succeeds on fallback file', $handler->updateTimestamp($fbId, $adminSerialized));
ttl_assert('RedisSessionHandler::destroy removes fallback file', $handler->destroy($fbId) && !$handler->validateId($fbId));
@rmdir($fbDir);

// 9. SESSION_DRIVER=files keeps standard PHP files handler
$out = shell_exec('SESSION_DRIVER=files php -r ' . escapeshellarg(
    'require "config/config.php"; echo ini_get("session.save_handler") . "|" . session_name();'
));
ttl_assert('SESSION_DRIVER=files preserves PHP files session.save_handler',
    is_string($out) && str_starts_with(trim($out), 'files|'),
    'got=' . trim((string)$out));

echo "==========================================================\n";
echo "Results: {$passed} passed, {$failed} failed\n";
echo "==========================================================\n";

exit($failed > 0 ? 1 : 0);
