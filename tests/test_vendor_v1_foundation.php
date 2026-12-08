<?php
/**
 * V1 Foundation Test Suite: schema, ScopedQuery, I18n, tokens, auth, suspension, panel guard.
 */

declare(strict_types=1);

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}

ob_start();
putenv('APP_PANEL=vendor');
$_ENV['APP_PANEL'] = 'vendor';
putenv('VENDOR_PORTAL_ENABLED=true');
$_ENV['VENDOR_PORTAL_ENABLED'] = 'true';
putenv('ADMIN_HOST=admin.jinishpotro.store');
$_ENV['ADMIN_HOST'] = 'admin.jinishpotro.store';
putenv('VENDOR_HOST=vendor.jinishpotro.store');
$_ENV['VENDOR_HOST'] = 'vendor.jinishpotro.store';

require_once __DIR__ . '/../seller/includes/auth.php';

use App\Seller\ActivityLogger;
use App\Seller\I18n;
use App\Seller\ScopedQuery;

$pass = 0;
$fail = 0;
function ok(bool $cond, string $label): void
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

$pdo = db();

// 1. Verify tables & seeded settings & templates
$tables = [
    'vendors', 'vendor_users', 'vendor_user_tokens', 'vendor_commission_rules',
    'vendor_orders', 'vendor_order_items', 'vendor_payouts', 'vendor_ledger',
    'vendor_product_changes', 'vendor_activity_log',
];
foreach ($tables as $tbl) {
    $exists = (bool)$pdo->query("SHOW TABLES LIKE '{$tbl}'")->fetchColumn();
    ok($exists, "Table {$tbl} exists");
}

$expectedSettings = [
    'marketplace_enabled'              => '0',
    'vendor_hold_days'                 => '7',
    'vendor_min_payout'                => '500',
    'vendor_coupon_funding'            => 'platform',
    'vendor_default_commission_pct'    => '10.00',
    'vendor_pack_sla_hours'            => '24',
    'vendor_block_ship_until_received' => '0',
];
foreach ($expectedSettings as $k => $v) {
    ok((string)setting($k, '__MISSING__') === $v, "Setting {$k} seeded = {$v}");
}

$tplCount = (int)$pdo->query("SELECT COUNT(*) FROM email_templates WHERE audience = 'vendor'")->fetchColumn();
ok($tplCount >= 7, "At least 7 vendor email templates seeded ({$tplCount})");

// 2. Panel session isolation
ok(panel_session_name('vendor') === 'jp_vendor', 'Vendor session cookie is jp_vendor');
ok(panel_session_name('admin') === 'jp_admin', 'Admin session cookie is jp_admin');
ok(panel_session_name('shop') !== 'jp_vendor' && panel_session_name('shop') !== 'jp_admin', 'Shop session cookie is distinct from vendor and admin');

// 3. I18n
ok(I18n::get('app.brand') === 'Seller Portal', 'I18n loads en.php');
ok(t('nav.dashboard') === 'Dashboard', 't() helper works');

// 4. Auth, tokens, ScopedQuery, suspension inside a test transaction / cleanup
$suffix = bin2hex(random_bytes(4));
$pdo->prepare("INSERT INTO vendors (name, slug, status) VALUES (?, ?, 'active')")
    ->execute(["Test Vendor A {$suffix}", "test-vendor-a-{$suffix}"]);
$vidA = (int)$pdo->lastInsertId();

$pdo->prepare("INSERT INTO vendors (name, slug, status) VALUES (?, ?, 'suspended')")
    ->execute(["Test Vendor B {$suffix}", "test-vendor-b-{$suffix}"]);
$vidB = (int)$pdo->lastInsertId();

$emailA = "owner-a-{$suffix}@example.com";
$emailB = "owner-b-{$suffix}@example.com";
$pdo->prepare("INSERT INTO vendor_users (vendor_id, name, email, password_hash, role, status) VALUES (?, 'Owner A', ?, '', 'owner', 'active')")
    ->execute([$vidA, $emailA]);
$uidA = (int)$pdo->lastInsertId();

$pdo->prepare("INSERT INTO vendor_users (vendor_id, name, email, password_hash, role, status) VALUES (?, 'Owner B', ?, ?, 'owner', 'active')")
    ->execute([$vidB, $emailB, password_hash('Secret1234', PASSWORD_DEFAULT)]);
$uidB = (int)$pdo->lastInsertId();

