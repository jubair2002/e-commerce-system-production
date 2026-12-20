<?php
/**
 * Product Validation & Unit Economics Dashboard.
 * Internal-only product testing identity, RMB->BDT landed cost, gross margin,
 * and full conversion funnel (views -> ATC -> checkout -> orders -> cancel/return).
 */
require_once __DIR__ . '/includes/auth.php';
require_permission('analytics.view');

product_validation_ensure_columns();

$pageTitle = 'Product Validation & Unit Economics';
$pdo       = db();

// -------------------------------------------------------------
// POST Handlers
// -------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'update_testing_status') {
        require_permission('products.edit');
        $pid     = (int)($_POST['product_id'] ?? 0);
        $statuses = product_validation_statuses();
        $newSt   = (string)($_POST['testing_status'] ?? 'testing');
        if ($pid > 0 && isset($statuses[$newSt])) {
            $pdo->prepare("UPDATE products SET testing_status = :st WHERE id = :id")
                ->execute([':st' => $newSt, ':id' => $pid]);
            log_activity('product.validation_status', "Updated product #{$pid} testing status to {$newSt}");
            flash('success', 'Validation status updated.');
        }
        admin_redirect('product_validation.php?' . http_build_query($_GET));
    }

    if ($action === 'save_rmb_rate') {
        require_permission('products.edit', 'settings.general');
        $rateRaw = trim((string)($_POST['sourcing_rmb_bdt_rate'] ?? '16.50'));
        if (!is_numeric($rateRaw) || (float)$rateRaw <= 0 || (float)$rateRaw > 1000) {
            flash('danger', 'Please enter a valid RMB to BDT exchange rate.');
        } else {
            $rate = number_format((float)$rateRaw, 2, '.', '');
            update_setting('sourcing_rmb_bdt_rate', $rate);
            log_activity('settings.rmb_rate', "Updated default RMB->BDT rate to {$rate}");
            flash('success', "Default RMB → BDT rate saved ({$rate}).");
        }
        admin_redirect('product_validation.php');
    }

    if ($action === 'backfill_testing_codes') {
        require_permission('products.edit');
        $missing = $pdo->query("SELECT id FROM products WHERE (testing_code IS NULL OR testing_code = '') AND deleted_at IS NULL")->fetchAll(PDO::FETCH_COLUMN) ?: [];
        $upd = $pdo->prepare("UPDATE products SET testing_code = :tc WHERE id = :id");
        foreach ($missing as $pid) {
            $upd->execute([':tc' => product_generate_testing_code((int)$pid), ':id' => (int)$pid]);
        }
        flash('success', 'Assigned internal testing IDs to ' . count($missing) . ' product(s).');
        admin_redirect('product_validation.php');
    }
}

// -------------------------------------------------------------
// Filters
// -------------------------------------------------------------
$from = trim((string)($_GET['from'] ?? date('Y-m-d', strtotime('-29 days'))));
$to   = trim((string)($_GET['to'] ?? date('Y-m-d')));
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) $from = date('Y-m-d', strtotime('-29 days'));
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) $to = date('Y-m-d');
if ($from > $to) { $tmp = $from; $from = $to; $to = $tmp; }

$search  = trim((string)($_GET['q'] ?? ''));
$tStatus = trim((string)($_GET['testing_status'] ?? ''));
$catId   = (int)($_GET['category_id'] ?? 0);

$rows = analytics_query_validation_scorecard($from, $to, [
    'q'              => $search,
    'testing_status' => $tStatus,
    'category_id'    => $catId,
]);

