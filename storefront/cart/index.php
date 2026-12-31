<?php
/**
 * Shopping Cart (Cozastore Edition).
 * Cozastore table-shopping-cart markup with live quantity stepping, coupon code application,
 * shipping estimate selector, cart totals summary, and clean empty state.
 */
require_once __DIR__ . '/../../includes/shop_bootstrap.php';

$pageTitle = 'Shopping Cart';

$isAjax = (!empty($_GET['ajax']) || (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest'));

// Helper to return JSON in AJAX mode
$respondJson = function (bool $ok, string $message = '', array $extra = []) {
    header('Content-Type: application/json; charset=utf-8');
    $cart = cart_load();
    echo json_encode(array_merge([
        'ok'      => $ok,
        'message' => $message,
        'count'   => cart_count(),
    ], cart_live_state($cart, ($_POST['view'] ?? '') === 'page'), $extra), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
};

// ----- Handle POST actions -----
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    require_csrf();
    $action = $_POST['action'] ?? '';

    if ($action === 'add') {
        $pid = (int)($_POST['product_id'] ?? 0);
        $vid = !empty($_POST['variant_id']) ? (int)$_POST['variant_id'] : null;
        $qty = (int)($_POST['quantity'] ?? $_POST['qty'] ?? 1);

        if ($qty < 1) $qty = 1;
        if ($qty > 99) $qty = 99;

        if ($pid <= 0) {
            if ($isAjax) $respondJson(false, 'Invalid product.');
            flash('danger', 'Invalid product.');
            redirect(route('cart'));
        }

        $product = product_get($pid);
        if (!product_is_publicly_visible($product)) {
            if ($isAjax) $respondJson(false, 'Product not found or inactive.');
            flash('danger', 'This product is no longer available.');
            redirect(route('cart'));
        }

        // Variable product requirement
        if (($product['product_type'] ?? 'simple') === 'variable') {
            if (!$vid) {
                if ($isAjax) $respondJson(false, 'Please select an option before adding to cart.');
                flash('warning', 'Please select an option before adding to cart.');
                redirect(route('product', ['slug' => $product['slug']]));
            }
            $variant = variant_get($vid);
            if (!$variant || (int)$variant['product_id'] !== $pid || $variant['status'] !== 'active') {
                if ($isAjax) $respondJson(false, 'The selected option is not available.');
                flash('warning', 'The selected option is not available.');
                redirect(route('product', ['slug' => $product['slug']]));
            }
            $avail = variant_available_qty($variant, $product);
            $itemName = $product['name'] . ' (' . $variant['label'] . ')';
        } else {
            $avail = product_available_qty($pid);
            $itemName = $product['name'];
            $vid = null;
        }

        if ($avail <= 0) {
            if ($isAjax) $respondJson(false, "\"{$itemName}\" is currently out of stock.");
            flash('warning', "\"{$itemName}\" is currently out of stock.");
            redirect(route('cart'));
        }

        $key = cart_key($pid, $vid);
        $currentInCart = (int)($_SESSION['cart'][$key] ?? 0);
        $targetQty = $currentInCart + $qty;

        if ($targetQty > $avail) {
            $remaining = max(0, $avail - $currentInCart);
            if ($remaining <= 0) {
                $msg = "You already have the maximum available stock ({$avail}) in your cart.";
            } else {
                $msg = "Only {$avail} units available in stock. You can only add {$remaining} more.";
            }
            if ($isAjax) $respondJson(false, $msg);
            flash('warning', $msg);
            redirect(route('product', ['slug' => $product['slug']]));
        } else {
            cart_add($pid, $vid, $qty);
            $msg = "Added \"{$itemName}\" to your cart.";
            if ($isAjax) $respondJson(true, $msg);
            flash('success', $msg);
        }

        $return = (($_POST['action_type'] ?? '') === 'buy_now') ? route('checkout') : route('cart');
        redirect($return);
    }

    if ($action === 'update') {
        if (!empty($_POST['remove_key'])) {
            cart_remove((string)$_POST['remove_key']);
            if ($isAjax) $respondJson(true, 'Item removed.');
            flash('success', 'Item removed from cart.');
        } else {
            $items = $_POST['qty'] ?? [];
            if (is_array($items)) {
                $cartData = cart_load();
                $availMap = [];
                foreach ($cartData['items'] as $ci) {
                    $availMap[(string)$ci['cart_key']] = (int)($ci['available_qty'] ?? 99);
                }
                foreach ($items as $k => $qty) {
                    $q = (int)$qty;
                    if ($q <= 0) {
                        cart_remove((string)$k);
                    } else {
                        $maxAvail = $availMap[(string)$k] ?? 99;
                        if ($maxAvail > 0 && $q > $maxAvail) {
                            $q = $maxAvail;
                            flash('warning', "Quantity capped to maximum available stock ({$maxAvail}).");
                        }
                        cart_set((string)$k, $q);
                    }
                }
            }
            if ($isAjax) $respondJson(true, 'Cart updated.');
            if (empty($_POST['auto_update'])) {
                flash('success', 'Cart updated.');
            }
        }
        redirect(route('cart'));
    }

    if ($action === 'remove') {
        $key = (string)($_POST['cart_key'] ?? '');
        if ($key !== '') {
            cart_remove($key);
        }
        if ($isAjax) $respondJson(true, 'Item removed.');
        flash('success', 'Item removed from cart.');
        redirect(route('cart'));
    }

    if ($action === 'clear') {
        cart_clear();
        unset($_SESSION['applied_coupon']);
        if ($isAjax) $respondJson(true, 'Cart cleared.');
        flash('info', 'Cart cleared.');
        redirect(route('cart'));
    }

    if ($action === 'apply_coupon') {
        $code = trim((string)($_POST['coupon_code'] ?? ''));
        $cart = cart_load();
        $res = coupon_validate($code, $cart['subtotal']);
        if ($res['valid']) {
            $_SESSION['applied_coupon'] = $res['coupon']['code'];
            $msg = 'Coupon "' . htmlspecialchars($res['coupon']['code'], ENT_QUOTES, 'UTF-8') . '" applied! Discount: ' . format_price($res['discount']);
            if ($isAjax) $respondJson(true, $msg);
            flash('success', $msg);
        } else {
            unset($_SESSION['applied_coupon']);
            if ($isAjax) $respondJson(false, $res['error']);
            flash('danger', $res['error']);
        }
        redirect(route('cart'));
    }

    if ($action === 'remove_coupon') {
        unset($_SESSION['applied_coupon']);
        if ($isAjax) $respondJson(true, 'Coupon removed.');
        flash('info', 'Coupon removed.');
        redirect(route('cart'));
    }

    if ($action === 'set_shipping') {
        $smid = (int)($_POST['shipping_method_id'] ?? 0);
        if ($smid > 0) {
            $_SESSION['shipping_method_id'] = $smid;
        }
        if ($isAjax) $respondJson(true, 'Shipping method updated.');
        redirect(route('cart'));
    }
}

// Hydrate cart and trigger auto-revalidation against live DB
$cart = cart_load();

include __DIR__ . '/../../includes/partials/header.php';
?>

<!-- Modern Cart Stylesheet -->
<link rel="stylesheet" type="text/css" href="<?= htmlspecialchars(url('assets/coza/css/cart-modern.css'), ENT_QUOTES, 'UTF-8') ?>?v=<?= (int)@filemtime(__DIR__ . '/../../assets/coza/css/cart-modern.css') ?>">

<!-- Unified Clean Page Header -->
<section class="sec-page-header p-tb-35" style="background: #f9fafb; border-bottom: 1px solid #eef0f3;">
	<div class="container text-center">
		<h1 class="page-title m-b-6" style="font-size: 28px; font-weight: 700; color: #111827; letter-spacing: -0.5px;">
			Shopping Cart
		</h1>
		<div class="bread-crumb flex-w flex-c-m">
			<a href="<?= htmlspecialchars(route('home'), ENT_QUOTES, 'UTF-8') ?>" class="stext-109 cl8 hov-cl1 trans-04">
				Home <i class="fa fa-angle-right m-l-9 m-r-10" aria-hidden="true"></i>
			</a>
			<span class="stext-109 cl4">
				Shopping Cart
			</span>
		</div>
	</div>
</section>

<!-- =================== MODERN SHOPPING CART =================== -->
<div class="sec-cart-page">
	<div class="container">

		<!-- Flashes & Cart Notice Alerts -->
		<?php foreach (get_flashes() as $f): ?>
			<div class="alert alert-<?= htmlspecialchars($f['type'], ENT_QUOTES, 'UTF-8') ?> alert-dismissible fade show p-lr-20 p-tb-12 m-b-20" role="alert" style="border-radius: 10px;">
				<?= htmlspecialchars($f['message'], ENT_QUOTES, 'UTF-8') ?>
				<button type="button" class="close" data-dismiss="alert" aria-label="Close">
					<span aria-hidden="true">&times;</span>
				</button>
			</div>
		<?php endforeach; ?>

		<!-- Kept current by assets/coza/js/cart.js -->
		<div id="cartPageRegion">
			<?= coza_render_cart_page($cart, true) ?>
		</div>

	</div>
</div>

<?php include __DIR__ . '/../../includes/partials/footer.php'; ?>
