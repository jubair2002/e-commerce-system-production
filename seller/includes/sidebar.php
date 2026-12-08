<?php
/**
 * Seller Portal Sidebar.
 */

declare(strict_types=1);

$current = basename($_SERVER['PHP_SELF'] ?? 'index.php');
$isOwner = vendor_is_owner();
?>
<aside class="app-sidebar sidebar-dark-primary shadow" id="sidebar" data-bs-theme="dark">
  <div class="sidebar-brand">
    <a href="<?= e(vendor_url('index.php')) ?>" class="brand-link text-decoration-none d-flex align-items-center">
      <div class="brand-image-box me-2 d-inline-flex align-items-center justify-content-center">
        <i class="bi bi-shop-window fs-5 text-primary"></i>
      </div>
      <span class="brand-text fw-semibold text-white text-truncate" style="max-width: 190px;"><?= e(t('app.brand')) ?></span>
    </a>
  </div>

  <div class="sidebar-wrapper">
    <nav class="mt-2">
      <ul class="nav sidebar-menu flex-column" role="menu">
        <li class="nav-header"><?= e(t('nav.main')) ?></li>
        <li class="nav-item">
          <a href="<?= e(vendor_url('index.php')) ?>" class="nav-link <?= $current === 'index.php' ? 'active' : '' ?>">
            <i class="nav-icon bi bi-speedometer2"></i>
            <p><?= e(t('nav.dashboard')) ?></p>
          </a>
        </li>
        <?php if (is_file(__DIR__ . '/../products.php')): ?>
        <li class="nav-item">
          <a href="<?= e(vendor_url('products.php')) ?>" class="nav-link <?= in_array($current, ['products.php', 'product_form.php'], true) ? 'active' : '' ?>">
            <i class="nav-icon bi bi-box-seam"></i>
            <p><?= e(t('nav.products')) ?></p>
          </a>
        </li>
        <?php endif; ?>
        <?php if (is_file(__DIR__ . '/../stock.php')): ?>
        <li class="nav-item">
          <a href="<?= e(vendor_url('stock.php')) ?>" class="nav-link <?= $current === 'stock.php' ? 'active' : '' ?>">
            <i class="nav-icon bi bi-boxes"></i>
            <p><?= e(t('nav.stock')) ?></p>
          </a>
        </li>
        <?php endif; ?>
        <?php if (is_file(__DIR__ . '/../orders.php')): ?>
        <li class="nav-item">
          <a href="<?= e(vendor_url('orders.php')) ?>" class="nav-link <?= in_array($current, ['orders.php', 'order_view.php'], true) ? 'active' : '' ?>">
            <i class="nav-icon bi bi-bag-check"></i>
            <p><?= e(t('nav.orders')) ?></p>
          </a>
        </li>
        <?php endif; ?>
        <?php if ($isOwner && is_file(__DIR__ . '/../earnings.php')): ?>
        <li class="nav-item">
          <a href="<?= e(vendor_url('earnings.php')) ?>" class="nav-link <?= $current === 'earnings.php' ? 'active' : '' ?>">
            <i class="nav-icon bi bi-wallet2"></i>
            <p><?= e(t('nav.earnings')) ?></p>
          </a>
        </li>
        <?php endif; ?>
        <?php if ($isOwner && is_file(__DIR__ . '/../staff.php')): ?>
        <li class="nav-item">
          <a href="<?= e(vendor_url('staff.php')) ?>" class="nav-link <?= $current === 'staff.php' ? 'active' : '' ?>">
            <i class="nav-icon bi bi-people"></i>
            <p><?= e(t('nav.staff')) ?></p>
          </a>
        </li>
        <?php endif; ?>
        <?php if ($isOwner && is_file(__DIR__ . '/../profile.php')): ?>
        <li class="nav-item">
          <a href="<?= e(vendor_url('profile.php')) ?>" class="nav-link <?= $current === 'profile.php' ? 'active' : '' ?>">
            <i class="nav-icon bi bi-gear"></i>
            <p><?= e(t('nav.profile')) ?></p>
          </a>
        </li>
        <?php endif; ?>
      </ul>
    </nav>
  </div>
</aside>
