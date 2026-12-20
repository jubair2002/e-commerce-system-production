<?php
require_once __DIR__ . '/includes/auth.php';
require_permission('vendors.manage');

$id = (int)($_GET['id'] ?? $_POST['vendor_id'] ?? 0);
$isEdit = $id > 0;
$vendor = null;
$vendorUsers = [];

if ($isEdit) {
    $stmt = db()->prepare('SELECT * FROM vendors WHERE id = :id LIMIT 1');
    $stmt->execute([':id' => $id]);
    $vendor = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$vendor) {
        flash('danger', 'Vendor not found.');
        admin_redirect('vendors.php');
    }
    $uStmt = db()->prepare('SELECT * FROM vendor_users WHERE vendor_id = :vid ORDER BY role ASC, id ASC');
    $uStmt->execute([':vid' => $id]);
    $vendorUsers = $uStmt->fetchAll(PDO::FETCH_ASSOC);
}

$pageTitle = $isEdit ? ('Edit Vendor: ' . $vendor['name']) : 'Add Vendor';

function admin_vendor_issue_token(PDO $pdo, int $vendorUserId, string $type, int $ttlHours): string
{
    $raw = bin2hex(random_bytes(32));
    $hash = hash('sha256', $raw);
    $pdo->prepare(
        'INSERT INTO vendor_user_tokens (vendor_user_id, type, token_hash, expires_at, created_at)
         VALUES (:uid, :type, :hash, DATE_ADD(NOW(), INTERVAL :hrs HOUR), NOW())'
    )->execute([
        ':uid'  => $vendorUserId,
        ':type' => $type,
        ':hash' => $hash,
        ':hrs'  => max(1, $ttlHours),
    ]);
    return $raw;
}

