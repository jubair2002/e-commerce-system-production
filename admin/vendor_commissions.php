<?php
require_once __DIR__ . '/includes/auth.php';
require_permission('vendors.commission');

use App\Domain\Commission\CommissionResolver;

$pageTitle = 'Vendor Commissions';
$pdo = db();
$resolver = new CommissionResolver($pdo);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'save_default') {
        $pct = round((float)($_POST['default_pct'] ?? 10), 2);
        if ($pct < 0 || $pct > 100) {
            flash('danger', 'Commission must be between 0 and 100.');
        } else {
            $pdo->prepare("INSERT INTO settings (key_name, value) VALUES ('vendor_default_commission_pct', :v) ON DUPLICATE KEY UPDATE value = :v2")
                ->execute([':v' => number_format($pct, 2, '.', ''), ':v2' => number_format($pct, 2, '.', '')]);
            log_activity('vendor.commission.default', "Set global default commission to {$pct}%");
            flash('success', "Global default commission updated to {$pct}%.");
        }
        admin_redirect('vendor_commissions.php');
    }

    if ($action === 'save_category_rule') {
        $catId = (int)($_POST['category_id'] ?? 0);
        $pct = round((float)($_POST['commission_pct'] ?? 10), 2);
        if ($catId <= 0 || $pct < 0 || $pct > 100) {
            flash('danger', 'Select a valid category and commission (0-100).');
        } else {
            $adminId = (int)(current_user()['id'] ?? 0);
            $pdo->prepare(
                'INSERT INTO vendor_commission_rules (category_id, commission_pct, updated_by)
                 VALUES (:cid, :pct, :uid)
                 ON DUPLICATE KEY UPDATE commission_pct = :pct2, updated_by = :uid2'
            )->execute([':cid' => $catId, ':pct' => $pct, ':uid' => $adminId, ':pct2' => $pct, ':uid2' => $adminId]);
            log_activity('vendor.commission.category', "Set category #{$catId} commission to {$pct}%");
            flash('success', 'Category commission rule saved.');
        }
        admin_redirect('vendor_commissions.php');
    }

    if ($action === 'delete_category_rule') {
        $ruleId = (int)($_POST['rule_id'] ?? 0);
        $pdo->prepare('DELETE FROM vendor_commission_rules WHERE id = :id')->execute([':id' => $ruleId]);
        log_activity('vendor.commission.category_delete', "Deleted category commission rule #{$ruleId}");
        flash('success', 'Category rule removed.');
        admin_redirect('vendor_commissions.php');
    }
}

$defaultPct = (string)setting('vendor_default_commission_pct', '10.00');
$categories = $pdo->query('SELECT id, name, parent_id FROM categories ORDER BY name ASC')->fetchAll(PDO::FETCH_ASSOC);
$vendors = $pdo->query('SELECT id, name, commission_override_pct FROM vendors ORDER BY name ASC')->fetchAll(PDO::FETCH_ASSOC);
$rules = $pdo->query(
    'SELECT r.*, c.name AS category_name
     FROM vendor_commission_rules r
     INNER JOIN categories c ON c.id = r.category_id
     ORDER BY c.name ASC'
)->fetchAll(PDO::FETCH_ASSOC);

$previewVendorId = (int)($_GET['preview_vendor_id'] ?? 0);
$previewCategoryId = (int)($_GET['preview_category_id'] ?? 0);
$previewResult = null;
if ($previewVendorId > 0 || $previewCategoryId > 0) {
    $previewResult = $resolver->resolve($previewVendorId, $previewCategoryId > 0 ? $previewCategoryId : null);
}

$showPageTitle = false; // page renders its own heading block

require_once __DIR__ . '/includes/header.php';
?>
<div class="d-flex justify-content-between align-items-center mb-3">
  <div>
    <h1 class="h4 mb-0">Vendor Commissions</h1>
    <div class="text-muted small">Precedence: Vendor Override &rarr; Category Rule (with parent walk) &rarr; Global Default.</div>
  </div>
  <a href="<?= e(admin_url('vendors.php')) ?>" class="btn btn-outline-secondary btn-sm">Back to Vendors</a>
</div>

