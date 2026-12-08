<?php

declare(strict_types=1);

namespace App\Domain\Order;

use App\Domain\Commission\CommissionResolver;
use PDO;

/**
 * Splits checkout orders into per-vendor sub-orders (`vendor_orders` and `vendor_order_items`),
 * allocates order-level coupon discounts via the Largest Remainder Method at 0.01 BDT,
 * and syncs parent order status changes.
 */
final class OrderSplitService
{
    /**
     * Allocate $discountTotal across items proportionally to `line_total` using
     * the Largest Remainder Method at 0.01 BDT so allocations sum exactly to $discountTotal.
     *
     * @param array<int, array{id: int|string, line_total: float|int|string}> $items
     * @return array<int|string, float> Map of item id => allocated discount in BDT
     */
    public static function allocateDiscount(array $items, float $discountTotal): array
    {
        $result = [];
        foreach ($items as $item) {
            $result[$item['id']] = 0.00;
        }
        $totalDiscountPaisa = (int)round($discountTotal * 100);
        if ($totalDiscountPaisa <= 0 || empty($items)) {
            return $result;
        }

        $totalLinePaisa = 0;
        $linePaisas = [];
        foreach ($items as $idx => $item) {
            $lp = max(0, (int)round((float)$item['line_total'] * 100));
            $linePaisas[$idx] = $lp;
            $totalLinePaisa += $lp;
        }
        if ($totalLinePaisa <= 0) {
            return $result;
        }

        // Cap discount at total order line sum
        $targetPaisa = min($totalDiscountPaisa, $totalLinePaisa);

        $floors = [];
        $remainders = [];
        $allocatedSum = 0;
        foreach ($items as $idx => $item) {
            $num = $targetPaisa * $linePaisas[$idx];
            $floor = intdiv($num, $totalLinePaisa);
            $rem = $num % $totalLinePaisa;
            $floors[$idx] = $floor;
            $remainders[$idx] = ['idx' => $idx, 'rem' => $rem];
            $allocatedSum += $floor;
        }

        $leftover = $targetPaisa - $allocatedSum;
        if ($leftover > 0) {
            usort($remainders, static function (array $a, array $b): int {
                if ($a['rem'] !== $b['rem']) {
                    return $b['rem'] <=> $a['rem'];
                }
                return $a['idx'] <=> $b['idx'];
            });
            for ($i = 0; $i < $leftover; $i++) {
                $idx = $remainders[$i]['idx'];
                $floors[$idx]++;
            }
        }

        foreach ($items as $idx => $item) {
            $result[$item['id']] = round($floors[$idx] / 100, 2);
        }

        return $result;
    }

