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

$showPageTitle = false; // page renders its own heading block

include __DIR__ . '/includes/header.php';
?>

<div class="mb-3">
  <h3 class="mb-1">Mail System</h3>
  <p class="text-muted small mb-0">Connect your email provider and check that order emails reach your customers.</p>
</div>

<?php include __DIR__ . '/includes/mail_nav.php'; ?>

<?php if (defined('APP_KEY') && APP_KEY === 'CHANGE_ME_TO_64_RANDOM_CHARS'): ?>
  <div class="alert alert-danger mb-4">
    <i class="bi bi-shield-exclamation me-1"></i>
    <strong>Security Alert:</strong> <code>APP_KEY</code> is set to the default placeholder. Please update <code>.env</code> or <code>config/config.php</code> to secure encrypted mail credentials.
  </div>
<?php endif; ?>

<!-- Status row: master switch, counts, actions -->
<div class="card shadow-sm border-0 mb-4">
  <div class="card-body d-flex flex-wrap align-items-center gap-3">
    <div class="form-check form-switch fs-5 mb-0 me-1">
      <input class="form-check-input" type="checkbox" role="switch" form="mailSettingsForm"
             name="mail_enabled" value="1" <?= $cfg['enabled'] ? 'checked' : '' ?> id="mailEnabledToggle">
    </div>
    <div class="me-auto">
      <label class="fw-bold mb-0" for="mailEnabledToggle">
        <?= $cfg['enabled'] ? 'Emails are ON' : 'Emails are OFF' ?>
      </label>
      <div class="small text-muted">
        <?= $cfg['enabled']
            ? 'Customers receive order emails.'
            : 'Customers are not receiving order emails. Switch on and save.' ?>
      </div>
    </div>

    <div class="small text-muted">
      <a href="<?= e(admin_url('mail_queue.php?status=pending')) ?>" class="text-reset me-3"><strong><?= number_format($queueStats['pending']) ?></strong> waiting</a>
      <a href="<?= e(admin_url('mail_queue.php?status=failed')) ?>" class="me-3 <?= $queueStats['failed'] ? 'text-danger' : 'text-reset' ?>"><strong><?= number_format($queueStats['failed']) ?></strong> failed</a>
      Last sent: <strong><?= $lastSent ? e(date('M j, g:i a', strtotime($lastSent))) : 'never' ?></strong>
    </div>

    <?php if ($cfg['enabled'] && $queueStats['pending'] > 0): ?>
      <form method="post" class="mb-0">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="process_queue_now">
        <button type="submit" class="btn btn-outline-secondary btn-sm">
          <i class="bi bi-arrow-repeat me-1"></i> Send waiting now
        </button>
      </form>
    <?php endif; ?>

    <button type="button" class="btn btn-primary btn-sm" data-bs-toggle="modal" data-bs-target="#testMailModal">
      <i class="bi bi-send-check me-1"></i> Send test email
    </button>
  </div>
</div>

