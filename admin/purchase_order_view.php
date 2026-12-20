<?php
require_once __DIR__ . '/includes/auth.php';
require_permission('sourcing.view', 'sourcing.manage');
require_once dirname(__DIR__) . '/includes/sourcing.php';

sourcing_ensure_tables();
$pdo       = db();
$adminId   = (int)(current_user()['id'] ?? 0);
$id        = (int)($_GET['id'] ?? 0);
$canManage = has_permission('sourcing.manage') || has_role('admin');
$statuses  = sourcing_po_statuses();

$st = $pdo->prepare("SELECT po.*, s.name AS supplier_name FROM purchase_orders po JOIN suppliers s ON s.id = po.supplier_id WHERE po.id = ? LIMIT 1");
$st->execute([$id]);
$po = $st->fetch(PDO::FETCH_ASSOC);
if (!$po) {
    flash('warning', 'Purchase order not found.');
    admin_redirect('purchase_orders.php');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_permission('sourcing.manage');
    require_csrf();
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'update_po') {
        $newStatus = isset($statuses[$_POST['status'] ?? '']) ? $_POST['status'] : $po['status'];
        $rate      = max(0.01, (float)($_POST['exchange_rate'] ?? $po['exchange_rate']));
        $domShp    = max(0, (float)($_POST['domestic_shipping_rmb'] ?? 0));
        $ref       = trim((string)($_POST['supplier_order_ref'] ?? ''));
        $notes     = trim((string)($_POST['notes'] ?? ''));
        $pdo->prepare("UPDATE purchase_orders SET status=?, exchange_rate=?, domestic_shipping_rmb=?, supplier_order_ref=?, notes=? WHERE id=?")
            ->execute([$newStatus, $rate, $domShp, $ref ?: null, $notes ?: null, $id]);
        sourcing_recalculate_po($id);
        log_activity('po.update', "Updated PO {$po['po_number']}");
        flash('success', 'Purchase order updated.');
        admin_redirect('purchase_order_view.php?id=' . $id);
    }

    if ($action === 'add_item') {
        $resId   = (int)($_POST['research_id'] ?? 0) ?: null;
        $prodId  = (int)($_POST['product_id'] ?? 0) ?: null;
        $name    = trim((string)($_POST['product_name'] ?? ''));
        $variant = trim((string)($_POST['variant_label'] ?? ''));
        $qty     = max(1, (int)($_POST['quantity'] ?? 1));
        $unitRmb = max(0, (float)($_POST['unit_price_rmb'] ?? 0));
        if ($name === '' && $resId) {
            $name = (string)$pdo->query("SELECT product_name FROM product_research WHERE id = " . (int)$resId)->fetchColumn();
        }
        if ($name === '' && $prodId) {
            $name = (string)$pdo->query("SELECT name FROM products WHERE id = " . (int)$prodId)->fetchColumn();
        }
        if ($name !== '') {
            $lineRmb = round($qty * $unitRmb, 2);
            $pdo->prepare(
                "INSERT INTO purchase_order_items (po_id, research_id, product_id, product_name, variant_label, quantity, unit_price_rmb, line_total_rmb)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)"
            )->execute([$id, $resId, $prodId, $name, $variant ?: null, $qty, $unitRmb, $lineRmb]);
            sourcing_recalculate_po($id);
            flash('success', 'Item added to PO.');
        }
        admin_redirect('purchase_order_view.php?id=' . $id);
    }

    if ($action === 'delete_item') {
        $itemId = (int)($_POST['item_id'] ?? 0);
        $pdo->prepare("DELETE FROM purchase_order_items WHERE id = ? AND po_id = ?")->execute([$itemId, $id]);
        sourcing_recalculate_po($id);
        flash('info', 'Item removed.');
        admin_redirect('purchase_order_view.php?id=' . $id);
    }

    if ($action === 'add_payment') {
        $amtRmb = max(0, (float)($_POST['amount_rmb'] ?? 0));
        $rate   = max(0.01, (float)($_POST['exchange_rate'] ?? $po['exchange_rate']));
        $amtBdt = round($amtRmb * $rate, 2);
        $method = trim((string)($_POST['payment_method'] ?? 'Alipay / Bank'));
        $ref    = trim((string)($_POST['reference'] ?? ''));
        $paidAt = trim((string)($_POST['paid_at'] ?? date('Y-m-d')));
        if ($amtRmb > 0) {
            $pdo->prepare(
                "INSERT INTO supplier_payments (po_id, amount_rmb, exchange_rate, amount_bdt, payment_method, reference, paid_at, recorded_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)"
            )->execute([$id, $amtRmb, $rate, $amtBdt, $method, $ref ?: null, $paidAt ?: date('Y-m-d'), $adminId ?: null]);
            sourcing_recalculate_po($id);
            log_activity('po.payment', "Recorded payment ¥{$amtRmb} on {$po['po_number']}");
            flash('success', 'Supplier payment recorded.');
        }
        admin_redirect('purchase_order_view.php?id=' . $id);
    }
}

