<?php
require_once __DIR__ . '/includes/auth.php';
require_permission('research.view', 'research.manage', 'research.delete');

research_ensure_tables();
$pageTitle = 'Product Research Dashboard';
$pdo       = db();

$counts    = research_status_counts();
$statuses  = research_statuses();

$recentItems = $pdo->query(
    "SELECT pr.id, pr.research_code, pr.product_name, pr.source_marketplace,
            pr.original_price_rmb, pr.exchange_rate, pr.estimated_shipping_cost,
            pr.estimated_other_costs, pr.target_markup_pct, pr.proposed_selling_price,
            pr.status, pr.priority, pr.created_at, c.name AS category_name
     FROM product_research pr
     LEFT JOIN categories c ON c.id = pr.category_id
     ORDER BY pr.created_at DESC, pr.id DESC
     LIMIT 8"
)->fetchAll(PDO::FETCH_ASSOC) ?: [];

$recentHistory = $pdo->query(
    "SELECT h.*, pr.research_code, pr.product_name, u.name AS admin_name
     FROM product_research_history h
     JOIN product_research pr ON pr.id = h.research_id
     LEFT JOIN users u ON u.id = h.changed_by
     ORDER BY h.created_at DESC, h.id DESC
     LIMIT 8"
)->fetchAll(PDO::FETCH_ASSOC) ?: [];

$catSummary = $pdo->query(
    "SELECT COALESCE(c.name, 'Uncategorized') AS category_name,
            COUNT(pr.id) AS total_count,
            SUM(CASE WHEN pr.status IN ('shortlisted','approved','promising','scaling') THEN 1 ELSE 0 END) AS active_pipeline,
            SUM(CASE WHEN pr.status IN ('testing','promising','scaling') THEN 1 ELSE 0 END) AS in_market
     FROM product_research pr
     LEFT JOIN categories c ON c.id = pr.category_id
     GROUP BY pr.category_id, c.name
     ORDER BY total_count DESC"
)->fetchAll(PDO::FETCH_ASSOC) ?: [];

$showPageTitle = false; // page renders its own heading block

include __DIR__ . '/includes/header.php';
?>

<div class="d-flex flex-wrap justify-content-between align-items-center mb-4 gap-2">
  <div>
    <h4 class="fw-bold mb-1"><i class="bi bi-binoculars text-primary me-2"></i> Product Research Dashboard</h4>
    <p class="text-muted small mb-0">Discover, evaluate pricing &amp; margins, and shortlist products before listing.</p>
  </div>
  <div class="d-flex gap-2">
    <a href="<?= e(admin_url('research.php')) ?>" class="btn btn-outline-secondary btn-sm">
      <i class="bi bi-journal-text me-1"></i> View All (<?= (int)$counts['total'] ?>)
    </a>
    <?php if (has_permission('research.manage') || has_role('admin', 'editor')): ?>
      <a href="<?= e(admin_url('research_form.php')) ?>" class="btn btn-primary btn-sm">
        <i class="bi bi-plus-lg me-1"></i> Add New Research
      </a>
    <?php endif; ?>
  </div>
</div>

