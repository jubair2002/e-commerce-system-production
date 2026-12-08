<?php
/**
 * Vendor Portal Security & Architecture Linter (CLI / CI)
 *
 * Enforces:
 * 1. seller/ must not run raw queries on vendor_ledger (must use LedgerWriter / BalanceService).
 * 2. seller/ must not query customer PII columns (customer_name, customer_phone, customer_email, shipping_address).
 * 3. No UPDATE or DELETE on vendor_ledger anywhere in PHP code (append-only ledger).
 *
 * Usage: php bin/vendor-lint.php
 */

declare(strict_types=1);

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}

$root = dirname(__DIR__);
$violations = [];

// 1 & 2. Scan seller/
$itSeller = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/seller'));
foreach ($itSeller as $file) {
    if (!$file->isFile() || $file->getExtension() !== 'php') {
        continue;
    }
    $rel = ltrim(str_replace($root, '', $file->getPathname()), '/');
    $content = (string)file_get_contents($file->getPathname());
    if (preg_match('/\b(FROM|INTO|UPDATE|JOIN)\s+`?vendor_ledger`?/i', $content)) {
        $violations[] = "{$rel}: raw SQL on vendor_ledger forbidden in seller/ (use BalanceService/LedgerWriter)";
    }
    if (preg_match('/\b(customer_name|customer_phone|customer_email|shipping_address|shipping_city)\b/i', $content)) {
        $violations[] = "{$rel}: customer PII field referenced in seller/";
    }
}

// 3. Scan all PHP files in src/, admin/, seller/, includes/, storefront/, api/, account/, cron/ for UPDATE/DELETE on vendor_ledger
foreach (['src', 'admin', 'seller', 'includes', 'storefront', 'api', 'account', 'cron'] as $dir) {
    $dirPath = $root . '/' . $dir;
    if (!is_dir($dirPath)) {
        continue;
    }
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dirPath));
    foreach ($it as $file) {
        if (!$file->isFile() || $file->getExtension() !== 'php') {
            continue;
        }
        $rel = ltrim(str_replace($root, '', $file->getPathname()), '/');
        $content = (string)file_get_contents($file->getPathname());
        if (preg_match('/\b(UPDATE|DELETE\s+FROM)\s+`?vendor_ledger`?/i', $content)) {
            $violations[] = "{$rel}: UPDATE/DELETE on vendor_ledger forbidden (append-only)";
        }
    }
}

if ($violations !== []) {
    fwrite(STDERR, "Vendor lint violations:\n");
    foreach ($violations as $v) {
        fwrite(STDERR, "  - {$v}\n");
    }
    exit(1);
}

echo "Vendor lint passed (0 violations).\n";
exit(0);
