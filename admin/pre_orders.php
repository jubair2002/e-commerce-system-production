<?php
require_once __DIR__ . '/includes/auth.php';
require_permission('orders.view', 'orders.manage');

$pageTitle = 'Pre-Orders';
$pdo       = db();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_permission('orders.manage');
    require_csrf();
    $action = $_POST['action'] ?? '';
    if ($action === 'update_status') {
        $oid = (int)($_POST['order_id'] ?? 0);
        $newStatus = trim((string)($_POST['status'] ?? ''));
        $allowed = ['pending', 'processing', 'shipped', 'completed', 'cancelled'];
        if ($oid > 0 && in_array($newStatus, $allowed, true)) {
            $pdo->prepare("UPDATE orders SET status = ?, updated_at = NOW() WHERE id = ?")->execute([$newStatus, $oid]);
            log_activity('preorder.status', "Updated pre-order #{$oid} status to {$newStatus}");
            flash('success', "Pre-order status updated to " . ucfirst($newStatus) . ".");
        }
        admin_redirect('pre_orders.php' . (!empty($_GET['status']) ? '?status=' . urlencode($_GET['status']) : ''));
    }
}

$statusFilter = trim((string)($_GET['status'] ?? ''));
$q            = trim((string)($_GET['q'] ?? ''));
$allowed      = ['pending', 'processing', 'shipped', 'completed', 'cancelled'];

$where = [
    "EXISTS (SELECT 1 FROM order_items oi JOIN products p ON p.id = oi.product_id WHERE oi.order_id = o.id AND p.is_preorder = 1)"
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
             FROM order_items oi WHERE oi.order_id = o.id) AS items_summary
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
         WHERE EXISTS (SELECT 1 FROM order_items oi JOIN products p ON p.id = oi.product_id WHERE oi.order_id = o.id AND p.is_preorder = 1)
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

include __DIR__ . '/includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-2">
  <div>
    <h4 class="fw-bold mb-1">Pre-Orders</h4>
    <div class="text-muted small">Manage and fulfill customer pre-orders (products marked Pre-Order) from confirmation to delivery.</div>
  </div>
  <a href="<?= e(admin_url('orders.php')) ?>" class="btn btn-outline-secondary btn-sm">
    <i class="bi bi-receipt me-1"></i> All Regular Orders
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
          <th class="text-end">Total</th>
          <th class="text-center">Status</th>
          <th>Date</th>
          <th class="text-end">Fulfill</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($preOrders as $po): ?>
          <tr>
            <td><a href="<?= e(admin_url('order_view.php?id=' . (int)$po['id'])) ?>" class="fw-bold text-decoration-none font-monospace"><?= e($po['order_number']) ?></a></td>
            <td>
              <div class="fw-semibold"><?= e($po['customer_name']) ?></div>
              <div class="text-muted" style="font-size:0.72rem;"><?= e($po['customer_phone'] ?: $po['customer_email']) ?></div>
            </td>
            <td class="text-muted" style="max-width:280px;"><?= e($po['items_summary'] ?? '—') ?></td>
            <td class="text-end fw-semibold">৳<?= number_format((float)$po['total'], 0) ?></td>
            <td class="text-center">
              <span class="badge <?= $badgeMap[$po['status']] ?? 'bg-secondary' ?>"><?= e(ucfirst($po['status'])) ?></span>
            </td>
            <td class="text-muted"><?= e(date('M j, Y H:i', strtotime($po['created_at']))) ?></td>
            <td class="text-end text-nowrap">
              <a href="<?= e(admin_url('order_view.php?id=' . (int)$po['id'])) ?>" class="btn btn-sm btn-primary py-0 px-2">
                Fulfill / View
              </a>
            </td>
          </tr>
        <?php endforeach; ?>
        <?php if (empty($preOrders)): ?>
          <tr><td colspan="7" class="text-center text-muted py-4">No pre-orders found.</td></tr>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
