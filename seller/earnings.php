<?php
/**
 * Seller Portal Earnings, Ledger & Payout History (Owner-only).
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';

use App\Domain\Vendor\BalanceService;

$sellerUser = vendor_require_owner();
$scope = vendor_scoped();
$vid = $scope->forVendor();
$pdo = db();

$balService = new BalanceService($pdo);

if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    $rows = $balService->getLedgerEntries($vid, (string)($_GET['type'] ?? ''), 500);
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="vendor_statement_' . date('Ymd') . '.csv"');
    echo "\xEF\xBB\xBF";
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Date', 'Type', 'Order', 'Note', 'Amount (BDT)', 'Available At']);
    foreach ($rows as $lr) {
        $note = (string)($lr['note'] ?? '');
        if ($note !== '' && in_array($note[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            $note = "'" . $note;
        }
        fputcsv($out, [$lr['created_at'], $lr['entry_type'], $lr['order_number'] ?? '', $note, $lr['amount_bdt'], $lr['available_at']]);
    }
    fclose($out);
    exit;
}

$balances = $balService->getBalances($vid);

$typeFilter = trim((string)($_GET['type'] ?? ''));
$ledgerRows = $balService->getLedgerEntries($vid, $typeFilter, 200);
$payouts = $balService->getPayouts($vid, 50);

$pageTitle = t('earnings.title');
require_once __DIR__ . '/includes/header.php';
?>
<div class="d-flex justify-content-between align-items-center mb-3">
  <h1 class="h4 mb-0"><?= e(t('earnings.title')) ?></h1>
  <a href="<?= e(vendor_url('earnings.php?export=csv' . ($typeFilter !== '' ? '&type=' . urlencode($typeFilter) : ''))) ?>" class="btn btn-sm btn-outline-success">
    <i class="bi bi-download me-1"></i>Export Statement CSV
  </a>
</div>

<div class="row g-3 mb-4">
  <div class="col-md-4">
    <div class="card border-0 shadow-sm"><div class="card-body">
      <div class="text-muted small"><?= e(t('earnings.available')) ?></div>
      <div class="h3 mb-0 <?= $balances['available'] < 0 ? 'text-danger' : 'text-success' ?>"><?= number_format($balances['available'], 2) ?> BDT</div>
    </div></div>
  </div>
  <div class="col-md-4">
    <div class="card border-0 shadow-sm"><div class="card-body">
      <div class="text-muted small"><?= e(t('earnings.pending')) ?></div>
      <div class="h3 mb-0 text-warning"><?= number_format($balances['pending'], 2) ?> BDT</div>
    </div></div>
  </div>
  <div class="col-md-4">
    <div class="card border-0 shadow-sm"><div class="card-body">
      <div class="text-muted small"><?= e(t('earnings.total')) ?></div>
      <div class="h3 mb-0"><?= number_format($balances['total'], 2) ?> BDT</div>
    </div></div>
  </div>
</div>

<div class="card border-0 shadow-sm mb-4">
  <div class="card-header bg-body d-flex justify-content-between align-items-center">
    <h2 class="h6 mb-0"><?= e(t('earnings.ledger')) ?></h2>
    <form method="get" class="d-flex gap-2">
      <select name="type" class="form-select form-select-sm" onchange="this.form.submit()">
        <option value="">All Entries</option>
        <?php foreach (['order_credit', 'order_reversal', 'payout_debit', 'payout_reversal', 'adjustment'] as $t): ?>
          <option value="<?= $t ?>" <?= $typeFilter === $t ? 'selected' : '' ?>><?= ucwords(str_replace('_', ' ', $t)) ?></option>
        <?php endforeach; ?>
      </select>
    </form>
  </div>
  <div class="table-responsive">
    <table class="table table-sm align-middle mb-0">
      <thead class="table-light">
        <tr><th>Date</th><th>Type</th><th>Order / Note</th><th class="text-end">Amount (BDT)</th><th>Available At</th></tr>
      </thead>
      <tbody>
        <?php if (empty($ledgerRows)): ?>
          <tr><td colspan="5" class="text-center text-muted py-4">No ledger entries yet.</td></tr>
        <?php else: ?>
          <?php foreach ($ledgerRows as $lr): ?>
            <tr>
              <td class="small text-muted"><?= e($lr['created_at']) ?></td>
              <td><span class="badge text-bg-light border text-dark"><?= e($lr['entry_type']) ?></span></td>
              <td class="small">
                <?php if ($lr['order_number']): ?>
                  <code><?= e($lr['order_number']) ?></code> (Gross <?= number_format((float)$lr['vo_subtotal'], 2) ?> - Comm <?= number_format((float)$lr['vo_comm'], 2) ?>)
                <?php else: ?>
                  <?= e((string)$lr['note']) ?>
                <?php endif; ?>
              </td>
              <td class="text-end fw-semibold <?= (float)$lr['amount_bdt'] < 0 ? 'text-danger' : 'text-success' ?>">
                <?= number_format((float)$lr['amount_bdt'], 2) ?>
              </td>
              <td class="small text-muted"><?= e($lr['available_at']) ?></td>
            </tr>
          <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<div class="card border-0 shadow-sm">
  <div class="card-header bg-body"><h2 class="h6 mb-0"><?= e(t('earnings.payouts')) ?></h2></div>
  <div class="table-responsive">
    <table class="table table-sm align-middle mb-0">
      <thead class="table-light"><tr><th>Ref</th><th>bKash</th><th class="text-end">Amount</th><th>Status</th><th>TrxID</th><th>Date</th></tr></thead>
      <tbody>
        <?php if (empty($payouts)): ?>
          <tr><td colspan="6" class="text-center text-muted py-4">No payouts yet.</td></tr>
        <?php else: ?>
          <?php foreach ($payouts as $po): ?>
            <tr>
              <td><code><?= e($po['payout_ref']) ?></code></td>
              <td><?= e($po['bkash_number']) ?></td>
              <td class="text-end fw-semibold"><?= number_format((float)$po['amount_bdt'], 2) ?></td>
              <td><span class="badge text-bg-secondary"><?= e($po['status']) ?></span></td>
              <td><code><?= e((string)($po['bkash_txn_id'] ?: '—')) ?></code></td>
              <td class="small text-muted"><?= e($po['paid_at'] ?: $po['created_at']) ?></td>
            </tr>
          <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>
<?php require_once __DIR__ . '/includes/footer.php'; ?>
