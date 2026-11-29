<?php
/**
 * Customer Registration Page (Prompt 12).
 * Editorial minimal styling, anti-enumeration, time-trap & honeypot spam protection.
 */
require_once __DIR__ . '/../../includes/shop_bootstrap.php';

header('X-Frame-Options: SAMEORIGIN');
header('Cache-Control: no-store, no-cache, must-revalidate');

$next = customer_url_next($_GET['next'] ?? $_POST['next'] ?? '');
$targetUrl = ($next === 'account/' || empty($next)) ? route('account') : $next;

if (customer_current()) {
    header('Location: ' . $targetUrl);
    exit;
}

$pageTitle = 'Create Account';
$registrationEnabled = (int)setting('customer_registration_enabled', '1') === 1;
$requireVerify = (int)setting('customer_require_email_verification', '1') === 1;
$marketingCheckbox = (int)setting('customer_marketing_checkbox', '1') === 1;
$termsUrl = setting('customer_terms_url', '');

$errors = [];
$successMessage = null;
$pendingOtpEmail = '';
$otpExpiresIn = 300;
$otpError = '';

$form = [
    'name'             => '',
    'email'            => '',
    'phone'            => '',
    'marketing_opt_in' => 0,
];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $registrationEnabled) {
    $postAction = (string)($_POST['action'] ?? 'register');

    if ($postAction === 'verify_otp') {
        if (!csrf_verify($_POST['_csrf'] ?? null)) {
            $otpError = 'Invalid or expired form session. Please try again.';
            $pendingOtpEmail = trim((string)($_POST['otp_email'] ?? ''));
            $successMessage = 'Enter the 6-digit verification code sent to your email.';
        } else {
            $pendingOtpEmail = trim((string)($_POST['otp_email'] ?? ''));
            $otpCode = trim((string)($_POST['otp_code'] ?? ''));
            $vRes = customer_verify_otp($pendingOtpEmail, $otpCode);
            if ($vRes['ok']) {
                flash('success', $vRes['message']);
                header('Location: ' . $targetUrl);
                exit;
            }
            $otpError = $vRes['error'] ?? 'Invalid or expired verification code.';
            $successMessage = 'Enter the 6-digit verification code sent to your email.';
        }
    } elseif ($postAction === 'resend_otp') {
        if (!csrf_verify($_POST['_csrf'] ?? null)) {
            $otpError = 'Invalid or expired form session.';
        } else {
            $pendingOtpEmail = trim((string)($_POST['otp_email'] ?? ''));
            $rRes = customer_resend_verification($pendingOtpEmail);
            $successMessage = $rRes['message'] ?? 'A new 6-digit verification code has been sent.';
            $otpExpiresIn = (int)($rRes['expires_in'] ?? 300);
        }
    } else {
        $form['name']             = trim((string)($_POST['name'] ?? ''));
        $form['email']            = trim((string)($_POST['email'] ?? ''));
        $form['phone']            = trim((string)($_POST['phone'] ?? ''));
        $form['marketing_opt_in'] = !empty($_POST['marketing_opt_in']) ? 1 : 0;

        $res = customer_register($_POST);

        if ($res['ok']) {
            $successMessage = $res['message'];
            $pendingOtpEmail = $res['email'] ?? $form['email'];
            $otpExpiresIn = (int)($res['expires_in'] ?? 300);
            if (!empty($res['status']) && $res['status'] === 'active') {
                flash('success', $res['message']);
                header('Location: ' . $targetUrl);
                exit;
            }
        } else {
            if (!empty($res['errors'])) {
                $errors = $res['errors'];
            } elseif (!empty($res['error'])) {
                $errors['general'] = $res['error'];
            }
        }
    }
}

include __DIR__ . '/../../includes/partials/header.php';
?>

