
<?php
/**
 * Sidebar navigation. Highlights the current page using $_SERVER['PHP_SELF'].
 * Checks granular permissions for each module.
 */
$current = basename($_SERVER['PHP_SELF'] ?? '');

$canSeeEcommerce = has_permission(
    'analytics.view', 'orders.view', 'orders.manage',
    'customers.view', 'customers.manage',
    'products.view', 'products.create', 'products.edit',
    'recycle_bin.view', 'recycle_bin.restore', 'recycle_bin.purge',
    'research.view', 'research.manage', 'research.delete',
    'sync.view', 'sync.manage', 'sync.approve',
    'sourcing.view', 'sourcing.manage',
    'shipments.view', 'shipments.manage',
    'finance.view', 'finance.manage',
    'inventory.view', 'inventory.manage',
    'categories.manage', 'banners.manage',
    'reviews.view', 'reviews.manage'
) || has_role('admin', 'editor');

$canSeeContent = has_permission(
    'pages.manage', 'messages.manage', 'subscribers.manage'
) || has_role('admin', 'editor');

$canSeeConfig = has_permission(
    'users.view', 'users.manage', 'settings.general', 'settings.storage',
    'mail.manage'
) || has_role('admin');
?>
<aside class="app-sidebar sidebar-dark-primary shadow" id="sidebar" data-bs-theme="dark">
  <div class="sidebar-brand">
    <a href="<?= e(admin_url('dashboard.php')) ?>" class="brand-link text-decoration-none d-flex align-items-center">
      <div class="brand-image-box me-2 d-inline-flex align-items-center justify-content-center">
        <i class="bi bi-shield-check fs-5 text-primary"></i>
      </div>
      <span class="brand-text fw-semibold text-white text-truncate" style="max-width: 190px;" title="<?= e(setting('site_name', APP_NAME)) ?>"><?= e(setting('site_name', APP_NAME)) ?></span>
    </a>
  </div>

  <div class="sidebar-wrapper">
    <nav class="mt-2">
      <ul class="nav sidebar-menu flex-column" data-lte-toggle="treeview" role="menu" data-accordion="false">
        <li class="nav-header">MAIN</li>

        <li class="nav-item">
          <a href="<?= e(admin_url('dashboard.php')) ?>"
             class="nav-link <?= active_if($current === 'dashboard.php') ?>">
            <i class="nav-icon bi bi-speedometer2"></i>
            <p>Dashboard</p>
          </a>
        </li>

        <li class="nav-item">
          <a href="<?= e(storefront_url()) ?>" target="_blank" class="nav-link">
            <i class="nav-icon bi bi-shop"></i>
            <p>View store <i class="bi bi-box-arrow-up-right ms-auto small opacity-50"></i></p>
          </a>
        </li>

        <?php if ($canSeeEcommerce): ?>
          <li class="nav-header">E-COMMERCE</li>

          <?php
            $canSeeVendors = has_permission('vendors.view', 'vendors.manage', 'vendors.commission', 'vendors.payouts', 'vendors.approve') || has_role('admin');
            $isVendorsTreeOpen = in_array($current, [
                'vendors.php', 'vendor_form.php', 'vendor_commissions.php',
                'product_approvals.php', 'vendor_orders.php', 'vendor_payouts.php', 'vendor_reports.php',
            ], true);
          ?>
          <?php if ($canSeeVendors): ?>
            <li class="nav-item">
              <a href="#vendorsSubmenu"
                 data-bs-toggle="collapse"
                 role="button"
                 aria-expanded="<?= $isVendorsTreeOpen ? 'true' : 'false' ?>"
                 aria-controls="vendorsSubmenu"
                 class="nav-link <?= $isVendorsTreeOpen ? 'text-white fw-semibold' : 'collapsed' ?>"
                 style="width: 100%; <?= $isVendorsTreeOpen ? 'background: rgba(255,255,255,0.08);' : '' ?>">
                <i class="nav-icon bi bi-shop-window"></i>
                <p>
                  <span>Vendors</span>
                  <i class="bi bi-chevron-down ms-auto small tree-chevron"></i>
                </p>
              </a>
              <ul class="collapse <?= $isVendorsTreeOpen ? 'show' : '' ?> list-unstyled w-100 m-0 p-0" id="vendorsSubmenu">
                <li class="nav-item">
                  <a href="<?= e(admin_url('vendors.php')) ?>"
                     class="nav-link w-100 <?= active_if($current === 'vendors.php' || $current === 'vendor_form.php') ?>"
                     style="padding-left: 1.85rem;">
                    <i class="nav-icon bi bi-people"></i>
                    <p>All Vendors</p>
                  </a>
                </li>
                <?php if (has_permission('vendors.commission') || has_role('admin')): ?>
                  <li class="nav-item">
                    <a href="<?= e(admin_url('vendor_commissions.php')) ?>"
                       class="nav-link w-100 <?= active_if($current === 'vendor_commissions.php') ?>"
                       style="padding-left: 1.85rem;">
                      <i class="nav-icon bi bi-percent"></i>
                      <p>Commissions</p>
                    </a>
                  </li>
                <?php endif; ?>
                <?php if (has_permission('vendors.approve') || has_role('admin')): ?>
                  <li class="nav-item">
                    <a href="<?= e(admin_url('product_approvals.php')) ?>"
                       class="nav-link w-100 <?= active_if($current === 'product_approvals.php') ?>"
                       style="padding-left: 1.85rem;">
                      <i class="nav-icon bi bi-check2-square"></i>
                      <p>Product Approvals</p>
                    </a>
                  </li>
                <?php endif; ?>
                <li class="nav-item">
                  <a href="<?= e(admin_url('vendor_orders.php')) ?>"
                     class="nav-link w-100 <?= active_if($current === 'vendor_orders.php') ?>"
                     style="padding-left: 1.85rem;">
                    <i class="nav-icon bi bi-box-seam"></i>
                    <p>Vendor Orders</p>
                  </a>
                </li>
                <?php if (has_permission('vendors.payouts') || has_role('admin')): ?>
                  <li class="nav-item">
                    <a href="<?= e(admin_url('vendor_payouts.php')) ?>"
                       class="nav-link w-100 <?= active_if($current === 'vendor_payouts.php') ?>"
                       style="padding-left: 1.85rem;">
                      <i class="nav-icon bi bi-cash-coin"></i>
                      <p>Payouts</p>
                    </a>
                  </li>
                <?php endif; ?>
                <?php if (has_permission('vendors.view', 'analytics.view') || has_role('admin')): ?>
                  <li class="nav-item">
                    <a href="<?= e(admin_url('vendor_reports.php')) ?>"
                       class="nav-link w-100 <?= active_if($current === 'vendor_reports.php') ?>"
                       style="padding-left: 1.85rem;">
                      <i class="nav-icon bi bi-bar-chart-line"></i>
                      <p>Reports</p>
                    </a>
                  </li>
                <?php endif; ?>
              </ul>
            </li>
          <?php endif; ?>

          <?php if (has_permission('analytics.view') || has_role('admin', 'editor')): ?>
            <li class="nav-item">
              <a href="<?= e(admin_url('analytics.php')) ?>"
                 class="nav-link <?= active_if($current === 'analytics.php' || $current === 'analytics_product.php') ?>">
                <i class="nav-icon bi bi-graph-up-arrow"></i>
                <p>Analytics</p>
              </a>
            </li>
          <?php endif; ?>

          <?php if (has_permission('orders.view', 'orders.manage') || has_role('admin', 'editor')): ?>
            <li class="nav-item">
              <a href="<?= e(admin_url('orders.php')) ?>"
                 class="nav-link <?= active_if($current === 'orders.php' || $current === 'order_view.php') ?>">
                <i class="nav-icon bi bi-receipt"></i>
                <p>
                  Orders
                  <?php
                    try {
                      $pendingCount = (int) db()->query(
                        "SELECT COUNT(*) FROM orders WHERE status = 'pending'"
                      )->fetchColumn();
                    } catch (Throwable $e) { $pendingCount = 0; }
                  ?>
                  <?php if ($pendingCount > 0): ?>
                    <span class="badge text-bg-warning ms-auto"><?= $pendingCount ?></span>
                  <?php endif; ?>
                </p>
              </a>
            </li>
            <li class="nav-item">
              <a href="<?= e(admin_url('pre_orders.php')) ?>"
                 class="nav-link <?= active_if($current === 'pre_orders.php' || $current === 'pre_order_view.php') ?>">
                <i class="nav-icon bi bi-clock-history"></i>
                <p>
                  Pre-Orders
                  <?php
                    try {
                      $pendingPreCount = (int) db()->query(
                        "SELECT COUNT(*) FROM orders o WHERE o.status = 'pending' AND EXISTS (SELECT 1 FROM order_items oi JOIN products p ON p.id = oi.product_id WHERE oi.order_id = o.id AND p.is_preorder = 1)"
                      )->fetchColumn();
                    } catch (Throwable $e) { $pendingPreCount = 0; }
                  ?>
                  <?php if ($pendingPreCount > 0): ?>
                    <span class="badge text-bg-info ms-auto"><?= $pendingPreCount ?></span>
                  <?php endif; ?>
                </p>
              </a>
            </li>
          <?php endif; ?>

          <?php if (has_permission('customers.view', 'customers.manage') || has_role('admin', 'editor')): ?>
            <li class="nav-item">
              <a href="<?= e(admin_url('customers.php')) ?>"
                 class="nav-link <?= active_if($current === 'customers.php' || $current === 'customer_view.php') ?>">
                <i class="nav-icon bi bi-people"></i>
                <p>
                  Customers
                  <?php
                    try {
                      $pendingCustCount = (int) db()->query(
                        "SELECT COUNT(*) FROM customers WHERE status = 'pending' AND deleted_at IS NULL"
                      )->fetchColumn();
                    } catch (Throwable $e) { $pendingCustCount = 0; }
                  ?>
                  <?php if ($pendingCustCount > 0): ?>
                    <span class="badge text-bg-warning ms-auto" title="<?= $pendingCustCount ?> pending verification"><?= $pendingCustCount ?></span>
                  <?php endif; ?>
                </p>
              </a>
            </li>
          <?php endif; ?>

          <?php
            $canSeeProducts = has_permission('products.view', 'products.create', 'products.edit') || has_role('admin', 'editor');
            $canSeeValidation = has_permission('analytics.view') || has_role('admin', 'editor');
            $canSeeRecycleBin = has_permission('recycle_bin.view', 'recycle_bin.restore', 'recycle_bin.purge') || has_role('admin');
            $canSeeSync = has_permission('sync.view', 'sync.manage', 'sync.approve') || has_role('admin');
            $isProductsTreeOpen = in_array($current, ['products.php', 'product_form.php', 'product_import.php', 'product_validation.php', 'recycle_bin.php', 'product_sync.php'], true);
          ?>
          <?php if ($canSeeProducts || $canSeeValidation || $canSeeRecycleBin || $canSeeSync): ?>
            <li class="nav-item">
              <a href="#productsSubmenu"
                 data-bs-toggle="collapse"
                 role="button"
                 aria-expanded="<?= $isProductsTreeOpen ? 'true' : 'false' ?>"
                 aria-controls="productsSubmenu"
                 class="nav-link <?= $isProductsTreeOpen ? 'text-white fw-semibold' : 'collapsed' ?>"
                 style="width: 100%; <?= $isProductsTreeOpen ? 'background: rgba(255,255,255,0.08);' : '' ?>">
                <i class="nav-icon bi bi-box-seam"></i>
                <p>
                  <span>Products</span>
                  <i class="bi bi-chevron-down ms-auto small tree-chevron"></i>
                </p>
              </a>
              <ul class="collapse <?= $isProductsTreeOpen ? 'show' : '' ?> list-unstyled w-100 m-0 p-0" id="productsSubmenu">
                <?php if ($canSeeProducts): ?>
                  <li class="nav-item">
                    <a href="<?= e(admin_url('products.php')) ?>"
                       class="nav-link w-100 <?= active_if($current === 'products.php' || $current === 'product_form.php' || $current === 'product_import.php') ?>"
                       style="padding-left: 1.85rem;">
                      <i class="nav-icon bi bi-list-ul"></i>
                      <p>All Products</p>
                    </a>
                  </li>
                <?php endif; ?>
                <?php if ($canSeeSync): ?>
                  <li class="nav-item">
                    <a href="<?= e(admin_url('product_sync.php')) ?>"
                       class="nav-link w-100 <?= active_if($current === 'product_sync.php') ?>"
                       style="padding-left: 1.85rem;">
                      <i class="nav-icon bi bi-file-earmark-spreadsheet"></i>
                      <p>Google Sheets Sync</p>
                    </a>
                  </li>
                <?php endif; ?>

                <?php if ($canSeeValidation): ?>
                  <li class="nav-item">
                    <a href="<?= e(admin_url('product_validation.php')) ?>"
                       class="nav-link w-100 <?= active_if($current === 'product_validation.php') ?>"
                       style="padding-left: 1.85rem;">
                      <i class="nav-icon bi bi-clipboard2-data"></i>
                      <p>Product Validation</p>
                    </a>
                  </li>
                <?php endif; ?>

                <?php if ($canSeeRecycleBin): ?>
                  <li class="nav-item">
                    <a href="<?= e(admin_url('recycle_bin.php')) ?>"
                       class="nav-link w-100 <?= active_if($current === 'recycle_bin.php') ?>"
                       style="padding-left: 1.85rem;">
                      <i class="nav-icon bi bi-trash3"></i>
                      <p>
                        <span>Recycle Bin</span>
                        <?php $rbCount = function_exists('product_recycle_bin_count') ? product_recycle_bin_count() : 0; ?>
                        <?php if ($rbCount > 0): ?>
                          <span class="badge text-bg-secondary ms-auto"><?= $rbCount ?></span>
                        <?php endif; ?>
                      </p>
                    </a>
                  </li>
                <?php endif; ?>
              </ul>
            </li>
            <style>
              .sidebar-menu .tree-chevron { transition: transform 0.2s ease; }
              .sidebar-menu .nav-link.collapsed .tree-chevron { transform: rotate(-90deg); }
            </style>
          <?php endif; ?>

          <?php
            $canSeeResearch = has_permission('research.view', 'research.manage', 'research.delete') || has_role('admin', 'editor');
            $isResearchTreeOpen = in_array($current, ['research_dashboard.php', 'research.php', 'research_form.php', 'research_view.php'], true);
          ?>
          <?php if ($canSeeResearch): ?>
            <?php $rcCounts = function_exists('research_status_counts') ? research_status_counts() : ['total' => 0, 'shortlisted' => 0, 'approved' => 0]; ?>
            <li class="nav-item">
              <a href="#researchSubmenu"
                 data-bs-toggle="collapse"
                 role="button"
                 aria-expanded="<?= $isResearchTreeOpen ? 'true' : 'false' ?>"
                 aria-controls="researchSubmenu"
                 class="nav-link <?= $isResearchTreeOpen ? 'text-white fw-semibold' : 'collapsed' ?>"
                 style="width: 100%; <?= $isResearchTreeOpen ? 'background: rgba(255,255,255,0.08);' : '' ?>">
                <i class="nav-icon bi bi-binoculars"></i>
                <p>
                  <span>Product Research</span>
                  <i class="bi bi-chevron-down ms-auto small tree-chevron"></i>
                </p>
              </a>
              <ul class="collapse <?= $isResearchTreeOpen ? 'show' : '' ?> list-unstyled w-100 m-0 p-0" id="researchSubmenu">
                <li class="nav-item">
                  <a href="<?= e(admin_url('research_dashboard.php')) ?>"
                     class="nav-link w-100 <?= active_if($current === 'research_dashboard.php') ?>"
                     style="padding-left: 1.85rem;">
                    <i class="nav-icon bi bi-grid"></i>
                    <p>Research Dashboard</p>
                  </a>
                </li>
                <li class="nav-item">
                  <a href="<?= e(admin_url('research.php')) ?>"
                     class="nav-link w-100 <?= active_if($current === 'research.php' && empty($_GET['status'])) ?>"
                     style="padding-left: 1.85rem;">
                    <i class="nav-icon bi bi-journal-text"></i>
                    <p>
                      <span>All Research</span>
                      <?php if (($rcCounts['total'] ?? 0) > 0): ?>
                        <span class="badge text-bg-secondary ms-auto"><?= (int)$rcCounts['total'] ?></span>
                      <?php endif; ?>
                    </p>
                  </a>
                </li>
                <?php if (has_permission('research.manage') || has_role('admin', 'editor')): ?>
                  <li class="nav-item">
                    <a href="<?= e(admin_url('research_form.php')) ?>"
                       class="nav-link w-100 <?= active_if($current === 'research_form.php') ?>"
                       style="padding-left: 1.85rem;">
                      <i class="nav-icon bi bi-plus-circle"></i>
                      <p>Add Research</p>
                    </a>
                  </li>
                <?php endif; ?>
                <li class="nav-item">
                  <a href="<?= e(admin_url('research.php?status=shortlisted')) ?>"
                     class="nav-link w-100 <?= active_if($current === 'research.php' && ($_GET['status'] ?? '') === 'shortlisted') ?>"
                     style="padding-left: 1.85rem;">
                    <i class="nav-icon bi bi-bookmark-star"></i>
                    <p>
                      <span>Shortlisted</span>
                      <?php if (($rcCounts['shortlisted'] ?? 0) > 0): ?>
                        <span class="badge text-bg-info ms-auto"><?= (int)$rcCounts['shortlisted'] ?></span>
                      <?php endif; ?>
                    </p>
                  </a>
                </li>
                <li class="nav-item">
                  <a href="<?= e(admin_url('research.php?status=approved')) ?>"
                     class="nav-link w-100 <?= active_if($current === 'research.php' && ($_GET['status'] ?? '') === 'approved') ?>"
                     style="padding-left: 1.85rem;">
                    <i class="nav-icon bi bi-check2-circle"></i>
                    <p>
                      <span>Approved</span>
                      <?php if (($rcCounts['approved'] ?? 0) > 0): ?>
                        <span class="badge text-bg-primary ms-auto"><?= (int)$rcCounts['approved'] ?></span>
                      <?php endif; ?>
                    </p>
                  </a>
                </li>
              </ul>
            </li>
          <?php endif; ?>

          <?php if (has_permission('sourcing.view', 'sourcing.manage', 'shipments.view', 'shipments.manage') || has_role('admin')): ?>
            <?php $isSourcingOpen = in_array($current, ['suppliers.php', 'purchase_orders.php', 'purchase_order_view.php', 'shipments.php', 'shipment_view.php'], true); ?>
            <li class="nav-item">
              <a href="#sourcingSubmenu"
                 data-bs-toggle="collapse"
                 role="button"
                 aria-expanded="<?= $isSourcingOpen ? 'true' : 'false' ?>"
                 aria-controls="sourcingSubmenu"
                 class="nav-link <?= $isSourcingOpen ? 'text-white fw-semibold' : 'collapsed' ?>"
                 style="width: 100%; <?= $isSourcingOpen ? 'background: rgba(255,255,255,0.08);' : '' ?>">
                <i class="nav-icon bi bi-globe-asia-australia"></i>
                <p>
                  <span>Sourcing &amp; Cargo</span>
                  <i class="bi bi-chevron-down ms-auto small tree-chevron"></i>
                </p>
              </a>
              <ul class="collapse <?= $isSourcingOpen ? 'show' : '' ?> list-unstyled w-100 m-0 p-0" id="sourcingSubmenu">
                <?php if (has_permission('sourcing.view', 'sourcing.manage') || has_role('admin')): ?>
                  <li class="nav-item">
                    <a href="<?= e(admin_url('suppliers.php')) ?>" class="nav-link w-100 <?= active_if($current === 'suppliers.php') ?>" style="padding-left: 1.85rem;">
                      <i class="nav-icon bi bi-building"></i><p>Suppliers</p>
                    </a>
                  </li>
                  <li class="nav-item">
                    <a href="<?= e(admin_url('purchase_orders.php')) ?>" class="nav-link w-100 <?= active_if($current === 'purchase_orders.php' || $current === 'purchase_order_view.php') ?>" style="padding-left: 1.85rem;">
                      <i class="nav-icon bi bi-bag-check"></i><p>Purchase Orders</p>
                    </a>
                  </li>
                <?php endif; ?>
                <?php if (has_permission('shipments.view', 'shipments.manage') || has_role('admin')): ?>
                  <li class="nav-item">
                    <a href="<?= e(admin_url('shipments.php')) ?>" class="nav-link w-100 <?= active_if($current === 'shipments.php' || $current === 'shipment_view.php') ?>" style="padding-left: 1.85rem;">
                      <i class="nav-icon bi bi-airplane"></i><p>China Shipments</p>
                    </a>
                  </li>
                <?php endif; ?>
              </ul>
            </li>
          <?php endif; ?>

          <?php if (has_permission('finance.view', 'finance.manage') || has_role('admin')): ?>
            <?php $isFinanceOpen = in_array($current, ['expenses.php', 'profitability.php'], true); ?>
            <li class="nav-item">
              <a href="#financeSubmenu"
                 data-bs-toggle="collapse"
                 role="button"
                 aria-expanded="<?= $isFinanceOpen ? 'true' : 'false' ?>"
                 aria-controls="financeSubmenu"
                 class="nav-link <?= $isFinanceOpen ? 'text-white fw-semibold' : 'collapsed' ?>"
                 style="width: 100%; <?= $isFinanceOpen ? 'background: rgba(255,255,255,0.08);' : '' ?>">
                <i class="nav-icon bi bi-cash-coin"></i>
                <p>
                  <span>Business Finance</span>
                  <i class="bi bi-chevron-down ms-auto small tree-chevron"></i>
                </p>
              </a>
              <ul class="collapse <?= $isFinanceOpen ? 'show' : '' ?> list-unstyled w-100 m-0 p-0" id="financeSubmenu">
                <li class="nav-item">
                  <a href="<?= e(admin_url('expenses.php')) ?>" class="nav-link w-100 <?= active_if($current === 'expenses.php') ?>" style="padding-left: 1.85rem;">
                    <i class="nav-icon bi bi-wallet2"></i><p>Business Expenses</p>
                  </a>
                </li>
                <li class="nav-item">
                  <a href="<?= e(admin_url('profitability.php')) ?>" class="nav-link w-100 <?= active_if($current === 'profitability.php') ?>" style="padding-left: 1.85rem;">
                    <i class="nav-icon bi bi-graph-up"></i><p>Profitability (P&amp;L)</p>
                  </a>
                </li>
              </ul>
            </li>
          <?php endif; ?>
          <?php if (has_permission('inventory.view', 'inventory.manage') || has_role('admin', 'editor')): ?>
            <li class="nav-item">
              <a href="<?= e(admin_url('inventory.php')) ?>"
                 class="nav-link <?= active_if($current === 'inventory.php') ?>">
                <i class="nav-icon bi bi-boxes"></i>
                <p>Inventory</p>
              </a>
            </li>
          <?php endif; ?>

          <?php if (has_permission('categories.manage') || has_role('admin', 'editor')): ?>
            <li class="nav-item">
              <a href="<?= e(admin_url('categories.php')) ?>"
                 class="nav-link <?= active_if($current === 'categories.php' || $current === 'category_form.php') ?>">
                <i class="nav-icon bi bi-tags"></i>
                <p>Categories</p>
              </a>
            </li>
          <?php endif; ?>

          <?php if (has_permission('banners.manage') || has_role('admin', 'editor')): ?>
            <li class="nav-item">
              <a href="<?= e(admin_url('banners.php')) ?>"
                 class="nav-link <?= active_if($current === 'banners.php' || $current === 'banner_form.php') ?>">
                <i class="nav-icon bi bi-images"></i>
                <p>Banners</p>
              </a>
            </li>
          <?php endif; ?>

          <?php if (has_permission('reviews.view', 'reviews.manage') || has_role('admin', 'editor')): ?>
            <li class="nav-item">
              <a href="<?= e(admin_url('reviews.php')) ?>"
                 class="nav-link <?= active_if($current === 'reviews.php') ?>">
                <i class="nav-icon bi bi-star"></i>
                <p>
                  Reviews
                  <?php
                    try {
                      $pendingRevCount = (int) db()->query("SELECT COUNT(*) FROM product_reviews WHERE status = 'pending'")->fetchColumn();
                    } catch (Throwable $e) { $pendingRevCount = 0; }
                  ?>
                  <?php if ($pendingRevCount > 0): ?>
                    <span class="badge text-bg-warning ms-auto"><?= $pendingRevCount ?></span>
                  <?php endif; ?>
                </p>
              </a>
            </li>
          <?php endif; ?>
        <?php endif; ?>

        <?php if ($canSeeContent): ?>
          <li class="nav-header">CONTENT & STOREFRONT</li>

          <?php if (has_permission('pages.manage') || has_role('admin', 'editor')): ?>
            <li class="nav-item">
              <a href="<?= e(admin_url('pages.php')) ?>"
                 class="nav-link <?= active_if($current === 'pages.php' || $current === 'page_form.php') ?>">
                <i class="nav-icon bi bi-file-earmark-text"></i>
                <p>Pages (CMS)</p>
              </a>
            </li>
          <?php endif; ?>

          <?php if (has_permission('messages.manage') || has_role('admin', 'editor')): ?>
            <li class="nav-item">
              <a href="<?= e(admin_url('messages.php')) ?>"
                 class="nav-link <?= active_if($current === 'messages.php') ?>">
                <i class="nav-icon bi bi-chat-left-text"></i>
                <p>
                  Messages
                  <?php
                    try {
                      $newMsgCount = (int) db()->query("SELECT COUNT(*) FROM contact_messages WHERE status = 'new'")->fetchColumn();
                    } catch (Throwable $e) { $newMsgCount = 0; }
                  ?>
                  <?php if ($newMsgCount > 0): ?>
                    <span class="badge text-bg-danger ms-auto"><?= $newMsgCount ?></span>
                  <?php endif; ?>
                </p>
              </a>
            </li>
          <?php endif; ?>

          <?php if (has_permission('subscribers.manage') || has_role('admin', 'editor')): ?>
            <li class="nav-item">
              <a href="<?= e(admin_url('subscribers.php')) ?>"
                 class="nav-link <?= active_if($current === 'subscribers.php') ?>">
                <i class="nav-icon bi bi-envelope-check"></i>
                <p>Subscribers</p>
              </a>
            </li>
          <?php endif; ?>
        <?php endif; ?>

        <?php if (has_permission('activity.view') || has_role('admin')): ?>
          <li class="nav-item">
            <a href="<?= e(admin_url('activity.php')) ?>"
               class="nav-link <?= active_if($current === 'activity.php') ?>">
              <i class="nav-icon bi bi-clock-history"></i>
              <p>Activity log</p>
            </a>
          </li>
        <?php endif; ?>

        <?php if ($canSeeConfig): ?>
          <li class="nav-header">CONFIGURATION</li>

          <?php if (has_permission('users.view', 'users.manage') || has_role('admin')): ?>
            <li class="nav-item">
              <a href="<?= e(admin_url('users.php')) ?>"
                 class="nav-link <?= active_if($current === 'users.php' || $current === 'user_form.php') ?>">
                <i class="nav-icon bi bi-people-fill"></i>
                <p>Users & Permissions</p>
              </a>
            </li>
          <?php endif; ?>

          <?php if (has_permission('coupons.manage') || has_role('admin')): ?>
            <li class="nav-item">
              <a href="<?= e(admin_url('coupons.php')) ?>"
                 class="nav-link <?= active_if($current === 'coupons.php') ?>">
                <i class="nav-icon bi bi-ticket-perforated"></i>
                <p>Coupons</p>
              </a>
            </li>
          <?php endif; ?>

          <?php if (has_permission('settings.general') || has_role('admin')): ?>
            <li class="nav-item">
              <a href="<?= e(admin_url('shipping_methods.php')) ?>"
                 class="nav-link <?= active_if($current === 'shipping_methods.php') ?>">
                <i class="nav-icon bi bi-truck"></i>
                <p>Shipping Methods</p>
              </a>
            </li>
          <?php endif; ?>

          <?php if (has_permission('settings.general', 'settings.storage', 'coupons.manage') || has_role('admin')): ?>
            <li class="nav-item">
              <a href="<?= e(admin_url('settings.php')) ?>"
                 class="nav-link <?= active_if($current === 'settings.php') ?>">
                <i class="nav-icon bi bi-gear"></i>
                <p>Settings</p>
              </a>
            </li>
          <?php endif; ?>

          <?php if (has_permission('mail.manage') || has_role('admin')): ?>
            <li class="nav-item">
              <a href="<?= e(admin_url('mail_settings.php')) ?>"
                 class="nav-link <?= active_if($current === 'mail_settings.php' || $current === 'mail_templates.php' || $current === 'mail_queue.php') ?>">
                <i class="nav-icon bi bi-envelope"></i>
                <p>Mail System</p>
              </a>
            </li>
          <?php endif; ?>
        <?php endif; ?>
      </ul>
    </nav>
  </div>
</aside>
