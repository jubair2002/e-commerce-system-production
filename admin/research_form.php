<?php
require_once __DIR__ . '/includes/auth.php';
require_permission('research.manage');

research_ensure_tables();
$pdo     = db();
$adminId = (int)(current_user()['id'] ?? 0);
$id      = (int)($_GET['id'] ?? 0);

$record = [
    'id'                      => 0,
    'research_code'           => '',
    'product_name'            => '',
    'source_marketplace'      => '1688',
    'original_product_link'   => '',
    'original_price_rmb'      => '',
    'exchange_rate'           => '19.00',
    'estimated_shipping_cost' => '0.00',
    'estimated_other_costs'   => '0.00',
    'target_markup_pct'       => '50.00',
    'proposed_selling_price'  => '',
    'category_id'             => null,
    'brand'                   => '',
    'product_notes'           => '',
    'image_path'              => null,
    'file_id'                 => null,
    'supplier_notes'          => '',
    'demand_assessment'       => '',
    'risk_assessment'         => '',
    'priority'                => 'medium',
    'status'                  => 'research',
    'admin_notes'             => '',
];

if ($id > 0) {
    $st = $pdo->prepare("SELECT * FROM product_research WHERE id = ? LIMIT 1");
    $st->execute([$id]);
    $found = $st->fetch(PDO::FETCH_ASSOC);
    if (!$found) {
        flash('warning', 'Research record not found.');
        admin_redirect('research.php');
    }
    $record = $found;
}

