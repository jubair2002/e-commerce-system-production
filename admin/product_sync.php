<?php
require_once __DIR__ . '/includes/auth.php';
require_permission('sync.view', 'sync.manage', 'sync.approve');
require_once dirname(__DIR__) . '/includes/product_sync/SyncService.php';

sync_ensure_tables();
$pdo        = db();
$adminId    = (int)(current_user()['id'] ?? 0);
$canManage  = has_permission('sync.manage') || has_role('admin');
$canApprove = has_permission('sync.approve') || has_role('admin');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'save_settings') {
        require_permission('sync.manage');
        sync_save_settings($_POST, $adminId);
        flash('success', 'Google Sheets Sync settings saved.');
        admin_redirect('product_sync.php?tab=settings');
    }

    if ($action === 'test_connection' || $action === 'sync_now') {
        require_permission('sync.manage');
        $cfg = sync_get_settings();
        try {
            $client = new GoogleSheetsClient((string)($cfg['credentials_path'] ?? ''));
            $grid   = $client->fetchValues((string)($cfg['spreadsheet_id'] ?? ''), (string)($cfg['worksheet_name'] ?? 'Sheet1'));
            if ($action === 'test_connection') {
                $rowCnt = max(0, count($grid) - 1);
                flash('success', "Connected! Found {$rowCnt} data row(s) in \"{$cfg['worksheet_name']}\".");
            } else {
                $res = sync_stage_rows($grid, 'manual', $adminId);
                flash($res['ok'] ? 'success' : 'danger', $res['message']);
            }
        } catch (Throwable $e) {
            flash('danger', 'Google Sheets error: ' . $e->getMessage());
        }
        admin_redirect('product_sync.php');
    }

    if ($action === 'approve_one') {
        require_permission('sync.approve');
        $res = sync_approve_staging((int)($_POST['staging_id'] ?? 0), $adminId);
        flash($res['ok'] ? 'success' : 'danger', $res['message']);
        admin_redirect('product_sync.php');
    }

    if ($action === 'reject_one') {
        require_permission('sync.approve');
        $res = sync_reject_staging((int)($_POST['staging_id'] ?? 0), $adminId, trim((string)($_POST['reason'] ?? '')));
        flash($res['ok'] ? 'info' : 'danger', $res['message']);
        admin_redirect('product_sync.php');
    }

    if ($action === 'bulk_approve') {
        require_permission('sync.approve');
        $ids = $_POST['selected_ids'] ?? [];
        $okCnt = 0; $errCnt = 0;
        if (is_array($ids)) {
            foreach ($ids as $sid) {
                $r = sync_approve_staging((int)$sid, $adminId);
                $r['ok'] ? $okCnt++ : $errCnt++;
            }
        }
        flash($errCnt > 0 ? 'warning' : 'success', "Bulk approval: {$okCnt} synced, {$errCnt} failed.");
        admin_redirect('product_sync.php');
    }

    if ($action === 'bulk_reject') {
        require_permission('sync.approve');
        $ids = $_POST['selected_ids'] ?? [];
        $rejCnt = 0;
        if (is_array($ids)) {
            foreach ($ids as $sid) {
                $r = sync_reject_staging((int)$sid, $adminId, 'Bulk rejected by admin');
                if ($r['ok']) $rejCnt++;
            }
        }
        flash('info', "Rejected {$rejCnt} selected proposal(s).");
        admin_redirect('product_sync.php');
    }

    if ($action === 'reject_all_updates') {
        require_permission('sync.approve');
        $updIds = $pdo->query("SELECT id FROM product_sync_staging WHERE status = 'pending' AND change_type = 'update'")->fetchAll(PDO::FETCH_COLUMN) ?: [];
        $rejCnt = 0;
        foreach ($updIds as $sid) {
            $r = sync_reject_staging((int)$sid, $adminId, 'Rejected existing product updates');
            if ($r['ok']) $rejCnt++;
        }
        flash('info', "Rejected {$rejCnt} existing product update(s).");
        admin_redirect('product_sync.php');
    }
}

