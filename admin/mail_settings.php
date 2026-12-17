<?php
require_once __DIR__ . '/includes/auth.php';
require_permission('mail.manage');

$pageTitle = 'Mail System';

$cfg = mail_config();

// Queue counts
$queueStats = ['pending' => 0, 'sending' => 0, 'sent' => 0, 'failed' => 0];
try {
    $rows = db()->query("SELECT status, COUNT(*) as cnt FROM email_queue GROUP BY status")->fetchAll();
    foreach ($rows as $r) {
        $queueStats[$r['status']] = (int)$r['cnt'];
    }
} catch (Throwable $e) {}

// Last sent timestamp
$lastSent = null;
try {
    $lastSent = db()->query("SELECT sent_at FROM email_queue WHERE status = 'sent' ORDER BY sent_at DESC LIMIT 1")->fetchColumn();
} catch (Throwable $e) {}

// Handle AJAX test email
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'send_test_email') {
    require_csrf();
    header('Content-Type: application/json; charset=utf-8');

    // Rate limit: 5 test emails per minute (distributed via RateLimiter)
    $rlKey = 'test_mail:' . (int)(current_user()['id'] ?? 0);
    if (!RateLimiter::attempt($rlKey, 5, 60)) {
        echo json_encode(['ok' => false, 'error' => 'Rate limit exceeded: maximum 5 test emails per minute.']);
        exit;
    }

    $recipient = trim((string)($_POST['recipient'] ?? ''));
    if (!filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
        echo json_encode(['ok' => false, 'error' => 'Please enter a valid recipient email address.']);
        exit;
    }

    $siteName = setting('site_name', APP_NAME);
    $html = mail_wrap_html(
        "<h3>Test Email Successful!</h3><p>Your mail server settings are configured properly. Sent at <strong>" . date('Y-m-d H:i:s') . "</strong>.</p>",
        "Test email from {$siteName}"
    );

    $res = mail_send_now([
        'to_email'  => $recipient,
        'to_name'   => 'Admin',
        'subject'   => "Test email from {$siteName}",
        'body_html' => $html,
    ]);

    log_activity('mail.test', "Triggered test email to {$recipient} (result: " . ($res['ok'] ? 'success' : 'failed') . ")");

    $res['mail_enabled'] = $cfg['enabled'];
    echo json_encode($res);
    exit;
}

// Handle Process Queue Now
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'process_queue_now') {
    require_csrf();
    if (!$cfg['enabled']) {
        flash('warning', 'Turn on "Send emails" and save before processing the queue.');
        admin_redirect('mail_settings.php');
    }
    $res = mail_process_queue(50);
    flash('info', "Queue processed: {$res['processed']} attempted, {$res['sent']} sent, {$res['failed']} failed.");
    admin_redirect('mail_settings.php');
}

// Handle Form Save
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_settings') {
    require_csrf();

    $rules = [
        'mail_enabled'          => ['type' => 'bool'],
        'mail_driver'           => ['type' => 'enum', 'choices' => ['smtp', 'phpmail', 'log']],
        'mail_host'             => ['type' => 'text'],
        'mail_port'             => ['type' => 'int', 'min' => 1, 'max' => 65535],
        'mail_encryption'       => ['type' => 'enum', 'choices' => ['tls', 'ssl', 'none']],
        'mail_username'         => ['type' => 'text'],
        'mail_from_email'       => ['type' => 'email'],
        'mail_from_name'        => ['type' => 'text'],
        'mail_reply_to'         => ['type' => 'email'],
        // mail_config() caps the effective timeout at 8s, so accept only what is honoured.
        'mail_timeout'          => ['type' => 'int', 'min' => 2, 'max' => 8],
        'mail_max_attempts'     => ['type' => 'int', 'min' => 1, 'max' => 10],
        'mail_send_mode'        => ['type' => 'enum', 'choices' => ['queue', 'instant']],
        'mail_admin_notify'     => ['type' => 'bool'],
        'mail_admin_recipients' => ['type' => 'text'],
        'mail_notify_low_stock' => ['type' => 'bool'],
        'mail_footer_text'      => ['type' => 'text'],
    ];

    $res = settings_save($_POST, $rules, 'mail');

    // Password handling (write-only: empty keeps old, non-empty encrypts with app_encrypt)
    $newPass = trim((string)($_POST['mail_password'] ?? ''));
    if ($newPass !== '') {
        $encPass = app_encrypt($newPass);
        update_setting('mail_password_enc', $encPass);
        log_activity('mail.password', 'Updated mail server password');
    }

    if ($res['errors']) {
        foreach ($res['errors'] as $e) flash('danger', $e);
    } else {
        flash('success', 'Mail settings saved. Send a test email to confirm everything works.');
        if (empty($_POST['mail_enabled'])) {
            flash('warning', '"Send emails" is OFF — customers will not receive order emails until you turn it on.');
        }
    }
    admin_redirect('mail_settings.php');
}

