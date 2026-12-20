<?php
require_once __DIR__ . '/includes/auth.php';
require_permission('vendors.view', 'orders.view');

$pageTitle = 'Vendor Sub-Orders';
$pdo = db();

$vendorId = (int)($_GET['vendor_id'] ?? 0);
$status = trim((string)($_GET['status'] ?? ''));

$where = [];
$params = [];
if ($vendorId > 0) {
    $where[] = 'vo.vendor_id = :vid';
    $params[':vid'] = $vendorId;
}
if (in_array($status, ['pending', 'accepted', 'packed', 'handed_over', 'delivered', 'cancelled'], true)) {
    $where[] = 'vo.fulfillment_status = :st';
    $params[':st'] = $status;
}
$whereSql = $where ? ('WHERE ' . implode(' AND ', $where)) : '';

$stmt = $pdo->prepare(
    "SELECT vo.*, o.order_number, o.status AS parent_status, v.name AS vendor_name
     FROM vendor_orders vo
     INNER JOIN orders o ON o.id = vo.order_id
     INNER JOIN vendors v ON v.id = vo.vendor_id
     {$whereSql}
     ORDER BY vo.id DESC
     LIMIT 200"
);
$stmt->execute($params);
$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
$vendors = $pdo->query('SELECT id, name FROM vendors ORDER BY name ASC')->fetchAll(PDO::FETCH_ASSOC);

$showPageTitle = false; // page renders its own heading block

require_once __DIR__ . '/includes/header.php';
?>
<div class="d-flex justify-content-between align-items-center mb-3">
  <h1 class="h4 mb-0">Vendor Sub-Orders</h1>
</div>

<div class="card border-0 shadow-sm mb-3">
  <div class="card-body py-2">
    <form method="get" class="row g-2 align-items-center">
      <div class="col-md-4">
        <select name="vendor_id" class="form-select form-select-sm">
          <option value="0">All Vendors</option>
          <?php foreach ($vendors as $v): ?>
            <option value="<?= (int)$v['id'] ?>" <?= $vendorId === (int)$v['id'] ? 'selected' : '' ?>><?= e($v['name']) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="col-md-3">
        <select name="status" class="form-select form-select-sm">
          <option value="">All Statuses</option>
          <?php foreach (['pending', 'accepted', 'packed', 'handed_over', 'delivered', 'cancelled'] as $st): ?>
            <option value="<?= $st ?>" <?= $status === $st ? 'selected' : '' ?>><?= ucwords(str_replace('_', ' ', $st)) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="col-auto">
        <button type="submit" class="btn btn-sm btn-secondary">Filter</button>
        <a href="<?= e(admin_url('vendor_orders.php')) ?>" class="btn btn-sm btn-link">Reset</a>
      </div>
    </form>
  </div>
</div>

<div class="card border-0 shadow-sm">
  <div class="table-responsive">
    <table class="table table-hover align-middle mb-0">
      <thead class="table-light">
        <tr><th>Order #</th><th>Vendor</th><th>Sub-Order Status</th><th>Parent Status</th><th class="text-end">Subtotal</th><th class="text-end">Commission</th><th class="text-end">Net</th><th>Received</th></tr>
      </thead>
      <tbody>
        <?php if (empty($rows)): ?>
          <tr><td colspan="8" class="text-center text-muted py-4">No vendor orders found.</td></tr>
        <?php else: ?>
          <?php foreach ($rows as $r): ?>
            <tr>
              <td><a href="<?= e(admin_url('order_view.php?id=' . (int)$r['order_id'])) ?>"><code><?= e($r['order_number']) ?></code></a></td>
              <td><?= e($r['vendor_name']) ?></td>
              <td><span class="badge text-bg-secondary"><?= e($r['fulfillment_status']) ?></span></td>
              <td><span class="badge text-bg-light border text-dark"><?= e($r['parent_status']) ?></span></td>
              <td class="text-end"><?= number_format((float)$r['subtotal'], 2) ?></td>
              <td class="text-end"><?= number_format((float)$r['commission_amount'], 2) ?></td>
              <td class="text-end fw-semibold"><?= number_format((float)$r['net_payable'], 2) ?></td>
              <td><?= $r['received_at'] ? '<span class="badge text-bg-success">Yes</span>' : '<span class="text-muted small">Pending</span>' ?></td>
            </tr>
          <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>
<?php require_once __DIR__ . '/includes/footer.php'; ?>
