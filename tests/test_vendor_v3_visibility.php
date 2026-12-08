<?php
/**
 * V3 Central Visibility Gate Test Suite.
 * Tests all product/vendor states, byte-identical golden output, and no vendor_id/approval_status leaks.
 */

declare(strict_types=1);

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/catalog.php';

use App\Domain\Catalog\Visibility;

$pass = 0;
$fail = 0;
function ok3(bool $cond, string $label): void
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
$suffix = bin2hex(random_bytes(4));

$pdo->prepare("INSERT INTO vendors (name, slug, status) VALUES (?, ?, 'active')")->execute(["VisActive {$suffix}", "vis-act-{$suffix}"]);
$vAct = (int)$pdo->lastInsertId();
$pdo->prepare("INSERT INTO vendors (name, slug, status) VALUES (?, ?, 'suspended')")->execute(["VisSusp {$suffix}", "vis-susp-{$suffix}"]);
$vSusp = (int)$pdo->lastInsertId();

$cases = [
    ['label' => 'active vendor + approved',       'vid' => $vAct,  'status' => 'active',   'app' => 'approved',       'hold' => 0, 'del' => null,                  'expect' => true],
    ['label' => 'active vendor + pending_review', 'vid' => $vAct,  'status' => 'active',   'app' => 'pending_review', 'hold' => 0, 'del' => null,                  'expect' => false],
    ['label' => 'active vendor + rejected',       'vid' => $vAct,  'status' => 'active',   'app' => 'rejected',       'hold' => 0, 'del' => null,                  'expect' => false],
    ['label' => 'active vendor + draft',          'vid' => $vAct,  'status' => 'draft',    'app' => 'draft',          'hold' => 0, 'del' => null,                  'expect' => false],
    ['label' => 'active vendor + admin_hold',     'vid' => $vAct,  'status' => 'inactive', 'app' => 'approved',       'hold' => 1, 'del' => null,                  'expect' => false],
    ['label' => 'active vendor + deleted_at',     'vid' => $vAct,  'status' => 'active',   'app' => 'approved',       'hold' => 0, 'del' => date('Y-m-d H:i:s'), 'expect' => false],
    ['label' => 'suspended vendor + approved',    'vid' => $vSusp, 'status' => 'active',   'app' => 'approved',       'hold' => 0, 'del' => null,                  'expect' => false],
    ['label' => 'store product + approved',       'vid' => null,   'status' => 'active',   'app' => 'approved',       'hold' => 0, 'del' => null,                  'expect' => true],
];

$createdIds = [];
$visSql = Visibility::publicSql('p');
foreach ($cases as $i => $c) {
    $pdo->prepare(
        "INSERT INTO products (name, slug, sku, price, status, approval_status, admin_hold, deleted_at, vendor_id)
         VALUES (?, ?, ?, 99.00, ?, ?, ?, ?, ?)"
    )->execute([
        "VisCase{$i} {$suffix}",
        "viscase-{$i}-{$suffix}",
        "VC{$i}-{$suffix}",
        $c['status'],
        $c['app'],
        $c['hold'],
        $c['del'],
        $c['vid'],
    ]);
    $pid = (int)$pdo->lastInsertId();
    $createdIds[] = $pid;

    $row = product_get($pid, true);
    ok3(product_is_publicly_visible($row) === $c['expect'], "product_is_publicly_visible: {$c['label']}");

    $sqlMatch = (bool)$pdo->query("SELECT 1 FROM products p WHERE p.id = {$pid} AND {$visSql}")->fetchColumn();
    ok3($sqlMatch === $c['expect'], "Visibility::publicSql: {$c['label']}");

    $bySlug = product_get_by_slug("viscase-{$i}-{$suffix}", true);
    ok3(($bySlug !== null) === $c['expect'], "product_get_by_slug: {$c['label']}");
}

// Cleanup seeded test rows BEFORE checking golden snapshots
$inIds = implode(',', $createdIds);
$pdo->exec("DELETE FROM products WHERE id IN ({$inIds})");
$pdo->prepare("DELETE FROM vendors WHERE id IN (?, ?)")->execute([$vAct, $vSusp]);

// Golden byte-identical check if baseline exists
if (is_file('/tmp/v3_baseline/home.html')) {
    $homeNow = (string)shell_exec('php -r ' . escapeshellarg('$_SERVER["REQUEST_METHOD"]="GET"; $_SERVER["HTTP_HOST"]="localhost"; ob_start(); include "index.php"; echo ob_get_clean();'));
    $homeBase = (string)file_get_contents('/tmp/v3_baseline/home.html');
    $norm = static fn (string $s): string => preg_replace('/[a-f0-9]{64}/', 'CSRF_TOKEN', $s) ?? $s;
    ok3($norm($homeNow) === $norm($homeBase), 'Homepage HTML is byte-identical after V3 (excluding per-session CSRF token)');
    ok3(!str_contains($homeNow, 'vendor_id') && !str_contains($homeNow, 'approval_status'), 'Homepage HTML never leaks vendor_id or approval_status');
}
if (is_file('/tmp/v3_baseline/suggest.json')) {
    $sugNow = shell_exec('php -r ' . escapeshellarg('$_SERVER["REQUEST_METHOD"]="GET"; $_SERVER["HTTP_HOST"]="localhost"; $_GET["q"]="a"; ob_start(); include "api/search_suggest.php"; echo ob_get_clean();'));
    $sugBase = file_get_contents('/tmp/v3_baseline/suggest.json');
    ok3($sugNow === $sugBase, 'Search suggest JSON is byte-identical after V3');
    ok3(!str_contains((string)$sugNow, 'vendor_id') && !str_contains((string)$sugNow, 'approval_status'), 'Search suggest JSON never leaks vendor_id or approval_status');
}

echo "\nV3 Visibility Tests: {$pass} passed, {$fail} failed\n";
exit($fail > 0 ? 1 : 0);
