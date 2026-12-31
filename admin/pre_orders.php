<?php
require_once __DIR__ . '/includes/auth.php';
require_permission('orders.view', 'orders.manage');

preorder_ensure_columns();
$pageTitle = 'Pre-Orders';
$pdo       = db();
$stages    = preorder_stages();

$statusFilter = trim((string)($_GET['status'] ?? ''));
$q            = trim((string)($_GET['q'] ?? ''));
$allowed      = ['pending', 'processing', 'shipped', 'completed', 'cancelled'];

$where = [
    'o.is_preorder = 1'
];
$params = [];

if ($statusFilter !== '' && in_array($statusFilter, $allowed, true)) {
    $where[]  = 'o.status = ?';
    $params[] = $statusFilter;
}
if ($q !== '') {
    $where[]  = '(o.order_number LIKE ? OR o.customer_name LIKE ? OR o.customer_phone LIKE ? OR o.customer_email LIKE ?)';
    $params[] = "%{$q}%";
    $params[] = "%{$q}%";
    $params[] = "%{$q}%";
    $params[] = "%{$q}%";
}

$sqlWhere = implode(' AND ', $where);
$st = $pdo->prepare(
    "SELECT o.*,
            (SELECT GROUP_CONCAT(CONCAT(oi.product_name, ' (x', oi.quantity, ')') SEPARATOR ', ')
             FROM order_items oi WHERE oi.order_id = o.id) AS items_summary,
            (SELECT SUM(oi.quantity) FROM order_items oi WHERE oi.order_id = o.id) AS units,
            (SELECT -SUM(m.change_qty) FROM inventory_movements m WHERE m.order_id = o.id AND m.reason = 'order') AS units_reserved
     FROM orders o
     WHERE {$sqlWhere}
     ORDER BY o.id DESC
     LIMIT 150"
);
$st->execute($params);
$preOrders = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];

$counts = ['all' => 0];
foreach ($allowed as $s) $counts[$s] = 0;
try {
    $cRows = $pdo->query(
        "SELECT o.status, COUNT(*) AS cnt
         FROM orders o
         WHERE o.is_preorder = 1
         GROUP BY o.status"
    )->fetchAll(PDO::FETCH_ASSOC) ?: [];
    foreach ($cRows as $cr) {
        $counts[$cr['status']] = (int)$cr['cnt'];
        $counts['all'] += (int)$cr['cnt'];
    }
} catch (Throwable $e) {}

$badgeMap = [
    'pending'    => 'bg-warning text-dark',
    'processing' => 'bg-info text-dark',
    'shipped'    => 'bg-primary',
    'completed'  => 'bg-success',
    'cancelled'  => 'bg-danger',
];

$showPageTitle = false; // page renders its own heading block

include __DIR__ . '/includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-2">
  <div>
    <h4 class="fw-bold mb-1">Pre-Orders</h4>
    <div class="text-muted small">Dedicated fulfillment for pre-orders: <?= PREORDER_ADVANCE_PERCENT ?>% advance payments, units reserved from new stock, sourcing stages, and tracking updates.</div>
  </div>
  <a href="<?= e(admin_url('orders.php?order_type=regular')) ?>" class="btn btn-outline-secondary btn-sm">
    <i class="bi bi-receipt me-1"></i> Regular Orders
  </a>
</div>

<ul class="nav nav-pills mb-3 gap-1 small">
  <li class="nav-item">
    <a class="nav-link py-1 px-3 <?= $statusFilter === '' ? 'active' : 'bg-white border text-dark' ?>" href="<?= e(admin_url('pre_orders.php')) ?>">
      All <span class="badge bg-secondary ms-1"><?= $counts['all'] ?></span>
    </a>
  </li>
  <?php foreach ($allowed as $stKey): ?>
    <li class="nav-item">
      <a class="nav-link py-1 px-3 <?= $statusFilter === $stKey ? 'active' : 'bg-white border text-dark' ?>" href="<?= e(admin_url('pre_orders.php?status=' . $stKey)) ?>">
        <?= e(ucfirst($stKey)) ?> <span class="badge bg-secondary ms-1"><?= $counts[$stKey] ?></span>
      </a>
    </li>
  <?php endforeach; ?>
</ul>

