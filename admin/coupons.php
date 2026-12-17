<?php
require_once __DIR__ . '/includes/auth.php';
require_permission('coupons.manage');

$pageTitle = 'Coupons & Discounts';
$pdo = db();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $action = (string)($_POST['action'] ?? '');
    if ($action === 'create') {
        $code = strtoupper(trim((string)($_POST['code'] ?? '')));
        $type = ($_POST['type'] ?? 'fixed') === 'percent' ? 'percent' : 'fixed';
        $val = round((float)($_POST['value'] ?? 0), 2);
        $minOrder = round((float)($_POST['min_order_amount'] ?? 0), 2);
        $maxUses = !empty($_POST['max_uses']) ? (int)$_POST['max_uses'] : null;
        $expiresAt = !empty($_POST['expires_at']) ? trim((string)$_POST['expires_at']) : null;
        if ($code === '' || $val <= 0) {
            flash('danger', 'Coupon code and positive value are required.');
        } else {
            try {
                $pdo->prepare(
                    "INSERT INTO coupons (code, type, value, min_order_amount, max_uses, expires_at, status)
                     VALUES (:c, :t, :v, :min, :max, :exp, 'active')"
                )->execute([':c' => $code, ':t' => $type, ':v' => $val, ':min' => $minOrder, ':max' => $maxUses, ':exp' => $expiresAt]);
                log_activity('coupon.create', "Created coupon {$code}");
                flash('success', "Coupon {$code} created.");
            } catch (Throwable $e) {
                flash('danger', 'Could not create coupon: ' . $e->getMessage());
            }
        }
        admin_redirect('coupons.php');
    }
    if ($action === 'toggle') {
        $id = (int)($_POST['id'] ?? 0);
        $st = ($_POST['status'] ?? 'inactive') === 'active' ? 'active' : 'inactive';
        $pdo->prepare('UPDATE coupons SET status = :st WHERE id = :id')->execute([':st' => $st, ':id' => $id]);
        flash('success', 'Coupon status updated.');
        admin_redirect('coupons.php');
    }
    if ($action === 'delete') {
        $id = (int)($_POST['id'] ?? 0);
        $pdo->prepare('DELETE FROM coupons WHERE id = :id')->execute([':id' => $id]);
        log_activity('coupon.delete', "Deleted coupon #{$id}");
        flash('success', 'Coupon deleted.');
        admin_redirect('coupons.php');
    }
}

$coupons = $pdo->query('SELECT * FROM coupons ORDER BY id DESC')->fetchAll(PDO::FETCH_ASSOC);
require_once __DIR__ . '/includes/header.php';
?>
<div class="d-flex justify-content-between align-items-center mb-3">
  <h1 class="h4 mb-0">Coupons &amp; Discounts</h1>
  <a href="<?= e(admin_url('settings.php')) ?>" class="btn btn-outline-secondary btn-sm">Store Settings</a>
</div>

<div class="card border-0 shadow-sm mb-4">
  <div class="card-header bg-body"><h2 class="h6 mb-0">Create Coupon</h2></div>
  <form method="post" class="card-body row g-2">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="create">
    <div class="col-md-2"><input type="text" name="code" class="form-control form-control-sm text-uppercase" placeholder="SAVE10" required></div>
    <div class="col-md-2">
      <select name="type" class="form-select form-select-sm">
        <option value="fixed">Fixed (BDT)</option>
        <option value="percent">Percent (%)</option>
      </select>
    </div>
    <div class="col-md-2"><input type="number" step="0.01" min="0.01" name="value" class="form-control form-control-sm" placeholder="Value" required></div>
    <div class="col-md-2"><input type="number" step="0.01" min="0" name="min_order_amount" class="form-control form-control-sm" placeholder="Min order (0)"></div>
    <div class="col-md-2"><input type="number" min="1" name="max_uses" class="form-control form-control-sm" placeholder="Max uses"></div>
    <div class="col-md-2 d-grid"><button type="submit" class="btn btn-sm btn-primary">Add Coupon</button></div>
  </form>
</div>

<div class="card border-0 shadow-sm">
  <div class="table-responsive">
    <table class="table table-hover align-middle mb-0">
      <thead class="table-light"><tr><th>Code</th><th>Discount</th><th>Min Order</th><th>Usage</th><th>Status</th><th class="text-end">Actions</th></tr></thead>
      <tbody>
        <?php foreach ($coupons as $c): ?>
          <tr>
            <td><code><?= e($c['code']) ?></code></td>
            <td><?= $c['type'] === 'percent' ? number_format((float)$c['value'], 1) . '%' : number_format((float)$c['value'], 2) . ' BDT' ?></td>
            <td><?= number_format((float)($c['min_order_amount'] ?? 0), 2) ?></td>
            <td><?= (int)($c['used_count'] ?? 0) ?><?= !empty($c['max_uses']) ? ' / ' . (int)$c['max_uses'] : '' ?></td>
            <td><span class="badge <?= $c['status'] === 'active' ? 'text-bg-success' : 'text-bg-secondary' ?>"><?= e($c['status']) ?></span></td>
            <td class="text-end">
              <form method="post" class="d-inline">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="toggle">
                <input type="hidden" name="id" value="<?= (int)$c['id'] ?>">
                <input type="hidden" name="status" value="<?= $c['status'] === 'active' ? 'inactive' : 'active' ?>">
                <button type="submit" class="btn btn-sm btn-outline-secondary"><?= $c['status'] === 'active' ? 'Disable' : 'Enable' ?></button>
              </form>
              <form method="post" class="d-inline">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="delete">
                <input type="hidden" name="id" value="<?= (int)$c['id'] ?>">
                <button type="submit" class="btn btn-sm btn-outline-danger" onclick="return confirm('Delete this coupon?')">&times;</button>
              </form>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>
<?php require_once __DIR__ . '/includes/footer.php'; ?>
