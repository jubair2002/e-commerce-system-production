<?php
// Handle direct media delivery if requested through built-in PHP server fallback
$requestUri = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
if ($requestUri !== null && preg_match('#(?:^|/)(?:assets/)?uploads/(.+)$#', $requestUri, $matches)) {
    $_GET['file'] = $matches[1];
    require __DIR__ . '/uploads.php';
    exit;
}

/**
 * Storefront Home Page (Cozastore Edition).
 * Driven by dynamic database queries, admin settings, and S3 StorageManager.
 */
require_once __DIR__ . '/includes/shop_bootstrap.php';

$pageTitle = 'Home';
$siteBrand = trim((string)setting('site_name', ''));
if ($siteBrand === '' || $siteBrand === 'PHP Admin Panel' || $siteBrand === 'Store') {
    $siteBrand = 'Jinish Potro';
}
$siteName  = $siteBrand;

// Section Toggles from Settings
$showHero        = (int)setting('home_show_hero', '1') === 1;
$showCategories  = (int)setting('home_show_categories', '1') === 1;
$showNewArrivals = (int)setting('home_show_new_arrivals', '1') === 1;
$showBestSellers = (int)setting('home_show_best_sellers', '1') === 1;
$showFeatured    = (int)setting('home_show_featured', '1') === 1;
$showReviews     = (int)setting('home_show_reviews', '1') === 1;

$heroBanners = [];
if ($showHero) {
    $heroBanners = storefront_banners_get('hero');
}

$categoryBanners = [];
if ($showCategories) {
    $categoryBanners = storefront_banners_get('category_row');
}

$promoBanners = storefront_banners_get('promo_strip');

// Google Fonts to load: only families a visible banner actually uses
$bannerFontSpecs = [
    'Hind Siliguri'    => 'Hind+Siliguri:wght@500;700',
    'Lora'             => 'Lora:wght@600;700',
    'Montserrat'       => 'Montserrat:wght@600;700',
    'Oswald'           => 'Oswald:wght@500;700',
    'Playfair Display' => 'Playfair+Display:wght@600;700',
    'Poppins'          => 'Poppins:wght@500;700',
    'Space Grotesk'    => 'Space+Grotesk:wght@500;700',
];
$bannerFontFamilies = [];
foreach (array_merge($heroBanners, $categoryBanners, $promoBanners) as $bFontCheck) {
    $family = trim(explode(',', (string)($bFontCheck['title_font'] ?? ''))[0], " '\"");
    if (isset($bannerFontSpecs[$family])) {
        $bannerFontFamilies[$family] = $bannerFontSpecs[$family];
    }
}

$pdo = db();

// Ensure homepage section assignment columns exist on products
try {
    $pCols = $pdo->query("SHOW COLUMNS FROM products")->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('is_new_arrival', $pCols, true)) {
        $pdo->exec("ALTER TABLE `products` ADD COLUMN `is_new_arrival` TINYINT(1) NOT NULL DEFAULT 1");
    }
    if (!in_array('is_best_seller', $pCols, true)) {
        $pdo->exec("ALTER TABLE `products` ADD COLUMN `is_best_seller` TINYINT(1) NOT NULL DEFAULT 0");
    }
} catch (Throwable $e) {}

// 1. Categories (cached 5 min for faster load)
$categories = [];
try {
    $categories = FileCache::remember('home:categories:all', 300, function () use ($pdo) {
        return $pdo->query(
            "SELECT c.id, c.name, c.slug, c.description, NULL AS image,
                    COUNT(p.id) AS product_count
             FROM categories c
             LEFT JOIN products p ON p.category_id = c.id AND " . \App\Domain\Catalog\Visibility::publicSql('p') . "
             WHERE c.status = 'active'
             GROUP BY c.id, c.name, c.slug, c.description
             ORDER BY product_count DESC, c.name ASC"
        )->fetchAll() ?: [];
    });
} catch (Throwable $e) { $categories = []; }

$productCols = "p.id, p.category_id, p.name, p.slug, p.sku, p.price, p.sale_price, p.stock, p.image,
                p.status, p.featured, p.product_type, p.low_stock_threshold, p.allow_backorder,
                p.track_inventory, p.rating_avg, p.rating_count, p.sold_count";

// 2. New Arrivals (cached 5 min)
$newArrivalsCount = max(4, min(40, (int)setting('home_featured_count', '8')));
$newArrivals = [];
if ($showNewArrivals) {
    try {
        $newArrivals = FileCache::remember("home:newarrivals:{$newArrivalsCount}", 300, function () use ($pdo, $productCols, $newArrivalsCount) {
            $stmt = $pdo->prepare(
                "SELECT {$productCols}, c.name AS category_name, c.slug AS category_slug
                 FROM products p
                 LEFT JOIN categories c ON c.id = p.category_id
                 WHERE " . \App\Domain\Catalog\Visibility::publicSql('p') . " AND p.is_new_arrival = 1
                 ORDER BY p.created_at DESC, p.id DESC
                 LIMIT :lim"
            );
            $stmt->bindValue(':lim', $newArrivalsCount, PDO::PARAM_INT);
            $stmt->execute();
            $rows = $stmt->fetchAll() ?: [];
            if (!empty($rows)) products_attach_card_data($rows);
            return $rows;
        });
    } catch (Throwable $e) { $newArrivals = []; }
}