$items = $pdo->prepare(
    "SELECT poi.*, pr.research_code, p.sku
     FROM purchase_order_items poi
     LEFT JOIN product_research pr ON pr.id = poi.research_id
     LEFT JOIN products p ON p.id = poi.product_id
     WHERE poi.po_id = ? ORDER BY poi.id ASC"
);
$items->execute([$id]);
$items = $items->fetchAll(PDO::FETCH_ASSOC) ?: [];

$payments = $pdo->prepare("SELECT * FROM supplier_payments WHERE po_id = ? ORDER BY paid_at DESC, id DESC");
$payments->execute([$id]);
$payments = $payments->fetchAll(PDO::FETCH_ASSOC) ?: [];

$researchList = $pdo->query("SELECT id, research_code, product_name FROM product_research WHERE status <> 'rejected' ORDER BY id DESC LIMIT 100")->fetchAll(PDO::FETCH_ASSOC) ?: [];
$productList  = $pdo->query("SELECT id, name, sku FROM products WHERE deleted_at IS NULL ORDER BY id DESC LIMIT 100")->fetchAll(PDO::FETCH_ASSOC) ?: [];

$pageTitle = 'PO ' . $po['po_number'];
$showPageTitle = false; // page renders its own heading block
include __DIR__ . '/includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-2">
  <div>
    <a href="<?= e(admin_url('purchase_orders.php')) ?>" class="btn btn-outline-secondary btn-sm mb-2">
      <i class="bi bi-arrow-left me-1"></i> All Purchase Orders
    </a>
    <h4 class="fw-bold mb-0 font-monospace"><?= e($po['po_number']) ?> <span class="fs-6 fw-normal text-muted">— <?= e($po['supplier_name']) ?></span></h4>
  </div>
  <div class="text-end">
    <div class="fs-5 fw-bold">¥<?= number_format((float)$po['total_rmb'], 2) ?> <span class="text-muted fs-6">(৳<?= number_format((float)$po['total_bdt'], 0) ?>)</span></div>
    <span class="badge <?= $po['payment_status'] === 'paid' ? 'bg-success' : ($po['payment_status'] === 'partial' ? 'bg-warning text-dark' : 'bg-secondary') ?>">Payment: <?= e(ucfirst($po['payment_status'])) ?></span>
  </div>
</div>

