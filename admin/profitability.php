<?php
require_once __DIR__ . '/includes/auth.php';
require_permission('finance.view', 'finance.manage');
require_once dirname(__DIR__) . '/includes/finance.php';

$from   = trim((string)($_GET['from'] ?? date('Y-m-01')));
$to     = trim((string)($_GET['to'] ?? date('Y-m-d')));
$report = finance_profitability_report($from, $to);

if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="profitability_' . $from . '_to_' . $to . '.csv"');
    echo "\xEF\xBB\xBF";
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Period', "{$from} to {$to}", 'Net Sales', $report['net_sales'], 'COGS', $report['total_cogs'], 'Gross Profit', $report['gross_profit'], 'OpEx', $report['operating_expenses'], 'Net Profit', $report['net_profit']]);
    fputcsv($out, []);
    fputcsv($out, ['Product', 'SKU', 'Units Sold', 'Revenue (BDT)', 'COGS (BDT)', 'Direct Exp (BDT)', 'Gross Profit (BDT)', 'Contribution (BDT)', 'Margin (%)']);
    foreach ($report['products'] as $pr) {
        $name = (string)$pr['name'];
        if ($name !== '' && in_array($name[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            $name = "'" . $name;
        }
        fputcsv($out, [$name, $pr['sku'], $pr['units_sold'], $pr['gross_rev'], $pr['cogs'], $pr['direct_exp'], $pr['gross_profit'], $pr['contribution'], $pr['margin_pct']]);
    }
    fclose($out);
    exit;
}

$pageTitle = 'Business & Product Profitability';
$showPageTitle = false; // page renders its own heading block
include __DIR__ . '/includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-2">
  <div>
    <h4 class="fw-bold mb-1">Business &amp; Product Profitability</h4>
    <div class="text-muted small">Actual gross &amp; net P&amp;L using landed shipment costs and operating expenses (zero double-counting).</div>
  </div>
  <form method="get" class="d-flex gap-2 align-items-center">
    <input type="date" name="from" class="form-control form-control-sm" value="<?= e($from) ?>">
    <input type="date" name="to" class="form-control form-control-sm" value="<?= e($to) ?>">
    <button type="submit" class="btn btn-primary btn-sm">Apply</button>
    <a href="<?= e(admin_url('profitability.php?from=' . urlencode($from) . '&to=' . urlencode($to) . '&export=csv')) ?>" class="btn btn-outline-success btn-sm">Export CSV</a>
  </form>
</div>

<div class="row g-3 mb-4">
  <div class="col-6 col-lg-3">
    <div class="card border-0 shadow-sm h-100"><div class="card-body">
      <div class="text-muted small">Net Sales Revenue</div>
      <div class="fs-4 fw-bold">৳<?= number_format($report['net_sales'], 0) ?></div>
      <div class="small text-muted"><?= $report['active_orders'] ?> orders · Cancelled/Refunded: ৳<?= number_format($report['cancelled_refunded'], 0) ?></div>
    </div></div>
  </div>
  <div class="col-6 col-lg-3">
    <div class="card border-0 shadow-sm h-100"><div class="card-body">
      <div class="text-muted small">Actual Landed COGS</div>
      <div class="fs-4 fw-bold text-secondary">৳<?= number_format($report['total_cogs'], 0) ?></div>
      <div class="small text-muted">Gross Profit: <strong>৳<?= number_format($report['gross_profit'], 0) ?></strong></div>
    </div></div>
  </div>
  <div class="col-6 col-lg-3">
    <div class="card border-0 shadow-sm h-100"><div class="card-body">
      <div class="text-muted small">Operating Expenses</div>
      <div class="fs-4 fw-bold text-warning-emphasis">৳<?= number_format($report['operating_expenses'], 0) ?></div>
      <div class="small text-muted"><a href="<?= e(admin_url('expenses.php?from=' . urlencode($from) . '&to=' . urlencode($to))) ?>">View Expense Ledger &rarr;</a></div>
    </div></div>
  </div>
  <div class="col-6 col-lg-3">
    <div class="card border-0 shadow-sm h-100"><div class="card-body">
      <div class="text-muted small">Estimated Net Profit</div>
      <div class="fs-4 fw-bold <?= $report['net_profit'] >= 0 ? 'text-success' : 'text-danger' ?>">৳<?= number_format($report['net_profit'], 0) ?></div>
      <div class="small text-muted">PO Spend: ৳<?= number_format($report['po_spend_bdt'], 0) ?> · Freight: ৳<?= number_format($report['shipment_spend_bdt'], 0) ?></div>
    </div></div>
  </div>
</div>

<div class="card border-0 shadow-sm">
  <div class="card-header bg-white py-3 fw-bold">Product-Level Actual Profitability</div>
  <div class="table-responsive">
    <table class="table table-hover align-middle mb-0 small">
      <thead class="table-light">
        <tr>
          <th>Product</th>
          <th class="text-center">Units Sold</th>
          <th class="text-end">Revenue</th>
          <th class="text-end">Landed Unit Cost</th>
          <th class="text-end">COGS</th>
          <th class="text-end">Direct Ad/OpEx</th>
          <th class="text-end">Net Contribution</th>
          <th class="text-end">Margin</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($report['products'] as $p): ?>
          <tr>
            <td>
              <a href="<?= e(admin_url('analytics_product.php?id=' . $p['id'])) ?>" class="fw-semibold text-decoration-none"><?= e($p['name']) ?></a>
              <?php if ($p['sku']): ?><div class="text-muted" style="font-size:0.72rem;">SKU: <code><?= e($p['sku']) ?></code></div><?php endif; ?>
            </td>
            <td class="text-center"><?= $p['units_sold'] ?></td>
            <td class="text-end">৳<?= number_format($p['gross_rev'], 0) ?></td>
            <td class="text-end">
              <?= $p['unit_cost'] > 0 ? '৳' . number_format($p['unit_cost'], 2) : '<span class="text-muted">Not set</span>' ?>
            </td>
            <td class="text-end">৳<?= number_format($p['cogs'], 0) ?></td>
            <td class="text-end">৳<?= number_format($p['direct_exp'], 0) ?></td>
            <td class="text-end fw-bold <?= $p['contribution'] >= 0 ? 'text-success' : 'text-danger' ?>">৳<?= number_format($p['contribution'], 0) ?></td>
            <td class="text-end"><?= number_format($p['margin_pct'], 1) ?>%</td>
          </tr>
        <?php endforeach; ?>
        <?php if (empty($report['products'])): ?>
          <tr><td colspan="8" class="text-center text-muted py-4">No product sales recorded in this date range.</td></tr>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
