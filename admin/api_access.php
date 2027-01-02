<?php
require_once __DIR__ . '/includes/auth.php';
require_permission('settings.api');

use App\Support\Api\ApiClients;

$clients = new ApiClients(db());
$newKey = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'create') {
        $name = trim((string)($_POST['name'] ?? ''));
        try {
            $created = $clients->create(
                $name,
                array_map('strval', (array)($_POST['scopes'] ?? [])),
                preg_split('/[\s,]+/', (string)($_POST['allowed_ips'] ?? ''), -1, PREG_SPLIT_NO_EMPTY),
                (int)($_POST['rate_per_minute'] ?? 60),
                (int)(current_user()['id'] ?? 0) ?: null
            );
            // Shown in this answer only, so that the key is not saved anywhere, not even in the session
            $newKey = ['name' => $name, 'key' => $created['key']];
            log_activity('api.key_created', "Created API key #{$created['id']}: {$name}");
        } catch (InvalidArgumentException $e) {
            flash('danger', $e->getMessage());
        }
    }

    if ($action === 'revoke') {
        $id = (int)($_POST['client_id'] ?? 0);
        if ($clients->revoke($id)) {
            log_activity('api.key_revoked', "Revoked API key #{$id}");
            flash('success', 'The key is revoked. It stopped working immediately.');
        }
    }
    if (!$newKey) {
        admin_redirect('api_access.php');
    }
}

$list = $clients->all();
$clientId = (int)($_GET['client_id'] ?? 0);
$refused = !empty($_GET['refused']);
$where = [];
$params = [];
if ($clientId > 0) {
    $where[] = 'l.client_id = ?';
    $params[] = $clientId;
}
if ($refused) {
    $where[] = 'l.status >= 400';
}
$whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

$perPage = 25;
$count = db()->prepare("SELECT COUNT(*) FROM api_audit_log l {$whereSql}");
$count->execute($params);
$total = (int)$count->fetchColumn();
$pages = max(1, (int)ceil($total / $perPage));
$page = max(1, min($pages, (int)($_GET['page'] ?? 1)));
$st = db()->prepare(
    "SELECT l.*, c.name AS client_name, o.order_number
     FROM api_audit_log l
     LEFT JOIN api_clients c ON c.id = l.client_id
     LEFT JOIN orders o ON o.id = l.order_id
     {$whereSql}
     ORDER BY l.id DESC
     LIMIT {$perPage} OFFSET " . ($page - 1) * $perPage
);
$st->execute($params);
$log = $st->fetchAll(PDO::FETCH_ASSOC);

$pageTitle = 'API Access';
$showPageTitle = false; // page renders its own heading block
header('Cache-Control: no-store');
include __DIR__ . '/includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-2">
  <div>
    <h4 class="fw-bold mb-1">API Access</h4>
    <div class="text-muted small">Keys that let other systems of your business, such as Jinishpotro AI, place orders in this store.</div>
  </div>
  <button type="button" class="btn btn-primary btn-sm" data-bs-toggle="modal" data-bs-target="#keyModal">
    <i class="bi bi-plus-lg me-1"></i> Create key
  </button>
</div>

<?php if ($newKey): ?>
  <div class="alert alert-warning" role="alert">
    <div class="fw-semibold mb-1">Copy the key for "<?= e($newKey['name']) ?>" now. It is not shown again.</div>
    <div class="input-group input-group-sm mb-2">
      <input type="text" id="newKey" class="form-control font-monospace" value="<?= e($newKey['key']) ?>" readonly aria-label="New API key" onfocus="this.select()">
      <button type="button" class="btn btn-outline-dark" onclick="copyKey(this)">Copy</button>
    </div>
    <div class="small">Whoever has it can use the API as this system. Keep it on the other system's server, never in a web page or an app.</div>
  </div>
<?php endif; ?>

