<?php
/**
 * Seller Portal Dashboard (V8).
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';

use App\Domain\Vendor\BalanceService;

$sellerUser = vendor_require_login();
$scope = vendor_scoped();
$vid = $scope->forVendor();
$pdo = db();

$stStats = $pdo->prepare(
    "SELECT
        COUNT(CASE WHEN DATE(created_at) = CURDATE() AND fulfillment_status <> 'cancelled' THEN 1 END) AS today_orders,
        COALESCE(SUM(CASE WHEN DATE(created_at) = CURDATE() AND fulfillment_status <> 'cancelled' THEN subtotal ELSE 0 END), 0) AS today_sales,
        COUNT(CASE WHEN created_at >= DATE_FORMAT(CURDATE(), '%Y-%m-01') AND fulfillment_status <> 'cancelled' THEN 1 END) AS month_orders,
        COALESCE(SUM(CASE WHEN created_at >= DATE_FORMAT(CURDATE(), '%Y-%m-01') AND fulfillment_status <> 'cancelled' THEN subtotal ELSE 0 END), 0) AS month_sales,
        COUNT(CASE WHEN fulfillment_status IN ('pending','accepted') THEN 1 END) AS waiting_pack
     FROM vendor_orders
     WHERE vendor_id = :vid"
);
$stStats->execute([':vid' => $vid]);
$stats = $stStats->fetch(PDO::FETCH_ASSOC) ?: [];

$stProd = $pdo->prepare(
    "SELECT
        COUNT(CASE WHEN approval_status = 'pending_review' THEN 1 END) AS pending_reviews,
        COUNT(CASE WHEN approval_status = 'rejected' THEN 1 END) AS rejected_count,
        COUNT(CASE WHEN approval_status = 'approved' AND status = 'active' AND track_inventory = 1 AND stock <= COALESCE(low_stock_threshold, 5) THEN 1 END) AS low_stock_count
     FROM products
     WHERE vendor_id = :vid AND deleted_at IS NULL"
);
$stProd->execute([':vid' => $vid]);
$pStats = $stProd->fetch(PDO::FETCH_ASSOC) ?: [];

$balances = null;
if (vendor_is_owner()) {
    $balances = (new BalanceService($pdo))->getBalances($vid);
}

$pageTitle = t('dashboard.title');
require_once __DIR__ . '/includes/header.php';
?>
<h1 class="h4 mb-3"><?= e(t('dashboard.title')) ?></h1>

<div class="row g-3 mb-4">
  <div class="col-md-3">
    <div class="card border-0 shadow-sm"><div class="card-body">
      <div class="text-muted small">Today Orders / Sales</div>
      <div class="h4 mb-0"><?= (int)($stats['today_orders'] ?? 0) ?> · <?= number_format((float)($stats['today_sales'] ?? 0), 2) ?></div>
    </div></div>
  </div>
  <div class="col-md-3">
    <div class="card border-0 shadow-sm"><div class="card-body">
      <div class="text-muted small">Month Orders / Sales</div>
      <div class="h4 mb-0"><?= (int)($stats['month_orders'] ?? 0) ?> · <?= number_format((float)($stats['month_sales'] ?? 0), 2) ?></div>
    </div></div>
  </div>
  <div class="col-md-3">
    <div class="card border-0 shadow-sm"><div class="card-body">
      <div class="text-muted small">Waiting to Pack</div>
      <div class="h4 mb-0 text-warning"><?= (int)($stats['waiting_pack'] ?? 0) ?></div>
      <a href="<?= e(vendor_url('orders.php?status=pending')) ?>" class="small text-decoration-none">View orders &rarr;</a>
    </div></div>
  </div>
  <div class="col-md-3">
    <div class="card border-0 shadow-sm"><div class="card-body">
      <div class="text-muted small">Low Stock / Approvals</div>
      <div class="h4 mb-0"><?= (int)($pStats['low_stock_count'] ?? 0) ?> low · <?= (int)($pStats['pending_reviews'] ?? 0) ?> pending</div>
      <?php if ((int)($pStats['rejected_count'] ?? 0) > 0): ?>
        <span class="badge text-bg-danger"><?= (int)$pStats['rejected_count'] ?> rejected</span>
      <?php endif; ?>
    </div></div>
  </div>
</div>

<?php if ($balances !== null): ?>
<div class="row g-3">
  <div class="col-md-6">
    <div class="card border-0 shadow-sm"><div class="card-body d-flex justify-content-between align-items-center">
      <div>
        <div class="text-muted small"><?= e(t('earnings.available')) ?></div>
        <div class="h3 mb-0 text-success"><?= number_format($balances['available'], 2) ?> BDT</div>
      </div>
      <a href="<?= e(vendor_url('earnings.php')) ?>" class="btn btn-sm btn-outline-primary"><?= e(t('nav.earnings')) ?></a>
    </div></div>
  </div>
  <div class="col-md-6">
    <div class="card border-0 shadow-sm"><div class="card-body">
      <div class="text-muted small"><?= e(t('earnings.pending')) ?></div>
      <div class="h3 mb-0 text-warning"><?= number_format($balances['pending'], 2) ?> BDT</div>
    </div></div>
  </div>
</div>
<?php endif; ?>
<?php require_once __DIR__ . '/includes/footer.php'; ?>