<div class="row g-3">
  <div class="col-lg-6">
    <div class="card border-0 shadow-sm mb-3">
      <div class="card-header bg-body"><h2 class="h6 mb-0">Global Default Commission</h2></div>
      <form method="post" class="card-body">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="save_default">
        <div class="input-group">
          <input type="number" step="0.01" min="0" max="100" name="default_pct" class="form-control" value="<?= e($defaultPct) ?>">
          <span class="input-group-text">%</span>
          <button type="submit" class="btn btn-primary">Update Default</button>
        </div>
      </form>
    </div>

    <div class="card border-0 shadow-sm">
      <div class="card-header bg-body"><h2 class="h6 mb-0">Effective Rate Preview</h2></div>
      <form method="get" class="card-body">
        <div class="row g-2">
          <div class="col-md-6">
            <label class="form-label small">Vendor</label>
            <select name="preview_vendor_id" class="form-select form-select-sm">
              <option value="0">-- Any Vendor --</option>
              <?php foreach ($vendors as $v): ?>
                <option value="<?= (int)$v['id'] ?>" <?= $previewVendorId === (int)$v['id'] ? 'selected' : '' ?>>
                  <?= e($v['name']) ?><?= $v['commission_override_pct'] !== null ? ' (' . e((string)$v['commission_override_pct']) . '% override)' : '' ?>
                </option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="col-md-6">
            <label class="form-label small">Category</label>
            <select name="preview_category_id" class="form-select form-select-sm">
              <option value="0">-- None --</option>
              <?php foreach ($categories as $c): ?>
                <option value="<?= (int)$c['id'] ?>" <?= $previewCategoryId === (int)$c['id'] ? 'selected' : '' ?>><?= e($c['name']) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="col-12">
            <button type="submit" class="btn btn-sm btn-secondary">Preview Rate</button>
          </div>
        </div>
        <?php if ($previewResult !== null): ?>
          <div class="alert alert-info mt-3 mb-0 py-2 small">
            Effective Commission: <strong><?= number_format($previewResult['commission_pct'], 2) ?>%</strong>
            (source: <code><?= e($previewResult['source']) ?></code><?= $previewResult['category_id'] ? ', category #' . (int)$previewResult['category_id'] : '' ?>)
          </div>
        <?php endif; ?>
      </form>
    </div>
  </div>

  <div class="col-lg-6">
    <div class="card border-0 shadow-sm">
      <div class="card-header bg-body"><h2 class="h6 mb-0">Category Commission Rules</h2></div>
      <div class="card-body">
        <form method="post" class="row g-2 mb-3">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="save_category_rule">
          <div class="col-7">
            <select name="category_id" class="form-select form-select-sm" required>
              <option value="">Select category...</option>
              <?php foreach ($categories as $c): ?>
                <option value="<?= (int)$c['id'] ?>"><?= e($c['name']) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="col-3">
            <input type="number" step="0.01" min="0" max="100" name="commission_pct" class="form-control form-control-sm" value="10.00" required>
          </div>
          <div class="col-2 d-grid">
            <button type="submit" class="btn btn-sm btn-primary">Save</button>
          </div>
        </form>

        <table class="table table-sm align-middle mb-0">
          <thead class="table-light"><tr><th>Category</th><th class="text-end">Rate (%)</th><th class="text-end">Action</th></tr></thead>
          <tbody>
            <?php if (empty($rules)): ?>
              <tr><td colspan="3" class="text-muted text-center py-3">No category rules set.</td></tr>
            <?php else: ?>
              <?php foreach ($rules as $r): ?>
                <tr>
                  <td><?= e($r['category_name']) ?></td>
                  <td class="text-end"><?= number_format((float)$r['commission_pct'], 2) ?>%</td>
                  <td class="text-end">
                    <form method="post" class="d-inline">
                      <?= csrf_field() ?>
                      <input type="hidden" name="action" value="delete_category_rule">
                      <input type="hidden" name="rule_id" value="<?= (int)$r['id'] ?>">
                      <button type="submit" class="btn btn-sm btn-outline-danger" onclick="return confirm('Delete this category commission rule?')">&times;</button>
                    </form>
                  </td>
                </tr>
              <?php endforeach; ?>
            <?php endif; ?>
          </tbody>
        </table>
      </div>
    </div>
  </div>
</div>
<?php require_once __DIR__ . '/includes/footer.php'; ?>