<div class="card border-0 shadow-sm mb-3">
  <div class="card-body py-2">
    <form method="get" class="row g-2 align-items-center">
      <?php if ($statusFilter !== ''): ?><input type="hidden" name="status" value="<?= e($statusFilter) ?>"><?php endif; ?>
      <div class="col-md-5">
        <input type="text" name="q" class="form-control form-control-sm" value="<?= e($q) ?>" placeholder="Search order #, customer name, phone, or email...">
      </div>
      <div class="col-auto">
        <button type="submit" class="btn btn-sm btn-outline-primary">Search</button>
        <?php if ($q !== ''): ?><a href="<?= e(admin_url('pre_orders.php')) ?>" class="btn btn-sm btn-link">Reset</a><?php endif; ?>
      </div>
    </form>
  </div>
</div>

<div class="card border-0 shadow-sm">
  <div class="table-responsive">
    <table class="table table-hover align-middle mb-0 small">
      <thead class="table-light">
        <tr>
          <th>Order #</th>
          <th>Customer</th>
          <th>Pre-Order Items</th>
          <th class="text-end">Total / Advance / Due</th>
          <th class="text-center">Payment</th>
          <th class="text-center">Pre-Order Stage</th>
          <th class="text-center">Order Status</th>
          <th class="text-end">Fulfill</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($preOrders as $po):
          $adv = (float)($po['advance_paid'] ?? 0);
          $tot = (float)$po['total'];
          $due = order_amount_due($po);
          $stgKey = $po['preorder_stage'] ?: 'awaiting_advance';
          $stgMeta = $stages[$stgKey] ?? ['label' => ucfirst(str_replace('_', ' ', $stgKey)), 'badge' => 'bg-secondary'];
        ?>
          <tr>
            <td>
              <a href="<?= e(admin_url('pre_order_view.php?id=' . (int)$po['id'])) ?>" class="fw-bold text-decoration-none font-monospace"><?= e($po['order_number']) ?></a>
              <?php if (!empty($po['preorder_eta'])): ?><div class="text-muted" style="font-size:0.7rem;">ETA: <?= e($po['preorder_eta']) ?></div><?php endif; ?>
            </td>
            <td>
              <div class="fw-semibold"><?= e($po['customer_name']) ?></div>
              <div class="text-muted" style="font-size:0.72rem;"><?= e($po['customer_phone'] ?: $po['customer_email']) ?></div>
            </td>
            <td class="text-muted" style="max-width:240px;">
              <?= e($po['items_summary'] ?? '—') ?>
              <?php if (in_array($po['status'], ['pending', 'processing'], true)): $has = (int)$po['units_reserved']; ?>
                <div style="font-size:0.72rem;" class="<?= $has >= (int)$po['units'] ? 'text-success fw-semibold' : '' ?>"><?= $has ?> of <?= (int)$po['units'] ?> unit(s) reserved</div>
              <?php endif; ?>
            </td>
            <td class="text-end text-nowrap">
              <div class="fw-bold">৳<?= number_format($tot, 0) ?></div>
              <div class="text-muted" style="font-size:0.72rem;">Advance: ৳<?= number_format($adv, 0) ?><?= (float)$po['advance_required'] > 0 ? ' of ৳' . number_format((float)$po['advance_required'], 0) : '' ?> · Due: ৳<?= number_format($due, 0) ?></div>
            </td>
            <td class="text-center">
              <span class="badge <?= $po['payment_status'] === 'paid' ? 'bg-success' : ($po['payment_status'] === 'partial' ? 'bg-info text-dark' : ($po['payment_status'] === 'refunded' ? 'bg-danger' : 'bg-warning text-dark')) ?>">
                <?= e(ucfirst($po['payment_status'])) ?>
              </span>
            </td>
            <td class="text-center"><span class="badge <?= e($stgMeta['badge']) ?>"><?= e($stgMeta['label']) ?></span></td>
            <td class="text-center">
              <span class="badge <?= $badgeMap[$po['status']] ?? 'bg-secondary' ?>"><?= e(ucfirst($po['status'])) ?></span>
            </td>
            <td class="text-end text-nowrap">
              <a href="<?= e(admin_url('pre_order_view.php?id=' . (int)$po['id'])) ?>" class="btn btn-sm btn-primary py-0 px-2">
                Fulfill / Manage
              </a>
            </td>
          </tr>
        <?php endforeach; ?>
        <?php if (empty($preOrders)): ?>
          <tr><td colspan="8" class="text-center text-muted py-4">No pre-orders found.</td></tr>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
