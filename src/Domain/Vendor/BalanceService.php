<?php

declare(strict_types=1);

namespace App\Domain\Vendor;

use PDO;

/**
 * Single source of truth for vendor available, pending, and total balances,
 * plus full ledger reconciliation against vendor_orders.
 */
final class BalanceService
{
    private PDO $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    /**
     * @return array{available: float, pending: float, total: float}
     */
    public function getBalances(int $vendorId, ?string $asOf = null): array
    {
        $nowExpr1 = $asOf !== null ? ':asof1' : 'NOW()';
        $nowExpr2 = $asOf !== null ? ':asof2' : 'NOW()';
        $sql = "SELECT
                    COALESCE(SUM(CASE WHEN available_at <= {$nowExpr1} THEN amount_bdt ELSE 0 END), 0) AS avail_sum,
                    COALESCE(SUM(CASE WHEN available_at > {$nowExpr2} THEN amount_bdt ELSE 0 END), 0) AS pend_sum,
                    COALESCE(SUM(amount_bdt), 0) AS total_sum
                FROM vendor_ledger
                WHERE vendor_id = :vid";
        $stmt = $this->pdo->prepare($sql);
        $params = [':vid' => $vendorId];
        if ($asOf !== null) {
            $params[':asof1'] = $asOf;
            $params[':asof2'] = $asOf;
        }
        $stmt->execute($params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: ['avail_sum' => 0, 'pend_sum' => 0, 'total_sum' => 0];

        return [
            'available' => round((float)$row['avail_sum'], 2),
            'pending'   => round((float)$row['pend_sum'], 2),
            'total'     => round((float)$row['total_sum'], 2),
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getLedgerEntries(int $vendorId, string $typeFilter = '', int $limit = 200): array
    {
        $where = ['vl.vendor_id = :vid'];
        $params = [':vid' => $vendorId];
        if (in_array($typeFilter, ['order_credit', 'order_reversal', 'payout_debit', 'payout_reversal', 'adjustment'], true)) {
            $where[] = 'vl.entry_type = :etype';
            $params[':etype'] = $typeFilter;
        }
        $lim = max(1, min(500, $limit));
        $stmt = $this->pdo->prepare(
            "SELECT vl.*, o.order_number, vo.subtotal AS vo_subtotal, vo.commission_amount AS vo_comm, vo.net_payable AS vo_net
             FROM vendor_ledger vl
             LEFT JOIN vendor_orders vo ON vo.id = vl.vendor_order_id
             LEFT JOIN orders o ON o.id = vo.order_id
             WHERE " . implode(' AND ', $where) . "
             ORDER BY vl.id DESC
             LIMIT {$lim}"
        );
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getPayouts(int $vendorId, int $limit = 50): array
    {
        $lim = max(1, min(200, $limit));
        $stmt = $this->pdo->prepare("SELECT * FROM vendor_payouts WHERE vendor_id = :vid ORDER BY id DESC LIMIT {$lim}");
        $stmt->execute([':vid' => $vendorId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Reconcile ledger credits against delivered vendor_orders and verify ledger integrity.
     *
     * @return array{ok: bool, mismatches: array<int, array<string, mixed>>}
     */
    public function reconcile(int $vendorId = 0): array
    {
        $mismatches = [];

        // 1. Every delivered vendor_order must have an order_credit matching net_payable
        $whereVo = $vendorId > 0 ? 'WHERE vo.vendor_id = :vid AND vo.delivered_at IS NOT NULL' : 'WHERE vo.delivered_at IS NOT NULL';
        $st = $this->pdo->prepare(
            "SELECT vo.id, vo.vendor_id, vo.net_payable, vl.amount_bdt AS credited_amount
             FROM vendor_orders vo
             LEFT JOIN vendor_ledger vl ON vl.idempotency_key = CONCAT('credit:', vo.id)
             {$whereVo}"
        );
        if ($vendorId > 0) {
            $st->execute([':vid' => $vendorId]);
        } else {
            $st->execute();
        }
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if ($r['credited_amount'] === null) {
                $mismatches[] = [
                    'type'            => 'missing_order_credit',
                    'vendor_id'       => (int)$r['vendor_id'],
                    'vendor_order_id' => (int)$r['id'],
                    'expected'        => round((float)$r['net_payable'], 2),
                    'actual'          => null,
                ];
            } elseif (abs((float)$r['net_payable'] - (float)$r['credited_amount']) > 0.001) {
                $mismatches[] = [
                    'type'            => 'order_credit_amount_mismatch',
                    'vendor_id'       => (int)$r['vendor_id'],
                    'vendor_order_id' => (int)$r['id'],
                    'expected'        => round((float)$r['net_payable'], 2),
                    'actual'          => round((float)$r['credited_amount'], 2),
                ];
            }
        }

        // 2. Verify ledger entry signs & payout debits match vendor_payouts
        $wherePo = $vendorId > 0 ? 'WHERE vp.vendor_id = :vid' : '';
        $stPo = $this->pdo->prepare(
            "SELECT vp.id, vp.vendor_id, vp.amount_bdt, vp.status,
                    vl.amount_bdt AS debit_amt,
                    vl_rev.amount_bdt AS rev_amt
             FROM vendor_payouts vp
             LEFT JOIN vendor_ledger vl ON vl.idempotency_key = CONCAT('payout:', vp.id)
             LEFT JOIN vendor_ledger vl_rev ON vl_rev.idempotency_key = CONCAT('payout_rev:', vp.id)
             {$wherePo}"
        );
        if ($vendorId > 0) {
            $stPo->execute([':vid' => $vendorId]);
        } else {
            $stPo->execute();
        }
        foreach ($stPo->fetchAll(PDO::FETCH_ASSOC) as $p) {
            $expDebit = -abs(round((float)$p['amount_bdt'], 2));
            if ($p['debit_amt'] === null || abs((float)$p['debit_amt'] - $expDebit) > 0.001) {
                $mismatches[] = [
                    'type'      => 'payout_debit_mismatch',
                    'vendor_id' => (int)$p['vendor_id'],
                    'payout_id' => (int)$p['id'],
                    'expected'  => $expDebit,
                    'actual'    => $p['debit_amt'] !== null ? round((float)$p['debit_amt'], 2) : null,
                ];
            }
            if ($p['status'] === 'failed' && ($p['rev_amt'] === null || abs((float)$p['rev_amt'] - abs($expDebit)) > 0.001)) {
                $mismatches[] = [
                    'type'      => 'failed_payout_missing_reversal',
                    'vendor_id' => (int)$p['vendor_id'],
                    'payout_id' => (int)$p['id'],
                    'expected'  => abs($expDebit),
                    'actual'    => $p['rev_amt'] !== null ? round((float)$p['rev_amt'], 2) : null,
                ];
            }
        }

        return [
            'ok'         => empty($mismatches),
            'mismatches' => $mismatches,
        ];
    }
}
