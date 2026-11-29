<?php
/**
 * Customer Email Verification Endpoint (Prompt 12).
 * Consumes single-use verify_email token, activates account, claims guest orders.
 */
require_once __DIR__ . '/../../includes/shop_bootstrap.php';

header('X-Frame-Options: SAMEORIGIN');
header('Cache-Control: no-store, no-cache, must-revalidate');

$rawToken = trim((string)($_GET['t'] ?? ''));
$otpEmail = trim((string)($_GET['email'] ?? $_POST['email'] ?? ''));
$pageTitle = 'Verify Email';
$otpError = '';
$otpSuccess = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_verify($_POST['_csrf'] ?? null)) {
        $otpError = 'Invalid or expired form session.';
    } else {
        $otpCode = trim((string)($_POST['otp_code'] ?? ''));
        $vRes = customer_verify_otp($otpEmail, $otpCode);
        if ($vRes['ok']) {
            flash('success', $vRes['message'] ?? 'Your email address has been verified successfully!');
            header('Location: ' . route('account'));
            exit;
        }
        $otpError = $vRes['error'] ?? 'Invalid or expired verification code.';
    }
}

$res = !empty($rawToken) ? customer_verify_email($rawToken) : ['ok' => false, 'error' => 'Enter your email and the 6-digit verification code sent to your inbox.'];

if ($res['ok']) {
    flash('success', $res['message'] ?? 'Your email address has been verified successfully!');
    header('Location: ' . route('account'));
    exit;
}

// OTP Verification / Fallback page
include __DIR__ . '/../../includes/partials/header.php';
?>

<div class="auth-page-wrapper py-5 d-flex align-items-center justify-content-center" style="min-height: calc(100vh - 200px); background-color: var(--bg-soft);">
  <div class="container d-flex justify-content-center">
    <div class="auth-card card shadow-sm p-4 p-sm-5" style="max-width: 440px; width: 100%; border-radius: var(--radius-lg); background: var(--surface); border: 1px solid var(--line);">
      <h1 class="h4 fw-bold mb-2 text-center">Verify Your Email</h1>
      <p class="text-muted small mb-3 text-center">
        <?= e($otpError ?: ($res['error'] ?? 'Enter your 6-digit OTP code.')) ?>
      </p>

      <form method="post" action="<?= e(route('verify_email')) ?>" class="mb-3">
        <?= csrf_field() ?>
        <div class="mb-3">
          <label class="form-label small fw-semibold">Email Address</label>
          <input type="email" name="email" class="form-control" value="<?= e($otpEmail) ?>" required placeholder="you@example.com">
        </div>
        <div class="mb-3">
          <label class="form-label small fw-semibold">6-Digit OTP Code</label>
          <input type="text" name="otp_code" class="form-control text-center fw-bold" maxlength="6" inputmode="numeric" pattern="\d{6}" required placeholder="000000" style="letter-spacing: 6px; font-size: 1.25rem;">
        </div>
        <button type="submit" class="btn btn-primary w-100">Verify &amp; Activate</button>
      </form>

      <div class="d-grid gap-2 text-center">
        <a href="<?= e(route('resend_verification')) ?>" class="btn btn-outline-secondary btn-sm">
          Resend Verification Code
        </a>
        <a href="<?= e(route('login')) ?>" class="btn btn-link btn-sm text-decoration-none">
          Go to Sign In
        </a>
      </div>
    </div>
  </div>
</div>

<?php
include __DIR__ . '/../../includes/partials/footer.php';
