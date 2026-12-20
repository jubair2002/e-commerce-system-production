<?php
require_once __DIR__ . '/includes/auth.php';
require_permission('vendors.approve');

use App\Domain\Catalog\VendorProductService;

$pageTitle = 'Vendor Product Approvals';
$pdo = db();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $action = (string)($_POST['action'] ?? '');
    $adminId = (int)(current_user()['id'] ?? 0);

    if ($action === 'approve_product') {
        $pid = (int)($_POST['product_id'] ?? 0);
        if (VendorProductService::approveProduct($pdo, $pid, $adminId)) {
            log_activity('vendor.product.approve', "Approved vendor product #{$pid}");
            flash('success', "Product #{$pid} approved and activated.");
        }
    } elseif ($action === 'reject_product') {
        $pid = (int)($_POST['product_id'] ?? 0);
        $reason = trim((string)($_POST['rejection_reason'] ?? ''));
        if ($reason === '') {
            flash('danger', 'Rejection reason is required.');
        } elseif (VendorProductService::rejectProduct($pdo, $pid, $reason, $adminId)) {
            log_activity('vendor.product.reject', "Rejected vendor product #{$pid}: {$reason}");
            flash('warning', "Product #{$pid} rejected.");
        }
    } elseif ($action === 'toggle_hold') {
        $pid = (int)($_POST['product_id'] ?? 0);
        $hold = ((int)($_POST['hold'] ?? 0) === 1);
        if (VendorProductService::setAdminHold($pdo, $pid, $hold)) {
            log_activity('vendor.product.hold', "Product #{$pid} admin_hold=" . ($hold ? '1' : '0'));
            flash('success', $hold ? 'Admin hold enabled.' : 'Admin hold cleared.');
        }
    } elseif ($action === 'approve_change') {
        $cid = (int)($_POST['change_id'] ?? 0);
        $pdo->prepare("UPDATE vendor_product_changes SET review_status = 'approved', reviewed_by = :aid, reviewed_at = NOW() WHERE id = :id AND review_status = 'pending'")
            ->execute([':aid' => $adminId, ':id' => $cid]);
        log_activity('vendor.change.approve', "Approved product change #{$cid}");
        flash('success', "Change #{$cid} marked approved.");
    } elseif ($action === 'revert_change') {
        $cid = (int)($_POST['change_id'] ?? 0);
        if (VendorProductService::revertChange($pdo, $cid, $adminId)) {
            log_activity('vendor.change.revert', "Reverted product change #{$cid}");
            flash('warning', "Change #{$cid} reverted to previous values.");
        } else {
            flash('danger', 'Unable to revert change.');
        }
    }
    admin_redirect('product_approvals.php');
}

$pendingProducts = $pdo->query(
    "SELECT p.*, v.name AS vendor_name, c.name AS category_name
     FROM products p
     INNER JOIN vendors v ON v.id = p.vendor_id
     LEFT JOIN categories c ON c.id = p.category_id
     WHERE p.vendor_id IS NOT NULL AND p.deleted_at IS NULL AND p.approval_status = 'pending_review'
     ORDER BY p.updated_at ASC"
)->fetchAll(PDO::FETCH_ASSOC);

$pendingChanges = $pdo->query(
    "SELECT vpc.*, p.name AS product_name, p.admin_hold, v.name AS vendor_name
     FROM vendor_product_changes vpc
     INNER JOIN products p ON p.id = vpc.product_id
     INNER JOIN vendors v ON v.id = vpc.vendor_id
     WHERE vpc.review_status = 'pending'
     ORDER BY vpc.created_at ASC"
)->fetchAll(PDO::FETCH_ASSOC);

$showPageTitle = false; // page renders its own heading block

require_once __DIR__ . '/includes/header.php';
?>
<div class="d-flex justify-content-between align-items-center mb-3">
  <div>
    <h1 class="h4 mb-0">Vendor Product Approvals</h1>
    <div class="text-muted small">Review new submissions and post-approval content edits.</div>
  </div>
  <a href="<?= e(admin_url('products.php')) ?>" class="btn btn-outline-secondary btn-sm">All Products</a>
</div>

