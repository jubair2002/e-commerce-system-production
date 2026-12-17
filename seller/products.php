<?php
/**
 * Seller Portal Products List (own products only via ScopedQuery).
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/../includes/catalog.php';

use App\Domain\Catalog\VendorProductService;
use App\Seller\ActivityLogger;

$sellerUser = vendor_require_login();
$scope = vendor_scoped();
$vid = $scope->forVendor();
$pdo = db();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $action = (string)($_POST['action'] ?? '');
    $pid = (int)($_POST['product_id'] ?? 0);
    $prod = $scope->ownProduct($pid);
    if ($prod === null) {
        flash('danger', t('common.not_found'));
        redirect(vendor_url('products.php'));
    }

    if ($action === 'submit_review') {
        if (VendorProductService::submitForReview($pdo, $pid, $vid)) {
            ActivityLogger::log($pdo, $vid, (int)$sellerUser['id'], 'product.submit_review', "Submitted product #{$pid} for review");
            flash('success', t('products.submitted'));
        }
    } elseif ($action === 'toggle_pause') {
        $target = ($prod['status'] === 'active') ? 'inactive' : 'active';
        $res = VendorProductService::togglePause($pdo, $pid, $vid, $target);
        if ($res['ok']) {
            ActivityLogger::log($pdo, $vid, (int)$sellerUser['id'], 'product.status', "Product #{$pid} set to {$target}");
            flash('success', t('products.status_updated'));
        } else {
            flash('danger', $res['error'] ?? t('products.held_by_admin'));
        }
    } elseif ($action === 'archive') {
        if (VendorProductService::archive($pdo, $pid, $vid)) {
            ActivityLogger::log($pdo, $vid, (int)$sellerUser['id'], 'product.archive', "Archived product #{$pid}");
            flash('success', t('products.archived'));
        }
    }
    redirect(vendor_url('products.php'));
}

$search = trim((string)($_GET['q'] ?? ''));
$appFilter = trim((string)($_GET['approval'] ?? ''));

$where = ['p.vendor_id = :vid', 'p.deleted_at IS NULL'];
$params = [':vid' => $vid];
if ($search !== '') {
    $where[] = '(p.name LIKE :q OR p.sku LIKE :q2)';
    $params[':q'] = '%' . $search . '%';
    $params[':q2'] = '%' . $search . '%';
}
if (in_array($appFilter, ['draft', 'pending_review', 'approved', 'rejected'], true)) {
    $where[] = 'p.approval_status = :app';
    $params[':app'] = $appFilter;
}

$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = 25;
$offset = ($page - 1) * $perPage;
$cntStmt = $pdo->prepare('SELECT COUNT(*) FROM products p WHERE ' . implode(' AND ', $where));
$cntStmt->execute($params);
$totalProducts = (int)$cntStmt->fetchColumn();
$totalPages = max(1, (int)ceil($totalProducts / $perPage));

$sql = "SELECT p.*, c.name AS category_name,
               COALESCE(vps.total_stock, p.stock) AS calc_stock
        FROM products p
        LEFT JOIN categories c ON c.id = p.category_id
        LEFT JOIN v_product_stock vps ON vps.product_id = p.id
        WHERE " . implode(' AND ', $where) . "
        ORDER BY p.id DESC
        LIMIT {$perPage} OFFSET {$offset}";
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

$pageTitle = t('products.title');
require_once __DIR__ . '/includes/header.php';
?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
  <h1 class="h4 mb-0"><?= e(t('products.title')) ?></h1>
  <a href="<?= e(vendor_url('product_form.php')) ?>" class="btn btn-primary btn-sm">
    <i class="bi bi-plus-lg me-1"></i><?= e(t('products.add')) ?>
  </a>
</div>

<div class="card border-0 shadow-sm mb-3">
  <div class="card-body py-2">
    <form method="get" class="row g-2 align-items-center">
      <div class="col-md-5">
        <input type="text" name="q" value="<?= e($search) ?>" class="form-control form-control-sm" placeholder="Search name or SKU...">
      </div>
      <div class="col-md-3">
        <select name="approval" class="form-select form-select-sm">
          <option value="">All Approval States</option>
          <?php foreach (['draft', 'pending_review', 'approved', 'rejected'] as $st): ?>
            <option value="<?= $st ?>" <?= $appFilter === $st ? 'selected' : '' ?>><?= ucwords(str_replace('_', ' ', $st)) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="col-auto">
        <button type="submit" class="btn btn-sm btn-secondary"><?= e(t('common.filter')) ?></button>
        <a href="<?= e(vendor_url('products.php')) ?>" class="btn btn-sm btn-link"><?= e(t('common.reset')) ?></a>
      </div>
    </form>
  </div>
</div>

<div class="card border-0 shadow-sm">
  <div class="table-responsive">
    <table class="table table-hover align-middle mb-0">
      <thead class="table-light">
        <tr>
          <th>Product</th>
          <th>SKU</th>
          <th>Price</th>
          <th class="text-end">Stock</th>
          <th>Approval</th>
          <th>Visibility</th>
          <th class="text-end"><?= e(t('common.actions')) ?></th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($rows)): ?>
          <tr><td colspan="7" class="text-center text-muted py-4">No products found.</td></tr>
        <?php else: ?>
          <?php foreach ($rows as $p): ?>
            <?php
              $appBadge = match ($p['approval_status']) {
                  'approved' => 'text-bg-success',
                  'pending_review' => 'text-bg-warning text-dark',
                  'rejected' => 'text-bg-danger',
                  default => 'text-bg-secondary',
              };
            ?>
            <tr>
              <td>
                <div class="fw-semibold"><?= e($p['name']) ?></div>
                <div class="small text-muted"><?= e((string)($p['category_name'] ?: 'Uncategorized')) ?></div>
                <?php if ($p['approval_status'] === 'rejected' && !empty($p['rejection_reason'])): ?>
                  <div class="small text-danger mt-1">Reason: <?= e($p['rejection_reason']) ?></div>
                <?php endif; ?>
                <?php if ((int)$p['admin_hold'] === 1): ?>
                  <span class="badge text-bg-danger mt-1">Admin Hold</span>
                <?php endif; ?>
              </td>
              <td><code><?= e((string)($p['sku'] ?: '—')) ?></code></td>
              <td><?= number_format((float)($p['sale_price'] ?: $p['price']), 2) ?></td>
              <td class="text-end"><?= (int)$p['calc_stock'] ?></td>
              <td><span class="badge <?= $appBadge ?>"><?= e(ucwords(str_replace('_', ' ', $p['approval_status']))) ?></span></td>
              <td><span class="badge <?= $p['status'] === 'active' ? 'text-bg-success' : 'text-bg-secondary' ?>"><?= e(ucfirst($p['status'])) ?></span></td>
              <td class="text-end">
                <a href="<?= e(vendor_url('product_form.php?id=' . (int)$p['id'])) ?>" class="btn btn-sm btn-outline-primary">Edit</a>
                <?php if (in_array($p['approval_status'], ['draft', 'rejected'], true)): ?>
                  <form method="post" class="d-inline">
                    <?= csrf_field() ?>
                    <input type="hidden" name="product_id" value="<?= (int)$p['id'] ?>">
                    <input type="hidden" name="action" value="submit_review">
                    <button type="submit" class="btn btn-sm btn-success"><?= e(t('products.submit_review')) ?></button>
                  </form>
                <?php elseif ($p['approval_status'] === 'approved' && (int)$p['admin_hold'] === 0): ?>
                  <form method="post" class="d-inline">
                    <?= csrf_field() ?>
                    <input type="hidden" name="product_id" value="<?= (int)$p['id'] ?>">
                    <input type="hidden" name="action" value="toggle_pause">
                    <button type="submit" class="btn btn-sm btn-outline-warning">
                      <?= $p['status'] === 'active' ? e(t('products.pause')) : e(t('products.unpause')) ?>
                    </button>
                  </form>
                <?php endif; ?>
                <form method="post" class="d-inline">
                  <?= csrf_field() ?>
                  <input type="hidden" name="product_id" value="<?= (int)$p['id'] ?>">
                  <input type="hidden" name="action" value="archive">
                  <button type="submit" class="btn btn-sm btn-outline-danger" onclick="return confirm('Archive this product?')"><?= e(t('products.archive')) ?></button>
                </form>
              </td>
            </tr>
          <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>
<?php require_once __DIR__ . '/includes/footer.php'; ?>
