<?php
require_once __DIR__ . '/includes/auth.php';
require_permission('finance.view', 'finance.manage');
require_once dirname(__DIR__) . '/includes/finance.php';

finance_ensure_tables();
$pdo       = db();
$adminId   = (int)(current_user()['id'] ?? 0);
$canManage = has_permission('finance.manage') || has_role('admin');
$cats      = finance_expense_categories();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_permission('finance.manage');
    require_csrf();
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'add_expense') {
        $cat   = isset($cats[$_POST['category'] ?? '']) ? $_POST['category'] : 'other';
        $title = trim((string)($_POST['title'] ?? ''));
        $amt   = max(0, (float)($_POST['amount_bdt'] ?? 0));
        $date  = trim((string)($_POST['expense_date'] ?? date('Y-m-d')));
        $pid   = (int)($_POST['product_id'] ?? 0) ?: null;
        $ref   = trim((string)($_POST['reference'] ?? ''));
        $notes = trim((string)($_POST['notes'] ?? ''));

        if ($title !== '' && $amt > 0) {
            $pdo->prepare(
                "INSERT INTO business_expenses (category, title, amount_bdt, expense_date, product_id, reference, notes, created_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)"
            )->execute([$cat, $title, $amt, $date ?: date('Y-m-d'), $pid, $ref ?: null, $notes ?: null, $adminId ?: null]);
            log_activity('finance.expense.create', "Recorded expense: {$title} (৳{$amt})");
            flash('success', 'Business expense recorded.');
        } else {
            flash('danger', 'Title and positive amount are required.');
        }
        admin_redirect('expenses.php');
    }

    if ($action === 'delete_expense') {
        $eid = (int)($_POST['expense_id'] ?? 0);
        $pdo->prepare("DELETE FROM business_expenses WHERE id = ?")->execute([$eid]);
        log_activity('finance.expense.delete', "Deleted business expense #{$eid}");
        flash('info', 'Expense deleted.');
        admin_redirect('expenses.php');
    }
}

$catFilter = trim((string)($_GET['category'] ?? ''));
$from      = trim((string)($_GET['from'] ?? date('Y-m-01')));
$to        = trim((string)($_GET['to'] ?? date('Y-m-d')));
$where     = ['be.expense_date BETWEEN ? AND ?'];
$params    = [$from, $to];
if ($catFilter !== '' && isset($cats[$catFilter])) {
    $where[]  = 'be.category = ?';
    $params[] = $catFilter;
}

$st = $pdo->prepare(
    "SELECT be.*, p.name AS product_name, p.sku
     FROM business_expenses be
     LEFT JOIN products p ON p.id = be.product_id
     WHERE " . implode(' AND ', $where) . "
     ORDER BY be.expense_date DESC, be.id DESC LIMIT 200"
);
$st->execute($params);
$expenses = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
$totalAmt = array_sum(array_map(fn($r) => (float)$r['amount_bdt'], $expenses));
$products = $pdo->query("SELECT id, name, sku FROM products WHERE deleted_at IS NULL ORDER BY name ASC LIMIT 150")->fetchAll(PDO::FETCH_ASSOC) ?: [];

$pageTitle = 'Business Expenses';
$showPageTitle = false; // page renders its own heading block
include __DIR__ . '/includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-2">
  <div>
    <h4 class="fw-bold mb-1">Business Operating Expenses</h4>
    <div class="text-muted small">Track advertising, packaging, office, software, COD/payment fees, and delivery losses without double-counting procurement or freight.</div>
  </div>
  <div class="d-flex gap-2">
    <a href="<?= e(admin_url('profitability.php')) ?>" class="btn btn-outline-success btn-sm">
      <i class="bi bi-graph-up-arrow me-1"></i> Profitability Report
    </a>
    <?php if ($canManage): ?>
      <button type="button" class="btn btn-primary btn-sm" data-bs-toggle="modal" data-bs-target="#addExpenseModal">
        <i class="bi bi-plus-lg me-1"></i> Add Expense
      </button>
    <?php endif; ?>
  </div>
</div>

