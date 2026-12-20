<?php
require_once __DIR__ . '/includes/auth.php';
require_permission('sourcing.view', 'sourcing.manage');
require_once dirname(__DIR__) . '/includes/sourcing.php';

sourcing_ensure_tables();
$pdo     = db();
$adminId = (int)(current_user()['id'] ?? 0);
$canManage = has_permission('sourcing.manage') || has_role('admin');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_permission('sourcing.manage');
    require_csrf();
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'save_supplier') {
        $sid   = (int)($_POST['supplier_id'] ?? 0);
        $name  = trim((string)($_POST['name'] ?? ''));
        $mkt   = trim((string)($_POST['marketplace'] ?? '1688'));
        $url   = trim((string)($_POST['profile_url'] ?? ''));
        $cont  = trim((string)($_POST['contact_info'] ?? ''));
        $rate  = max(1, min(5, (int)($_POST['reliability_rating'] ?? 3)));
        $stat  = ($_POST['status'] ?? 'active') === 'inactive' ? 'inactive' : 'active';
        $notes = trim((string)($_POST['notes'] ?? ''));

        if ($name === '') {
            flash('danger', 'Supplier name is required.');
            admin_redirect('suppliers.php');
        }
        if ($sid > 0) {
            $pdo->prepare(
                "UPDATE suppliers SET name=?, marketplace=?, profile_url=?, contact_info=?, reliability_rating=?, status=?, notes=?, updated_at=NOW() WHERE id=?"
            )->execute([$name, $mkt ?: '1688', $url ?: null, $cont ?: null, $rate, $stat, $notes ?: null, $sid]);
            log_activity('supplier.update', "Updated supplier #{$sid}: {$name}");
            flash('success', "Supplier \"{$name}\" updated.");
        } else {
            $pdo->prepare(
                "INSERT INTO suppliers (name, marketplace, profile_url, contact_info, reliability_rating, status, notes, created_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)"
            )->execute([$name, $mkt ?: '1688', $url ?: null, $cont ?: null, $rate, $stat, $notes ?: null, $adminId ?: null]);
            log_activity('supplier.create', "Created supplier: {$name}");
            flash('success', "Supplier \"{$name}\" created.");
        }
        admin_redirect('suppliers.php');
    }

    if ($action === 'delete_supplier') {
        $sid = (int)($_POST['supplier_id'] ?? 0);
        $cnt = (int)$pdo->query("SELECT COUNT(*) FROM purchase_orders WHERE supplier_id = " . $sid)->fetchColumn();
        if ($cnt > 0) {
            flash('danger', "Cannot delete supplier with {$cnt} existing purchase order(s). Set status to Inactive instead.");
        } else {
            $pdo->prepare("DELETE FROM suppliers WHERE id = ?")->execute([$sid]);
            log_activity('supplier.delete', "Deleted supplier #{$sid}");
            flash('info', 'Supplier deleted.');
        }
        admin_redirect('suppliers.php');
    }
}

$q = trim((string)($_GET['q'] ?? ''));
$where = '1=1';
$params = [];
if ($q !== '') {
    $where = '(s.name LIKE ? OR s.marketplace LIKE ? OR s.contact_info LIKE ?)';
    $params = ["%{$q}%", "%{$q}%", "%{$q}%"];
}

$st = $pdo->prepare(
    "SELECT s.*,
            COUNT(po.id) AS po_count,
            COALESCE(SUM(po.total_bdt), 0) AS total_spend_bdt
     FROM suppliers s
     LEFT JOIN purchase_orders po ON po.supplier_id = s.id AND po.status <> 'cancelled'
     WHERE {$where}
     GROUP BY s.id
     ORDER BY s.id DESC"
);
$st->execute($params);
$suppliers = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];

$pageTitle = 'Suppliers';
$showPageTitle = false; // page renders its own heading block
include __DIR__ . '/includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-2">
  <div>
    <h4 class="fw-bold mb-1">Chinese Suppliers</h4>
    <div class="text-muted small">Manage 1688, Taobao, Pinduoduo, and factory suppliers with reliability ratings and spend history.</div>
  </div>
  <div class="d-flex gap-2">
    <a href="<?= e(admin_url('purchase_orders.php')) ?>" class="btn btn-outline-secondary btn-sm">
      <i class="bi bi-bag-check me-1"></i> Purchase Orders
    </a>
    <?php if ($canManage): ?>
      <button type="button" class="btn btn-primary btn-sm" onclick="openSupplierModal()">
        <i class="bi bi-plus-lg me-1"></i> Add Supplier
      </button>
    <?php endif; ?>
  </div>
</div>

<div class="card border-0 shadow-sm mb-3">
  <div class="card-body py-2">
    <form method="get" class="row g-2 align-items-center">
      <div class="col-md-5">
        <input type="text" name="q" class="form-control form-control-sm" value="<?= e($q) ?>" placeholder="Search supplier name, marketplace, or contact...">
      </div>
      <div class="col-auto">
        <button type="submit" class="btn btn-sm btn-outline-primary">Search</button>
        <?php if ($q !== ''): ?><a href="<?= e(admin_url('suppliers.php')) ?>" class="btn btn-sm btn-link">Reset</a><?php endif; ?>
      </div>
    </form>
  </div>
</div>

