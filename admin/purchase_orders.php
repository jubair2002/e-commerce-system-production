<?php
require_once __DIR__ . '/includes/auth.php';
require_permission('sourcing.view', 'sourcing.manage');
require_once dirname(__DIR__) . '/includes/sourcing.php';

sourcing_ensure_tables();
$pdo       = db();
$adminId   = (int)(current_user()['id'] ?? 0);
$canManage = has_permission('sourcing.manage') || has_role('admin');
$statuses  = sourcing_po_statuses();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_permission('sourcing.manage');
    require_csrf();
    if (($_POST['action'] ?? '') === 'create_po') {
        $supId  = (int)($_POST['supplier_id'] ?? 0);
        $date   = trim((string)($_POST['order_date'] ?? date('Y-m-d')));
        $rate   = max(0.01, (float)($_POST['exchange_rate'] ?? 19));
        $domShp = max(0, (float)($_POST['domestic_shipping_rmb'] ?? 0));
        $ref    = trim((string)($_POST['supplier_order_ref'] ?? ''));
        $notes  = trim((string)($_POST['notes'] ?? ''));
        $poNum  = sourcing_next_po_number();

        if ($supId <= 0) {
            flash('danger', 'Please select a supplier.');
            admin_redirect('purchase_orders.php');
        }
        $pdo->prepare(
            "INSERT INTO purchase_orders (po_number, supplier_id, order_date, exchange_rate, domestic_shipping_rmb, supplier_order_ref, status, notes, created_by)
             VALUES (?, ?, ?, ?, ?, ?, 'ordered', ?, ?)"
        )->execute([$poNum, $supId, $date ?: date('Y-m-d'), $rate, $domShp, $ref ?: null, $notes ?: null, $adminId ?: null]);
        $newId = (int)$pdo->lastInsertId();
        sourcing_recalculate_po($newId);
        log_activity('po.create', "Created purchase order {$poNum}");
        flash('success', "Purchase order {$poNum} created. Add line items below.");
        admin_redirect('purchase_order_view.php?id=' . $newId);
    }
}

$supFilter = (int)($_GET['supplier_id'] ?? 0);
$stFilter  = trim((string)($_GET['status'] ?? ''));
$where = [];
$params = [];
if ($supFilter > 0) { $where[] = 'po.supplier_id = ?'; $params[] = $supFilter; }
if ($stFilter !== '' && isset($statuses[$stFilter])) { $where[] = 'po.status = ?'; $params[] = $stFilter; }
$sqlWhere = $where ? ('WHERE ' . implode(' AND ', $where)) : '';