<div class="card border-0 shadow-sm mb-3">
  <div class="card-body py-2">
    <form method="get" class="row g-2 align-items-center">
      <div class="col-md-3">
        <select name="category" class="form-select form-select-sm">
          <option value="">All Categories</option>
          <?php foreach ($cats as $k => $lbl): ?>
            <option value="<?= e($k) ?>" <?= $catFilter === $k ? 'selected' : '' ?>><?= e($lbl) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="col-md-2"><input type="date" name="from" class="form-control form-control-sm" value="<?= e($from) ?>"></div>
      <div class="col-md-2"><input type="date" name="to" class="form-control form-control-sm" value="<?= e($to) ?>"></div>
      <div class="col-auto"><button type="submit" class="btn btn-sm btn-outline-primary">Filter</button></div>
      <div class="col-auto ms-auto fw-bold">Period Total: ৳<?= number_format($totalAmt, 0) ?></div>
    </form>
  </div>
</div>

<div class="card border-0 shadow-sm">
  <div class="table-responsive">
    <table class="table table-hover align-middle mb-0 small">
      <thead class="table-light">
        <tr>
          <th>Date</th>
          <th>Category</th>
          <th>Title</th>
          <th>Attributed Product</th>
          <th>Ref</th>
          <th class="text-end">Amount (BDT)</th>
          <th class="text-end"></th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($expenses as $ex): ?>
          <tr>
            <td class="text-muted"><?= e($ex['expense_date']) ?></td>
            <td><span class="badge text-bg-light border"><?= e($cats[$ex['category']] ?? $ex['category']) ?></span></td>
            <td class="fw-semibold"><?= e($ex['title']) ?></td>
            <td class="text-muted"><?= $ex['product_name'] ? e($ex['product_name']) : 'General Overhead' ?></td>
            <td class="text-muted"><?= e($ex['reference'] ?: '—') ?></td>
            <td class="text-end fw-bold">৳<?= number_format((float)$ex['amount_bdt'], 0) ?></td>
            <td class="text-end">
              <?php if ($canManage): ?>
                <form method="post" class="d-inline" onsubmit="return confirm('Delete this expense?');">
                  <?= csrf_field() ?>
                  <input type="hidden" name="action" value="delete_expense">
                  <input type="hidden" name="expense_id" value="<?= (int)$ex['id'] ?>">
                  <button type="submit" class="btn btn-sm btn-outline-danger py-0 px-2"><i class="bi bi-trash"></i></button>
                </form>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
        <?php if (empty($expenses)): ?>
          <tr><td colspan="7" class="text-center text-muted py-4">No expenses recorded in this period.</td></tr>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<!-- Add Expense Modal -->
<div class="modal fade" id="addExpenseModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog">
    <form method="post" class="modal-content">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="add_expense">
      <div class="modal-header">
        <h5 class="modal-title fw-bold">Record Business Expense</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
      </div>
      <div class="modal-body">
        <div class="row g-3 mb-3">
          <div class="col-6">
            <label class="form-label fw-semibold">Category</label>
            <select name="category" class="form-select">
              <?php foreach ($cats as $k => $lbl): ?>
                <option value="<?= e($k) ?>"><?= e($lbl) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="col-6">
            <label class="form-label fw-semibold">Date</label>
            <input type="date" name="expense_date" class="form-control" value="<?= date('Y-m-d') ?>" required>
          </div>
        </div>
        <div class="mb-3">
          <label class="form-label fw-semibold">Title / Description <span class="text-danger">*</span></label>
          <input type="text" name="title" class="form-control" required placeholder="e.g. Facebook Ads - Gadgets Campaign">
        </div>
        <div class="row g-3 mb-3">
          <div class="col-6">
            <label class="form-label fw-semibold">Amount (BDT) <span class="text-danger">*</span></label>
            <input type="number" step="0.01" min="0.01" name="amount_bdt" class="form-control" required>
          </div>
          <div class="col-6">
            <label class="form-label fw-semibold">Reference</label>
            <input type="text" name="reference" class="form-control" placeholder="Invoice / Txn ID">
          </div>
        </div>
        <div class="mb-2">
          <label class="form-label fw-semibold">Attribute to Product (Optional)</label>
          <select name="product_id" class="form-select">
            <option value="0">— General Business Overhead —</option>
            <?php foreach ($products as $p): ?>
              <option value="<?= (int)$p['id'] ?>"><?= e(($p['sku'] ? $p['sku'] . ' · ' : '') . $p['name']) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
        <button type="submit" class="btn btn-primary">Save Expense</button>
      </div>
    </form>
  </div>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