    /**
     * Split an order inside the active checkout DB transaction.
     * Returns created vendor_orders summary rows (empty if marketplace disabled or store-only order).
     *
     * @return array<int, array{vendor_order_id: int, vendor_id: int, items: array<int, array<string, mixed>>}>
     */
    public static function splitOrder(PDO $pdo, int $orderId, float $discountTotal): array
    {
        $enabledStmt = $pdo->prepare("SELECT value FROM settings WHERE key_name = 'marketplace_enabled' LIMIT 1");
        $enabledStmt->execute();
        if ((string)$enabledStmt->fetchColumn() !== '1') {
            return [];
        }

        $fundStmt = $pdo->prepare("SELECT value FROM settings WHERE key_name = 'vendor_coupon_funding' LIMIT 1");
        $fundStmt->execute();
        $couponFunding = ((string)$fundStmt->fetchColumn() === 'shared') ? 'shared' : 'platform';

        $stmtItems = $pdo->prepare(
            'SELECT oi.id, oi.product_id, oi.product_name, oi.variant_label, oi.quantity, oi.line_total,
                    p.vendor_id, p.category_id
             FROM order_items oi
             INNER JOIN products p ON p.id = oi.product_id
             WHERE oi.order_id = :oid
             ORDER BY oi.id ASC'
        );
        $stmtItems->execute([':oid' => $orderId]);
        $allItems = $stmtItems->fetchAll(PDO::FETCH_ASSOC);
        if (empty($allItems)) {
            return [];
        }

        $allocMap = self::allocateDiscount($allItems, $discountTotal);

        // Group vendor items by vendor_id
        $byVendor = [];
        foreach ($allItems as $item) {
            $vid = isset($item['vendor_id']) && $item['vendor_id'] !== null ? (int)$item['vendor_id'] : 0;
            if ($vid > 0) {
                $byVendor[$vid][] = $item;
            }
        }
        if (empty($byVendor)) {
            return [];
        }

        $resolver = new CommissionResolver($pdo);
        $insVo = $pdo->prepare(
            "INSERT INTO vendor_orders
                (order_id, vendor_id, subtotal, allocated_discount, commission_base, commission_amount, net_payable, fulfillment_status)
             VALUES
                (:oid, :vid, :sub, :disc, :cbase, :camt, :net, 'pending')"
        );
        $insVoi = $pdo->prepare(
            'INSERT INTO vendor_order_items
                (vendor_order_id, order_item_id, gross_amount, allocated_discount, commission_pct, commission_amount, net_amount)
             VALUES
                (:void, :oiid, :gross, :disc, :cpct, :camt, :net)'
        );
        $updOi = $pdo->prepare('UPDATE order_items SET vendor_id = :vid, vendor_order_id = :void WHERE id = :oiid');

        $created = [];
        foreach ($byVendor as $vid => $vItems) {
            $voSubtotal = 0.00;
            $voDiscount = 0.00;
            $voBase     = 0.00;
            $voComm     = 0.00;
            $voNet      = 0.00;
            $computedItems = [];

            foreach ($vItems as $vi) {
                $oiId = (int)$vi['id'];
                $gross = round((float)$vi['line_total'], 2);
                $disc = (float)($allocMap[$oiId] ?? 0.00);
                $base = ($couponFunding === 'shared') ? max(0.00, round($gross - $disc, 2)) : $gross;

                $catId = !empty($vi['category_id']) ? (int)$vi['category_id'] : null;
                $res = $resolver->resolve($vid, $catId);
                $pct = (float)$res['commission_pct'];
                $commAmt = round($base * $pct / 100, 2);
                $netAmt = round($base - $commAmt, 2);

                $voSubtotal = round($voSubtotal + $gross, 2);
                $voDiscount = round($voDiscount + $disc, 2);
                $voBase     = round($voBase + $base, 2);
                $voComm     = round($voComm + $commAmt, 2);
                $voNet      = round($voNet + $netAmt, 2);

                $computedItems[] = [
                    'order_item_id'     => $oiId,
                    'product_name'      => (string)$vi['product_name'],
                    'variant_label'     => $vi['variant_label'],
                    'quantity'          => (int)$vi['quantity'],
                    'gross_amount'      => $gross,
                    'allocated_discount' => $disc,
                    'commission_pct'    => $pct,
                    'commission_amount' => $commAmt,
                    'net_amount'        => $netAmt,
                ];
            }

            $insVo->execute([
                ':oid'   => $orderId,
                ':vid'   => $vid,
                ':sub'   => number_format($voSubtotal, 2, '.', ''),
                ':disc'  => number_format($voDiscount, 2, '.', ''),
                ':cbase' => number_format($voBase, 2, '.', ''),
                ':camt'  => number_format($voComm, 2, '.', ''),
                ':net'   => number_format($voNet, 2, '.', ''),
            ]);
            $voId = (int)$pdo->lastInsertId();

            foreach ($computedItems as $ci) {
                $insVoi->execute([
                    ':void'  => $voId,
                    ':oiid'  => $ci['order_item_id'],
                    ':gross' => number_format($ci['gross_amount'], 2, '.', ''),
                    ':disc'  => number_format($ci['allocated_discount'], 2, '.', ''),
                    ':cpct'  => number_format($ci['commission_pct'], 2, '.', ''),
                    ':camt'  => number_format($ci['commission_amount'], 2, '.', ''),
                    ':net'   => number_format($ci['net_amount'], 2, '.', ''),
                ]);
                $updOi->execute([':vid' => $vid, ':void' => $voId, ':oiid' => $ci['order_item_id']]);
            }

            $created[] = [
                'vendor_order_id' => $voId,
                'vendor_id'       => $vid,
                'items'           => $computedItems,
            ];
        }

        return $created;
    }