// CSV Export
if (($_GET['export'] ?? '') === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="product_validation_' . date('Ymd_His') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, [
        'Testing ID', 'Validation Status', 'Product Name', 'SKU', 'Category',
        'Cost (RMB)', 'Exchange Rate', 'Purchase Cost (BDT)', 'Freight & Customs (BDT)',
        'Landed Cost (BDT)', 'Selling Price (BDT)', 'Gross Margin (BDT)', 'Gross Margin (%)',
        'Product Views', 'Add to Cart', 'Add-to-Cart Rate (%)', 'Checkout Starts',
        'Checkout Conversion (%)', 'Actual Orders', 'Units Sold', 'Cancelled Orders',
        'Returned Units', 'Cancel & Return Rate (%)'
    ], ',', '"', "\\");

    foreach ($rows as $r) {
        fputcsv($out, [
            $r['testing_code'] ?: '',
            $r['testing_status'] ?: 'testing',
            $r['name'],
            $r['sku'] ?: '',
            $r['category_name'] ?: '',
            $r['cost_rmb'] !== null ? number_format((float)$r['cost_rmb'], 2, '.', '') : '',
            number_format((float)$r['rmb_exchange_rate'], 4, '.', ''),
            $r['cost_bdt'] !== null ? number_format((float)$r['cost_bdt'], 2, '.', '') : '',
            number_format((float)$r['freight_customs_bdt'], 2, '.', ''),
            $r['landed_cost_bdt'] !== null ? number_format((float)$r['landed_cost_bdt'], 2, '.', '') : '',
            number_format((float)$r['selling_price_bdt'], 2, '.', ''),
            $r['gross_margin_bdt'] !== null ? number_format((float)$r['gross_margin_bdt'], 2, '.', '') : '',
            $r['gross_margin_pct'] !== null ? $r['gross_margin_pct'] : '',
            (int)$r['views'],
            (int)$r['add_to_cart'],
            $r['add_to_cart_rate'],
            (int)$r['checkout_starts'],
            $r['checkout_conversion'],
            (int)$r['actual_orders'],
            (int)$r['units_sold'],
            (int)$r['cancelled_orders'],
            (int)$r['return_count'],
            $r['cancel_return_rate'],
        ], ',', '"', "\\");
    }
    fclose($out);
    exit;
}

// Aggregate summary KPIs
$totProducts  = count($rows);
$totViews     = 0;
$totAtc       = 0;
$totCheckouts = 0;
$totOrders    = 0;
$totTotalOrd  = 0;
$totCancelled = 0;
$totReturns   = 0;
$marginSum    = 0.0;
$marginCnt    = 0;
$missingCodes = 0;

foreach ($rows as $r) {
    $totViews     += (int)$r['views'];
    $totAtc       += (int)$r['add_to_cart'];
    $totCheckouts += (int)$r['checkout_starts'];
    $totOrders    += (int)$r['actual_orders'];
    $totTotalOrd  += (int)$r['total_orders'];
    $totCancelled += (int)$r['cancelled_orders'];
    $totReturns   += (int)$r['return_count'];
    if ($r['gross_margin_pct'] !== null) {
        $marginSum += (float)$r['gross_margin_pct'];
        $marginCnt++;
    }
    if (empty($r['testing_code'])) {
        $missingCodes++;
    }
}

$avgMarginPct  = $marginCnt > 0 ? round($marginSum / $marginCnt, 1) : 0.0;
$overallAtc    = $totViews > 0 ? round(($totAtc / $totViews) * 100, 1) : 0.0;
$chkBase       = $totCheckouts > 0 ? $totCheckouts : $totAtc;
$overallChk    = $chkBase > 0 ? round(($totOrders / $chkBase) * 100, 1) : 0.0;
$overallCancel = $totTotalOrd > 0 ? round((($totCancelled + $totReturns) / $totTotalOrd) * 100, 1) : 0.0;

$categories = $pdo->query("SELECT id, name FROM categories WHERE status = 'active' ORDER BY name ASC")->fetchAll() ?: [];
$statuses   = product_validation_statuses();
$defaultRmbRate = (float)setting('sourcing_rmb_bdt_rate', '16.50');
$canEdit    = has_permission('products.edit') || has_role('admin');

$showPageTitle = false; // page renders its own heading block

include __DIR__ . '/includes/header.php';
?>

