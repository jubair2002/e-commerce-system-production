<?php
/**
 * Seller Portal Orders List (own vendor_orders only, ZERO customer PII).
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';

$sellerUser = vendor_require_login();
$scope = vendor_scoped();
$vid = $scope->forVendor();
$pdo = db();

$statusFilter = trim((string)($_GET['status'] ?? ''));
$search = trim((string)($_GET['q'] ?? ''));

$where = ['vo.vendor_id = :vid'];
$params = [':vid' => $vid];
if (in_array($statusFilter, ['pending', 'accepted', 'packed', 'handed_over', 'delivered', 'cancelled'], true)) {
    $where[] = 'vo.fulfillment_status = :st';
    $params[':st'] = $statusFilter;
}
if ($search !== '') {
    $where[] = 'o.order_number LIKE :q';
    $params[':q'] = '%' . $search . '%';
}

$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = 25;
$offset = ($page - 1) * $perPage;
$cntStmt = $pdo->prepare('SELECT COUNT(*) FROM vendor_orders vo INNER JOIN orders o ON o.id = vo.order_id WHERE ' . implode(' AND ', $where));
$cntStmt->execute($params);
$totalOrders = (int)$cntStmt->fetchColumn();
$totalPages = max(1, (int)ceil($totalOrders / $perPage));

// Strict column projection: order number and vendor sub-order totals only (no buyer contact or address fields)
$sql = "SELECT vo.id, vo.order_id, vo.subtotal, vo.allocated_discount, vo.commission_amount, vo.net_payable,
               vo.fulfillment_status, vo.accepted_at, vo.packed_at, vo.handed_over_at, vo.received_at, vo.delivered_at, vo.created_at,
               o.order_number,
               (SELECT COALESCE(SUM(oi.quantity), 0) FROM order_items oi WHERE oi.vendor_order_id = vo.id) AS total_qty
        FROM vendor_orders vo
        INNER JOIN orders o ON o.id = vo.order_id
        WHERE " . implode(' AND ', $where) . "
        ORDER BY vo.id DESC
        LIMIT {$perPage} OFFSET {$offset}";
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$orders = $stmt->fetchAll(PDO::FETCH_ASSOC);

$pageTitle = t('orders.title');
require_once __DIR__ . '/includes/header.php';
?>
<div class="d-flex justify-content-between align-items-center mb-3">
  <h1 class="h4 mb-0"><?= e(t('orders.title')) ?></h1>
</div>

<div class="card border-0 shadow-sm mb-3">
  <div class="card-body py-2">
    <form method="get" class="row g-2 align-items-center">
      <div class="col-md-4">
        <input type="text" name="q" value="<?= e($search) ?>" class="form-control form-control-sm" placeholder="Search order number...">
      </div>
      <div class="col-md-3">
        <select name="status" class="form-select form-select-sm">
          <option value="">All Statuses</option>
          <?php foreach (['pending', 'accepted', 'packed', 'handed_over', 'delivered', 'cancelled'] as $st): ?>
            <option value="<?= $st ?>" <?= $statusFilter === $st ? 'selected' : '' ?>><?= ucwords(str_replace('_', ' ', $st)) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="col-auto">
        <button type="submit" class="btn btn-sm btn-secondary"><?= e(t('common.filter')) ?></button>
        <a href="<?= e(vendor_url('orders.php')) ?>" class="btn btn-sm btn-link"><?= e(t('common.reset')) ?></a>
      </div>
    </form>
  </div>
</div>

<div class="card border-0 shadow-sm">
  <div class="table-responsive">
    <table class="table table-hover align-middle mb-0">
      <thead class="table-light">
        <tr>
          <th>Order #</th>
          <th class="text-end">Items</th>
          <th class="text-end">Subtotal</th>
          <th class="text-end">Commission</th>
          <th class="text-end">Net</th>
          <th>Status</th>
          <th><?= e(t('common.created_at')) ?></th>
          <th class="text-end"><?= e(t('common.actions')) ?></th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($orders)): ?>
          <tr><td colspan="8" class="text-center text-muted py-4">No orders yet.</td></tr>
        <?php else: ?>
          <?php foreach ($orders as $o): ?>
            <tr>
              <td class="fw-semibold"><code><?= e($o['order_number']) ?></code></td>
              <td class="text-end"><?= (int)$o['total_qty'] ?></td>
              <td class="text-end"><?= number_format((float)$o['subtotal'], 2) ?></td>
              <td class="text-end"><?= number_format((float)$o['commission_amount'], 2) ?></td>
              <td class="text-end fw-semibold"><?= number_format((float)$o['net_payable'], 2) ?></td>
              <td><span class="badge text-bg-secondary"><?= e(ucwords(str_replace('_', ' ', $o['fulfillment_status']))) ?></span></td>
              <td class="small text-muted"><?= e($o['created_at']) ?></td>
              <td class="text-end">
                <a href="<?= e(vendor_url('order_view.php?id=' . (int)$o['id'])) ?>" class="btn btn-sm btn-outline-primary">View</a>
              </td>
            </tr>
          <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>
<?php require_once __DIR__ . '/includes/footer.php'; ?>
