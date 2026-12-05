<?php
/**
 * Unit Tests: Panel URL Bases, Env Wiring & Mailer Destination Host
 */

declare(strict_types=1);

$root = dirname(__DIR__);

$passed = 0;
$failed = 0;

function url_assert(string $label, bool $cond, string $detail = ''): void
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

function run_php_with_env(array $envVars, string $code): array
{
    $preamble = "require_once 'config/env.php';\n";
    foreach ($envVars as $k => $v) {
        $preamble .= '$_ENV[' . var_export($k, true) . '] = ' . var_export($v, true) . ";\n";
        $preamble .= '$_SERVER[' . var_export($k, true) . '] = ' . var_export($v, true) . ";\n";
        $preamble .= 'putenv(' . var_export($k . '=' . $v, true) . ");\n";
    }
    $cmd = 'php -r ' . escapeshellarg($preamble . $code);
    $out = [];
    $rc = 0;
    exec($cmd, $out, $rc);
    return ['rc' => $rc, 'out' => implode("\n", $out)];
}

echo "==========================================================\n";
echo "Panel URLs & Env Wiring Test Suite\n";
echo "==========================================================\n";

// 1. Legacy mode (new env vars empty)
$legacy = run_php_with_env([
    'SITE_URL' => 'https://jinishpotro.store',
    'ADMIN_HOST' => '',
    'ADMIN_URL' => '',
    'VENDOR_HOST' => '',
    'VENDOR_URL' => '',
], '
require "includes/functions.php";
require "includes/mailer.php";
echo json_encode([
    "site_url" => SITE_URL,
    "admin_url_const" => ADMIN_URL,
    "admin_host" => ADMIN_HOST,
    "vendor_host" => VENDOR_HOST,
    "admin_rel" => admin_url("orders.php"),
    "admin_abs" => admin_absolute_url("order_view.php?id=5"),
    "vendor_abs" => panel_absolute_url("vendor", "dashboard.php"),
    "shop_abs" => panel_absolute_url("shop", "track"),
    "mail_abs" => mail_absolute_url("track"),
]);
');
$dLegacy = json_decode($legacy['out'], true);
url_assert('Legacy mode: SITE_URL stays storefront', ($dLegacy['site_url'] ?? '') === 'https://jinishpotro.store/');
url_assert('Legacy mode: ADMIN_URL defaults to BASE_URL . "admin/"', ($dLegacy['admin_url_const'] ?? '') === '/admin/');
url_assert('Legacy mode: admin_url() matches previous relative behavior', ($dLegacy['admin_rel'] ?? '') === '/admin/orders.php');
url_assert('Legacy mode: admin_absolute_url falls back to SITE_URL + /admin/', ($dLegacy['admin_abs'] ?? '') === 'https://jinishpotro.store/admin/order_view.php?id=5');
url_assert('Legacy mode: panel_absolute_url("vendor") falls back to SITE_URL + /seller/', ($dLegacy['vendor_abs'] ?? '') === 'https://jinishpotro.store/seller/dashboard.php');
url_assert('Legacy mode: mail_absolute_url stays on SITE_URL', ($dLegacy['mail_abs'] ?? '') === 'https://jinishpotro.store/track');

// 2. Configured admin & vendor origins
$configured = run_php_with_env([
    'SITE_URL' => 'https://jinishpotro.store',
    'ADMIN_HOST' => 'admin.jinishpotro.store',
    'ADMIN_URL' => 'https://admin.jinishpotro.store/admin',
    'VENDOR_HOST' => 'vendor.jinishpotro.store',
    'VENDOR_URL' => 'https://vendor.jinishpotro.store/seller',
], '
require "includes/functions.php";
require "includes/mailer.php";
echo json_encode([
    "site_url" => SITE_URL,
    "admin_url" => admin_url("orders.php"),
    "admin_abs" => admin_absolute_url("order_view.php?id=12"),
    "admin_abs_prefixed" => admin_absolute_url("admin/product_form.php?id=7"),
    "vendor_abs" => panel_absolute_url("vendor", "orders.php"),
    "shop_abs" => panel_absolute_url("shop", "checkout"),
    "mail_abs" => mail_absolute_url("track?o=1"),
]);
');
$dCfg = json_decode($configured['out'], true);
url_assert('Configured mode: SITE_URL remains storefront-only', ($dCfg['site_url'] ?? '') === 'https://jinishpotro.store/');
url_assert('Configured mode: admin_url() uses ADMIN_URL', ($dCfg['admin_url'] ?? '') === 'https://admin.jinishpotro.store/admin/orders.php');
url_assert('Configured mode: admin_absolute_url() targets admin host', ($dCfg['admin_abs'] ?? '') === 'https://admin.jinishpotro.store/admin/order_view.php?id=12');
url_assert('Configured mode: admin_absolute_url() avoids double admin/ prefix', ($dCfg['admin_abs_prefixed'] ?? '') === 'https://admin.jinishpotro.store/admin/product_form.php?id=7');
url_assert('Configured mode: panel_absolute_url("vendor") targets vendor host', ($dCfg['vendor_abs'] ?? '') === 'https://vendor.jinishpotro.store/seller/orders.php');
url_assert('Configured mode: panel_absolute_url("shop") targets shop host', ($dCfg['shop_abs'] ?? '') === 'https://jinishpotro.store/checkout');
url_assert('Configured mode: customer mail_absolute_url stays on SITE_URL', ($dCfg['mail_abs'] ?? '') === 'https://jinishpotro.store/track?o=1');

// 3. Host set without ADMIN_URL
$hostOnly = run_php_with_env([
    'SITE_URL' => 'https://jinishpotro.store',
    'ADMIN_HOST' => 'admin.jinishpotro.store',
    'ADMIN_URL' => '',
], '
require "includes/functions.php";
echo admin_absolute_url("product_form.php?id=9");
');
url_assert('Host-only mode: admin_absolute_url builds https://ADMIN_HOST/admin/...', $hostOnly['out'] === 'https://admin.jinishpotro.store/admin/product_form.php?id=9', $hostOnly['out']);

// 4. Mailer & review API use admin_absolute_url()
$mailerSrc = (string)file_get_contents($root . '/includes/mailer.php');
url_assert('includes/mailer.php uses admin_absolute_url() for order & low-stock links',
    str_contains($mailerSrc, "admin_absolute_url('order_view.php?id='")
    && str_contains($mailerSrc, "admin_absolute_url('product_form.php?id='"));

$reviewSrc = (string)file_get_contents($root . '/api/review.php');
url_assert('api/review.php uses admin_absolute_url() for moderation link',
    str_contains($reviewSrc, "admin_absolute_url('reviews.php')"));

// 5. docker-compose.yml, .env.example, docker/entrypoint.sh checks
$compose = (string)file_get_contents($root . '/docker-compose.yml');
$expectedKeys = [
    'ADMIN_HOST: ${ADMIN_HOST:-}',
    'ADMIN_URL: ${ADMIN_URL:-}',
    'ADMIN_REDIRECT_ENABLED: ${ADMIN_REDIRECT_ENABLED:-true}',
    'ADMIN_ALLOWED_IPS: ${ADMIN_ALLOWED_IPS:-}',
    'VENDOR_HOST: ${VENDOR_HOST:-}',
    'VENDOR_URL: ${VENDOR_URL:-}',
    'SESSION_NAME_ADMIN: ${SESSION_NAME_ADMIN:-}',
    'SESSION_NAME_VENDOR: ${SESSION_NAME_VENDOR:-}',
    'SESSION_NAME_SHOP: ${SESSION_NAME_SHOP:-}',
];
$allCompose = true;
foreach ($expectedKeys as $line) {
    if (!str_contains($compose, $line)) {
        $allCompose = false;
        url_assert("docker-compose.yml missing {$line}", false);
    }
}
if ($allCompose) {
    url_assert('docker-compose.yml shared env anchor has all 9 panel/session keys with safe defaults', true);
}

$envExample = (string)file_get_contents($root . '/.env.example');
$allDocumented = true;
foreach (['ADMIN_HOST=', 'ADMIN_URL=', 'ADMIN_REDIRECT_ENABLED=', 'ADMIN_ALLOWED_IPS=', 'VENDOR_HOST=', 'VENDOR_URL=', 'SESSION_NAME_ADMIN=', 'SESSION_NAME_VENDOR=', 'SESSION_NAME_SHOP='] as $k) {
    if (!str_contains($envExample, $k)) {
        $allDocumented = false;
        url_assert(".env.example missing {$k}", false);
    }
}
if ($allDocumented) {
    url_assert('.env.example documents all 9 panel/session keys', true);
}

$entrypoint = (string)file_get_contents($root . '/docker/entrypoint.sh');
url_assert('docker/entrypoint.sh exports ADMIN_ and VENDOR_ prefixes idempotently',
    str_contains($entrypoint, '"ADMIN_"') && str_contains($entrypoint, '"VENDOR_"') && !str_contains($entrypoint, 'FILE_APPEND'));

echo "==========================================================\n";
echo "Results: {$passed} passed, {$failed} failed\n";
echo "==========================================================\n";

exit($failed > 0 ? 1 : 0);
