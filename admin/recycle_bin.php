<?php
require_once __DIR__ . '/includes/auth.php';
require_permission('recycle_bin.view', 'recycle_bin.restore', 'recycle_bin.purge');

product_recycle_bin_ensure_columns();

$pageTitle = 'Product Recycle Bin';
$pdo       = db();
$adminId   = (int)(current_user()['id'] ?? 0);

// -------------------------------------------------------------
// POST Handlers: Restore, Purge, Bulk, Empty Bin, Retention
// -------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'restore') {
        require_permission('recycle_bin.restore');
        $id = (int)($_POST['id'] ?? 0);
        $res = product_restore($id, $adminId);
        if ($res['ok']) {
            flash_with_link(
                'success',
                $res['message'],
                admin_url('product_form.php?id=' . $id),
                'Edit product'
            );
        } else {
            flash('warning', $res['message'] ?? 'Unable to restore product.');
        }
        admin_redirect('recycle_bin.php');
    }

    if ($action === 'purge') {
        require_permission('recycle_bin.purge');
        $id = (int)($_POST['id'] ?? 0);
        $res = product_purge($id, $adminId);
        flash($res['ok'] ? 'success' : 'warning', $res['message'] ?? 'Unable to purge product.');
        admin_redirect('recycle_bin.php');
    }

    if ($action === 'bulk') {
        $bulkOp = (string)($_POST['bulk_op'] ?? '');
        $selectedIds = array_values(array_filter(array_map('intval', (array)($_POST['selected_ids'] ?? []))));

        if (!$selectedIds) {
            flash('warning', 'No products selected.');
            admin_redirect('recycle_bin.php');
        }

        if ($bulkOp === 'restore') {
            require_permission('recycle_bin.restore');
            $okCount = 0;
            $failCount = 0;
            $catCleared = 0;
            foreach ($selectedIds as $pid) {
                $res = product_restore($pid, $adminId);
                if ($res['ok']) {
                    $okCount++;
                    if (!empty($res['category_cleared'])) {
                        $catCleared++;
                    }
                } else {
                    $failCount++;
                }
            }
            $msg = "{$okCount} product(s) restored.";
            if ($failCount > 0) $msg .= " {$failCount} failed/skipped.";
            if ($catCleared > 0) $msg .= " ({$catCleared} had deleted/inactive categories cleared.)";
            flash($okCount > 0 ? 'success' : 'warning', $msg);
        } elseif ($bulkOp === 'purge') {
            require_permission('recycle_bin.purge');
            $okCount = 0;
            $failCount = 0;
            foreach ($selectedIds as $pid) {
                $res = product_purge($pid, $adminId);
                if ($res['ok']) {
                    $okCount++;
                } else {
                    $failCount++;
                }
            }
            $msg = "{$okCount} product(s) permanently deleted.";
            if ($failCount > 0) $msg .= " {$failCount} failed/skipped.";
            flash($okCount > 0 ? 'success' : 'warning', $msg);
        }
        admin_redirect('recycle_bin.php');
    }

    if ($action === 'empty_bin') {
        require_permission('recycle_bin.purge');
        $allIds = $pdo->query("SELECT id FROM products WHERE deleted_at IS NOT NULL ORDER BY id ASC")->fetchAll(PDO::FETCH_COLUMN) ?: [];
        $okCount = 0;
        $failCount = 0;
        foreach ($allIds as $pid) {
            $res = product_purge((int)$pid, $adminId);
            if ($res['ok']) {
                $okCount++;
            } else {
                $failCount++;
            }
        }
        $msg = "Recycle Bin emptied: {$okCount} product(s) permanently deleted.";
        if ($failCount > 0) $msg .= " {$failCount} failed/skipped.";
        flash($okCount > 0 ? 'success' : 'info', $msg);
        admin_redirect('recycle_bin.php');
    }

    if ($action === 'save_retention') {
        require_permission('recycle_bin.purge');
        $rawDays = trim((string)($_POST['retention_days'] ?? '30'));
        if (!ctype_digit($rawDays) || (int)$rawDays < 0 || (int)$rawDays > 3650) {
            flash('danger', 'Retention days must be an integer between 0 and 3650 (0 = never auto-purge).');
        } else {
            $days = (int)$rawDays;
            update_setting('recycle_bin_retention_days', (string)$days);
            log_activity('recycle_bin.retention', "Updated Recycle Bin retention to {$days} days");
            flash('success', $days === 0
                ? 'Auto-purge disabled (trashed products kept indefinitely).'
                : "Auto-purge retention set to {$days} day(s)."
            );
        }
        admin_redirect('recycle_bin.php');
    }
}

