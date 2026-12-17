<?php
require_once __DIR__ . '/includes/auth.php';
require_permission('settings.general');

$pageTitle = 'Shipping Methods';
$pdo = db();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $action = (string)($_POST['action'] ?? '');
    if ($action === 'create') {
        $name = trim((string)($_POST['name'] ?? ''));
        $zone = trim((string)($_POST['zone'] ?? 'Everywhere'));
        $cost = round((float)($_POST['cost'] ?? 0), 2);
        $freeOver = $_POST['free_over'] !== '' ? round((float)$_POST['free_over'], 2) : null;
        if ($name === '') {
            flash('danger', 'Shipping method name is required.');
        } else {
            $pdo->prepare(
                "INSERT INTO shipping_methods (name, zone, cost, free_over, cod_allowed, status)
                 VALUES (:n, :z, :c, :f, 1, 'active')"
            )->execute([':n' => $name, ':z' => $zone, ':c' => $cost, ':f' => $freeOver]);
            cache_invalidate_shipping();
            log_activity('shipping.create', "Created shipping method {$name}");
            flash('success', "Shipping method {$name} added.");
        }
        admin_redirect('shipping_methods.php');
    }
    if ($action === 'toggle') {
        $id = (int)($_POST['id'] ?? 0);
        $st = ($_POST['status'] ?? 'inactive') === 'active' ? 'active' : 'inactive';
        $pdo->prepare('UPDATE shipping_methods SET status = :st WHERE id = :id')->execute([':st' => $st, ':id' => $id]);
        cache_invalidate_shipping();
        flash('success', 'Shipping method updated.');
        admin_redirect('shipping_methods.php');
    }
    if ($action === 'delete') {
        $id = (int)($_POST['id'] ?? 0);
        $pdo->prepare('DELETE FROM shipping_methods WHERE id = :id')->execute([':id' => $id]);
        cache_invalidate_shipping();
        flash('success', 'Shipping method deleted.');
        admin_redirect('shipping_methods.php');
    }
}

$methods = $pdo->query('SELECT * FROM shipping_methods ORDER BY id ASC')->fetchAll(PDO::FETCH_ASSOC);
require_once __DIR__ . '/includes/header.php';
?>
<div class="d-flex justify-content-between align-items-center mb-3">
  <h1 class="h4 mb-0">Shipping Methods</h1>
  <a href="<?= e(admin_url('settings.php')) ?>" class="btn btn-outline-secondary btn-sm">Store Settings</a>
</div>

<div class="card border-0 shadow-sm mb-4">
  <div class="card-header bg-body"><h2 class="h6 mb-0">Add Shipping Method</h2></div>
  <form method="post" class="card-body row g-2">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="create">
    <div class="col-md-4"><input type="text" name="name" class="form-control form-control-sm" placeholder="Inside Dhaka" required></div>
    <div class="col-md-3"><input type="text" name="zone" class="form-control form-control-sm" value="Everywhere" placeholder="Zone"></div>
    <div class="col-md-2"><input type="number" step="0.01" min="0" name="cost" class="form-control form-control-sm" placeholder="Cost (BDT)" required></div>
    <div class="col-md-2"><input type="number" step="0.01" min="0" name="free_over" class="form-control form-control-sm" placeholder="Free over"></div>
    <div class="col-md-1 d-grid"><button type="submit" class="btn btn-sm btn-primary">Add</button></div>
  </form>
</div>

<div class="card border-0 shadow-sm">
  <div class="table-responsive">
    <table class="table table-hover align-middle mb-0">
      <thead class="table-light"><tr><th>Name</th><th>Zone</th><th class="text-end">Cost</th><th class="text-end">Free Over</th><th>Status</th><th class="text-end">Actions</th></tr></thead>
      <tbody>
        <?php foreach ($methods as $m): ?>
          <tr>
            <td class="fw-semibold"><?= e($m['name']) ?></td>
            <td><?= e($m['zone']) ?></td>
            <td class="text-end"><?= number_format((float)$m['cost'], 2) ?></td>
            <td class="text-end"><?= $m['free_over'] !== null ? number_format((float)$m['free_over'], 2) : '—' ?></td>
            <td><span class="badge <?= $m['status'] === 'active' ? 'text-bg-success' : 'text-bg-secondary' ?>"><?= e($m['status']) ?></span></td>
            <td class="text-end">
              <form method="post" class="d-inline">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="toggle">
                <input type="hidden" name="id" value="<?= (int)$m['id'] ?>">
                <input type="hidden" name="status" value="<?= $m['status'] === 'active' ? 'inactive' : 'active' ?>">
                <button type="submit" class="btn btn-sm btn-outline-secondary"><?= $m['status'] === 'active' ? 'Disable' : 'Enable' ?></button>
              </form>
              <form method="post" class="d-inline">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="delete">
                <input type="hidden" name="id" value="<?= (int)$m['id'] ?>">
                <button type="submit" class="btn btn-sm btn-outline-danger" onclick="return confirm('Delete this shipping method?')">&times;</button>
              </form>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>
<?php require_once __DIR__ . '/includes/footer.php'; ?>