$tab      = trim((string)($_GET['tab'] ?? 'staging'));
$settings = sync_get_settings();
$pending  = $pdo->query("SELECT * FROM product_sync_staging WHERE status = 'pending' ORDER BY id DESC LIMIT 100")->fetchAll(PDO::FETCH_ASSOC) ?: [];
$runs     = $pdo->query("SELECT * FROM product_sync_runs ORDER BY id DESC LIMIT 30")->fetchAll(PDO::FETCH_ASSOC) ?: [];
$logs     = $pdo->query("SELECT * FROM product_sync_logs ORDER BY id DESC LIMIT 50")->fetchAll(PDO::FETCH_ASSOC) ?: [];

$pageTitle = 'Google Sheets Sync';
$showPageTitle = false; // page renders its own heading block
include __DIR__ . '/includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-2">
  <div>
    <h4 class="fw-bold mb-1">Google Sheets Product Sync</h4>
    <div class="text-muted small">Approval-based catalog synchronization from <code>MasterJinishPotroSheet</code> (inventory auto-sync disabled).</div>
  </div>
  <?php if ($canManage): ?>
    <div class="d-flex gap-2">
      <form method="post" class="m-0">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="test_connection">
        <button type="submit" class="btn btn-outline-secondary btn-sm"><i class="bi bi-plug me-1"></i> Test Connection</button>
      </form>
      <form method="post" class="m-0">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="sync_now">
        <button type="submit" class="btn btn-primary btn-sm"><i class="bi bi-arrow-repeat me-1"></i> Sync Now (Stage Changes)</button>
      </form>
    </div>
  <?php endif; ?>
</div>

<ul class="nav nav-tabs mb-3 small fw-semibold">
  <li class="nav-item">
    <a class="nav-link <?= $tab === 'staging' ? 'active' : '' ?>" href="<?= e(admin_url('product_sync.php?tab=staging')) ?>">
      Pending Approvals <span class="badge bg-primary ms-1"><?= count($pending) ?></span>
    </a>
  </li>
  <li class="nav-item">
    <a class="nav-link <?= $tab === 'settings' ? 'active' : '' ?>" href="<?= e(admin_url('product_sync.php?tab=settings')) ?>">Connection Settings</a>
  </li>
  <li class="nav-item">
    <a class="nav-link <?= $tab === 'history' ? 'active' : '' ?>" href="<?= e(admin_url('product_sync.php?tab=history')) ?>">Run History &amp; Logs</a>
  </li>
</ul>

