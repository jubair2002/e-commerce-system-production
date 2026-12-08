<?php
/**
 * Public Product Visibility Gate Scanner (CLI / CI)
 *
 * Scans public-facing folders (index.php, storefront/, api/, account/) for
 * product queries/checks that reference `status` without going through
 * Visibility::publicSql() or product_is_publicly_visible().
 *
 * Usage: php bin/check-visibility.php
 */

declare(strict_types=1);

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}

$root = dirname(__DIR__);
$targets = [
    $root . '/index.php',
];
foreach (['storefront', 'api', 'account'] as $dir) {
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $dir));
    foreach ($it as $file) {
        if ($file->isFile() && $file->getExtension() === 'php') {
            $targets[] = $file->getPathname();
        }
    }
}

$violations = [];
foreach ($targets as $path) {
    $rel = ltrim(str_replace($root, '', $path), '/');
    $lines = file($path, FILE_IGNORE_NEW_LINES) ?: [];
    foreach ($lines as $idx => $line) {
        $lineNo = $idx + 1;
        // Check for direct SQL filtering on products with status = 'active' without Visibility::publicSql
        if (preg_match('/\bFROM\s+products\b|\bJOIN\s+products\b/i', $line)) {
            $window = implode("\n", array_slice($lines, max(0, $idx - 2), 10));
            if (preg_match('/\bstatus\s*=\s*[\'"]active[\'"]/i', $window)
                && !str_contains($window, 'Visibility::publicSql')
                && !str_contains($window, '$isAdmin')
            ) {
                $violations[] = "{$rel}:{$lineNo}: direct products query filters status='active' without Visibility::publicSql()";
            }
        }
        // Check for single-row PHP check $product['status'] !== 'active' or === 'active'
        if (preg_match('/\$product\s*\[\s*[\'"]status[\'"]\s*\]\s*(!==|===)\s*[\'"]active[\'"]/', $line)) {
            $violations[] = "{$rel}:{$lineNo}: direct \$product['status'] check; use product_is_publicly_visible(\$product)";
        }
    }
}

if ($violations !== []) {
    fwrite(STDERR, "Visibility gate violations found:\n");
    foreach ($violations as $v) {
        fwrite(STDERR, "  - {$v}\n");
    }
    exit(1);
}

echo "Visibility gate check passed (0 violations across " . count($targets) . " public files).\n";
exit(0);
