<?php
require_once __DIR__ . '/includes/auth.php';
require_permission('vendors.view', 'analytics.view');

$pageTitle = 'Vendor Performance Report';
$pdo = db();

$rows = $pdo->query(
    "SELECT v.id, v.name, v.status,
            COUNT(vo.id) AS total_orders,
            COALESCE(SUM(CASE WHEN vo.fulfillment_status <> 'cancelled' THEN vo.subtotal ELSE 0 END), 0) AS gmv_sales,
            COALESCE(SUM(CASE WHEN vo.fulfillment_status <> 'cancelled' THEN vo.commission_amount ELSE 0 END), 0) AS commission_earned,
            ROUND(AVG(CASE WHEN vo.packed_at IS NOT NULL THEN TIMESTAMPDIFF(MINUTE, vo.created_at, vo.packed_at) / 60.0 END), 1) AS avg_pack_hours,
            COUNT(CASE WHEN vo.fulfillment_status = 'cancelled' THEN 1 END) AS cancelled_orders,
            (SELECT COUNT(*) FROM products p WHERE p.vendor_id = v.id AND p.deleted_at IS NULL) AS total_products,
            (SELECT COUNT(*) FROM products p WHERE p.vendor_id = v.id AND p.deleted_at IS NULL AND p.approval_status = 'rejected') AS rejected_products
     FROM vendors v
     LEFT JOIN vendor_orders vo ON vo.vendor_id = v.id
     GROUP BY v.id
     ORDER BY gmv_sales DESC, v.id ASC"
)->fetchAll(PDO::FETCH_ASSOC);

$showPageTitle = false; // page renders its own heading block

require_once __DIR__ . '/includes/header.php';
?>
<div class="d-flex justify-content-between align-items-center mb-3">
  <h1 class="h4 mb-0">Vendor Performance Report</h1>
  <a href="<?= e(admin_url('vendors.php')) ?>" class="btn btn-outline-secondary btn-sm">Vendors</a>
</div>

<div class="card border-0 shadow-sm">
  <div class="table-responsive">
    <table class="table table-hover align-middle mb-0">
      <thead class="table-light">
        <tr>
          <th>Vendor</th>
          <th>Status</th>
          <th class="text-end">Orders</th>
          <th class="text-end">Avg Pack (h)</th>
          <th class="text-end">Cancel Rate</th>
          <th class="text-end">Rejection Rate</th>
          <th class="text-end">GMV Sales</th>
          <th class="text-end">Commission</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($rows)): ?>
          <tr><td colspan="8" class="text-center text-muted py-4">No vendors found.</td></tr>
        <?php else: ?>
          <?php foreach ($rows as $r): ?>
            <?php
              $totOrd = (int)$r['total_orders'];
              $cancRate = $totOrd > 0 ? round(((int)$r['cancelled_orders'] / $totOrd) * 100, 1) : 0.0;
              $totProd = (int)$r['total_products'];
              $rejRate = $totProd > 0 ? round(((int)$r['rejected_products'] / $totProd) * 100, 1) : 0.0;
            ?>
            <tr>
              <td class="fw-semibold"><?= e($r['name']) ?></td>
              <td><span class="badge text-bg-secondary"><?= e($r['status']) ?></span></td>
              <td class="text-end"><?= $totOrd ?></td>
              <td class="text-end"><?= $r['avg_pack_hours'] !== null ? number_format((float)$r['avg_pack_hours'], 1) . 'h' : '—' ?></td>
              <td class="text-end"><?= number_format($cancRate, 1) ?>%</td>
              <td class="text-end"><?= number_format($rejRate, 1) ?>%</td>
              <td class="text-end"><?= number_format((float)$r['gmv_sales'], 2) ?></td>
              <td class="text-end fw-semibold text-success"><?= number_format((float)$r['commission_earned'], 2) ?></td>
            </tr>
          <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>
<?php require_once __DIR__ . '/includes/footer.php'; ?>
