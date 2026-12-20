<?php
require_once __DIR__ . '/includes/auth.php';
require_permission('shipments.view', 'shipments.manage');
require_once dirname(__DIR__) . '/includes/shipments.php';

shipments_ensure_tables();
$pdo       = db();
$adminId   = (int)(current_user()['id'] ?? 0);
$id        = (int)($_GET['id'] ?? 0);
$canManage = has_permission('shipments.manage') || has_role('admin');
$statuses  = shipments_statuses();

$st = $pdo->prepare("SELECT * FROM shipments WHERE id = ? LIMIT 1");
$st->execute([$id]);
$shp = $st->fetch(PDO::FETCH_ASSOC);
if (!$shp) {
    flash('warning', 'Shipment not found.');
    admin_redirect('shipments.php');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_permission('shipments.manage');
    require_csrf();
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'update_shipment') {
        $newStatus = isset($statuses[$_POST['status'] ?? '']) ? $_POST['status'] : $shp['status'];
        $alloc     = in_array($_POST['allocation_method'] ?? '', ['weight', 'volume', 'quantity', 'manual'], true) ? $_POST['allocation_method'] : $shp['allocation_method'];
        $pdo->prepare(
            "UPDATE shipments SET status=?, freight_forwarder=?, tracking_ref=?, dispatch_date=?, eta_date=?, actual_arrival_date=?, total_weight_kg=?, total_volume_cbm=?, allocation_method=?, notes=? WHERE id=?"
        )->execute([
            $newStatus,
            trim((string)($_POST['freight_forwarder'] ?? '')) ?: null,
            trim((string)($_POST['tracking_ref'] ?? '')) ?: null,
            trim((string)($_POST['dispatch_date'] ?? '')) ?: null,
            trim((string)($_POST['eta_date'] ?? '')) ?: null,
            trim((string)($_POST['actual_arrival_date'] ?? '')) ?: null,
            (float)($_POST['total_weight_kg'] ?? 0),
            (float)($_POST['total_volume_cbm'] ?? 0),
            $alloc,
            trim((string)($_POST['notes'] ?? '')) ?: null,
            $id,
        ]);
        shipments_allocate_expenses($id);
        flash('success', 'Shipment updated & expenses re-allocated.');
        admin_redirect('shipment_view.php?id=' . $id);
    }

    if ($action === 'add_item') {
        $poItemId = (int)($_POST['po_item_id'] ?? 0) ?: null;
        $prodId   = (int)($_POST['product_id'] ?? 0) ?: null;
        $label    = trim((string)($_POST['item_label'] ?? ''));
        $qtyDisp  = max(1, (int)($_POST['qty_dispatched'] ?? 1));
        $weight   = max(0, (float)($_POST['weight_kg'] ?? 0));
        $vol      = max(0, (float)($_POST['volume_cbm'] ?? 0));
        $buyBdt   = max(0, (float)($_POST['unit_buy_bdt'] ?? 0));
        $resId    = null;

        if ($poItemId) {
            $stPoi = $pdo->prepare(
                "SELECT poi.*, po.exchange_rate FROM purchase_order_items poi JOIN purchase_orders po ON po.id = poi.po_id WHERE poi.id = ? LIMIT 1"
            );
            $stPoi->execute([$poItemId]);
            if ($poi = $stPoi->fetch(PDO::FETCH_ASSOC)) {
                if ($label === '') $label = $poi['product_name'];
                $resId  = $poi['research_id'] ?: null;
                $prodId = $prodId ?: ($poi['product_id'] ?: null);
                if ($buyBdt <= 0) $buyBdt = round((float)$poi['unit_price_rmb'] * (float)$poi['exchange_rate'], 2);
            }
        }
        if ($label === '' && $prodId) {
            $label = (string)$pdo->query("SELECT name FROM products WHERE id = " . (int)$prodId)->fetchColumn();
        }
        if ($label !== '') {
            $pdo->prepare(
                "INSERT INTO shipment_items (shipment_id, po_item_id, research_id, product_id, item_label, qty_dispatched, weight_kg, volume_cbm, unit_buy_bdt)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)"
            )->execute([$id, $poItemId, $resId, $prodId, $label, $qtyDisp, $weight, $vol, $buyBdt]);
            shipments_allocate_expenses($id);
            flash('success', 'Shipment item added.');
        }
        admin_redirect('shipment_view.php?id=' . $id);
    }

    if ($action === 'add_expense') {
        $type = in_array($_POST['expense_type'] ?? '', ['freight', 'customs', 'handling', 'other'], true) ? $_POST['expense_type'] : 'freight';
        $desc = trim((string)($_POST['description'] ?? ''));
        $amt  = max(0, (float)($_POST['amount_bdt'] ?? 0));
        if ($desc !== '' && $amt > 0) {
            $pdo->prepare("INSERT INTO shipment_expenses (shipment_id, expense_type, description, amount_bdt, created_by) VALUES (?, ?, ?, ?, ?)")
                ->execute([$id, $type, $desc, $amt, $adminId ?: null]);
            shipments_allocate_expenses($id);
            flash('success', 'Shipment expense added & allocated.');
        }
        admin_redirect('shipment_view.php?id=' . $id);
    }

    if ($action === 'save_receiving') {
        $recArr  = $_POST['qty_received'] ?? [];
        $dmgArr  = $_POST['qty_damaged'] ?? [];
        $misArr  = $_POST['qty_missing'] ?? [];
        $allocArr = $_POST['allocated_shipping_bdt'] ?? [];
        foreach ($recArr as $itemId => $recVal) {
            $itemId = (int)$itemId;
            $rec = max(0, (int)$recVal);
            $dmg = max(0, (int)($dmgArr[$itemId] ?? 0));
            $mis = max(0, (int)($misArr[$itemId] ?? 0));
            if (isset($allocArr[$itemId]) && $shp['allocation_method'] === 'manual') {
                $pdo->prepare("UPDATE shipment_items SET qty_received=?, qty_damaged=?, qty_missing=?, allocated_shipping_bdt=? WHERE id=? AND shipment_id=?")
                    ->execute([$rec, $dmg, $mis, max(0, (float)$allocArr[$itemId]), $itemId, $id]);
            } else {
                $pdo->prepare("UPDATE shipment_items SET qty_received=?, qty_damaged=?, qty_missing=? WHERE id=? AND shipment_id=?")
                    ->execute([$rec, $dmg, $mis, $itemId, $id]);
            }
        }
        shipments_allocate_expenses($id);
        flash('success', 'Bangladesh receiving quantities saved.');
        admin_redirect('shipment_view.php?id=' . $id);
    }

    if ($action === 'apply_inventory') {
        $res = shipments_apply_receiving_to_inventory($id, $adminId);
        flash($res['ok'] ? 'success' : 'danger', $res['message']);
        admin_redirect('shipment_view.php?id=' . $id);
    }
}