$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $action = (string)($_POST['action'] ?? 'save');

    if ($isEdit && $action === 'resend_invite') {
        $vuid = (int)($_POST['vendor_user_id'] ?? 0);
        $uStmt = db()->prepare('SELECT * FROM vendor_users WHERE id = :id AND vendor_id = :vid LIMIT 1');
        $uStmt->execute([':id' => $vuid, ':vid' => $id]);
        $vu = $uStmt->fetch(PDO::FETCH_ASSOC);
        if ($vu) {
            $rawTok = admin_vendor_issue_token(db(), $vuid, 'email_verify', 72);
            $url = panel_absolute_url('vendor', 'set_password.php?token=' . urlencode($rawTok));
            mail_queue_template('vendor_welcome_set_password', (string)$vu['email'], (string)$vu['name'], [
                'site_name'        => setting('site_name', APP_NAME),
                'vendor_name'      => (string)$vendor['name'],
                'vendor_user_name' => (string)$vu['name'],
                'set_password_url' => $url,
            ], ['related_type' => 'vendor_user', 'related_id' => $vuid]);
            log_activity('vendor.resend_invite', "Resent invite to vendor user #{$vuid}");
            flash('success', 'Set-password invite queued.');
        }
        admin_redirect('vendor_form.php?id=' . $id);
    }

    if ($isEdit && $action === 'reset_owner_password') {
        $vuid = (int)($_POST['vendor_user_id'] ?? 0);
        $uStmt = db()->prepare('SELECT * FROM vendor_users WHERE id = :id AND vendor_id = :vid LIMIT 1');
        $uStmt->execute([':id' => $vuid, ':vid' => $id]);
        $vu = $uStmt->fetch(PDO::FETCH_ASSOC);
        if ($vu) {
            $rawTok = admin_vendor_issue_token(db(), $vuid, 'password_reset', 2);
            $url = panel_absolute_url('vendor', 'reset_password.php?token=' . urlencode($rawTok));
            mail_queue_template('vendor_password_reset', (string)$vu['email'], (string)$vu['name'], [
                'site_name'        => setting('site_name', APP_NAME),
                'vendor_user_name' => (string)$vu['name'],
                'reset_url'        => $url,
            ], ['related_type' => 'vendor_user', 'related_id' => $vuid]);
            log_activity('vendor.reset_password', "Sent password reset to vendor user #{$vuid}");
            flash('success', 'Password reset email queued.');
        }
        admin_redirect('vendor_form.php?id=' . $id);
    }

    if ($isEdit && $action === 'toggle_user') {
        $vuid = (int)($_POST['vendor_user_id'] ?? 0);
        $newSt = ($_POST['new_status'] ?? 'inactive') === 'active' ? 'active' : 'inactive';
        db()->prepare('UPDATE vendor_users SET status = :st WHERE id = :id AND vendor_id = :vid')
            ->execute([':st' => $newSt, ':id' => $vuid, ':vid' => $id]);
        log_activity('vendor.user_status', "Vendor user #{$vuid} set to {$newSt}");
        flash('success', "Vendor user status updated to {$newSt}.");
        admin_redirect('vendor_form.php?id=' . $id);
    }

    // Save vendor create / update
    $name = trim((string)($_POST['name'] ?? ''));
    $slug = slugify(trim((string)($_POST['slug'] ?? '')) ?: $name);
    $status = in_array($_POST['status'] ?? '', ['pending', 'active', 'suspended'], true) ? (string)$_POST['status'] : 'pending';
    $bkash = trim((string)($_POST['bkash_number'] ?? ''));
    $commRaw = trim((string)($_POST['commission_override_pct'] ?? ''));
    $quotaMb = max(10, (int)($_POST['storage_quota_mb'] ?? 500));
    $contactEmail = trim((string)($_POST['contact_email'] ?? ''));
    $contactPhone = trim((string)($_POST['contact_phone'] ?? ''));
    $pickupAddress = trim((string)($_POST['pickup_address'] ?? ''));

    if ($name === '') {
        $errors[] = 'Vendor name is required.';
    }
    if ($bkash !== '' && !preg_match('/^(\+?88)?01[3-9]\d{8}$/', $bkash)) {
        $errors[] = 'Please enter a valid 11-digit Bangladesh bKash number (e.g. 01712345678).';
    }
    $commOverride = null;
    if ($commRaw !== '') {
        if (!is_numeric($commRaw) || (float)$commRaw < 0 || (float)$commRaw > 100) {
            $errors[] = 'Commission override must be between 0 and 100.';
        } else {
            $commOverride = round((float)$commRaw, 2);
        }
    }

    $ownerName = trim((string)($_POST['owner_name'] ?? ''));
    $ownerEmail = strtolower(trim((string)($_POST['owner_email'] ?? '')));
    if (!$isEdit) {
        if ($ownerName === '') {
            $errors[] = 'Owner name is required.';
        }
        if (!filter_var($ownerEmail, FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'A valid owner email is required.';
        } else {
            $chk = db()->prepare('SELECT id FROM vendor_users WHERE email = :e LIMIT 1');
            $chk->execute([':e' => $ownerEmail]);
            if ($chk->fetchColumn()) {
                $errors[] = 'A vendor user with this email already exists.';
            }
        }
    }

    if (empty($errors)) {
        $pdo = db();
        $pdo->beginTransaction();
        try {
            $quotaBytes = $quotaMb * 1024 * 1024;
            if ($isEdit) {
                $oldStatus = (string)$vendor['status'];
                $pdo->prepare(
                    'UPDATE vendors
                     SET name = :name, slug = :slug, status = :status, bkash_number = :bkash,
                         commission_override_pct = :comm, storage_quota_bytes = :quota,
                         contact_email = :cemail, contact_phone = :cphone, pickup_address = :addr
                     WHERE id = :id'
                )->execute([
                    ':name'   => $name,
                    ':slug'   => $slug,
                    ':status' => $status,
                    ':bkash'  => $bkash !== '' ? $bkash : null,
                    ':comm'   => $commOverride,
                    ':quota'  => $quotaBytes,
                    ':cemail' => $contactEmail !== '' ? $contactEmail : null,
                    ':cphone' => $contactPhone !== '' ? $contactPhone : null,
                    ':addr'   => $pickupAddress !== '' ? $pickupAddress : null,
                    ':id'     => $id,
                ]);
                $pdo->commit();

                if ($oldStatus !== $status) {
                    $ev = $status === 'suspended' ? 'vendor.suspended' : ($status === 'active' ? 'vendor.activated' : null);
                    if ($ev !== null) {
                        hook_fire($ev, ['vendor_id' => $id]);
                    }
                    cache_invalidate_vendor($id);
                }
                log_activity('vendor.update', "Updated vendor #{$id} ({$name})");
                flash('success', 'Vendor updated.');
                admin_redirect('vendor_form.php?id=' . $id);
            } else {
                $pdo->prepare(
                    'INSERT INTO vendors (name, slug, status, bkash_number, commission_override_pct, storage_quota_bytes, contact_email, contact_phone, pickup_address)
                     VALUES (:name, :slug, :status, :bkash, :comm, :quota, :cemail, :cphone, :addr)'
                )->execute([
                    ':name'   => $name,
                    ':slug'   => $slug,
                    ':status' => $status,
                    ':bkash'  => $bkash !== '' ? $bkash : null,
                    ':comm'   => $commOverride,
                    ':quota'  => $quotaBytes,
                    ':cemail' => $contactEmail !== '' ? $contactEmail : $ownerEmail,
                    ':cphone' => $contactPhone !== '' ? $contactPhone : null,
                    ':addr'   => $pickupAddress !== '' ? $pickupAddress : null,
                ]);
                $newVendorId = (int)$pdo->lastInsertId();

                $pdo->prepare(
                    'INSERT INTO vendor_users (vendor_id, name, email, password_hash, role, status)
                     VALUES (:vid, :name, :email, "", "owner", "active")'
                )->execute([
                    ':vid'   => $newVendorId,
                    ':name'  => $ownerName,
                    ':email' => $ownerEmail,
                ]);
                $ownerUserId = (int)$pdo->lastInsertId();

                $rawTok = admin_vendor_issue_token($pdo, $ownerUserId, 'email_verify', 72);
                $pdo->commit();

                $setPwUrl = panel_absolute_url('vendor', 'set_password.php?token=' . urlencode($rawTok));
                mail_queue_template('vendor_welcome_set_password', $ownerEmail, $ownerName, [
                    'site_name'        => setting('site_name', APP_NAME),
                    'vendor_name'      => $name,
                    'vendor_user_name' => $ownerName,
                    'set_password_url' => $setPwUrl,
                ], ['related_type' => 'vendor_user', 'related_id' => $ownerUserId]);

                log_activity('vendor.create', "Created vendor #{$newVendorId} ({$name}) and owner {$ownerEmail}");
                flash('success', 'Vendor created and welcome set-password email queued.');
                admin_redirect('vendor_form.php?id=' . $newVendorId);
            }
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $errors[] = 'Failed to save vendor: ' . $e->getMessage();
        }
    }
}