// 3. Best Sellers (first 8 from precomputed product_sales_summary, cached 5 min)
$bestSellers = [];
if ($showBestSellers) {
    try {
        $bestSellers = FileCache::remember('home:bestsellers:8', 300, function () use ($pdo, $productCols) {
            $rows = $pdo->query(
                "SELECT {$productCols}, c.name AS category_name, c.slug AS category_slug,
                        COALESCE(SUM(pss.units), 0) AS total_units_sold
                 FROM products p
                 LEFT JOIN product_sales_summary pss ON pss.product_id = p.id
                 LEFT JOIN categories c ON c.id = p.category_id
                 WHERE " . \App\Domain\Catalog\Visibility::publicSql('p') . " AND (p.is_best_seller = 1 OR pss.units > 0)
                 GROUP BY p.id
                 ORDER BY p.is_best_seller DESC, total_units_sold DESC, p.created_at DESC
                 LIMIT 8"
            )->fetchAll() ?: [];
            if (!empty($rows)) products_attach_card_data($rows);
            return $rows;
        });
    } catch (Throwable $e) { $bestSellers = []; }
}

// 4. Featured Products (first 8, cached 5 min)
$featured = [];
if ($showFeatured) {
    try {
        $featured = FileCache::remember('home:featured:8', 300, function () use ($pdo, $productCols) {
            $rows = $pdo->query(
                "SELECT {$productCols}, c.name AS category_name, c.slug AS category_slug
                 FROM products p
                 LEFT JOIN categories c ON c.id = p.category_id
                 WHERE " . \App\Domain\Catalog\Visibility::publicSql('p') . " AND p.featured = 1
                 ORDER BY p.created_at DESC
                 LIMIT 8"
            )->fetchAll() ?: [];
            if (!empty($rows)) products_attach_card_data($rows);
            return $rows;
        });
    } catch (Throwable $e) { $featured = []; }
}

// 5. Custom Homepage Product Grids (cached 5 min)
$customSections = [];
try {
    $rawSections = FileCache::remember('home:custom_sections', 300, function () {
        return function_exists('homepage_sections_get') ? homepage_sections_get(true) : [];
    });
    foreach ($rawSections as $sec) {
        $secId = (int)$sec['id'];
        $lim   = max(2, min(40, (int)($sec['max_items'] ?? 8)));
        $secProducts = FileCache::remember("home:section:{$secId}:{$lim}", 300, function () use ($pdo, $productCols, $secId, $lim) {
            $stmt = $pdo->prepare(
                "SELECT {$productCols}, c.name AS category_name, c.slug AS category_slug
                 FROM homepage_section_products hsp
                 JOIN products p ON p.id = hsp.product_id
                 LEFT JOIN categories c ON c.id = p.category_id
                 WHERE hsp.section_id = :sid AND " . \App\Domain\Catalog\Visibility::publicSql('p') . "
                 ORDER BY hsp.sort_order ASC, p.created_at DESC, p.id DESC
                 LIMIT :lim"
            );
            $stmt->bindValue(':sid', $secId, PDO::PARAM_INT);
            $stmt->bindValue(':lim', $lim, PDO::PARAM_INT);
            $stmt->execute();
            $rows = $stmt->fetchAll() ?: [];
            if (!empty($rows)) {
                products_attach_card_data($rows);
            }
            return $rows;
        });
        if (!empty($secProducts)) {
            $sec['products'] = $secProducts;
            $customSections[] = $sec;
        }
    }
} catch (Throwable $e) {
    $customSections = [];
}

// 6. Customer Reviews (cached 5 min)
$homeReviews = [];
if ($showReviews) {
    try {
        $homeReviews = FileCache::remember('home:reviews:4', 300, function () use ($pdo) {
            return $pdo->query(
                "SELECT r.id, r.product_id, r.author_name, r.rating, r.title, r.body, r.created_at,
                        p.name AS product_name, p.slug AS product_slug, p.image AS product_image
                 FROM product_reviews r
                 JOIN products p ON p.id = r.product_id
                 WHERE r.status = 'approved' AND r.rating >= 4
                 ORDER BY r.id DESC
                 LIMIT 4"
            )->fetchAll() ?: [];
        });
    } catch (Throwable $e) { $homeReviews = []; }
}

// Build New Arrivals products map tagged with category filter classes
$newArrivalProducts = [];
$productTags = [];

if ($showNewArrivals && !empty($newArrivals)) {
    foreach ($newArrivals as $p) {
        $pid = (int)$p['id'];
        $newArrivalProducts[$pid] = $p;
        if (!empty($p['category_slug'])) {
            $productTags[$pid][$p['category_slug']] = $p['category_slug'];
        }
    }
}

include __DIR__ . '/includes/partials/header.php';
?>

<!-- =================== HERO SLIDER =================== -->
<?php if (!empty($bannerFontFamilies)):
	$bannerFontHref = 'https://fonts.googleapis.com/css2?family=' . implode('&family=', $bannerFontFamilies) . '&display=swap';
