<?php
/**
 * Seller Portal Login Page (no remember-me).
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';

if (vendor_is_logged_in()) {
    redirect(vendor_url('index.php'));
}

$error = null;
$email = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $email = trim((string)($_POST['email'] ?? ''));
    $password = (string)($_POST['password'] ?? '');

    $res = vendor_attempt_login($email, $password);
    if ($res['ok']) {
        redirect(vendor_url('index.php'));
    }
    $error = $res['error'] ?? t('auth.invalid_credentials');
}

$siteName = setting('site_name', APP_NAME);
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e(t('auth.login_title')) ?> · <?= e($siteName) ?></title>
<link rel="stylesheet" href="<?= e(url('assets/vendor/bootstrap/bootstrap.min.css')) ?>">
<link rel="stylesheet" href="<?= e(url('assets/vendor/bootstrap-icons/bootstrap-icons.min.css')) ?>">
<link rel="stylesheet" href="<?= e(url('assets/css/style.css')) ?>?v=<?= filemtime(__DIR__ . '/../assets/css/style.css') ?>">
</head>
<body class="bg-body-tertiary d-flex align-items-center min-vh-100">
<div class="container py-5" style="max-width: 420px;">
  <div class="card border-0 shadow-sm">
    <div class="card-body p-4">
      <div class="text-center mb-4">
        <i class="bi bi-shop-window fs-1 text-primary"></i>
        <h1 class="h4 mt-2 mb-1"><?= e(t('app.brand')) ?></h1>
        <p class="text-muted small mb-0"><?= e(t('auth.login_heading')) ?></p>
      </div>

      <?php if (function_exists('render_flashes')) render_flashes(); ?>
      <?php if ($error !== null): ?>
        <div class="alert alert-danger py-2 small"><?= e($error) ?></div>
      <?php endif; ?>

      <form method="post" action="<?= e(vendor_url('login.php')) ?>" novalidate>
        <?= csrf_field() ?>
        <div class="mb-3">
          <label class="form-label" for="email"><?= e(t('auth.email')) ?></label>
          <input class="form-control" type="email" id="email" name="email" value="<?= e($email) ?>" required autofocus autocomplete="email">
        </div>
        <div class="mb-3">
          <label class="form-label" for="password"><?= e(t('auth.password')) ?></label>
          <input class="form-control" type="password" id="password" name="password" required autocomplete="current-password">
        </div>
        <div class="d-grid mb-3">
          <button type="submit" class="btn btn-primary"><?= e(t('auth.sign_in')) ?></button>
        </div>
        <div class="text-center">
          <a href="<?= e(vendor_url('forgot_password.php')) ?>" class="small text-decoration-none"><?= e(t('auth.forgot_password')) ?></a>
        </div>
      </form>
    </div>
  </div>
</div>
<script src="<?= e(url('assets/vendor/bootstrap/bootstrap.bundle.min.js')) ?>"></script>
</body>
</html>