<?php if ($tab === 'staging'): ?>
  <form method="post">
    <?= csrf_field() ?>
    <div class="card border-0 shadow-sm">
      <div class="card-header bg-white py-2 d-flex justify-content-between align-items-center flex-wrap gap-2">
        <span class="fw-bold small">Staged Proposals Awaiting Admin Approval</span>
        <?php if ($canApprove && !empty($pending)): ?>
          <div class="d-flex gap-2 flex-wrap">
            <button type="submit" name="action" value="reject_all_updates" class="btn btn-sm btn-outline-danger" onclick="return confirm('Reject ALL pending updates to existing products?');">
              <i class="bi bi-x-circle me-1"></i> Reject All Existing
            </button>
            <button type="submit" name="action" value="bulk_reject" class="btn btn-sm btn-outline-secondary" onclick="return confirm('Reject selected proposals?');">
              <i class="bi bi-x-lg me-1"></i> Reject Selected
            </button>
            <button type="submit" name="action" value="bulk_approve" class="btn btn-sm btn-success" onclick="return confirm('Approve & apply selected proposals to the live catalog?');">
              <i class="bi bi-check2-all me-1"></i> Approve Selected
            </button>
          </div>
        <?php endif; ?>
      </div>
      <div class="table-responsive">
        <table class="table table-hover align-middle mb-0 small">
          <thead class="table-light">
            <tr>
              <th style="width:32px;"><input type="checkbox" onclick="document.querySelectorAll('.sync-chk').forEach(c=>c.checked=this.checked)"></th>
              <th>SKU &amp; Type</th>
              <th>Product Name</th>
              <th>Changed Fields (Old &rarr; New)</th>
              <th class="text-end">Actions</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($pending as $st):
              $prop = json_decode($st['proposed_json'], true) ?: [];
              $chg  = json_decode($st['changed_fields_json'] ?? '[]', true) ?: [];
            ?>
              <tr>
                <td><input type="checkbox" name="selected_ids[]" value="<?= (int)$st['id'] ?>" class="sync-chk"></td>
                <td>
                  <div class="font-monospace fw-bold"><?= e($st['sku']) ?></div>
                  <span class="badge <?= $st['change_type'] === 'create' ? 'bg-success' : 'bg-info text-dark' ?>"><?= e(strtoupper($st['change_type'])) ?></span>
                </td>
                <td>
                  <div class="fw-semibold"><?= e($prop['name'] ?? '') ?></div>
                  <div class="text-muted" style="font-size:0.72rem;">৳<?= number_format((float)($prop['price'] ?? 0), 0) ?> · <?= e($prop['category_name'] ?: 'No Category') ?> · Status: <?= e($prop['status'] ?? 'draft') ?></div>
                </td>
                <td>
                  <?php foreach ($chg as $field => $diff): ?>
                    <div style="font-size:0.75rem;">
                      <strong><?= e($field) ?>:</strong>
                      <span class="text-muted"><?= e(is_scalar($diff['from'] ?? null) ? (string)$diff['from'] : '—') ?></span>
                      &rarr;
                      <span class="text-primary fw-semibold"><?= e(is_scalar($diff['to'] ?? null) ? (string)$diff['to'] : '—') ?></span>
                    </div>
                  <?php endforeach; ?>
                </td>
                <td class="text-end text-nowrap">
                  <?php if ($canApprove): ?>
                    <button type="submit" formmethod="post" formaction="<?= e(admin_url('product_sync.php')) ?>"
                            name="action" value="approve_one"
                            onclick="this.form.querySelector('input[name=staging_id]').value=<?= (int)$st['id'] ?>;"
                            class="btn btn-sm btn-success py-0 px-2">Approve</button>
                    <button type="submit" formmethod="post" formaction="<?= e(admin_url('product_sync.php')) ?>"
                            name="action" value="reject_one"
                            onclick="this.form.querySelector('input[name=staging_id]').value=<?= (int)$st['id'] ?>;"
                            class="btn btn-sm btn-outline-danger py-0 px-2">Reject</button>
                  <?php endif; ?>
                </td>
              </tr>
            <?php endforeach; ?>
            <?php if (empty($pending)): ?>
              <tr><td colspan="5" class="text-center text-muted py-4">No pending changes. Click <strong>Sync Now</strong> to fetch from Google Sheets.</td></tr>
            <?php endif; ?>
          </tbody>
        </table>
      </div>
    </div>
    <input type="hidden" name="staging_id" value="0">
  </form>

