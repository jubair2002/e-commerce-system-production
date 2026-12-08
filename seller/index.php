<?php
/**
 * Seller Portal Dashboard (placeholder until V8).
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';
$pageTitle = t('dashboard.title');
require_once __DIR__ . '/includes/header.php';
?>
<div class="row g-3">
  <div class="col-12">
    <div class="card border-0 shadow-sm">
      <div class="card-body p-4">
        <h1 class="h4 mb-2"><?= e(t('dashboard.title')) ?></h1>
        <p class="mb-1"><?= e(t('dashboard.welcome')) ?></p>
        <p class="text-muted small mb-0"><?= e(t('dashboard.empty_hint')) ?></p>
      </div>
    </div>
  </div>
</div>
<?php require_once __DIR__ . '/includes/footer.php'; ?>