$driverLabels = ['smtp' => 'SMTP server', 'phpmail' => 'PHP mail()', 'log' => 'Log only (no emails sent)'];
$mailNavQueueCount = $queueStats['pending'] + $queueStats['failed'];
$currentUserEmail = $_SESSION['user']['email'] ?? '';

include __DIR__ . '/includes/header.php';
?>

<div class="mb-3">
  <h3 class="mb-1">Mail System</h3>
  <p class="text-muted small mb-0">Connect your email provider, choose who emails come from, and check that delivery works.</p>
</div>

<?php include __DIR__ . '/includes/mail_nav.php'; ?>

<?php if (defined('APP_KEY') && APP_KEY === 'CHANGE_ME_TO_64_RANDOM_CHARS'): ?>
  <div class="alert alert-danger mb-4">
    <i class="bi bi-shield-exclamation me-1"></i>
    <strong>Security Alert:</strong> <code>APP_KEY</code> is set to the default placeholder. Please update <code>.env</code> or <code>config/config.php</code> to secure encrypted mail credentials.
  </div>
<?php endif; ?>

<!-- Status overview -->
<div class="card shadow-sm border-0 mb-4">
  <div class="card-body d-flex flex-wrap align-items-center gap-4">
    <div class="d-flex align-items-center gap-3 me-auto">
      <?php if ($cfg['enabled']): ?>
        <span class="fs-2 text-success"><i class="bi bi-check-circle-fill"></i></span>
        <div>
          <div class="fw-bold">Emails are ON</div>
          <div class="small text-muted">Sending via <?= e($driverLabels[$cfg['driver']] ?? $cfg['driver']) ?>
            · <?= $cfg['send_mode'] === 'queue' ? 'background queue' : 'instant delivery' ?></div>
        </div>
      <?php else: ?>
        <span class="fs-2 text-warning"><i class="bi bi-pause-circle-fill"></i></span>
        <div>
          <div class="fw-bold">Emails are OFF</div>
          <div class="small text-muted">Customers are not receiving order emails. Turn on <strong>Send emails</strong> below and save.</div>
        </div>
      <?php endif; ?>
    </div>

    <a href="<?= e(admin_url('mail_queue.php?status=pending')) ?>" class="text-decoration-none text-body text-center">
      <div class="fs-4 fw-bold"><?= number_format($queueStats['pending']) ?></div>
      <div class="small text-muted">Waiting</div>
    </a>
    <a href="<?= e(admin_url('mail_queue.php?status=sent')) ?>" class="text-decoration-none text-body text-center">
      <div class="fs-4 fw-bold text-success"><?= number_format($queueStats['sent']) ?></div>
      <div class="small text-muted">Sent</div>
    </a>
    <a href="<?= e(admin_url('mail_queue.php?status=failed')) ?>" class="text-decoration-none text-body text-center">
      <div class="fs-4 fw-bold <?= $queueStats['failed'] ? 'text-danger' : '' ?>"><?= number_format($queueStats['failed']) ?></div>
      <div class="small text-muted">Failed</div>
    </a>
    <div class="text-center">
      <div class="small text-muted">Last sent</div>
      <div class="fw-semibold small"><?= $lastSent ? e(date('M j, g:i a', strtotime($lastSent))) : 'Never' ?></div>
    </div>

    <?php if ($cfg['enabled'] && $queueStats['pending'] > 0): ?>
      <form method="post">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="process_queue_now">
        <button type="submit" class="btn btn-outline-primary btn-sm">
          <i class="bi bi-arrow-repeat me-1"></i> Send waiting emails now
        </button>
      </form>
    <?php endif; ?>
  </div>
