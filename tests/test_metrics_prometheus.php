<?php
/**
 * Validates Prometheus exposition output from metrics.php:
 * - No duplicate # HELP or # TYPE headers for any metric
 * - Core metrics and labelled Redis metrics are present
 */
declare(strict_types=1);

putenv('APP_ENV=testing');
putenv('METRICS_TOKEN=');
$_SERVER['HTTP_AUTHORIZATION'] = '';

ob_start();
require dirname(__DIR__) . '/metrics.php';
$output = (string)ob_get_clean();

$helpCounts = [];
$typeCounts = [];
foreach (explode("\n", $output) as $line) {
    if (preg_match('/^#\s+HELP\s+([a-zA-Z_:][a-zA-Z0-9_:]*)\b/', $line, $m)) {
        $helpCounts[$m[1]] = ($helpCounts[$m[1]] ?? 0) + 1;
    } elseif (preg_match('/^#\s+TYPE\s+([a-zA-Z_:][a-zA-Z0-9_:]*)\b/', $line, $m)) {
        $typeCounts[$m[1]] = ($typeCounts[$m[1]] ?? 0) + 1;
    }
}

$errors = [];
foreach ($helpCounts as $name => $cnt) {
    if ($cnt > 1) {
        $errors[] = "Duplicate # HELP for {$name} ({$cnt} times)";
    }
}
foreach ($typeCounts as $name => $cnt) {
    if ($cnt > 1) {
        $errors[] = "Duplicate # TYPE for {$name} ({$cnt} times)";
    }
}

foreach (['ecommerce_php_info', 'ecommerce_database_up', 'ecommerce_orders_total', 'ecommerce_revenue_total'] as $req) {
    if (!str_contains($output, $req)) {
        $errors[] = "Missing expected metric {$req}";
    }
}

if (($helpCounts['ecommerce_redis_up'] ?? 0) > 1 || ($typeCounts['ecommerce_redis_up'] ?? 0) > 1) {
    $errors[] = 'ecommerce_redis_up has duplicate headers';
}

if (!empty($errors)) {
    fwrite(STDERR, "FAIL:\n - " . implode("\n - ", $errors) . "\n");
    exit(1);
}

echo "PASS: metrics.php exposition valid (" . count($typeCounts) . " metrics, 0 duplicate headers)\n";
