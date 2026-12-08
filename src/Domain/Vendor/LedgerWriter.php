<?php

declare(strict_types=1);

namespace App\Domain\Vendor;

use PDO;
use RuntimeException;
use Throwable;

/**
 * ONLY writer of `vendor_ledger` (append-only, idempotent, row-locked per vendor).
 */
final class LedgerWriter
{
    private PDO $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    public function creditOrder(int $vendorOrderId, ?string $completedAt = null): bool
    {
        $voStmt = $this->pdo->prepare('SELECT * FROM vendor_orders WHERE id = :id LIMIT 1');
        $voStmt->execute([':id' => $vendorOrderId]);
        $vo = $voStmt->fetch(PDO::FETCH_ASSOC);
        if (!$vo || $vo['fulfillment_status'] === 'cancelled') {
            return false;
        }

        $vendorId = (int)$vo['vendor_id'];
        $net = round((float)$vo['net_payable'], 2);
        $holdDays = $this->getHoldDays();
        $baseTime = $completedAt ?: ($vo['delivered_at'] ?: date('Y-m-d H:i:s'));
        $availExpr = date('Y-m-d H:i:s', strtotime($baseTime . " +{$holdDays} days"));

        return $this->insertEntry(
            $vendorId,
            $vendorOrderId,
            null,
            'order_credit',
            "credit:{$vendorOrderId}",
            $net,
            $availExpr,
            "Order credit for vendor_order #{$vendorOrderId}",
            null
        );
    }

    public function reverseOrder(int $vendorOrderId, ?float $partialAmount = null, ?string $suffix = null): bool
    {
        $chk = $this->pdo->prepare("SELECT vendor_id, amount_bdt FROM vendor_ledger WHERE idempotency_key = :k LIMIT 1");
        $chk->execute([':k' => "credit:{$vendorOrderId}"]);
        $credit = $chk->fetch(PDO::FETCH_ASSOC);
        if (!$credit) {
            return false;
        }

        $vendorId = (int)$credit['vendor_id'];
        $revAmt = $partialAmount !== null ? abs(round($partialAmount, 2)) : abs(round((float)$credit['amount_bdt'], 2));
        if ($revAmt <= 0) {
            return false;
        }

        $idem = "reversal:{$vendorOrderId}" . ($suffix !== null && $suffix !== '' ? ":{$suffix}" : '');
        return $this->insertEntry(
            $vendorId,
            $vendorOrderId,
            null,
            'order_reversal',
            $idem,
            -$revAmt,
            date('Y-m-d H:i:s'),
            "Order reversal for vendor_order #{$vendorOrderId}",
            null
        );
    }

    public function debitPayout(int $vendorId, int $payoutId, float $amountBdt, ?int $adminId = null): bool
    {
        $amt = abs(round($amountBdt, 2));
        if ($amt <= 0) {
            return false;
        }
        return $this->insertEntry(
            $vendorId,
            null,
            $payoutId,
            'payout_debit',
            "payout:{$payoutId}",
            -$amt,
            date('Y-m-d H:i:s'),
            "Payout debit #{$payoutId}",
            $adminId
        );
    }

    public function reversePayout(int $vendorId, int $payoutId, float $amountBdt, string $reason, ?int $adminId = null): bool
    {
        $amt = abs(round($amountBdt, 2));
        if ($amt <= 0) {
            return false;
        }
        return $this->insertEntry(
            $vendorId,
            null,
            $payoutId,
            'payout_reversal',
            "payout_rev:{$payoutId}",
            $amt,
            date('Y-m-d H:i:s'),
            'Payout failed/reversed: ' . mb_substr(trim($reason), 0, 200),
            $adminId
        );
    }

    public function postAdjustment(int $vendorId, float $amountBdt, string $note, int $adminId, ?string $idempotencyKey = null): bool
    {
        $note = trim($note);
        if ($note === '') {
            throw new RuntimeException('Adjustment note is mandatory.');
        }
        $amt = round($amountBdt, 2);
        if ($amt == 0.0) {
            throw new RuntimeException('Adjustment amount cannot be zero.');
        }
        $idem = 'adjust:' . ($idempotencyKey ?: bin2hex(random_bytes(8)));
        return $this->insertEntry(
            $vendorId,
            null,
            null,
            'adjustment',
            $idem,
            $amt,
            date('Y-m-d H:i:s'),
            mb_substr($note, 0, 255),
            $adminId
        );
    }

    private function getHoldDays(): int
    {
        $st = $this->pdo->prepare("SELECT value FROM settings WHERE key_name = 'vendor_hold_days' LIMIT 1");
        $st->execute();
        $v = $st->fetchColumn();
        return ($v !== false && is_numeric($v)) ? max(0, (int)$v) : 7;
    }

    private function insertEntry(
        int $vendorId,
        ?int $vendorOrderId,
        ?int $payoutId,
        string $entryType,
        string $idempotencyKey,
        float $amountBdt,
        string $availableAt,
        ?string $note,
        ?int $createdBy
    ): bool {
        $ownTx = !$this->pdo->inTransaction();
        if ($ownTx) {
            $this->pdo->beginTransaction();
        }
        try {
            // Lock vendor row to serialize balance operations
            $lock = $this->pdo->prepare('SELECT id FROM vendors WHERE id = :vid FOR UPDATE');
            $lock->execute([':vid' => $vendorId]);
            if (!$lock->fetchColumn()) {
                throw new RuntimeException("Vendor #{$vendorId} not found.");
            }

            $chk = $this->pdo->prepare('SELECT id FROM vendor_ledger WHERE idempotency_key = :k LIMIT 1');
            $chk->execute([':k' => $idempotencyKey]);
            if ($chk->fetchColumn()) {
                if ($ownTx) {
                    $this->pdo->commit();
                }
                return false;
            }

            $ins = $this->pdo->prepare(
                'INSERT INTO vendor_ledger
                    (vendor_id, vendor_order_id, payout_id, entry_type, idempotency_key, amount_bdt, available_at, note, created_by, created_at)
                 VALUES
                    (:vid, :void, :pid, :etype, :idem, :amt, :avail, :note, :cby, NOW())'
            );
            $ins->execute([
                ':vid'   => $vendorId,
                ':void'  => $vendorOrderId,
                ':pid'   => $payoutId,
                ':etype' => $entryType,
                ':idem'  => $idempotencyKey,
                ':amt'   => number_format($amountBdt, 2, '.', ''),
                ':avail' => $availableAt,
                ':note'  => $note,
                ':cby'   => $createdBy,
            ]);

            if ($ownTx) {
                $this->pdo->commit();
            }
            return true;
        } catch (Throwable $e) {
            if ($ownTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }
}