</div>

<div class="row g-4">
  <div class="col-lg-8">
    <form method="post" id="mailSettingsForm">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="save_settings">

      <!-- Master switch -->
      <div class="card shadow-sm border-0 mb-4">
        <div class="card-body d-flex justify-content-between align-items-center">
          <div>
            <label class="fw-bold mb-0" for="mailEnabledToggle">Send emails</label>
            <div class="small text-muted">Master switch for order confirmations, password resets and admin alerts.</div>
          </div>
          <div class="form-check form-switch fs-4 mb-0">
            <input class="form-check-input" type="checkbox" role="switch" name="mail_enabled" value="1" <?= $cfg['enabled'] ? 'checked' : '' ?> id="mailEnabledToggle">
          </div>
        </div>
      </div>

      <!-- Step 1: provider -->
      <div class="card shadow-sm border-0 mb-4">
        <div class="card-header bg-white py-3">
          <h5 class="fw-bold mb-0"><span class="badge rounded-pill text-bg-primary me-2">1</span> How should emails be sent?</h5>
        </div>
        <div class="card-body">
          <div class="row g-2 mb-3">
            <?php foreach ([
                'smtp'    => ['bi-hdd-network', 'SMTP server', 'Recommended. Gmail, Outlook, Brevo, SES, etc.'],
                'phpmail' => ['bi-server', 'PHP mail()', 'Uses this server\'s built-in mail agent.'],
                'log'     => ['bi-journal-text', 'Log only', 'For testing. Emails are logged, not sent.'],
            ] as $val => [$icon, $label, $hint]): ?>
              <div class="col-md-4">
                <input type="radio" class="btn-check" name="mail_driver" id="driver_<?= $val ?>" value="<?= $val ?>" <?= $cfg['driver'] === $val ? 'checked' : '' ?>>
                <label class="btn btn-outline-primary w-100 h-100 text-start p-3" for="driver_<?= $val ?>">
                  <i class="bi <?= $icon ?> me-1"></i> <strong><?= $label ?></strong>
                  <div class="small opacity-75 mt-1"><?= $hint ?></div>
                </label>
              </div>
            <?php endforeach; ?>
          </div>

          <div data-smtp-only>
            <label class="form-label fw-semibold" for="presetSelect">Email provider</label>
            <select id="presetSelect" class="form-select">
              <option value="">Other / custom SMTP server</option>
              <option value="gmail">Gmail / Google Workspace</option>
              <option value="outlook">Outlook / Microsoft 365</option>
              <option value="zoho">Zoho Mail</option>
              <option value="brevo">Brevo (Sendinblue)</option>
              <option value="mailgun">Mailgun</option>
              <option value="ses">Amazon SES (us-east-1)</option>
              <option value="sendgrid">SendGrid</option>
            </select>
            <div class="form-text">Picking a provider fills in the server details for you.</div>
            <div id="presetTip" class="alert alert-info small py-2 mt-2 mb-0" style="display:none;"></div>
          </div>
        </div>
      </div>

      <!-- Step 2: SMTP login -->
      <div class="card shadow-sm border-0 mb-4" data-smtp-only>
        <div class="card-header bg-white py-3">
          <h5 class="fw-bold mb-0"><span class="badge rounded-pill text-bg-primary me-2">2</span> Sign in to your mail server</h5>
        </div>
        <div class="card-body">
          <div class="row g-3">
            <div class="col-md-6">
              <label class="form-label fw-semibold" for="mailUsername">Username</label>
              <input type="text" name="mail_username" id="mailUsername" class="form-control" value="<?= e($cfg['username']) ?>" placeholder="e.g. orders@yourstore.com" autocomplete="off">
            </div>
            <div class="col-md-6">
              <label class="form-label fw-semibold" for="mailPassword">Password</label>
              <div class="input-group">
                <input type="password" name="mail_password" id="mailPassword" class="form-control" autocomplete="new-password"
                       placeholder="<?= !empty($cfg['password']) ? 'Saved — leave empty to keep' : 'Password or App Password' ?>">
                <button class="btn btn-outline-secondary" type="button" id="togglePassword" aria-label="Show password">
                  <i class="bi bi-eye"></i>
                </button>
              </div>
              <?php if (!empty($cfg['password'])): ?>
                <div class="form-text text-success"><i class="bi bi-lock-fill"></i> A password is saved (stored encrypted).</div>
              <?php endif; ?>
            </div>

            <div class="col-md-6">
              <label class="form-label fw-semibold" for="mailHost">Server address</label>
              <input type="text" name="mail_host" id="mailHost" class="form-control" value="<?= e($cfg['host']) ?>" placeholder="e.g. smtp.gmail.com">
            </div>
            <div class="col-md-3">
              <label class="form-label fw-semibold" for="mailEnc">Security</label>
              <select name="mail_encryption" id="mailEnc" class="form-select">
                <option value="tls" <?= $cfg['encryption'] === 'tls' ? 'selected' : '' ?>>TLS</option>
                <option value="ssl" <?= $cfg['encryption'] === 'ssl' ? 'selected' : '' ?>>SSL</option>
                <option value="none" <?= $cfg['encryption'] === 'none' ? 'selected' : '' ?>>None</option>
              </select>
            </div>
            <div class="col-md-3">
              <label class="form-label fw-semibold" for="mailPort">Port</label>
              <input type="number" name="mail_port" id="mailPort" class="form-control" min="1" max="65535" value="<?= e($cfg['port']) ?>" placeholder="587">
            </div>
            <div class="col-12">
              <div id="portHint" class="form-text text-warning" style="display:none;">
                <i class="bi bi-exclamation-triangle"></i> <span></span>
              </div>
            </div>
          </div>
        </div>
      </div>

      <!-- Step 3: sender identity -->
      <div class="card shadow-sm border-0 mb-4">
        <div class="card-header bg-white py-3">
          <h5 class="fw-bold mb-0"><span class="badge rounded-pill text-bg-primary me-2"><span data-step-num>3</span></span> Who are emails from?</h5>
        </div>
        <div class="card-body">
          <div class="row g-3">
            <div class="col-md-6">
              <label class="form-label fw-semibold" for="mailFromName">Sender name</label>
              <input type="text" name="mail_from_name" id="mailFromName" class="form-control" value="<?= e($cfg['from_name']) ?>" placeholder="Your Store Name">
            </div>
            <div class="col-md-6">
              <label class="form-label fw-semibold" for="mailFromEmail">Sender email</label>
              <input type="email" name="mail_from_email" id="mailFromEmail" class="form-control" value="<?= e($cfg['from_email']) ?>" placeholder="orders@yourstore.com">
              <div class="form-text">Most providers require this to match the account you signed in with.</div>
            </div>
            <div class="col-md-6">
              <label class="form-label fw-semibold" for="mailReplyTo">Replies go to <span class="text-muted fw-normal">(optional)</span></label>
              <input type="email" name="mail_reply_to" id="mailReplyTo" class="form-control" value="<?= e($cfg['reply_to']) ?>" placeholder="support@yourstore.com">
            </div>
            <div class="col-md-6">
              <label class="form-label fw-semibold" for="mailFooter">Footer note <span class="text-muted fw-normal">(optional)</span></label>
              <input type="text" name="mail_footer_text" id="mailFooter" class="form-control" value="<?= e($cfg['footer_text']) ?>" placeholder="Dhaka, Bangladesh · support@store.com">
            </div>
          </div>
        </div>
      </div>

      <!-- Step 4: delivery & alerts -->
      <div class="card shadow-sm border-0 mb-4">
        <div class="card-header bg-white py-3">
          <h5 class="fw-bold mb-0"><span class="badge rounded-pill text-bg-primary me-2"><span data-step-num>4</span></span> Delivery &amp; staff alerts</h5>
        </div>
        <div class="card-body">
          <label class="form-label fw-semibold">When should emails go out?</label>
          <div class="row g-2 mb-4">
            <div class="col-md-6">
              <input type="radio" class="btn-check" name="mail_send_mode" id="mode_instant" value="instant" <?= $cfg['send_mode'] !== 'queue' ? 'checked' : '' ?>>
              <label class="btn btn-outline-primary w-100 h-100 text-start p-3" for="mode_instant">
                <strong><i class="bi bi-lightning-charge me-1"></i> Right away</strong> <span class="badge text-bg-light">Recommended</span>
                <div class="small opacity-75 mt-1">Sent as soon as the order is placed. No extra setup.</div>
              </label>
            </div>
            <div class="col-md-6">
              <input type="radio" class="btn-check" name="mail_send_mode" id="mode_queue" value="queue" <?= $cfg['send_mode'] === 'queue' ? 'checked' : '' ?>>
              <label class="btn btn-outline-primary w-100 h-100 text-start p-3" for="mode_queue">
                <strong><i class="bi bi-clock-history me-1"></i> In the background</strong>
                <div class="small opacity-75 mt-1">Queued and sent by a scheduled job. Requires a server cron job.</div>
              </label>
            </div>
          </div>

          <div class="form-check form-switch mb-2">
            <input class="form-check-input" type="checkbox" role="switch" name="mail_admin_notify" value="1" <?= $cfg['admin_notify'] ? 'checked' : '' ?> id="adminNotifyToggle">
            <label class="form-check-label" for="adminNotifyToggle">Email staff when a new order arrives</label>
          </div>
          <div class="form-check form-switch mb-3">
            <input class="form-check-input" type="checkbox" role="switch" name="mail_notify_low_stock" value="1" <?= $cfg['notify_low_stock'] ? 'checked' : '' ?> id="lowStockToggle">
            <label class="form-check-label" for="lowStockToggle">Email staff when a product is running low</label>
          </div>
          <label class="form-label fw-semibold" for="adminRecipients">Staff emails for alerts</label>
          <input type="text" name="mail_admin_recipients" id="adminRecipients" class="form-control" value="<?= e($cfg['admin_recipients']) ?>" placeholder="admin@store.com, manager@store.com">
          <div class="form-text">Separate multiple addresses with commas.</div>

          <!-- Advanced -->
          <a class="d-inline-block mt-4 small text-decoration-none" data-bs-toggle="collapse" href="#advancedMail" role="button" aria-expanded="false" aria-controls="advancedMail">
            <i class="bi bi-gear me-1"></i> Advanced options
          </a>
          <div class="collapse" id="advancedMail">
            <div class="row g-3 mt-1">
              <div class="col-md-6">
                <label class="form-label fw-semibold" for="mailTimeout">Connection timeout (seconds)</label>
                <input type="number" name="mail_timeout" id="mailTimeout" class="form-control" min="2" max="8" value="<?= e($cfg['timeout']) ?>">
                <div class="form-text">2–8 seconds. Keeps checkout fast if the mail server is slow.</div>
              </div>
              <div class="col-md-6">
                <label class="form-label fw-semibold" for="mailAttempts">Retries for failed emails</label>
                <input type="number" name="mail_max_attempts" id="mailAttempts" class="form-control" min="1" max="10" value="<?= e($cfg['max_attempts']) ?>">
              </div>
            </div>
          </div>
        </div>
      </div>

      <!-- Sticky save bar -->
      <div class="card shadow border-0 mb-4" style="position: sticky; bottom: 1rem; z-index: 10;">
        <div class="card-body py-2 d-flex justify-content-between align-items-center">
          <span id="dirtyNote" class="small text-muted">All changes saved.</span>
          <button type="submit" class="btn btn-primary px-4">
            <i class="bi bi-save me-1"></i> Save settings
          </button>
        </div>
      </div>
    </form>
  </div>

  <!-- Right: test email -->
  <div class="col-lg-4">
    <div class="card shadow-sm border-0" style="position: sticky; top: 1rem;">
      <div class="card-header bg-white py-3">
        <h6 class="mb-0 fw-bold"><i class="bi bi-send-check text-primary me-2"></i> Check it works</h6>
      </div>
      <div class="card-body">
        <p class="small text-muted">After saving, send yourself a test email to confirm your settings.</p>
        <div id="unsavedTestWarn" class="alert alert-warning small py-2" style="display:none;">
          You have unsaved changes. The test uses your <strong>saved</strong> settings — save first.
        </div>
        <label class="form-label small fw-semibold" for="testRecipient">Send test to</label>
        <input type="email" id="testRecipient" class="form-control mb-3" value="<?= e($currentUserEmail) ?>" placeholder="you@example.com" required>

        <button type="button" id="btnSendTest" class="btn btn-outline-primary w-100">
          <i class="bi bi-send me-1"></i> Send test email
        </button>

        <div id="testResultBox" class="mt-3" style="display: none;" role="status"></div>

        <div id="debugLogContainer" class="mt-2" style="display: none;">
          <a class="btn btn-link btn-sm text-decoration-none p-0" data-bs-toggle="collapse" href="#debugLogCollapse">
            <i class="bi bi-terminal me-1"></i> Technical details (for your developer)
          </a>
          <div class="collapse mt-2" id="debugLogCollapse">
            <pre id="debugLogText" class="p-2 bg-dark text-success small rounded" style="max-height: 200px; overflow-y: auto; font-size: 11px;"></pre>
          </div>
        </div>
      </div>
    </div>
  </div>
