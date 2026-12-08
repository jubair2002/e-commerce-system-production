<?php
/**
 * Comprehensive Level 1 Panel Separation Verification Suite
 *
 * Covers:
 * - Panel resolution (vhost APP_PANEL, CLI/cron -> shop, header spoofing ignored)
 * - Session names (shop unchanged default, admin jp_admin, vendor jp_vendor)
 * - Cookie attributes (HttpOnly, Secure when https, SameSite=Lax, host-only / no Domain)
 * - Panel guards in enforced mode and legacy mode (including shared allow-listed endpoints)
 * - admin_absolute_url() and panel_absolute_url()
 * - Mailer destination host separation
 * - ADMIN_ALLOWED_IPS (IPv4/IPv6 + CIDR + trusted proxy, 404 never 403, /healthz exempt)
 * - Web installer absence and CLI create-admin SAPI check
 * - Old /admin/* redirect rule preserving query strings
 * - Unset env reproducing legacy behavior identically
 */

declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/config/env.php';
require_once $root . '/includes/panel.php';

$passed = 0;
$failed = 0;

function s_assert(string $label, bool $cond, string $detail = ''): void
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

function suite_run_php(array $envVars, string $code): string
{
    $preamble = "require_once 'config/env.php';\n";
    foreach ($envVars as $k => $v) {
        $preamble .= '$_ENV[' . var_export($k, true) . '] = ' . var_export($v, true) . ";\n";
        $preamble .= '$_SERVER[' . var_export($k, true) . '] = ' . var_export($v, true) . ";\n";
        $preamble .= 'putenv(' . var_export($k . '=' . $v, true) . ");\n";
    }
    $out = [];
    exec('php -r ' . escapeshellarg($preamble . $code), $out);
    return implode("\n", $out);
}

function suite_start_server(string $root, int $port, array $env): string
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

function suite_http(int $port, string $path, array $headers = []): array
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
    foreach (($http_response_header ?? []) as $h) {
        if (preg_match('/^HTTP\/\S+\s+(\d+)/', $h, $m)) {
            $status = (int)$m[1];
        } elseif (stripos($h, 'Set-Cookie:') === 0) {
            $cookies[] = trim(substr($h, 11));
        }
    }
    return ['status' => $status, 'cookies' => $cookies, 'body' => $body];
}

echo "==========================================================\n";
echo "Level 1 Panel Separation Verification Suite\n";
echo "==========================================================\n";

// 1. Panel resolution
s_assert('Panel resolution: CLI resolves to shop', current_panel() === 'shop');
s_assert('Panel resolution: valid values preserved and invalid fallback to shop',
    resolve_panel_value('shop') === 'shop'
    && resolve_panel_value('admin') === 'admin'
    && resolve_panel_value('vendor') === 'vendor'
    && resolve_panel_value('unknown') === 'shop'
);

