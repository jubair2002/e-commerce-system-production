<?php
/**
 * Seller Portal Stock Management (own products & variants via stock_adjust()).
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/../includes/inventory.php';

use App\Seller\ActivityLogger;

$sellerUser = vendor_require_login();
$scope = vendor_scoped();
$vid = $scope->forVendor();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $productId = (int)($_POST['product_id'] ?? 0);
    $variantId = !empty($_POST['variant_id']) ? (int)$_POST['variant_id'] : null;
    $delta = (int)($_POST['delta'] ?? 0);
    $reason = in_array($_POST['reason'] ?? '', ['manual_adjust', 'restock'], true) ? (string)$_POST['reason'] : 'manual_adjust';
    $note = trim((string)($_POST['note'] ?? 'Vendor stock adjustment'));

    $prod = $scope->ownProduct($productId);
    if ($prod === null) {
        flash('danger', t('common.not_found'));
        redirect(vendor_url('stock.php'));
    }
    if ($variantId !== null && $scope->ownVariant($variantId) === null) {
        flash('danger', t('common.not_found'));
        redirect(vendor_url('stock.php'));
    }

    if ($delta !== 0) {
        $ok = stock_adjust($productId, $variantId, $delta, $reason, null, $note, [
            'actor_type'     => 'vendor',
            'vendor_user_id' => (int)$sellerUser['id'],
        ]);
        if ($ok) {
            ActivityLogger::log(db(), $vid, (int)$sellerUser['id'], 'stock.adjust', "Product #{$productId} variant=" . ($variantId ?? 'none') . " delta={$delta} ({$reason})");
            flash('success', t('stock.updated'));
        } else {
            flash('danger', t('stock.insufficient'));
        }
    }
    redirect(vendor_url('stock.php'));
}

// Fetch own products + variants
$pdo = db();
$st = $pdo->prepare(
    "SELECT p.id, p.name, p.sku, p.product_type, p.stock, p.low_stock_threshold, p.approval_status, p.status
     FROM products p
     WHERE p.vendor_id = :vid AND p.deleted_at IS NULL
     ORDER BY p.id DESC"
);
$st->execute([':vid' => $vid]);
$products = $st->fetchAll(PDO::FETCH_ASSOC);

$varStmt = $pdo->prepare(
    "SELECT pv.id, pv.product_id, pv.sku, pv.stock
     FROM product_variants pv
     INNER JOIN products p ON p.id = pv.product_id
     WHERE p.vendor_id = :vid AND p.deleted_at IS NULL AND pv.status = 'active'
     ORDER BY pv.id ASC"
);
$varStmt->execute([':vid' => $vid]);
$varsByPid = [];
foreach ($varStmt->fetchAll(PDO::FETCH_ASSOC) as $vr) {
    $varsByPid[(int)$vr['product_id']][] = $vr;
}

$pageTitle = t('stock.title');
require_once __DIR__ . '/includes/header.php';
?>
<div class="d-flex justify-content-between align-items-center mb-3">
  <h1 class="h4 mb-0"><?= e(t('stock.title')) ?></h1>
  <a href="<?= e(vendor_url('products.php')) ?>" class="btn btn-outline-secondary btn-sm"><?= e(t('nav.products')) ?></a>
</div>

<div class="card border-0 shadow-sm">
  <div class="table-responsive">
    <table class="table table-hover align-middle mb-0">
      <thead class="table-light">
        <tr>
          <th>Product / Variant</th>
          <th>SKU</th>
          <th class="text-end">Stock</th>
          <th>Adjust (+/-)</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($products)): ?>
          <tr><td colspan="4" class="text-center text-muted py-4">No products yet.</td></tr>
        <?php else: ?>
          <?php foreach ($products as $p): ?>
            <?php if ($p['product_type'] === 'variable' && !empty($varsByPid[(int)$p['id']])): ?>
              <?php foreach ($varsByPid[(int)$p['id']] as $v): ?>
                <tr>
                  <td><strong><?= e($p['name']) ?></strong> <span class="text-muted small">(Variant #<?= (int)$v['id'] ?>)</span></td>
                  <td><code><?= e((string)($v['sku'] ?: '—')) ?></code></td>
                  <td class="text-end fw-semibold"><?= (int)$v['stock'] ?></td>
                  <td>
                    <form method="post" class="d-flex gap-1 align-items-center">
                      <?= csrf_field() ?>
                      <input type="hidden" name="product_id" value="<?= (int)$p['id'] ?>">
                      <input type="hidden" name="variant_id" value="<?= (int)$v['id'] ?>">
                      <input type="number" name="delta" class="form-control form-control-sm" style="width:90px" placeholder="+10 / -2" required>
                      <select name="reason" class="form-select form-select-sm" style="width:130px">
                        <option value="restock">Restock</option>
                        <option value="manual_adjust">Manual Adjust</option>
                      </select>
                      <button type="submit" class="btn btn-sm btn-primary"><?= e(t('common.save')) ?></button>
                    </form>
                  </td>
                </tr>
              <?php endforeach; ?>
            <?php else: ?>
              <tr>
                <td><strong><?= e($p['name']) ?></strong></td>
                <td><code><?= e((string)($p['sku'] ?: '—')) ?></code></td>
                <td class="text-end fw-semibold"><?= (int)$p['stock'] ?></td>
                <td>
                  <form method="post" class="d-flex gap-1 align-items-center">
                    <?= csrf_field() ?>
                    <input type="hidden" name="product_id" value="<?= (int)$p['id'] ?>">
                    <input type="number" name="delta" class="form-control form-control-sm" style="width:90px" placeholder="+10 / -2" required>
                    <select name="reason" class="form-select form-select-sm" style="width:130px">
                      <option value="restock">Restock</option>
                      <option value="manual_adjust">Manual Adjust</option>
                    </select>
                    <button type="submit" class="btn btn-sm btn-primary"><?= e(t('common.save')) ?></button>
                  </form>
                </td>
              </tr>
            <?php endif; ?>
          <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>
<?php require_once __DIR__ . '/includes/footer.php'; ?>