// -------------------------------------------------------------
// Filters & Pagination
// -------------------------------------------------------------
$search    = trim((string)($_GET['q'] ?? ''));
$deletedBy = (int)($_GET['deleted_by'] ?? 0);
$dateFrom  = trim((string)($_GET['date_from'] ?? ''));
$dateTo    = trim((string)($_GET['date_to'] ?? ''));
$perPage   = max(5, min(100, (int)($_GET['per_page'] ?? setting('items_per_page', '15'))));
$page      = max(1, (int)($_GET['page'] ?? 1));
$offset    = ($page - 1) * $perPage;

$retentionDays = max(0, (int)setting('recycle_bin_retention_days', '30'));

$where  = ['p.deleted_at IS NOT NULL'];
$params = [];

if ($search !== '') {
    $where[] = '(p.name LIKE :q1 OR p.sku LIKE :q2)';
    $params[':q1'] = "%{$search}%";
    $params[':q2'] = "%{$search}%";
}
if ($deletedBy > 0) {
    $where[] = 'p.deleted_by = :dby';
    $params[':dby'] = $deletedBy;
}
if ($dateFrom !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom)) {
    $where[] = 'p.deleted_at >= :dfrom';
    $params[':dfrom'] = $dateFrom . ' 00:00:00';
}
if ($dateTo !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo)) {
    $where[] = 'p.deleted_at <= :dto';
    $params[':dto'] = $dateTo . ' 23:59:59';
}

$whereSql = 'WHERE ' . implode(' AND ', $where);

$stmtCount = $pdo->prepare("SELECT COUNT(p.id) FROM products p {$whereSql}");
$stmtCount->execute($params);
$total = (int)$stmtCount->fetchColumn();
$pages = max(1, (int)ceil($total / $perPage));

$selectSql = "
    SELECT p.id, p.name, p.slug, p.sku, p.price, p.sale_price, p.stock, p.image,
           p.product_type, p.deleted_at, p.deleted_by, p.deleted_prev_status,
           c.name AS category_name,
           u.name AS deleted_by_name,
           COALESCE(vps.total_stock, p.stock) AS calculated_stock,
           COALESCE(vps.variant_count, 1) AS variant_count
    FROM products p
    LEFT JOIN categories c ON c.id = p.category_id
    LEFT JOIN users u ON u.id = p.deleted_by
    LEFT JOIN v_product_stock vps ON vps.product_id = p.id
    {$whereSql}
    ORDER BY p.deleted_at DESC, p.id DESC
    LIMIT :limit OFFSET :offset
";
$stmtRows = $pdo->prepare($selectSql);
foreach ($params as $k => $v) {
    $stmtRows->bindValue($k, $v);
}
$stmtRows->bindValue(':limit', $perPage, PDO::PARAM_INT);
$stmtRows->bindValue(':offset', $offset, PDO::PARAM_INT);
$stmtRows->execute();
$rows = $stmtRows->fetchAll() ?: [];

$deleters = $pdo->query(
    "SELECT DISTINCT u.id, u.name
     FROM products p
     JOIN users u ON u.id = p.deleted_by
     WHERE p.deleted_at IS NOT NULL
     ORDER BY u.name ASC"
)->fetchAll() ?: [];

$canRestore = has_permission('recycle_bin.restore') || has_role('admin');
$canPurge   = has_permission('recycle_bin.purge') || has_role('admin');

$showPageTitle = false; // page renders its own heading block

include __DIR__ . '/includes/header.php';
?>

<div class="d-flex flex-wrap justify-content-between align-items-center mb-4 gap-2">
  <div>
    <a href="<?= e(admin_url('products.php')) ?>" class="btn btn-outline-secondary btn-sm mb-2">
      <i class="bi bi-arrow-left me-1"></i> Back to Products
    </a>
    <h4 class="fw-bold mb-0"><i class="bi bi-trash3 text-danger me-2"></i> Product Recycle Bin</h4>
    <div class="text-muted small">
      Restore accidentally deleted products or permanently purge them.
      <?= $retentionDays > 0
        ? "Items are auto-purged after <strong>{$retentionDays} day(s)</strong>."
        : 'Auto-purge is currently <strong>disabled</strong>.' ?>
    </div>
  </div>

  <?php if ($canPurge && $total > 0): ?>
    <form method="post" onsubmit="return confirm('Permanently delete ALL <?= $total ?> product(s) in the Recycle Bin? This will remove all variants, images, and files and CANNOT be undone.');">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="empty_bin">
      <button type="submit" class="btn btn-danger btn-sm">
        <i class="bi bi-fire me-1"></i> Empty Bin (<?= $total ?>)
      </button>
    </form>
  <?php endif; ?>
