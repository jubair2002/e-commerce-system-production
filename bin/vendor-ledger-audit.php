<?php
/**
 * Vendor Ledger Reconciliation Audit CLI.
 * Usage: php bin/vendor-ledger-audit.php
 */

declare(strict_types=1);

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}

require_once dirname(__DIR__) . '/config/database.php';

use App\Domain\Vendor\BalanceService;

$svc = new BalanceService(db());
$res = $svc->reconcile();

if ($res['ok']) {
    echo "Vendor ledger audit passed (0 mismatches).\n";
    exit(0);
}

fwrite(STDERR, "Vendor ledger audit FAILED (" . count($res['mismatches']) . " mismatch(es)):\n");
foreach ($res['mismatches'] as $m) {
    fwrite(STDERR, '  - ' . json_encode($m) . "\n");
}
exit(1);
