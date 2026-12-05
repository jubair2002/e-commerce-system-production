<?php
/**
 * Unit & HTTP Tests: Panel Resolver, Guards, Session Names, Cookie Attributes,
 * IP/CIDR Allowlist, and Logout Isolation
 */

declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/config/env.php';
require_once $root . '/includes/panel.php';

$passed = 0;
$failed = 0;

function p_assert(string $label, bool $cond, string $detail = ''): void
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
echo "Panel Resolver, Guards & Session Isolation Test Suite\n";
echo "==========================================================\n";

// 1. Pure resolver unit tests
p_assert('CLI always resolves current_panel() to shop', current_panel() === 'shop');
p_assert('resolve_panel_value accepts shop, admin, vendor and defaults unknown to shop',
    resolve_panel_value('shop') === 'shop'
    && resolve_panel_value('ADMIN') === 'admin'
    && resolve_panel_value('vendor') === 'vendor'
    && resolve_panel_value('evil') === 'shop'
    && resolve_panel_value('') === 'shop'
    && resolve_panel_value(null) === 'shop'
);

// 2. Panel guard pure logic
p_assert('panel_guard_allows allows everything in legacy mode (enforced=false)',
    panel_guard_allows('shop', 'admin', false) && panel_guard_allows('vendor', 'shop', false));
p_assert('panel_guard_allows enforces panel match when enforced=true',
    panel_guard_allows('admin', 'admin', true)
    && !panel_guard_allows('shop', 'admin', true)
    && panel_guard_allows('admin', ['admin', 'shop'], true)
    && !panel_guard_allows('vendor', ['admin', 'shop'], true)
);

// 3. IPv4 & IPv6 + CIDR allowlist tests
p_assert('admin_ip_allowed allows all when empty', admin_ip_allowed('203.0.113.5', ''));
p_assert('admin_ip_allowed matches IPv4 exact and CIDR',
    admin_ip_allowed('192.168.10.25', '10.0.0.1, 192.168.10.0/24')
    && !admin_ip_allowed('192.168.11.25', '10.0.0.1, 192.168.10.0/24')
);
p_assert('admin_ip_allowed matches IPv6 exact (canonicalized) and CIDR',
    admin_ip_allowed('2001:db8::1', '2001:0db8::1')
    && admin_ip_allowed('2001:db8:abcd::42', '2001:db8:abcd::/48')
    && !admin_ip_allowed('2001:db9::1', '2001:db8::/32')
);

// Trusted proxy get_client_ip() integration
$_SERVER['REMOTE_ADDR'] = '10.0.0.5';
$_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.77, 10.0.0.5';
$_ENV['TRUSTED_PROXIES'] = '10.0.0.0/8';
putenv('TRUSTED_PROXIES=10.0.0.0/8');
p_assert('get_client_ip extracts real client IP from trusted proxy', get_client_ip() === '203.0.113.77', get_client_ip());
$_SERVER['REMOTE_ADDR'] = '198.51.100.12';
p_assert('get_client_ip ignores X-Forwarded-For from untrusted proxy', get_client_ip() === '198.51.100.12', get_client_ip());

// 4. Real HTTP checks via php -S across panels & legacy mode
$httpRequest = static function (int $port, string $path, array $headers = []): array {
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
    $setCookies = [];
    foreach (($http_response_header ?? []) as $h) {
        if (preg_match('/^HTTP\/\S+\s+(\d+)/', $h, $m)) {
            $status = (int)$m[1];
        } elseif (stripos($h, 'Set-Cookie:') === 0) {
            $setCookies[] = trim(substr($h, 11));
        }
    }
    return ['status' => $status, 'cookies' => $setCookies, 'body' => $body];
};

$startServer = static function (int $port, array $env) use ($root): string {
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
};

$defaultPhpSessName = session_name(); // PHPSESSID

