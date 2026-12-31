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