<div class="d-flex flex-wrap justify-content-between align-items-center mb-4 gap-2">
  <div>
    <h4 class="fw-bold mb-1"><i class="bi bi-clipboard2-data text-primary me-2"></i> Product Validation &amp; Unit Economics</h4>
    <p class="text-muted small mb-0">Internal testing scorecard: RMB sourcing cost, landed BDT economics, margin, and conversion funnel.</p>
  </div>

  <div class="d-flex flex-wrap align-items-center gap-2">
    <?php if ($canEdit && $missingCodes > 0): ?>
      <form method="post" class="d-inline">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="backfill_testing_codes">
        <button type="submit" class="btn btn-outline-primary btn-sm">
          <i class="bi bi-magic me-1"></i> Assign Testing IDs (<?= $missingCodes ?>)
        </button>
      </form>
    <?php endif; ?>

    <a href="?<?= e(http_build_query(array_merge($_GET, ['export' => 'csv']))) ?>" class="btn btn-outline-secondary btn-sm">
      <i class="bi bi-file-earmark-spreadsheet me-1"></i> Export CSV
    </a>
  </div>
</div>

<!-- Filters & RMB Rate Bar -->
<div class="row g-3 mb-4">
  <div class="col-lg-9">
    <form class="card card-body py-2 px-3 shadow-sm border-0" method="get">
      <div class="row g-2 align-items-end">
        <div class="col-sm-3">
          <label class="form-label small text-muted mb-1">Search</label>
          <input type="text" name="q" class="form-control form-control-sm" value="<?= e($search) ?>" placeholder="Testing ID, Name, SKU...">
        </div>
        <div class="col-sm-2">
          <label class="form-label small text-muted mb-1">Status</label>
          <select name="testing_status" class="form-select form-select-sm">
            <option value="">All Statuses</option>
            <?php foreach ($statuses as $k => $meta): ?>
              <option value="<?= e($k) ?>" <?= $tStatus === $k ? 'selected' : '' ?>><?= e($meta['label']) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="col-sm-2">
          <label class="form-label small text-muted mb-1">Category</label>
          <select name="category_id" class="form-select form-select-sm">
            <option value="0">All Categories</option>
            <?php foreach ($categories as $c): ?>
              <option value="<?= (int)$c['id'] ?>" <?= $catId === (int)$c['id'] ? 'selected' : '' ?>><?= e($c['name']) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="col-sm-2">
          <label class="form-label small text-muted mb-1">From</label>
          <input type="date" name="from" class="form-control form-control-sm" value="<?= e($from) ?>">
        </div>
        <div class="col-sm-2">
          <label class="form-label small text-muted mb-1">To</label>
          <input type="date" name="to" class="form-control form-control-sm" value="<?= e($to) ?>">
        </div>
        <div class="col-sm-1 d-grid">
          <button type="submit" class="btn btn-dark btn-sm">Filter</button>
        </div>
      </div>
    </form>
  </div>

  <?php if ($canEdit): ?>
    <div class="col-lg-3">
      <form class="card card-body py-2 px-3 shadow-sm border-0" method="post">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="save_rmb_rate">
        <label class="form-label small text-muted mb-1">Default 1 RMB → BDT Rate</label>
        <div class="input-group input-group-sm">
          <input type="number" step="0.01" min="0.01" name="sourcing_rmb_bdt_rate" class="form-control" value="<?= e(number_format($defaultRmbRate, 2, '.', '')) ?>" required>
          <button type="submit" class="btn btn-outline-primary">Save</button>
        </div>
      </form>
    </div>
  <?php endif; ?>
</div>