    /**
     * Queue vendor_new_order emails (items & quantities only, ZERO customer PII).
     *
     * @param array<int, array{vendor_order_id: int, vendor_id: int, items: array<int, array<string, mixed>>}> $vendorOrders
     */
    public static function notifyVendorsNewOrder(PDO $pdo, string $orderNumber, array $vendorOrders): void
    {
        if (empty($vendorOrders) || !function_exists('mail_queue_template')) {
            return;
        }
        $siteName = function_exists('setting') ? (string)setting('site_name', 'Jinishpotro') : 'Jinishpotro';
        $stOwners = $pdo->prepare(
            "SELECT vu.email, vu.name, v.name AS vendor_name
             FROM vendor_users vu
             INNER JOIN vendors v ON v.id = vu.vendor_id
             WHERE vu.vendor_id = :vid AND vu.role = 'owner' AND vu.status = 'active' AND v.status = 'active'"
        );

        foreach ($vendorOrders as $vo) {
            $vid = (int)$vo['vendor_id'];
            $stOwners->execute([':vid' => $vid]);
            $owners = $stOwners->fetchAll(PDO::FETCH_ASSOC);
            if (empty($owners)) {
                continue;
            }
            $itemsHtml = '<ul>';
            foreach ($vo['items'] as $it) {
                $label = $it['product_name'];
                if (!empty($it['variant_label'])) {
                    $label .= ' (' . $it['variant_label'] . ')';
                }
                $itemsHtml .= '<li>' . htmlspecialchars((string)$label, ENT_QUOTES, 'UTF-8') . ' &times; ' . (int)$it['quantity'] . '</li>';
            }
            $itemsHtml .= '</ul>';

            foreach ($owners as $o) {
                mail_queue_template(
                    'vendor_new_order',
                    (string)$o['email'],
                    (string)$o['name'],
                    [
                        'site_name'    => $siteName,
                        'vendor_name'  => (string)$o['vendor_name'],
                        'order_number' => $orderNumber,
                        'items_html'   => $itemsHtml,
                    ],
                    ['related_type' => 'vendor_order', 'related_id' => (int)$vo['vendor_order_id']]
                );
            }
        }
    }

    /**
     * Sync parent order status transitions to vendor_orders and vendor_ledger.
     */
    public static function syncOrderStatus(PDO $pdo, int $orderId, string $newStatus): void
    {
        $ledger = new \App\Domain\Vendor\LedgerWriter($pdo);
        if ($newStatus === 'cancelled') {
            $pdo->prepare("UPDATE vendor_orders SET fulfillment_status = 'cancelled' WHERE order_id = :oid")
                ->execute([':oid' => $orderId]);
            $stVos = $pdo->prepare('SELECT id FROM vendor_orders WHERE order_id = :oid');
            $stVos->execute([':oid' => $orderId]);
            foreach ($stVos->fetchAll(PDO::FETCH_COLUMN) as $voId) {
                $ledger->reverseOrder((int)$voId);
            }
        } elseif ($newStatus === 'completed') {
            $pdo->prepare(
                "UPDATE vendor_orders
                 SET fulfillment_status = 'delivered', delivered_at = COALESCE(delivered_at, NOW())
                 WHERE order_id = :oid AND fulfillment_status <> 'cancelled'"
            )->execute([':oid' => $orderId]);
            $stVos = $pdo->prepare("SELECT id, delivered_at FROM vendor_orders WHERE order_id = :oid AND fulfillment_status <> 'cancelled'");
            $stVos->execute([':oid' => $orderId]);
            foreach ($stVos->fetchAll(PDO::FETCH_ASSOC) as $vo) {
                $ledger->creditOrder((int)$vo['id'], (string)$vo['delivered_at']);
            }
        }
    }
}