?>
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link rel="stylesheet" href="<?= htmlspecialchars($bannerFontHref, ENT_QUOTES, 'UTF-8') ?>" media="print" onload="this.onload=null;this.media='all'">
<?php endif; ?>
<?php if ($showHero): ?>
<section class="section-slide">
	<div class="wrap-slick1">
		<div class="slick1">
			<?php if (!empty($heroBanners)): ?>
				<?php foreach ($heroBanners as $idx => $b):
					$bgImg      = !empty($b['image']) ? banner_image_url($b['image']) : '';
					$mediaType  = $b['media_type'] ?? 'image';
					$rawVid     = trim((string)($b['video_url'] ?? ''));
					$vidUrl     = $rawVid !== '' ? (str_starts_with($rawVid, 'http') || str_starts_with($rawVid, '/') ? $rawVid : banner_image_url($rawVid)) : '';
					$hasMedia   = ($mediaType === 'video' && $vidUrl !== '') || ($bgImg !== '');
					$bTitle     = !empty($b['title']) ? $b['title'] : "Welcome to {$siteBrand}";
					$bDesc      = !empty($b['subtitle']) ? $b['subtitle'] : setting('store_tagline', 'Curated collections crafted with intention.');
					$bBtnText   = !empty($b['button_text']) ? $b['button_text'] : 'Shop Now';
					$bBtnUrl    = !empty($b['button_url']) ? $b['button_url'] : route('shop');
					$titleColor = !empty($b['title_color']) ? $b['title_color'] : ($hasMedia ? '#ffffff' : '#111827');
					$titleFont  = trim((string)($b['title_font'] ?? 'inherit'));
					$titleFontCss = ($titleFont !== '' && $titleFont !== 'inherit') ? ' font-family: ' . htmlspecialchars($titleFont, ENT_QUOTES, 'UTF-8') . ';' : '';
					$subColor   = !empty($b['subtitle_color']) ? $b['subtitle_color'] : ($hasMedia ? '#e2e8f0' : '#64748b');
					$btnBg      = !empty($b['button_bg_color']) ? $b['button_bg_color'] : '#111827';
					$btnText    = !empty($b['button_text_color']) ? $b['button_text_color'] : '#ffffff';
					$animations = [
						['fadeInDown', 'fadeInUp', 'zoomIn'],
						['rollIn', 'lightSpeedIn', 'slideInUp'],
						['rotateInDownLeft', 'rotateInUpRight', 'rotateIn']
					];
					$anim = $animations[$idx % 3];
				?>
				<div class="item-slick1 <?= $hasMedia ? 'jp-hero-has-media' : '' ?>" style="position: relative; overflow: hidden; <?= $hasMedia ? 'background: #0f172a;' : 'background: linear-gradient(135deg, #f8fafc 0%, #f1f5f9 50%, #e2e8f0 100%);' ?>">
					<?php if ($mediaType === 'video' && $vidUrl !== ''): ?>
						<video autoplay muted loop playsinline style="position: absolute; inset: 0; z-index: 1; width: 100%; height: 100%; display: block; object-fit: cover; object-position: center;">
							<source src="<?= htmlspecialchars($vidUrl, ENT_QUOTES, 'UTF-8') ?>" type="<?= str_ends_with(strtolower($vidUrl), '.webm') ? 'video/webm' : 'video/mp4' ?>">
						</video>
					<?php elseif ($bgImg !== ''): ?>
						<?php $bgSet = image_variant_srcset($b['image'], ['mobile' => 800, 'desktop' => 1600]); ?>
						<img src="<?= htmlspecialchars($bgImg, ENT_QUOTES, 'UTF-8') ?>" <?php if ($bgSet !== ''): ?>srcset="<?= htmlspecialchars($bgSet, ENT_QUOTES, 'UTF-8') ?>" sizes="100vw"<?php endif; ?> <?= $idx === 0 ? 'fetchpriority="high"' : 'loading="lazy"' ?> alt="<?= htmlspecialchars($bTitle, ENT_QUOTES, 'UTF-8') ?>" style="position: absolute; inset: 0; z-index: 1; width: 100%; height: 100%; display: block; object-fit: cover; object-position: center;">
					<?php endif; ?>

					<div class="<?= $hasMedia ? 'd-flex align-items-center' : 'container h-full' ?>" style="<?= $hasMedia ? 'position: absolute; top: 0; left: 0; right: 0; bottom: 0; width: 100%; height: 100%; z-index: 2; background: linear-gradient(90deg, rgba(15,23,42,0.58) 0%, rgba(15,23,42,0.18) 65%, transparent 100%);' : '' ?>">
						<div class="container h-full">
							<div class="flex-col-l-m h-full jp-hero-content respon5">
								<div class="layer-slick1 animated visible-false" data-appear="<?= $anim[0] ?>" data-delay="0">
									<span class="stext-101 respon2 jp-hero-sub" style="color: <?= htmlspecialchars($subColor, ENT_QUOTES, 'UTF-8') ?>;">
										<?= htmlspecialchars($bDesc, ENT_QUOTES, 'UTF-8') ?>
									</span>
								</div>
									
								<div class="layer-slick1 animated visible-false" data-appear="<?= $anim[1] ?>" data-delay="800">
									<h2 class="ltext-201 respon1 jp-hero-title" style="color: <?= htmlspecialchars($titleColor, ENT_QUOTES, 'UTF-8') ?>;<?= $titleFontCss ?>">
										<?= htmlspecialchars($bTitle, ENT_QUOTES, 'UTF-8') ?>
									</h2>
								</div>
									
								<div class="layer-slick1 animated visible-false" data-appear="<?= $anim[2] ?>" data-delay="1600">
									<a href="<?= htmlspecialchars($bBtnUrl, ENT_QUOTES, 'UTF-8') ?>" class="hero-shop-btn flex-c-m stext-101 trans-04" style="background-color: <?= htmlspecialchars($btnBg, ENT_QUOTES, 'UTF-8') ?>; border-color: <?= htmlspecialchars($btnBg, ENT_QUOTES, 'UTF-8') ?>; color: <?= htmlspecialchars($btnText, ENT_QUOTES, 'UTF-8') ?>;">
										<?= htmlspecialchars($bBtnText, ENT_QUOTES, 'UTF-8') ?>
									</a>
								</div>
							</div>
						</div>
					</div>
				</div>
				<?php endforeach; ?>
			<?php else: ?>
				<!-- Clean Brand Hero Banner (Modern Obsidian Light Palette) -->
				<div class="item-slick1" style="background: linear-gradient(135deg, #f8fafc 0%, #f1f5f9 50%, #e2e8f0 100%); border-bottom: 1px solid #eef0f3;">
					<div class="container h-full">
						<div class="flex-col-l-m h-full p-t-70 p-b-30 respon5">
							<div class="layer-slick1 animated visible-false" data-appear="fadeInDown" data-delay="0">
								<span class="stext-101 respon2" style="color: #64748b; font-size: 14px; font-weight: 700; letter-spacing: 2.5px; text-transform: uppercase;">
									Quality Essentials
								</span>
							</div>
								
							<div class="layer-slick1 animated visible-false" data-appear="fadeInUp" data-delay="800">
								<h2 class="ltext-201 respon1" style="color: #111827; font-size: 54px; font-weight: 800; letter-spacing: -1.5px; padding-top: 14px; padding-bottom: 32px; line-height: 1.15;">
									<?= htmlspecialchars($siteBrand, ENT_QUOTES, 'UTF-8') ?>
								</h2>
							</div>
								
							<div class="layer-slick1 animated visible-false" data-appear="zoomIn" data-delay="1600">
								<a href="<?= htmlspecialchars(route('shop'), ENT_QUOTES, 'UTF-8') ?>" class="hero-shop-btn flex-c-m stext-101 trans-04">
									Shop Now
								</a>
							</div>
						</div>
					</div>
				</div>
			<?php endif; ?>
		</div>
	</div>