$pageTitle    = $id > 0 ? 'Edit Research: ' . $record['product_name'] : 'Add Research Product';
$statuses     = research_statuses();
$priorities   = research_priorities();
$marketplaces = research_marketplaces();
$categories   = $pdo->query("SELECT id, name FROM categories WHERE status = 'active' ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC) ?: [];
$errors       = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();

    $productName = trim((string)($_POST['product_name'] ?? ''));
    $researchCode = trim((string)($_POST['research_code'] ?? ''));
    $marketplace = trim((string)($_POST['source_marketplace'] ?? ''));
    $origLink    = trim((string)($_POST['original_product_link'] ?? ''));
    $rmbRaw      = trim((string)($_POST['original_price_rmb'] ?? ''));
    $rateRaw     = trim((string)($_POST['exchange_rate'] ?? '19'));
    $shipRaw     = trim((string)($_POST['estimated_shipping_cost'] ?? '0'));
    $otherRaw    = trim((string)($_POST['estimated_other_costs'] ?? '0'));
    $markupRaw   = trim((string)($_POST['target_markup_pct'] ?? '50'));
    $sellRaw     = trim((string)($_POST['proposed_selling_price'] ?? ''));
    $catId       = (int)($_POST['category_id'] ?? 0);
    $brand       = trim((string)($_POST['brand'] ?? ''));
    $prodNotes   = trim((string)($_POST['product_notes'] ?? ''));
    $suppNotes   = trim((string)($_POST['supplier_notes'] ?? ''));
    $demandNotes = trim((string)($_POST['demand_assessment'] ?? ''));
    $riskNotes   = trim((string)($_POST['risk_assessment'] ?? ''));
    $priority    = in_array($_POST['priority'] ?? '', ['low', 'medium', 'high'], true) ? $_POST['priority'] : 'medium';
    $status      = isset($statuses[$_POST['status'] ?? '']) ? (string)$_POST['status'] : 'research';
    $adminNotes  = trim((string)($_POST['admin_notes'] ?? ''));
    $isDraft     = isset($_POST['save_draft']);
    if ($isDraft && $id === 0) {
        $status = 'research';
    }

    if ($productName === '') {
        $errors[] = 'Product name is required.';
    }
    if ($origLink !== '' && (!filter_var($origLink, FILTER_VALIDATE_URL) || !preg_match('#^https?://#i', $origLink))) {
        $errors[] = 'Original product URL must be a valid http:// or https:// link.';
    }
    if ($rmbRaw !== '' && (!is_numeric($rmbRaw) || (float)$rmbRaw < 0)) {
        $errors[] = 'Original RMB price must be a non-negative number.';
    }
    if (!is_numeric($rateRaw) || (float)$rateRaw <= 0) {
        $errors[] = 'Exchange rate must be greater than 0.';
    }
    if ($shipRaw !== '' && (!is_numeric($shipRaw) || (float)$shipRaw < 0)) {
        $errors[] = 'Estimated shipping cost must be non-negative.';
    }
    if ($otherRaw !== '' && (!is_numeric($otherRaw) || (float)$otherRaw < 0)) {
        $errors[] = 'Estimated other costs must be non-negative.';
    }
    if ($sellRaw !== '' && (!is_numeric($sellRaw) || (float)$sellRaw < 0)) {
        $errors[] = 'Proposed selling price must be non-negative.';
    }

    if ($researchCode === '') {
        $researchCode = $record['research_code'] ?: research_generate_code();
    } else {
        $chkCode = $pdo->prepare("SELECT id FROM product_research WHERE research_code = ? AND id <> ? LIMIT 1");
        $chkCode->execute([$researchCode, $id]);
        if ($chkCode->fetch()) {
            $errors[] = "Research code \"{$researchCode}\" is already in use.";
        }
    }

    $imagePath = $record['image_path'] ?? null;
    $fileId    = $record['file_id'] ?? null;

    if (($_POST['remove_image'] ?? '0') === '1' && empty($_FILES['image']['tmp_name'])) {
        if (!empty($fileId) && function_exists('storage')) {
            try { storage()->deleteFile((int)$fileId); } catch (Throwable $e) {}
        }
        if (!empty($imagePath) && defined('UPLOADS_PATH') && file_exists(UPLOADS_PATH . '/research/' . $imagePath)) {
            @unlink(UPLOADS_PATH . '/research/' . $imagePath);
        }
        $imagePath = null;
        $fileId    = null;
    }

    if (!$errors && !empty($_FILES['image']['tmp_name']) && is_uploaded_file($_FILES['image']['tmp_name'])) {
        $fErr = $_FILES['image']['error'] ?? UPLOAD_ERR_OK;
        if ($fErr !== UPLOAD_ERR_OK) {
            $errors[] = 'Image upload failed (code ' . $fErr . ').';
        } elseif ($_FILES['image']['size'] > 5 * 1024 * 1024) {
            $errors[] = 'Image must be 5 MB or smaller.';
        } else {
            $finfo = new finfo(FILEINFO_MIME_TYPE);
            $mime  = $finfo->file($_FILES['image']['tmp_name']);
            $allowedMimes = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif'];
            if (!isset($allowedMimes[$mime])) {
                $errors[] = 'Only JPG, PNG, WEBP, and GIF images are allowed.';
            } else {
                try {
                    if (function_exists('storage')) {
                        $stored = storage()->storeUploadedFile('research', $_FILES['image'], [
                            'owner_type' => 'product_research',
                            'owner_id'   => $id ?: null,
                            'visibility' => 'public',
                        ]);
                        if (!empty($fileId)) {
                            try { storage()->deleteFile((int)$fileId); } catch (Throwable $e) {}
                        }
                        $imagePath = $stored['storage_key'];
                        $fileId    = $stored['id'];
                    } else {
                        $destDir = UPLOADS_PATH . '/research';
                        if (!is_dir($destDir)) {
                            @mkdir($destDir, 0775, true);
                        }
                        $fname = 'rsc_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.' . $allowedMimes[$mime];
                        if (move_uploaded_file($_FILES['image']['tmp_name'], $destDir . '/' . $fname)) {
                            $imagePath = $fname;
                        }
                    }
                } catch (Throwable $e) {
                    $errors[] = 'Image upload error: ' . $e->getMessage();
                }
            }
        }
    }

    $data = [
        ':code'   => $researchCode,
        ':name'   => $productName,
        ':mkt'    => $marketplace !== '' ? $marketplace : null,
        ':link'   => $origLink !== '' ? $origLink : null,
        ':rmb'    => $rmbRaw !== '' ? round((float)$rmbRaw, 2) : null,
        ':rate'   => round((float)$rateRaw, 4),
        ':ship'   => $shipRaw !== '' ? round((float)$shipRaw, 2) : 0.00,
        ':other'  => $otherRaw !== '' ? round((float)$otherRaw, 2) : 0.00,
        ':markup' => is_numeric($markupRaw) ? round((float)$markupRaw, 2) : 50.00,
        ':sell'   => $sellRaw !== '' ? round((float)$sellRaw, 2) : null,
        ':cid'    => $catId > 0 ? $catId : null,
        ':brand'  => $brand !== '' ? $brand : null,
        ':pnotes' => $prodNotes !== '' ? $prodNotes : null,
        ':img'    => $imagePath,
        ':fid'    => $fileId,
        ':snotes' => $suppNotes !== '' ? $suppNotes : null,
        ':demand' => $demandNotes !== '' ? $demandNotes : null,
        ':risk'   => $riskNotes !== '' ? $riskNotes : null,
        ':prio'   => $priority,
        ':st'     => $status,
        ':anotes' => $adminNotes !== '' ? $adminNotes : null,
    ];

    if (!$errors) {
        if ($id > 0) {
            $oldStatus = (string)$record['status'];
            $data[':id'] = $id;
            $pdo->prepare(
                "UPDATE product_research SET
                    research_code = :code, product_name = :name, source_marketplace = :mkt,
                    original_product_link = :link, original_price_rmb = :rmb, exchange_rate = :rate,
                    estimated_shipping_cost = :ship, estimated_other_costs = :other,
                    target_markup_pct = :markup, proposed_selling_price = :sell,
                    category_id = :cid, brand = :brand, product_notes = :pnotes,
                    image_path = :img, file_id = :fid, supplier_notes = :snotes,
                    demand_assessment = :demand, risk_assessment = :risk,
                    priority = :prio, status = :st, admin_notes = :anotes, updated_at = NOW()
                 WHERE id = :id"
            )->execute($data);

            if ($oldStatus !== $status) {
                $pdo->prepare("INSERT INTO product_research_history (research_id, old_status, new_status, note, changed_by) VALUES (?, ?, ?, ?, ?)")
                    ->execute([$id, $oldStatus, $status, 'Updated via edit form', $adminId ?: null]);
            }
            research_record_pricing_snapshot($id, [
                'original_price_rmb'      => $data[':rmb'],
                'exchange_rate'           => $data[':rate'],
                'estimated_shipping_cost' => $data[':ship'],
                'estimated_other_costs'   => $data[':other'],
                'target_markup_pct'       => $data[':markup'],
                'proposed_selling_price'  => $data[':sell'],
            ], $adminId);
            log_activity('research.update', "Updated research #{$id}: {$productName}");
            flash('success', 'Research product updated.');
            admin_redirect('research_view.php?id=' . $id);
        } else {
            $data[':cby'] = $adminId ?: null;
            $pdo->prepare(
                "INSERT INTO product_research
                    (research_code, product_name, source_marketplace, original_product_link,
                     original_price_rmb, exchange_rate, estimated_shipping_cost, estimated_other_costs,
                     target_markup_pct, proposed_selling_price, category_id, brand, product_notes,
                     image_path, file_id, supplier_notes, demand_assessment, risk_assessment,
                     priority, status, admin_notes, created_by)
                 VALUES
                    (:code, :name, :mkt, :link, :rmb, :rate, :ship, :other, :markup, :sell,
                     :cid, :brand, :pnotes, :img, :fid, :snotes, :demand, :risk, :prio, :st, :anotes, :cby)"
            )->execute($data);
            $newId = (int)$pdo->lastInsertId();
            $pdo->prepare("INSERT INTO product_research_history (research_id, old_status, new_status, note, changed_by) VALUES (?, NULL, ?, ?, ?)")
                ->execute([$newId, $status, 'Initial research record created', $adminId ?: null]);
            research_record_pricing_snapshot($newId, [
                'original_price_rmb'      => $data[':rmb'],
                'exchange_rate'           => $data[':rate'],
                'estimated_shipping_cost' => $data[':ship'],
                'estimated_other_costs'   => $data[':other'],
                'target_markup_pct'       => $data[':markup'],
                'proposed_selling_price'  => $data[':sell'],
            ], $adminId);
            log_activity('research.create', "Created research #{$newId}: {$productName}");
            flash('success', "Research record {$researchCode} saved.");
            admin_redirect('research_view.php?id=' . $newId);
        }
    } else {
        $record = array_merge($record, $_POST);
    }
}

