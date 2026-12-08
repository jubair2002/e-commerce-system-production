<?php
/**
 * V7 Ledger, Earnings, Payouts & Reconciliation Test Suite.
 */

declare(strict_types=1);

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/functions.php';

use App\Domain\Order\OrderSplitService;
use App\Domain\Vendor\BalanceService;
use App\Domain\Vendor\LedgerWriter;

$pass = 0;
$fail = 0;
function ok7(bool $cond, string $label): void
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

$pdo->prepare("INSERT INTO vendors (name, slug, status, bkash_number) VALUES (?, ?, 'active', '01712345678')")
    ->execute(["V7 {$suffix}", "v7-{$suffix}"]);
$vid = (int)$pdo->lastInsertId();

$pdo->prepare("INSERT INTO orders (order_number, customer_name, customer_email, customer_phone, shipping_address, shipping_city, subtotal, discount_total, total, payment_method, status) VALUES (?, 'C7', 'c7@example.com', '01700000000', 'Addr', 'Dhaka', 1000.00, 0.00, 1000.00, 'cod', 'shipped')")
    ->execute(["ORD-V7-{$suffix}"]);
$oid = (int)$pdo->lastInsertId();

$pdo->prepare("INSERT INTO vendor_orders (order_id, vendor_id, subtotal, allocated_discount, commission_base, commission_amount, net_payable, fulfillment_status, delivered_at) VALUES (?, ?, 1000.00, 0.00, 1000.00, 100.00, 900.00, 'delivered', '2026-12-01 10:00:00')")
    ->execute([$oid, $vid]);
$voId = (int)$pdo->lastInsertId();

$ledger = new LedgerWriter($pdo);
$balSvc = new BalanceService($pdo);

// 1. Idempotent credit
ok7($ledger->creditOrder($voId, '2026-12-01 10:00:00') === true, 'First creditOrder inserts credit');
ok7($ledger->creditOrder($voId, '2026-12-01 10:00:00') === false, 'Replayed creditOrder is idempotent no-op');

// 2. Exact second hold boundary (+7 days -> 2026-12-08 10:00:00)
$bBefore = $balSvc->getBalances($vid, '2026-12-08 09:59:59');
$bExact  = $balSvc->getBalances($vid, '2026-12-08 10:00:00');
ok7($bBefore['available'] === 0.00 && $bBefore['pending'] === 900.00, '1 second before hold expiry: 0 available, 900 pending');
ok7($bExact['available'] === 900.00 && $bExact['pending'] === 0.00, 'At exact hold expiry second: 900 available, 0 pending');

// 3. Payout debit -> later cancelled -> negative balance carried forward
$ref = 'PO-TEST-' . $suffix;
$pdo->prepare("INSERT INTO vendor_payouts (payout_ref, vendor_id, amount_bdt, bkash_number, status) VALUES (?, ?, 900.00, '01712345678', 'paid')")
    ->execute([$ref, $vid]);
$poId = (int)$pdo->lastInsertId();
ok7($ledger->debitPayout($vid, $poId, 900.00, 1) === true, 'Payout debit posted');

// Partial refunds (two partial reversals on same vendor_order)
ok7($ledger->reverseOrder($voId, 100.00, 'p1') === true, 'Partial refund #1 posted');
ok7($ledger->reverseOrder($voId, 50.00, 'p2') === true, 'Partial refund #2 posted (no unique block)');

$bNeg = $balSvc->getBalances($vid);
ok7($bNeg['available'] === -150.00 && $bNeg['total'] === -150.00, 'Negative balance (-150.00) carried forward accurately');

// 4. Failed payout reversal
$ref2 = 'PO-FAIL-' . $suffix;
$pdo->prepare("INSERT INTO vendor_payouts (payout_ref, vendor_id, amount_bdt, bkash_number, status) VALUES (?, ?, 200.00, '01712345678', 'failed')")
    ->execute([$ref2, $vid]);
$poFailId = (int)$pdo->lastInsertId();
$ledger->debitPayout($vid, $poFailId, 200.00, 1);
$ledger->reversePayout($vid, $poFailId, 200.00, 'bKash timeout', 1);
$bAfterFail = $balSvc->getBalances($vid);
ok7($bAfterFail['total'] === -150.00, 'Failed payout reversal restores exact balance');

// 5. Reconciliation passes on clean data
$reconClean = $balSvc->reconcile($vid);
ok7($reconClean['ok'] === true, 'Reconciliation passes with 0 mismatches on clean data');

// 6. Reconciliation catches corrupted row
$pdo->prepare("UPDATE vendor_ledger SET amount_bdt = 850.00 WHERE idempotency_key = ?")->execute(["credit:{$voId}"]);
$reconBad = $balSvc->reconcile($vid);
ok7($reconBad['ok'] === false && count($reconBad['mismatches']) >= 1, 'Reconciliation catches corrupted ledger row');

// Cleanup
$pdo->prepare("DELETE FROM vendor_ledger WHERE vendor_id = ?")->execute([$vid]);
$pdo->prepare("DELETE FROM vendor_payouts WHERE vendor_id = ?")->execute([$vid]);
$pdo->prepare("DELETE FROM vendor_orders WHERE id = ?")->execute([$voId]);
$pdo->prepare("DELETE FROM orders WHERE id = ?")->execute([$oid]);
$pdo->prepare("DELETE FROM vendors WHERE id = ?")->execute([$vid]);

echo "\nV7 Ledger & Payouts Tests: {$pass} passed, {$fail} failed\n";
exit($fail > 0 ? 1 : 0);