</section>
<?php endif; ?>

<!-- =================== CATEGORY BANNER CARDS =================== -->
<?php if ($showCategories && (!empty($categoryBanners) || !empty($categories))): ?>
<section class="sec-banner bg0 p-t-60 p-b-40">
	<div class="container">
		<div class="d-flex justify-content-between align-items-end m-b-25">
			<div>
				<h3 class="ltext-103 cl5" style="font-size: 26px;">Shop by Category</h3>
				<p class="stext-102 cl6 m-t-4">Explore our curated collections</p>
			</div>
			<a href="<?= htmlspecialchars(route('shop'), ENT_QUOTES, 'UTF-8') ?>" class="stext-101 cl2 hov-cl1 trans-04">
				All Products <i class="zmdi zmdi-arrow-right m-l-4"></i>
			</a>
		</div>

		<div class="jp-cat-grid">
			<?php if (!empty($categoryBanners)): ?>
				<?php 
				foreach ($categoryBanners as $b): 
					$bImg    = !empty($b['image']) ? banner_image_url($b['image']) : '';
					$bTitle  = $b['title'];
					$bSub    = $b['subtitle'] ?? '';
					$bUrl    = !empty($b['button_url']) ? $b['button_url'] : route('shop');

					$displaySub = $bSub;
					$matchedCount = null;
					$matchedCat = null;
					if (!empty($categories)) {
						$urlSlug = null;
						$urlCatId = null;
						if (!empty($bUrl)) {
							if (preg_match('/[?&]slug=([^&#]+)/', $bUrl, $m)) {
								$urlSlug = urldecode($m[1]);
							} elseif (preg_match('#/(?:category|shop)/([^/?&#]+)#', $bUrl, $m)) {
								$urlSlug = urldecode($m[1]);
							} elseif (preg_match('/[?&](?:category|cat|cat_id|category_id)=([^&#]+)/', $bUrl, $m)) {
								$val = urldecode($m[1]);
								if (is_numeric($val)) {
									$urlCatId = (int)$val;
								} else {
									$urlSlug = $val;
								}
							}
						}

						if ($urlCatId) {
							foreach ($categories as $cat) {
								if ((int)$cat['id'] === $urlCatId) {
									$matchedCat = $cat;
									break;
								}
							}
						}

						if (!$matchedCat && $urlSlug) {
							foreach ($categories as $cat) {
								if (strcasecmp($cat['slug'], $urlSlug) === 0) {
									$matchedCat = $cat;
									break;
								}
							}
						}

						if (!$matchedCat) {
							foreach ($categories as $cat) {
								if (strcasecmp($cat['name'], $bTitle) === 0 || strcasecmp($cat['slug'], slugify($bTitle)) === 0) {
									$matchedCat = $cat;
									break;
								}
							}
						}

						if (!$matchedCat) {
							foreach ($categories as $cat) {
								if (preg_match('/\b' . preg_quote($cat['name'], '/') . '\b/i', $bTitle) ||
								    preg_match('/\b' . preg_quote($bTitle, '/') . '\b/i', $cat['name'])) {
									$matchedCat = $cat;
									break;
								}
							}
						}

						if ($matchedCat) {
							$matchedCount = (int)($matchedCat['product_count'] ?? 0);
						}
					}

					if ($matchedCount === null) {
						try {
							$term = '%' . strtolower(trim($bTitle)) . '%';
							$stmtCnt = $pdo->prepare("SELECT COUNT(*) FROM products p WHERE (p.category_id IN (SELECT id FROM categories WHERE LOWER(name) LIKE :term1 OR LOWER(slug) LIKE :term2) OR LOWER(p.tags) LIKE :term3) AND " . \App\Domain\Catalog\Visibility::publicSql('p'));
							$stmtCnt->execute([':term1' => $term, ':term2' => $term, ':term3' => $term]);
							$matchedCount = (int)$stmtCnt->fetchColumn();
						} catch (Throwable $e) {}
					}

					if ($matchedCount !== null && $matchedCount > 0) {
						$displaySub = $matchedCount === 1 ? '1 Product' : "{$matchedCount} Products";
					} elseif (!empty($bSub)) {
						$displaySub = $bSub;
					} elseif (!empty($matchedCat['description'])) {
						$displaySub = $matchedCat['description'];
					} else {
						$displaySub = 'Explore Collection';
					}
					$initial = strtoupper(mb_substr(trim($bTitle), 0, 1));
				?>
				<a href="<?= htmlspecialchars($bUrl, ENT_QUOTES, 'UTF-8') ?>" class="jp-cat-card">
					<div class="jp-cat-media">
						<?php if ($bImg): ?>
							<img src="<?= htmlspecialchars($bImg, ENT_QUOTES, 'UTF-8') ?>" alt="<?= htmlspecialchars($bTitle, ENT_QUOTES, 'UTF-8') ?>" loading="lazy">
						<?php else: ?>
							<div class="jp-cat-placeholder">
								<span class="jp-cat-monogram"><?= htmlspecialchars($initial, ENT_QUOTES, 'UTF-8') ?></span>
							</div>
						<?php endif; ?>
					</div>
					<div class="jp-cat-body">
						<div class="jp-cat-info">
							<?php
								$catTitleFont = trim((string)($b['title_font'] ?? 'inherit'));
								$catTitleFontCss = ($catTitleFont !== '' && $catTitleFont !== 'inherit') ? ' style="font-family: ' . htmlspecialchars($catTitleFont, ENT_QUOTES, 'UTF-8') . ';"' : '';
							?>
							<h4 class="jp-cat-title"<?= $catTitleFontCss ?>><?= htmlspecialchars($bTitle, ENT_QUOTES, 'UTF-8') ?></h4>
							<?php if ($displaySub !== ''): ?>
								<span class="jp-cat-sub"><?= htmlspecialchars($displaySub, ENT_QUOTES, 'UTF-8') ?></span>
							<?php endif; ?>
						</div>
						<span class="jp-cat-arrow" aria-hidden="true">
							<i class="zmdi zmdi-arrow-right"></i>
						</span>
					</div>
				</a>
				<?php endforeach; ?>
			<?php else: ?>
				<?php 
				$bannerCats = array_slice($categories, 0, 6);
				foreach ($bannerCats as $cat): 
					$catImg = !empty($cat['image']) ? category_image_url($cat['image']) : '';
					$pCount = (int)($cat['product_count'] ?? 0);
					$catSub = ($pCount > 0)
						? ($pCount === 1 ? '1 Product' : "{$pCount} Products")
						: (!empty($cat['description']) ? $cat['description'] : 'Explore Collection');
					$initial = strtoupper(mb_substr(trim($cat['name']), 0, 1));
				?>
				<a href="<?= htmlspecialchars(route('category', ['slug' => $cat['slug']]), ENT_QUOTES, 'UTF-8') ?>" class="jp-cat-card">
					<div class="jp-cat-media">
						<?php if ($catImg): ?>
							<img src="<?= htmlspecialchars($catImg, ENT_QUOTES, 'UTF-8') ?>" alt="<?= htmlspecialchars($cat['name'], ENT_QUOTES, 'UTF-8') ?>" loading="lazy">
						<?php else: ?>
							<div class="jp-cat-placeholder">
								<span class="jp-cat-monogram"><?= htmlspecialchars($initial, ENT_QUOTES, 'UTF-8') ?></span>
							</div>
						<?php endif; ?>
					</div>
					<div class="jp-cat-body">
						<div class="jp-cat-info">
							<h4 class="jp-cat-title"><?= htmlspecialchars($cat['name'], ENT_QUOTES, 'UTF-8') ?></h4>
							<span class="jp-cat-sub"><?= htmlspecialchars($catSub, ENT_QUOTES, 'UTF-8') ?></span>
						</div>
						<span class="jp-cat-arrow" aria-hidden="true">
							<i class="zmdi zmdi-arrow-right"></i>
						</span>
					</div>
				</a>
				<?php endforeach; ?>
			<?php endif; ?>
		</div>
	</div>