$curImgUrl = research_image_url($record['image_path'] ?? null);
$curEcon   = research_calculate_economics($record);

$showPageTitle = false; // page renders its own heading block

include __DIR__ . '/includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center mb-4">
  <div>
    <a href="<?= e(admin_url($id > 0 ? 'research_view.php?id=' . $id : 'research.php')) ?>" class="btn btn-outline-secondary btn-sm mb-2">
      <i class="bi bi-arrow-left me-1"></i> Back
    </a>
    <h4 class="fw-bold mb-0"><?= $id > 0 ? 'Edit Research Product' : 'Add New Research Product' ?></h4>
  </div>
</div>

<?php if ($errors): ?>
  <div class="alert alert-danger">
    <ul class="mb-0 ps-3">
      <?php foreach ($errors as $err): ?>
        <li><?= e($err) ?></li>
      <?php endforeach; ?>
    </ul>
  </div>
<?php endif; ?>

<form method="post" enctype="multipart/form-data">
  <?= csrf_field() ?>

  <div class="row g-4">
    <div class="col-lg-8">
      <!-- Section A: Product Information -->
      <div class="card border-0 shadow-sm mb-4">
        <div class="card-header bg-white py-3 fw-bold">A. Product Information</div>
        <div class="card-body">
          <div class="row g-3">
            <div class="col-md-8">
              <label class="form-label fw-semibold">Product Name <span class="text-danger">*</span></label>
              <input type="text" name="product_name" class="form-control" required value="<?= e($record['product_name']) ?>" placeholder="e.g. Foldable Magnetic Phone Stand">
            </div>
            <div class="col-md-4">
              <label class="form-label fw-semibold">Research Code</label>
              <input type="text" name="research_code" class="form-control font-monospace" value="<?= e($record['research_code']) ?>" placeholder="Auto-generated (RSC-...)">
            </div>
            <div class="col-md-6">
              <label class="form-label fw-semibold">Primary Category</label>
              <select name="category_id" class="form-select">
                <option value="0">-- Select Category --</option>
                <?php foreach ($categories as $c): ?>
                  <option value="<?= (int)$c['id'] ?>" <?= (int)($record['category_id'] ?? 0) === (int)$c['id'] ? 'selected' : '' ?>><?= e($c['name']) ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="col-md-6">
              <label class="form-label fw-semibold">Brand <small class="text-muted">(optional)</small></label>
              <input type="text" name="brand" class="form-control" value="<?= e($record['brand'] ?? '') ?>" placeholder="Generic / OEM / Brand">
            </div>
            <div class="col-12">
              <label class="form-label fw-semibold">Product Image</label>
              <input type="file" name="image" class="form-control" accept="image/jpeg,image/png,image/webp,image/gif">
              <input type="hidden" name="remove_image" id="removeResearchImageInput" value="0">
              <?php if ($curImgUrl): ?>
                <div class="mt-2 p-2 bg-light rounded border d-inline-flex align-items-center gap-2" id="researchImgPreviewBox">
                  <img src="<?= e($curImgUrl) ?>" alt="" style="max-height: 70px;" class="rounded">
                  <button type="button" class="btn btn-sm btn-outline-danger" onclick="document.getElementById('removeResearchImageInput').value='1'; document.getElementById('researchImgPreviewBox').style.display='none';">
                    <i class="bi bi-trash"></i> Remove
                  </button>
                </div>
              <?php endif; ?>
            </div>
            <div class="col-12">
              <label class="form-label fw-semibold">Product Notes</label>
              <textarea name="product_notes" class="form-control" rows="2" placeholder="Key features, variants available, target audience..."><?= e($record['product_notes'] ?? '') ?></textarea>
            </div>
          </div>
        </div>
      </div>

      <!-- Section B: Source Information -->
      <div class="card border-0 shadow-sm mb-4">
        <div class="card-header bg-white py-3 fw-bold">B. Source Information (Chinese Marketplace)</div>
        <div class="card-body">
          <div class="row g-3">
            <div class="col-md-4">
              <label class="form-label fw-semibold">Marketplace</label>
              <select name="source_marketplace" class="form-select">
                <option value="">-- Select --</option>
                <?php foreach ($marketplaces as $m): ?>
                  <option value="<?= e($m) ?>" <?= ($record['source_marketplace'] ?? '') === $m ? 'selected' : '' ?>><?= e($m) ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="col-md-8">
              <label class="form-label fw-semibold">Original Product URL</label>
              <div class="input-group">
                <input type="url" name="original_product_link" id="origProductUrlInput" class="form-control" value="<?= e($record['original_product_link'] ?? '') ?>" placeholder="https://detail.1688.com/...">
                <button type="button" class="btn btn-outline-primary" id="btnExtractUrl" onclick="extractMarketplaceUrl()">
                  <i class="bi bi-magic me-1"></i> Extract Info
                </button>
              </div>
              <div id="extractResultMsg" class="small mt-1 d-none"></div>
            </div>
            <div class="col-12">
              <label class="form-label fw-semibold">Supplier &amp; Sourcing Notes</label>
              <textarea name="supplier_notes" class="form-control" rows="2" placeholder="MOQ, supplier rating, lead time, packaging weight..."><?= e($record['supplier_notes'] ?? '') ?></textarea>
            </div>
          </div>
        </div>
      </div>

      <!-- Section C: Cost and Pricing Calculator -->
      <div class="card border-0 shadow-sm mb-4 border-primary">
        <div class="card-header bg-primary bg-opacity-10 py-3 fw-bold text-primary">
          <i class="bi bi-calculator me-1"></i> C. Pricing &amp; Landed Cost Calculator
        </div>
        <div class="card-body">
          <div class="row g-3 mb-3">
            <div class="col-md-3">
              <label class="form-label small fw-semibold">Original Price (RMB ¥)</label>
              <input type="number" step="0.01" min="0" name="original_price_rmb" id="calcRmb" class="form-control" value="<?= e((string)($record['original_price_rmb'] ?? '')) ?>" placeholder="0.00" oninput="recalcResearch(false)">
            </div>
            <div class="col-md-3">
              <label class="form-label small fw-semibold">Exchange Rate (1 RMB = BDT)</label>
              <input type="number" step="0.01" min="0.01" name="exchange_rate" id="calcRate" class="form-control" value="<?= e((string)($record['exchange_rate'] ?? '19.00')) ?>" oninput="recalcResearch(false)">
            </div>
            <div class="col-md-3">
              <label class="form-label small fw-semibold">Product Cost (BDT ৳)</label>
              <input type="text" id="calcProdBdt" class="form-control bg-light font-monospace" readonly value="<?= $curEcon['estimated_product_cost_bdt'] !== null ? number_format((float)$curEcon['estimated_product_cost_bdt'], 2, '.', '') : '' ?>">
            </div>
            <div class="col-md-3">
              <label class="form-label small fw-semibold">Target Markup (%)</label>
              <input type="number" step="0.1" min="0" name="target_markup_pct" id="calcMarkup" class="form-control" value="<?= e((string)($record['target_markup_pct'] ?? '50.00')) ?>" oninput="recalcResearch(true)">
            </div>
            <div class="col-md-4">
              <label class="form-label small fw-semibold">Est. Shipping Cost (BDT ৳)</label>
              <input type="number" step="0.01" min="0" name="estimated_shipping_cost" id="calcShip" class="form-control" value="<?= e((string)($record['estimated_shipping_cost'] ?? '0.00')) ?>" oninput="recalcResearch(false)">
            </div>
            <div class="col-md-4">
              <label class="form-label small fw-semibold">Other Expenses (BDT ৳)</label>
              <input type="number" step="0.01" min="0" name="estimated_other_costs" id="calcOther" class="form-control" value="<?= e((string)($record['estimated_other_costs'] ?? '0.00')) ?>" oninput="recalcResearch(false)">
            </div>
            <div class="col-md-4">
              <label class="form-label small fw-semibold">Proposed Selling Price (BDT ৳)</label>
              <input type="number" step="0.01" min="0" name="proposed_selling_price" id="calcSell" class="form-control fw-bold" value="<?= e((string)($record['proposed_selling_price'] ?? '')) ?>" placeholder="Auto from markup" oninput="recalcResearch(false, true)">
              <div class="form-text" style="font-size: 0.72rem;">Leave blank or edit to override target markup.</div>
            </div>
          </div>

          <div class="p-3 bg-light rounded border">
            <div class="row g-2 text-center small">
              <div class="col-6 col-md-3">
                <div class="text-muted">Est. Landed Cost</div>
                <div class="fs-6 fw-bold font-monospace" id="outLanded">—</div>
              </div>
              <div class="col-6 col-md-3">
                <div class="text-muted">Selling Price</div>
                <div class="fs-6 fw-bold font-monospace" id="outSell">—</div>
              </div>
              <div class="col-6 col-md-3">
                <div class="text-muted">Est. Gross Profit</div>
                <div class="fs-6 fw-bold font-monospace" id="outProfit">—</div>
              </div>
              <div class="col-6 col-md-3">
                <div class="text-muted">Est. Gross Margin</div>
                <div class="fs-6 fw-bold font-monospace" id="outMargin">—</div>
              </div>
            </div>
            <div class="text-muted text-center mt-2" style="font-size: 0.72rem;">
              Note: Estimated gross profit excludes ads, payment fees, and operational overhead.
            </div>
          </div>
        </div>
      </div>

      <!-- Section D: Evaluation -->
      <div class="card border-0 shadow-sm mb-4">
        <div class="card-header bg-white py-3 fw-bold">D. Product Evaluation</div>
        <div class="card-body">
          <div class="row g-3">
            <div class="col-md-6">
              <label class="form-label fw-semibold">Demand Assessment</label>
              <textarea name="demand_assessment" class="form-control" rows="2" placeholder="Search volume, competitor sales, seasonality..."><?= e($record['demand_assessment'] ?? '') ?></textarea>
            </div>
            <div class="col-md-6">
              <label class="form-label fw-semibold">Risk Assessment</label>
              <textarea name="risk_assessment" class="form-control" rows="2" placeholder="Fragility, battery/liquid customs risk, return risk..."><?= e($record['risk_assessment'] ?? '') ?></textarea>
            </div>
          </div>
        </div>
      </div>
    </div>

    <!-- Section E: Workflow Sidebar -->
    <div class="col-lg-4">
      <div class="card border-0 shadow-sm mb-4 sticky-top" style="top: 80px;">
        <div class="card-header bg-white py-3 fw-bold">E. Workflow &amp; Status</div>
        <div class="card-body">
          <div class="mb-3">
            <label class="form-label fw-semibold">Research Status</label>
            <select name="status" class="form-select">
              <?php foreach ($statuses as $k => $m): ?>
                <option value="<?= e($k) ?>" <?= ($record['status'] ?? 'research') === $k ? 'selected' : '' ?>><?= e($m['label']) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="mb-3">
            <label class="form-label fw-semibold">Priority</label>
            <select name="priority" class="form-select">
              <?php foreach ($priorities as $k => $m): ?>
                <option value="<?= e($k) ?>" <?= ($record['priority'] ?? 'medium') === $k ? 'selected' : '' ?>><?= e($m['label']) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="mb-3">
            <label class="form-label fw-semibold">Admin Notes</label>
            <textarea name="admin_notes" class="form-control" rows="3" placeholder="Internal decision notes..."><?= e($record['admin_notes'] ?? '') ?></textarea>
          </div>
          <div class="d-grid gap-2">
            <button type="submit" class="btn btn-primary">
              <i class="bi bi-save me-1"></i> <?= $id > 0 ? 'Save Changes' : 'Save Research Product' ?>
            </button>
            <?php if ($id === 0): ?>
              <button type="submit" name="save_draft" value="1" class="btn btn-outline-secondary">
                Save as Draft (Research)
              </button>
            <?php endif; ?>
          </div>
        </div>
      </div>
    </div>
  </div>