</div>

<script>
(function () {
  const form = document.getElementById('mailSettingsForm');
  const host = document.getElementById('mailHost');
  const port = document.getElementById('mailPort');
  const enc = document.getElementById('mailEnc');
  const preset = document.getElementById('presetSelect');
  const presetTip = document.getElementById('presetTip');

  const presets = {
    gmail:    { host: 'smtp.gmail.com', port: 587, enc: 'tls', tip: 'Gmail needs an <strong>App Password</strong> (Google Account → Security → 2-Step Verification → App passwords). Your normal Gmail password will not work.' },
    outlook:  { host: 'smtp.office365.com', port: 587, enc: 'tls', tip: 'SMTP sending (SMTP AUTH) must be enabled for this mailbox in the Microsoft 365 admin center.' },
    zoho:     { host: 'smtp.zoho.com', port: 587, enc: 'tls', tip: 'If your account is in another region use that host, e.g. smtp.zoho.eu or smtp.zoho.in.' },
    brevo:    { host: 'smtp-relay.brevo.com', port: 587, enc: 'tls', tip: 'Use your Brevo login email as username and an SMTP key (not your account password).' },
    mailgun:  { host: 'smtp.mailgun.org', port: 587, enc: 'tls', tip: 'Use the SMTP credentials from your Mailgun domain settings. EU domains use smtp.eu.mailgun.org.' },
    ses:      { host: 'email-smtp.us-east-1.amazonaws.com', port: 587, enc: 'tls', tip: 'Use SES SMTP credentials (not IAM keys). Change the region in the server address if needed.' },
    sendgrid: { host: 'smtp.sendgrid.net', port: 587, enc: 'tls', tip: 'Username is literally <strong>apikey</strong>; the password is your SendGrid API key.' }
  };

  // Show the matching provider for the saved host.
  for (const [key, p] of Object.entries(presets)) {
    if (p.host === host.value.trim()) { preset.value = key; break; }
  }

  function showTip() {
    const p = presets[preset.value];
    presetTip.style.display = p ? 'block' : 'none';
    presetTip.innerHTML = p ? '<i class="bi bi-info-circle me-1"></i>' + p.tip : '';
  }

  preset.addEventListener('change', function () {
    const p = presets[preset.value];
    if (p) {
      host.value = p.host;
      port.value = p.port;
      enc.value = p.enc;
      if (preset.value === 'sendgrid') document.getElementById('mailUsername').value = 'apikey';
      markDirty();
    }
    showTip();
    checkPort();
  });

  // Keep port in step with the chosen security when it is still a standard port.
  const standardPorts = { tls: 587, ssl: 465, none: 25 };
  enc.addEventListener('change', function () {
    if (['587', '465', '25', ''].includes(port.value.trim())) port.value = standardPorts[enc.value];
    checkPort();
  });
  port.addEventListener('input', checkPort);

  function checkPort() {
    const hint = document.getElementById('portHint');
    const p = parseInt(port.value, 10);
    let msg = '';
    if (p === 465 && enc.value === 'tls') msg = 'Port 465 normally uses SSL, not TLS.';
    else if (p === 587 && enc.value === 'ssl') msg = 'Port 587 normally uses TLS, not SSL.';
    else if (enc.value === 'none') msg = 'Without security your password is sent unencrypted. Use only on a trusted network.';
    hint.style.display = msg ? 'block' : 'none';
    hint.querySelector('span').textContent = msg;
  }

  // Show SMTP-only sections only when SMTP is selected, and renumber steps.
  function syncDriver() {
    const isSmtp = form.querySelector('input[name="mail_driver"]:checked')?.value === 'smtp';
    document.querySelectorAll('[data-smtp-only]').forEach(el => el.style.display = isSmtp ? '' : 'none');
    document.querySelectorAll('[data-step-num]').forEach((el, i) => el.textContent = (isSmtp ? 3 : 2) + i);
  }
  form.querySelectorAll('input[name="mail_driver"]').forEach(r => r.addEventListener('change', syncDriver));

  // Password show/hide
  document.getElementById('togglePassword').addEventListener('click', function () {
    const pw = document.getElementById('mailPassword');
    const show = pw.type === 'password';
    pw.type = show ? 'text' : 'password';
    this.innerHTML = show ? '<i class="bi bi-eye-slash"></i>' : '<i class="bi bi-eye"></i>';
    this.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
  });

  // Unsaved-changes tracking
  let dirty = false;
  function markDirty() {
    if (dirty) return;
    dirty = true;
    const note = document.getElementById('dirtyNote');
    note.textContent = 'You have unsaved changes.';
    note.className = 'small text-warning fw-semibold';
    document.getElementById('unsavedTestWarn').style.display = 'block';
  }
  form.addEventListener('input', markDirty);
  form.addEventListener('change', markDirty);
  form.addEventListener('submit', () => { dirty = false; });
  window.addEventListener('beforeunload', e => { if (dirty) { e.preventDefault(); e.returnValue = ''; } });

  // Test email
  document.getElementById('btnSendTest').addEventListener('click', function () {
    const btn = this;
    const recipient = document.getElementById('testRecipient').value.trim();
    const resBox = document.getElementById('testResultBox');
    const debugCont = document.getElementById('debugLogContainer');
    const debugText = document.getElementById('debugLogText');
    const btnLabel = '<i class="bi bi-send me-1"></i> Send test email';

    function result(type, title, detail) {
      resBox.style.display = 'block';
      resBox.className = 'alert alert-' + type + ' py-2 small mb-0';
      resBox.replaceChildren();
      const strong = document.createElement('strong');
      strong.textContent = title;
      resBox.appendChild(strong);
      if (detail) {
        const div = document.createElement('div');
        div.className = 'mt-1';
        div.textContent = detail;
        resBox.appendChild(div);
      }
    }

    if (!recipient) { result('warning', 'Enter an email address to send the test to.'); return; }

    btn.disabled = true;
    btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Sending...';
    resBox.style.display = 'none';
    debugCont.style.display = 'none';

    const formData = new FormData();
    formData.append('_csrf', <?= json_encode(csrf_token()) ?>);
    formData.append('action', 'send_test_email');
    formData.append('recipient', recipient);

    fetch('mail_settings.php', { method: 'POST', body: formData })
      .then(r => r.json())
      .then(data => {
        if (data.ok) {
          result('success', 'Test email sent! Check the inbox (and spam folder) of ' + recipient + '.',
            data.mail_enabled === false ? 'Note: "Send emails" is OFF, so customers still won\'t get emails. Turn it on and save.' : '');
        } else {
          result('danger', 'The test email could not be sent.', data.error || 'Unknown error');
        }
        if (data.debug) {
          debugText.textContent = data.debug;
          debugCont.style.display = 'block';
        }
      })
      .catch(err => result('danger', 'Network error while sending the test.', String(err)))
      .finally(() => { btn.disabled = false; btn.innerHTML = btnLabel; });
  });

  showTip();
  checkPort();
  syncDriver();
})();
</script>

<?php include __DIR__ . '/includes/footer.php'; ?>