</section>
<?php endif; ?>

<!-- =================== PROMO STRIP CARDS =================== -->
<?php if (!empty($promoBanners)): ?>
<section class="jp-promo-strip-sec bg0 p-t-10 p-b-40">
	<div class="container">
		<div class="jp-promo-grid <?= count($promoBanners) === 1 ? 'jp-promo-grid-single' : '' ?>">
			<?php foreach ($promoBanners as $pIdx => $pb):
				$pImg      = !empty($pb['image']) ? banner_image_url($pb['image']) : '';
				$pTitle    = !empty($pb['title']) ? $pb['title'] : 'Featured Offer';
				$pSub      = trim((string)($pb['subtitle'] ?? ''));
				$pBtnText  = !empty($pb['button_text']) ? $pb['button_text'] : 'Shop now';
				$pBtnUrl   = !empty($pb['button_url']) ? $pb['button_url'] : route('shop');
				$pTitleCol = !empty($pb['title_color']) ? $pb['title_color'] : '#ffffff';
				$pTitleFont = trim((string)($pb['title_font'] ?? 'inherit'));
				$pTitleFontCss = ($pTitleFont !== '' && $pTitleFont !== 'inherit') ? ' font-family: ' . htmlspecialchars($pTitleFont, ENT_QUOTES, 'UTF-8') . ';' : '';
				$pSubCol   = !empty($pb['subtitle_color']) ? $pb['subtitle_color'] : 'rgba(255,255,255,0.85)';
				$pBtnBg    = !empty($pb['button_bg_color']) ? $pb['button_bg_color'] : '#ffffff';
				$pBtnTxt   = !empty($pb['button_text_color']) ? $pb['button_text_color'] : '#0f172a';
				$fallbackBg = ($pIdx % 2 === 0)
					? 'linear-gradient(135deg, #0b2447 0%, #19376d 100%)'
					: 'linear-gradient(135deg, #dc2626 0%, #ef4444 100%)';
			?>
			<a href="<?= htmlspecialchars($pBtnUrl, ENT_QUOTES, 'UTF-8') ?>" class="jp-promo-card" style="<?= $pImg === '' ? 'background: ' . $fallbackBg . ';' : 'background: #0f172a;' ?>">
				<?php if ($pImg !== ''): ?>
					<?php $pSet = image_variant_srcset($pb['image'], ['mobile' => 800, 'desktop' => 1600]); ?>
					<img src="<?= htmlspecialchars($pImg, ENT_QUOTES, 'UTF-8') ?>" <?php if ($pSet !== ''): ?>srcset="<?= htmlspecialchars($pSet, ENT_QUOTES, 'UTF-8') ?>" sizes="(max-width: 767px) 100vw, 575px"<?php endif; ?> alt="<?= htmlspecialchars($pTitle, ENT_QUOTES, 'UTF-8') ?>" class="jp-promo-bg" loading="lazy">
					<div class="jp-promo-overlay"></div>
				<?php endif; ?>
				<div class="jp-promo-content">
					<?php if ($pSub !== ''): ?>
						<span class="jp-promo-eyebrow" style="color: <?= htmlspecialchars($pSubCol, ENT_QUOTES, 'UTF-8') ?>;">
							<?= htmlspecialchars($pSub, ENT_QUOTES, 'UTF-8') ?>
						</span>
					<?php endif; ?>
					<h3 class="jp-promo-title" style="color: <?= htmlspecialchars($pTitleCol, ENT_QUOTES, 'UTF-8') ?>;<?= $pTitleFontCss ?>">
						<?= htmlspecialchars($pTitle, ENT_QUOTES, 'UTF-8') ?>
					</h3>
					<span class="jp-promo-btn" style="background-color: <?= htmlspecialchars($pBtnBg, ENT_QUOTES, 'UTF-8') ?>; color: <?= htmlspecialchars($pBtnTxt, ENT_QUOTES, 'UTF-8') ?>;">
						<?= htmlspecialchars($pBtnText, ENT_QUOTES, 'UTF-8') ?>
					</span>
				</div>
			</a>
			<?php endforeach; ?>
		</div>
	</div>
