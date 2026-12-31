<?php
/**
 * Cozastore Style Product Card (Block2)
 * Expects $p (product row) in scope.
 */
$pid         = (int)$p['id'];
$onSale      = product_is_on_sale($p);
$discount    = $onSale ? product_discount_percent($p) : 0;
$productType = $p['product_type'] ?? 'simple';
$isSimple    = ($productType === 'simple');
$stock       = (int)($p['calculated_stock'] ?? $p['stock'] ?? 0);
$lowThresh   = (int)($p['low_stock_threshold'] ?? 5);

$saleState   = product_sale_state($p, $stock);
$isPreorder  = $saleState === 'preorder';
$isBackorder = $saleState === 'backorder';
$isSoldOut   = $saleState === 'sold_out';
$buyLabel    = $isPreorder ? 'Pre-Order' : 'Buy Now';

$primaryImg   = (!empty($p['image']) && function_exists('image_get_variant')) ? (image_get_variant((string)$p['image'], 400, 'webp') ?: product_image_url($p['image'] ?? null, 'thumbnail', $pid)) : product_image_url($p['image'] ?? null, 'thumbnail', $pid);
$fullImg      = product_image_url($p['image'] ?? null, 'full', $pid);
$secondImgRaw = !empty($p['second_image']) ? $p['second_image'] : (function_exists('product_second_image') ? product_second_image($pid) : null);
$secondImg    = !empty($secondImgRaw) ? ((function_exists('image_get_variant') ? image_get_variant((string)$secondImgRaw, 400, 'webp') : null) ?: product_image_url($secondImgRaw, 'thumbnail', $pid)) : null;
$secondFull   = !empty($secondImgRaw) ? product_image_url($secondImgRaw, 'full', $pid) : null;
$cardWidths   = ['thumbnail' => 300, 'card' => 600];
$cardSizes    = '(max-width: 767px) 50vw, (max-width: 991px) 33vw, 270px';
$primarySet   = image_variant_srcset($p['image'] ?? null, $cardWidths);
$secondSet    = image_variant_srcset($secondImgRaw, $cardWidths);
$productUrl   = route('product', ['slug' => $p['slug']]);
$catSlug     = !empty($p['category_slug']) ? $p['category_slug'] : 'all';
$itemCol     = !empty($productCardCol) ? $productCardCol : 'col-6 col-md-4 col-lg-3';
$extraClass  = !empty($productCardExtraClass) ? ' ' . $productCardExtraClass : '';
?>
<div class="<?= htmlspecialchars($itemCol, ENT_QUOTES, 'UTF-8') ?> p-b-20 isotope-item <?= htmlspecialchars($catSlug, ENT_QUOTES, 'UTF-8') ?><?= htmlspecialchars($extraClass, ENT_QUOTES, 'UTF-8') ?>">
	<!-- Block2 -->
	<div class="block2">
		<div class="block2-pic hov-img0 pos-relative">
			<a href="<?= htmlspecialchars($productUrl, ENT_QUOTES, 'UTF-8') ?>" class="dis-block" title="<?= htmlspecialchars($p['name'], ENT_QUOTES, 'UTF-8') ?>">
				<img src="<?= htmlspecialchars($primaryImg, ENT_QUOTES, 'UTF-8') ?>"
				     <?php if ($primarySet !== ''): ?>srcset="<?= htmlspecialchars($primarySet, ENT_QUOTES, 'UTF-8') ?>" sizes="<?= $cardSizes ?>"<?php endif; ?>
				     alt="<?= htmlspecialchars($p['name'], ENT_QUOTES, 'UTF-8') ?>"
				     class="block2-img-primary dis-block w-full trans-04"
				     width="400" height="400"
				     loading="lazy" decoding="async"
				     style="width: 100%; height: auto; aspect-ratio: 1/1; object-fit: cover;"
				     onerror="if(!this.dataset.fallback){this.dataset.fallback='1';this.removeAttribute('srcset');this.src='<?= htmlspecialchars($fullImg, ENT_QUOTES, 'UTF-8') ?>';}">
				<?php if ($secondImg): ?>
				<picture>
				<!-- Touch screens cannot hover, so do not download the hover photo there -->
				<source media="(hover: none)" srcset="data:image/gif;base64,R0lGODlhAQABAAAAACH5BAEKAAEALAAAAAABAAEAAAICTAEAOw==">
				<img src="<?= htmlspecialchars($secondImg, ENT_QUOTES, 'UTF-8') ?>"
				     <?php if ($secondSet !== ''): ?>srcset="<?= htmlspecialchars($secondSet, ENT_QUOTES, 'UTF-8') ?>" sizes="<?= $cardSizes ?>"<?php endif; ?>
				     alt="<?= htmlspecialchars($p['name'], ENT_QUOTES, 'UTF-8') ?> - alternate"
				     class="block2-img-hover pos-absolute ab-t-l dis-block w-full h-full trans-04"
				     width="400" height="400"
				     loading="lazy" decoding="async"
				     style="width: 100%; aspect-ratio: 1/1; object-fit: cover;"
				     onerror="if(!this.dataset.fallback && '<?= htmlspecialchars($secondFull, ENT_QUOTES, 'UTF-8') ?>'){this.dataset.fallback='1';this.removeAttribute('srcset');this.src='<?= htmlspecialchars($secondFull, ENT_QUOTES, 'UTF-8') ?>';}">
				</picture>
				<?php endif; ?>
			</a>

			<?php if ($isPreorder): ?>
				<span class="stext-109 cl0 p-lr-8 p-tb-2 pos-absolute ab-t-l m-2" style="border-radius: 2px; background-color: #0284c7 !important; z-index: 5;">Pre-Order</span>
			<?php elseif ($isSoldOut): ?>
				<span class="stext-109 cl0 bg-dark p-lr-8 p-tb-2 pos-absolute ab-t-l m-2" style="border-radius: 2px; z-index: 5;">Sold Out</span>
			<?php elseif ($isBackorder): ?>
				<span class="stext-109 cl0 p-lr-8 p-tb-2 pos-absolute ab-t-l m-2" style="border-radius: 2px; background-color: #d97706 !important; z-index: 5;">Backorder</span>
			<?php elseif ($onSale && $discount > 0): ?>
				<span class="stext-109 cl0 bg1 p-lr-8 p-tb-2 pos-absolute ab-t-l m-2" style="border-radius: 2px; z-index: 5;">-<?= (int)$discount ?>%</span>
			<?php elseif (!empty($p['featured'])): ?>
				<span class="stext-109 cl0 bg3 p-lr-8 p-tb-2 pos-absolute ab-t-l m-2" style="border-radius: 2px; z-index: 5;">Featured</span>
			<?php endif; ?>
		</div>

		<div class="block2-txt flex-w flex-t p-t-8">
			<div class="block2-txt-child1 flex-col-l">
				<a href="<?= htmlspecialchars($productUrl, ENT_QUOTES, 'UTF-8') ?>" class="stext-104 cl4 hov-cl1 trans-04 js-name-b2 p-b-6 text-truncate d-block w-full" title="<?= htmlspecialchars($p['name'], ENT_QUOTES, 'UTF-8') ?>">
					<?= htmlspecialchars($p['name'], ENT_QUOTES, 'UTF-8') ?>
				</a>

				<div class="price-wrap">
					<?php if ($onSale): ?>
						<span class="stext-105 cl1 font-weight-bold m-r-6"><?= price((float)$p['sale_price']) ?></span>
						<span class="stext-105 cl3" style="text-decoration: line-through; opacity: 0.7;"><?= price((float)$p['price']) ?></span>
					<?php else: ?>
						<span class="stext-105 cl3 font-weight-bold"><?= price((float)$p['price']) ?></span>
					<?php endif; ?>
				</div>
			</div>

			<div class="block2-txt-child2 flex-r p-t-3">
				<a href="#" class="btn-addwish-b2 dis-block pos-relative js-addwish-b2" onclick="window.cozaToggleWishlist(<?= $pid ?>, this); return false;" title="Save to wishlist" aria-label="Save <?= htmlspecialchars($p['name'], ENT_QUOTES, 'UTF-8') ?> to wishlist">
					<img class="icon-heart1 dis-block trans-04" src="<?= htmlspecialchars(url('assets/coza/images/icons/icon-heart-01.png'), ENT_QUOTES, 'UTF-8') ?>" alt="" width="19" height="16">
					<img class="icon-heart2 dis-block trans-04 ab-t-l" src="<?= htmlspecialchars(url('assets/coza/images/icons/icon-heart-02.png'), ENT_QUOTES, 'UTF-8') ?>" alt="" width="19" height="16">
				</a>
			</div>
		</div>

		<!-- Add to Cart / Buy Now: under the price on touch screens, over the photo on hover elsewhere -->
		<div class="block2-action-wrap">
			<?php if ($isSoldOut): ?>
				<div class="block2-actions">
					<a href="<?= htmlspecialchars($productUrl, ENT_QUOTES, 'UTF-8') ?>" class="btn-card-action btn-card-soldout">View Details</a>
				</div>
			<?php elseif (!$isSimple): ?>
				<div class="block2-actions">
					<a href="<?= htmlspecialchars($productUrl, ENT_QUOTES, 'UTF-8') ?>" class="btn-card-action btn-card-cart" title="Select Options">
						<i class="zmdi zmdi-shopping-cart-plus m-r-5"></i> Add to Cart
					</a>
					<a href="<?= htmlspecialchars($productUrl, ENT_QUOTES, 'UTF-8') ?>" class="btn-card-action btn-card-buynow" title="<?= $buyLabel ?>">
						<i class="zmdi zmdi-flash m-r-5"></i> <?= $buyLabel ?>
					</a>
				</div>
			<?php else: ?>
				<div class="block2-actions">
					<button type="button" class="btn-card-action btn-card-cart js-quick-add-cart" data-pid="<?= $pid ?>" title="Add to Cart">
						<i class="zmdi zmdi-shopping-cart-plus m-r-5"></i> Add to Cart
					</button>
					<button type="button" class="btn-card-action btn-card-buynow js-quick-buy-now" data-pid="<?= $pid ?>" title="<?= $buyLabel ?>">
						<i class="zmdi zmdi-flash m-r-5"></i> <?= $buyLabel ?>
					</button>
				</div>
			<?php endif; ?>
		</div>
	</div>
</div>