// A) Enforced admin panel
$pidAdmin = $startServer(18951, [
    'ADMIN_HOST' => 'admin.jinishpotro.store',
    'APP_PANEL' => 'admin',
    'APP_ENV' => 'testing',
    'TRUSTED_PROXIES' => '127.0.0.1/32',
]);
try {
    $rLogin = $httpRequest(18951, '/admin/login.php', ['X-Forwarded-Proto' => 'https']);
    p_assert('Enforced admin panel: /admin/login.php returns 200', $rLogin['status'] === 200, "status={$rLogin['status']}");

    $cookieHeader = implode(' | ', $rLogin['cookies']);
    p_assert('Enforced admin panel: session cookie is jp_admin, HttpOnly, Secure (when https), SameSite=Lax, no Domain',
        str_contains($cookieHeader, 'jp_admin=')
        && stripos($cookieHeader, 'HttpOnly') !== false
        && stripos($cookieHeader, 'Secure') !== false
        && stripos($cookieHeader, 'SameSite=Lax') !== false
        && stripos($cookieHeader, 'Domain=') === false,
        $cookieHeader
    );

    $rShopOnAdmin = $httpRequest(18951, '/index.php');
    p_assert('Enforced admin panel: storefront index.php returns 404', $rShopOnAdmin['status'] === 404, "status={$rShopOnAdmin['status']}");

    $rAvail = $httpRequest(18951, '/api/availability.php?ids=1');
    p_assert('Enforced admin panel: shared endpoint api/availability.php is allowed (200)', $rAvail['status'] === 200, "status={$rAvail['status']}");

    $rHealth = $httpRequest(18951, '/healthz.php');
    p_assert('Enforced admin panel: healthz.php returns 200', $rHealth['status'] === 200);

    $rMetrics = $httpRequest(18951, '/metrics.php');
    p_assert('Enforced admin panel: metrics.php returns 404', $rMetrics['status'] === 404, "status={$rMetrics['status']}");
} finally {
    if ($pidAdmin !== '') @exec("kill {$pidAdmin} 2>/dev/null");
}

// B) Enforced shop panel (including header spoofing test + unchanged cookie name)
$pidShop = $startServer(18952, [
    'ADMIN_HOST' => 'admin.jinishpotro.store',
    'APP_PANEL' => 'shop',
    'APP_ENV' => 'testing',
    'TRUSTED_PROXIES' => '127.0.0.1/32',
]);
try {
    $rAdminOnShop = $httpRequest(18952, '/admin/login.php', ['APP_PANEL' => 'admin', 'X-Panel' => 'admin']);
    p_assert('Enforced shop panel: /admin/login.php returns 404 even with spoofed headers', $rAdminOnShop['status'] === 404, "status={$rAdminOnShop['status']}");

    $rShop = $httpRequest(18952, '/storefront/track/index.php', ['X-Forwarded-Proto' => 'https']);
    $shopCookie = implode(' | ', $rShop['cookies']);
    p_assert('Enforced shop panel: storefront returns 200 and keeps default PHP session cookie name',
        $rShop['status'] === 200
        && str_contains($shopCookie, $defaultPhpSessName . '=')
        && !str_contains($shopCookie, 'jp_admin='),
        "status={$rShop['status']} cookies={$shopCookie}"
    );

    $rAvailShop = $httpRequest(18952, '/api/availability.php?ids=1');
    p_assert('Enforced shop panel: api/availability.php returns 200', $rAvailShop['status'] === 200, "status={$rAvailShop['status']}");
} finally {
    if ($pidShop !== '') @exec("kill {$pidShop} 2>/dev/null");
}

// C) Enforced vendor panel (session name jp_vendor + shared allowlist + blocks shop/admin)
$pidVendor = $startServer(18953, [
    'ADMIN_HOST' => 'admin.jinishpotro.store',
    'APP_PANEL' => 'vendor',
    'APP_ENV' => 'testing',
]);
try {
    $rAdminOnVendor = $httpRequest(18953, '/admin/login.php');
    p_assert('Enforced vendor panel: /admin/login.php returns 404', $rAdminOnVendor['status'] === 404);
    $rAvailOnVendor = $httpRequest(18953, '/api/availability.php?ids=1');
    p_assert('Enforced vendor panel: /api/availability.php returns 404', $rAvailOnVendor['status'] === 404);
    $rHealthOnVendor = $httpRequest(18953, '/healthz.php');
    p_assert('Enforced vendor panel: /healthz.php returns 200', $rHealthOnVendor['status'] === 200);
} finally {
    if ($pidVendor !== '') @exec("kill {$pidVendor} 2>/dev/null");
}