<!-- Settings: one card, three short tabs -->
<form method="post" id="mailSettingsForm">
  <?= csrf_field() ?>
  <input type="hidden" name="action" value="save_settings">
  <input type="hidden" name="mail_driver" id="mailDriver" value="<?= e($cfg['driver']) ?>">

  <div class="card shadow-sm border-0">
    <div class="card-header bg-white pb-0 border-bottom-0">
      <ul class="nav nav-pills gap-1" role="tablist">
        <li class="nav-item" role="presentation">
          <button class="nav-link active" data-bs-toggle="tab" data-bs-target="#tabConnection" type="button" role="tab">
            <i class="bi bi-plug me-1"></i> Connection
          </button>
        </li>
        <li class="nav-item" role="presentation">
          <button class="nav-link" data-bs-toggle="tab" data-bs-target="#tabSender" type="button" role="tab">
            <i class="bi bi-person-badge me-1"></i> Sender
          </button>
        </li>
        <li class="nav-item" role="presentation">
          <button class="nav-link" data-bs-toggle="tab" data-bs-target="#tabAlerts" type="button" role="tab">
            <i class="bi bi-bell me-1"></i> Alerts
          </button>
        </li>
      </ul>
    </div>

    <div class="card-body tab-content" style="min-height: 260px;">
      <!-- Connection -->
      <div class="tab-pane fade show active" id="tabConnection" role="tabpanel">
        <div class="row g-3">
          <div class="col-md-6">
            <label class="form-label fw-semibold" for="providerSelect">Email provider</label>
            <select id="providerSelect" class="form-select">
              <optgroup label="SMTP providers">
                <option value="gmail">Gmail / Google Workspace</option>
                <option value="outlook">Outlook / Microsoft 365</option>
                <option value="zoho">Zoho Mail</option>
                <option value="brevo">Brevo (Sendinblue)</option>
                <option value="mailgun">Mailgun</option>
                <option value="ses">Amazon SES</option>
                <option value="sendgrid">SendGrid</option>
                <option value="smtp">Other SMTP server</option>
              </optgroup>
              <optgroup label="Other">
                <option value="phpmail">This server (PHP mail)</option>
                <option value="log">Testing only — don't send, just log</option>
              </optgroup>
            </select>
            <div id="providerTip" class="form-text"></div>
          </div>
        </div>

        <div data-smtp-only class="row g-3 mt-0">
          <div class="col-md-6">
            <label class="form-label fw-semibold" for="mailUsername">Username</label>
            <input type="text" name="mail_username" id="mailUsername" class="form-control" value="<?= e($cfg['username']) ?>" placeholder="e.g. orders@yourstore.com" autocomplete="off">
          </div>
          <div class="col-md-6">
            <label class="form-label fw-semibold" for="mailPassword">Password</label>
            <div class="input-group">
              <input type="password" name="mail_password" id="mailPassword" class="form-control" autocomplete="new-password"
                     placeholder="<?= !empty($cfg['password']) ? '•••••••• saved — leave empty to keep' : 'Password or App Password' ?>">
              <button class="btn btn-outline-secondary" type="button" id="togglePassword" aria-label="Show password">
                <i class="bi bi-eye"></i>
              </button>
            </div>
          </div>

          <!-- Server details: summary for known providers, editable for custom -->
          <div class="col-12">
            <div id="serverSummary" class="small text-muted">
              <i class="bi bi-hdd-network me-1"></i> Server: <strong id="serverSummaryText"></strong>
              <a href="#" id="editServer" class="ms-2">Change</a>
            </div>
            <div id="serverFields" class="row g-3">
              <div class="col-md-6">
                <label class="form-label fw-semibold" for="mailHost">Server address</label>
                <input type="text" name="mail_host" id="mailHost" class="form-control" value="<?= e($cfg['host']) ?>" placeholder="e.g. smtp.example.com">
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
              <div class="col-12 mt-1">
                <div id="portHint" class="form-text text-warning" style="display:none;"><i class="bi bi-exclamation-triangle"></i> <span></span></div>
              </div>
            </div>
          </div>
        </div>
      </div>

      <!-- Sender -->
      <div class="tab-pane fade" id="tabSender" role="tabpanel">
        <div class="row g-3">
          <div class="col-md-6">
            <label class="form-label fw-semibold" for="mailFromName">Sender name</label>
            <input type="text" name="mail_from_name" id="mailFromName" class="form-control" value="<?= e($cfg['from_name']) ?>" placeholder="Your Store Name">
          </div>
          <div class="col-md-6">
            <label class="form-label fw-semibold" for="mailFromEmail">Sender email</label>
            <input type="email" name="mail_from_email" id="mailFromEmail" class="form-control" value="<?= e($cfg['from_email']) ?>" placeholder="orders@yourstore.com">
            <div class="form-text">Usually the same as your provider username.</div>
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

      <!-- Alerts -->
      <div class="tab-pane fade" id="tabAlerts" role="tabpanel">
        <div class="row g-3">
          <div class="col-md-6">
            <label class="form-label fw-semibold" for="adminRecipients">Staff emails</label>
            <input type="text" name="mail_admin_recipients" id="adminRecipients" class="form-control" value="<?= e($cfg['admin_recipients']) ?>" placeholder="admin@store.com, manager@store.com">
            <div class="form-text">Separate multiple addresses with commas.</div>
          </div>
          <div class="col-md-6">
            <label class="form-label fw-semibold d-block">Email staff when…</label>
            <div class="form-check form-switch">
              <input class="form-check-input" type="checkbox" role="switch" name="mail_admin_notify" value="1" <?= $cfg['admin_notify'] ? 'checked' : '' ?> id="adminNotifyToggle">
              <label class="form-check-label" for="adminNotifyToggle">a new order arrives</label>
            </div>
            <div class="form-check form-switch">
              <input class="form-check-input" type="checkbox" role="switch" name="mail_notify_low_stock" value="1" <?= $cfg['notify_low_stock'] ? 'checked' : '' ?> id="lowStockToggle">
              <label class="form-check-label" for="lowStockToggle">a product is running low</label>
            </div>
          </div>
        </div>

        <a class="d-inline-block mt-3 small text-decoration-none" data-bs-toggle="collapse" href="#advancedMail" role="button" aria-expanded="false" aria-controls="advancedMail">
          <i class="bi bi-gear me-1"></i> Advanced
        </a>
        <div class="collapse" id="advancedMail">
          <div class="row g-3 mt-0">
            <div class="col-md-4">
              <label class="form-label fw-semibold" for="mailSendMode">Delivery</label>
              <select name="mail_send_mode" id="mailSendMode" class="form-select">
                <option value="instant" <?= $cfg['send_mode'] !== 'queue' ? 'selected' : '' ?>>Right away (recommended)</option>
                <option value="queue" <?= $cfg['send_mode'] === 'queue' ? 'selected' : '' ?>>Background queue (needs cron job)</option>
              </select>
            </div>
            <div class="col-md-4">
              <label class="form-label fw-semibold" for="mailTimeout">Timeout (seconds)</label>
              <input type="number" name="mail_timeout" id="mailTimeout" class="form-control" min="2" max="8" value="<?= e($cfg['timeout']) ?>">
            </div>
            <div class="col-md-4">
              <label class="form-label fw-semibold" for="mailAttempts">Retries for failed emails</label>
              <input type="number" name="mail_max_attempts" id="mailAttempts" class="form-control" min="1" max="10" value="<?= e($cfg['max_attempts']) ?>">
            </div>
          </div>
        </div>
      </div>
    </div>

    <div class="card-footer bg-white d-flex justify-content-between align-items-center">
      <span id="dirtyNote" class="small text-muted">All changes saved.</span>
      <button type="submit" class="btn btn-primary px-4">
        <i class="bi bi-save me-1"></i> Save
      </button>
    </div>
  </div>
