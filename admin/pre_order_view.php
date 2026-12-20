<?php
require_once __DIR__ . '/includes/auth.php';
require_permission('orders.view', 'orders.manage');
require_once dirname(__DIR__) . '/includes/preorder.php';

preorder_ensure_columns();
$pdo       = db();
$id        = (int)($_GET['id'] ?? 0);
$canManage = has_permission('orders.manage') || has_role('admin');
$stages    = preorder_stages();

$st = $pdo->prepare("SELECT * FROM orders WHERE id = ? LIMIT 1");
$st->execute([$id]);
$order = $st->fetch(PDO::FETCH_ASSOC);
if (!$order) {
    flash('warning', 'Pre-order not found.');
    admin_redirect('pre_orders.php');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_permission('orders.manage');
    require_csrf();
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'update_payment') {
        $advPaid   = max(0, round((float)($_POST['advance_paid'] ?? 0), 2));
        $payStatus = in_array($_POST['payment_status'] ?? '', ['unpaid', 'partial', 'paid', 'refunded'], true)
            ? $_POST['payment_status']
            : ($advPaid >= (float)$order['total'] ? 'paid' : ($advPaid > 0 ? 'partial' : 'unpaid'));

        $pdo->prepare("UPDATE orders SET advance_paid = ?, payment_status = ?, is_preorder = 1, updated_at = NOW() WHERE id = ?")
            ->execute([$advPaid, $payStatus, $id]);
        log_activity('preorder.payment', "Updated payment on {$order['order_number']}: advance ৳{$advPaid}, status {$payStatus}");
        flash('success', "Payment updated (Advance: ৳" . number_format($advPaid, 0) . ", Status: " . ucfirst($payStatus) . ").");
        admin_redirect('pre_order_view.php?id=' . $id);
    }

    if ($action === 'update_tracking') {
        $stage      = isset($stages[$_POST['preorder_stage'] ?? '']) ? $_POST['preorder_stage'] : ($order['preorder_stage'] ?: 'awaiting_advance');
        $ordStatus  = in_array($_POST['status'] ?? '', ['pending', 'processing', 'shipped', 'completed', 'cancelled'], true) ? $_POST['status'] : $order['status'];
        $courier    = trim((string)($_POST['courier'] ?? ''));
        $trackNum   = trim((string)($_POST['tracking_number'] ?? ''));
        $eta        = trim((string)($_POST['preorder_eta'] ?? '')) ?: null;
        $note       = trim((string)($_POST['preorder_note'] ?? ''));

        $pdo->prepare(
            "UPDATE orders SET is_preorder = 1, preorder_stage = ?, status = ?, courier = ?, tracking_number = ?, preorder_eta = ?, preorder_note = ?, updated_at = NOW() WHERE id = ?"
        )->execute([$stage, $ordStatus, $courier ?: null, $trackNum ?: null, $eta, $note ?: null, $id]);

        try {
            $histNote = $stages[$stage]['label'] . ($note !== '' ? " — {$note}" : '');
            $pdo->prepare("INSERT INTO order_status_history (order_id, status, note) VALUES (?, ?, ?)")
                ->execute([$id, $ordStatus, $histNote]);
        } catch (Throwable $e) {}

        log_activity('preorder.tracking', "Updated tracking on {$order['order_number']}: stage={$stage}, status={$ordStatus}");
        flash('success', 'Pre-order tracking & fulfillment updated.');
        admin_redirect('pre_order_view.php?id=' . $id);
    }
}

$items = $pdo->prepare("SELECT * FROM order_items WHERE order_id = ? ORDER BY id ASC");
$items->execute([$id]);
$items = $items->fetchAll(PDO::FETCH_ASSOC) ?: [];

$tot = (float)$order['total'];
$adv = (float)($order['advance_paid'] ?? 0);
$due = max(0, $tot - $adv);
$curStage = $order['preorder_stage'] ?: 'awaiting_advance';

$pageTitle = 'Pre-Order ' . $order['order_number'];
$showPageTitle = false; // page renders its own heading block
include __DIR__ . '/includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-2">
  <div>
    <a href="<?= e(admin_url('pre_orders.php')) ?>" class="btn btn-outline-secondary btn-sm mb-2">
      <i class="bi bi-arrow-left me-1"></i> Back to Pre-Orders
    </a>
    <h4 class="fw-bold mb-0 font-monospace"><?= e($order['order_number']) ?> <span class="badge bg-info text-dark fs-6 align-middle">Pre-Order</span></h4>
  </div>
  <div class="d-flex gap-2">
    <a href="<?= e(admin_url('order_view.php?id=' . $id)) ?>" class="btn btn-outline-secondary btn-sm">Standard Order View</a>
    <a href="<?= e(admin_url('order_print.php?id=' . $id)) ?>" target="_blank" class="btn btn-outline-dark btn-sm"><i class="bi bi-printer me-1"></i> Print Invoice</a>
  </div>
</div>

