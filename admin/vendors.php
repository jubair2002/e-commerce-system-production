<?php
require_once __DIR__ . '/includes/auth.php';
require_permission('vendors.view', 'vendors.manage');

$pageTitle = 'Vendors';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    require_permission('vendors.manage');
    $action = (string)($_POST['action'] ?? '');
    $vendorId = (int)($_POST['vendor_id'] ?? 0);

    if ($vendorId > 0 && in_array($action, ['suspend', 'activate'], true)) {
        $newStatus = $action === 'suspend' ? 'suspended' : 'active';
        $stmt = db()->prepare('UPDATE vendors SET status = :st WHERE id = :id');
        $stmt->execute([':st' => $newStatus, ':id' => $vendorId]);

        $event = $newStatus === 'suspended' ? 'vendor.suspended' : 'vendor.activated';
        hook_fire($event, ['vendor_id' => $vendorId]);
        cache_invalidate_vendor($vendorId);
        log_activity($event, "Vendor #{$vendorId} status set to {$newStatus}");
        flash('success', "Vendor status updated to {$newStatus}.");
        admin_redirect('vendors.php');
    }
}

$statusFilter = trim((string)($_GET['status'] ?? ''));
$search = trim((string)($_GET['q'] ?? ''));

$where = [];
$params = [];
if (in_array($statusFilter, ['pending', 'active', 'suspended'], true)) {
    $where[] = 'v.status = :status';
    $params[':status'] = $statusFilter;
}
if ($search !== '') {
    $where[] = '(v.name LIKE :q OR v.slug LIKE :q OR v.contact_email LIKE :q OR v.bkash_number LIKE :q)';
    $params[':q'] = '%' . $search . '%';
}
$whereSql = $where ? ('WHERE ' . implode(' AND ', $where)) : '';

$sql = "SELECT v.*,
               (SELECT COUNT(*) FROM products p WHERE p.vendor_id = v.id AND p.deleted_at IS NULL) AS product_count,
               (SELECT COUNT(*) FROM vendor_orders vo WHERE vo.vendor_id = v.id AND vo.fulfillment_status IN ('pending','accepted','packed','handed_over')) AS open_orders,
               (SELECT COALESCE(SUM(vl.amount_bdt), 0) FROM vendor_ledger vl WHERE vl.vendor_id = v.id) AS ledger_balance,
               (SELECT MAX(vu.last_login_at) FROM vendor_users vu WHERE vu.vendor_id = v.id) AS last_login_at
        FROM vendors v
        {$whereSql}
        ORDER BY v.id DESC";
$stmt = db()->prepare($sql);
$stmt->execute($params);
$vendors = $stmt->fetchAll(PDO::FETCH_ASSOC);

$showPageTitle = false; // page renders its own heading block

require_once __DIR__ . '/includes/header.php';
?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
  <div>
    <h1 class="h4 mb-0">Vendors</h1>
    <div class="text-muted small">Manage marketplace sellers, onboarding, status, and balances.</div>
  </div>
  <div class="d-flex gap-2">
    <?php if (has_permission('vendors.commission')): ?>
      <a href="<?= e(admin_url('vendor_commissions.php')) ?>" class="btn btn-outline-secondary btn-sm">
        <i class="bi bi-percent me-1"></i>Commissions
      </a>
    <?php endif; ?>
    <?php if (has_permission('vendors.manage')): ?>
      <a href="<?= e(admin_url('vendor_form.php')) ?>" class="btn btn-primary btn-sm">
        <i class="bi bi-plus-lg me-1"></i>Add Vendor
      </a>
    <?php endif; ?>
  </div>
</div>

<div class="card border-0 shadow-sm mb-3">
  <div class="card-body py-2">
    <form method="get" class="row g-2 align-items-center">
      <div class="col-md-4">
        <input type="text" name="q" value="<?= e($search) ?>" class="form-control form-control-sm" placeholder="Search name, slug, email, bKash...">
      </div>
      <div class="col-md-3">
        <select name="status" class="form-select form-select-sm">
          <option value="">All Statuses</option>
          <?php foreach (['pending', 'active', 'suspended'] as $st): ?>
            <option value="<?= $st ?>" <?= $statusFilter === $st ? 'selected' : '' ?>><?= ucfirst($st) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="col-auto">
        <button type="submit" class="btn btn-sm btn-secondary">Filter</button>
        <a href="<?= e(admin_url('vendors.php')) ?>" class="btn btn-sm btn-link">Reset</a>
      </div>
    </form>
  </div>
</div>

<div class="card border-0 shadow-sm">
  <div class="table-responsive">
    <table class="table table-hover align-middle mb-0">
      <thead class="table-light">
        <tr>
          <th>Vendor</th>
          <th>Status</th>
          <th class="text-end">Products</th>
          <th class="text-end">Open Orders</th>
          <th class="text-end">Balance (BDT)</th>
          <th>Last Login</th>
          <th class="text-end">Actions</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($vendors)): ?>
          <tr><td colspan="7" class="text-center text-muted py-4">No vendors found.</td></tr>
        <?php else: ?>
          <?php foreach ($vendors as $v): ?>
            <?php
              $badge = match ($v['status']) {
                  'active' => 'text-bg-success',
                  'suspended' => 'text-bg-danger',
                  default => 'text-bg-warning',
              };
            ?>
            <tr>
              <td>
                <div class="fw-semibold"><?= e($v['name']) ?></div>
                <div class="small text-muted"><?= e($v['slug']) ?><?= $v['bkash_number'] ? ' · bKash: ' . e($v['bkash_number']) : '' ?></div>
              </td>
              <td><span class="badge <?= $badge ?>"><?= e(ucfirst($v['status'])) ?></span></td>
              <td class="text-end"><?= (int)$v['product_count'] ?></td>
              <td class="text-end"><?= (int)$v['open_orders'] ?></td>
              <td class="text-end"><?= number_format((float)$v['ledger_balance'], 2) ?></td>
              <td class="small text-muted"><?= $v['last_login_at'] ? e($v['last_login_at']) : 'Never' ?></td>
              <td class="text-end">
                <a href="<?= e(admin_url('vendor_form.php?id=' . (int)$v['id'])) ?>" class="btn btn-sm btn-outline-primary">Edit</a>
                <?php if (has_permission('vendors.manage')): ?>
                  <form method="post" class="d-inline">
                    <?= csrf_field() ?>
                    <input type="hidden" name="vendor_id" value="<?= (int)$v['id'] ?>">
                    <?php if ($v['status'] === 'suspended'): ?>
                      <input type="hidden" name="action" value="activate">
                      <button type="submit" class="btn btn-sm btn-outline-success">Activate</button>
                    <?php else: ?>
                      <input type="hidden" name="action" value="suspend">
                      <button type="submit" class="btn btn-sm btn-outline-danger" onclick="return confirm('Suspend this vendor and hide all its products?')">Suspend</button>
                    <?php endif; ?>
                  </form>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>
<?php require_once __DIR__ . '/includes/footer.php'; ?>
