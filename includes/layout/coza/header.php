<?php
$categories = shop_active_categories();
$categoryTree = function_exists('shop_category_tree') ? shop_category_tree() : [];
$cartCnt = cart_count();
$wishlistCnt = function_exists('wishlist_count') ? wishlist_count() : 0;
$headerCustomer = function_exists('customer_current') ? customer_current() : null;
$siteBrand = trim((string)setting('site_name', ''));
if ($siteBrand === '' || $siteBrand === 'PHP Admin Panel' || $siteBrand === 'Store') {
    $siteBrand = 'Jinish Potro';
}
$storeLogoUrl = store_logo_url(null, 'thumb');
$announcementText = trim((string)setting('announcement_bar_text', ''));
$announcementEnabled = (int)setting('announcement_bar_enabled', '0') === 1 && $announcementText !== '';

if (!function_exists('coza_category_contains_slug')) {
    function coza_category_contains_slug(array $cat, string $slug): bool
    {
        if ($slug === '') {
            return false;
        }
        if (($cat['slug'] ?? '') === $slug) {
            return true;
        }
        foreach (($cat['children'] ?? []) as $child) {
            if (coza_category_contains_slug($child, $slug)) {
                return true;
            }
        }
        return false;
    }

    function coza_render_desktop_submenu(array $parentCat, bool $includeAll = true): void
    {
        $children = $parentCat['children'] ?? [];
        if (empty($children)) {
            return;
        }
        echo '<ul class="sub-menu">';
        if ($includeAll) {
            echo '<li><a href="' . htmlspecialchars(route('category', ['slug' => $parentCat['slug']]), ENT_QUOTES, 'UTF-8') . '">All ' . htmlspecialchars($parentCat['name'], ENT_QUOTES, 'UTF-8') . '</a></li>';
        }
        foreach ($children as $subCat) {
            $hasGrand = !empty($subCat['children']);
            echo '<li>';
            echo '<a href="' . htmlspecialchars(route('category', ['slug' => $subCat['slug']]), ENT_QUOTES, 'UTF-8') . '">';
            echo htmlspecialchars($subCat['name'], ENT_QUOTES, 'UTF-8');
            if ($hasGrand) {
                echo ' <i class="fa fa-angle-right float-right m-t-4" style="font-size: 11px; opacity: 0.7;"></i>';
            }
            echo '</a>';
            if ($hasGrand) {
                coza_render_desktop_submenu($subCat, true);
            }
            echo '</li>';
        }
        echo '</ul>';
    }

    function coza_render_mobile_cat_item(array $cat): void
    {
        $children = $cat['children'] ?? [];
        $hasChildren = !empty($children);
        $isActive = (route_is('category') && coza_category_contains_slug($cat, (string)($_GET['slug'] ?? '')));
        echo '<li class="' . ($isActive ? 'active-menu' : '') . '">';
        echo '<a href="' . htmlspecialchars(route('category', ['slug' => $cat['slug']]), ENT_QUOTES, 'UTF-8') . '">' . htmlspecialchars($cat['name'], ENT_QUOTES, 'UTF-8') . '</a>';
        if ($hasChildren) {
            echo '<ul class="sub-menu-m">';
            echo '<li><a href="' . htmlspecialchars(route('category', ['slug' => $cat['slug']]), ENT_QUOTES, 'UTF-8') . '">All ' . htmlspecialchars($cat['name'], ENT_QUOTES, 'UTF-8') . '</a></li>';
            foreach ($children as $subCat) {
                coza_render_mobile_cat_item($subCat);
            }
            echo '</ul>';
            echo '<span class="arrow-main-menu-m"><i class="fa fa-angle-right" aria-hidden="true"></i></span>';
        }
        echo '</li>';
    }
}
?>
	<!-- Header -->
	<header class="<?= !empty($headerClass) ? htmlspecialchars($headerClass, ENT_QUOTES, 'UTF-8') : 'header-v4' ?>">
		<!-- Header desktop -->
		<div class="container-menu-desktop">
			<!-- Topbar -->
			<div class="top-bar">
				<div class="content-topbar flex-sb-m h-full container">
					<div class="left-top-bar">
						<?= htmlspecialchars($announcementEnabled ? $announcementText : setting('store_tagline', 'Quality products delivered to your door'), ENT_QUOTES, 'UTF-8') ?>
					</div>

					<div class="right-top-bar flex-w h-full">
						<a href="<?= htmlspecialchars(route('track'), ENT_QUOTES, 'UTF-8') ?>" class="flex-c-m trans-04 p-lr-25 topbar-track-btn <?= route_is('track') ? 'active' : '' ?>" title="Track Order">
							<i class="fa fa-truck m-r-6"></i> Track Order
						</a>

						<?php if ($headerCustomer): ?>
							<a href="<?= htmlspecialchars(route('account'), ENT_QUOTES, 'UTF-8') ?>" class="flex-c-m trans-04 p-lr-25">
								<i class="fa fa-user m-r-6"></i> <?= htmlspecialchars($headerCustomer['name'], ENT_QUOTES, 'UTF-8') ?>
							</a>
							<form method="post" action="<?= htmlspecialchars(route('logout'), ENT_QUOTES, 'UTF-8') ?>" class="d-inline-flex m-0 p-0 h-full">
								<?= csrf_field() ?>
								<button type="submit" class="flex-c-m trans-04 p-lr-25 text-danger border-0 bg-transparent" style="cursor:pointer; font-size:inherit; font-family:inherit;">
									Sign Out
								</button>
							</form>
						<?php else: ?>
							<a href="<?= htmlspecialchars(route('login'), ENT_QUOTES, 'UTF-8') ?>" class="flex-c-m trans-04 p-lr-25 <?= route_is('login') ? 'active' : '' ?>">
								Sign In
							</a>
							<a href="<?= htmlspecialchars(route('register'), ENT_QUOTES, 'UTF-8') ?>" class="flex-c-m trans-04 p-lr-25 <?= route_is('register') ? 'active' : '' ?>">
								Sign Up
							</a>
						<?php endif; ?>
					</div>
				</div>
			</div>

			<div class="wrap-menu-desktop how-shadow1">
				<nav class="limiter-menu-desktop container">
					
					<!-- Logo desktop -->		
					<a href="<?= htmlspecialchars(shop_url(), ENT_QUOTES, 'UTF-8') ?>" class="logo">
						<?php if ($storeLogoUrl): ?>
							<img src="<?= htmlspecialchars($storeLogoUrl, ENT_QUOTES, 'UTF-8') ?>" alt="<?= htmlspecialchars($siteBrand, ENT_QUOTES, 'UTF-8') ?>" style="max-height: 40px; width: auto; object-fit: contain;">
						<?php else: ?>
							<span class="brand-text-logo"><?= htmlspecialchars($siteBrand, ENT_QUOTES, 'UTF-8') ?><span class="brand-dot">.</span></span>
						<?php endif; ?>
					</a>

					<!-- Menu desktop -->
					<div class="menu-desktop">
						<ul class="main-menu">
							<li class="<?= route_is('home') ? 'active-menu' : '' ?>">
								<a href="<?= htmlspecialchars(route('home'), ENT_QUOTES, 'UTF-8') ?>">Home</a>
							</li>

							<li class="<?= route_is('shop') ? 'active-menu' : '' ?>">
								<a href="<?= htmlspecialchars(route('shop'), ENT_QUOTES, 'UTF-8') ?>">Explore</a>
							</li>

							<?php foreach ($categoryTree as $topCat): 
								$hasChildren = !empty($topCat['children']);
								$isCatActive = (route_is('category') && coza_category_contains_slug($topCat, (string)($_GET['slug'] ?? '')));
							?>
								<li class="<?= $isCatActive ? 'active-menu' : '' ?>">
									<a href="<?= htmlspecialchars(route('category', ['slug' => $topCat['slug']]), ENT_QUOTES, 'UTF-8') ?>">
										<?= htmlspecialchars($topCat['name'], ENT_QUOTES, 'UTF-8') ?><?php if ($hasChildren): ?> <i class="fa fa-angle-down m-l-4" style="font-size: 11px; opacity: 0.7;"></i><?php endif; ?>
									</a>
									<?php if ($hasChildren) { coza_render_desktop_submenu($topCat, true); } ?>
								</li>
							<?php endforeach; ?>
							<!-- Categories that do not fit are moved in here by the script below -->
							<li class="jp-nav-more" hidden>
								<button type="button" aria-expanded="false" aria-controls="jpNavMoreList">More <i class="fa fa-angle-down m-l-4" aria-hidden="true"></i></button>
								<ul class="sub-menu" id="jpNavMoreList"></ul>
							</li>
						</ul>
					</div>	

					<!-- Icon header -->
					<div class="wrap-icon-header flex-w flex-r-m">
						<div class="icon-header-item cl2 hov-cl1 trans-04 p-l-22 p-r-11 js-show-modal-search" title="Search">
							<i class="zmdi zmdi-search"></i>
						</div>

						<div class="icon-header-item cl2 hov-cl1 trans-04 p-l-22 p-r-11 icon-header-noti js-show-cart" data-notify="<?= (int)$cartCnt ?>" title="Cart" role="button" tabindex="0" aria-label="Open cart">
							<i class="zmdi zmdi-shopping-cart"></i>
						</div>

						<a href="<?= htmlspecialchars(route('account_wishlist'), ENT_QUOTES, 'UTF-8') ?>" class="dis-block icon-header-item cl2 hov-cl1 trans-04 p-l-22 p-r-11 icon-header-noti" data-notify="<?= (int)$wishlistCnt ?>" title="Wishlist">
							<i class="zmdi zmdi-favorite-outline"></i>
						</a>

						<a href="<?= htmlspecialchars(!empty($headerCustomer) ? route('account') : route('login'), ENT_QUOTES, 'UTF-8') ?>" class="dis-block icon-header-item cl2 hov-cl1 trans-04 p-l-22 p-r-11" title="Account">
							<i class="zmdi zmdi-account"></i>
						</a>

						<?php if ((int)setting('dark_mode_enabled', '1') === 1): ?>
						<div class="icon-header-item cl2 hov-cl1 trans-04 p-l-22 p-r-11 pointer" data-theme-toggle title="Toggle Dark/Light Mode" role="button" aria-label="Toggle Dark/Light Mode" style="cursor: pointer;">
							<i class="fa fa-sun-o theme-icon-sun"></i>
							<i class="fa fa-moon-o theme-icon-moon"></i>
						</div>
						<?php endif; ?>
					</div>
				</nav>
				<script>
				// Runs before the first paint so the menu never shows overlapping the icons
				(function () {
					var box = document.querySelector('.menu-desktop');
					var more = box && box.querySelector('.jp-nav-more');
					if (!more) return;
					var menu = more.parentNode, btn = more.querySelector('button'), list = more.querySelector('.sub-menu');
					var cats = Array.prototype.slice.call(menu.children, 2, -1); // Home and Explore always stay
					var mouseInside = false;

					function setOpen(open) {
						more.classList.toggle('is-open', open);
						btn.setAttribute('aria-expanded', open ? 'true' : 'false');
					}

					function fit() {
						if (!box.clientWidth || !cats.length) return; // the mobile header is showing
						cats.forEach(function (li) { menu.insertBefore(li, more); });
						more.hidden = false;
						var limit = box.getBoundingClientRect().right;
						var rights = cats.map(function (li) { return li.getBoundingClientRect().right; });
						var last = rights[rights.length - 1];
						var moreWidth = more.getBoundingClientRect().right - last;
						var keep = cats.length;
						if (last > limit) {
							while (keep > 0 && rights[keep - 1] + moreWidth > limit) keep--;
						}
						cats.slice(keep).forEach(function (li) { list.appendChild(li); });
						more.hidden = keep === cats.length;
						more.classList.toggle('active-menu', !!list.querySelector('.active-menu'));
						if (more.hidden) setOpen(false);
					}

					more.addEventListener('pointerenter', function (e) { if (e.pointerType === 'mouse') { mouseInside = true; setOpen(true); } });
					more.addEventListener('pointerleave', function (e) { if (e.pointerType === 'mouse') { mouseInside = false; setOpen(false); } });
					btn.addEventListener('click', function () { setOpen(mouseInside || !more.classList.contains('is-open')); });
					more.addEventListener('focusout', function (e) { if (!mouseInside && e.relatedTarget && !more.contains(e.relatedTarget)) setOpen(false); });
					document.addEventListener('click', function (e) { if (!more.contains(e.target)) setOpen(false); });
					document.addEventListener('keydown', function (e) {
						if (e.key !== 'Escape' || !more.classList.contains('is-open')) return;
						if (more.contains(document.activeElement)) btn.focus();
						setOpen(false);
					});

					fit();
					// Refit when the window changes size or the logo finishes loading
					if (window.ResizeObserver) new ResizeObserver(fit).observe(box);
					else window.addEventListener('resize', fit);
				})();
				</script>
			</div>	
		</div>

		<!-- Header Mobile -->
		<div class="wrap-header-mobile">
			<!-- Logo mobile -->		
			<div class="logo-mobile">
				<a href="<?= htmlspecialchars(shop_url(), ENT_QUOTES, 'UTF-8') ?>">
					<?php if ($storeLogoUrl): ?>
						<img src="<?= htmlspecialchars($storeLogoUrl, ENT_QUOTES, 'UTF-8') ?>" alt="<?= htmlspecialchars($siteBrand, ENT_QUOTES, 'UTF-8') ?>" style="max-height: 34px; width: auto; object-fit: contain;">
					<?php else: ?>
						<span class="brand-text-logo"><?= htmlspecialchars($siteBrand, ENT_QUOTES, 'UTF-8') ?><span class="brand-dot">.</span></span>
					<?php endif; ?>
				</a>
			</div>

			<!-- Icon header mobile -->
			<div class="wrap-icon-header d-flex align-items-center flex-nowrap m-r-10">
				<div class="icon-header-item cl2 hov-cl1 trans-04 js-show-modal-search" title="Search">
					<i class="zmdi zmdi-search"></i>
				</div>

				<div class="icon-header-item cl2 hov-cl1 trans-04 icon-header-noti js-show-cart" data-notify="<?= (int)$cartCnt ?>" title="Cart" role="button" tabindex="0" aria-label="Open cart">
					<i class="zmdi zmdi-shopping-cart"></i>
				</div>

				<a href="<?= htmlspecialchars(route('account_wishlist'), ENT_QUOTES, 'UTF-8') ?>" class="dis-block icon-header-item cl2 hov-cl1 trans-04 icon-header-noti" data-notify="<?= (int)$wishlistCnt ?>" title="Wishlist">
					<i class="zmdi zmdi-favorite-outline"></i>
				</a>

				<?php if ((int)setting('dark_mode_enabled', '1') === 1): ?>
				<div class="icon-header-item cl2 hov-cl1 trans-04 pointer" data-theme-toggle title="Toggle Dark/Light Mode" role="button" aria-label="Toggle Dark/Light Mode" style="cursor: pointer;">
					<i class="fa fa-sun-o theme-icon-sun"></i>
					<i class="fa fa-moon-o theme-icon-moon"></i>
				</div>
				<?php endif; ?>
			</div>

			<!-- Button show menu -->
			<div class="btn-show-menu-mobile hamburger hamburger--squeeze">
				<span class="hamburger-box">
					<span class="hamburger-inner"></span>
				</span>
			</div>
		</div>

		<!-- Menu Mobile -->
		<div class="menu-mobile">
			<ul class="topbar-mobile">
				<li>
					<div class="left-top-bar">
						<?= htmlspecialchars($announcementEnabled ? $announcementText : setting('store_tagline', 'Quality products delivered to your door'), ENT_QUOTES, 'UTF-8') ?>
					</div>
				</li>

				<li>
					<div class="right-top-bar flex-w h-full">
						<a href="<?= htmlspecialchars(route('track'), ENT_QUOTES, 'UTF-8') ?>" class="flex-c-m p-lr-10 trans-04 <?= route_is('track') ? 'active' : '' ?>">
							<i class="fa fa-truck m-r-5"></i> Track Order
						</a>

						<?php if ($headerCustomer): ?>
							<a href="<?= htmlspecialchars(route('account'), ENT_QUOTES, 'UTF-8') ?>" class="flex-c-m p-lr-10 trans-04">
								My Account
							</a>
							<form method="post" action="<?= htmlspecialchars(route('logout'), ENT_QUOTES, 'UTF-8') ?>" class="d-inline-flex m-0 p-0">
								<?= csrf_field() ?>
								<button type="submit" class="flex-c-m p-lr-10 trans-04 text-danger border-0 bg-transparent" style="cursor:pointer; font-size:inherit; font-family:inherit;">
									Sign Out
								</button>
							</form>
						<?php else: ?>
							<a href="<?= htmlspecialchars(route('login'), ENT_QUOTES, 'UTF-8') ?>" class="flex-c-m p-lr-10 trans-04 <?= route_is('login') ? 'active' : '' ?>">
								Sign In
							</a>
							<a href="<?= htmlspecialchars(route('register'), ENT_QUOTES, 'UTF-8') ?>" class="flex-c-m p-lr-10 trans-04 <?= route_is('register') ? 'active' : '' ?>">
								Sign Up
							</a>
						<?php endif; ?>
					</div>
				</li>
			</ul>

			<ul class="main-menu-m">
				<li class="<?= route_is('home') ? 'active-menu' : '' ?>">
					<a href="<?= htmlspecialchars(route('home'), ENT_QUOTES, 'UTF-8') ?>">Home</a>
				</li>

				<li class="<?= route_is('shop') ? 'active-menu' : '' ?>">
					<a href="<?= htmlspecialchars(route('shop'), ENT_QUOTES, 'UTF-8') ?>">Explore</a>
				</li>

				<?php foreach ($categoryTree as $topCat): ?>
					<?php coza_render_mobile_cat_item($topCat); ?>
				<?php endforeach; ?>
			</ul>
		</div>

		<!-- Modal Search -->
		<div class="modal-search-header flex-c-m trans-04 js-hide-modal-search">
			<div class="container-search-header">
				<button type="button" class="flex-c-m btn-hide-modal-search trans-04 js-hide-modal-search">
					<img src="<?= htmlspecialchars(url('assets/coza/images/icons/icon-close2.png'), ENT_QUOTES, 'UTF-8') ?>" alt="Close search" width="20" height="20" loading="lazy">
				</button>

				<form action="<?= htmlspecialchars(route('shop'), ENT_QUOTES, 'UTF-8') ?>" method="get" class="wrap-search-header flex-w p-l-15">
					<button type="submit" class="flex-c-m trans-04" aria-label="Search">
						<i class="zmdi zmdi-search"></i>
					</button>
					<input class="plh3" type="text" name="q" placeholder="Search products..." value="<?= htmlspecialchars($_GET['q'] ?? '', ENT_QUOTES, 'UTF-8') ?>" autocomplete="off">
				</form>
			</div>
		</div>
	</header>