$showPageTitle = false; // page renders its own heading block

require_once __DIR__ . '/includes/header.php';
?>
<div class="d-flex justify-content-between align-items-center mb-3">
  <h1 class="h4 mb-0"><?= e($pageTitle) ?></h1>
  <a href="<?= e(admin_url('vendors.php')) ?>" class="btn btn-outline-secondary btn-sm">Back to Vendors</a>
</div>

<?php if (!empty($errors)): ?>
  <div class="alert alert-danger">
    <ul class="mb-0"><?php foreach ($errors as $err): ?><li><?= e($err) ?></li><?php endforeach; ?></ul>
  </div>
<?php endif; ?>

<form method="post" class="card border-0 shadow-sm mb-4">
  <div class="card-body">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="save">
    <?php if ($isEdit): ?><input type="hidden" name="vendor_id" value="<?= (int)$vendor['id'] ?>"><?php endif; ?>

    <div class="row g-3">
      <div class="col-md-6">
        <label class="form-label">Vendor Name *</label>
        <input type="text" name="name" class="form-control" required value="<?= e((string)($_POST['name'] ?? $vendor['name'] ?? '')) ?>">
      </div>
      <div class="col-md-6">
        <label class="form-label">Slug</label>
        <input type="text" name="slug" class="form-control" value="<?= e((string)($_POST['slug'] ?? $vendor['slug'] ?? '')) ?>" placeholder="auto-from-name">
      </div>
      <div class="col-md-4">
        <label class="form-label">Status</label>
        <?php $curSt = (string)($_POST['status'] ?? $vendor['status'] ?? 'active'); ?>
        <select name="status" class="form-select">
          <?php foreach (['pending', 'active', 'suspended'] as $st): ?>
            <option value="<?= $st ?>" <?= $curSt === $st ? 'selected' : '' ?>><?= ucfirst($st) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="col-md-4">
        <label class="form-label">bKash Number (BD Mobile)</label>
        <input type="text" name="bkash_number" class="form-control" placeholder="01712345678" value="<?= e((string)($_POST['bkash_number'] ?? $vendor['bkash_number'] ?? '')) ?>">
      </div>
      <div class="col-md-4">
        <label class="form-label">Commission Override (%)</label>
        <input type="number" step="0.01" min="0" max="100" name="commission_override_pct" class="form-control" placeholder="Leave blank for category/default" value="<?= e((string)($_POST['commission_override_pct'] ?? $vendor['commission_override_pct'] ?? '')) ?>">
      </div>
      <div class="col-md-4">
        <label class="form-label">Storage Quota (MB)</label>
        <?php $qMb = isset($_POST['storage_quota_mb']) ? (int)$_POST['storage_quota_mb'] : (int)(($vendor['storage_quota_bytes'] ?? 524288000) / 1048576); ?>
        <input type="number" min="10" name="storage_quota_mb" class="form-control" value="<?= $qMb ?>">
      </div>
      <div class="col-md-4">
        <label class="form-label">Contact Email</label>
        <input type="email" name="contact_email" class="form-control" value="<?= e((string)($_POST['contact_email'] ?? $vendor['contact_email'] ?? '')) ?>">
      </div>
      <div class="col-md-4">
        <label class="form-label">Contact Phone</label>
        <input type="text" name="contact_phone" class="form-control" value="<?= e((string)($_POST['contact_phone'] ?? $vendor['contact_phone'] ?? '')) ?>">
      </div>
      <div class="col-12">
        <label class="form-label">Pickup Address</label>
        <textarea name="pickup_address" rows="2" class="form-control"><?= e((string)($_POST['pickup_address'] ?? $vendor['pickup_address'] ?? '')) ?></textarea>
      </div>

      <?php if (!$isEdit): ?>
        <div class="col-12"><hr><h2 class="h6">Primary Owner User</h2></div>
        <div class="col-md-6">
          <label class="form-label">Owner Name *</label>
          <input type="text" name="owner_name" class="form-control" required value="<?= e((string)($_POST['owner_name'] ?? '')) ?>">
        </div>
        <div class="col-md-6">
          <label class="form-label">Owner Email *</label>
          <input type="email" name="owner_email" class="form-control" required value="<?= e((string)($_POST['owner_email'] ?? '')) ?>">
        </div>
      <?php endif; ?>
    </div>
  </div>
  <div class="card-footer bg-body d-flex justify-content-end">
    <button type="submit" class="btn btn-primary"><?= $isEdit ? 'Save Changes' : 'Create Vendor & Send Invite' ?></button>
  </div>
