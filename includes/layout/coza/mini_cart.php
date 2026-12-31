<?php
$loadedCart = cart_load();
?>
	<!-- Slide-out Cart Panel (behaviour in assets/coza/js/cart.js) -->
	<div class="wrap-header-cart js-panel-cart">
		<div class="s-full js-hide-cart"></div>

		<div class="header-cart jp-cart-drawer" role="dialog" aria-modal="true" aria-labelledby="cozaMiniCartTitle" tabindex="-1">
			<div class="jp-cart-head">
				<span class="mtext-103 cl2" id="cozaMiniCartTitle">Your Cart (<?= (int)cart_count() ?>)</span>
				<button type="button" class="jp-cart-close js-hide-cart" aria-label="Close cart">
					<i class="zmdi zmdi-close"></i>
				</button>
			</div>

			<div class="jp-cart-body" id="cozaMiniCartContent">
				<?= coza_render_mini_cart($loadedCart, true) ?>
			</div>
		</div>
	</div>

	<!-- Cart messages, with Undo after a removal -->
	<div class="jp-cart-toast" id="cartToast" role="status" aria-live="polite">
		<span data-toast-text></span>
		<button type="button" data-toast-undo hidden>Undo</button>
	</div>

	<!-- Shown after adding a product (filled in by assets/coza/js/cart.js) -->
	<dialog class="jp-added" id="cartAdded" aria-labelledby="cartAddedTitle">
		<div class="jp-added-box">
			<div class="jp-added-head">
				<i class="zmdi zmdi-check jp-added-check" aria-hidden="true"></i>
				<strong id="cartAddedTitle">Added to your cart</strong>
				<button type="button" class="jp-cart-close" data-added-close aria-label="Close">
					<i class="zmdi zmdi-close"></i>
				</button>
			</div>
			<div class="jp-added-item">
				<span class="jp-cart-thumb"><img data-added="image" alt="" width="80" height="80"></span>
				<div class="jp-cart-info">
					<span class="jp-cart-name" data-added="name"></span>
					<span class="jp-cart-variant" data-added="variant"></span>
					<div class="jp-added-row">
						<span data-added="qty"></span>
						<strong data-added="price"></strong>
					</div>
				</div>
			</div>
			<div class="jp-added-row jp-added-total">
				<span data-added="count"></span>
				<strong data-added="subtotal"></strong>
			</div>
			<div class="jp-added-actions">
				<button type="button" class="jp-cart-btn" data-added-close autofocus>Keep Shopping</button>
				<a href="<?= htmlspecialchars(route('cart'), ENT_QUOTES, 'UTF-8') ?>" class="jp-cart-btn jp-added-main" data-cart-go>View Cart</a>
			</div>
		</div>
	</dialog>