// Token issue, peek, consume, replay
$rawTok = vendor_issue_token($uidA, 'email_verify', 72);
ok(strlen($rawTok) === 64, 'Issued 64-char hex token');
ok(vendor_peek_token($rawTok, 'email_verify') !== null, 'Peek valid token succeeds');
ok(vendor_peek_token($rawTok, 'password_reset') === null, 'Peek wrong token type fails');
ok(vendor_consume_token_and_set_password($rawTok, 'email_verify', 'ValidPass123!'), 'Consume token and set password succeeds');
ok(vendor_consume_token_and_set_password($rawTok, 'email_verify', 'AnotherPass123!') === false, 'Replaying consumed token fails');

// Expired token rejected
$expTok = vendor_issue_token($uidA, 'password_reset', 1);
$pdo->prepare("UPDATE vendor_user_tokens SET expires_at = DATE_SUB(NOW(), INTERVAL 1 MINUTE) WHERE token_hash = ?")
    ->execute([hash('sha256', $expTok)]);
ok(vendor_peek_token($expTok, 'password_reset') === null, 'Expired token rejected on peek');
ok(vendor_consume_token_and_set_password($expTok, 'password_reset', 'ValidPass999!') === false, 'Expired token rejected on consume');

// Login checks
$loginOk = vendor_attempt_login($emailA, 'ValidPass123!');
ok($loginOk['ok'] === true, 'Active vendor owner login succeeds');
ok((int)($_SESSION['vendor_user']['vendor_id'] ?? 0) === $vidA, 'Session holds vendor_id A');
ok(empty($_SESSION['user']) && empty($_SESSION['customer']), 'Admin and customer sessions remain empty');

$loginSusp = vendor_attempt_login($emailB, 'Secret1234');
ok($loginSusp['ok'] === false, 'Suspended vendor login blocked');

// ScopedQuery isolation
$pdo->prepare("INSERT INTO products (name, slug, sku, price, status, approval_status, vendor_id) VALUES (?, ?, ?, 100.00, 'active', 'approved', ?)")
    ->execute(["Prod A {$suffix}", "prod-a-{$suffix}", "SKU-A-{$suffix}", $vidA]);
$prodA = (int)$pdo->lastInsertId();
$pdo->prepare("INSERT INTO products (name, slug, sku, price, status, approval_status, vendor_id) VALUES (?, ?, ?, 100.00, 'active', 'approved', ?)")
    ->execute(["Prod B {$suffix}", "prod-b-{$suffix}", "SKU-B-{$suffix}", $vidB]);
$prodB = (int)$pdo->lastInsertId();

$scopeA = new ScopedQuery($pdo, $vidA);
ok($scopeA->ownProduct($prodA) !== null, 'ScopedQuery A reads own product A');
ok($scopeA->ownProduct($prodB) === null, 'ScopedQuery A cannot read product B');
$threw = false;
try {
    $scopeA->assertOwnership($scopeA->ownProduct($prodB), 'Product');
} catch (RuntimeException $e) {
    $threw = ($e->getCode() === 404);
}
ok($threw, 'ScopedQuery::assertOwnership throws 404 on cross-vendor product');

// ActivityLogger
ActivityLogger::log($pdo, $vidA, $uidA, 'test_action', 'Foundation test', '127.0.0.1');
$logCnt = (int)$pdo->query("SELECT COUNT(*) FROM vendor_activity_log WHERE vendor_id = {$vidA}")->fetchColumn();
ok($logCnt >= 1, 'ActivityLogger writes vendor_activity_log');

// Panel guard / resolver check
ok(resolve_panel_value('vendor') === 'vendor', 'Panel resolver resolves vendor');
ok(resolve_panel_value('shop') !== 'vendor', 'Panel resolver distinguishes shop from vendor');

// Subprocess VENDOR_PORTAL_ENABLED=false -> 404
$cmd2 = 'APP_PANEL=vendor VENDOR_PORTAL_ENABLED=false php -r ' . escapeshellarg('require "seller/index.php";') . ' 2>&1';
$out2 = shell_exec($cmd2);
ok(str_contains((string)$out2, '404 Not Found'), 'Returns 404 when VENDOR_PORTAL_ENABLED=false');

// Cleanup test rows
$pdo->prepare("DELETE FROM products WHERE id IN (?, ?)")->execute([$prodA, $prodB]);
$pdo->prepare("DELETE FROM vendor_activity_log WHERE vendor_id IN (?, ?)")->execute([$vidA, $vidB]);
$pdo->prepare("DELETE FROM vendor_users WHERE vendor_id IN (?, ?)")->execute([$vidA, $vidB]);
$pdo->prepare("DELETE FROM vendors WHERE id IN (?, ?)")->execute([$vidA, $vidB]);

echo "\nV1 Foundation Tests: {$pass} passed, {$fail} failed\n";
exit($fail > 0 ? 1 : 0);