<div class="card border-0 shadow-sm mb-4">
  <div class="table-responsive">
    <table class="table table-hover align-middle mb-0 small">
      <thead class="table-light">
        <tr>
          <th>Key</th>
          <th>May</th>
          <th>From</th>
          <th>Last request</th>
          <th class="text-end">Status</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($list as $c): ?>
          <tr class="<?= $c['revoked_at'] ? 'text-muted' : '' ?>">
            <td>
              <div class="fw-semibold text-break"><?= e($c['name']) ?></div>
              <code>jp_<?= e($c['key_id']) ?>_...</code>
            </td>
            <td class="text-nowrap">
              <?php foreach (explode(',', $c['scopes']) as $scope): ?>
                <div><?= e(ApiClients::SCOPES[$scope] ?? $scope) ?></div>
              <?php endforeach; ?>
            </td>
            <td>
              <?= e($c['allowed_ips'] !== '' ? str_replace(',', ', ', $c['allowed_ips']) : 'Any address') ?>
              <div class="text-muted"><?= (int)$c['rate_per_minute'] ?> requests a minute</div>
            </td>
            <td class="text-nowrap">
              <?= $c['last_used_at'] ? e(format_date($c['last_used_at'])) : 'Never' ?>
              <div class="text-muted">Created <?= e(format_date($c['created_at'])) ?></div>
            </td>
            <td class="text-end text-nowrap">
              <?php if ($c['revoked_at']): ?>
                <span class="badge text-bg-secondary">Revoked <?= e(format_date($c['revoked_at'])) ?></span>
              <?php else: ?>
                <span class="badge text-bg-success me-1">Active</span>
                <form method="post" class="d-inline" onsubmit="return confirm('Revoke this key? The system that uses it loses access immediately, and this cannot be undone.');">
                  <?= csrf_field() ?>
                  <input type="hidden" name="action" value="revoke">
                  <input type="hidden" name="client_id" value="<?= (int)$c['id'] ?>">
                  <button type="submit" class="btn btn-sm btn-outline-danger py-0 px-2">Revoke</button>
                </form>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
        <?php if (!$list): ?>
          <tr><td colspan="5" class="text-center text-muted py-4">There are no keys, so the API refuses everyone.</td></tr>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<div class="card border-0 shadow-sm">
  <div class="card-body">
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
      <h5 class="card-title mb-0">Requests <span class="text-muted small fw-normal"><?= number_format($total) ?></span></h5>
      <form method="get" class="d-flex align-items-center gap-3">
        <select name="client_id" class="form-select form-select-sm w-auto" aria-label="Key" onchange="this.form.submit()">
          <option value="0">All keys</option>
          <?php foreach ($list as $c): ?>
            <option value="<?= (int)$c['id'] ?>" <?= $clientId === (int)$c['id'] ? 'selected' : '' ?>><?= e($c['name']) ?> (<?= e(substr($c['key_id'], 0, 4)) ?>)</option>
          <?php endforeach; ?>
        </select>
        <div class="form-check mb-0">
          <input type="checkbox" class="form-check-input" id="refused" name="refused" value="1" <?= $refused ? 'checked' : '' ?> onchange="this.form.submit()">
          <label class="form-check-label small text-nowrap" for="refused">Only refused</label>
        </div>
      </form>
    </div>
    <div class="table-responsive">
      <table class="table align-middle small">
        <thead>
          <tr><th>When</th><th>Key</th><th>Request</th><th>Details</th></tr>
        </thead>
        <tbody>
          <?php foreach ($log as $r): ?>
            <tr>
              <td class="text-nowrap">
                <?= e(format_date($r['created_at'], 'M j, Y H:i:s')) ?>
                <div class="text-muted"><?= e($r['request_id']) ?></div>
              </td>
              <td>
                <?= $r['client_name'] !== null ? e($r['client_name']) : '<span class="text-muted">Unknown</span>' ?>
                <div class="text-muted"><?= e($r['ip_address']) ?></div>
              </td>
              <td class="text-nowrap">
                <code><?= e($r['method'] . ' ' . $r['path']) ?></code>
                <div>
                  <span class="badge <?= (int)$r['status'] < 400 ? 'text-bg-success' : ((int)$r['status'] < 500 ? 'text-bg-warning' : 'text-bg-danger') ?>"><?= (int)$r['status'] ?></span>
                  <?= e((string)$r['error_code']) ?>
                </div>
              </td>
              <td class="text-break" style="min-width: 16rem;">
                <?php if ($r['order_number'] !== null): ?>
                  <a href="<?= e(admin_url('order_view.php?id=' . (int)$r['order_id'])) ?>"><?= e($r['order_number']) ?></a>
                <?php endif; ?>
                <?= e((string)$r['detail']) ?>
                <div class="text-muted"><?= (int)$r['duration_ms'] ?> ms</div>
              </td>
            </tr>
          <?php endforeach; ?>
          <?php if (!$log): ?>
            <tr><td colspan="4" class="text-center text-muted py-4">No requests<?= $where ? ' match' : ' yet' ?>.</td></tr>
          <?php endif; ?>
        </tbody>
      </table>
    </div>
    <?= render_admin_pagination($page, $pages, $_GET, 15) ?>
  </div>
