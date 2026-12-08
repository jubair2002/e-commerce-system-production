<?php
/**
 * Seller Portal Store Profile (Owner-only).
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';

use App\Seller\ActivityLogger;

$sellerUser = vendor_require_owner();
$scope = vendor_scoped();
$vid = $scope->forVendor();
$pdo = db();

$stV = $pdo->prepare('SELECT * FROM vendors WHERE id = :id LIMIT 1');
$stV->execute([':id' => $vid]);
$vendor = $stV->fetch(PDO::FETCH_ASSOC);

$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $name = trim((string)($_POST['name'] ?? ''));
    $cEmail = trim((string)($_POST['contact_email'] ?? ''));
    $cPhone = trim((string)($_POST['contact_phone'] ?? ''));
    $addr = trim((string)($_POST['pickup_address'] ?? ''));
    $bkash = trim((string)($_POST['bkash_number'] ?? ''));

    if ($name === '') {
        $errors[] = 'Store name is required.';
    }
    if ($bkash !== '' && !preg_match('/^(\+?88)?01[3-9]\d{8}$/', $bkash)) {
        $errors[] = 'Please enter a valid 11-digit Bangladesh bKash number (e.g. 01712345678).';
    }

    $logoPath = $vendor['logo_path'] ?? null;
    if (!empty($_FILES['logo']['tmp_name']) && ($_FILES['logo']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
        try {
            $stored = storage()->storeUploadedFile('branding', $_FILES['logo'], [
                'owner_type' => 'vendor',
                'owner_id'   => $vid,
                'vendor_id'  => $vid,
                'visibility' => 'public',
            ]);
            $logoPath = $stored['storage_key'];
        } catch (Throwable $e) {
            $errors[] = $e->getMessage();
        }
    }

    if ($errors === []) {
        $oldBkash = (string)($vendor['bkash_number'] ?? '');
        $bkashChanged = ($bkash !== $oldBkash);
        $pdo->prepare(
            'UPDATE vendors
             SET name = :n, contact_email = :ce, contact_phone = :cp, pickup_address = :addr,
                 bkash_number = :bk, logo_path = :logo,
                 bkash_changed_at = IF(:bk_chg = 1, NOW(), bkash_changed_at)
             WHERE id = :id'
        )->execute([
            ':n'      => $name,
            ':ce'     => $cEmail !== '' ? $cEmail : null,
            ':cp'     => $cPhone !== '' ? $cPhone : null,
            ':addr'   => $addr !== '' ? $addr : null,
            ':bk'     => $bkash !== '' ? $bkash : null,
            ':logo'   => $logoPath,
            ':bk_chg' => $bkashChanged ? 1 : 0,
            ':id'     => $vid,
        ]);

        if ($bkashChanged) {
            ActivityLogger::log($pdo, $vid, (int)$sellerUser['id'], 'profile.bkash_changed', "Changed bKash number from {$oldBkash} to {$bkash}");
            if (function_exists('mail_queue')) {
                mail_queue(
                    (string)$sellerUser['email'],
                    (string)$sellerUser['name'],
                    'Security Notice: bKash Payout Number Changed',
                    '<p>Hello ' . e($sellerUser['name']) . ',</p><p>Your payout bKash number for <strong>' . e($name) . '</strong> was updated. If you did not make this change, contact support immediately.</p>'
                );
            }
        } else {
            ActivityLogger::log($pdo, $vid, (int)$sellerUser['id'], 'profile.update', 'Updated store profile');
        }
        flash('success', 'Store profile updated.');
        redirect(vendor_url('profile.php'));
    }
}

$pageTitle = t('nav.profile');
require_once __DIR__ . '/includes/header.php';
?>
<h1 class="h4 mb-3"><?= e(t('nav.profile')) ?></h1>

<?php if (!empty($errors)): ?>
  <div class="alert alert-danger"><ul class="mb-0"><?php foreach ($errors as $err): ?><li><?= e($err) ?></li><?php endforeach; ?></ul></div>
<?php endif; ?>

<form method="post" enctype="multipart/form-data" class="card border-0 shadow-sm">
  <div class="card-body row g-3">
    <?= csrf_field() ?>
    <div class="col-md-6">
      <label class="form-label">Store Name *</label>
      <input type="text" name="name" class="form-control" required value="<?= e((string)($vendor['name'] ?? '')) ?>">
    </div>
    <div class="col-md-6">
      <label class="form-label">bKash Payout Number</label>
      <input type="text" name="bkash_number" class="form-control" placeholder="01712345678" value="<?= e((string)($vendor['bkash_number'] ?? '')) ?>">
    </div>
    <div class="col-md-6">
      <label class="form-label">Contact Email</label>
      <input type="email" name="contact_email" class="form-control" value="<?= e((string)($vendor['contact_email'] ?? '')) ?>">
    </div>
    <div class="col-md-6">
      <label class="form-label">Contact Phone</label>
      <input type="text" name="contact_phone" class="form-control" value="<?= e((string)($vendor['contact_phone'] ?? '')) ?>">
    </div>
    <div class="col-12">
      <label class="form-label">Pickup Address</label>
      <textarea name="pickup_address" rows="2" class="form-control"><?= e((string)($vendor['pickup_address'] ?? '')) ?></textarea>
    </div>
    <div class="col-md-6">
      <label class="form-label">Store Logo (PNG/JPG/WebP)</label>
      <input type="file" name="logo" accept="image/jpeg,image/png,image/webp" class="form-control">
    </div>
  </div>
  <div class="card-footer bg-body d-flex justify-content-end">
    <button type="submit" class="btn btn-primary"><?= e(t('common.save')) ?></button>
  </div>
</form>
<?php require_once __DIR__ . '/includes/footer.php'; ?>
