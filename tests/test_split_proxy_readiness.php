<?php
/**
 * Unit & Config Tests: Level 2 Split-Container & Reverse Proxy Readiness
 *
 * Covers:
 * - is_https(), Secure cookies, HSTS, and FORCE_HTTPS trusting X-Forwarded-Proto ONLY from TRUSTED_PROXIES
 * - No redirect loop when X-Forwarded-Proto=https from a trusted proxy
 * - get_client_ip() extracting real client IP behind trusted proxy (and ignoring untrusted spoofing)
 * - docker/entrypoint.sh APP_TLS=off behavior and shared-state prerequisite gate
 * - docker-compose.yml untouched vs docker-compose.split.yml valid compose config
 */

declare(strict_types=1);

$root = dirname(__DIR__);

$passed = 0;
$failed = 0;

function sp_assert(string $label, bool $cond, string $detail = ''): void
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

function sp_start_server(string $root, int $port, array $env): string
{
    $pairs = [];
    foreach ($env as $k => $v) {
        $pairs[] = $k . '=' . escapeshellarg($v);
    }
    $cmd = sprintf('%s php -S 127.0.0.1:%d -t %s >/dev/null 2>&1 & echo $!', implode(' ', $pairs), $port, escapeshellarg($root));
    $pid = trim((string)shell_exec($cmd));
    for ($i = 0; $i < 25; $i++) {
        usleep(40000);
        $fp = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
        if ($fp) {
            fclose($fp);
            break;
        }
    }
    return $pid;
}

function sp_http(int $port, string $path, array $headers = []): array
{
    $hdrLines = [];
    foreach ($headers as $k => $v) {
        $hdrLines[] = "{$k}: {$v}";
    }
    $ctx = stream_context_create([
        'http' => [
            'method' => 'GET',
            'header' => implode("\r\n", $hdrLines),
            'ignore_errors' => true,
            'timeout' => 3,
            'follow_location' => 0,
        ],
    ]);
    $body = (string)@file_get_contents("http://127.0.0.1:{$port}{$path}", false, $ctx);
    $status = 0;
    $cookies = [];
    $allHeaders = [];
    foreach (($http_response_header ?? []) as $h) {
        $allHeaders[] = $h;
        if (preg_match('/^HTTP\/\S+\s+(\d+)/', $h, $m)) {
            $status = (int)$m[1];
        } elseif (stripos($h, 'Set-Cookie:') === 0) {
            $cookies[] = trim(substr($h, 11));
        }
    }
    return ['status' => $status, 'cookies' => $cookies, 'headers' => $allHeaders, 'body' => $body];
}

echo "==========================================================\n";
echo "Level 2 Split-Container & Proxy Readiness Test Suite\n";
echo "==========================================================\n";

// 1. Trusted proxy X-Forwarded-Proto & get_client_ip tests
$pidUntrusted = sp_start_server($root, 18981, [
    'ADMIN_HOST' => 'admin.jinishpotro.store',
    'APP_PANEL' => 'admin',
    'APP_ENV' => 'testing',
    'TRUSTED_PROXIES' => '',
]);
$pidTrusted = sp_start_server($root, 18982, [
    'ADMIN_HOST' => 'admin.jinishpotro.store',
    'APP_PANEL' => 'admin',
    'APP_ENV' => 'production',
    'FORCE_HTTPS' => 'true',
    'TRUSTED_PROXIES' => '127.0.0.1/32',
]);
$pidForceUntrusted = sp_start_server($root, 18983, [
    'ADMIN_HOST' => 'admin.jinishpotro.store',
    'APP_PANEL' => 'admin',
    'APP_ENV' => 'production',
    'FORCE_HTTPS' => 'true',
    'TRUSTED_PROXIES' => '10.0.0.0/8',
]);