</div>

<div class="modal fade" id="keyModal" tabindex="-1" aria-labelledby="keyModalTitle" aria-hidden="true">
  <div class="modal-dialog">
    <form method="post" class="modal-content">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="create">
      <div class="modal-header">
        <h5 class="modal-title fw-bold" id="keyModalTitle">Create API key</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body">
        <div class="mb-3">
          <label class="form-label fw-semibold" for="keyName">Name of the system</label>
          <input type="text" name="name" id="keyName" class="form-control" maxlength="100" placeholder="Jinishpotro AI" required>
          <div class="form-text">Shown in the history of the orders it places, which customers can read.</div>
        </div>
        <fieldset class="mb-3">
          <legend class="form-label fw-semibold fs-6">It may</legend>
          <div class="form-check">
            <input type="checkbox" class="form-check-input" name="scopes[]" value="orders.quote" id="scopeQuote" checked>
            <label class="form-check-label" for="scopeQuote">Price orders <span class="text-muted small">changes nothing in the store</span></label>
          </div>
          <div class="form-check">
            <input type="checkbox" class="form-check-input" name="scopes[]" value="orders.create" id="scopeCreate">
            <label class="form-check-label" for="scopeCreate">Place orders <span class="text-muted small">includes pricing them</span></label>
          </div>
        </fieldset>
        <div class="mb-3">
          <label class="form-label fw-semibold" for="keyIps">Only from these IP addresses</label>
          <input type="text" name="allowed_ips" id="keyIps" class="form-control" placeholder="203.0.113.10, 198.51.100.0/24">
          <div class="form-text">Recommended when the system has a fixed address. Empty allows any.</div>
        </div>
        <div>
          <label class="form-label fw-semibold" for="keyRate">Requests per minute</label>
          <input type="number" name="rate_per_minute" id="keyRate" class="form-control w-auto" value="60" min="1" max="6000" required>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
        <button type="submit" class="btn btn-primary">Create key</button>
      </div>
    </form>
  </div>
</div>

<script>
<?php if ($newKey): ?>
history.replaceState(null, '', location.href); // so that a reload does not create another key
<?php endif; ?>
function copyKey(button) {
  const field = document.getElementById('newKey');
  field.select();
  // The clipboard API is missing on pages without https
  (navigator.clipboard ? navigator.clipboard.writeText(field.value) : Promise.reject())
    .catch(() => { if (!document.execCommand('copy')) throw new Error('copy failed'); })
    .then(() => { button.textContent = 'Copied'; }, () => { button.textContent = 'Press Ctrl+C'; });
}
</script>

<?php include __DIR__ . '/includes/footer.php'; ?>