</section>
<?php endif; ?>

<!-- =================== NEW ARRIVALS SECTION =================== -->
<?php if ($showNewArrivals): ?>
<section class="bg0 p-t-23 p-b-140">
	<div class="container">
		<div class="p-b-10">
			<h3 class="ltext-103 cl5">
				<?= htmlspecialchars(setting('home_new_arrivals_title', 'New Arrivals'), ENT_QUOTES, 'UTF-8') ?>
			</h3>
		</div>

		<div class="flex-w flex-sb-m p-b-52">
			<div class="flex-w flex-l-m filter-tope-group m-tb-10">
				<button class="stext-106 cl6 hov1 bor3 trans-04 m-r-32 m-tb-5 how-active1" data-filter="*">
					All
				</button>

				<?php foreach ($categories as $cat): ?>
				<button class="stext-106 cl6 hov1 bor3 trans-04 m-r-32 m-tb-5" data-filter=".<?= htmlspecialchars($cat['slug'], ENT_QUOTES, 'UTF-8') ?>">
					<?= htmlspecialchars($cat['name'], ENT_QUOTES, 'UTF-8') ?>
				</button>
				<?php endforeach; ?>
			</div>

			<div class="flex-w flex-c-m m-tb-10">
				<div class="flex-c-m stext-106 cl6 size-104 bor4 pointer hov-btn3 trans-04 m-r-8 m-tb-4 js-show-filter">
					<i class="icon-filter cl2 m-r-6 fs-15 trans-04 zmdi zmdi-filter-list"></i>
					<i class="icon-close-filter cl2 m-r-6 fs-15 trans-04 zmdi zmdi-close dis-none"></i>
					 Filter
				</div>

				<div class="flex-c-m stext-106 cl6 size-105 bor4 pointer hov-btn3 trans-04 m-tb-4 js-show-search">
					<i class="icon-search cl2 m-r-6 fs-15 trans-04 zmdi zmdi-search"></i>
					<i class="icon-close-search cl2 m-r-6 fs-15 trans-04 zmdi zmdi-close dis-none"></i>
					Search
				</div>
			</div>
			
			<!-- Search product -->
			<div class="dis-none panel-search w-full p-t-10 p-b-15">
				<form action="<?= htmlspecialchars(route('shop'), ENT_QUOTES, 'UTF-8') ?>" method="GET" class="bor8 dis-flex p-l-15">
					<button type="submit" class="size-113 flex-c-m fs-16 cl2 hov-cl1 trans-04" aria-label="Search">
						<i class="zmdi zmdi-search"></i>
					</button>

					<input class="mtext-107 cl2 size-114 plh2 p-r-15" type="text" name="q" placeholder="Search products...">
				</form>	
			</div>

			<!-- Filter Drawer -->
			<div class="dis-none panel-filter w-full p-t-10">
				<div class="wrap-filter flex-w bg6 w-full p-lr-40 p-t-27 p-lr-15-sm">
					<div class="filter-col1 p-r-15 p-b-27">
						<div class="mtext-102 cl2 p-b-15">
							Sort By
						</div>
						<ul>
							<li class="p-b-6">
								<a href="<?= htmlspecialchars(route('shop', ['sort' => 'newest']), ENT_QUOTES, 'UTF-8') ?>" class="filter-link stext-106 trans-04">Newness</a>
							</li>
							<li class="p-b-6">
								<a href="<?= htmlspecialchars(route('shop', ['sort' => 'best_selling']), ENT_QUOTES, 'UTF-8') ?>" class="filter-link stext-106 trans-04">Popularity</a>
							</li>
							<li class="p-b-6">
								<a href="<?= htmlspecialchars(route('shop', ['sort' => 'price_asc']), ENT_QUOTES, 'UTF-8') ?>" class="filter-link stext-106 trans-04">Price: Low to High</a>
							</li>
							<li class="p-b-6">
								<a href="<?= htmlspecialchars(route('shop', ['sort' => 'price_desc']), ENT_QUOTES, 'UTF-8') ?>" class="filter-link stext-106 trans-04">Price: High to Low</a>
							</li>
						</ul>
					</div>

					<div class="filter-col2 p-r-15 p-b-27">
						<div class="mtext-102 cl2 p-b-15">
							Price Range
						</div>
						<ul>
							<li class="p-b-6">
								<a href="<?= htmlspecialchars(route('shop'), ENT_QUOTES, 'UTF-8') ?>" class="filter-link stext-106 trans-04">All Prices</a>
							</li>
							<li class="p-b-6">
								<a href="<?= htmlspecialchars(route('shop', ['min_price' => 0, 'max_price' => 500]), ENT_QUOTES, 'UTF-8') ?>" class="filter-link stext-106 trans-04">Under 500</a>
							</li>
							<li class="p-b-6">
								<a href="<?= htmlspecialchars(route('shop', ['min_price' => 500, 'max_price' => 1500]), ENT_QUOTES, 'UTF-8') ?>" class="filter-link stext-106 trans-04">500 - 1,500</a>
							</li>
							<li class="p-b-6">
								<a href="<?= htmlspecialchars(route('shop', ['min_price' => 1500]), ENT_QUOTES, 'UTF-8') ?>" class="filter-link stext-106 trans-04">1,500+</a>
							</li>
						</ul>
					</div>

					<div class="filter-col3 p-r-15 p-b-27">
						<div class="mtext-102 cl2 p-b-15">
							Categories
						</div>
						<ul>
							<?php foreach ($categories as $cat): ?>
							<li class="p-b-6">
								<a href="<?= htmlspecialchars(route('category', ['slug' => $cat['slug']]), ENT_QUOTES, 'UTF-8') ?>" class="filter-link stext-106 trans-04">
									<?= htmlspecialchars($cat['name'], ENT_QUOTES, 'UTF-8') ?>
								</a>
							</li>
							<?php endforeach; ?>
						</ul>
					</div>
				</div>
			</div>
		</div>

		<?php if (!empty($newArrivalProducts)): ?>
			<div class="row isotope-grid">
				<?php foreach ($newArrivalProducts as $pid => $p): 
					$productCardExtraClass = implode(' ', $productTags[$pid] ?? []);
					include __DIR__ . '/includes/partials/product_card.php';
				endforeach; ?>
			</div>

			<!-- View All Products -->
			<div class="flex-c-m flex-w w-full p-t-45">
				<a href="<?= htmlspecialchars(route('shop', ['sort' => 'newest']), ENT_QUOTES, 'UTF-8') ?>" class="view-all-products-btn flex-c-m stext-101 trans-04">
					View All Products <i class="zmdi zmdi-arrow-right m-l-8 fs-16"></i>
				</a>
			</div>
		<?php else: ?>
			<div class="row">
				<div class="col-12 text-center p-tb-80 empty-products-state">
					<div class="empty-state-icon m-b-20">
						<i class="zmdi zmdi-shopping-basket cl6" style="font-size: 64px;"></i>
					</div>
					<h4 class="mtext-105 cl2 p-b-10 font-weight-bold">No new arrivals yet</h4>
					<p class="stext-115 cl6 p-b-25" style="max-width: 520px; margin: 0 auto 25px auto;">
						We are preparing our latest collection drops. Check back soon or explore our full catalog.
					</p>
					<a href="<?= htmlspecialchars(route('shop'), ENT_QUOTES, 'UTF-8') ?>" class="flex-c-m stext-101 cl0 size-101 bg1 bor1 hov-btn1 p-lr-15 trans-04 m-auto" style="max-width: 220px; border-radius: 25px;">
						Browse Shop
					</a>
				</div>
			</div>
		<?php endif; ?>
	</div>