// D) ADMIN_ALLOWED_IPS restriction (404, never 403; /healthz unrestricted)
$pidIp = $startServer(18954, [
    'ADMIN_HOST' => 'admin.jinishpotro.store',
    'APP_PANEL' => 'admin',
    'ADMIN_ALLOWED_IPS' => '198.51.100.10/32',
    'APP_ENV' => 'testing',
]);
try {
    $rBlocked = $httpRequest(18954, '/admin/login.php');
    p_assert('ADMIN_ALLOWED_IPS blocks disallowed IP with 404 (never 403)', $rBlocked['status'] === 404, "status={$rBlocked['status']}");
    $rHealthIp = $httpRequest(18954, '/healthz.php');
    p_assert('ADMIN_ALLOWED_IPS never restricts /healthz.php (200)', $rHealthIp['status'] === 200);
} finally {
    if ($pidIp !== '') @exec("kill {$pidIp} 2>/dev/null");
}

// E) Legacy mode (ADMIN_HOST empty): admin reachable on shop panel, default session name
$pidLegacy = $startServer(18955, [
    'ADMIN_HOST' => '',
    'APP_PANEL' => 'shop',
    'APP_ENV' => 'testing',
]);
try {
    $rLegAdmin = $httpRequest(18955, '/admin/login.php');
    $legCookie = implode(' | ', $rLegAdmin['cookies']);
    p_assert('Legacy mode: /admin/login.php reachable (200) with default PHP session cookie',
        $rLegAdmin['status'] === 200 && str_contains($legCookie, $defaultPhpSessName . '='),
        "status={$rLegAdmin['status']} cookies={$legCookie}"
    );
    $rLegShop = $httpRequest(18955, '/storefront/track/index.php');
    p_assert('Legacy mode: storefront reachable (200)', $rLegShop['status'] === 200);
} finally {
    if ($pidLegacy !== '') @exec("kill {$pidLegacy} 2>/dev/null");
}

// F) Admin logout isolation check (does not clear customer_remember or PHPSESSID)
$pidLogout = $startServer(18956, [
    'ADMIN_HOST' => 'admin.jinishpotro.store',
    'APP_PANEL' => 'admin',
    'APP_ENV' => 'testing',
]);
try {
    $rLogout = $httpRequest(18956, '/admin/logout.php', [
        'Cookie' => "{$defaultPhpSessName}=shop123; customer_remember=custtok123; jp_admin=adm123",
    ]);
    $logoutCookies = implode(' | ', $rLogout['cookies']);
    p_assert('Admin logout clears only jp_admin and never touches PHPSESSID or customer_remember',
        $rLogout['status'] === 302
        && str_contains($logoutCookies, 'jp_admin=')
        && !str_contains($logoutCookies, $defaultPhpSessName . '=')
        && !str_contains($logoutCookies, 'customer_remember='),
        "status={$rLogout['status']} cookies={$logoutCookies}"
    );
} finally {
    if ($pidLogout !== '') @exec("kill {$pidLogout} 2>/dev/null");
}

// G) Vendor session name check via panel_session_name
$vendorSessOut = shell_exec('php -r ' . escapeshellarg(
    'require_once "config/env.php"; $_ENV["ADMIN_HOST"]="admin.jinishpotro.store"; $_ENV["VENDOR_HOST"]="vendor.jinishpotro.store"; $_ENV["APP_PANEL"]="vendor"; require_once "includes/panel.php"; echo panel_session_name("vendor") . "|" . (panel_session_name("shop") ?? "DEFAULT");'
));
p_assert('panel_session_name returns jp_vendor for vendor and null (default) for shop',
    trim((string)$vendorSessOut) === 'jp_vendor|DEFAULT',
    'got=' . trim((string)$vendorSessOut)
);

echo "==========================================================\n";
echo "Results: {$passed} passed, {$failed} failed\n";
echo "==========================================================\n";

exit($failed > 0 ? 1 : 0);
