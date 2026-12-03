<?php
/**
 * Pre-Order Workflow, Partial Payment, and Extended Tracking Helpers.
 */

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
    } catch (Throwable $e) {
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
    if (!empty($order['is_preorder'])) {
        return true;
    }
    $oid = (int)($order['id'] ?? 0);
    if ($oid <= 0) {
        return false;
    }
    try {
        $st = db()->prepare(
            "SELECT 1 FROM order_items oi JOIN products p ON p.id = oi.product_id WHERE oi.order_id = ? AND p.is_preorder = 1 LIMIT 1"
        );
        $st->execute([$oid]);
        return (bool)$st->fetchColumn();
    } catch (Throwable $e) {
        return false;
    }
}
