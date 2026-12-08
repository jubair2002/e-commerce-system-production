<?php
/**
 * Top of every authenticated Seller Portal page.
 */

declare(strict_types=1);

require_once __DIR__ . '/auth.php';
$sellerUser = vendor_require_login();

$pageTitle = $pageTitle ?? t('dashboard.title');
$siteName  = setting('site_name', APP_NAME);
$themeCookie = $_COOKIE['theme'] ?? 'light';
if (!in_array($themeCookie, ['light', 'dark'], true)) {
    $themeCookie = 'light';
}
?>
<!doctype html>
<html lang="en" data-bs-theme="<?= e($themeCookie) ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($pageTitle) ?> · <?= e(t('app.brand')) ?> · <?= e($siteName) ?></title>
<link rel="stylesheet" href="<?= e(url('assets/vendor/bootstrap/bootstrap.min.css')) ?>">
<link rel="stylesheet" href="<?= e(url('assets/vendor/bootstrap-icons/bootstrap-icons.min.css')) ?>">
<link rel="stylesheet" href="<?= e(url('assets/css/style.css')) ?>?v=<?= filemtime(__DIR__ . '/../../assets/css/style.css') ?>">
</head>
<body class="layout-fixed sidebar-expand-lg bg-body-tertiary">
<div class="app-wrapper app">

  <?php include __DIR__ . '/sidebar.php'; ?>
  <div class="sidebar-backdrop" id="sidebarBackdrop" aria-hidden="true"></div>

  <main class="app-main">
    <nav class="app-header navbar navbar-expand bg-body border-bottom sticky-top">
      <div class="container-fluid">
        <ul class="navbar-nav align-items-center">
          <li class="nav-item">
            <a class="nav-link px-2" id="sidebarToggle" href="#" role="button" title="Toggle Sidebar">
              <i class="bi bi-list fs-5"></i>
            </a>
          </li>
          <li class="nav-item d-none d-md-block">
            <a href="<?= e(vendor_url('index.php')) ?>" class="nav-link px-3 fw-semibold"><?= e($sellerUser['vendor_name']) ?></a>
          </li>
        </ul>
        <ul class="navbar-nav ms-auto align-items-center gap-2">
          <li class="nav-item dropdown">
            <a class="nav-link dropdown-toggle d-flex align-items-center gap-2" data-bs-toggle="dropdown" href="#" role="button" aria-expanded="false">
              <i class="bi bi-person-circle fs-5"></i>
              <span class="d-none d-md-inline"><?= e($sellerUser['name']) ?></span>
              <span class="badge text-bg-secondary"><?= e($sellerUser['role']) ?></span>
            </a>
            <ul class="dropdown-menu dropdown-menu-end">
              <li><span class="dropdown-item-text small text-muted"><?= e($sellerUser['email']) ?></span></li>
              <li><hr class="dropdown-divider"></li>
              <li>
                <a class="dropdown-item text-danger" href="<?= e(vendor_url('logout.php')) ?>">
                  <i class="bi bi-box-arrow-right me-2"></i><?= e(t('common.logout')) ?>
                </a>
              </li>
            </ul>
          </li>
        </ul>
      </div>
    </nav>

    <div class="app-content pt-3">
      <div class="container-fluid">
        <?php if (function_exists('render_flashes')) render_flashes(); ?>
