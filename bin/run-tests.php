<?php
/**
 * Unified Test & Lint Runner (P3.8).
 * Usage:
 *   php bin/run-tests.php
 *   php bin/run-tests.php --quick
 */

declare(strict_types=1);

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}

$root = dirname(__DIR__);
$quick = in_array('--quick', $argv, true);

$commands = [
    'check-architecture' => 'php ' . escapeshellarg($root . '/bin/check-architecture.php'),
    'check-visibility'   => 'php ' . escapeshellarg($root . '/bin/check-visibility.php'),
    'vendor-lint'        => 'php ' . escapeshellarg($root . '/bin/vendor-lint.php'),
    'vendor-ledger'      => 'php ' . escapeshellarg($root . '/bin/vendor-ledger-audit.php'),
];

$testFiles = glob($root . '/tests/test_*.php') ?: [];
sort($testFiles);
$skipQuick = ['test_storage_suite.php', 'test_performance_security.php', 'test_sheets_variant_sync_regression.php'];

foreach ($testFiles as $tf) {
    $name = basename($tf);
    if ($quick && in_array($name, $skipQuick, true)) {
        continue;
    }
    $commands[$name] = 'php ' . escapeshellarg($tf);
}

$passed = 0;
$failed = [];
foreach ($commands as $label => $cmd) {
    $t0 = microtime(true);
    exec($cmd . ' 2>&1', $out, $code);
    $ms = round((microtime(true) - $t0) * 1000);
    if ($code === 0) {
        $passed++;
        printf("[PASS] %-45s (%dms)\n", $label, $ms);
    } else {
        $failed[$label] = implode("\n", array_slice($out, -15));
        printf("[FAIL] %-45s (exit %d, %dms)\n", $label, $code, $ms);
    }
    $out = [];
}

echo "\nSummary: {$passed} passed, " . count($failed) . " failed\n";
if ($failed !== []) {
    foreach ($failed as $lbl => $tail) {
        echo "\n--- {$lbl} ---\n{$tail}\n";
    }
    exit(1);
}
exit(0);