<div class="card border-0 shadow-sm">
  <div class="table-responsive">
    <table class="table table-hover align-middle mb-0 small">
      <thead class="table-light">
        <tr>
          <th>Supplier</th>
          <th>Marketplace</th>
          <th>Contact</th>
          <th class="text-center">Rating</th>
          <th class="text-center">Orders</th>
          <th class="text-end">Total Spend (BDT)</th>
          <th class="text-center">Status</th>
          <th class="text-end">Actions</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($suppliers as $s): ?>
          <tr>
            <td>
              <div class="fw-semibold"><?= e($s['name']) ?></div>
              <?php if (!empty($s['profile_url'])): ?>
                <a href="<?= e($s['profile_url']) ?>" target="_blank" rel="noopener" class="text-muted" style="font-size: 0.72rem;">Store Profile <i class="bi bi-box-arrow-up-right"></i></a>
              <?php endif; ?>
            </td>
            <td><span class="badge text-bg-light border"><?= e($s['marketplace'] ?: '—') ?></span></td>
            <td class="text-muted"><?= e($s['contact_info'] ?: '—') ?></td>
            <td class="text-center text-warning"><?= str_repeat('★', (int)$s['reliability_rating']) . str_repeat('☆', 5 - (int)$s['reliability_rating']) ?></td>
            <td class="text-center"><a href="<?= e(admin_url('purchase_orders.php?supplier_id=' . (int)$s['id'])) ?>" class="badge bg-secondary-subtle text-dark text-decoration-none"><?= (int)$s['po_count'] ?></a></td>
            <td class="text-end fw-semibold">৳<?= number_format((float)$s['total_spend_bdt'], 0) ?></td>
            <td class="text-center">
              <span class="badge <?= $s['status'] === 'active' ? 'bg-success' : 'bg-secondary' ?>"><?= e(ucfirst($s['status'])) ?></span>
            </td>
            <td class="text-end text-nowrap">
              <?php if ($canManage): ?>
                <button type="button" class="btn btn-sm btn-outline-primary py-0 px-2"
                        onclick='openSupplierModal(<?= htmlspecialchars(json_encode($s), ENT_QUOTES, 'UTF-8') ?>)'>
                  <i class="bi bi-pencil"></i>
                </button>
                <form method="post" class="d-inline" onsubmit="return confirm('Delete this supplier?');">
                  <?= csrf_field() ?>
                  <input type="hidden" name="action" value="delete_supplier">
                  <input type="hidden" name="supplier_id" value="<?= (int)$s['id'] ?>">
                  <button type="submit" class="btn btn-sm btn-outline-danger py-0 px-2"><i class="bi bi-trash"></i></button>
                </form>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
        <?php if (empty($suppliers)): ?>
          <tr><td colspan="8" class="text-center text-muted py-4">No suppliers added yet.</td></tr>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<!-- Add/Edit Supplier Modal -->
<div class="modal fade" id="supplierModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog">
    <form method="post" class="modal-content">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="save_supplier">
      <input type="hidden" name="supplier_id" id="supId" value="0">
      <div class="modal-header">
        <h5 class="modal-title fw-bold" id="supModalTitle">Add Supplier</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
      </div>
      <div class="modal-body">
        <div class="mb-3">
          <label class="form-label fw-semibold">Supplier Name <span class="text-danger">*</span></label>
          <input type="text" name="name" id="supName" class="form-control" required>
        </div>
        <div class="row g-3 mb-3">
          <div class="col-6">
            <label class="form-label fw-semibold">Marketplace</label>
            <select name="marketplace" id="supMkt" class="form-select">
              <?php foreach (['1688', 'Taobao', 'Pinduoduo', 'Alibaba', 'WeChat / Direct', 'Other'] as $m): ?>
                <option value="<?= e($m) ?>"><?= e($m) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="col-3">
            <label class="form-label fw-semibold">Rating</label>
            <select name="reliability_rating" id="supRate" class="form-select">
              <option value="5">5 ★</option>
              <option value="4">4 ★</option>
              <option value="3" selected>3 ★</option>
              <option value="2">2 ★</option>
              <option value="1">1 ★</option>
            </select>
          </div>
          <div class="col-3">
            <label class="form-label fw-semibold">Status</label>
            <select name="status" id="supStatus" class="form-select">
              <option value="active">Active</option>
              <option value="inactive">Inactive</option>
            </select>
          </div>
        </div>
        <div class="mb-3">
          <label class="form-label fw-semibold">Profile URL</label>
          <input type="url" name="profile_url" id="supUrl" class="form-control" placeholder="https://...">
        </div>
        <div class="mb-3">
          <label class="form-label fw-semibold">Contact Info (WeChat / Phone / WangWang)</label>
          <input type="text" name="contact_info" id="supContact" class="form-control">
        </div>
        <div class="mb-2">
          <label class="form-label fw-semibold">Notes</label>
          <textarea name="notes" id="supNotes" class="form-control" rows="2"></textarea>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
        <button type="submit" class="btn btn-primary">Save Supplier</button>
      </div>
    </form>
  </div>
</div>

<script>
function openSupplierModal(s) {
  document.getElementById('supId').value = s ? s.id : 0;
  document.getElementById('supModalTitle').textContent = s ? 'Edit Supplier' : 'Add Supplier';
  document.getElementById('supName').value = s ? (s.name || '') : '';
  document.getElementById('supMkt').value = s ? (s.marketplace || '1688') : '1688';
  document.getElementById('supRate').value = s ? (s.reliability_rating || 3) : 3;
  document.getElementById('supStatus').value = s ? (s.status || 'active') : 'active';
  document.getElementById('supUrl').value = s ? (s.profile_url || '') : '';
  document.getElementById('supContact').value = s ? (s.contact_info || '') : '';
  document.getElementById('supNotes').value = s ? (s.notes || '') : '';
  bootstrap.Modal.getOrCreateInstance(document.getElementById('supplierModal')).show();
}
</script>

<?php include __DIR__ . '/includes/footer.php'; ?>