</form>

<!-- Test email modal -->
<div class="modal fade" id="testMailModal" tabindex="-1" aria-labelledby="testMailTitle" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title" id="testMailTitle"><i class="bi bi-send-check text-primary me-2"></i> Send test email</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body">
        <div id="unsavedTestWarn" class="alert alert-warning small py-2" style="display:none;">
          You have unsaved changes. The test uses your <strong>saved</strong> settings — save first.
        </div>
        <label class="form-label small fw-semibold" for="testRecipient">Send to</label>
        <input type="email" id="testRecipient" class="form-control" value="<?= e($currentUserEmail) ?>" placeholder="you@example.com" required>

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
      <div class="modal-footer">
        <button type="button" class="btn btn-light" data-bs-dismiss="modal">Close</button>
        <button type="button" id="btnSendTest" class="btn btn-primary">
          <i class="bi bi-send me-1"></i> Send
        </button>
      </div>
    </div>
  </div>
</div>

<script>
(function () {
  const form = document.getElementById('mailSettingsForm');
  const driver = document.getElementById('mailDriver');
  const provider = document.getElementById('providerSelect');
  const tip = document.getElementById('providerTip');
  const host = document.getElementById('mailHost');
  const port = document.getElementById('mailPort');
  const enc = document.getElementById('mailEnc');
  const serverSummary = document.getElementById('serverSummary');
  const serverFields = document.getElementById('serverFields');

  const presets = {
    gmail:    { host: 'smtp.gmail.com', port: 587, enc: 'tls', tip: 'Use an <strong>App Password</strong> (Google Account → Security → App passwords), not your normal password.' },
    outlook:  { host: 'smtp.office365.com', port: 587, enc: 'tls', tip: 'SMTP sending must be enabled for this mailbox in Microsoft 365 admin.' },
    zoho:     { host: 'smtp.zoho.com', port: 587, enc: 'tls', tip: 'Outside the US? Change the server to smtp.zoho.eu / smtp.zoho.in.' },
    brevo:    { host: 'smtp-relay.brevo.com', port: 587, enc: 'tls', tip: 'Password is your Brevo <strong>SMTP key</strong>, not your account password.' },
    mailgun:  { host: 'smtp.mailgun.org', port: 587, enc: 'tls', tip: 'Use the SMTP login from your Mailgun domain settings.' },
    ses:      { host: 'email-smtp.us-east-1.amazonaws.com', port: 587, enc: 'tls', tip: 'Use SES SMTP credentials. Change the region in the server if needed.' },
    sendgrid: { host: 'smtp.sendgrid.net', port: 587, enc: 'tls', tip: 'Username is <strong>apikey</strong>; password is your SendGrid API key.' }
  };
  const otherTips = {
    smtp: 'Enter the server details from your email provider.',
    phpmail: 'Uses this server\'s built-in mail agent. Emails may land in spam.',
    log: 'Emails are written to the log and <strong>not delivered</strong>. Use only for testing.'
  };

  // Pick the provider that matches what is saved.
  if (driver.value !== 'smtp') {
    provider.value = driver.value;
  } else {
    provider.value = Object.keys(presets).find(k => presets[k].host === host.value.trim()) || 'smtp';
  }

  function render() {
    const p = presets[provider.value];
    const isSmtp = !!p || provider.value === 'smtp';
    driver.value = isSmtp ? 'smtp' : provider.value;
    document.querySelectorAll('[data-smtp-only]').forEach(el => el.style.display = isSmtp ? '' : 'none');
    tip.innerHTML = p ? p.tip : (otherTips[provider.value] || '');
    // Known provider: show a one-line summary; custom: show the fields.
    const showFields = provider.value === 'smtp' || !p || serverFields.dataset.forced === '1';
    serverFields.style.display = showFields ? '' : 'none';
    serverSummary.style.display = showFields ? 'none' : '';
    document.getElementById('serverSummaryText').textContent = host.value + ':' + port.value + ' (' + enc.value.toUpperCase() + ')';
    checkPort();
  }

  provider.addEventListener('change', function () {
    const p = presets[provider.value];
    if (p) {
      host.value = p.host;
      port.value = p.port;
      enc.value = p.enc;
      if (provider.value === 'sendgrid') document.getElementById('mailUsername').value = 'apikey';
    }
    serverFields.dataset.forced = '';
    render();
  });

  document.getElementById('editServer').addEventListener('click', function (e) {
    e.preventDefault();
    serverFields.dataset.forced = '1';
    render();
    host.focus();
  });

  // Keep port in step with security while it is still a standard port.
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
    else if (enc.value === 'none') msg = 'Without security your password is sent unencrypted.';
    hint.style.display = msg ? 'block' : 'none';
    hint.querySelector('span').textContent = msg;
  }

  // Password show/hide
  document.getElementById('togglePassword').addEventListener('click', function () {
    const pw = document.getElementById('mailPassword');
    const show = pw.type === 'password';
    pw.type = show ? 'text' : 'password';
    this.innerHTML = show ? '<i class="bi bi-eye-slash"></i>' : '<i class="bi bi-eye"></i>';
    this.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
  });

  // If a field in a hidden tab is invalid, open that tab so the browser can show the message.
  form.addEventListener('invalid', function (e) {
    const pane = e.target.closest('.tab-pane');
    if (pane && !pane.classList.contains('active')) {
      bootstrap.Tab.getOrCreateInstance(document.querySelector('[data-bs-target="#' + pane.id + '"]')).show();
    }
  }, true);

  // Unsaved-changes tracking (the master switch lives outside the form but belongs to it).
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
  document.getElementById('mailEnabledToggle').addEventListener('change', markDirty);
  form.addEventListener('submit', () => { dirty = false; });
  window.addEventListener('beforeunload', e => { if (dirty) { e.preventDefault(); e.returnValue = ''; } });

  // Test email
  document.getElementById('btnSendTest').addEventListener('click', function () {
    const btn = this;
    const recipient = document.getElementById('testRecipient').value.trim();
    const resBox = document.getElementById('testResultBox');
    const debugCont = document.getElementById('debugLogContainer');
    const debugText = document.getElementById('debugLogText');
    const btnLabel = '<i class="bi bi-send me-1"></i> Send';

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
            data.mail_enabled === false ? 'Note: emails are OFF, so customers still won\'t get emails. Switch on and save.' : '');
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

  render();
})();
</script>

<?php include __DIR__ . '/includes/footer.php'; ?>