</div>

<div class="row g-3 mb-3">
  <div class="col-lg-8">
    <form class="card card-body py-2 px-3 shadow-sm border-0" method="get">
      <div class="row g-2 align-items-end">
        <div class="col-sm-4">
          <label class="form-label small text-muted mb-1">Search</label>
          <input type="text" name="q" class="form-control form-control-sm" value="<?= e($search) ?>" placeholder="Name or SKU...">
        </div>
        <div class="col-sm-3">
          <label class="form-label small text-muted mb-1">Deleted by</label>
          <select name="deleted_by" class="form-select form-select-sm">
            <option value="">All admins</option>
            <?php foreach ($deleters as $d): ?>
              <option value="<?= (int)$d['id'] ?>" <?= $deletedBy === (int)$d['id'] ? 'selected' : '' ?>><?= e($d['name']) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="col-sm-2">
          <label class="form-label small text-muted mb-1">From</label>
          <input type="date" name="date_from" class="form-control form-control-sm" value="<?= e($dateFrom) ?>">
        </div>
        <div class="col-sm-2">
          <label class="form-label small text-muted mb-1">To</label>
          <input type="date" name="date_to" class="form-control form-control-sm" value="<?= e($dateTo) ?>">
        </div>
        <div class="col-sm-1 d-grid">
          <button type="submit" class="btn btn-dark btn-sm"><i class="bi bi-search"></i></button>
        </div>
      </div>
    </form>
  </div>

  <?php if ($canPurge): ?>
    <div class="col-lg-4">
      <form class="card card-body py-2 px-3 shadow-sm border-0" method="post">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="save_retention">
        <label class="form-label small text-muted mb-1">Auto-Purge Retention (days, 0 = never)</label>
        <div class="input-group input-group-sm">
          <input type="number" name="retention_days" class="form-control" min="0" max="3650" value="<?= $retentionDays ?>" required>
          <button type="submit" class="btn btn-outline-primary">Save</button>
        </div>
      </form>
    </div>
  <?php endif; ?>
</div>