$st = $pdo->prepare(
    "SELECT po.*, s.name AS supplier_name,
            (SELECT COUNT(*) FROM purchase_order_items poi WHERE poi.po_id = po.id) AS item_count
     FROM purchase_orders po
     JOIN suppliers s ON s.id = po.supplier_id
     {$sqlWhere}
     ORDER BY po.id DESC LIMIT 100"
);
$st->execute($params);
$orders = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
$suppliers = $pdo->query("SELECT id, name FROM suppliers WHERE status = 'active' ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC) ?: [];

$pageTitle = 'Purchase Orders';
$showPageTitle = false; // page renders its own heading block
include __DIR__ . '/includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-2">
  <div>
    <h4 class="fw-bold mb-1">Procurement &amp; Purchase Orders</h4>
    <div class="text-muted small">Track Chinese supplier purchases in RMB &amp; BDT, domestic freight, and payment status.</div>
  </div>
  <div class="d-flex gap-2">
    <a href="<?= e(admin_url('suppliers.php')) ?>" class="btn btn-outline-secondary btn-sm">
      <i class="bi bi-building me-1"></i> Suppliers
    </a>
    <?php if ($canManage): ?>
      <button type="button" class="btn btn-primary btn-sm" data-bs-toggle="modal" data-bs-target="#newPoModal">
        <i class="bi bi-plus-lg me-1"></i> New Purchase Order
      </button>
    <?php endif; ?>
  </div>
</div>

<div class="card border-0 shadow-sm">
  <div class="table-responsive">
    <table class="table table-hover align-middle mb-0 small">
      <thead class="table-light">
        <tr>
          <th>PO #</th>
          <th>Supplier</th>
          <th>Order Date</th>
          <th class="text-center">Items</th>
          <th class="text-end">Total RMB</th>
          <th class="text-end">Total BDT</th>
          <th class="text-center">Payment</th>
          <th class="text-center">Status</th>
          <th class="text-end">Action</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($orders as $o): $sm = $statuses[$o['status']] ?? ['label' => $o['status'], 'class' => 'bg-secondary']; ?>
          <tr>
            <td><a href="<?= e(admin_url('purchase_order_view.php?id=' . (int)$o['id'])) ?>" class="fw-bold text-decoration-none font-monospace"><?= e($o['po_number']) ?></a></td>
            <td><?= e($o['supplier_name']) ?></td>
            <td class="text-muted"><?= e($o['order_date']) ?></td>
            <td class="text-center"><span class="badge bg-secondary-subtle text-dark"><?= (int)$o['item_count'] ?></span></td>
            <td class="text-end">¥<?= number_format((float)$o['total_rmb'], 2) ?></td>
            <td class="text-end fw-semibold">৳<?= number_format((float)$o['total_bdt'], 0) ?></td>
            <td class="text-center">
              <span class="badge <?= $o['payment_status'] === 'paid' ? 'bg-success' : ($o['payment_status'] === 'partial' ? 'bg-warning text-dark' : 'bg-secondary') ?>">
                <?= e(ucfirst($o['payment_status'])) ?>
              </span>
            </td>
            <td class="text-center"><span class="badge <?= e($sm['class']) ?>"><?= e($sm['label']) ?></span></td>
            <td class="text-end">
              <a href="<?= e(admin_url('purchase_order_view.php?id=' . (int)$o['id'])) ?>" class="btn btn-sm btn-outline-primary py-0 px-2">Open</a>
            </td>
          </tr>
        <?php endforeach; ?>
        <?php if (empty($orders)): ?>
          <tr><td colspan="9" class="text-center text-muted py-4">No purchase orders yet.</td></tr>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<!-- New PO Modal -->
<div class="modal fade" id="newPoModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog">
    <form method="post" class="modal-content">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="create_po">
      <div class="modal-header">
        <h5 class="modal-title fw-bold">Create Purchase Order</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
      </div>
      <div class="modal-body">
        <div class="mb-3">
          <label class="form-label fw-semibold">Supplier <span class="text-danger">*</span></label>
          <select name="supplier_id" class="form-select" required>
            <option value="">-- Select Supplier --</option>
            <?php foreach ($suppliers as $sup): ?>
              <option value="<?= (int)$sup['id'] ?>"><?= e($sup['name']) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="row g-3 mb-3">
          <div class="col-6">
            <label class="form-label fw-semibold">Order Date</label>
            <input type="date" name="order_date" class="form-control" value="<?= date('Y-m-d') ?>" required>
          </div>
          <div class="col-6">
            <label class="form-label fw-semibold">Exchange Rate (1 RMB = BDT)</label>
            <input type="number" step="0.01" min="0.01" name="exchange_rate" class="form-control" value="19.00" required>
          </div>
        </div>
        <div class="row g-3 mb-3">
          <div class="col-6">
            <label class="form-label fw-semibold">China Domestic Shipping (RMB)</label>
            <input type="number" step="0.01" min="0" name="domestic_shipping_rmb" class="form-control" value="0.00">
          </div>
          <div class="col-6">
            <label class="form-label fw-semibold">Supplier Order Ref</label>
            <input type="text" name="supplier_order_ref" class="form-control" placeholder="1688 / Taobao order ID">
          </div>
        </div>
        <div class="mb-2">
          <label class="form-label fw-semibold">Notes</label>
          <textarea name="notes" class="form-control" rows="2"></textarea>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
        <button type="submit" class="btn btn-primary">Create PO</button>
      </div>
    </form>
  </div>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