$items = $pdo->prepare(
    "SELECT si.*, p.name AS product_name, p.sku, pr.research_code
     FROM shipment_items si
     LEFT JOIN products p ON p.id = si.product_id
     LEFT JOIN product_research pr ON pr.id = si.research_id
     WHERE si.shipment_id = ? ORDER BY si.id ASC"
);
$items->execute([$id]);
$items = $items->fetchAll(PDO::FETCH_ASSOC) ?: [];

$expenses = $pdo->prepare("SELECT * FROM shipment_expenses WHERE shipment_id = ? ORDER BY id DESC");
$expenses->execute([$id]);
$expenses = $expenses->fetchAll(PDO::FETCH_ASSOC) ?: [];
$totalExpense = array_sum(array_map(fn($e) => (float)$e['amount_bdt'], $expenses));

$poItemsList = [];
try {
    $poItemsList = $pdo->query(
        "SELECT poi.id, po.po_number, poi.product_name, poi.quantity
         FROM purchase_order_items poi
         JOIN purchase_orders po ON po.id = poi.po_id
         WHERE po.status <> 'cancelled'
         ORDER BY poi.id DESC LIMIT 100"
    )->fetchAll(PDO::FETCH_ASSOC) ?: [];
} catch (Throwable $e) {}
$productList = $pdo->query("SELECT id, name, sku FROM products WHERE deleted_at IS NULL ORDER BY id DESC LIMIT 100")->fetchAll(PDO::FETCH_ASSOC) ?: [];