<!-- Lifecycle KPI Tiles -->
<div class="row g-3 mb-4">
  <div class="col-6 col-md-3 col-xl-3">
    <div class="card border-0 shadow-sm h-100">
      <div class="card-body p-3">
        <div class="small text-muted">Total Researched</div>
        <div class="fs-3 fw-bold"><?= (int)$counts['total'] ?></div>
        <a href="<?= e(admin_url('research.php')) ?>" class="small text-decoration-none">Browse all &rarr;</a>
      </div>
    </div>
  </div>
  <div class="col-6 col-md-3 col-xl-3">
    <div class="card border-0 shadow-sm h-100">
      <div class="card-body p-3">
        <div class="small text-muted">Awaiting Evaluation</div>
        <div class="fs-3 fw-bold text-secondary"><?= (int)$counts['research'] ?></div>
        <a href="<?= e(admin_url('research.php?status=research')) ?>" class="small text-decoration-none">Filter Research &rarr;</a>
      </div>
    </div>
  </div>
  <div class="col-6 col-md-3 col-xl-3">
    <div class="card border-0 shadow-sm h-100">
      <div class="card-body p-3">
        <div class="small text-muted">Shortlisted</div>
        <div class="fs-3 fw-bold text-info"><?= (int)$counts['shortlisted'] ?></div>
        <a href="<?= e(admin_url('research.php?status=shortlisted')) ?>" class="small text-decoration-none">View Shortlisted &rarr;</a>
      </div>
    </div>
  </div>
  <div class="col-6 col-md-3 col-xl-3">
    <div class="card border-0 shadow-sm h-100">
      <div class="card-body p-3">
        <div class="small text-muted">Approved for Listing</div>
        <div class="fs-3 fw-bold text-primary"><?= (int)$counts['approved'] ?></div>
        <a href="<?= e(admin_url('research.php?status=approved')) ?>" class="small text-decoration-none">Ready to list &rarr;</a>
      </div>
    </div>
  </div>
  <div class="col-6 col-md-3 col-xl-3">
    <div class="card border-0 shadow-sm h-100">
      <div class="card-body p-3">
        <div class="small text-muted">Currently Testing</div>
        <div class="fs-3 fw-bold text-warning"><?= (int)$counts['testing'] ?></div>
        <a href="<?= e(admin_url('research.php?status=testing')) ?>" class="small text-decoration-none">View Testing &rarr;</a>
      </div>
    </div>
  </div>
  <div class="col-6 col-md-3 col-xl-3">
    <div class="card border-0 shadow-sm h-100">
      <div class="card-body p-3">
        <div class="small text-muted">Promising</div>
        <div class="fs-3 fw-bold text-success"><?= (int)$counts['promising'] ?></div>
        <a href="<?= e(admin_url('research.php?status=promising')) ?>" class="small text-decoration-none">View Promising &rarr;</a>
      </div>
    </div>
  </div>
  <div class="col-6 col-md-3 col-xl-3">
    <div class="card border-0 shadow-sm h-100">
      <div class="card-body p-3">
        <div class="small text-muted">Scaling Winners</div>
        <div class="fs-3 fw-bold text-success"><?= (int)$counts['scaling'] ?></div>
        <a href="<?= e(admin_url('research.php?status=scaling')) ?>" class="small text-decoration-none">View Scaling &rarr;</a>
      </div>
    </div>
  </div>
  <div class="col-6 col-md-3 col-xl-3">
    <div class="card border-0 shadow-sm h-100">
      <div class="card-body p-3">
        <div class="small text-muted">Rejected / Discontinued</div>
        <div class="fs-3 fw-bold text-danger"><?= (int)$counts['rejected'] + (int)$counts['discontinued'] ?></div>
        <a href="<?= e(admin_url('research.php?status=rejected')) ?>" class="small text-decoration-none">View Rejected &rarr;</a>
      </div>
    </div>
  </div>
</div>