</form>

<script>
let manualSellOverride = <?= ($record['proposed_selling_price'] !== null && $record['proposed_selling_price'] !== '') ? 'true' : 'false' ?>;

function recalcResearch(forceMarkup, userTypedSell) {
  if (userTypedSell) {
    manualSellOverride = document.getElementById('calcSell').value.trim() !== '';
  }
  if (forceMarkup) {
    manualSellOverride = false;
  }

  const rmb = parseFloat(document.getElementById('calcRmb').value);
  const rate = parseFloat(document.getElementById('calcRate').value) || 19;
  const ship = parseFloat(document.getElementById('calcShip').value) || 0;
  const other = parseFloat(document.getElementById('calcOther').value) || 0;
  const markup = parseFloat(document.getElementById('calcMarkup').value) || 0;
  const sellInput = document.getElementById('calcSell');

  if (isNaN(rmb)) {
    document.getElementById('calcProdBdt').value = '';
    document.getElementById('outLanded').textContent = '—';
    document.getElementById('outSell').textContent = '—';
    document.getElementById('outProfit').textContent = '—';
    document.getElementById('outMargin').textContent = '—';
    return;
  }

  const prodBdt = rmb * rate;
  const landed = prodBdt + ship + other;
  const suggestedSell = landed * (1 + (markup / 100));

  document.getElementById('calcProdBdt').value = prodBdt.toFixed(2);
  if (!manualSellOverride) {
    sellInput.value = suggestedSell.toFixed(2);
  }

  const sell = parseFloat(sellInput.value);
  document.getElementById('outLanded').textContent = '৳' + landed.toFixed(2);
  if (!isNaN(sell)) {
    const profit = sell - landed;
    const margin = sell > 0 ? (profit / sell) * 100 : 0;
    document.getElementById('outSell').textContent = '৳' + sell.toFixed(2);
    const pEl = document.getElementById('outProfit');
    pEl.textContent = '৳' + profit.toFixed(2);
    pEl.className = 'fs-6 fw-bold font-monospace ' + (profit >= 0 ? 'text-success' : 'text-danger');
    document.getElementById('outMargin').textContent = margin.toFixed(1) + '%';
  }
}

