<?php
require_once __DIR__ . '/includes/auth.php';
require_permission('research.view', 'research.manage', 'research.delete');

research_ensure_tables();
$pageTitle = 'Product Research';
$pdo       = db();

// Delete handler
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete') {
    require_permission('research.delete');
    require_csrf();
    $id = (int)($_POST['id'] ?? 0);
    $st = $pdo->prepare("SELECT id, product_name, image_path, file_id FROM product_research WHERE id = ? LIMIT 1");
    $st->execute([$id]);
    if ($row = $st->fetch(PDO::FETCH_ASSOC)) {
        if (!empty($row['file_id']) && function_exists('storage')) {
            try { storage()->deleteFile((int)$row['file_id']); } catch (Throwable $e) {}
        }
        if (!empty($row['image_path']) && defined('UPLOADS_PATH') && file_exists(UPLOADS_PATH . '/research/' . $row['image_path'])) {
            @unlink(UPLOADS_PATH . '/research/' . $row['image_path']);
        }
        $pdo->prepare("DELETE FROM product_research WHERE id = ?")->execute([$id]);
        log_activity('research.delete', "Deleted research record #{$id}: {$row['product_name']}");
        flash('success', "Deleted research record \"{$row['product_name']}\".");
    } else {
        flash('warning', 'Research record not found.');
    }
    admin_redirect('research.php');
}

// Filters & Sorting
$search      = trim((string)($_GET['q'] ?? ''));
$catId       = (int)($_GET['category'] ?? 0);
$marketplace = trim((string)($_GET['marketplace'] ?? ''));
$status      = trim((string)($_GET['status'] ?? ''));
$priority    = trim((string)($_GET['priority'] ?? ''));
$sort        = trim((string)($_GET['sort'] ?? 'newest'));
$perPage     = max(10, min(100, (int)($_GET['per_page'] ?? 15)));
$page        = max(1, (int)($_GET['page'] ?? 1));
$offset      = ($page - 1) * $perPage;

$statuses     = research_statuses();
$priorities   = research_priorities();
$marketplaces = research_marketplaces();

$where  = [];
$params = [];

if ($search !== '') {
    $where[] = '(pr.product_name LIKE :q1 OR pr.research_code LIKE :q2)';
    $params[':q1'] = "%{$search}%";
    $params[':q2'] = "%{$search}%";
}
if ($catId > 0) {
    $where[] = 'pr.category_id = :cid';
    $params[':cid'] = $catId;
}
if ($marketplace !== '') {
    $where[] = 'pr.source_marketplace = :mkt';
    $params[':mkt'] = $marketplace;
}
if ($status !== '' && isset($statuses[$status])) {
    $where[] = 'pr.status = :st';
    $params[':st'] = $status;
}
if ($priority !== '' && isset($priorities[$priority])) {
    $where[] = 'pr.priority = :prio';
    $params[':prio'] = $priority;
}

$whereSql = $where ? ('WHERE ' . implode(' AND ', $where)) : '';

$stmtCnt = $pdo->prepare("SELECT COUNT(*) FROM product_research pr {$whereSql}");
$stmtCnt->execute($params);
$total = (int)$stmtCnt->fetchColumn();
$pages = max(1, (int)ceil($total / $perPage));

$orderSql = match ($sort) {
    'oldest'      => 'pr.created_at ASC, pr.id ASC',
    'profit_desc' => '(COALESCE(pr.proposed_selling_price, (COALESCE(pr.original_price_rmb, 0) * pr.exchange_rate + pr.estimated_shipping_cost + pr.estimated_other_costs) * (1 + pr.target_markup_pct / 100)) - (COALESCE(pr.original_price_rmb, 0) * pr.exchange_rate + pr.estimated_shipping_cost + pr.estimated_other_costs)) DESC',
    'profit_asc'  => '(COALESCE(pr.proposed_selling_price, (COALESCE(pr.original_price_rmb, 0) * pr.exchange_rate + pr.estimated_shipping_cost + pr.estimated_other_costs) * (1 + pr.target_markup_pct / 100)) - (COALESCE(pr.original_price_rmb, 0) * pr.exchange_rate + pr.estimated_shipping_cost + pr.estimated_other_costs)) ASC',
    default       => 'pr.created_at DESC, pr.id DESC',
};

$stmtRows = $pdo->prepare(
    "SELECT pr.*, c.name AS category_name
     FROM product_research pr
     LEFT JOIN categories c ON c.id = pr.category_id
     {$whereSql}
     ORDER BY {$orderSql}
     LIMIT :lim OFFSET :off"
);
foreach ($params as $k => $v) {
    $stmtRows->bindValue($k, $v);
}
$stmtRows->bindValue(':lim', $perPage, PDO::PARAM_INT);
$stmtRows->bindValue(':off', $offset, PDO::PARAM_INT);
$stmtRows->execute();
$rows = $stmtRows->fetchAll(PDO::FETCH_ASSOC) ?: [];

