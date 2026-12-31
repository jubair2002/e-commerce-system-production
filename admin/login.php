<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/../includes/turnstile.php';

if (is_logged_in()) {
    admin_redirect('dashboard.php');
}

$errors = [];
$turnstileOn = turnstile_enabled();
$turnstileSiteKey = turnstile_site_key();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();

    $email          = trim($_POST['email']    ?? '');
    $password       = (string)($_POST['password'] ?? '');
    $turnstileToken = (string)($_POST['cf-turnstile-response'] ?? '');

    $ip = get_client_ip();
    if (function_exists('auth_is_rate_limited') && auth_is_rate_limited('admin_login', $email, $ip)) {
        $errors[] = 'Too many failed login attempts. Please wait 15 minutes before trying again.';
    } else {
        $captchaOk = true;
        if ($turnstileOn) {
            $cfResult = turnstile_verify($turnstileToken, $ip);
            if (!$cfResult['ok']) {
                $errors[] = $cfResult['error'];
                $captchaOk = false;
            }
        }

        if ($captchaOk) {
            if (!$email || !$password) {
                $errors[] = 'Email and password are required.';
            } elseif (!attempt_login($email, $password)) {
                $errors[] = 'Invalid credentials, or your account is disabled.';
            } else {
                flash('success', 'Welcome back, ' . current_user()['name'] . '!');
                admin_redirect('dashboard.php');
            }
        }
    }
    set_old(['email' => $email]);
}