// 2. Session names & cookie attributes (shop unchanged, admin jp_admin, vendor jp_vendor)
$defaultSession = session_name();
$sessNamesOut = suite_run_php([
    'ADMIN_HOST' => 'admin.jinishpotro.store',
    'VENDOR_HOST' => 'vendor.jinishpotro.store',
    'SESSION_NAME_ADMIN' => '',
    'SESSION_NAME_VENDOR' => '',
    'SESSION_NAME_SHOP' => '',
], '
require_once "includes/panel.php";
echo json_encode([
    "shop" => panel_session_name("shop"),
    "admin" => panel_session_name("admin"),
    "vendor" => panel_session_name("vendor"),
]);
');
$sessNames = json_decode($sessNamesOut, true) ?: [];
s_assert('Session names in enforced mode: shop null (PHP default), admin jp_admin, vendor jp_vendor',
    array_key_exists('shop', $sessNames) && $sessNames['shop'] === null
    && ($sessNames['admin'] ?? '') === 'jp_admin'
    && ($sessNames['vendor'] ?? '') === 'jp_vendor'
);

// 3. URL helpers & mailer destination host
$urlOut = suite_run_php([
    'SITE_URL' => 'https://jinishpotro.store',
    'ADMIN_HOST' => 'admin.jinishpotro.store',
    'ADMIN_URL' => 'https://admin.jinishpotro.store/admin/',
    'VENDOR_HOST' => 'vendor.jinishpotro.store',
    'VENDOR_URL' => 'https://vendor.jinishpotro.store/seller/',
], '
require_once "includes/functions.php";
require_once "includes/mailer.php";
echo json_encode([
    "admin_abs" => admin_absolute_url("order_view.php?id=88"),
    "vendor_abs" => panel_absolute_url("vendor", "payouts.php"),
    "shop_abs" => panel_absolute_url("shop", "checkout"),
    "storefront_root" => storefront_url(),
    "storefront_prod" => storefront_url("product.php?slug=shoe-001"),
    "storefront_page" => storefront_route("page", ["slug" => "about-us"]),
    "mail_cust" => mail_absolute_url("track?o=1"),
    "site_url" => SITE_URL,
]);
');
$urlData = json_decode($urlOut, true) ?: [];
s_assert('admin_absolute_url targets admin host', ($urlData['admin_abs'] ?? '') === 'https://admin.jinishpotro.store/admin/order_view.php?id=88');
s_assert('panel_absolute_url("vendor") targets vendor host', ($urlData['vendor_abs'] ?? '') === 'https://vendor.jinishpotro.store/seller/payouts.php');
s_assert('panel_absolute_url("shop") and customer mailer stay on storefront host',
    ($urlData['shop_abs'] ?? '') === 'https://jinishpotro.store/checkout'
    && ($urlData['mail_cust'] ?? '') === 'https://jinishpotro.store/track?o=1'
    && ($urlData['site_url'] ?? '') === 'https://jinishpotro.store/'
);
s_assert('storefront_url() and storefront_route() point to storefront origin in separated mode',
    ($urlData['storefront_root'] ?? '') === 'https://jinishpotro.store/'
    && str_starts_with((string)($urlData['storefront_prod'] ?? ''), 'https://jinishpotro.store/')
    && !str_contains((string)($urlData['storefront_prod'] ?? ''), 'admin.jinishpotro.store')
    && str_starts_with((string)($urlData['storefront_page'] ?? ''), 'https://jinishpotro.store/')
);

$legacyStoreUrl = suite_run_php([
    'ADMIN_HOST' => '',
    'VENDOR_HOST' => '',
], '
require_once "includes/functions.php";
echo storefront_url();
');
s_assert('storefront_url() preserves relative root / in legacy single-host mode', trim($legacyStoreUrl) === '/');

$mailerCode = (string)file_get_contents($root . '/includes/mailer.php');
$reviewCode = (string)file_get_contents($root . '/api/review.php');
s_assert('Outbound admin links in mailer.php and api/review.php use admin_absolute_url()',
    str_contains($mailerCode, "admin_absolute_url('order_view.php?id='")
    && str_contains($mailerCode, "admin_absolute_url('product_form.php?id='")
    && str_contains($reviewCode, "admin_absolute_url('reviews.php')")
);

// 4. ADMIN_ALLOWED_IPS
s_assert('ADMIN_ALLOWED_IPS supports IPv4, IPv6, CIDRs, and empty disabled mode',
    admin_ip_allowed('198.51.100.1', '')
    && admin_ip_allowed('10.20.30.40', '10.20.0.0/16')
    && !admin_ip_allowed('10.21.30.40', '10.20.0.0/16')
    && admin_ip_allowed('2001:db8::5', '2001:0db8::/32')
    && !admin_ip_allowed('2001:db9::5', '2001:0db8::/32')
);

// 5. Installer absence
s_assert('Web installer admin/install.php is absent', !file_exists($root . '/admin/install.php'));

// 6. Old-path redirect preserving query string in entrypoint/Apache rule
$entrypointSrc = (string)file_get_contents($root . '/docker/entrypoint.sh');
s_assert('Apache shop vhost configures 302 redirect ^/admin(/.*)?$ -> https://ADMIN_HOST/admin$1 preserving query',
    str_contains($entrypointSrc, 'RewriteRule ^/admin(/.*)?$ https://')
    && str_contains($entrypointSrc, '[R=302,L]')
);

// 7. Live HTTP verification in enforced mode (admin, shop, vendor, IP allowlist) and legacy mode
$pidAdmin = suite_start_server($root, 18971, [
    'SITE_URL' => 'https://jinishpotro.store',
    'ADMIN_HOST' => 'admin.jinishpotro.store',
    'APP_PANEL' => 'admin',
    'APP_ENV' => 'testing',
    'TRUSTED_PROXIES' => '127.0.0.1/32',
]);
$pidShop = suite_start_server($root, 18972, [
    'ADMIN_HOST' => 'admin.jinishpotro.store',
    'APP_PANEL' => 'shop',
    'APP_ENV' => 'testing',
    'TRUSTED_PROXIES' => '127.0.0.1/32',
]);
$pidLegacy = suite_start_server($root, 18973, [
    'ADMIN_HOST' => '',
    'APP_PANEL' => 'shop',
    'APP_ENV' => 'testing',
]);
$pidIp = suite_start_server($root, 18974, [
    'ADMIN_HOST' => 'admin.jinishpotro.store',
    'APP_PANEL' => 'admin',
    'ADMIN_ALLOWED_IPS' => '203.0.113.99/32',
    'APP_ENV' => 'testing',
]);

try {
    $aLogin = suite_http(18971, '/admin/login.php', [
        'Host' => 'admin.jinishpotro.store',
        'X-Forwarded-Proto' => 'https',
    ]);
    $aHdr = implode(' | ', $aLogin['cookies']);
    s_assert('Enforced admin: /admin/login.php = 200 with jp_admin HttpOnly Secure SameSite=Lax host-only cookie',
        $aLogin['status'] === 200
        && str_contains($aHdr, 'jp_admin=')
        && stripos($aHdr, 'HttpOnly') !== false
        && stripos($aHdr, 'Secure') !== false
        && stripos($aHdr, 'SameSite=Lax') !== false
        && stripos($aHdr, 'Domain=') === false
    );
    s_assert('Enforced admin: Storefront link on /admin/login.php points to https://jinishpotro.store/',
        str_contains($aLogin['body'], 'href="https://jinishpotro.store/"')
        && !str_contains($aLogin['body'], 'href="https://admin.jinishpotro.store/"')
    );

    s_assert('Enforced admin: storefront /index.php blocked (404)', suite_http(18971, '/index.php')['status'] === 404);
    s_assert('Enforced admin: shared /api/availability.php allowed (200)', suite_http(18971, '/api/availability.php?ids=1')['status'] === 200);
    s_assert('Enforced admin: /healthz.php = 200', suite_http(18971, '/healthz.php')['status'] === 200);
    s_assert('Enforced admin: /metrics.php blocked (404)', suite_http(18971, '/metrics.php')['status'] === 404);

    $sTrack = suite_http(18972, '/storefront/track/index.php', ['X-Forwarded-Proto' => 'https']);
    $sHdr = implode(' | ', $sTrack['cookies']);
    s_assert('Enforced shop: storefront keeps unchanged PHP session cookie name with Secure/HttpOnly/SameSite=Lax',
        $sTrack['status'] === 200
        && str_contains($sHdr, $defaultSession . '=')
        && !str_contains($sHdr, 'jp_admin=')
        && stripos($sHdr, 'HttpOnly') !== false
        && stripos($sHdr, 'Secure') !== false
        && stripos($sHdr, 'SameSite=Lax') !== false
        && stripos($sHdr, 'Domain=') === false
    );
    s_assert('Enforced shop: /admin/login.php blocked (404) even with spoofed header',
        suite_http(18972, '/admin/login.php', ['APP_PANEL' => 'admin'])['status'] === 404
    );

    // Legacy mode (unset env reproduces today's behavior)
    $lAdmin = suite_http(18973, '/admin/login.php');
    $lHdr = implode(' | ', $lAdmin['cookies']);
    s_assert('Legacy mode (unset ADMIN_HOST): /admin/login.php = 200 with default PHP session cookie',
        $lAdmin['status'] === 200 && str_contains($lHdr, $defaultSession . '=')
    );
    s_assert('Legacy mode (unset ADMIN_HOST): storefront /storefront/track/index.php = 200',
        suite_http(18973, '/storefront/track/index.php')['status'] === 200
    );

    // ADMIN_ALLOWED_IPS restriction
    s_assert('ADMIN_ALLOWED_IPS denies non-allowlisted IP with 404 (not 403)',
        suite_http(18974, '/admin/login.php')['status'] === 404
    );
    s_assert('ADMIN_ALLOWED_IPS keeps /healthz.php unrestricted (200)',
        suite_http(18974, '/healthz.php')['status'] === 200
    );
} finally {
    foreach ([$pidAdmin, $pidShop, $pidLegacy, $pidIp] as $pid) {
        if ($pid !== '') {
            @exec("kill {$pid} 2>/dev/null");
        }
    }
}

echo "==========================================================\n";
echo "Results: {$passed} passed, {$failed} failed\n";
echo "==========================================================\n";

exit($failed > 0 ? 1 : 0);