<div class="card border-0 shadow-sm mb-4">
  <div class="card-header bg-body"><h2 class="h6 mb-0">Pending New Product Reviews (<?= count($pendingProducts) ?>)</h2></div>
  <div class="table-responsive">
    <table class="table align-middle mb-0">
      <thead class="table-light">
        <tr><th>Product</th><th>Vendor</th><th>SKU / Price</th><th class="text-end">Actions</th></tr>
      </thead>
      <tbody>
        <?php if (empty($pendingProducts)): ?>
          <tr><td colspan="4" class="text-center text-muted py-4">No products awaiting review.</td></tr>
        <?php else: ?>
          <?php foreach ($pendingProducts as $p): ?>
            <tr>
              <td>
                <div class="fw-semibold"><?= e($p['name']) ?></div>
                <div class="small text-muted"><?= e((string)($p['category_name'] ?: 'Uncategorized')) ?></div>
              </td>
              <td><?= e($p['vendor_name']) ?></td>
              <td><code><?= e((string)($p['sku'] ?: '—')) ?></code> · <?= number_format((float)$p['price'], 2) ?> BDT</td>
              <td class="text-end">
                <form method="post" class="d-inline">
                  <?= csrf_field() ?>
                  <input type="hidden" name="action" value="approve_product">
                  <input type="hidden" name="product_id" value="<?= (int)$p['id'] ?>">
                  <button type="submit" class="btn btn-sm btn-success">Approve</button>
                </form>
                <form method="post" class="d-inline-flex gap-1 align-items-center">
                  <?= csrf_field() ?>
                  <input type="hidden" name="action" value="reject_product">
                  <input type="hidden" name="product_id" value="<?= (int)$p['id'] ?>">
                  <input type="text" name="rejection_reason" class="form-control form-control-sm" style="width:180px" placeholder="Rejection reason" required>
                  <button type="submit" class="btn btn-sm btn-danger">Reject</button>
                </form>
              </td>
            </tr>
          <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<div class="card border-0 shadow-sm">
  <div class="card-header bg-body"><h2 class="h6 mb-0">Post-Approval Content Changes (<?= count($pendingChanges) ?>)</h2></div>
  <div class="table-responsive">
    <table class="table align-middle mb-0">
      <thead class="table-light">
        <tr><th>Product / Vendor</th><th>Previous Values</th><th>New Values</th><th class="text-end">Actions</th></tr>
      </thead>
      <tbody>
        <?php if (empty($pendingChanges)): ?>
          <tr><td colspan="4" class="text-center text-muted py-4">No pending change reviews.</td></tr>
        <?php else: ?>
          <?php foreach ($pendingChanges as $ch): ?>
            <?php
              $prev = json_decode((string)$ch['previous_json'], true) ?: [];
              $next = json_decode((string)$ch['new_json'], true) ?: [];
            ?>
            <tr>
              <td>
                <div class="fw-semibold"><?= e($ch['product_name']) ?></div>
                <div class="small text-muted"><?= e($ch['vendor_name']) ?> · <?= e($ch['created_at']) ?></div>
              </td>
              <td class="small">
                <?php foreach ($prev as $k => $v): ?>
                  <div><strong><?= e((string)$k) ?>:</strong> <?= e((string)$v) ?></div>
                <?php endforeach; ?>
              </td>
              <td class="small">
                <?php foreach ($next as $k => $v): ?>
                  <div><strong><?= e((string)$k) ?>:</strong> <?= e((string)$v) ?></div>
                <?php endforeach; ?>
              </td>
              <td class="text-end">
                <form method="post" class="d-inline">
                  <?= csrf_field() ?>
                  <input type="hidden" name="action" value="approve_change">
                  <input type="hidden" name="change_id" value="<?= (int)$ch['id'] ?>">
                  <button type="submit" class="btn btn-sm btn-outline-success">Approve</button>
                </form>
                <form method="post" class="d-inline">
                  <?= csrf_field() ?>
                  <input type="hidden" name="action" value="revert_change">
                  <input type="hidden" name="change_id" value="<?= (int)$ch['id'] ?>">
                  <button type="submit" class="btn btn-sm btn-outline-warning">Revert</button>
                </form>
                <form method="post" class="d-inline">
                  <?= csrf_field() ?>
                  <input type="hidden" name="action" value="toggle_hold">
                  <input type="hidden" name="product_id" value="<?= (int)$ch['product_id'] ?>">
                  <input type="hidden" name="hold" value="<?= (int)$ch['admin_hold'] === 1 ? 0 : 1 ?>">
                  <button type="submit" class="btn btn-sm btn-outline-danger"><?= (int)$ch['admin_hold'] === 1 ? 'Release Hold' : 'Hold Product' ?></button>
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