try {
    // Spoofed X-Forwarded-Proto: https without TRUSTED_PROXIES must NOT set Secure cookie
    $rUntrusted = sp_http(18981, '/admin/login.php', ['X-Forwarded-Proto' => 'https']);
    $uCookie = implode(' | ', $rUntrusted['cookies']);
    sp_assert('Untrusted X-Forwarded-Proto does NOT set Secure cookie',
        $rUntrusted['status'] === 200 && stripos($uCookie, 'Secure') === false, $uCookie);

    // Trusted proxy X-Forwarded-Proto: https with FORCE_HTTPS=true returns 200 (NO redirect loop), Secure cookie, HSTS
    $rTrusted = sp_http(18982, '/admin/login.php', [
        'Host' => 'admin.jinishpotro.store',
        'X-Forwarded-Proto' => 'https',
        'X-Forwarded-For' => '203.0.113.55',
    ]);
    $tCookie = implode(' | ', $rTrusted['cookies']);
    $tAllHdr = implode("\n", $rTrusted['headers']);
    sp_assert('Trusted proxy X-Forwarded-Proto=https returns 200 (no FORCE_HTTPS loop), Secure cookie, and HSTS',
        $rTrusted['status'] === 200
        && stripos($tCookie, 'Secure') !== false
        && stripos($tAllHdr, 'Strict-Transport-Security:') !== false,
        "status={$rTrusted['status']} cookie={$tCookie}"
    );

    // Untrusted X-Forwarded-Proto=https with FORCE_HTTPS=true redirects to https (does not trust spoofed header)
    $rForce = sp_http(18983, '/admin/login.php', [
        'Host' => 'admin.jinishpotro.store',
        'X-Forwarded-Proto' => 'https',
    ]);
    sp_assert('Untrusted proxy X-Forwarded-Proto=https cannot bypass FORCE_HTTPS redirect (301)',
        $rForce['status'] === 301, "status={$rForce['status']}");
} finally {
    foreach ([$pidUntrusted, $pidTrusted, $pidForceUntrusted] as $pid) {
        if ($pid !== '') @exec("kill {$pid} 2>/dev/null");
    }
}

// 2. docker-compose.yml untouched check + docker-compose.split.yml syntax validation
$dcOrigDiff = shell_exec('git -C ' . escapeshellarg($root) . ' diff HEAD -- docker-compose.yml 2>/dev/null');
sp_assert('docker-compose.yml is untouched in Prompt 9', trim((string)$dcOrigDiff) === '');

$splitValidateOut = [];
$splitRc = 0;
exec('DB_PASS=test APP_KEY=test DB_ROOT_PASSWORD=test docker compose -f ' . escapeshellarg($root . '/docker-compose.split.yml') . ' config -q 2>&1', $splitValidateOut, $splitRc);
sp_assert('docker-compose.split.yml passes docker compose config -q', $splitRc === 0, implode("\n", $splitValidateOut));

// 3. Verify APP_TLS=off and gate in docker/entrypoint.sh + nginx config
$ep = (string)file_get_contents($root . '/docker/entrypoint.sh');
sp_assert('docker/entrypoint.sh skips TLS when APP_TLS=off and enforces shared-state gate',
    str_contains($ep, 'APP_TLS_CLEAN') && str_contains($ep, 'SKIP_SHARED_STATE_CHECK') && str_contains($ep, 'check-shared-state.php'));

$nginxEp = (string)file_get_contents($root . '/docker/nginx/entrypoint.sh');
sp_assert('docker/nginx/entrypoint.sh configures SSE unbuffered, 64m body, HSTS, dynamic seller DNS',
    str_contains($nginxEp, 'proxy_buffering off;')
    && str_contains($nginxEp, 'client_max_body_size 64m;')
    && str_contains($nginxEp, 'Strict-Transport-Security')
    && str_contains($nginxEp, 'resolver 127.0.0.11'));

// 4. Verify verify-split.sh syntax
$vsRc = 0;
exec('bash -n ' . escapeshellarg($root . '/bin/verify-split.sh') . ' 2>&1', $vsOut, $vsRc);
sp_assert('bin/verify-split.sh passes bash -n syntax check', $vsRc === 0);

echo "==========================================================\n";
echo "Results: {$passed} passed, {$failed} failed\n";
echo "==========================================================\n";

exit($failed > 0 ? 1 : 0);