<div class="row g-4">
  <div class="col-lg-7">
    <!-- Items & Totals -->
    <div class="card border-0 shadow-sm mb-4">
      <div class="card-header bg-white py-3 fw-bold">Pre-Order Items &amp; Customer Info</div>
      <div class="table-responsive">
        <table class="table table-sm align-middle mb-0 small">
          <thead class="table-light"><tr><th>Product</th><th class="text-center">Qty</th><th class="text-end">Price</th><th class="text-end">Total</th></tr></thead>
          <tbody>
            <?php foreach ($items as $it): ?>
              <tr>
                <td>
                  <div class="fw-semibold"><?= e($it['product_name']) ?></div>
                  <?php if (!empty($it['product_sku'])): ?><div class="text-muted">SKU: <code><?= e($it['product_sku']) ?></code></div><?php endif; ?>
                </td>
                <td class="text-center"><?= (int)$it['quantity'] ?></td>
                <td class="text-end">৳<?= number_format((float)$it['unit_price'], 0) ?></td>
                <td class="text-end fw-semibold">৳<?= number_format((float)$it['line_total'], 0) ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <div class="card-body border-top small">
        <div class="row g-2">
          <div class="col-md-6">
            <div><strong>Customer:</strong> <?= e($order['customer_name']) ?></div>
            <div><strong>Phone:</strong> <?= e($order['customer_phone'] ?: '—') ?></div>
            <div><strong>Address:</strong> <?= e($order['shipping_address']) ?>, <?= e($order['shipping_city'] ?: '') ?></div>
          </div>
          <div class="col-md-6 text-md-end">
            <div>Order Total: <strong>৳<?= number_format($tot, 2) ?></strong></div>
            <div class="text-success">Advance Paid: <strong>৳<?= number_format($adv, 2) ?></strong></div>
            <div class="text-danger fs-6">Remaining Due: <strong>৳<?= number_format($due, 2) ?></strong></div>
          </div>
        </div>
      </div>
    </div>
  </div>

  <div class="col-lg-5">
    <!-- Partial Payment Management -->
    <div class="card border-0 shadow-sm mb-4">
      <div class="card-header bg-white py-3 fw-bold"><i class="bi bi-cash-stack text-success me-1"></i> Partial Payment (Advance / Balance)</div>
      <div class="card-body">
        <form method="post">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="update_payment">
          <div class="mb-2">
            <label class="form-label small fw-semibold">Advance Paid (BDT ৳)</label>
            <div class="input-group input-group-sm">
              <input type="number" step="0.01" min="0" name="advance_paid" id="advPaidInput" class="form-control" value="<?= e((string)$adv) ?>" <?= $canManage ? '' : 'disabled' ?>>
              <?php if ($canManage): ?>
                <button type="button" class="btn btn-outline-secondary" onclick="document.getElementById('advPaidInput').value='500'; document.getElementById('payStSelect').value='partial';">৳500 Advance</button>
              <?php endif; ?>
            </div>
          </div>
          <div class="mb-3">
            <label class="form-label small fw-semibold">Payment Status</label>
            <select name="payment_status" id="payStSelect" class="form-select form-select-sm" <?= $canManage ? '' : 'disabled' ?>>
              <?php foreach (['unpaid' => 'Unpaid', 'partial' => 'Partial (Advance Paid)', 'paid' => 'Paid in Full', 'refunded' => 'Refunded'] as $pk => $pl): ?>
                <option value="<?= e($pk) ?>" <?= $order['payment_status'] === $pk ? 'selected' : '' ?>><?= e($pl) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <?php if ($canManage): ?>
            <button type="submit" class="btn btn-success btn-sm w-100">Update Payment Status</button>
          <?php endif; ?>
        </form>
      </div>
    </div>

    <!-- Extended Pre-Order Tracking & Fulfillment -->
    <div class="card border-0 shadow-sm">
      <div class="card-header bg-white py-3 fw-bold"><i class="bi bi-truck text-primary me-1"></i> Pre-Order Tracking &amp; Fulfillment</div>
      <div class="card-body">
        <form method="post">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="update_tracking">
          <div class="mb-2">
            <label class="form-label small fw-semibold">Pre-Order Stage (Customer Timeline)</label>
            <select name="preorder_stage" class="form-select form-select-sm" <?= $canManage ? '' : 'disabled' ?>>
              <?php foreach ($stages as $sk => $sm): ?>
                <option value="<?= e($sk) ?>" <?= $curStage === $sk ? 'selected' : '' ?>><?= e($sm['label']) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="mb-2">
            <label class="form-label small fw-semibold">Standard Order Status</label>
            <select name="status" class="form-select form-select-sm" <?= $canManage ? '' : 'disabled' ?>>
              <?php foreach (['pending', 'processing', 'shipped', 'completed', 'cancelled'] as $os): ?>
                <option value="<?= e($os) ?>" <?= $order['status'] === $os ? 'selected' : '' ?>><?= e(ucfirst($os)) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="row g-2 mb-2">
            <div class="col-6">
              <label class="form-label small fw-semibold">Courier</label>
              <input type="text" name="courier" class="form-control form-control-sm" value="<?= e($order['courier'] ?? '') ?>" placeholder="Steadfast / Pathao">
            </div>
            <div class="col-6">
              <label class="form-label small fw-semibold">Tracking Number</label>
              <input type="text" name="tracking_number" class="form-control form-control-sm" value="<?= e($order['tracking_number'] ?? '') ?>">
            </div>
          </div>
          <div class="mb-2">
            <label class="form-label small fw-semibold">Estimated Arrival / Delivery (ETA)</label>
            <input type="date" name="preorder_eta" class="form-control form-control-sm" value="<?= e($order['preorder_eta'] ?? '') ?>">
          </div>
          <div class="mb-3">
            <label class="form-label small fw-semibold">Customer Tracking Note</label>
            <textarea name="preorder_note" class="form-control form-control-sm" rows="2" placeholder="e.g. Dispatched from Guangzhou warehouse, arriving Dhaka in 5 days."><?= e($order['preorder_note'] ?? '') ?></textarea>
          </div>
          <?php if ($canManage): ?>
            <button type="submit" class="btn btn-primary btn-sm w-100">Save Pre-Order Tracking</button>
          <?php endif; ?>
        </form>
      </div>
    </div>
  </div>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