$siteName = setting('site_name', APP_NAME);
$themeCookie = $_GET['theme'] ?? $_COOKIE['theme'] ?? 'dark';
if (!in_array($themeCookie, ['light', 'dark'], true)) {
    $themeCookie = 'dark';
}
$cssVer = static fn(string $rel): int => (int)@filemtime(__DIR__ . '/../' . $rel);
?>
<!doctype html>
<html lang="en" data-bs-theme="<?= e($themeCookie) ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<meta name="theme-color" content="#075E4B">
<title>Sign in · <?= e($siteName) ?> Admin</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400..700&display=swap" rel="stylesheet">
<link rel="stylesheet" href="<?= e(url('assets/vendor/bootstrap/bootstrap.min.css')) ?>">
<link rel="stylesheet" href="<?= e(url('assets/vendor/bootstrap-icons/bootstrap-icons.min.css')) ?>">
<link rel="stylesheet" href="<?= e(url('assets/css/admin-theme.css')) ?>?v=<?= $cssVer('assets/css/admin-theme.css') ?>">
<?php if ($turnstileOn && $turnstileSiteKey !== ''): ?>
<link rel="preconnect" href="https://challenges.cloudflare.com">
<script src="https://challenges.cloudflare.com/turnstile/v0/api.js" async defer></script>
<?php endif; ?>
<style>
  /* Login screen in the admin "Forest" theme (tokens come from admin-theme.css). */
  .auth-shell { min-height: 100svh; display: grid; grid-template-columns: minmax(0, 1.05fr) minmax(0, 1fr); background: var(--ag-canvas); }
  .auth-brand {
    position: relative; overflow: hidden; color: #fff; padding: 2.5rem 3rem;
    display: flex; flex-direction: column; justify-content: space-between;
    background: linear-gradient(140deg, #075E4B 0%, #0A7A60 48%, #032D21 100%);
  }
  .auth-brand::before, .auth-brand::after { content: ""; position: absolute; border-radius: 50%; pointer-events: none; }
  .auth-brand::before { width: 520px; height: 520px; right: -180px; top: -160px; background: radial-gradient(circle, rgba(175, 227, 44, 0.22), transparent 65%); }
  .auth-brand::after  { width: 420px; height: 420px; left: -140px; bottom: -160px; background: radial-gradient(circle, rgba(34, 201, 155, 0.25), transparent 65%); }
  .auth-brand > * { position: relative; z-index: 1; }
  .auth-logo { display: inline-flex; align-items: center; gap: .75rem; font-weight: 600; font-size: 1.05rem; color: #fff; text-decoration: none; min-width: 0; }
  .auth-logo-mark { width: 42px; height: 42px; flex-shrink: 0; border-radius: 12px; display: grid; place-items: center; background: #AFE32C; color: #032D21; font-size: 1.2rem; }
  .auth-logo span { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
  .auth-brand h1 { font-size: clamp(2rem, 3.2vw, 2.9rem); font-weight: 650; letter-spacing: -0.03em; line-height: 1.1; margin: 0 0 1rem; }
  .auth-brand h1 em { font-style: normal; color: #AFE32C; }
  .auth-brand .lead { color: rgba(255, 255, 255, 0.78); font-size: 1rem; max-width: 30rem; }
  .auth-points { list-style: none; padding: 0; margin: 2rem 0 0; display: grid; gap: .75rem; max-width: 30rem; }
  .auth-points li { display: flex; align-items: center; gap: .75rem; padding: .8rem 1rem; border-radius: 16px; background: rgba(255, 255, 255, 0.08); border: 1px solid rgba(255, 255, 255, 0.12); font-size: .92rem; }
  .auth-points i { width: 32px; height: 32px; flex-shrink: 0; border-radius: 10px; display: grid; place-items: center; background: rgba(175, 227, 44, 0.16); color: #AFE32C; }
  .auth-brand-foot { font-size: .8rem; color: rgba(255, 255, 255, 0.6); }

  .auth-main { display: flex; flex-direction: column; padding: 1.5rem 2rem; }
  .auth-top { display: flex; justify-content: flex-end; align-items: center; gap: .5rem; }
  .auth-icon-btn { height: 40px; min-width: 40px; padding: 0 .9rem; border-radius: 999px; border: 1px solid var(--ag-line); background: var(--ag-surface); color: var(--ag-ink); display: inline-flex; align-items: center; justify-content: center; gap: .4rem; font-size: .88rem; font-weight: 500; text-decoration: none; }
  .auth-icon-btn:hover { background: var(--ag-soft); color: var(--ag-ink); }
  .auth-icon-btn.square { padding: 0; width: 40px; }
  .auth-center { flex: 1; display: grid; place-items: center; padding: 2rem 0; }
  .auth-card { width: 100%; max-width: 420px; }
  .auth-card h2 { font-size: 1.75rem; font-weight: 650; letter-spacing: -0.025em; margin-bottom: .35rem; color: var(--ag-ink); }
  .auth-card .sub { color: var(--ag-sub); margin-bottom: 1.75rem; }
  .auth-field { position: relative; }
  .auth-field > i { position: absolute; left: 1rem; top: 50%; transform: translateY(-50%); color: var(--ag-sub); pointer-events: none; }
  .auth-field .form-control { height: 50px; padding-left: 2.75rem !important; border-radius: 14px !important; font-size: .95rem; }
  .auth-field .form-control.has-toggle { padding-right: 3rem !important; }
  .auth-pwd-toggle { position: absolute; right: .4rem; top: 50%; transform: translateY(-50%); width: 40px; height: 40px; border: 0; border-radius: 10px; background: transparent; color: var(--ag-sub); }
  .auth-pwd-toggle:hover { background: var(--ag-soft); color: var(--ag-ink); }
  .auth-submit { height: 50px; border-radius: 999px !important; font-size: .98rem; }
  .auth-turnstile { margin-bottom: 1.25rem; min-height: 65px; }
  .auth-note { display: flex; align-items: center; justify-content: center; gap: .4rem; margin-top: 1.25rem; font-size: .82rem; color: var(--ag-sub); }
  .auth-alert { display: flex; gap: .6rem; align-items: flex-start; border-radius: 14px; padding: .8rem 1rem; font-size: .9rem; margin-bottom: 1rem; }
  .auth-alert.is-error { background: var(--ag-bad-bg); color: var(--ag-bad-fg); }
  .auth-alert.is-ok    { background: var(--ag-ok-bg); color: var(--ag-ok-fg); }
  .auth-foot { text-align: center; font-size: .78rem; color: var(--ag-sub); }

  @media (max-width: 991.98px) {
    .auth-shell { grid-template-columns: 1fr; grid-template-rows: auto 1fr; }
    .auth-brand { padding: 1.25rem 1.5rem; }
    .auth-brand-body, .auth-brand-foot { display: none; }
    .auth-main { padding: 1rem 1.25rem 1.5rem; }
    .auth-top { margin-top: -.25rem; }
    .auth-center { padding: 1.5rem 0; place-items: start center; }
  }
</style>
</head>
<body>
<div class="auth-shell">

  <aside class="auth-brand" aria-label="<?= e($siteName) ?>">
    <a class="auth-logo" href="<?= e(storefront_url()) ?>" title="<?= e($siteName) ?>">
      <span class="auth-logo-mark"><i class="bi bi-shield-lock-fill" aria-hidden="true"></i></span>
      <span><?= e($siteName) ?></span>
    </a>

    <div class="auth-brand-body">
      <h1>Run your store from <em>one calm place.</em></h1>
      <p class="lead">Orders, products, customers and payouts, all in a single admin workspace.</p>
      <ul class="auth-points">
        <li><i class="bi bi-receipt" aria-hidden="true"></i> Track orders and COD collections</li>
        <li><i class="bi bi-box-seam" aria-hidden="true"></i> Manage catalog, stock and pricing</li>
        <li><i class="bi bi-graph-up-arrow" aria-hidden="true"></i> See revenue and performance live</li>
      </ul>
    </div>

    <p class="auth-brand-foot mb-0">&copy; <?= date('Y') ?> <?= e($siteName) ?>. Authorized personnel only.</p>
  </aside>

  <main class="auth-main">
    <div class="auth-top">
      <a href="<?= e(storefront_url()) ?>" class="auth-icon-btn" title="Return to storefront">
        <i class="bi bi-shop" aria-hidden="true"></i><span>Storefront</span>
      </a>
      <button type="button" class="auth-icon-btn square" id="themeToggle" aria-label="Toggle light or dark theme" title="Toggle theme">
        <i class="bi <?= $themeCookie === 'dark' ? 'bi-sun' : 'bi-moon-stars' ?>" id="themeToggleIcon" aria-hidden="true"></i>
      </button>
    </div>

    <div class="auth-center">
      <div class="auth-card">
        <h2>Welcome back</h2>
        <p class="sub">Sign in to the admin panel to continue.</p>

        <?php foreach (get_flashes() as $f): ?>
          <div class="auth-alert is-ok" role="status">
            <i class="bi bi-check-circle-fill" aria-hidden="true"></i><div><?= e($f['message']) ?></div>
          </div>
        <?php endforeach; ?>

        <?php foreach ($errors as $err): ?>
          <div class="auth-alert is-error" role="alert">
            <i class="bi bi-exclamation-triangle-fill" aria-hidden="true"></i><div><?= e($err) ?></div>
          </div>
        <?php endforeach; ?>

        <form method="post" autocomplete="on" novalidate>
          <?= csrf_field() ?>

          <div class="mb-3">
            <label for="adminEmailInput" class="form-label">Email address</label>
            <div class="auth-field">
              <i class="bi bi-envelope" aria-hidden="true"></i>
              <input type="email" name="email" id="adminEmailInput" class="form-control"
                     value="<?= old('email') ?>" required autofocus autocomplete="username"
                     placeholder="you@company.com">
            </div>
          </div>

          <div class="mb-3">
            <label for="adminPasswordInput" class="form-label">Password</label>
            <div class="auth-field">
              <i class="bi bi-key" aria-hidden="true"></i>
              <input type="password" name="password" id="adminPasswordInput" class="form-control has-toggle"
                     required autocomplete="current-password" placeholder="Enter your password">
              <button class="auth-pwd-toggle" type="button" id="togglePasswordBtn"
                      aria-label="Show password" aria-pressed="false" title="Show or hide password">
                <i class="bi bi-eye" id="togglePasswordIcon" aria-hidden="true"></i>
              </button>
            </div>
          </div>

          <?php if ($turnstileOn): ?>
            <?php if ($turnstileSiteKey !== ''): ?>
              <div class="auth-turnstile">
                <div class="cf-turnstile"
                     data-sitekey="<?= e($turnstileSiteKey) ?>"
                     data-theme="<?= e($themeCookie) ?>"
                     data-action="admin_login"
                     data-size="flexible"></div>
              </div>
            <?php else: ?>
              <div class="auth-alert is-error" role="alert">
                <i class="bi bi-exclamation-triangle-fill" aria-hidden="true"></i>
                <div>Security verification is enabled, but <code>TURNSTILE_SITE_KEY</code> is not configured.</div>
              </div>
            <?php endif; ?>
          <?php endif; ?>

          <button type="submit" class="btn btn-primary w-100 auth-submit d-inline-flex align-items-center justify-content-center gap-2">
            Sign in <i class="bi bi-arrow-right" aria-hidden="true"></i>
          </button>

          <p class="auth-note mb-0"><i class="bi bi-shield-check" aria-hidden="true"></i> Protected administrator session</p>
        </form>
      </div>
    </div>

    <p class="auth-foot mb-0 d-lg-none">&copy; <?= date('Y') ?> <?= e($siteName) ?>. Authorized personnel only.</p>
  </main>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
  var toggleBtn = document.getElementById('togglePasswordBtn');
  var pwdInput = document.getElementById('adminPasswordInput');
  var toggleIcon = document.getElementById('togglePasswordIcon');
  if (toggleBtn && pwdInput && toggleIcon) {
    toggleBtn.addEventListener('click', function () {
      var show = pwdInput.type === 'password';
      pwdInput.type = show ? 'text' : 'password';
      toggleIcon.className = show ? 'bi bi-eye-slash' : 'bi bi-eye';
      toggleBtn.setAttribute('aria-pressed', show ? 'true' : 'false');
      toggleBtn.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
    });
  }

  // Same preference store as the admin panel (assets/js/script.js): cookie + localStorage.
  var themeBtn = document.getElementById('themeToggle');
  var themeIcon = document.getElementById('themeToggleIcon');
  if (themeBtn && themeIcon) {
    themeBtn.addEventListener('click', function () {
      var root = document.documentElement;
      var next = root.getAttribute('data-bs-theme') === 'dark' ? 'light' : 'dark';
      root.setAttribute('data-bs-theme', next);
      themeIcon.className = next === 'dark' ? 'bi bi-sun' : 'bi bi-moon-stars';
      try { localStorage.setItem('theme', next); } catch (e) {}
      document.cookie = 'theme=' + next + '; path=/; max-age=31536000; SameSite=Lax';
    });
  }
});
</script>
</body>
</html>