<div class="auth-page-wrapper py-5 d-flex align-items-center justify-content-center" style="min-height: calc(100vh - 200px); background-color: var(--bg-soft);">
  <div class="container d-flex justify-content-center">
    <div class="auth-card card shadow-sm p-4 p-sm-5" style="max-width: 480px; width: 100%; border-radius: var(--radius-lg); background: var(--surface); border: 1px solid var(--line);">
      <div class="auth-header text-center mb-4">
        <h1 class="h3 fw-bold mb-2">Create an Account</h1>
        <p class="text-muted small">Join us today to manage orders, track deliveries, and save your favorites.</p>
      </div>

      <?php if (!$registrationEnabled): ?>
        <div class="alert alert-warning text-center small mb-4">
          <?= icon('info', 'me-1') ?> Customer registration is temporarily disabled. Please check back later.
        </div>
        <div class="text-center">
          <a href="<?= e(route('home')) ?>" class="btn btn-outline-dark btn-sm">Return to Store</a>
        </div>
      <?php elseif ($successMessage): ?>
        <div class="alert alert-info text-center mb-3 small">
          <div class="fw-bold mb-1">Verify Your Email with OTP</div>
          <p class="mb-1"><?= e($successMessage) ?></p>
          <div class="text-muted">Code sent to: <strong><?= e($pendingOtpEmail) ?></strong></div>
          <div class="mt-2 fw-semibold text-primary">
            Expires in: <span id="otpCountdown" data-seconds="<?= (int)$otpExpiresIn ?>">05:00</span>
          </div>
        </div>

        <?php if (!empty($otpError)): ?>
          <div class="alert alert-danger small py-2 mb-3 text-center"><?= e($otpError) ?></div>
        <?php endif; ?>

        <form method="post" action="<?= e(route('register')) ?>" class="auth-form mb-3">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="verify_otp">
          <input type="hidden" name="otp_email" value="<?= e($pendingOtpEmail) ?>">
          <input type="hidden" name="next" value="<?= e($next) ?>">

          <div class="form-group mb-3">
            <label for="otpCodeInput" class="form-label small fw-semibold">6-Digit Verification Code</label>
            <input type="text" name="otp_code" id="otpCodeInput" class="form-control form-control-lg text-center fw-bold"
                   maxlength="6" inputmode="numeric" pattern="\d{6}" placeholder="000000" required autofocus
                   style="letter-spacing: 8px; font-size: 1.4rem;">
          </div>

          <button type="submit" class="btn btn-primary w-100 fw-semibold">
            Verify &amp; Activate Account
          </button>
        </form>

        <form method="post" action="<?= e(route('register')) ?>" class="text-center">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="resend_otp">
          <input type="hidden" name="otp_email" value="<?= e($pendingOtpEmail) ?>">
          <button type="submit" class="btn btn-link btn-sm text-decoration-none" id="resendOtpBtn">
            Didn't receive code? Resend OTP
          </button>
        </form>

        <script>
        (function() {
          var el = document.getElementById('otpCountdown');
          if (!el) return;
          var sec = parseInt(el.dataset.seconds || '300', 10);
          var timer = setInterval(function() {
            sec--;
            if (sec <= 0) {
              clearInterval(timer);
              el.textContent = 'Expired';
              el.classList.add('text-danger');
              return;
            }
            var m = String(Math.floor(sec / 60)).padStart(2, '0');
            var s = String(sec % 60).padStart(2, '0');
            el.textContent = m + ':' + s;
          }, 1000);
        })();
        </script>
      <?php else: ?>
        <?php if (!empty($errors['general'])): ?>
          <div class="alert alert-danger small py-2 mb-3">
            <?= icon('alert-circle', 'me-1') ?> <?= e($errors['general']) ?>
          </div>
        <?php endif; ?>

        <form method="post" action="<?= e(route('register')) ?><?= ($next !== 'account/' && $next !== '') ? '?next=' . urlencode($next) : '' ?>" class="auth-form" novalidate id="registerForm">
          <?= csrf_field() ?>
          <input type="hidden" name="_render_ts" value="<?= time() ?>">
          <input type="hidden" name="next" value="<?= e($next) ?>">

          <!-- Honeypot anti-spam field -->
          <div style="display:none;" aria-hidden="true">
            <label for="website_url">Website</label>
            <input type="text" name="website_url" id="website_url" tabindex="-1" autocomplete="off">
          </div>

          <!-- Full Name -->
          <div class="form-group mb-3">
            <label for="regName" class="form-label small fw-semibold">Full Name <span class="text-danger">*</span></label>
            <input type="text"
                   name="name"
                   id="regName"
                   class="form-control <?= isset($errors['name']) ? 'is-invalid' : '' ?>"
                   value="<?= e($form['name']) ?>"
                   autocomplete="name"
                   required
                   placeholder="e.g. Tanvir Ahmed">
            <?php if (isset($errors['name'])): ?>
              <div class="invalid-feedback small"><?= e($errors['name']) ?></div>
            <?php endif; ?>
          </div>

          <!-- Email Address -->
          <div class="form-group mb-3">
            <label for="regEmail" class="form-label small fw-semibold">Email Address <span class="text-danger">*</span></label>
            <input type="email"
                   name="email"
                   id="regEmail"
                   class="form-control <?= isset($errors['email']) ? 'is-invalid' : '' ?>"
                   value="<?= e($form['email']) ?>"
                   autocomplete="email"
                   inputmode="email"
                   required
                   placeholder="tanvir@example.com">
            <?php if (isset($errors['email'])): ?>
              <div class="invalid-feedback small"><?= e($errors['email']) ?></div>
            <?php endif; ?>
          </div>

          <!-- Phone Number -->
          <div class="form-group mb-3">
            <label for="regPhone" class="form-label small fw-semibold">Phone Number <span class="text-muted fw-normal">(Optional)</span></label>
            <input type="tel"
                   name="phone"
                   id="regPhone"
                   class="form-control <?= isset($errors['phone']) ? 'is-invalid' : '' ?>"
                   value="<?= e($form['phone']) ?>"
                   autocomplete="tel"
                   inputmode="tel"
                   placeholder="01712345678">
            <?php if (isset($errors['phone'])): ?>
              <div class="invalid-feedback small"><?= e($errors['phone']) ?></div>
            <?php endif; ?>
          </div>

          <!-- Password -->
          <div class="form-group mb-3">
            <label for="regPassword" class="form-label small fw-semibold">Password <span class="text-danger">*</span></label>
            <div class="input-group">
              <input type="password"
                     name="password"
                     id="regPassword"
                     class="form-control <?= isset($errors['password']) ? 'is-invalid' : '' ?>"
                     autocomplete="new-password"
                     required
                     placeholder="At least 8 characters">
              <button type="button" class="btn btn-outline-secondary btn-pw-toggle" data-toggle-password="regPassword" aria-label="Toggle password visibility">
                <?= icon('eye') ?>
              </button>
            </div>
            <div class="password-meter-wrap mt-1">
              <div class="password-meter-bar" id="pwStrengthBar"></div>
            </div>
            <div class="form-text small text-muted" id="pwStrengthText">Use at least 8 characters with letters and numbers.</div>
            <?php if (isset($errors['password'])): ?>
              <div class="invalid-feedback d-block small"><?= e($errors['password']) ?></div>
            <?php endif; ?>
          </div>

          <!-- Confirm Password -->
          <div class="form-group mb-3">
            <label for="regConfirm" class="form-label small fw-semibold">Confirm Password <span class="text-danger">*</span></label>
            <div class="input-group">
              <input type="password"
                     name="confirm_password"
                     id="regConfirm"
                     class="form-control <?= isset($errors['confirm_password']) ? 'is-invalid' : '' ?>"
                     autocomplete="new-password"
                     required
                     placeholder="Re-enter your password">
              <button type="button" class="btn btn-outline-secondary btn-pw-toggle" data-toggle-password="regConfirm" aria-label="Toggle password visibility">
                <?= icon('eye') ?>
              </button>
            </div>
            <?php if (isset($errors['confirm_password'])): ?>
              <div class="invalid-feedback d-block small"><?= e($errors['confirm_password']) ?></div>
            <?php endif; ?>
          </div>

          <!-- Marketing Opt-in -->
          <?php if ($marketingCheckbox): ?>
            <div class="form-check mb-3">
              <input class="form-check-input" type="checkbox" name="marketing_opt_in" value="1" id="mktOptIn" <?= $form['marketing_opt_in'] ? 'checked' : '' ?>>
              <label class="form-check-label small text-muted" for="mktOptIn">
                Subscribe to newsletter for exclusive deals and product drops.
              </label>
            </div>
          <?php endif; ?>

          <!-- Terms Agreement -->
          <?php if (!empty($termsUrl)): ?>
            <div class="form-check mb-3">
              <input class="form-check-input <?= isset($errors['agree_terms']) ? 'is-invalid' : '' ?>" type="checkbox" name="agree_terms" value="1" id="agreeTerms" required>
              <label class="form-check-label small text-muted" for="agreeTerms">
                I agree to the <a href="<?= e($termsUrl) ?>" target="_blank" class="text-dark text-decoration-underline">Terms of Service</a> &amp; Privacy Policy.
              </label>
              <?php if (isset($errors['agree_terms'])): ?>
                <div class="invalid-feedback small"><?= e($errors['agree_terms']) ?></div>
              <?php endif; ?>
            </div>
          <?php endif; ?>

          <div class="d-grid mt-4">
            <button type="submit" class="btn btn-primary py-2 fw-semibold" id="btnSubmitRegister">
              Create Account
            </button>
          </div>
        </form>

        <div class="auth-footer text-center mt-4 pt-3 border-top">
          <span class="small text-muted">Already have an account?</span>
          <a href="<?= e(route('login', ($next !== 'account/' && $next !== '') ? ['next' => $next] : [])) ?>" class="small fw-semibold text-primary ms-1">
            Sign In
          </a>
        </div>
      <?php endif; ?>
    </div>
  </div>
</div>

<script src="<?= e(url('assets/js/auth.js')) ?>"></script>

<?php include __DIR__ . '/../../includes/partials/footer.php'; ?>
