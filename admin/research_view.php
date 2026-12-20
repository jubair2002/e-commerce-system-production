<?php
require_once __DIR__ . '/includes/auth.php';
require_permission('research.view', 'research.manage', 'research.delete');

research_ensure_tables();
$pdo     = db();
$adminId = (int)(current_user()['id'] ?? 0);
$id      = (int)($_GET['id'] ?? 0);

$st = $pdo->prepare(
    "SELECT pr.*, c.name AS category_name, u.name AS creator_name,
            p.name AS linked_product_name, p.slug AS linked_product_slug, p.status AS linked_product_status
     FROM product_research pr
     LEFT JOIN categories c ON c.id = pr.category_id
     LEFT JOIN users u ON u.id = pr.created_by
     LEFT JOIN products p ON p.id = pr.linked_product_id
     WHERE pr.id = ? LIMIT 1"
);
$st->execute([$id]);
$record = $st->fetch(PDO::FETCH_ASSOC);

if (!$record) {
    flash('warning', 'Research record not found.');
    admin_redirect('research.php');
}

// POST Handlers: Status Change, Link Product, Unlink Product
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_permission('research.manage');
    require_csrf();
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'change_status') {
        $newStatus = (string)($_POST['status'] ?? '');
        $note      = trim((string)($_POST['status_note'] ?? ''));
        $res = research_change_status($id, $newStatus, $adminId, $note);
        flash($res['ok'] ? 'success' : 'danger', $res['message']);
        admin_redirect('research_view.php?id=' . $id);
    }

    if ($action === 'link_product') {
        $pid = (int)($_POST['product_id'] ?? 0);
        $res = research_link_product($id, $pid, $adminId);
        flash($res['ok'] ? 'success' : 'danger', $res['message']);
        admin_redirect('research_view.php?id=' . $id);
    }

    if ($action === 'unlink_product') {
        $pdo->prepare("UPDATE product_research SET linked_product_id = NULL, linked_sku = NULL, linked_at = NULL, linked_by = NULL WHERE id = ?")
            ->execute([$id]);
        log_activity('research.unlink', "Unlinked storefront product from research #{$id}");
        flash('info', 'Storefront product unlinked.');
        admin_redirect('research_view.php?id=' . $id);
    }
}