</form>

<?php if ($isEdit): ?>
  <div class="card border-0 shadow-sm">
    <div class="card-header bg-body"><h2 class="h6 mb-0">Vendor Users</h2></div>
    <div class="table-responsive">
      <table class="table align-middle mb-0">
        <thead class="table-light">
          <tr>
            <th>Name</th>
            <th>Email</th>
            <th>Role</th>
            <th>Status</th>
            <th>Last Login</th>
            <th class="text-end">Actions</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($vendorUsers as $vu): ?>
            <tr>
              <td><?= e($vu['name']) ?></td>
              <td><?= e($vu['email']) ?></td>
              <td><span class="badge text-bg-secondary"><?= e($vu['role']) ?></span></td>
              <td><span class="badge <?= $vu['status'] === 'active' ? 'text-bg-success' : 'text-bg-danger' ?>"><?= e($vu['status']) ?></span></td>
              <td class="small text-muted"><?= $vu['last_login_at'] ? e($vu['last_login_at']) : 'Never' ?></td>
              <td class="text-end">
                <form method="post" class="d-inline">
                  <?= csrf_field() ?>
                  <input type="hidden" name="vendor_id" value="<?= $id ?>">
                  <input type="hidden" name="vendor_user_id" value="<?= (int)$vu['id'] ?>">
                  <input type="hidden" name="action" value="resend_invite">
                  <button type="submit" class="btn btn-sm btn-outline-secondary">Resend Invite</button>
                </form>
                <form method="post" class="d-inline">
                  <?= csrf_field() ?>
                  <input type="hidden" name="vendor_id" value="<?= $id ?>">
                  <input type="hidden" name="vendor_user_id" value="<?= (int)$vu['id'] ?>">
                  <input type="hidden" name="action" value="reset_owner_password">
                  <button type="submit" class="btn btn-sm btn-outline-warning">Reset Password</button>
                </form>
                <form method="post" class="d-inline">
                  <?= csrf_field() ?>
                  <input type="hidden" name="vendor_id" value="<?= $id ?>">
                  <input type="hidden" name="vendor_user_id" value="<?= (int)$vu['id'] ?>">
                  <input type="hidden" name="action" value="toggle_user">
                  <input type="hidden" name="new_status" value="<?= $vu['status'] === 'active' ? 'inactive' : 'active' ?>">
                  <button type="submit" class="btn btn-sm btn-outline-<?= $vu['status'] === 'active' ? 'danger' : 'success' ?>">
                    <?= $vu['status'] === 'active' ? 'Deactivate' : 'Activate' ?>
                  </button>
                </form>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>
<?php endif; ?>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
