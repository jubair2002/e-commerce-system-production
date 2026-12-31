<?php
/**
 * Mini-Cart AJAX API.
 * Provides unblocked cart actions (add, update, remove, get) for the slide-out mini-cart drawer.
 */
require_once __DIR__ . '/../includes/shop_bootstrap.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$action = $_POST['action'] ?? $_GET['action'] ?? 'get';
$response = ['ok' => true, 'action' => $action];

// For read-only cart fetching, release session write lock early to avoid blocking concurrent requests
if ($action === 'get' && session_status() === PHP_SESSION_ACTIVE) {
    // Lets a page left open past its session continue without a reload (same-origin only)
    $response['csrf'] = csrf_token();
    session_write_close();
} elseif ($action !== 'get') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        echo json_encode(['ok' => false, 'error' => 'Method not allowed.']);
        exit;
    }
    require_csrf();
}

if ($action === 'add' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $productId = (int)($_POST['product_id'] ?? 0);
    $variantId = !empty($_POST['variant_id']) ? (int)$_POST['variant_id'] : null;
    $qty       = max(1, (int)($_POST['quantity'] ?? 1));

    if ($productId <= 0) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'Invalid product.']);
        exit;
    }

    $product = product_get($productId);
    if (!product_is_publicly_visible($product)) {
        http_response_code(404);
        echo json_encode(['ok' => false, 'error' => 'Product is no longer available.']);
        exit;
    }

    $isVariable = ($product['product_type'] ?? 'simple') === 'variable';
    $variant = null;
    if ($isVariable) {
        if ($variantId === null || $variantId <= 0) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'Please select product options before adding to cart.']);
            exit;
        }
        $variant = variant_get($variantId);
        if (!$variant || (int)($variant['product_id'] ?? 0) !== $productId || $variant['status'] !== 'active') {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'Selected combination is not available.']);
            exit;
        }
    } else {
        $variantId = null;
    }

    $availQty = ($variant !== null)
        ? variant_available_qty($variant, $product)
        : product_available_qty($productId);

    if ($availQty <= 0) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'Item is currently out of stock.']);
        exit;
    }

    $cartKey = cart_key($productId, $variantId);
    $currentInCart = (int)($_SESSION['cart'][$cartKey] ?? 0);
    $newTotal = $currentInCart + $qty;

    if ($newTotal > $availQty) {
        http_response_code(400);
        $remaining = max(0, $availQty - $currentInCart);
        if ($remaining <= 0) {
            echo json_encode([
                'ok'    => false,
                'error' => "You already have all available {$availQty} units in your cart.",
            ]);
        } else {
            echo json_encode([
                'ok'    => false,
                'error' => "Only {$availQty} units available in stock. You can only add {$remaining} more.",
            ]);
        }
        exit;
    }

    cart_add($productId, $variantId, $qty);

    // Verify item was stored in cart and not discarded by validation
    $checkCart = cart_load();
    $foundInCart = false;
    foreach ($checkCart['items'] as $ci) {
        if ($ci['cart_key'] === $cartKey) {
            $foundInCart = true;
            break;
        }
    }
    if (!$foundInCart) {
        http_response_code(400);
        $errMsg = !empty($checkCart['alerts']) ? end($checkCart['alerts']) : 'Could not add product to cart.';
        echo json_encode(['ok' => false, 'error' => $errMsg]);
        exit;
    }
} elseif ($action === 'update' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $cartKey = trim((string)($_POST['cart_key'] ?? ''));
    $qty     = max(1, (int)($_POST['quantity'] ?? 1));

    if ($cartKey !== '') {
        $cartData = cart_load();
        $earlierAlerts = $cartData['alerts'];
        foreach ($cartData['items'] as $ci) {
            if ($ci['cart_key'] === $cartKey) {
                $maxAvail = (int)($ci['available_qty'] ?? 99);
                if ($maxAvail > 0 && $qty > $maxAvail) {
                    $qty = $maxAvail;
                    $response['warning'] = "Quantity capped to available stock ({$maxAvail}).";
                }
                break;
            }
        }
        cart_set_key($cartKey, $qty);
    }
} elseif ($action === 'remove' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $cartKey = trim((string)($_POST['cart_key'] ?? ''));
    if ($cartKey !== '') {
        cart_remove_key($cartKey);
    }
} elseif ($action === 'clear' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    cart_clear();
} elseif ($action === 'restore' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    cart_undo_remove(is_array($_POST['qty'] ?? null) ? $_POST['qty'] : []);
}

// For read-only cart inspection, release the session lock immediately
if ($action === 'get' && session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

// Hydrate fresh state
$cart = cart_load();

$response = array_merge($response, cart_live_state($cart, ($_POST['view'] ?? $_GET['view'] ?? '') === 'page'));
if ($action === 'add') {
    $response += cart_added_state($cart, $cartKey, $qty);
}
$response['alerts'] = array_values(array_unique(array_merge($earlierAlerts ?? [], $response['alerts'])));

// Render mini-cart items HTML
ob_start();
?>
<?php if (empty($cart['items'])): ?>
  <div class="mini-cart-empty">
    <div class="empty-icon"><?= icon('bag') ?></div>
    <div class="empty-title">Your cart is empty</div>
    <p class="empty-text">Discover our latest essentials and find something you love.</p>
    <a href="<?= e(route('shop')) ?>" class="btn btn-outline-dark btn-sm mt-2">
      Continue Shopping
    </a>
  </div>
<?php else: ?>
  <div class="mini-cart-list">
    <?php foreach ($cart['items'] as $item): ?>
      <div class="mini-cart-item" data-cart-key="<?= e($item['cart_key']) ?>">
        <a href="<?= e(route('product', ['slug' => $item['product']['slug']])) ?>" class="item-img-link">
          <img src="<?= e(product_image_url($item['image'])) ?>" alt="<?= e($item['product_name']) ?>" class="item-thumb" loading="lazy">
        </a>
        <div class="item-details">
          <div class="item-header">
            <a href="<?= e(route('product', ['slug' => $item['product']['slug']])) ?>" class="item-name">
              <?= e($item['product_name']) ?>
            </a>
            <button type="button" class="item-remove-btn" data-cart-remove="<?= e($item['cart_key']) ?>" aria-label="Remove item">
              <?= icon('x') ?>
            </button>
          </div>
          <?php if (!empty($item['variant_label'])): ?>
            <div class="item-variant"><?= e($item['variant_label']) ?></div>
          <?php endif; ?>
          <div class="item-footer">
            <div class="item-qty-stepper">
              <button type="button" class="qty-btn" data-qty-change="-1" data-cart-key="<?= e($item['cart_key']) ?>" aria-label="Decrease quantity">&minus;</button>
              <input type="number" class="qty-input" value="<?= (int)$item['qty'] ?>" min="1" max="<?= (int)$item['available_qty'] ?>" data-cart-key="<?= e($item['cart_key']) ?>" readonly>
              <button type="button" class="qty-btn" data-qty-change="1" data-cart-key="<?= e($item['cart_key']) ?>" aria-label="Increase quantity" <?= $item['qty'] >= $item['available_qty'] ? 'disabled' : '' ?>>&plus;</button>
            </div>
            <div class="item-price">
              <?= e(price($item['line_total'])) ?>
            </div>
          </div>
        </div>
      </div>
    <?php endforeach; ?>
  </div>
<?php endif; ?>
<?php
$response['html'] = ob_get_clean();

if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

echo json_encode($response, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
if (function_exists('app_finish_response')) app_finish_response();
exit;

