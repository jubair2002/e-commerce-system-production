<?php
/**
 * Shared tab navigation for the Mail System pages (settings, templates, queue).
 * Optional: $mailNavQueueCount (int) shows a badge on the Queue tab.
 */
$mailNavCurrent = basename($_SERVER['SCRIPT_NAME'] ?? '');
$mailNavTabs = [
    'mail_settings.php'  => ['bi-sliders', 'Setup'],
    'mail_templates.php' => ['bi-file-earmark-text', 'Email Templates'],
    'mail_queue.php'     => ['bi-list-columns-reverse', 'Delivery Queue'],
];
?>
<ul class="nav nav-tabs mb-4">
  <?php foreach ($mailNavTabs as $file => [$icon, $label]): ?>
    <li class="nav-item">
      <a class="nav-link <?= $mailNavCurrent === $file ? 'active fw-semibold' : '' ?>"
         <?= $mailNavCurrent === $file ? 'aria-current="page"' : '' ?>
         href="<?= e(admin_url($file)) ?>">
        <i class="bi <?= $icon ?> me-1"></i> <?= $label ?>
        <?php if ($file === 'mail_queue.php' && !empty($mailNavQueueCount)): ?>
          <span class="badge rounded-pill text-bg-warning ms-1"><?= (int)$mailNavQueueCount ?></span>
        <?php endif; ?>
      </a>
    </li>
  <?php endforeach; ?>
</ul>