$pageTitle = 'Shipment ' . $shp['shipment_code'];
$showPageTitle = false; // page renders its own heading block
include __DIR__ . '/includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-2">
  <div>
    <a href="<?= e(admin_url('shipments.php')) ?>" class="btn btn-outline-secondary btn-sm mb-2">
      <i class="bi bi-arrow-left me-1"></i> All Shipments
    </a>
    <h4 class="fw-bold mb-0 font-monospace"><?= e($shp['shipment_code']) ?></h4>
    <div class="text-muted small"><?= e($shp['origin_warehouse']) ?> &rarr; <?= e($shp['destination_warehouse']) ?> · Allocation: <strong><?= e(ucfirst($shp['allocation_method'])) ?></strong></div>
  </div>
  <?php if ($canManage): ?>
    <form method="post" onsubmit="return confirm('Approve receiving and add received quantities for linked storefront products to inventory?');">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="apply_inventory">
      <button type="submit" class="btn btn-success btn-sm">
        <i class="bi bi-box-arrow-in-down me-1"></i> Approve &amp; Update Storefront Inventory
      </button>
    </form>
  <?php endif; ?>
</div>

<div class="row g-4">
  <div class="col-lg-8">
    <!-- Shipment Items & BD Receiving -->
    <div class="card border-0 shadow-sm mb-4">
      <div class="card-header bg-white py-3 fw-bold">Consolidated Items &amp; Bangladesh Receiving</div>
      <form method="post">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="save_receiving">
        <div class="table-responsive">
          <table class="table table-sm align-middle mb-0 small">
            <thead class="table-light">
              <tr>
                <th>Item / Product</th>
                <th class="text-center">Disp.</th>
                <th class="text-center" style="width:70px;">Recv.</th>
                <th class="text-center" style="width:65px;">Dmg.</th>
                <th class="text-center" style="width:65px;">Miss.</th>
                <th class="text-end">Alloc. Ship</th>
                <th class="text-end">Landed/Unit</th>
                <th class="text-center">Stock</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($items as $it): ?>
                <tr>
                  <td>
                    <div class="fw-semibold"><?= e($it['item_label']) ?></div>
                    <div class="text-muted" style="font-size:0.72rem;">
                      <?= $it['sku'] ? 'SKU: ' . e($it['sku']) : 'Unlinked' ?>
                      <?= $it['research_code'] ? ' · ' . e($it['research_code']) : '' ?>
                    </div>
                  </td>
                  <td class="text-center"><?= (int)$it['qty_dispatched'] ?></td>
                  <td><input type="number" min="0" name="qty_received[<?= (int)$it['id'] ?>]" class="form-control form-control-sm text-center" value="<?= (int)$it['qty_received'] ?>" <?= $canManage ? '' : 'disabled' ?>></td>
                  <td><input type="number" min="0" name="qty_damaged[<?= (int)$it['id'] ?>]" class="form-control form-control-sm text-center" value="<?= (int)$it['qty_damaged'] ?>" <?= $canManage ? '' : 'disabled' ?>></td>
                  <td><input type="number" min="0" name="qty_missing[<?= (int)$it['id'] ?>]" class="form-control form-control-sm text-center" value="<?= (int)$it['qty_missing'] ?>" <?= $canManage ? '' : 'disabled' ?>></td>
                  <td class="text-end">
                    <?php if ($shp['allocation_method'] === 'manual' && $canManage): ?>
                      <input type="number" step="0.01" min="0" name="allocated_shipping_bdt[<?= (int)$it['id'] ?>]" class="form-control form-control-sm text-end" style="width:90px;" value="<?= e((string)$it['allocated_shipping_bdt']) ?>">
                    <?php else: ?>
                      ৳<?= number_format((float)$it['allocated_shipping_bdt'], 0) ?>
                    <?php endif; ?>
                  </td>
                  <td class="text-end fw-semibold">৳<?= number_format((float)$it['actual_landed_unit_bdt'], 2) ?></td>
                  <td class="text-center">
                    <?php if ((int)$it['inventory_applied'] === 1): ?>
                      <span class="badge bg-success">Applied</span>
                    <?php else: ?>
                      <span class="badge bg-secondary">Pending</span>
                    <?php endif; ?>
                  </td>
                </tr>
              <?php endforeach; ?>
              <?php if (empty($items)): ?>
                <tr><td colspan="8" class="text-center text-muted py-3">No items in this shipment yet.</td></tr>
              <?php endif; ?>
            </tbody>
          </table>
        </div>
        <?php if ($canManage && !empty($items)): ?>
          <div class="card-body py-2 bg-white border-top text-end">
            <button type="submit" class="btn btn-sm btn-outline-primary">Save Receiving Quantities</button>
          </div>
        <?php endif; ?>
      </form>

      <?php if ($canManage): ?>
        <div class="card-footer bg-light">
          <form method="post" class="row g-2 align-items-end">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="add_item">
            <div class="col-md-4">
              <label class="form-label small fw-semibold mb-1">From PO Item (Optional)</label>
              <select name="po_item_id" class="form-select form-select-sm">
                <option value="0">— Manual / Direct —</option>
                <?php foreach ($poItemsList as $pi): ?>
                  <option value="<?= (int)$pi['id'] ?>"><?= e($pi['po_number'] . ' · ' . $pi['product_name'] . ' (' . $pi['quantity'] . ')') ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="col-md-4">
              <label class="form-label small fw-semibold mb-1">Storefront Product (for Stock)</label>
              <select name="product_id" class="form-select form-select-sm">
                <option value="0">— None —</option>
                <?php foreach ($productList as $p): ?>
                  <option value="<?= (int)$p['id'] ?>"><?= e(($p['sku'] ? $p['sku'] . ' · ' : '') . $p['name']) ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="col-md-4">
              <label class="form-label small fw-semibold mb-1">Item Label</label>
              <input type="text" name="item_label" class="form-control form-control-sm" placeholder="Auto-filled if PO/Product selected">
            </div>
            <div class="col-md-2">
              <label class="form-label small fw-semibold mb-1">Qty Disp.</label>
              <input type="number" name="qty_dispatched" min="1" value="10" class="form-control form-control-sm" required>
            </div>
            <div class="col-md-2">
              <label class="form-label small fw-semibold mb-1">Weight (kg)</label>
              <input type="number" step="0.01" min="0" name="weight_kg" value="0" class="form-control form-control-sm">
            </div>
            <div class="col-md-2">
              <label class="form-label small fw-semibold mb-1">Vol (CBM)</label>
              <input type="number" step="0.0001" min="0" name="volume_cbm" value="0" class="form-control form-control-sm">
            </div>
            <div class="col-md-3">
              <label class="form-label small fw-semibold mb-1">Unit Buy (BDT)</label>
              <input type="number" step="0.01" min="0" name="unit_buy_bdt" value="0" class="form-control form-control-sm">
            </div>
            <div class="col-md-3">
              <button type="submit" class="btn btn-sm btn-primary w-100"><i class="bi bi-plus-lg"></i> Add Item</button>
            </div>
          </form>
        </div>
      <?php endif; ?>
    </div>

    <!-- Shipment Expenses -->
    <div class="card border-0 shadow-sm">
      <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center">
        <span class="fw-bold">Shipment Expenses (Freight, Customs, Handling)</span>
        <span class="fw-bold text-primary">Total: ৳<?= number_format($totalExpense, 0) ?></span>
      </div>
      <div class="table-responsive">
        <table class="table table-sm align-middle mb-0 small">
          <thead class="table-light"><tr><th>Type</th><th>Description</th><th class="text-end">Amount (BDT)</th></tr></thead>
          <tbody>
            <?php foreach ($expenses as $ex): ?>
              <tr>
                <td><span class="badge text-bg-light border"><?= e(ucfirst($ex['expense_type'])) ?></span></td>
                <td><?= e($ex['description']) ?></td>
                <td class="text-end fw-semibold">৳<?= number_format((float)$ex['amount_bdt'], 0) ?></td>
              </tr>
            <?php endforeach; ?>
            <?php if (empty($expenses)): ?>
              <tr><td colspan="3" class="text-center text-muted py-3">No shipment expenses recorded yet.</td></tr>
            <?php endif; ?>
          </tbody>
        </table>
      </div>
      <?php if ($canManage): ?>
        <div class="card-footer bg-light">
          <form method="post" class="row g-2 align-items-end">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="add_expense">
            <div class="col-md-3">
              <label class="form-label small fw-semibold mb-1">Type</label>
              <select name="expense_type" class="form-select form-select-sm">
                <option value="freight">International Freight</option>
                <option value="customs">Customs &amp; Duty</option>
                <option value="handling">Handling / Clearing</option>
                <option value="other">Other</option>
              </select>
            </div>
            <div class="col-md-5">
              <label class="form-label small fw-semibold mb-1">Description</label>
              <input type="text" name="description" class="form-control form-control-sm" required placeholder="e.g. Air cargo 18kg @ ৳750/kg">
            </div>
            <div class="col-md-2">
              <label class="form-label small fw-semibold mb-1">Amount (BDT)</label>
              <input type="number" step="0.01" min="0.01" name="amount_bdt" class="form-control form-control-sm" required>
            </div>
            <div class="col-md-2">
              <button type="submit" class="btn btn-sm btn-primary w-100">Add &amp; Allocate</button>
            </div>
          </form>
        </div>
      <?php endif; ?>
    </div>
  </div>

  <!-- Right Column: Batch Metadata -->
  <div class="col-lg-4">
    <div class="card border-0 shadow-sm">
      <div class="card-header bg-white py-3 fw-bold">Batch Status &amp; Logistics</div>
      <div class="card-body">
        <form method="post">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="update_shipment">
          <div class="mb-2">
            <label class="form-label small fw-semibold">Status</label>
            <select name="status" class="form-select form-select-sm" <?= $canManage ? '' : 'disabled' ?>>
              <?php foreach ($statuses as $k => $m): ?>
                <option value="<?= e($k) ?>" <?= $shp['status'] === $k ? 'selected' : '' ?>><?= e($m['label']) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="mb-2">
            <label class="form-label small fw-semibold">Expense Allocation Method</label>
            <select name="allocation_method" class="form-select form-select-sm" <?= $canManage ? '' : 'disabled' ?>>
              <option value="quantity" <?= $shp['allocation_method'] === 'quantity' ? 'selected' : '' ?>>Quantity-based</option>
              <option value="weight" <?= $shp['allocation_method'] === 'weight' ? 'selected' : '' ?>>Weight-based (kg)</option>
              <option value="volume" <?= $shp['allocation_method'] === 'volume' ? 'selected' : '' ?>>Volume-based (CBM)</option>
              <option value="manual" <?= $shp['allocation_method'] === 'manual' ? 'selected' : '' ?>>Manual</option>
            </select>
          </div>
          <div class="mb-2">
            <label class="form-label small fw-semibold">Freight Forwarder</label>
            <input type="text" name="freight_forwarder" class="form-control form-control-sm" value="<?= e($shp['freight_forwarder'] ?? '') ?>">
          </div>
          <div class="mb-2">
            <label class="form-label small fw-semibold">Tracking Ref</label>
            <input type="text" name="tracking_ref" class="form-control form-control-sm" value="<?= e($shp['tracking_ref'] ?? '') ?>">
          </div>
          <div class="row g-2 mb-2">
            <div class="col-6">
              <label class="form-label small fw-semibold">Weight (kg)</label>
              <input type="number" step="0.001" name="total_weight_kg" class="form-control form-control-sm" value="<?= e((string)$shp['total_weight_kg']) ?>">
            </div>
            <div class="col-6">
              <label class="form-label small fw-semibold">Volume (CBM)</label>
              <input type="number" step="0.0001" name="total_volume_cbm" class="form-control form-control-sm" value="<?= e((string)$shp['total_volume_cbm']) ?>">
            </div>
          </div>
          <div class="row g-2 mb-2">
            <div class="col-4">
              <label class="form-label small fw-semibold">Dispatch</label>
              <input type="date" name="dispatch_date" class="form-control form-control-sm" value="<?= e($shp['dispatch_date'] ?? '') ?>">
            </div>
            <div class="col-4">
              <label class="form-label small fw-semibold">ETA</label>
              <input type="date" name="eta_date" class="form-control form-control-sm" value="<?= e($shp['eta_date'] ?? '') ?>">
            </div>
            <div class="col-4">
              <label class="form-label small fw-semibold">Arrived</label>
              <input type="date" name="actual_arrival_date" class="form-control form-control-sm" value="<?= e($shp['actual_arrival_date'] ?? '') ?>">
            </div>
          </div>
          <div class="mb-3">
            <label class="form-label small fw-semibold">Notes</label>
            <textarea name="notes" class="form-control form-control-sm" rows="2"><?= e($shp['notes'] ?? '') ?></textarea>
          </div>
          <?php if ($canManage): ?>
            <button type="submit" class="btn btn-primary btn-sm w-100">Save &amp; Recalculate</button>
          <?php endif; ?>
        </form>
      </div>
    </div>
  </div>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
