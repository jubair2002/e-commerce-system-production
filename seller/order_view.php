<?php
/**
 * Seller Portal Order View & Packing Slip (own vendor_order only, ZERO customer PII).
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';

use App\Seller\ActivityLogger;

$sellerUser = vendor_require_login();
$scope = vendor_scoped();
$vid = $scope->forVendor();
$pdo = db();

$voId = (int)($_GET['id'] ?? $_POST['vendor_order_id'] ?? 0);
$vo = $scope->ownOrder($voId);
if ($vo === null) {
    http_response_code(404);
    flash('danger', t('common.not_found'));
    redirect(vendor_url('orders.php'));
}

// Handle pack / accept / handover transitions (immutable timestamps)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $action = (string)($_POST['action'] ?? '');
    $cur = (string)$vo['fulfillment_status'];

    if ($action === 'accept' && $cur === 'pending') {
        $pdo->prepare("UPDATE vendor_orders SET fulfillment_status = 'accepted', accepted_at = COALESCE(accepted_at, NOW()) WHERE id = :id AND vendor_id = :vid")
            ->execute([':id' => $voId, ':vid' => $vid]);
        ActivityLogger::log($pdo, $vid, (int)$sellerUser['id'], 'order.accept', "Accepted vendor_order #{$voId}");
        flash('success', t('orders.status_updated'));
    } elseif ($action === 'pack' && in_array($cur, ['pending', 'accepted'], true)) {
        $pdo->prepare("UPDATE vendor_orders SET fulfillment_status = 'packed', accepted_at = COALESCE(accepted_at, NOW()), packed_at = COALESCE(packed_at, NOW()) WHERE id = :id AND vendor_id = :vid")
            ->execute([':id' => $voId, ':vid' => $vid]);
        ActivityLogger::log($pdo, $vid, (int)$sellerUser['id'], 'order.pack', "Packed vendor_order #{$voId}");
        flash('success', t('orders.status_updated'));
    } elseif ($action === 'handover' && $cur === 'packed') {
        $pdo->prepare("UPDATE vendor_orders SET fulfillment_status = 'handed_over', handed_over_at = COALESCE(handed_over_at, NOW()) WHERE id = :id AND vendor_id = :vid")
            ->execute([':id' => $voId, ':vid' => $vid]);
        ActivityLogger::log($pdo, $vid, (int)$sellerUser['id'], 'order.handover', "Handed over vendor_order #{$voId}");
        flash('success', t('orders.status_updated'));
    }
    redirect(vendor_url('order_view.php?id=' . $voId));
}

// Strict column projection: only order_number & created_at (ZERO customer PII)
$ordStmt = $pdo->prepare('SELECT order_number, created_at FROM orders WHERE id = :oid LIMIT 1');
$ordStmt->execute([':oid' => (int)$vo['order_id']]);
$parentOrder = $ordStmt->fetch(PDO::FETCH_ASSOC) ?: ['order_number' => '#' . $vo['order_id'], 'created_at' => $vo['created_at']];

$itemsStmt = $pdo->prepare(
    'SELECT oi.product_name, oi.product_sku, oi.variant_sku, oi.variant_label, oi.quantity,
            voi.gross_amount, voi.commission_pct, voi.commission_amount, voi.net_amount
     FROM vendor_order_items voi
     INNER JOIN order_items oi ON oi.id = voi.order_item_id
     WHERE voi.vendor_order_id = :void
     ORDER BY voi.id ASC'
);
$itemsStmt->execute([':void' => $voId]);
$items = $itemsStmt->fetchAll(PDO::FETCH_ASSOC);

if (!empty($_GET['print'])) {
    ?><!doctype html>
    <html lang="en">
    <head>
    <meta charset="utf-8">
    <title>Packing Slip · <?= e($parentOrder['order_number']) ?> · VO-<?= $voId ?></title>
    <link rel="stylesheet" href="<?= e(url('assets/vendor/bootstrap/bootstrap.min.css')) ?>">
    </head>
    <body class="p-4">
      <div class="d-flex justify-content-between align-items-start border-bottom pb-3 mb-3">
        <div>
          <h1 class="h4 mb-1">Packing Slip</h1>
          <div>Order: <strong><?= e($parentOrder['order_number']) ?></strong></div>
          <div>Vendor Sub-Order: <strong>VO-<?= $voId ?></strong></div>
          <div class="small text-muted">Seller: <?= e($sellerUser['vendor_name']) ?></div>
        </div>
        <div class="text-end">
          <div class="border px-3 py-2 font-monospace fw-bold"><?= e($parentOrder['order_number']) ?>-V<?= $voId ?></div>
          <div class="small text-muted mt-1"><?= e($parentOrder['created_at']) ?></div>
        </div>
      </div>
      <table class="table table-bordered">
        <thead><tr><th>Item</th><th>SKU</th><th class="text-end">Qty</th></tr></thead>
        <tbody>
          <?php foreach ($items as $it): ?>
            <tr>
              <td><?= e($it['product_name']) ?><?= $it['variant_label'] ? ' (' . e($it['variant_label']) . ')' : '' ?></td>
              <td><code><?= e((string)($it['variant_sku'] ?: $it['product_sku'] ?: '—')) ?></code></td>
              <td class="text-end fw-bold"><?= (int)$it['quantity'] ?></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
      <script>window.print();</script>
    </body>
    </html><?php
    exit;
}

$pageTitle = t('orders.view_title') . ' ' . $parentOrder['order_number'];
require_once __DIR__ . '/includes/header.php';
?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
  <div>
    <h1 class="h4 mb-0">Order <code><?= e($parentOrder['order_number']) ?></code></h1>
    <div class="text-muted small">Sub-Order #<?= $voId ?> · Status: <span class="badge text-bg-secondary"><?= e(ucwords(str_replace('_', ' ', $vo['fulfillment_status']))) ?></span></div>
  </div>
  <div class="d-flex gap-2">
    <a href="<?= e(vendor_url('order_view.php?id=' . $voId . '&print=1')) ?>" target="_blank" class="btn btn-sm btn-outline-secondary">
      <i class="bi bi-printer me-1"></i><?= e(t('orders.print_slip')) ?>
    </a>
    <a href="<?= e(vendor_url('orders.php')) ?>" class="btn btn-sm btn-outline-secondary"><?= e(t('common.back')) ?></a>
  </div>
</div>

<div class="card border-0 shadow-sm mb-3">
  <div class="card-header bg-body"><h2 class="h6 mb-0">Items to Pack</h2></div>
  <div class="table-responsive">
    <table class="table align-middle mb-0">
      <thead class="table-light">
        <tr><th>Product</th><th>SKU</th><th class="text-end">Qty</th><th class="text-end">Gross</th><th class="text-end">Commission</th><th class="text-end">Net</th></tr>
      </thead>
      <tbody>
        <?php foreach ($items as $it): ?>
          <tr>
            <td><?= e($it['product_name']) ?><?= $it['variant_label'] ? ' <span class="text-muted small">(' . e($it['variant_label']) . ')</span>' : '' ?></td>
            <td><code><?= e((string)($it['variant_sku'] ?: $it['product_sku'] ?: '—')) ?></code></td>
            <td class="text-end fw-semibold"><?= (int)$it['quantity'] ?></td>
            <td class="text-end"><?= number_format((float)$it['gross_amount'], 2) ?></td>
            <td class="text-end"><?= number_format((float)$it['commission_amount'], 2) ?> (<?= number_format((float)$it['commission_pct'], 2) ?>%)</td>
            <td class="text-end fw-semibold"><?= number_format((float)$it['net_amount'], 2) ?></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>

<div class="card border-0 shadow-sm">
  <div class="card-body d-flex flex-wrap justify-content-between align-items-center gap-2">
    <div class="small text-muted">
      <?php if ($vo['accepted_at']): ?>Accepted: <?= e($vo['accepted_at']) ?> · <?php endif; ?>
      <?php if ($vo['packed_at']): ?>Packed: <?= e($vo['packed_at']) ?> · <?php endif; ?>
      <?php if ($vo['handed_over_at']): ?>Handed Over: <?= e($vo['handed_over_at']) ?> · <?php endif; ?>
      <?php if ($vo['received_at']): ?>Store Received: <?= e($vo['received_at']) ?><?php endif; ?>
    </div>
    <div class="d-flex gap-2">
      <?php if ($vo['fulfillment_status'] === 'pending'): ?>
        <form method="post">
          <?= csrf_field() ?>
          <input type="hidden" name="vendor_order_id" value="<?= $voId ?>">
          <input type="hidden" name="action" value="accept">
          <button type="submit" class="btn btn-primary btn-sm"><?= e(t('orders.accept')) ?></button>
        </form>
      <?php endif; ?>
      <?php if (in_array($vo['fulfillment_status'], ['pending', 'accepted'], true)): ?>
        <form method="post">
          <?= csrf_field() ?>
          <input type="hidden" name="vendor_order_id" value="<?= $voId ?>">
          <input type="hidden" name="action" value="pack">
          <button type="submit" class="btn btn-warning btn-sm"><?= e(t('orders.mark_packed')) ?></button>
        </form>
      <?php endif; ?>
      <?php if ($vo['fulfillment_status'] === 'packed'): ?>
        <form method="post">
          <?= csrf_field() ?>
          <input type="hidden" name="vendor_order_id" value="<?= $voId ?>">
          <input type="hidden" name="action" value="handover">
          <button type="submit" class="btn btn-success btn-sm"><?= e(t('orders.mark_handed_over')) ?></button>
        </form>
      <?php endif; ?>
    </div>
  </div>
</div>
<?php require_once __DIR__ . '/includes/footer.php'; ?>