<!-- Summary KPI Tiles -->
<div class="row g-3 mb-4">
  <div class="col-6 col-md-4 col-xl-2">
    <div class="card border-0 shadow-sm h-100">
      <div class="card-body p-3">
        <div class="small text-muted mb-1">Tracked Products</div>
        <div class="fs-4 fw-bold"><?= number_format($totProducts) ?></div>
        <div class="small text-muted">Avg Margin: <strong><?= $avgMarginPct ?>%</strong></div>
      </div>
    </div>
  </div>
  <div class="col-6 col-md-4 col-xl-2">
    <div class="card border-0 shadow-sm h-100">
      <div class="card-body p-3">
        <div class="small text-muted mb-1">Product Views</div>
        <div class="fs-4 fw-bold"><?= number_format($totViews) ?></div>
        <div class="small text-muted">Selected range</div>
      </div>
    </div>
  </div>
  <div class="col-6 col-md-4 col-xl-2">
    <div class="card border-0 shadow-sm h-100">
      <div class="card-body p-3">
        <div class="small text-muted mb-1">Add-to-Cart Rate</div>
        <div class="fs-4 fw-bold text-primary"><?= $overallAtc ?>%</div>
        <div class="small text-muted"><?= number_format($totAtc) ?> ATC events</div>
      </div>
    </div>
  </div>
  <div class="col-6 col-md-4 col-xl-2">
    <div class="card border-0 shadow-sm h-100">
      <div class="card-body p-3">
        <div class="small text-muted mb-1">Checkout Conv.</div>
        <div class="fs-4 fw-bold text-info"><?= $overallChk ?>%</div>
        <div class="small text-muted"><?= number_format($totCheckouts) ?> checkouts</div>
      </div>
    </div>
  </div>
  <div class="col-6 col-md-4 col-xl-2">
    <div class="card border-0 shadow-sm h-100">
      <div class="card-body p-3">
        <div class="small text-muted mb-1">Actual Orders</div>
        <div class="fs-4 fw-bold text-success"><?= number_format($totOrders) ?></div>
        <div class="small text-muted">Confirmed / Active</div>
      </div>
    </div>
  </div>
  <div class="col-6 col-md-4 col-xl-2">
    <div class="card border-0 shadow-sm h-100">
      <div class="card-body p-3">
        <div class="small text-muted mb-1">Cancel &amp; Return</div>
        <div class="fs-4 fw-bold <?= $overallCancel > 15 ? 'text-danger' : 'text-dark' ?>"><?= $overallCancel ?>%</div>
        <div class="small text-muted">C: <?= $totCancelled ?> · R: <?= $totReturns ?></div>
      </div>
    </div>
  </div>
</div>

