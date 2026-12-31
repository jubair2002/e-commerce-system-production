<?php
/**
 * Cart page body. Rendered by coza_render_cart_page() for the full page and for live updates.
 * Expects: $cart, $totals, $alerts, $shippingMethods, $selectedShippingId, $freeShippingThreshold.
 * Every control also works as a plain form post when scripts are unavailable.
 */
?>
<?php if (!empty($alerts)): ?>
	<div class="alert alert-warning p-lr-20 p-tb-12 m-b-20" role="alert" style="border-radius: 10px;">
		<?php foreach ($alerts as $alt): ?>
			<div><?= e($alt) ?></div>
		<?php endforeach; ?>
	</div>
<?php endif; ?>

<?php if (empty($cart['items'])): ?>
	<div class="cart-empty-card">
		<div class="cart-empty-icon">
			<i class="zmdi zmdi-shopping-cart"></i>
		</div>
		<h2 class="cart-empty-title">Your cart is currently empty</h2>
		<p class="cart-empty-text">Find something you like and it will show up here.</p>
		<a href="<?= e(route('shop')) ?>" class="cart-empty-btn">
			<i class="zmdi zmdi-shopping-basket"></i> Start Shopping
		</a>
	</div>
<?php else: ?>
	<?php if ($freeShippingThreshold !== null):
		$qualifies = ($totals['discounted_subtotal'] >= $freeShippingThreshold);
		$diff = max(0, $freeShippingThreshold - $totals['discounted_subtotal']);
		$pct = min(100, round(($totals['discounted_subtotal'] / $freeShippingThreshold) * 100));
	?>
		<div class="cart-free-shipping-card">
			<div class="cart-free-shipping-header">
				<span class="cart-free-shipping-title">
					<?php if ($qualifies): ?>
						<i class="zmdi zmdi-check-circle fs-18 text-success"></i> <span>You unlocked <strong>FREE Delivery!</strong></span>
					<?php else: ?>
						<i class="zmdi zmdi-truck fs-18"></i> <span>Add <strong><?= price($diff) ?></strong> more to qualify for <strong>FREE Delivery</strong></span>
					<?php endif; ?>
				</span>
				<span class="cart-free-shipping-pct"><?= $pct ?>%</span>
			</div>
			<div class="cart-free-shipping-track">
				<div class="cart-free-shipping-bar<?= $qualifies ? ' is-full' : '' ?>" style="width: <?= $pct ?>%;"></div>
			</div>
		</div>
	<?php endif; ?>

	<div class="row">
		<!-- Left Column: Cart Lines -->
		<div class="col-lg-8 m-b-30">
			<form method="post" action="<?= e(route('cart')) ?>" id="cozaCartForm">
				<?= csrf_field() ?>
				<input type="hidden" name="action" value="update">
				<!-- First button in the form, so Enter in a quantity box saves instead of removing a line -->
				<button type="submit" class="sr-only" tabindex="-1" aria-hidden="true">Save quantities</button>

				<div class="cart-items-card">
					<table class="cart-table">
						<thead>
							<tr>
								<th>Product</th>
								<th class="text-right">Price</th>
								<th class="text-center">Quantity</th>
								<th class="text-right">Total</th>
								<th><span class="sr-only">Remove</span></th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ($cart['items'] as $item):
								$cKey = (string)$item['cart_key'];
								$pImg = product_image_url($item['image'] ?? null, 'thumbnail', (int)$item['product_id']);
								$pUrl = !empty($item['product']['slug']) ? route('product', ['slug' => $item['product']['slug']]) : route('cart');
							?>
							<tr data-cart-row="<?= e($cKey) ?>" data-cart-name="<?= e($item['product_name']) ?>">
								<td class="cart-product-cell-td">
									<div class="cart-product-cell">
										<a href="<?= e($pUrl) ?>" class="cart-product-thumb" tabindex="-1" aria-hidden="true">
											<img src="<?= e($pImg) ?>" alt="" width="68" height="68">
										</a>
										<div class="cart-product-info">
											<a href="<?= e($pUrl) ?>" class="cart-product-title"><?= e($item['product_name']) ?></a>
											<?php if (!empty($item['variant_label'])): ?>
												<span class="cart-product-variant"><?= e($item['variant_label']) ?></span>
											<?php endif; ?>
											<?php if (!empty($item['sku'])): ?>
												<span class="cart-product-sku">SKU: <?= e($item['sku']) ?></span>
											<?php endif; ?>
										</div>
									</div>
								</td>

								<td class="cart-price-cell-td text-right">
									<span class="cart-price-cell"><?= price((float)$item['unit_price']) ?></span>
								</td>

								<td class="cart-stepper-cell-td text-center">
									<?= cart_stepper_html($item) ?>
									<?php if ((int)$item['qty'] >= (int)$item['available_qty']): ?>
										<span class="cart-stock-note">No more in stock</span>
									<?php endif; ?>
								</td>

								<td class="cart-total-cell-td text-right">
									<span class="cart-total-cell"><?= price((float)$item['line_total']) ?></span>
								</td>

								<td class="cart-remove-cell-td text-center">
									<button type="submit" name="remove_key" value="<?= e($cKey) ?>" class="cart-remove-btn" data-cart-remove title="Remove" aria-label="Remove <?= e($item['product_name']) ?>">
										<i class="zmdi zmdi-delete"></i>
									</button>
								</td>
							</tr>
							<?php endforeach; ?>
						</tbody>
					</table>

					<div class="cart-actions-bar">
						<a href="<?= e(route('shop')) ?>" class="cart-continue-btn">
							<i class="zmdi zmdi-arrow-left"></i> Continue Shopping
						</a>
						<noscript><button type="submit" class="cart-continue-btn">Update Cart</button></noscript>
						<button type="submit" name="action" value="clear" class="cart-clear-btn" data-cart-clear>Clear cart</button>
					</div>
				</div>
			</form>

			<!-- Coupon Box -->
			<div class="cart-coupon-card">
				<h5 class="cart-coupon-title">
					<i class="zmdi zmdi-label fs-16"></i> Have a promo or coupon code?
				</h5>
				<?php if (!empty($totals['coupon'])): ?>
					<div class="cart-coupon-applied">
						<span class="cart-coupon-applied-text">
							<i class="zmdi zmdi-check-circle fs-16"></i> <span>Coupon <strong><?= e($totals['coupon']['code']) ?></strong> applied (-<?= price($totals['discount']) ?>)</span>
						</span>
						<form method="post" action="<?= e(route('cart')) ?>" class="m-0" data-cart-form>
							<?= csrf_field() ?>
							<input type="hidden" name="action" value="remove_coupon">
							<button type="submit" class="cart-coupon-remove-btn">Remove</button>
						</form>
					</div>
				<?php else: ?>
					<form method="post" action="<?= e(route('cart')) ?>" class="cart-coupon-form" data-cart-form>
						<?= csrf_field() ?>
						<input type="hidden" name="action" value="apply_coupon">
						<input class="cart-coupon-input" type="text" name="coupon_code" placeholder="Enter coupon code" aria-label="Coupon code" autocomplete="off" autocapitalize="characters" required>
						<button type="submit" class="cart-coupon-btn">Apply Coupon</button>
					</form>
					<p class="cart-coupon-error" data-cart-error role="alert"><?= e($totals['coupon_error'] ?? '') ?></p>
				<?php endif; ?>
			</div>
		</div>

		<!-- Right Column: Order Summary (Sticky Sidebar) -->
		<div class="col-lg-4 m-b-50">
			<div class="cart-summary-card">
				<h3 class="cart-summary-title">Order Summary</h3>

				<div class="cart-summary-row">
					<span class="cart-summary-label">Subtotal</span>
					<span class="cart-summary-val" id="cartSummarySubtotal"><?= price($totals['subtotal']) ?></span>
				</div>

				<?php if ($totals['discount'] > 0): ?>
				<div class="cart-summary-row">
					<span class="cart-summary-discount-label">Coupon Discount</span>
					<span class="cart-summary-discount-val">-<?= price($totals['discount']) ?></span>
				</div>
				<?php endif; ?>

				<div class="cart-summary-row">
					<span class="cart-summary-label">Shipping</span>
					<span class="cart-summary-val" id="cartSummaryShipping">
						<?= $totals['shipping_fee'] > 0 ? price($totals['shipping_fee']) : '<span class="text-success font-weight-bold">Free</span>' ?>
					</span>
				</div>

				<?php if (!empty($shippingMethods)): ?>
					<form method="post" action="<?= e(route('cart')) ?>" data-cart-form>
						<?= csrf_field() ?>
						<input type="hidden" name="action" value="set_shipping">
						<select class="cart-shipping-select" name="shipping_method_id" aria-label="Delivery area" data-cart-shipping>
							<?php foreach ($shippingMethods as $sm):
								$isFree = ($sm['free_over'] !== null && (float)$sm['free_over'] > 0 && $totals['discounted_subtotal'] >= (float)$sm['free_over']);
								$costStr = $isFree ? 'Free' : price((float)$sm['cost']);
							?>
								<option value="<?= (int)$sm['id'] ?>" <?= ((int)$sm['id'] === (int)$selectedShippingId) ? 'selected' : '' ?>>
									<?= e($sm['name']) ?> (<?= $costStr ?>)
								</option>
							<?php endforeach; ?>
						</select>
						<noscript><button type="submit" class="cart-coupon-btn m-t-10">Update delivery</button></noscript>
					</form>
				<?php endif; ?>

				<hr class="cart-summary-divider">

				<div class="cart-summary-total-row">
					<span class="cart-summary-total-label">Total</span>
					<span class="cart-summary-total-val" id="cartSummaryTotal"><?= price($totals['total']) ?></span>
				</div>

				<a href="<?= e(route('checkout')) ?>" class="cart-checkout-btn" data-cart-go data-cart-checkout>
					<i class="zmdi zmdi-lock fs-18"></i> Proceed to Checkout
				</a>

				<div class="cart-trust-note">
					<i class="zmdi zmdi-shield-check text-success fs-16"></i>
					<span>Cash on Delivery available at checkout</span>
				</div>
			</div>
		</div>
	</div>

	<!-- Phones: total and checkout stay in reach until the summary scrolls into view -->
	<div class="cart-mobile-bar" data-cart-bar>
		<div class="cart-mobile-bar-total">
			<span>Total</span>
			<strong><?= price($totals['total']) ?></strong>
		</div>
		<a href="<?= e(route('checkout')) ?>" class="cart-checkout-btn" data-cart-go>Checkout</a>
	</div>
<?php endif; ?>