<div class="row g-4">
  <!-- Recent Research Products -->
  <div class="col-lg-7">
    <div class="card border-0 shadow-sm h-100">
      <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center">
        <h6 class="fw-bold mb-0">Recent Research Products</h6>
        <a href="<?= e(admin_url('research.php')) ?>" class="small text-decoration-none">All &rarr;</a>
      </div>
      <div class="card-body p-0">
        <div class="table-responsive">
          <table class="table table-hover align-middle mb-0 small">
            <thead class="table-light">
              <tr>
                <th>Product</th>
                <th>Source</th>
                <th class="text-end">RMB</th>
                <th class="text-end">Est. Profit</th>
                <th>Status</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($recentItems as $item): ?>
                <?php
                  $econ = research_calculate_economics($item);
                  $stMeta = $statuses[$item['status']] ?? ['label' => ucfirst($item['status']), 'badge' => 'text-bg-secondary'];
                ?>
                <tr>
                  <td>
                    <a href="<?= e(admin_url('research_view.php?id=' . (int)$item['id'])) ?>" class="fw-semibold text-decoration-none">
                      <?= e($item['product_name']) ?>
                    </a>
                    <div class="text-muted" style="font-size: 0.72rem;"><code><?= e($item['research_code']) ?></code> · <?= e($item['category_name'] ?: 'Uncategorized') ?></div>
                  </td>
                  <td><?= e($item['source_marketplace'] ?: '—') ?></td>
                  <td class="text-end font-monospace"><?= $item['original_price_rmb'] !== null ? '¥' . number_format((float)$item['original_price_rmb'], 2) : '—' ?></td>
                  <td class="text-end font-monospace">
                    <?= $econ['estimated_profit'] !== null ? '৳' . number_format((float)$econ['estimated_profit'], 0) : '—' ?>
                  </td>
                  <td><span class="badge <?= e($stMeta['badge']) ?>"><?= e($stMeta['label']) ?></span></td>
                </tr>
              <?php endforeach; ?>
              <?php if (empty($recentItems)): ?>
                <tr><td colspan="5" class="text-center text-muted py-4">No research records yet.</td></tr>
              <?php endif; ?>
            </tbody>
          </table>
        </div>
      </div>
    </div>
  </div>

  <!-- Category-wise Summary & Recent Status Activity -->
  <div class="col-lg-5">
    <div class="card border-0 shadow-sm mb-4">
      <div class="card-header bg-white py-3">
        <h6 class="fw-bold mb-0">Category-wise Research Summary</h6>
      </div>
      <div class="card-body p-0">
        <div class="table-responsive">
          <table class="table table-sm align-middle mb-0 small">
            <thead class="table-light">
              <tr>
                <th class="ps-3">Category</th>
                <th class="text-center">Total</th>
                <th class="text-center">Pipeline</th>
                <th class="text-center pe-3">In Market</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($catSummary as $cs): ?>
                <tr>
                  <td class="ps-3 fw-medium"><?= e($cs['category_name']) ?></td>
                  <td class="text-center"><?= (int)$cs['total_count'] ?></td>
                  <td class="text-center"><?= (int)$cs['active_pipeline'] ?></td>
                  <td class="text-center pe-3"><?= (int)$cs['in_market'] ?></td>
                </tr>
              <?php endforeach; ?>
              <?php if (empty($catSummary)): ?>
                <tr><td colspan="4" class="text-center text-muted py-3">No data yet.</td></tr>
              <?php endif; ?>
            </tbody>
          </table>
        </div>
      </div>
    </div>

    <div class="card border-0 shadow-sm">
      <div class="card-header bg-white py-3">
        <h6 class="fw-bold mb-0">Recent Status Activity</h6>
      </div>
      <div class="card-body p-0">
        <ul class="list-group list-group-flush small">
          <?php foreach ($recentHistory as $h): ?>
            <li class="list-group-item">
              <div class="d-flex justify-content-between">
                <a href="<?= e(admin_url('research_view.php?id=' . (int)$h['research_id'])) ?>" class="fw-semibold text-decoration-none">
                  <?= e($h['product_name']) ?>
                </a>
                <span class="text-muted" style="font-size: 0.72rem;"><?= e(date('M j, H:i', strtotime($h['created_at']))) ?></span>
              </div>
              <div class="text-muted" style="font-size: 0.75rem;">
                <?= e($h['old_status'] ? ucfirst($h['old_status']) . ' → ' : '') ?><strong><?= e(ucfirst($h['new_status'])) ?></strong>
                <?php if (!empty($h['admin_name'])): ?> · by <?= e($h['admin_name']) ?><?php endif; ?>
              </div>
            </li>
          <?php endforeach; ?>
          <?php if (empty($recentHistory)): ?>
            <li class="list-group-item text-center text-muted py-3">No recent status transitions.</li>
          <?php endif; ?>
        </ul>
      </div>
    </div>
  </div>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
