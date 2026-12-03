<?php
/**
 * CLI check for metrics.php Prometheus text format:
 * Fails if any metric name has more than one # TYPE or # HELP line.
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

$failures = [];
foreach ($typeCounts as $metric => $count) {
    if ($count > 1) {
        $failures[] = "Metric {$metric} has {$count} # TYPE lines";
    }
}
foreach ($helpCounts as $metric => $count) {
    if ($count > 1) {
        $failures[] = "Metric {$metric} has {$count} # HELP lines";
    }
}

if (empty($typeCounts)) {
    $failures[] = 'No # TYPE lines emitted';
}

if (!empty($failures)) {
    fwrite(STDERR, "FAIL:\n - " . implode("\n - ", $failures) . "\n");
    exit(1);
}

echo "PASS: " . count($typeCounts) . " metrics validated, 0 duplicate # TYPE/# HELP lines.\n";
