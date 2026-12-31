<?php
/**
 * Order rules shared by checkout, the customer's account and the admin panel.
 */
require_once __DIR__ . '/inventory.php';
require_once __DIR__ . '/preorder.php';

/**
 * Statuses an order may move to. Cancelled is final.
 * A pre-order may skip steps, e.g. straight to Shipped when it arrives.
 */
function order_next_statuses(array $order): array
{
    $isPreorder = preorder_is_order_preorder($order);
    $next = [
        'pending'    => $isPreorder ? ['processing', 'shipped', 'completed', 'cancelled'] : ['processing', 'cancelled'],
        'processing' => $isPreorder ? ['shipped', 'completed', 'cancelled'] : ['shipped', 'cancelled'],
        'shipped'    => ['completed', 'cancelled'],
        'completed'  => ['cancelled'], // return / refund
        'cancelled'  => [],
    ];
    return $next[$order['status'] ?? ''] ?? [];
}

/** Money still to collect: the total, less any advance already received. */
function order_amount_due(array $order): float
{
    if (in_array($order['payment_status'] ?? '', ['paid', 'refunded'], true)) {
        return 0.0;
    }
    return max(0.0, round((float)($order['total'] ?? 0) - (float)($order['advance_paid'] ?? 0), 2));
}

/** Pre-order advance the customer still has to send; 0 once it is in or no longer needed. */
function order_advance_due(array $order): float
{
    if (!in_array($order['status'] ?? '', ['pending', 'processing'], true)
        || ($order['preorder_stage'] ?? 'awaiting_advance') !== 'awaiting_advance') {
        return 0.0;
    }
    $missing = (float)($order['advance_required'] ?? 0) - (float)($order['advance_paid'] ?? 0);
    return max(0.0, round(min($missing, order_amount_due($order)), 2));
}

/**
 * The one way to change an order's status: also returns stock, updates vendor
 * orders and sales figures, records the history and emails the customer.
 *
 * @param string|null $onlyFrom Refuse unless the order still has this status
 * @return string|null Null when done, otherwise the reason it was refused
 */
function order_change_status(int $orderId, string $newStatus, string $note = '', ?int $userId = null, ?string $onlyFrom = null): ?string
{
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare('SELECT * FROM orders WHERE id = :id FOR UPDATE');
        $st->execute([':id' => $orderId]);
        $order = $st->fetch(PDO::FETCH_ASSOC);
        if (!$order) {
            $pdo->rollBack();
            return 'Order not found.';
        }

        $oldStatus = (string)$order['status'];
        if (($onlyFrom !== null && $oldStatus !== $onlyFrom) || !in_array($newStatus, order_next_statuses($order), true)) {
            $pdo->rollBack();
            return 'Invalid status transition from ' . ucfirst($oldStatus) . ' to ' . ucfirst($newStatus) . '.';
        }

        $set    = 'status = :status';
        $params = [':status' => $newStatus, ':id' => $orderId];
        if ($newStatus === 'completed' && $order['payment_method'] === 'cod') {
            $set .= ", payment_status = 'paid'";
        }
        // Keep the pre-order timeline the customer sees in step with the order
        $stage = array_flip(PREORDER_STAGE_STATUS)[$newStatus] ?? null;
        if ($stage !== null && preorder_is_order_preorder($order)) {
            $set .= ', preorder_stage = :stage';
            $params[':stage'] = $stage;
        }
        $pdo->prepare("UPDATE orders SET {$set} WHERE id = :id")->execute($params);

        if ($newStatus === 'cancelled') {
            if (!stock_restore_for_order($orderId) && empty($order['stock_restored'])) {
                throw new RuntimeException('stock could not be returned');
            }
        }
        \App\Domain\Order\OrderSplitService::syncOrderStatus($pdo, $orderId, $newStatus);
        if ($newStatus === 'completed') {
            product_sales_summary_record_order($orderId, $pdo);
        } elseif ($newStatus === 'cancelled' && $oldStatus === 'completed') {
            product_sales_summary_reverse_order($orderId, $pdo);
        }

        $note = $note !== '' ? $note : 'Status changed from ' . ucfirst($oldStatus) . ' to ' . ucfirst($newStatus);
        $pdo->prepare('INSERT INTO order_status_history (order_id, status, note, user_id) VALUES (:oid, :st, :note, :uid)')
            ->execute([':oid' => $orderId, ':st' => $newStatus, ':note' => $note, ':uid' => $userId]);

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log("order_change_status failed for order {$orderId}: " . $e->getMessage());
        return 'The order status could not be updated. Please try again.';
    }

    hook_fire('order.status_changed', [
        'order_id'   => $orderId,
        'old_status' => $oldStatus,
        'new_status' => $newStatus,
        'note'       => $note,
    ]);
    return null;
}