document.addEventListener('DOMContentLoaded', function () {
  recalcResearch(false, false);
});

async function extractMarketplaceUrl() {
  const urlInput = document.getElementById('origProductUrlInput');
  const msgEl    = document.getElementById('extractResultMsg');
  const btn      = document.getElementById('btnExtractUrl');
  const url      = (urlInput ? urlInput.value.trim() : '');
  if (!url) {
    msgEl.className = 'small mt-1 text-danger';
    msgEl.textContent = 'Please paste a marketplace URL first.';
    return;
  }
  btn.disabled = true;
  btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Extracting...';
  msgEl.className = 'small mt-1 text-muted';
  msgEl.textContent = 'Checking permitted public metadata...';

  try {
    const fd = new FormData();
    fd.append('url', url);
    const csrfInput = document.querySelector('input[name="_csrf"]');
    if (csrfInput) fd.append('_csrf', csrfInput.value);

    const res  = await fetch('<?= e(admin_url('ajax/research_extract.php')) ?>', { method: 'POST', body: fd });
    const data = await res.json();
    if (data.marketplace) {
      const mktSel = document.querySelector('select[name="source_marketplace"]');
      if (mktSel) mktSel.value = data.marketplace;
    }
    const f = data.fields || {};
    const nameEl = document.querySelector('input[name="product_name"]');
    if (f.product_name && nameEl && !nameEl.value.trim()) nameEl.value = f.product_name;
    const brandEl = document.querySelector('input[name="brand"]');
    if (f.brand && brandEl && !brandEl.value.trim()) brandEl.value = f.brand;
    const notesEl = document.querySelector('textarea[name="product_notes"]');
    if (f.product_notes && notesEl && !notesEl.value.trim()) notesEl.value = f.product_notes;
    const demEl = document.querySelector('textarea[name="demand_assessment"]');
    if (f.demand_assessment && demEl && !demEl.value.trim()) demEl.value = f.demand_assessment;
    const riskEl = document.querySelector('textarea[name="risk_assessment"]');
    if (f.risk_assessment && riskEl && !riskEl.value.trim()) riskEl.value = f.risk_assessment;

    const warns = Array.isArray(data.warnings) && data.warnings.length ? (' ' + data.warnings.join(' ')) : '';
    msgEl.className = 'small mt-1 ' + (warns ? 'text-warning-emphasis' : 'text-success');
    msgEl.textContent = (data.message || 'Done.') + warns;
  } catch (e) {
    msgEl.className = 'small mt-1 text-danger';
    msgEl.textContent = 'Extraction request failed.';
  } finally {
    btn.disabled = false;
    btn.innerHTML = '<i class="bi bi-magic me-1"></i> Extract Info';
  }
}
</script>

<?php include __DIR__ . '/includes/footer.php'; ?>