<!-- Product Validation Matrix Table -->
<div class="card border-0 shadow-sm">
  <div class="card-body p-0">
    <div class="table-responsive">
      <table class="table table-hover align-middle mb-0 small">
        <thead class="table-light">
          <tr>
            <th>Testing ID</th>
            <th>Product</th>
            <th class="text-end">Cost (RMB)</th>
            <th class="text-end">Cost (BDT)</th>
            <th class="text-end">Freight/Cust.</th>
            <th class="text-end">Sell Price</th>
            <th class="text-end">Gross Margin</th>
            <th class="text-end">Views</th>
            <th class="text-end">ATC Rate</th>
            <th class="text-end">Checkout Conv.</th>
            <th class="text-end">Actual Orders</th>
            <th class="text-end">Cancel/Return</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($rows as $r): ?>
            <?php
              $pid = (int)$r['id'];
              $stKey = (string)($r['testing_status'] ?? 'testing');
              $stMeta = $statuses[$stKey] ?? ['label' => ucfirst($stKey), 'badge' => 'text-bg-secondary'];
              $marginPct = $r['gross_margin_pct'];
              $marginBadge = 'text-bg-secondary';
              if ($marginPct !== null) {
                  $marginBadge = $marginPct >= 30 ? 'text-bg-success' : ($marginPct >= 15 ? 'text-bg-warning text-dark' : 'text-bg-danger');
              }
            ?>
            <tr>
              <td class="text-nowrap">
                <div class="font-monospace fw-bold"><?= e($r['testing_code'] ?: '—') ?></div>
                <?php if ($canEdit): ?>
                  <form method="post" class="mt-1">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="update_testing_status">
                    <input type="hidden" name="product_id" value="<?= $pid ?>">
                    <select name="testing_status" class="form-select form-select-sm py-0 px-1" style="font-size: 0.72rem;" onchange="this.form.submit()">
                      <?php foreach ($statuses as $k => $m): ?>
                        <option value="<?= e($k) ?>" <?= $stKey === $k ? 'selected' : '' ?>><?= e($m['label']) ?></option>
                      <?php endforeach; ?>
                    </select>
                  </form>
                <?php else: ?>
                  <span class="badge <?= e($stMeta['badge']) ?>"><?= e($stMeta['label']) ?></span>
                <?php endif; ?>
              </td>
              <td>
                <div class="d-flex align-items-center gap-2">
                  <img src="<?= e(product_image_url($r['image'], 'thumbnail', $pid)) ?>"
                       class="rounded border" width="36" height="36" style="object-fit:cover" alt="" loading="lazy">
                  <div>
                    <a href="<?= e(admin_url('analytics_product.php?id=' . $pid)) ?>" class="fw-semibold text-decoration-none">
                      <?= e($r['name']) ?>
                    </a>
                    <div class="text-muted" style="font-size: 0.72rem;">
                      SKU: <code><?= e($r['sku'] ?: '—') ?></code> ·
                      <a href="<?= e(admin_url('product_form.php?id=' . $pid)) ?>" class="text-muted">Edit</a>
                    </div>
                  </div>
                </div>
              </td>
              <td class="text-end font-monospace">
                <?= $r['cost_rmb'] !== null ? '¥' . number_format((float)$r['cost_rmb'], 2) : '<span class="text-muted">—</span>' ?>
              </td>
              <td class="text-end font-monospace">
                <?= $r['cost_bdt'] !== null ? '৳' . number_format((float)$r['cost_bdt'], 2) : '<span class="text-muted">—</span>' ?>
              </td>
              <td class="text-end font-monospace">
                ৳<?= number_format((float)$r['freight_customs_bdt'], 2) ?>
              </td>
              <td class="text-end fw-semibold font-monospace">
                ৳<?= number_format((float)$r['selling_price_bdt'], 2) ?>
              </td>
              <td class="text-end text-nowrap">
                <?php if ($r['gross_margin_bdt'] !== null): ?>
                  <div class="fw-semibold font-monospace">৳<?= number_format((float)$r['gross_margin_bdt'], 2) ?></div>
                  <span class="badge <?= $marginBadge ?>"><?= $marginPct ?>%</span>
                <?php else: ?>
                  <span class="text-muted">Set cost</span>
                <?php endif; ?>
              </td>
              <td class="text-end fw-semibold"><?= number_format((int)$r['views']) ?></td>
              <td class="text-end">
                <div class="fw-semibold"><?= $r['add_to_cart_rate'] ?>%</div>
                <div class="text-muted" style="font-size: 0.7rem;"><?= (int)$r['add_to_cart'] ?> ATC</div>
              </td>
              <td class="text-end">
                <div class="fw-semibold"><?= $r['checkout_conversion'] ?>%</div>
                <div class="text-muted" style="font-size: 0.7rem;"><?= (int)$r['checkout_starts'] ?> chk</div>
              </td>
              <td class="text-end">
                <div class="fw-bold text-success"><?= (int)$r['actual_orders'] ?></div>
                <div class="text-muted" style="font-size: 0.7rem;"><?= (int)$r['units_sold'] ?> units</div>
              </td>
              <td class="text-end">
                <div class="fw-semibold <?= $r['cancel_return_rate'] > 15 ? 'text-danger' : '' ?>"><?= $r['cancel_return_rate'] ?>%</div>
                <div class="text-muted" style="font-size: 0.7rem;">C:<?= (int)$r['cancelled_orders'] ?> R:<?= (int)$r['return_count'] ?></div>
              </td>
            </tr>
          <?php endforeach; ?>
          <?php if (empty($rows)): ?>
            <tr><td colspan="12" class="text-center text-muted py-5">No products match your filters.</td></tr>
          <?php endif; ?>
        </tbody>
      </table>
    </div>
  </div>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