</section>
<?php endif; ?>

<!-- =================== FEATURED PRODUCTS SECTION =================== -->
<?php if ($showFeatured && !empty($featured)): ?>
<section class="bg0 p-t-20 p-b-80">
	<div class="container">
		<div class="d-flex justify-content-between align-items-end p-b-30">
			<div>
				<h3 class="ltext-103 cl5">Featured Products</h3>
				<p class="stext-102 cl6 m-t-4">Handpicked essentials curated for you</p>
			</div>
			<a href="<?= htmlspecialchars(route('shop'), ENT_QUOTES, 'UTF-8') ?>" class="stext-101 cl2 hov-cl1 trans-04">
				View All <i class="zmdi zmdi-arrow-right m-l-4"></i>
			</a>
		</div>
		<div class="row">
			<?php foreach ($featured as $p):
				$productCardExtraClass = '';
				include __DIR__ . '/includes/partials/product_card.php';
			endforeach; ?>
		</div>
	</div>
</section>
<?php endif; ?>

<!-- =================== BEST SELLERS SECTION =================== -->
<?php if ($showBestSellers && !empty($bestSellers)): ?>
<section class="bg0 p-t-20 p-b-80">
	<div class="container">
		<div class="d-flex justify-content-between align-items-end p-b-30">
			<div>
				<h3 class="ltext-103 cl5">Best Sellers</h3>
				<p class="stext-102 cl6 m-t-4">Most popular picks loved by customers</p>
			</div>
			<a href="<?= htmlspecialchars(route('shop', ['sort' => 'best_selling']), ENT_QUOTES, 'UTF-8') ?>" class="stext-101 cl2 hov-cl1 trans-04">
				View All <i class="zmdi zmdi-arrow-right m-l-4"></i>
			</a>
		</div>
		<div class="row">
			<?php foreach ($bestSellers as $p):
				$productCardExtraClass = '';
				include __DIR__ . '/includes/partials/product_card.php';
			endforeach; ?>
		</div>
	</div>
