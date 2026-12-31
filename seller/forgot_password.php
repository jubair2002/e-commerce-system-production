<?php
/**
 * Seller Portal Forgot Password.
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';

if (vendor_is_logged_in()) {
    redirect(vendor_url('index.php'));
}

$message = null;
$error = null;
$email = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $email = strtolower(trim((string)($_POST['email'] ?? '')));
    $ip = function_exists('get_client_ip') ? get_client_ip() : ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');

    if (function_exists('auth_is_rate_limited') && auth_is_rate_limited('vendor_forgot', $email, $ip)) {
        $error = t('auth.rate_limited');
    } else {
        // Logged as a failure so that every request counts towards the limit
        vendor_auth_attempt_log('vendor_forgot', $email, $ip, false);
        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $stmt = db()->prepare(
                'SELECT vu.id, vu.name, vu.email, vu.status AS user_status, v.status AS vendor_status
                 FROM vendor_users vu
                 INNER JOIN vendors v ON v.id = vu.vendor_id
                 WHERE vu.email = :email
                 LIMIT 1'
            );
            $stmt->execute([':email' => $email]);
            $u = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($u && $u['user_status'] === 'active' && $u['vendor_status'] === 'active') {
                $rawToken = vendor_issue_token((int)$u['id'], 'password_reset', 2);
                $resetUrl = panel_absolute_url('vendor', 'reset_password.php?token=' . urlencode($rawToken));
                mail_queue_template(
                    'vendor_password_reset',
                    (string)$u['email'],
                    (string)$u['name'],
                    [
                        'site_name'        => setting('site_name', APP_NAME),
                        'vendor_user_name' => (string)$u['name'],
                        'reset_url'        => $resetUrl,
                    ],
                    ['related_type' => 'vendor_user', 'related_id' => (int)$u['id']]
                );
            }
        }
        $message = t('auth.forgot_sent');
    }
}

$siteName = setting('site_name', APP_NAME);
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e(t('auth.forgot_title')) ?> · <?= e($siteName) ?></title>
<link rel="stylesheet" href="<?= e(url('assets/vendor/bootstrap/bootstrap.min.css')) ?>">
<link rel="stylesheet" href="<?= e(url('assets/css/style.css')) ?>?v=<?= filemtime(__DIR__ . '/../assets/css/style.css') ?>">
</head>
<body class="bg-body-tertiary d-flex align-items-center min-vh-100">
<div class="container py-5" style="max-width: 420px;">
  <div class="card border-0 shadow-sm">
    <div class="card-body p-4">
      <h1 class="h4 mb-3"><?= e(t('auth.forgot_title')) ?></h1>
      <?php if ($error !== null): ?>
        <div class="alert alert-danger py-2 small"><?= e($error) ?></div>
      <?php endif; ?>
      <?php if ($message !== null): ?>
        <div class="alert alert-success py-2 small"><?= e($message) ?></div>
      <?php endif; ?>
      <form method="post" action="<?= e(vendor_url('forgot_password.php')) ?>" novalidate>
        <?= csrf_field() ?>
        <div class="mb-3">
          <label class="form-label" for="email"><?= e(t('auth.email')) ?></label>
          <input class="form-control" type="email" id="email" name="email" value="<?= e($email) ?>" required autofocus>
        </div>
        <div class="d-grid mb-3">
          <button type="submit" class="btn btn-primary"><?= e(t('auth.forgot_submit')) ?></button>
        </div>
        <div class="text-center">
          <a href="<?= e(vendor_url('login.php')) ?>" class="small text-decoration-none"><?= e(t('auth.back_to_login')) ?></a>
        </div>
      </form>
    </div>
  </div>
</div>
</body>
</html>
