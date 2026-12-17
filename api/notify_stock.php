<?php
/**
 * Back-in-Stock Notification Subscription API (P2.13).
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/shop_bootstrap.php';
require_once __DIR__ . '/../includes/RateLimiter.php';

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'Method not allowed']);
    exit;
}

require_csrf();

$ip = function_exists('get_client_ip') ? get_client_ip() : ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
if (RateLimiter::tooManyAttempts("bis:{$ip}", 10, 300)) {
    http_response_code(429);
    echo json_encode(['ok' => false, 'error' => 'Too many requests. Please try again later.']);
    exit;
}
RateLimiter::hit("bis:{$ip}", 300);

$productId = (int)($_POST['product_id'] ?? 0);
$variantId = !empty($_POST['variant_id']) ? (int)$_POST['variant_id'] : null;
$email = strtolower(trim((string)($_POST['email'] ?? '')));

if ($productId <= 0 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Please enter a valid email address.']);
    exit;
}

$prod = product_get($productId);
if (!product_is_publicly_visible($prod)) {
    http_response_code(404);
    echo json_encode(['ok' => false, 'error' => 'Product not found.']);
    exit;
}

try {
    db()->prepare(
        "INSERT INTO back_in_stock_requests (product_id, variant_id, email, notified_at, created_at)
         VALUES (:pid, :vid, :email, NULL, NOW())
         ON DUPLICATE KEY UPDATE notified_at = NULL"
    )->execute([
        ':pid'   => $productId,
        ':vid'   => $variantId,
        ':email' => $email,
    ]);
    echo json_encode(['ok' => true, 'message' => 'We will email you as soon as this item is back in stock.']);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'Could not save request.']);
}