</section>
<?php endif; ?>

<!-- =================== CUSTOM PRODUCT GRIDS =================== -->
<?php foreach ($customSections as $cSec): ?>
<section class="bg0 p-t-20 p-b-80" aria-label="<?= htmlspecialchars($cSec['title'], ENT_QUOTES, 'UTF-8') ?>">
	<div class="container">
		<div class="d-flex justify-content-between align-items-end p-b-30">
			<div>
				<h3 class="ltext-103 cl5"><?= htmlspecialchars($cSec['title'], ENT_QUOTES, 'UTF-8') ?></h3>
				<?php if (!empty($cSec['subtitle'])): ?>
					<p class="stext-102 cl6 m-t-4"><?= htmlspecialchars($cSec['subtitle'], ENT_QUOTES, 'UTF-8') ?></p>
				<?php endif; ?>
			</div>
			<a href="<?= htmlspecialchars(route('shop'), ENT_QUOTES, 'UTF-8') ?>" class="stext-101 cl2 hov-cl1 trans-04">
				View All <i class="zmdi zmdi-arrow-right m-l-4"></i>
			</a>
		</div>
		<div class="row">
			<?php foreach ($cSec['products'] as $p):
				$productCardExtraClass = '';
				include __DIR__ . '/includes/partials/product_card.php';
			endforeach; ?>
		</div>
	</div>
</section>
<?php endforeach; ?>

<!-- =================== CUSTOMER REVIEWS STRIP =================== -->
<?php if ($showReviews && !empty($homeReviews)): ?>
<section class="sec-reviews bg0 p-b-100" aria-label="Customer Reviews">
  <div class="container">
    <div class="p-b-32 text-center">
      <h3 class="ltext-103 cl5">
        Loved by Our Community
      </h3>
      <p class="stext-102 cl6 p-t-6">Real experiences from verified shoppers</p>
    </div>

    <div class="row">
      <?php foreach ($homeReviews as $hr): ?>
        <div class="col-sm-6 col-lg-3 p-b-30">
          <div class="bor10 bg0 p-lr-25 p-tb-25 h-full flex-col-sb" style="border-radius: 8px; box-shadow: 0 2px 10px rgba(0,0,0,0.03);">
            <div>
              <div class="cl1 fs-14 m-b-10">
                <?php for ($i = 1; $i <= (int)$hr['rating']; $i++): ?>
                  <i class="zmdi zmdi-star" style="color: #f59e0b;"></i>
                <?php endfor; ?>
              </div>
              <h4 class="stext-101 cl2 font-weight-bold m-b-8">
                "<?= htmlspecialchars($hr['title'], ENT_QUOTES, 'UTF-8') ?>"
              </h4>
              <p class="stext-102 cl6 m-b-16" style="line-height: 1.6;">
                <?= htmlspecialchars(mb_substr($hr['body'], 0, 110), ENT_QUOTES, 'UTF-8') ?><?= mb_strlen($hr['body']) > 110 ? '...' : '' ?>
              </p>
            </div>
            <div class="flex-w flex-sb-m p-t-15 bor12">
              <span class="stext-111 cl2 font-weight-bold"><?= htmlspecialchars($hr['author_name'], ENT_QUOTES, 'UTF-8') ?></span>
              <a href="<?= htmlspecialchars(route('product', ['slug' => $hr['product_slug']]), ENT_QUOTES, 'UTF-8') ?>" class="stext-111 cl8 hov-cl1 trans-04 text-truncate" style="max-width: 110px;" title="<?= htmlspecialchars($hr['product_name'], ENT_QUOTES, 'UTF-8') ?>">
                <?= htmlspecialchars($hr['product_name'], ENT_QUOTES, 'UTF-8') ?>
              </a>
            </div>
          </div>
        </div>
      <?php endforeach; ?>
    </div>
  </div>
</section>
<?php endif; ?>

<?php include __DIR__ . '/includes/partials/footer.php'; ?>
