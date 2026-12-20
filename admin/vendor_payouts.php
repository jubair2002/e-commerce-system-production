<?php
require_once __DIR__ . '/includes/auth.php';
require_permission('vendors.payouts');

use App\Domain\Vendor\BalanceService;
use App\Domain\Vendor\LedgerWriter;

$pageTitle = 'Vendor Payouts & Reconciliation';
$pdo = db();
$balService = new BalanceService($pdo);
$ledger = new LedgerWriter($pdo);
$minPayout = (float)setting('vendor_min_payout', '500');

function payout_csv_cell(string $val): string
{
    if ($val !== '' && in_array($val[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
        return "'" . $val;
    }
    return $val;
}

if (!empty($_GET['export']) && $_GET['export'] === 'csv') {
    $rows = $pdo->query(
        "SELECT vp.payout_ref, v.name AS vendor_name, vp.bkash_number, vp.amount_bdt, vp.status
         FROM vendor_payouts vp
         INNER JOIN vendors v ON v.id = vp.vendor_id
         WHERE vp.status = 'pending'
         ORDER BY vp.id ASC"
    )->fetchAll(PDO::FETCH_ASSOC);

    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="vendor_payouts_' . date('Y-m-d') . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Reference', 'Vendor', 'bKash Number', 'Amount BDT', 'Status']);
    foreach ($rows as $r) {
        fputcsv($out, [
            payout_csv_cell((string)$r['payout_ref']),
            payout_csv_cell((string)$r['vendor_name']),
            payout_csv_cell((string)$r['bkash_number']),
            number_format((float)$r['amount_bdt'], 2, '.', ''),
            (string)$r['status'],
        ]);
    }
    fclose($out);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $action = (string)($_POST['action'] ?? '');
    $adminId = (int)(current_user()['id'] ?? 0);

    if ($action === 'generate_batch') {
        $vendorIds = array_filter(array_map('intval', (array)($_POST['vendor_ids'] ?? [])));
        $created = 0;
        if (!empty($vendorIds)) {
            $pdo->beginTransaction();
            try {
                foreach ($vendorIds as $vid) {
                    $vStmt = $pdo->prepare('SELECT id, name, bkash_number, status FROM vendors WHERE id = :id FOR UPDATE');
                    $vStmt->execute([':id' => $vid]);
                    $v = $vStmt->fetch(PDO::FETCH_ASSOC);
                    if (!$v || empty($v['bkash_number']) || !preg_match('/^(\+?88)?01[3-9]\d{8}$/', (string)$v['bkash_number'])) {
                        continue;
                    }
                    $hasPending = (int)$pdo->query("SELECT COUNT(*) FROM vendor_payouts WHERE vendor_id = {$vid} AND status = 'pending'")->fetchColumn();
                    if ($hasPending > 0) {
                        continue;
                    }
                    $b = $balService->getBalances($vid);
                    if ($b['available'] < $minPayout) {
                        continue;
                    }
                    $ref = 'PO-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));
                    $pdo->prepare(
                        "INSERT INTO vendor_payouts (payout_ref, vendor_id, amount_bdt, bkash_number, status)
                         VALUES (:ref, :vid, :amt, :bk, 'pending')"
                    )->execute([
                        ':ref' => $ref,
                        ':vid' => $vid,
                        ':amt' => number_format($b['available'], 2, '.', ''),
                        ':bk'  => (string)$v['bkash_number'],
                    ]);
                    $poId = (int)$pdo->lastInsertId();
                    $ledger->debitPayout($vid, $poId, $b['available'], $adminId);
                    $created++;
                }
                $pdo->commit();
                log_activity('vendor.payout.batch', "Generated {$created} vendor payouts");
                flash('success', "Generated {$created} payout(s).");
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                flash('danger', 'Batch generation failed: ' . $e->getMessage());
            }
        }
        admin_redirect('vendor_payouts.php');
    }

    if ($action === 'mark_paid') {
        $poId = (int)($_POST['payout_id'] ?? 0);
        $txnId = trim((string)($_POST['bkash_txn_id'] ?? ''));
        if ($txnId === '') {
            flash('danger', 'bKash TrxID is required.');
        } else {
            $stPo = $pdo->prepare("SELECT vp.*, v.name AS vendor_name FROM vendor_payouts vp INNER JOIN vendors v ON v.id = vp.vendor_id WHERE vp.id = :id AND vp.status = 'pending' LIMIT 1");
            $stPo->execute([':id' => $poId]);
            $po = $stPo->fetch(PDO::FETCH_ASSOC);
            if ($po) {
                $pdo->prepare("UPDATE vendor_payouts SET status = 'paid', bkash_txn_id = :txn, paid_by = :aid, paid_at = NOW() WHERE id = :id AND status = 'pending'")
                    ->execute([':txn' => $txnId, ':aid' => $adminId, ':id' => $poId]);

                $owners = $pdo->prepare("SELECT email, name FROM vendor_users WHERE vendor_id = :vid AND role = 'owner' AND status = 'active'");
                $owners->execute([':vid' => (int)$po['vendor_id']]);
                foreach ($owners->fetchAll(PDO::FETCH_ASSOC) as $o) {
                    mail_queue_template('vendor_payout_paid', (string)$o['email'], (string)$o['name'], [
                        'site_name'    => setting('site_name', APP_NAME),
                        'vendor_name'  => (string)$po['vendor_name'],
                        'payout_ref'   => (string)$po['payout_ref'],
                        'amount_bdt'   => number_format((float)$po['amount_bdt'], 2),
                        'bkash_number' => (string)$po['bkash_number'],
                        'bkash_txn_id' => $txnId,
                    ], ['related_type' => 'vendor_payout', 'related_id' => $poId]);
                }
                log_activity('vendor.payout.paid', "Marked payout #{$poId} paid (TrxID: {$txnId})");
                flash('success', "Payout {$po['payout_ref']} marked paid.");
            }
        }
        admin_redirect('vendor_payouts.php');
    }

    if ($action === 'mark_failed') {
        $poId = (int)($_POST['payout_id'] ?? 0);
        $reason = trim((string)($_POST['failure_reason'] ?? 'bKash transfer failed'));
        $pdo->beginTransaction();
        try {
            $stPo = $pdo->prepare("SELECT * FROM vendor_payouts WHERE id = :id AND status = 'pending' LIMIT 1 FOR UPDATE");
            $stPo->execute([':id' => $poId]);
            $po = $stPo->fetch(PDO::FETCH_ASSOC);
            if ($po) {
                $pdo->prepare("UPDATE vendor_payouts SET status = 'failed', failure_reason = :r WHERE id = :id")
                    ->execute([':r' => mb_substr($reason, 0, 255), ':id' => $poId]);
                $ledger->reversePayout((int)$po['vendor_id'], $poId, (float)$po['amount_bdt'], $reason, $adminId);
            }
            $pdo->commit();
            log_activity('vendor.payout.failed', "Marked payout #{$poId} failed & reversed funds");
            flash('warning', 'Payout marked failed and funds released.');
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            flash('danger', $e->getMessage());
        }
        admin_redirect('vendor_payouts.php');
    }

    if ($action === 'adjustment') {
        $vid = (int)($_POST['vendor_id'] ?? 0);
        $amt = (float)($_POST['amount_bdt'] ?? 0);
        $note = trim((string)($_POST['note'] ?? ''));
        try {
            $ledger->postAdjustment($vid, $amt, $note, $adminId);
            log_activity('vendor.ledger.adjust', "Adjusted vendor #{$vid} by {$amt} BDT: {$note}");
            flash('success', 'Ledger adjustment posted.');
        } catch (Throwable $e) {
            flash('danger', $e->getMessage());
        }
        admin_redirect('vendor_payouts.php');
    }
}

$allVendors = $pdo->query('SELECT id, name, bkash_number, bkash_changed_at, status FROM vendors ORDER BY name ASC')->fetchAll(PDO::FETCH_ASSOC);
$eligible = [];
foreach ($allVendors as $v) {
    $vid = (int)$v['id'];
    $b = $balService->getBalances($vid);
    $hasPend = (int)$pdo->query("SELECT COUNT(*) FROM vendor_payouts WHERE vendor_id = {$vid} AND status = 'pending'")->fetchColumn();
    if ($b['available'] >= $minPayout && $hasPend === 0) {
        $v['available'] = $b['available'];
        $eligible[] = $v;
    }
}

$payouts = $pdo->query(
    "SELECT vp.*, v.name AS vendor_name, v.bkash_changed_at
     FROM vendor_payouts vp
     INNER JOIN vendors v ON v.id = vp.vendor_id
     ORDER BY vp.id DESC
     LIMIT 100"
)->fetchAll(PDO::FETCH_ASSOC);

$recon = $balService->reconcile();

$showPageTitle = false; // page renders its own heading block

require_once __DIR__ . '/includes/header.php';
?>
<div class="d-flex justify-content-between align-items-center mb-3">
  <div>
    <h1 class="h4 mb-0">Vendor Payouts &amp; Reconciliation</h1>
    <div class="text-muted small">Minimum payout: <?= number_format($minPayout, 2) ?> BDT · Weekly bKash CSV</div>
  </div>
  <a href="<?= e(admin_url('vendor_payouts.php?export=csv')) ?>" class="btn btn-outline-success btn-sm">
    <i class="bi bi-download me-1"></i>Export Pending bKash CSV
  </a>
</div>

<?php if (!$recon['ok']): ?>
  <div class="alert alert-danger">
    <strong>Ledger Reconciliation Alert:</strong> <?= count($recon['mismatches']) ?> mismatch(es) detected! Run <code>php bin/vendor-ledger-audit.php</code>.
  </div>
<?php else: ?>
  <div class="alert alert-success py-2 small">Ledger reconciliation: OK (0 mismatches).</div>
<?php endif; ?>

<div class="row g-3 mb-4">
  <div class="col-lg-7">
    <div class="card border-0 shadow-sm h-100">
      <div class="card-header bg-body"><h2 class="h6 mb-0">Eligible for Payout (&ge; <?= number_format($minPayout, 2) ?> BDT)</h2></div>
      <form method="post" class="card-body">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="generate_batch">
        <?php if (empty($eligible)): ?>
          <div class="text-muted small">No vendors currently eligible.</div>
        <?php else: ?>
          <table class="table table-sm align-middle">
            <thead><tr><th></th><th>Vendor</th><th>bKash</th><th class="text-end">Available</th></tr></thead>
            <tbody>
              <?php foreach ($eligible as $ev): ?>
                <tr>
                  <td><input type="checkbox" name="vendor_ids[]" value="<?= (int)$ev['id'] ?>" checked></td>
                  <td>
                    <?= e($ev['name']) ?>
                    <?php if (!empty($ev['bkash_changed_at']) && strtotime($ev['bkash_changed_at']) > time() - 172800): ?>
                      <span class="badge text-bg-warning">bKash changed &lt;48h</span>
                    <?php endif; ?>
                  </td>
                  <td><code><?= e((string)($ev['bkash_number'] ?: 'MISSING')) ?></code></td>
                  <td class="text-end fw-semibold"><?= number_format((float)$ev['available'], 2) ?></td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
          <button type="submit" class="btn btn-primary btn-sm">Generate Payout Batch</button>
        <?php endif; ?>
      </form>
    </div>
  </div>

  <div class="col-lg-5">
    <div class="card border-0 shadow-sm h-100">
      <div class="card-header bg-body"><h2 class="h6 mb-0">Manual Ledger Adjustment</h2></div>
      <form method="post" class="card-body">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="adjustment">
        <div class="mb-2">
          <select name="vendor_id" class="form-select form-select-sm" required>
            <option value="">Select vendor...</option>
            <?php foreach ($allVendors as $v): ?>
              <option value="<?= (int)$v['id'] ?>"><?= e($v['name']) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="mb-2">
          <input type="number" step="0.01" name="amount_bdt" class="form-control form-control-sm" placeholder="Amount (+credit / -debit)" required>
        </div>
        <div class="mb-2">
          <input type="text" name="note" class="form-control form-control-sm" placeholder="Mandatory audit note" required>
        </div>
        <button type="submit" class="btn btn-outline-primary btn-sm">Post Adjustment</button>
      </form>
    </div>
  </div>
</div>

<div class="card border-0 shadow-sm">
  <div class="card-header bg-body"><h2 class="h6 mb-0">Payouts</h2></div>
  <div class="table-responsive">
    <table class="table table-sm align-middle mb-0">
      <thead class="table-light">
        <tr><th>Ref</th><th>Vendor</th><th>bKash</th><th class="text-end">Amount</th><th>Status</th><th>Action</th></tr>
      </thead>
      <tbody>
        <?php foreach ($payouts as $p): ?>
          <tr>
            <td><code><?= e($p['payout_ref']) ?></code></td>
            <td><?= e($p['vendor_name']) ?></td>
            <td><?= e($p['bkash_number']) ?></td>
            <td class="text-end fw-semibold"><?= number_format((float)$p['amount_bdt'], 2) ?></td>
            <td><span class="badge text-bg-secondary"><?= e($p['status']) ?></span></td>
            <td>
              <?php if ($p['status'] === 'pending'): ?>
                <form method="post" class="d-inline-flex gap-1">
                  <?= csrf_field() ?>
                  <input type="hidden" name="action" value="mark_paid">
                  <input type="hidden" name="payout_id" value="<?= (int)$p['id'] ?>">
                  <input type="text" name="bkash_txn_id" class="form-control form-control-sm" style="width:130px" placeholder="bKash TrxID" required>
                  <button type="submit" class="btn btn-sm btn-success">Mark Paid</button>
                </form>
                <form method="post" class="d-inline">
                  <?= csrf_field() ?>
                  <input type="hidden" name="action" value="mark_failed">
                  <input type="hidden" name="payout_id" value="<?= (int)$p['id'] ?>">
                  <button type="submit" class="btn btn-sm btn-outline-danger">Fail</button>
                </form>
              <?php else: ?>
                <code class="small"><?= e((string)($p['bkash_txn_id'] ?: $p['failure_reason'] ?: '—')) ?></code>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>
<?php require_once __DIR__ . '/includes/footer.php'; ?>
