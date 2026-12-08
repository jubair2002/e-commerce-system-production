<?php
/**
 * Seller Portal Initial Set-Password (email_verify invite token, 72h).
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';

$token = trim((string)($_GET['token'] ?? $_POST['token'] ?? ''));
$tokenRow = vendor_peek_token($token, 'email_verify');
$error = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $pw1 = (string)($_POST['password'] ?? '');
    $pw2 = (string)($_POST['password_confirm'] ?? '');

    if ($tokenRow === null) {
        $error = t('auth.token_invalid');
    } elseif (strlen($pw1) < 8) {
        $error = t('auth.password_too_short');
    } elseif ($pw1 !== $pw2) {
        $error = t('auth.password_mismatch');
    } elseif (vendor_consume_token_and_set_password($token, 'email_verify', $pw1)) {
        flash('success', t('auth.password_updated'));
        redirect(vendor_url('login.php'));
    } else {
        $error = t('auth.token_invalid');
    }
}

$siteName = setting('site_name', APP_NAME);
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e(t('auth.set_password_title')) ?> · <?= e($siteName) ?></title>
<link rel="stylesheet" href="<?= e(url('assets/vendor/bootstrap/bootstrap.min.css')) ?>">
<link rel="stylesheet" href="<?= e(url('assets/css/style.css')) ?>?v=<?= filemtime(__DIR__ . '/../assets/css/style.css') ?>">
</head>
<body class="bg-body-tertiary d-flex align-items-center min-vh-100">
<div class="container py-5" style="max-width: 420px;">
  <div class="card border-0 shadow-sm">
    <div class="card-body p-4">
      <h1 class="h4 mb-3"><?= e(t('auth.set_password_title')) ?></h1>
      <?php if ($error !== null): ?>
        <div class="alert alert-danger py-2 small"><?= e($error) ?></div>
      <?php endif; ?>
      <?php if ($tokenRow === null): ?>
        <div class="alert alert-warning py-2 small"><?= e(t('auth.token_invalid')) ?></div>
        <a href="<?= e(vendor_url('login.php')) ?>" class="btn btn-outline-secondary btn-sm"><?= e(t('auth.back_to_login')) ?></a>
      <?php else: ?>
        <p class="text-muted small mb-3"><?= e((string)$tokenRow['email']) ?></p>
        <form method="post" action="<?= e(vendor_url('set_password.php')) ?>" novalidate>
          <?= csrf_field() ?>
          <input type="hidden" name="token" value="<?= e($token) ?>">
          <div class="mb-3">
            <label class="form-label" for="password"><?= e(t('auth.new_password')) ?></label>
            <input class="form-control" type="password" id="password" name="password" required minlength="8" autofocus>
          </div>
          <div class="mb-3">
            <label class="form-label" for="password_confirm"><?= e(t('auth.confirm_password')) ?></label>
            <input class="form-control" type="password" id="password_confirm" name="password_confirm" required minlength="8">
          </div>
          <div class="d-grid">
            <button type="submit" class="btn btn-primary"><?= e(t('auth.set_password_submit')) ?></button>
          </div>
        </form>
      <?php endif; ?>
    </div>
  </div>
</div>
</body>
</html>