$categories = $pdo->query("SELECT id, name FROM categories WHERE status = 'active' ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC) ?: [];
$canManage  = has_permission('research.manage') || has_role('admin', 'editor');
$canDelete  = has_permission('research.delete') || has_role('admin');

$showPageTitle = false; // page renders its own heading block

include __DIR__ . '/includes/header.php';
?>

<div class="d-flex flex-wrap justify-content-between align-items-center mb-4 gap-2">
  <div>
    <h4 class="fw-bold mb-1"><i class="bi bi-journal-text text-primary me-2"></i> Product Research</h4>
    <p class="text-muted small mb-0">Internal pre-listing research catalog (independent of storefront products).</p>
  </div>
  <div class="d-flex gap-2">
    <a href="<?= e(admin_url('research_dashboard.php')) ?>" class="btn btn-outline-secondary btn-sm">
      <i class="bi bi-grid me-1"></i> Dashboard
    </a>
    <?php if ($canManage): ?>
      <a href="<?= e(admin_url('research_form.php')) ?>" class="btn btn-primary btn-sm">
        <i class="bi bi-plus-lg me-1"></i> Add Research Product
      </a>
    <?php endif; ?>
  </div>
</div>

<!-- Filters -->
<form class="card card-body py-2 px-3 shadow-sm border-0 mb-3" method="get">
  <div class="row g-2 align-items-end">
    <div class="col-md-3">
      <label class="form-label small text-muted mb-1">Search</label>
      <input type="text" name="q" class="form-control form-control-sm" value="<?= e($search) ?>" placeholder="Product name or RSC code...">
    </div>
    <div class="col-md-2">
      <label class="form-label small text-muted mb-1">Category</label>
      <select name="category" class="form-select form-select-sm">
        <option value="0">All Categories</option>
        <?php foreach ($categories as $c): ?>
          <option value="<?= (int)$c['id'] ?>" <?= $catId === (int)$c['id'] ? 'selected' : '' ?>><?= e($c['name']) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="col-md-2">
      <label class="form-label small text-muted mb-1">Marketplace</label>
      <select name="marketplace" class="form-select form-select-sm">
        <option value="">All Sources</option>
        <?php foreach ($marketplaces as $m): ?>
          <option value="<?= e($m) ?>" <?= $marketplace === $m ? 'selected' : '' ?>><?= e($m) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="col-md-2">
      <label class="form-label small text-muted mb-1">Status</label>
      <select name="status" class="form-select form-select-sm">
        <option value="">All Statuses</option>
        <?php foreach ($statuses as $k => $meta): ?>
          <option value="<?= e($k) ?>" <?= $status === $k ? 'selected' : '' ?>><?= e($meta['label']) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="col-md-1">
      <label class="form-label small text-muted mb-1">Priority</label>
      <select name="priority" class="form-select form-select-sm">
        <option value="">All</option>
        <?php foreach ($priorities as $k => $meta): ?>
          <option value="<?= e($k) ?>" <?= $priority === $k ? 'selected' : '' ?>><?= e($meta['label']) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="col-md-1">
      <label class="form-label small text-muted mb-1">Sort</label>
      <select name="sort" class="form-select form-select-sm">
        <option value="newest" <?= $sort === 'newest' ? 'selected' : '' ?>>Newest</option>
        <option value="oldest" <?= $sort === 'oldest' ? 'selected' : '' ?>>Oldest</option>
        <option value="profit_desc" <?= $sort === 'profit_desc' ? 'selected' : '' ?>>Profit ↓</option>
        <option value="profit_asc" <?= $sort === 'profit_asc' ? 'selected' : '' ?>>Profit ↑</option>
      </select>
    </div>
    <div class="col-md-1 d-grid">
      <button type="submit" class="btn btn-dark btn-sm">Filter</button>
    </div>
  </div>
</form>

<div class="card border-0 shadow-sm">
  <div class="card-body p-0">
    <?php if (empty($rows)): ?>
      <div class="text-center py-5">
        <i class="bi bi-binoculars fs-1 text-muted d-block mb-2 opacity-50"></i>
        <h6 class="fw-bold">No research products found</h6>
        <p class="text-muted small mb-3">Start by adding a product idea from 1688, Pinduoduo, or Taobao to evaluate its landed cost and margin.</p>
        <?php if ($canManage): ?>
          <a href="<?= e(admin_url('research_form.php')) ?>" class="btn btn-primary btn-sm">
            <i class="bi bi-plus-lg me-1"></i> Add Research Product
          </a>
        <?php endif; ?>
      </div>
    <?php else: ?>
      <div class="table-responsive">
        <table class="table table-hover align-middle mb-0 small">
          <thead class="table-light">
            <tr>
              <th style="width: 52px;">Image</th>
              <th>Product Name</th>
              <th>Research Code</th>
              <th>Category</th>
              <th>Source</th>
              <th class="text-end">Original (RMB)</th>
              <th class="text-end">Proposed (BDT)</th>
              <th class="text-end">Est. Profit</th>
              <th>Priority</th>
              <th>Status</th>
              <th>Date Added</th>
              <th class="text-end">Actions</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($rows as $r): ?>
              <?php
                $rid   = (int)$r['id'];
                $econ  = research_calculate_economics($r);
                $img   = research_image_url($r['image_path']);
                $pMeta = $priorities[$r['priority']] ?? ['label' => ucfirst($r['priority']), 'badge' => 'text-bg-secondary'];
                $sMeta = $statuses[$r['status']] ?? ['label' => ucfirst($r['status']), 'badge' => 'text-bg-secondary'];
              ?>
              <tr>
                <td>
                  <?php if ($img): ?>
                    <img src="<?= e($img) ?>" class="rounded border" width="42" height="42" style="object-fit: cover;" alt="">
                  <?php else: ?>
                    <div class="rounded border bg-light d-flex align-items-center justify-content-center text-muted" style="width:42px;height:42px;">
                      <i class="bi bi-image"></i>
                    </div>
                  <?php endif; ?>
                </td>
                <td>
                  <a href="<?= e(admin_url('research_view.php?id=' . $rid)) ?>" class="fw-semibold text-decoration-none">
                    <?= e($r['product_name']) ?>
                  </a>
                  <?php if (!empty($r['linked_sku'])): ?>
                    <div class="text-success" style="font-size: 0.72rem;"><i class="bi bi-link-45deg"></i> Linked: <code><?= e($r['linked_sku']) ?></code></div>
                  <?php endif; ?>
                </td>
                <td><code><?= e($r['research_code']) ?></code></td>
                <td><?= e($r['category_name'] ?: '—') ?></td>
                <td><?= e($r['source_marketplace'] ?: '—') ?></td>
                <td class="text-end font-monospace"><?= $r['original_price_rmb'] !== null ? '¥' . number_format((float)$r['original_price_rmb'], 2) : '—' ?></td>
                <td class="text-end font-monospace"><?= $econ['selling_price_bdt'] !== null ? '৳' . number_format((float)$econ['selling_price_bdt'], 0) : '—' ?></td>
                <td class="text-end font-monospace">
                  <?php if ($econ['estimated_profit'] !== null): ?>
                    <span class="<?= $econ['estimated_profit'] >= 0 ? 'text-success fw-semibold' : 'text-danger fw-semibold' ?>">
                      ৳<?= number_format((float)$econ['estimated_profit'], 0) ?>
                    </span>
                    <div class="text-muted" style="font-size: 0.7rem;"><?= $econ['estimated_margin'] ?>%</div>
                  <?php else: ?>
                    —
                  <?php endif; ?>
                </td>
                <td><span class="badge <?= e($pMeta['badge']) ?>"><?= e($pMeta['label']) ?></span></td>
                <td><span class="badge <?= e($sMeta['badge']) ?>"><?= e($sMeta['label']) ?></span></td>
                <td class="text-muted"><?= e(date('M j, Y', strtotime($r['created_at']))) ?></td>
                <td class="text-end text-nowrap">
                  <a href="<?= e(admin_url('research_view.php?id=' . $rid)) ?>" class="btn btn-sm btn-outline-primary me-1" title="View">
                    <i class="bi bi-eye"></i>
                  </a>
                  <?php if ($canManage): ?>
                    <a href="<?= e(admin_url('research_form.php?id=' . $rid)) ?>" class="btn btn-sm btn-light border me-1" title="Edit">
                      <i class="bi bi-pencil"></i>
                    </a>
                  <?php endif; ?>
                  <?php if ($canDelete): ?>
                    <form method="post" class="d-inline" onsubmit="return confirm('Delete research record &quot;<?= e($r['product_name']) ?>&quot;?');">
                      <?= csrf_field() ?>
                      <input type="hidden" name="action" value="delete">
                      <input type="hidden" name="id" value="<?= $rid ?>">
                      <button type="submit" class="btn btn-sm btn-outline-danger" title="Delete">
                        <i class="bi bi-trash"></i>
                      </button>
                    </form>
                  <?php endif; ?>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <div class="p-3">
        <?= render_admin_pagination($page, $pages, $_GET, 15) ?>
      </div>
    <?php endif; ?>
  </div>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
