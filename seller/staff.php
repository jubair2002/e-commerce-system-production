<?php
/**
 * Seller Portal Staff Management (Owner-only).
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';

use App\Seller\ActivityLogger;

$sellerUser = vendor_require_owner();
$scope = vendor_scoped();
$vid = $scope->forVendor();
$pdo = db();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'add_staff') {
        $name = trim((string)($_POST['name'] ?? ''));
        $email = strtolower(trim((string)($_POST['email'] ?? '')));
        if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            flash('danger', 'Valid name and email are required.');
        } else {
            $chk = $pdo->prepare('SELECT id FROM vendor_users WHERE email = :e LIMIT 1');
            $chk->execute([':e' => $email]);
            if ($chk->fetchColumn()) {
                flash('danger', 'Email already in use.');
            } else {
                $pdo->prepare("INSERT INTO vendor_users (vendor_id, name, email, password_hash, role, status) VALUES (:vid, :n, :e, '', 'staff', 'active')")
                    ->execute([':vid' => $vid, ':n' => $name, ':e' => $email]);
                $newUid = (int)$pdo->lastInsertId();
                $tok = vendor_issue_token($newUid, 'email_verify', 72);
                $url = panel_absolute_url('vendor', 'set_password.php?token=' . urlencode($tok));
                mail_queue_template('vendor_welcome_set_password', $email, $name, [
                    'site_name'        => setting('site_name', APP_NAME),
                    'vendor_name'      => (string)$sellerUser['vendor_name'],
                    'vendor_user_name' => $name,
                    'set_password_url' => $url,
                ], ['related_type' => 'vendor_user', 'related_id' => $newUid]);
                ActivityLogger::log($pdo, $vid, (int)$sellerUser['id'], 'staff.create', "Added staff {$email}");
                flash('success', 'Staff member added and invite email queued.');
            }
        }
    } elseif ($action === 'toggle_staff') {
        $uid = (int)($_POST['vendor_user_id'] ?? 0);
        $newSt = ($_POST['new_status'] ?? 'inactive') === 'active' ? 'active' : 'inactive';
        $pdo->prepare("UPDATE vendor_users SET status = :st WHERE id = :id AND vendor_id = :vid AND role = 'staff'")
            ->execute([':st' => $newSt, ':id' => $uid, ':vid' => $vid]);
        ActivityLogger::log($pdo, $vid, (int)$sellerUser['id'], 'staff.status', "Staff #{$uid} set to {$newSt}");
        flash('success', 'Staff status updated.');
    } elseif ($action === 'reset_staff_password') {
        $uid = (int)($_POST['vendor_user_id'] ?? 0);
        $st = $pdo->prepare("SELECT id, name, email FROM vendor_users WHERE id = :id AND vendor_id = :vid AND role = 'staff' LIMIT 1");
        $st->execute([':id' => $uid, ':vid' => $vid]);
        $u = $st->fetch(PDO::FETCH_ASSOC);
        if ($u) {
            $tok = vendor_issue_token($uid, 'password_reset', 2);
            $url = panel_absolute_url('vendor', 'reset_password.php?token=' . urlencode($tok));
            mail_queue_template('vendor_password_reset', (string)$u['email'], (string)$u['name'], [
                'site_name'        => setting('site_name', APP_NAME),
                'vendor_user_name' => (string)$u['name'],
                'reset_url'        => $url,
            ], ['related_type' => 'vendor_user', 'related_id' => $uid]);
            ActivityLogger::log($pdo, $vid, (int)$sellerUser['id'], 'staff.reset_password', "Sent password reset to staff #{$uid}");
            flash('success', 'Password reset email queued.');
        }
    }
    redirect(vendor_url('staff.php'));
}

$stStaff = $pdo->prepare('SELECT id, name, email, role, status, last_login_at, created_at FROM vendor_users WHERE vendor_id = :vid ORDER BY role ASC, id ASC');
$stStaff->execute([':vid' => $vid]);
$staff = $stStaff->fetchAll(PDO::FETCH_ASSOC);

$pageTitle = t('nav.staff');
require_once __DIR__ . '/includes/header.php';
?>
<h1 class="h4 mb-3"><?= e(t('nav.staff')) ?></h1>

<div class="card border-0 shadow-sm mb-4">
  <div class="card-header bg-body"><h2 class="h6 mb-0">Invite Staff Member (Products, Stock &amp; Orders only)</h2></div>
  <form method="post" class="card-body row g-2">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="add_staff">
    <div class="col-md-4"><input type="text" name="name" class="form-control form-control-sm" placeholder="Staff Name" required></div>
    <div class="col-md-5"><input type="email" name="email" class="form-control form-control-sm" placeholder="Staff Email" required></div>
    <div class="col-md-3 d-grid"><button type="submit" class="btn btn-sm btn-primary">Add &amp; Send Invite</button></div>
  </form>
</div>

<div class="card border-0 shadow-sm">
  <div class="table-responsive">
    <table class="table align-middle mb-0">
      <thead class="table-light"><tr><th>Name</th><th>Email</th><th>Role</th><th>Status</th><th>Last Login</th><th class="text-end">Actions</th></tr></thead>
      <tbody>
        <?php foreach ($staff as $s): ?>
          <tr>
            <td><?= e($s['name']) ?></td>
            <td><?= e($s['email']) ?></td>
            <td><span class="badge text-bg-secondary"><?= e($s['role']) ?></span></td>
            <td><span class="badge <?= $s['status'] === 'active' ? 'text-bg-success' : 'text-bg-danger' ?>"><?= e($s['status']) ?></span></td>
            <td class="small text-muted"><?= $s['last_login_at'] ? e($s['last_login_at']) : 'Never' ?></td>
            <td class="text-end">
              <?php if ($s['role'] === 'staff'): ?>
                <form method="post" class="d-inline">
                  <?= csrf_field() ?>
                  <input type="hidden" name="action" value="reset_staff_password">
                  <input type="hidden" name="vendor_user_id" value="<?= (int)$s['id'] ?>">
                  <button type="submit" class="btn btn-sm btn-outline-warning">Reset Password</button>
                </form>
                <form method="post" class="d-inline">
                  <?= csrf_field() ?>
                  <input type="hidden" name="action" value="toggle_staff">
                  <input type="hidden" name="vendor_user_id" value="<?= (int)$s['id'] ?>">
                  <input type="hidden" name="new_status" value="<?= $s['status'] === 'active' ? 'inactive' : 'active' ?>">
                  <button type="submit" class="btn btn-sm btn-outline-<?= $s['status'] === 'active' ? 'danger' : 'success' ?>">
                    <?= $s['status'] === 'active' ? 'Deactivate' : 'Activate' ?>
                  </button>
                </form>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>
<?php require_once __DIR__ . '/includes/footer.php'; ?>
