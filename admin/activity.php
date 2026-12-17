<?php
require_once __DIR__ . '/includes/auth.php';
require_permission('activity.view');

$pageTitle = 'Activity log';

$actionQ = trim((string)($_GET['action'] ?? ''));
$userId  = (int)($_GET['user_id'] ?? 0);
$dateFrom = trim((string)($_GET['from'] ?? ''));
$dateTo   = trim((string)($_GET['to'] ?? ''));

$where = [];
$params = [];
if ($actionQ !== '') {
    $where[] = 'a.action LIKE :act';
    $params[':act'] = '%' . $actionQ . '%';
}
if ($userId > 0) {
    $where[] = 'a.user_id = :uid';
    $params[':uid'] = $userId;
}
if ($dateFrom !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom)) {
    $where[] = 'a.created_at >= :df';
    $params[':df'] = $dateFrom . ' 00:00:00';
}
if ($dateTo !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo)) {
    $where[] = 'a.created_at <= :dt';
    $params[':dt'] = $dateTo . ' 23:59:59';
}
$whereSql = $where ? ('WHERE ' . implode(' AND ', $where)) : '';

if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    require_permission('analytics.export', 'activity.view');
    $stExp = db()->prepare(
        "SELECT a.id, u.name AS user_name, a.action, a.description, a.ip_address, a.created_at
         FROM activity_log a
         LEFT JOIN users u ON u.id = a.user_id
         {$whereSql}
         ORDER BY a.created_at DESC
         LIMIT 5000"
    );
    $stExp->execute($params);
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="activity_log_' . date('Ymd_His') . '.csv"');
    echo "\xEF\xBB\xBF";
    $out = fopen('php://output', 'w');
    fputcsv($out, ['ID', 'User', 'Action', 'Description', 'IP', 'Created At']);
    $csvSafe = static function (?string $v): string {
        $s = (string)$v;
        return ($s !== '' && in_array($s[0], ['=', '+', '-', '@', "\t", "\r"], true)) ? ("'" . $s) : $s;
    };
    while ($r = $stExp->fetch(PDO::FETCH_ASSOC)) {
        fputcsv($out, [$r['id'], $csvSafe($r['user_name']), $csvSafe($r['action']), $csvSafe($r['description']), $r['ip_address'], $r['created_at']]);
    }
    fclose($out);
    exit;
}

$perPage = max(5, min(100, (int)($_GET['per_page'] ?? setting('items_per_page', '15'))));
$page    = max(1, (int) ($_GET['page'] ?? 1));
$offset  = ($page - 1) * $perPage;

$cntStmt = db()->prepare("SELECT COUNT(*) FROM activity_log a {$whereSql}");
$cntStmt->execute($params);
$total = (int)$cntStmt->fetchColumn();
$pages = max(1, (int) ceil($total / $perPage));

$stmt = db()->prepare(
    "SELECT a.id, a.user_id, a.action, a.description, a.ip_address, a.created_at, u.name AS user_name
     FROM activity_log a
     LEFT JOIN users u ON u.id = a.user_id
     {$whereSql}
     ORDER BY a.created_at DESC
     LIMIT :lim OFFSET :off"
);
foreach ($params as $k => $v) {
    $stmt->bindValue($k, $v);
}
$stmt->bindValue(':lim', $perPage, PDO::PARAM_INT);
$stmt->bindValue(':off', $offset,  PDO::PARAM_INT);
$stmt->execute();
$rows = $stmt->fetchAll();

$users = db()->query('SELECT id, name FROM users ORDER BY name ASC')->fetchAll(PDO::FETCH_ASSOC);

include __DIR__ . '/includes/header.php';
?>
<div class="card mb-3">
  <div class="card-body py-2">
    <form method="get" class="row g-2 align-items-end">
      <div class="col-md-3">
        <label class="form-label small text-muted">Action</label>
        <input type="text" name="action" class="form-control form-control-sm" value="<?= e($actionQ) ?>" placeholder="e.g. order, vendor">
      </div>
      <div class="col-md-3">
        <label class="form-label small text-muted">User</label>
        <select name="user_id" class="form-select form-select-sm">
          <option value="0">All Users</option>
          <?php foreach ($users as $u): ?>
            <option value="<?= (int)$u['id'] ?>" <?= $userId === (int)$u['id'] ? 'selected' : '' ?>><?= e($u['name']) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="col-md-2">
        <label class="form-label small text-muted">From</label>
        <input type="date" name="from" class="form-control form-control-sm" value="<?= e($dateFrom) ?>">
      </div>
      <div class="col-md-2">
        <label class="form-label small text-muted">To</label>
        <input type="date" name="to" class="form-control form-control-sm" value="<?= e($dateTo) ?>">
      </div>
      <div class="col-md-2 d-flex gap-1">
        <button type="submit" class="btn btn-sm btn-primary">Filter</button>
        <a href="<?= e(admin_url('activity.php?' . http_build_query(array_merge($_GET, ['export' => 'csv'])))) ?>" class="btn btn-sm btn-outline-success">CSV</a>
      </div>
    </form>
  </div>
</div>

<div class="card">
  <div class="card-body">
    <div class="d-flex justify-content-between align-items-center mb-3">
      <h5 class="card-title mb-0">All activity</h5>
      <span class="text-muted small"><?= number_format($total) ?> events</span>
    </div>
    <div class="table-responsive">
      <table class="table align-middle">
        <thead>
          <tr>
            <th>User</th><th>Action</th><th>Details</th><th>IP</th><th>When</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($rows as $a): ?>
            <tr>
              <td><?= e($a['user_name'] ?? '—') ?></td>
              <td><span class="badge text-bg-secondary"><?= e($a['action']) ?></span></td>
              <td class="small text-muted"><?= e((string)($a['description'] ?? '—')) ?></td>
              <td><code><?= e($a['ip_address'] ?? '—') ?></code></td>
              <td class="text-muted"><?= e(format_date($a['created_at'])) ?></td>
            </tr>
          <?php endforeach; ?>
          <?php if (!$rows): ?>
            <tr><td colspan="5" class="text-center text-muted py-4">No activity yet.</td></tr>
          <?php endif; ?>
        </tbody>
      </table>
    </div>

    <div class="mt-3">
      <?= render_admin_pagination($page, $pages, $_GET, 15) ?>
    </div>
  </div>
</div>
<?php include __DIR__ . '/includes/footer.php'; ?>