<?php elseif ($tab === 'settings'): ?>
  <div class="card border-0 shadow-sm" style="max-width: 720px;">
    <div class="card-body">
      <form method="post">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="save_settings">
        <div class="mb-3">
          <label class="form-label fw-semibold">Google Spreadsheet ID</label>
          <input type="text" name="spreadsheet_id" class="form-control font-monospace" value="<?= e($settings['spreadsheet_id'] ?? '') ?>" placeholder="1-UhcFFvhfCJ2t4_sKgmvlT0EieQ0mE3NVqpCHuLHx3c">
        </div>
        <div class="row g-3 mb-3">
          <div class="col-6">
            <label class="form-label fw-semibold">Worksheet / Tab Name</label>
            <input type="text" name="worksheet_name" class="form-control" value="<?= e($settings['worksheet_name'] ?? 'Sheet1') ?>">
          </div>
          <div class="col-6">
            <label class="form-label fw-semibold">Auto-Sync Interval (Minutes)</label>
            <input type="number" name="auto_sync_interval_min" min="5" max="1440" class="form-control" value="<?= (int)($settings['auto_sync_interval_min'] ?? 15) ?>">
          </div>
        </div>
        <div class="mb-3">
          <label class="form-label fw-semibold">Service Account JSON Path (Outside Webroot)</label>
          <input type="text" name="credentials_path" class="form-control font-monospace" value="<?= e($settings['credentials_path'] ?? '') ?>" placeholder="/opt/jinispotro/secrets/google-service-account.json">
        </div>
        <div class="form-check form-switch mb-2">
          <input class="form-check-input" type="checkbox" name="sync_enabled" id="syncEnabledChk" value="1" <?= !empty($settings['sync_enabled']) ? 'checked' : '' ?>>
          <label class="form-check-label fw-semibold" for="syncEnabledChk">Enable Scheduled Cron Sync (Stages changes only; never auto-publishes)</label>
        </div>
        <div class="form-check form-switch mb-3">
          <input class="form-check-input" type="checkbox" name="writeback_enabled" id="wbEnabledChk" value="1" <?= !empty($settings['writeback_enabled']) ? 'checked' : '' ?>>
          <label class="form-check-label" for="wbEnabledChk">Enable Narrow Metadata Writeback (sync_status / website_product_id)</label>
        </div>
        <?php if ($canManage): ?>
          <button type="submit" class="btn btn-primary">Save Settings</button>
        <?php endif; ?>
      </form>
    </div>
  </div>

<?php else: ?>
  <div class="row g-4">
    <div class="col-lg-6">
      <div class="card border-0 shadow-sm">
        <div class="card-header bg-white py-3 fw-bold">Recent Sync Runs</div>
        <div class="table-responsive">
          <table class="table table-sm mb-0 small">
            <thead class="table-light"><tr><th>#</th><th>Trigger</th><th>Status</th><th>Counts (C/U/N/E)</th><th>Started</th></tr></thead>
            <tbody>
              <?php foreach ($runs as $r): ?>
                <tr>
                  <td>#<?= (int)$r['id'] ?></td>
                  <td><?= e($r['trigger_type']) ?></td>
                  <td><span class="badge <?= $r['status'] === 'completed' ? 'bg-success' : ($r['status'] === 'failed' ? 'bg-danger' : 'bg-warning text-dark') ?>"><?= e($r['status']) ?></span></td>
                  <td><?= (int)$r['created_candidates'] ?> / <?= (int)$r['updated_candidates'] ?> / <?= (int)$r['unchanged_rows'] ?> / <?= (int)$r['failed_rows'] ?></td>
                  <td class="text-muted"><?= e($r['started_at']) ?></td>
                </tr>
              <?php endforeach; ?>
              <?php if (empty($runs)): ?><tr><td colspan="5" class="text-center text-muted py-3">No runs yet.</td></tr><?php endif; ?>
            </tbody>
          </table>
        </div>
      </div>
    </div>
    <div class="col-lg-6">
      <div class="card border-0 shadow-sm">
        <div class="card-header bg-white py-3 fw-bold">Audit Logs</div>
        <div class="table-responsive">
          <table class="table table-sm mb-0 small">
            <thead class="table-light"><tr><th>Event</th><th>SKU</th><th>Description</th><th>Time</th></tr></thead>
            <tbody>
              <?php foreach ($logs as $l): ?>
                <tr>
                  <td><code><?= e($l['event_type']) ?></code></td>
                  <td class="font-monospace"><?= e($l['sku'] ?: '—') ?></td>
                  <td><?= e($l['description']) ?></td>
                  <td class="text-muted"><?= e($l['created_at']) ?></td>
                </tr>
              <?php endforeach; ?>
              <?php if (empty($logs)): ?><tr><td colspan="4" class="text-center text-muted py-3">No logs yet.</td></tr><?php endif; ?>
            </tbody>
          </table>
        </div>
      </div>
    </div>
  </div>
<?php endif; ?>

<?php include __DIR__ . '/includes/footer.php'; ?>
