<?php
/**
 * Cloudflare Turnstile verification and admin login integration tests.
 */

declare(strict_types=1);

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}

require_once __DIR__ . '/../config/env.php';
require_once __DIR__ . '/../includes/turnstile.php';

$pass = 0;
$fail = 0;

function ts_assert(bool $cond, string $label): void
{
    global $pass, $fail;
    if ($cond) {
        $pass++;
        echo "[PASS] {$label}\n";
    } else {
        $fail++;
        echo "[FAIL] {$label}\n";
    }
}

function set_test_env(array $vars): void
{
    foreach ($vars as $k => $v) {
        if ($v === null) {
            unset($_ENV[$k], $_SERVER[$k]);
            putenv($k);
        } else {
            $_ENV[$k] = $v;
            $_SERVER[$k] = $v;
            putenv("{$k}={$v}");
        }
    }
}

// 1. Enablement rules
set_test_env(['TURNSTILE_ENABLED' => null, 'TURNSTILE_SITE_KEY' => '', 'TURNSTILE_SECRET_KEY' => '']);
ts_assert(turnstile_enabled() === false, 'Disabled when unset and keys empty');

set_test_env(['TURNSTILE_ENABLED' => null, 'TURNSTILE_SITE_KEY' => 'site_abc', 'TURNSTILE_SECRET_KEY' => 'sec_xyz']);
ts_assert(turnstile_enabled() === true, 'Auto-enabled when both keys are present');

set_test_env(['TURNSTILE_ENABLED' => 'false', 'TURNSTILE_SITE_KEY' => 'site_abc', 'TURNSTILE_SECRET_KEY' => 'sec_xyz']);
ts_assert(turnstile_enabled() === false, 'Explicit TURNSTILE_ENABLED=false overrides keys');

set_test_env(['TURNSTILE_ENABLED' => 'true', 'TURNSTILE_SITE_KEY' => '', 'TURNSTILE_SECRET_KEY' => '']);
ts_assert(turnstile_enabled() === true, 'Explicit TURNSTILE_ENABLED=true stays enabled even with missing keys');

// 2. Empty and oversized tokens reject before HTTP call
$httpCalled = false;
$noCallTransport = static function () use (&$httpCalled): ?string {
    $httpCalled = true;
    return json_encode(['success' => true]);
};

set_test_env(['TURNSTILE_ENABLED' => 'true', 'TURNSTILE_SITE_KEY' => 'site_abc', 'TURNSTILE_SECRET_KEY' => 'sec_xyz']);
$resEmpty = turnstile_verify('   ', '203.0.113.10', $noCallTransport);
ts_assert($resEmpty['ok'] === false && !$httpCalled && $resEmpty['codes'] === ['missing-input-response'], 'Empty token fails closed without HTTP request');

$resHuge = turnstile_verify(str_repeat('a', 2049), '203.0.113.10', $noCallTransport);
ts_assert($resHuge['ok'] === false && !$httpCalled && $resHuge['codes'] === ['invalid-input-response'], 'Oversized token (>2048) fails closed without HTTP request');

// 3. Missing secret key fails closed
set_test_env(['TURNSTILE_SECRET_KEY' => '']);
$resNoSec = turnstile_verify('valid-token-123', '203.0.113.10', $noCallTransport);
ts_assert($resNoSec['ok'] === false && !$httpCalled && $resNoSec['codes'] === ['missing-input-secret'], 'Missing secret fails closed');

// 4. Transport failure / invalid JSON fails closed
set_test_env(['TURNSTILE_SECRET_KEY' => 'sec_xyz']);
$resNetFail = turnstile_verify('valid-token-123', '203.0.113.10', static fn() => null);
ts_assert($resNetFail['ok'] === false && $resNetFail['codes'] === ['siteverify-unreachable'], 'Transport failure fails closed');

$resBadJson = turnstile_verify('valid-token-123', '203.0.113.10', static fn() => '{bad json');
ts_assert($resBadJson['ok'] === false && $resBadJson['codes'] === ['invalid-json'], 'Invalid JSON response fails closed');