<div class="card shadow-sm border-0">
  <div class="card-body">
    <form method="post" id="rbBulkForm">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="bulk">

      <div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2">
        <div class="d-flex align-items-center gap-2">
          <?php if ($canRestore): ?>
            <button type="submit" name="bulk_op" value="restore" class="btn btn-success btn-sm" id="rbBulkRestoreBtn" disabled>
              <i class="bi bi-arrow-counterclockwise me-1"></i> Restore selected
            </button>
          <?php endif; ?>
          <?php if ($canPurge): ?>
            <button type="submit" name="bulk_op" value="purge" class="btn btn-outline-danger btn-sm" id="rbBulkPurgeBtn" disabled
                    onclick="return confirm('Permanently delete selected products? This cannot be undone.');">
              <i class="bi bi-trash me-1"></i> Delete selected permanently
            </button>
          <?php endif; ?>
        </div>
        <div class="small text-muted">Showing <?= count($rows) ?> of <?= $total ?> trashed product(s)</div>
      </div>

      <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
          <thead class="table-light">
            <tr>
              <th style="width: 30px;"><input type="checkbox" class="form-check-input" id="rbCheckAll"></th>
              <th style="width: 52px;"></th>
              <th>Product</th>
              <th>SKU</th>
              <th>Category</th>
              <th>Price</th>
              <th class="text-center">Variants</th>
              <th class="text-center">Stock</th>
              <th>Prev. Status</th>
              <th>Deleted By</th>
              <th>Deleted At</th>
              <th>Days Left</th>
              <th class="text-end">Actions</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($rows as $p): ?>
              <?php
                $pid       = (int)$p['id'];
                $varCount  = $p['product_type'] === 'variable' ? (int)$p['variant_count'] : 0;
                $deletedTs = strtotime((string)$p['deleted_at']);
                if ($retentionDays === 0) {
                    $daysLeftLabel = '<span class="badge bg-light text-muted border">Never</span>';
                } else {
                    $purgeAt   = $deletedTs + ($retentionDays * 86400);
                    $daysLeft  = (int)ceil(($purgeAt - time()) / 86400);
                    $daysClass = $daysLeft <= 3 ? 'text-bg-danger' : ($daysLeft <= 7 ? 'text-bg-warning text-dark' : 'text-bg-light border text-dark');
                    $daysLeftLabel = '<span class="badge ' . $daysClass . '">' . max(0, $daysLeft) . 'd</span>';
                }
                $prevSt = (string)($p['deleted_prev_status'] ?: 'inactive');
              ?>
              <tr>
                <td><input type="checkbox" name="selected_ids[]" value="<?= $pid ?>" class="form-check-input rb-row-check"></td>
                <td>
                  <img src="<?= e(product_image_url($p['image'], 'thumbnail', $pid)) ?>"
                       class="rounded border" width="42" height="42" style="object-fit: cover;" alt="" loading="lazy">
                </td>
                <td>
                  <div class="fw-semibold"><?= e($p['name']) ?></div>
                  <small class="text-muted"><code><?= e($p['slug']) ?></code></small>
                </td>
                <td><code><?= e($p['sku'] ?: '—') ?></code></td>
                <td><?= e($p['category_name'] ?: '—') ?></td>
                <td><?= e(price((float)(($p['sale_price'] !== null && (float)$p['sale_price'] > 0) ? $p['sale_price'] : $p['price']))) ?></td>
                <td class="text-center"><?= $varCount ?></td>
                <td class="text-center"><span class="badge bg-light text-dark border"><?= (int)$p['calculated_stock'] ?></span></td>
                <td><span class="badge text-bg-secondary"><?= e(ucfirst($prevSt)) ?></span></td>
                <td class="small"><?= e($p['deleted_by_name'] ?: 'System') ?></td>
                <td class="small text-muted"><?= e(date('M j, Y H:i', $deletedTs)) ?></td>
                <td><?= $daysLeftLabel ?></td>
                <td class="text-end text-nowrap">
                  <?php if ($canRestore): ?>
                    <button type="button" class="btn btn-sm btn-success me-1 rb-restore-btn"
                            data-id="<?= $pid ?>" title="Restore product">
                      <i class="bi bi-arrow-counterclockwise"></i> Restore
                    </button>
                  <?php endif; ?>
                  <?php if ($canPurge): ?>
                    <button type="button" class="btn btn-sm btn-outline-danger rb-purge-btn"
                            data-id="<?= $pid ?>" data-name="<?= e($p['name']) ?>" title="Delete permanently">
                      <i class="bi bi-trash"></i>
                    </button>
                  <?php endif; ?>
                </td>
              </tr>
            <?php endforeach; ?>
            <?php if (empty($rows)): ?>
              <tr>
                <td colspan="13" class="text-center text-muted py-5">
                  <i class="bi bi-trash3 fs-2 d-block mb-2 opacity-50"></i>
                  Recycle Bin is empty.
                </td>
              </tr>
            <?php endif; ?>
          </tbody>
        </table>
      </div>
    </form>

    <div class="mt-3">
      <?= render_admin_pagination($page, $pages, $_GET, 15) ?>
    </div>
  </div>
</div>

<!-- One-click Restore Form -->
<form method="post" id="rbSingleRestoreForm" class="d-none">
  <?= csrf_field() ?>
  <input type="hidden" name="action" value="restore">
  <input type="hidden" name="id" id="rbRestoreId" value="">
</form>

<!-- Permanent Delete Form -->
<form method="post" id="rbSinglePurgeForm" class="d-none">
  <?= csrf_field() ?>
  <input type="hidden" name="action" value="purge">
  <input type="hidden" name="id" id="rbPurgeId" value="">
</form>

<script>
document.addEventListener('DOMContentLoaded', function () {
  const checkAll = document.getElementById('rbCheckAll');
  const checks = document.querySelectorAll('.rb-row-check');
  const bulkRestore = document.getElementById('rbBulkRestoreBtn');
  const bulkPurge = document.getElementById('rbBulkPurgeBtn');

  function syncBulk() {
    const any = Array.from(checks).some(c => c.checked);
    if (bulkRestore) bulkRestore.disabled = !any;
    if (bulkPurge) bulkPurge.disabled = !any;
  }

  if (checkAll) {
    checkAll.addEventListener('change', function () {
      checks.forEach(c => { c.checked = checkAll.checked; });
      syncBulk();
    });
  }
  checks.forEach(c => c.addEventListener('change', syncBulk));

  document.querySelectorAll('.rb-restore-btn').forEach(btn => {
    btn.addEventListener('click', function () {
      document.getElementById('rbRestoreId').value = this.dataset.id;
      document.getElementById('rbSingleRestoreForm').submit();
    });
  });

  document.querySelectorAll('.rb-purge-btn').forEach(btn => {
    btn.addEventListener('click', function () {
      if (confirm(`Permanently delete "${this.dataset.name}"? This cannot be undone.`)) {
        document.getElementById('rbPurgeId').value = this.dataset.id;
        document.getElementById('rbSinglePurgeForm').submit();
      }
    });
  });
});
</script>

<?php include __DIR__ . '/includes/footer.php'; ?>
