<?php
/**
 * Pre-Order Workflow, Partial Payment, and Extended Tracking Helpers.
 */

/** Pre-order stages that go together with an order status. */
const PREORDER_STAGE_STATUS = ['shipped' => 'shipped', 'delivered' => 'completed', 'cancelled' => 'cancelled'];

/** Share of the pre-order price that is paid in advance. */
const PREORDER_ADVANCE_PERCENT = 50;

/**
 * Advance to ask for: PREORDER_ADVANCE_PERCENT of the pre-order items in the cart, after
 * their share of any coupon, rounded up to a whole taka. Other items and delivery are left out.
 */
function preorder_advance(array $cartItems, float $subtotal, float $discount): float
{
    $preorderTotal = 0.0;
    foreach ($cartItems as $item) {
        if (!empty($item['product']['is_preorder'])) {
            $preorderTotal += (float)$item['line_total'];
        }
    }
    if ($preorderTotal <= 0 || $subtotal <= 0) {
        return 0.0;
    }
    $afterCoupon = $preorderTotal * max(0.0, 1 - $discount / $subtotal);
    return ceil(round($afterCoupon * PREORDER_ADVANCE_PERCENT / 100, 2));
}

/** How to pay the advance: the details from Settings, or that the store will be in touch. */
function preorder_payment_text(): string
{
    $details = trim((string)setting('preorder_payment_info', ''));
    return $details !== '' ? $details : 'We will contact you shortly with the payment details.';
}

function preorder_ensure_columns(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    try {
        $pdo = db();
        $cols = $pdo->query("SHOW COLUMNS FROM orders")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('is_preorder', $cols, true)) {
            $pdo->exec("ALTER TABLE `orders` ADD COLUMN `is_preorder` TINYINT(1) NOT NULL DEFAULT 0 AFTER `status`");
        }
        if (!in_array('advance_paid', $cols, true)) {
            $pdo->exec("ALTER TABLE `orders` ADD COLUMN `advance_paid` DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER `payment_status`");
        }
        if (!in_array('advance_required', $cols, true)) {
            $pdo->exec("ALTER TABLE `orders` ADD COLUMN `advance_required` DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER `advance_paid`");
        }
        if (!in_array('preorder_stage', $cols, true)) {
            $pdo->exec("ALTER TABLE `orders` ADD COLUMN `preorder_stage` VARCHAR(40) NULL DEFAULT NULL AFTER `is_preorder`");
        }
        if (!in_array('preorder_eta', $cols, true)) {
            $pdo->exec("ALTER TABLE `orders` ADD COLUMN `preorder_eta` DATE NULL DEFAULT NULL AFTER `preorder_stage`");
        }
        if (!in_array('preorder_note', $cols, true)) {
            $pdo->exec("ALTER TABLE `orders` ADD COLUMN `preorder_note` VARCHAR(500) NULL DEFAULT NULL AFTER `preorder_eta`");
        }
        $psCol = $pdo->query("SHOW COLUMNS FROM orders LIKE 'payment_status'")->fetch(PDO::FETCH_ASSOC);
        if ($psCol && !str_contains((string)($psCol['Type'] ?? ''), "'partial'")) {
            $pdo->exec("ALTER TABLE `orders` MODIFY COLUMN `payment_status` ENUM('unpaid','partial','paid','refunded') NOT NULL DEFAULT 'unpaid'");
        }

        // Once only: mark older orders. New ones are marked at checkout, so changing
        // a product later no longer turns its past orders into pre-orders or back.
        if (setting('preorder_orders_marked') !== '1') {
            $pdo->exec(
                "UPDATE orders o SET o.is_preorder = 1, o.updated_at = o.updated_at
                 WHERE o.is_preorder = 0 AND EXISTS (
                     SELECT 1 FROM order_items oi JOIN products p ON p.id = oi.product_id
                     WHERE oi.order_id = o.id AND p.is_preorder = 1)"
            );
            // Those customers were asked for a fixed 500
            $pdo->exec("UPDATE orders SET advance_required = LEAST(500, total), updated_at = updated_at WHERE is_preorder = 1 AND advance_required = 0");
            preorder_correct_old_ledger($pdo);
            update_setting('preorder_orders_marked', '1');
        }
    } catch (Throwable $e) {
        error_log('preorder_ensure_columns failed: ' . $e->getMessage());
    }
}

/**
 * Pre-orders used to be written down as taking their full quantity from stock even when
 * the shelf was empty. Set those entries to what was really there, so the orders count
 * as waiting for stock and cancelling one does not add units that never existed.
 */
function preorder_correct_old_ledger(PDO $pdo): void
{
    $entries = $pdo->query(
        "SELECT m.id, m.product_id, m.variant_id, -m.change_qty AS qty
         FROM inventory_movements m
         JOIN orders o ON o.id = m.order_id
         JOIN products p ON p.id = m.product_id
         WHERE o.is_preorder = 1 AND o.stock_restored = 0 AND p.is_preorder = 1
           AND m.reason = 'order' AND m.change_qty < 0 AND m.stock_after = 0"
    )->fetchAll(PDO::FETCH_ASSOC);
    $before = $pdo->prepare(
        'SELECT stock_after FROM inventory_movements
         WHERE product_id = ? AND variant_id <=> ? AND id < ? ORDER BY id DESC LIMIT 1'
    );
    $fix = $pdo->prepare('UPDATE inventory_movements SET change_qty = ?, note = LEFT(CONCAT(COALESCE(note, \'\'), ?), 255) WHERE id = ?');
    foreach ($entries as $entry) {
        $before->execute([$entry['product_id'], $entry['variant_id'], $entry['id']]);
        $taken = min((int)$entry['qty'], max(0, (int)$before->fetchColumn()));
        if ($taken < (int)$entry['qty']) {
            $fix->execute([-$taken, " (pre-order: {$entry['qty']} ordered, {$taken} taken from stock)", $entry['id']]);
        }
    }
}

function preorder_stages(): array
{
    return [
        'awaiting_advance'   => ['label' => 'Awaiting Advance',     'badge' => 'bg-warning text-dark', 'icon' => 'clock'],
        'advance_confirmed'  => ['label' => 'Advance Confirmed',    'badge' => 'bg-info text-dark',    'icon' => 'check'],
        'sourcing_china'     => ['label' => 'Sourcing in China',    'badge' => 'bg-primary',           'icon' => 'package'],
        'in_transit_bd'      => ['label' => 'In Transit to BD',     'badge' => 'bg-primary',           'icon' => 'truck'],
        'arrived_dhaka'      => ['label' => 'Arrived in Dhaka',     'badge' => 'bg-info text-dark',    'icon' => 'package'],
        'ready_for_delivery' => ['label' => 'Ready for Courier',    'badge' => 'bg-primary',           'icon' => 'truck'],
        'shipped'            => ['label' => 'Out for Delivery',     'badge' => 'bg-primary',           'icon' => 'truck'],
        'delivered'          => ['label' => 'Delivered',            'badge' => 'bg-success',           'icon' => 'check'],
        'cancelled'          => ['label' => 'Cancelled',            'badge' => 'bg-danger',            'icon' => 'x'],
    ];
}

function preorder_is_order_preorder(array $order): bool
{
    return !empty($order['is_preorder']);
}