// Search products for linkage
$linkQuery   = trim((string)($_GET['link_q'] ?? ''));
$linkMatches = [];
if ($linkQuery !== '') {
    $stSearch = $pdo->prepare(
        "SELECT id, name, sku, status, price
         FROM products
         WHERE deleted_at IS NULL AND (name LIKE :q1 OR sku LIKE :q2)
         ORDER BY id DESC LIMIT 10"
    );
    $stSearch->execute([':q1' => "%{$linkQuery}%", ':q2' => "%{$linkQuery}%"]);
    $linkMatches = $stSearch->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

$history = $pdo->prepare(
    "SELECT h.*, u.name AS admin_name
     FROM product_research_history h
     LEFT JOIN users u ON u.id = h.changed_by
     WHERE h.research_id = ?
     ORDER BY h.created_at DESC, h.id DESC"
);
$history->execute([$id]);
$historyRows = $history->fetchAll(PDO::FETCH_ASSOC) ?: [];

$statuses   = research_statuses();
$priorities = research_priorities();
$econ       = research_calculate_economics($record);
$indicators = research_evaluation_indicators($record, $econ);
$imgUrl     = research_image_url($record['image_path']);
$sMeta      = $statuses[$record['status']] ?? ['label' => ucfirst($record['status']), 'badge' => 'text-bg-secondary'];
$pMeta      = $priorities[$record['priority']] ?? ['label' => ucfirst($record['priority']), 'badge' => 'text-bg-secondary'];
$canManage  = has_permission('research.manage') || has_role('admin', 'editor');

$listingMissing = [];
if (trim((string)$record['product_name']) === '') $listingMissing[] = 'Product name';
if (empty($record['category_id'])) $listingMissing[] = 'Category';
if ($econ['selling_price_bdt'] === null || $econ['selling_price_bdt'] <= 0) $listingMissing[] = 'Proposed selling price';

$pageTitle = 'Research: ' . $record['product_name'];
$showPageTitle = false; // page renders its own heading block
include __DIR__ . '/includes/header.php';
?>

<div class="d-flex flex-wrap justify-content-between align-items-center mb-4 gap-2">
  <div>
    <a href="<?= e(admin_url('research.php')) ?>" class="btn btn-outline-secondary btn-sm mb-2">
      <i class="bi bi-arrow-left me-1"></i> Back to Research
    </a>
    <h4 class="fw-bold mb-0 d-flex align-items-center gap-2 flex-wrap">
      <span><?= e($record['product_name']) ?></span>
      <span class="badge bg-light text-dark border font-monospace fs-6"><?= e($record['research_code']) ?></span>
      <span class="badge <?= e($sMeta['badge']) ?> fs-6"><?= e($sMeta['label']) ?></span>
      <span class="badge <?= e($pMeta['badge']) ?> fs-6"><?= e($pMeta['label']) ?> Priority</span>
    </h4>
  </div>
  <div class="d-flex gap-2">
    <?php if (in_array($record['status'], ['approved', 'testing', 'promising', 'scaling'], true)): ?>
      <button type="button" class="btn btn-success btn-sm" data-bs-toggle="modal" data-bs-target="#prepareListingModal">
        <i class="bi bi-clipboard-check me-1"></i> Prepare for Listing
      </button>
    <?php endif; ?>
    <?php if ($canManage): ?>
      <a href="<?= e(admin_url('research_form.php?id=' . $id)) ?>" class="btn btn-primary btn-sm">
        <i class="bi bi-pencil me-1"></i> Edit
      </a>
    <?php endif; ?>
  </div>
</div>

<!-- Evaluation Indicators -->
<?php if (!empty($indicators)): ?>
  <div class="mb-3 d-flex flex-wrap gap-2">
    <?php foreach ($indicators as $ind): ?>
      <span class="badge <?= e($ind['class']) ?> px-2 py-1"><?= e($ind['label']) ?></span>
    <?php endforeach; ?>
  </div>
<?php endif; ?>

<div class="row g-4">
  <div class="col-lg-8">
    <!-- Pricing & Unit Economics -->
    <div class="card border-0 shadow-sm mb-4">
      <div class="card-header bg-white py-3 fw-bold">Pricing &amp; Unit Economics</div>
      <div class="card-body">
        <div class="row g-3 text-center">
          <div class="col-6 col-md-3">
            <div class="small text-muted">Original (RMB)</div>
            <div class="fs-5 fw-bold font-monospace"><?= $record['original_price_rmb'] !== null ? '¥' . number_format((float)$record['original_price_rmb'], 2) : '—' ?></div>
            <div class="small text-muted">Rate: <?= number_format((float)$econ['exchange_rate'], 2) ?></div>
          </div>
          <div class="col-6 col-md-3">
            <div class="small text-muted">Converted (BDT)</div>
            <div class="fs-5 fw-bold font-monospace"><?= $econ['estimated_product_cost_bdt'] !== null ? '৳' . number_format((float)$econ['estimated_product_cost_bdt'], 2) : '—' ?></div>
            <div class="small text-muted">Ship: ৳<?= number_format((float)$record['estimated_shipping_cost'], 0) ?> + Other: ৳<?= number_format((float)$record['estimated_other_costs'], 0) ?></div>
          </div>
          <div class="col-6 col-md-3">
            <div class="small text-muted">Est. Landed Cost</div>
            <div class="fs-5 fw-bold font-monospace"><?= $econ['estimated_landed_cost'] !== null ? '৳' . number_format((float)$econ['estimated_landed_cost'], 2) : '—' ?></div>
            <div class="small text-muted">Sell: <?= $econ['selling_price_bdt'] !== null ? '৳' . number_format((float)$econ['selling_price_bdt'], 2) : '—' ?></div>
          </div>
          <div class="col-6 col-md-3">
            <div class="small text-muted">Est. Gross Profit</div>
            <div class="fs-5 fw-bold font-monospace <?= ($econ['estimated_profit'] ?? 0) >= 0 ? 'text-success' : 'text-danger' ?>">
              <?= $econ['estimated_profit'] !== null ? '৳' . number_format((float)$econ['estimated_profit'], 2) : '—' ?>
            </div>
            <div class="small text-muted">Margin: <?= $econ['estimated_margin'] !== null ? $econ['estimated_margin'] . '%' : '—' ?></div>
          </div>
        </div>
      </div>
    </div>

    <!-- Product & Sourcing Details -->
    <div class="card border-0 shadow-sm mb-4">
      <div class="card-header bg-white py-3 fw-bold">Product &amp; Sourcing Details</div>
      <div class="card-body">
        <div class="row g-3">
          <?php if ($imgUrl): ?>
            <div class="col-md-4 text-center">
              <img src="<?= e($imgUrl) ?>" alt="" class="img-fluid rounded border" style="max-height: 220px; object-fit: cover;">
            </div>
          <?php endif; ?>
          <div class="<?= $imgUrl ? 'col-md-8' : 'col-12' ?>">
            <table class="table table-sm table-borderless small mb-0">
              <tr><td class="text-muted" style="width: 140px;">Category:</td><td class="fw-semibold"><?= e($record['category_name'] ?: 'Uncategorized') ?></td></tr>
              <tr><td class="text-muted">Brand:</td><td><?= e($record['brand'] ?: '—') ?></td></tr>
              <tr><td class="text-muted">Marketplace:</td><td><?= e($record['source_marketplace'] ?: '—') ?></td></tr>
              <tr>
                <td class="text-muted">Original Link:</td>
                <td>
                  <?php if (!empty($record['original_product_link'])): ?>
                    <a href="<?= e($record['original_product_link']) ?>" target="_blank" rel="noopener noreferrer" class="text-break">
                      Open Marketplace Link <i class="bi bi-box-arrow-up-right ms-1"></i>
                    </a>
                  <?php else: ?>
                    —
                  <?php endif; ?>
                </td>
              </tr>
              <tr><td class="text-muted">Created By:</td><td><?= e($record['creator_name'] ?: 'Admin') ?> · <?= e(date('M j, Y H:i', strtotime($record['created_at']))) ?></td></tr>
            </table>
          </div>
        </div>
        <hr>
        <div class="row g-3 small">
          <div class="col-md-6">
            <div class="fw-semibold mb-1">Product Notes</div>
            <div class="text-muted"><?= nl2br(e($record['product_notes'] ?: '—')) ?></div>
          </div>
          <div class="col-md-6">
            <div class="fw-semibold mb-1">Supplier Notes</div>
            <div class="text-muted"><?= nl2br(e($record['supplier_notes'] ?: '—')) ?></div>
          </div>
          <div class="col-md-6">
            <div class="fw-semibold mb-1">Demand Assessment</div>
            <div class="text-muted"><?= nl2br(e($record['demand_assessment'] ?: '—')) ?></div>
          </div>
          <div class="col-md-6">
            <div class="fw-semibold mb-1">Risk Assessment</div>
            <div class="text-muted"><?= nl2br(e($record['risk_assessment'] ?: '—')) ?></div>
          </div>
        </div>
      </div>
    </div>

    <!-- Pricing Calculation History -->
    <?php
      $pricingHistory = [];
      try {
          $stPh = $pdo->prepare(
              "SELECT ph.*, u.name AS admin_name
               FROM product_research_pricing_history ph
               LEFT JOIN users u ON u.id = ph.calculated_by
               WHERE ph.research_id = ?
               ORDER BY ph.id DESC LIMIT 20"
          );
          $stPh->execute([$id]);
          $pricingHistory = $stPh->fetchAll(PDO::FETCH_ASSOC) ?: [];
      } catch (Throwable $e) {}
    ?>
    <div class="card border-0 shadow-sm mb-4">
      <div class="card-header bg-white py-3 fw-bold">Pricing Calculation History</div>
      <div class="card-body p-0">
        <div class="table-responsive">
          <table class="table table-sm align-middle mb-0 small">
            <thead class="table-light">
              <tr>
                <th>Date</th>
                <th class="text-end">RMB</th>
                <th class="text-end">Rate</th>
                <th class="text-end">Est. Landed</th>
                <th class="text-end">Sell Price</th>
                <th class="text-end">Gross Profit</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($pricingHistory as $ph): ?>
                <tr>
                  <td class="text-muted"><?= e(date('M j, H:i', strtotime($ph['created_at']))) ?></td>
                  <td class="text-end"><?= $ph['original_price_rmb'] !== null ? '¥' . number_format((float)$ph['original_price_rmb'], 2) : '—' ?></td>
                  <td class="text-end"><?= number_format((float)$ph['exchange_rate'], 2) ?></td>
                  <td class="text-end"><?= $ph['estimated_landed_cost_bdt'] !== null ? '৳' . number_format((float)$ph['estimated_landed_cost_bdt'], 0) : '—' ?></td>
                  <td class="text-end fw-semibold"><?= $ph['proposed_selling_price'] !== null ? '৳' . number_format((float)$ph['proposed_selling_price'], 0) : '—' ?></td>
                  <td class="text-end text-success"><?= $ph['estimated_gross_profit'] !== null ? '৳' . number_format((float)$ph['estimated_gross_profit'], 0) . ' (' . number_format((float)$ph['estimated_gross_margin_pct'], 1) . '%)' : '—' ?></td>
                </tr>
              <?php endforeach; ?>
              <?php if (empty($pricingHistory)): ?>
                <tr><td colspan="6" class="text-center text-muted py-3">No pricing history snapshots yet.</td></tr>
              <?php endif; ?>
            </tbody>
          </table>
        </div>
      </div>
    </div>

    <!-- Status History -->
    <div class="card border-0 shadow-sm">
      <div class="card-header bg-white py-3 fw-bold">Status Change History</div>
      <div class="card-body p-0">
        <ul class="list-group list-group-flush small">
          <?php foreach ($historyRows as $h): ?>
            <li class="list-group-item d-flex justify-content-between align-items-center">
              <div>
                <?= e($h['old_status'] ? ucfirst($h['old_status']) . ' → ' : '') ?>
                <strong><?= e(ucfirst($h['new_status'])) ?></strong>
                <?php if (!empty($h['note'])): ?> · <span class="text-muted"><?= e($h['note']) ?></span><?php endif; ?>
              </div>
              <div class="text-muted" style="font-size: 0.75rem;">
                <?= e($h['admin_name'] ?: 'System') ?> · <?= e(date('M j, Y H:i', strtotime($h['created_at']))) ?>
              </div>
            </li>
          <?php endforeach; ?>
          <?php if (empty($historyRows)): ?>
            <li class="list-group-item text-muted text-center py-3">No history recorded yet.</li>
          <?php endif; ?>
        </ul>
      </div>
    </div>
  </div>

  <!-- Right Column: Status Action + Product Linkage -->
  <div class="col-lg-4">
    <?php if ($canManage): ?>
      <div class="card border-0 shadow-sm mb-4">
        <div class="card-header bg-white py-3 fw-bold">Change Research Status</div>
        <div class="card-body">
          <form method="post">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="change_status">
            <div class="mb-2">
              <select name="status" class="form-select form-select-sm">
                <?php foreach ($statuses as $k => $m): ?>
                  <option value="<?= e($k) ?>" <?= $record['status'] === $k ? 'selected' : '' ?>><?= e($m['label']) ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="mb-2">
              <input type="text" name="status_note" class="form-control form-control-sm" placeholder="Optional note...">
            </div>
            <button type="submit" class="btn btn-primary btn-sm w-100">Update Status</button>
          </form>
        </div>
      </div>
    <?php endif; ?>

    <!-- Storefront Product Linkage -->
    <div class="card border-0 shadow-sm">
      <div class="card-header bg-white py-3 fw-bold">Storefront Product Linkage</div>
      <div class="card-body small">
        <?php if (!empty($record['linked_product_id'])): ?>
          <div class="p-3 bg-success bg-opacity-10 border border-success rounded mb-2">
            <div class="fw-bold text-success mb-1"><i class="bi bi-link-45deg"></i> Linked Storefront Product</div>
            <div><a href="<?= e(admin_url('product_form.php?id=' . (int)$record['linked_product_id'])) ?>" class="fw-semibold text-decoration-none"><?= e($record['linked_product_name'] ?: 'Product #' . $record['linked_product_id']) ?></a></div>
            <div class="text-muted">SKU: <code><?= e($record['linked_sku'] ?: '—') ?></code> · Status: <?= e(ucfirst($record['linked_product_status'] ?? 'active')) ?></div>
            <div class="mt-2 d-flex gap-2">
              <a href="<?= e(admin_url('analytics_product.php?id=' . (int)$record['linked_product_id'])) ?>" class="btn btn-outline-success btn-sm py-0 px-2">Analytics</a>
              <?php if ($canManage): ?>
                <form method="post" class="d-inline" onsubmit="return confirm('Unlink this storefront product?');">
                  <?= csrf_field() ?>
                  <input type="hidden" name="action" value="unlink_product">
                  <button type="submit" class="btn btn-outline-danger btn-sm py-0 px-2">Unlink</button>
                </form>
              <?php endif; ?>
            </div>
          </div>
        <?php elseif ($canManage): ?>
          <p class="text-muted mb-2">After manually importing this product via Google Sheets &rarr; CSV Import, link it here by SKU or name:</p>
          <form method="get" class="mb-2">
            <input type="hidden" name="id" value="<?= $id ?>">
            <div class="input-group input-group-sm">
              <input type="text" name="link_q" class="form-control" value="<?= e($linkQuery) ?>" placeholder="Search SKU or product name...">
              <button type="submit" class="btn btn-outline-primary">Find</button>
            </div>
          </form>
          <?php if ($linkQuery !== ''): ?>
            <?php if (empty($linkMatches)): ?>
              <div class="text-muted">No matching products found.</div>
            <?php else: ?>
              <ul class="list-group list-group-flush border rounded">
                <?php foreach ($linkMatches as $mp): ?>
                  <li class="list-group-item d-flex justify-content-between align-items-center py-2">
                    <div>
                      <div class="fw-semibold"><?= e($mp['name']) ?></div>
                      <div class="text-muted" style="font-size: 0.72rem;">SKU: <code><?= e($mp['sku'] ?: '—') ?></code></div>
                    </div>
                    <form method="post" class="m-0">
                      <?= csrf_field() ?>
                      <input type="hidden" name="action" value="link_product">
                      <input type="hidden" name="product_id" value="<?= (int)$mp['id'] ?>">
                      <button type="submit" class="btn btn-sm btn-primary py-0 px-2">Link</button>
                    </form>
                  </li>
                <?php endforeach; ?>
              </ul>
            <?php endif; ?>
          <?php endif; ?>
        <?php else: ?>
          <div class="text-muted">Not linked to a storefront product yet.</div>
        <?php endif; ?>
      </div>
    </div>
  </div>
</div>

<!-- Prepare for Listing Modal (Manual Google Sheets Handoff) -->
<div class="modal fade" id="prepareListingModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-lg">
    <div class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title fw-bold"><i class="bi bi-clipboard-check text-success me-2"></i> Prepare for Listing (Google Sheets Handoff)</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
      </div>
      <div class="modal-body">
        <?php if (!empty($listingMissing)): ?>
          <div class="alert alert-warning small">
            <strong>Incomplete fields:</strong> <?= e(implode(', ', $listingMissing)) ?>. You can still review or edit before copying to Google Sheets.
          </div>
        <?php endif; ?>
        <p class="small text-muted">Copy these CSV-compatible fields into your Google Sheets template, then download CSV and import via <strong>Product Import</strong>. This does not auto-publish anything.</p>
        <?php
          $csvTabRow = implode("\t", [
              $record['product_name'],
              '', // sku (assign in sheet)
              'simple',
              $record['category_name'] ?: '',
              $econ['selling_price_bdt'] !== null ? number_format((float)$econ['selling_price_bdt'], 2, '.', '') : '',
              '', // sale_price
              '0', // stock
              '', '', '', // color, size, model
              '', // short_description
              $record['product_notes'] ?: '',
              $record['brand'] ?: '',
              '', '', '', '', // tags, meta_*
              'draft',
              '0',
          ]);
        ?>
        <div class="mb-3">
          <label class="form-label small fw-semibold">CSV-Compatible Row (Tab-separated for direct paste into Google Sheets)</label>
          <textarea class="form-control form-control-sm font-monospace" id="gsPasteBox" rows="3" readonly><?= e($csvTabRow) ?></textarea>
          <button type="button" class="btn btn-sm btn-outline-primary mt-2" onclick="navigator.clipboard.writeText(document.getElementById('gsPasteBox').value); this.textContent='Copied!';">
            <i class="bi bi-clipboard me-1"></i> Copy Row for Google Sheets
          </button>
        </div>
        <?php if (!empty($record['original_product_link'])): ?>
          <div class="p-2 bg-light rounded border small">
            <strong>Original Marketplace Link (reference only):</strong><br>
            <a href="<?= e($record['original_product_link']) ?>" target="_blank" rel="noopener noreferrer"><?= e($record['original_product_link']) ?></a>
          </div>
        <?php endif; ?>
      </div>
      <div class="modal-footer">
        <a href="<?= e(admin_url('product_import.php')) ?>" class="btn btn-outline-dark btn-sm">Open Product Import Page</a>
        <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Close</button>
      </div>
    </div>
  </div>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