// 5. Cloudflare rejection and action/hostname mismatches
$resRejected = turnstile_verify('bad-token', '203.0.113.10', static fn() => json_encode([
    'success' => false,
    'error-codes' => ['invalid-input-response'],
]));
ts_assert($resRejected['ok'] === false && $resRejected['codes'] === ['invalid-input-response'], 'Rejected token returns ok=false with error codes');

$resActionMismatch = turnstile_verify('valid-token', '203.0.113.10', static fn() => json_encode([
    'success' => true,
    'action' => 'contact_form',
]));
ts_assert($resActionMismatch['ok'] === false && $resActionMismatch['codes'] === ['action-mismatch'], 'Mismatched Turnstile action is rejected');

set_test_env(['TURNSTILE_VERIFY_HOSTNAME' => 'true']);
$resHostMismatch = turnstile_verify('valid-token', '203.0.113.10', static fn() => json_encode([
    'success' => true,
    'action' => 'admin_login',
    'hostname' => 'evil.example.com',
]), 'admin_login', 'admin.example.com:8443');
ts_assert($resHostMismatch['ok'] === false && $resHostMismatch['codes'] === ['hostname-mismatch'], 'Mismatched hostname is rejected when TURNSTILE_VERIFY_HOSTNAME=true');

// 6. Successful verification forwards secret, response, remoteip
$captured = [];
$resSuccess = turnstile_verify('good-token-abc', '203.0.113.10', static function (string $url, array $fields, int $timeout) use (&$captured): string {
    $captured = compact('url', 'fields', 'timeout');
    return json_encode([
        'success' => true,
        'action' => 'admin_login',
        'hostname' => 'admin.example.com',
    ]);
}, 'admin_login', 'admin.example.com:443');

ts_assert(
    $resSuccess['ok'] === true
    && $captured['url'] === 'https://challenges.cloudflare.com/turnstile/v0/siteverify'
    && ($captured['fields']['secret'] ?? '') === 'sec_xyz'
    && ($captured['fields']['response'] ?? '') === 'good-token-abc'
    && ($captured['fields']['remoteip'] ?? '') === '203.0.113.10',
    'Successful Turnstile verification validates fields and hostname'
);

// 7. Integration checks in admin/login.php and config/config.php
$loginSrc = (string)file_get_contents(__DIR__ . '/../admin/login.php');
$posVerify = strpos($loginSrc, 'turnstile_verify(');
$posAttempt = strpos($loginSrc, 'attempt_login(');
ts_assert(
    $posVerify !== false && $posAttempt !== false && $posVerify < $posAttempt,
    'admin/login.php verifies Turnstile before calling attempt_login()'
);
ts_assert(
    str_contains($loginSrc, 'https://challenges.cloudflare.com/turnstile/v0/api.js')
    && str_contains($loginSrc, 'class="cf-turnstile"')
    && str_contains($loginSrc, 'data-action="admin_login"'),
    'admin/login.php renders Cloudflare Turnstile widget and script'
);

$cfgSrc = (string)file_get_contents(__DIR__ . '/../config/config.php');
ts_assert(
    str_contains($cfgSrc, 'https://challenges.cloudflare.com') && str_contains($cfgSrc, 'frame-src'),
    'config/config.php CSP permits Cloudflare Turnstile script, connect, and frame sources'
);

foreach (['docker-compose.yml', 'docker-compose.split.yml'] as $composeFile) {
    $composeSrc = (string)file_get_contents(__DIR__ . '/../' . $composeFile);
    ts_assert(
        str_contains($composeSrc, 'TURNSTILE_ENABLED')
        && str_contains($composeSrc, 'TURNSTILE_SITE_KEY')
        && str_contains($composeSrc, 'TURNSTILE_SECRET_KEY'),
        "{$composeFile} passes TURNSTILE_* env vars to containers"
    );
}

echo "\nTurnstile Tests: {$pass} passed, {$fail} failed\n";
exit($fail > 0 ? 1 : 0);