<div class="row g-4">
  <div class="col-lg-8">
    <!-- Line Items -->
    <div class="card border-0 shadow-sm mb-4">
      <div class="card-header bg-white py-3 fw-bold">Order Items</div>
      <div class="table-responsive">
        <table class="table table-sm align-middle mb-0 small">
          <thead class="table-light">
            <tr>
              <th>Product</th>
              <th>Linkage</th>
              <th class="text-center">Qty</th>
              <th class="text-end">Unit RMB</th>
              <th class="text-end">Line RMB</th>
              <th class="text-end"></th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($items as $it): ?>
              <tr>
                <td>
                  <div class="fw-semibold"><?= e($it['product_name']) ?></div>
                  <?php if ($it['variant_label']): ?><div class="text-muted"><?= e($it['variant_label']) ?></div><?php endif; ?>
                </td>
                <td class="text-muted">
                  <?php if ($it['research_code']): ?><span class="badge bg-info-subtle text-dark"><?= e($it['research_code']) ?></span><?php endif; ?>
                  <?php if ($it['sku']): ?><span class="badge bg-success-subtle text-dark"><?= e($it['sku']) ?></span><?php endif; ?>
                </td>
                <td class="text-center"><?= (int)$it['quantity'] ?></td>
                <td class="text-end">¥<?= number_format((float)$it['unit_price_rmb'], 2) ?></td>
                <td class="text-end fw-semibold">¥<?= number_format((float)$it['line_total_rmb'], 2) ?></td>
                <td class="text-end">
                  <?php if ($canManage): ?>
                    <form method="post" class="d-inline" onsubmit="return confirm('Remove item?');">
                      <?= csrf_field() ?>
                      <input type="hidden" name="action" value="delete_item">
                      <input type="hidden" name="item_id" value="<?= (int)$it['id'] ?>">
                      <button type="submit" class="btn btn-sm btn-outline-danger py-0 px-2"><i class="bi bi-x"></i></button>
                    </form>
                  <?php endif; ?>
                </td>
              </tr>
            <?php endforeach; ?>
            <?php if (empty($items)): ?>
              <tr><td colspan="6" class="text-center text-muted py-3">No items added yet.</td></tr>
            <?php endif; ?>
          </tbody>
        </table>
      </div>
      <?php if ($canManage): ?>
        <div class="card-footer bg-light">
          <form method="post" class="row g-2 align-items-end">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="add_item">
            <div class="col-md-4">
              <label class="form-label small fw-semibold mb-1">Research Record (Optional)</label>
              <select name="research_id" class="form-select form-select-sm">
                <option value="0">— None —</option>
                <?php foreach ($researchList as $r): ?>
                  <option value="<?= (int)$r['id'] ?>"><?= e($r['research_code'] . ' · ' . $r['product_name']) ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="col-md-4">
              <label class="form-label small fw-semibold mb-1">Storefront Product (Optional)</label>
              <select name="product_id" class="form-select form-select-sm">
                <option value="0">— None —</option>
                <?php foreach ($productList as $p): ?>
                  <option value="<?= (int)$p['id'] ?>"><?= e(($p['sku'] ? $p['sku'] . ' · ' : '') . $p['name']) ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="col-md-4">
              <label class="form-label small fw-semibold mb-1">Item Name</label>
              <input type="text" name="product_name" class="form-control form-control-sm" placeholder="Auto-filled if linked">
            </div>
            <div class="col-md-4">
              <label class="form-label small fw-semibold mb-1">Variant</label>
              <input type="text" name="variant_label" class="form-control form-control-sm" placeholder="Color / Size">
            </div>
            <div class="col-md-2">
              <label class="form-label small fw-semibold mb-1">Qty</label>
              <input type="number" name="quantity" min="1" value="10" class="form-control form-control-sm" required>
            </div>
            <div class="col-md-3">
              <label class="form-label small fw-semibold mb-1">Unit Price (RMB)</label>
              <input type="number" step="0.01" min="0" name="unit_price_rmb" value="0.00" class="form-control form-control-sm" required>
            </div>
            <div class="col-md-3">
              <button type="submit" class="btn btn-sm btn-primary w-100"><i class="bi bi-plus-lg"></i> Add Item</button>
            </div>
          </form>
        </div>
      <?php endif; ?>
    </div>

    <!-- Supplier Payments -->
    <div class="card border-0 shadow-sm">
      <div class="card-header bg-white py-3 fw-bold">Supplier Payments</div>
      <div class="table-responsive">
        <table class="table table-sm align-middle mb-0 small">
          <thead class="table-light">
            <tr><th>Date</th><th>Method</th><th>Ref</th><th class="text-end">RMB</th><th class="text-end">BDT</th></tr>
          </thead>
          <tbody>
            <?php foreach ($payments as $pay): ?>
              <tr>
                <td><?= e($pay['paid_at']) ?></td>
                <td><?= e($pay['payment_method']) ?></td>
                <td class="text-muted"><?= e($pay['reference'] ?: '—') ?></td>
                <td class="text-end">¥<?= number_format((float)$pay['amount_rmb'], 2) ?></td>
                <td class="text-end fw-semibold">৳<?= number_format((float)$pay['amount_bdt'], 0) ?></td>
              </tr>
            <?php endforeach; ?>
            <?php if (empty($payments)): ?>
              <tr><td colspan="5" class="text-center text-muted py-3">No payments recorded yet.</td></tr>
            <?php endif; ?>
          </tbody>
        </table>
      </div>
      <?php if ($canManage): ?>
        <div class="card-footer bg-light">
          <form method="post" class="row g-2 align-items-end">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="add_payment">
            <div class="col-md-2">
              <label class="form-label small fw-semibold mb-1">Amount RMB</label>
              <input type="number" step="0.01" min="0.01" name="amount_rmb" class="form-control form-control-sm" required>
            </div>
            <div class="col-md-2">
              <label class="form-label small fw-semibold mb-1">Rate</label>
              <input type="number" step="0.01" min="0.01" name="exchange_rate" class="form-control form-control-sm" value="<?= e((string)$po['exchange_rate']) ?>" required>
            </div>
            <div class="col-md-3">
              <label class="form-label small fw-semibold mb-1">Method</label>
              <input type="text" name="payment_method" class="form-control form-control-sm" value="Alipay / Agent">
            </div>
            <div class="col-md-3">
              <label class="form-label small fw-semibold mb-1">Reference</label>
              <input type="text" name="reference" class="form-control form-control-sm" placeholder="Txn ID">
            </div>
            <div class="col-md-2">
              <button type="submit" class="btn btn-sm btn-success w-100">Record Pay</button>
            </div>
          </form>
        </div>
      <?php endif; ?>
    </div>
  </div>

  <div class="col-lg-4">
    <div class="card border-0 shadow-sm">
      <div class="card-header bg-white py-3 fw-bold">PO Settings &amp; Status</div>
      <div class="card-body">
        <form method="post">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="update_po">
          <div class="mb-2">
            <label class="form-label small fw-semibold">Status</label>
            <select name="status" class="form-select form-select-sm" <?= $canManage ? '' : 'disabled' ?>>
              <?php foreach ($statuses as $k => $m): ?>
                <option value="<?= e($k) ?>" <?= $po['status'] === $k ? 'selected' : '' ?>><?= e($m['label']) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="mb-2">
            <label class="form-label small fw-semibold">Exchange Rate (1 RMB = BDT)</label>
            <input type="number" step="0.01" name="exchange_rate" class="form-control form-control-sm" value="<?= e((string)$po['exchange_rate']) ?>" <?= $canManage ? '' : 'disabled' ?>>
          </div>
          <div class="mb-2">
            <label class="form-label small fw-semibold">China Domestic Shipping (RMB)</label>
            <input type="number" step="0.01" name="domestic_shipping_rmb" class="form-control form-control-sm" value="<?= e((string)$po['domestic_shipping_rmb']) ?>" <?= $canManage ? '' : 'disabled' ?>>
          </div>
          <div class="mb-2">
            <label class="form-label small fw-semibold">Supplier Order Ref</label>
            <input type="text" name="supplier_order_ref" class="form-control form-control-sm" value="<?= e($po['supplier_order_ref'] ?? '') ?>" <?= $canManage ? '' : 'disabled' ?>>
          </div>
          <div class="mb-3">
            <label class="form-label small fw-semibold">Notes</label>
            <textarea name="notes" class="form-control form-control-sm" rows="2" <?= $canManage ? '' : 'disabled' ?>><?= e($po['notes'] ?? '') ?></textarea>
          </div>
          <?php if ($canManage): ?>
            <button type="submit" class="btn btn-primary btn-sm w-100">Save PO Changes</button>
          <?php endif; ?>
        </form>
      </div>
    </div>
  </div>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
