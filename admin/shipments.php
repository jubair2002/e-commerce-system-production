<?php
require_once __DIR__ . '/includes/auth.php';
require_permission('shipments.view', 'shipments.manage');
require_once dirname(__DIR__) . '/includes/shipments.php';

shipments_ensure_tables();
$pdo       = db();
$adminId   = (int)(current_user()['id'] ?? 0);
$canManage = has_permission('shipments.manage') || has_role('admin');
$statuses  = shipments_statuses();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_permission('shipments.manage');
    require_csrf();
    if (($_POST['action'] ?? '') === 'create_shipment') {
        $code  = shipments_next_code();
        $fwd   = trim((string)($_POST['freight_forwarder'] ?? ''));
        $trk   = trim((string)($_POST['tracking_ref'] ?? ''));
        $orig  = trim((string)($_POST['origin_warehouse'] ?? 'Guangzhou Warehouse'));
        $dest  = trim((string)($_POST['destination_warehouse'] ?? 'Dhaka Warehouse'));
        $eta   = trim((string)($_POST['eta_date'] ?? '')) ?: null;
        $alloc = in_array($_POST['allocation_method'] ?? '', ['weight', 'volume', 'quantity', 'manual'], true) ? $_POST['allocation_method'] : 'quantity';
        $notes = trim((string)($_POST['notes'] ?? ''));

        $pdo->prepare(
            "INSERT INTO shipments (shipment_code, freight_forwarder, tracking_ref, origin_warehouse, destination_warehouse, eta_date, allocation_method, notes, created_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)"
        )->execute([$code, $fwd ?: null, $trk ?: null, $orig, $dest, $eta, $alloc, $notes ?: null, $adminId ?: null]);
        $newId = (int)$pdo->lastInsertId();
        log_activity('shipment.create', "Created shipment batch {$code}");
        flash('success', "Shipment {$code} created.");
        admin_redirect('shipment_view.php?id=' . $newId);
    }
}

$shipments = $pdo->query(
    "SELECT s.*,
            (SELECT COUNT(*) FROM shipment_items si WHERE si.shipment_id = s.id) AS item_count,
            (SELECT COALESCE(SUM(se.amount_bdt), 0) FROM shipment_expenses se WHERE se.shipment_id = s.id) AS total_expense_bdt
     FROM shipments s
     ORDER BY s.id DESC LIMIT 100"
)->fetchAll(PDO::FETCH_ASSOC) ?: [];

$pageTitle = 'China Shipments';
$showPageTitle = false; // page renders its own heading block
include __DIR__ . '/includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-2">
  <div>
    <h4 class="fw-bold mb-1">China Shipments &amp; Consolidated Cargo</h4>
    <div class="text-muted small">Track consolidated cargo batches, freight &amp; customs expenses, landed cost allocation, and Bangladesh warehouse receiving.</div>
  </div>
  <?php if ($canManage): ?>
    <button type="button" class="btn btn-primary btn-sm" data-bs-toggle="modal" data-bs-target="#newShipmentModal">
      <i class="bi bi-plus-lg me-1"></i> New Shipment Batch
    </button>
  <?php endif; ?>
</div>

<div class="card border-0 shadow-sm">
  <div class="table-responsive">
    <table class="table table-hover align-middle mb-0 small">
      <thead class="table-light">
        <tr>
          <th>Shipment #</th>
          <th>Forwarder / Tracking</th>
          <th>Route</th>
          <th class="text-center">Items</th>
          <th class="text-end">Expenses (BDT)</th>
          <th class="text-center">ETA</th>
          <th class="text-center">Status</th>
          <th class="text-end">Action</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($shipments as $s): $sm = $statuses[$s['status']] ?? ['label' => $s['status'], 'class' => 'bg-secondary']; ?>
          <tr>
            <td><a href="<?= e(admin_url('shipment_view.php?id=' . (int)$s['id'])) ?>" class="fw-bold text-decoration-none font-monospace"><?= e($s['shipment_code']) ?></a></td>
            <td>
              <div><?= e($s['freight_forwarder'] ?: '—') ?></div>
              <?php if ($s['tracking_ref']): ?><div class="text-muted font-monospace" style="font-size: 0.72rem;"><?= e($s['tracking_ref']) ?></div><?php endif; ?>
            </td>
            <td class="text-muted"><?= e($s['origin_warehouse']) ?> &rarr; <?= e($s['destination_warehouse']) ?></td>
            <td class="text-center"><span class="badge bg-secondary-subtle text-dark"><?= (int)$s['item_count'] ?></span></td>
            <td class="text-end fw-semibold">৳<?= number_format((float)$s['total_expense_bdt'], 0) ?></td>
            <td class="text-center text-muted"><?= e($s['eta_date'] ?: '—') ?></td>
            <td class="text-center"><span class="badge <?= e($sm['class']) ?>"><?= e($sm['label']) ?></span></td>
            <td class="text-end">
              <a href="<?= e(admin_url('shipment_view.php?id=' . (int)$s['id'])) ?>" class="btn btn-sm btn-outline-primary py-0 px-2">Manage</a>
            </td>
          </tr>
        <?php endforeach; ?>
        <?php if (empty($shipments)): ?>
          <tr><td colspan="8" class="text-center text-muted py-4">No shipments created yet.</td></tr>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<!-- New Shipment Modal -->
<div class="modal fade" id="newShipmentModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog">
    <form method="post" class="modal-content">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="create_shipment">
      <div class="modal-header">
        <h5 class="modal-title fw-bold">Create Shipment Batch</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
      </div>
      <div class="modal-body">
        <div class="row g-3 mb-3">
          <div class="col-6">
            <label class="form-label fw-semibold">Freight Forwarder</label>
            <input type="text" name="freight_forwarder" class="form-control" placeholder="e.g. MoveOn / SkyCargo">
          </div>
          <div class="col-6">
            <label class="form-label fw-semibold">Tracking / AWB</label>
            <input type="text" name="tracking_ref" class="form-control">
          </div>
        </div>
        <div class="row g-3 mb-3">
          <div class="col-6">
            <label class="form-label fw-semibold">Origin Warehouse</label>
            <input type="text" name="origin_warehouse" class="form-control" value="Guangzhou Warehouse">
          </div>
          <div class="col-6">
            <label class="form-label fw-semibold">Destination Warehouse</label>
            <input type="text" name="destination_warehouse" class="form-control" value="Dhaka Warehouse">
          </div>
        </div>
        <div class="row g-3 mb-3">
          <div class="col-6">
            <label class="form-label fw-semibold">ETA Date</label>
            <input type="date" name="eta_date" class="form-control">
          </div>
          <div class="col-6">
            <label class="form-label fw-semibold">Cost Allocation Method</label>
            <select name="allocation_method" class="form-select">
              <option value="quantity">By Quantity</option>
              <option value="weight">By Weight (kg)</option>
              <option value="volume">By Volume (CBM)</option>
              <option value="manual">Manual</option>
            </select>
          </div>
        </div>
        <div class="mb-2">
          <label class="form-label fw-semibold">Notes</label>
          <textarea name="notes" class="form-control" rows="2"></textarea>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
        <button type="submit" class="btn btn-primary">Create Batch</button>
      </div>
    </form>
  </div>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
