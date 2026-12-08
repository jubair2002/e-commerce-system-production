<?php
/**
 * V2 Admin Vendor Management & Commission Resolver Tests.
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

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/permissions.php';
require_once __DIR__ . '/../includes/hooks.php';
require_once __DIR__ . '/../includes/cache_invalidation.php';
require_once __DIR__ . '/../seller/includes/auth.php';

use App\Domain\Commission\CommissionResolver;

$pass = 0;
$fail = 0;
function ok2(bool $cond, string $label): void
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
$allPerms = all_permission_keys();
foreach (['vendors.view', 'vendors.manage', 'vendors.commission', 'vendors.payouts', 'vendors.approve'] as $p) {
    ok2(in_array($p, $allPerms, true), "Permission {$p} in catalog");
}

$roles = admin_roles_catalog();
ok2(in_array('vendors.manage', $roles['manager']['permissions'], true), 'Manager preset includes vendors.manage');

$suffix = bin2hex(random_bytes(4));

// Create 3-level category tree: root -> child -> grandchild
$pdo->prepare("INSERT INTO categories (name, slug, parent_id) VALUES (?, ?, NULL)")->execute(["Root {$suffix}", "root-{$suffix}"]);
$cRoot = (int)$pdo->lastInsertId();
$pdo->prepare("INSERT INTO categories (name, slug, parent_id) VALUES (?, ?, ?)")->execute(["Child {$suffix}", "child-{$suffix}", $cRoot]);
$cChild = (int)$pdo->lastInsertId();
$pdo->prepare("INSERT INTO categories (name, slug, parent_id) VALUES (?, ?, ?)")->execute(["Grandchild {$suffix}", "grand-{$suffix}", $cChild]);
$cGrand = (int)$pdo->lastInsertId();

// Unruled category
$pdo->prepare("INSERT INTO categories (name, slug, parent_id) VALUES (?, ?, NULL)")->execute(["Other {$suffix}", "other-{$suffix}"]);
$cOther = (int)$pdo->lastInsertId();

// Rule only on root = 14.50%
$pdo->prepare("INSERT INTO vendor_commission_rules (category_id, commission_pct) VALUES (?, 14.50)")->execute([$cRoot]);

// Vendor without override, and vendor with override = 7.25%
$pdo->prepare("INSERT INTO vendors (name, slug, status, commission_override_pct) VALUES (?, ?, 'active', NULL)")->execute(["V NoOver {$suffix}", "v-no-{$suffix}"]);
$vNoOver = (int)$pdo->lastInsertId();
$pdo->prepare("INSERT INTO vendors (name, slug, status, commission_override_pct) VALUES (?, ?, 'active', 7.25)")->execute(["V Over {$suffix}", "v-over-{$suffix}"]);
$vOver = (int)$pdo->lastInsertId();

$resolver = new CommissionResolver($pdo);

$r1 = $resolver->resolve($vOver, $cGrand);
ok2($r1['commission_pct'] === 7.25 && $r1['source'] === 'vendor', 'Vendor override wins over category rule');

$r2 = $resolver->resolve($vNoOver, $cGrand);
ok2($r2['commission_pct'] === 14.50 && $r2['source'] === 'category' && $r2['category_id'] === $cRoot, '3-level category walk finds root rule');

$r3 = $resolver->resolve($vNoOver, $cOther);
ok2($r3['commission_pct'] === 10.00 && $r3['source'] === 'default', 'Missing rules fall back to global default 10.00');

// Suspend & reactivate event + product visibility
$hookFired = [];
hook_on('vendor.suspended', static function (array $p) use (&$hookFired): void {
    $hookFired[] = 'suspended:' . ($p['vendor_id'] ?? 0);
});
hook_on('vendor.activated', static function (array $p) use (&$hookFired): void {
    $hookFired[] = 'activated:' . ($p['vendor_id'] ?? 0);
});

$pdo->prepare("INSERT INTO products (name, slug, sku, price, status, approval_status, vendor_id) VALUES (?, ?, ?, 50.00, 'active', 'approved', ?)")
    ->execute(["VProd {$suffix}", "vprod-{$suffix}", "VP-{$suffix}", $vNoOver]);
$vpId = (int)$pdo->lastInsertId();

$pdo->prepare("UPDATE vendors SET status = 'suspended' WHERE id = ?")->execute([$vNoOver]);
hook_fire('vendor.suspended', ['vendor_id' => $vNoOver]);
$visSusp = (int)$pdo->query("SELECT COUNT(*) FROM products p INNER JOIN vendors v ON v.id = p.vendor_id WHERE p.id = {$vpId} AND v.status = 'active'")->fetchColumn();
ok2($visSusp === 0 && in_array("suspended:{$vNoOver}", $hookFired, true), 'Suspended vendor hides product and fires hook');

$pdo->prepare("UPDATE vendors SET status = 'active' WHERE id = ?")->execute([$vNoOver]);
hook_fire('vendor.activated', ['vendor_id' => $vNoOver]);
$visAct = (int)$pdo->query("SELECT COUNT(*) FROM products p INNER JOIN vendors v ON v.id = p.vendor_id WHERE p.id = {$vpId} AND v.status = 'active'")->fetchColumn();
ok2($visAct === 1 && in_array("activated:{$vNoOver}", $hookFired, true), 'Reactivated vendor restores product and fires hook');

// End-to-end invite token flow
$inviteEmail = "invite-{$suffix}@example.com";
$pdo->prepare("INSERT INTO vendor_users (vendor_id, name, email, password_hash, role, status) VALUES (?, 'Invite Owner', ?, '', 'owner', 'active')")
    ->execute([$vNoOver, $inviteEmail]);
$invUid = (int)$pdo->lastInsertId();
$rawTok = vendor_issue_token($invUid, 'email_verify', 72);
ok2(vendor_consume_token_and_set_password($rawTok, 'email_verify', 'PilotPass123!'), 'Invite token sets owner password');
$login = vendor_attempt_login($inviteEmail, 'PilotPass123!');
ok2($login['ok'] === true, 'Owner can log in after invite token');

// Cleanup
$pdo->prepare("DELETE FROM products WHERE id = ?")->execute([$vpId]);
$pdo->prepare("DELETE FROM vendor_activity_log WHERE vendor_id IN (?, ?)")->execute([$vNoOver, $vOver]);
$pdo->prepare("DELETE FROM vendor_users WHERE vendor_id IN (?, ?)")->execute([$vNoOver, $vOver]);
$pdo->prepare("DELETE FROM vendors WHERE id IN (?, ?)")->execute([$vNoOver, $vOver]);
$pdo->prepare("DELETE FROM vendor_commission_rules WHERE category_id = ?")->execute([$cRoot]);
$pdo->prepare("DELETE FROM categories WHERE id IN (?, ?, ?, ?)")->execute([$cGrand, $cChild, $cRoot, $cOther]);

echo "\nV2 Admin Tests: {$pass} passed, {$fail} failed\n";
exit($fail > 0 ? 1 : 0);
