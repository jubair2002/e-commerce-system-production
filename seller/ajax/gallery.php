<?php
/**
 * Seller Portal AJAX Gallery Actions (CSRF + ScopedQuery + ProductMediaService).
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
$scope = vendor_scoped();

use App\Domain\Catalog\ProductMediaService;

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'Method not allowed']);
    exit;
}

require_csrf();

$action    = (string)($_POST['action'] ?? '');
$productId = (int)($_POST['product_id'] ?? 0);

try {
    $media = new ProductMediaService(db());
    $vid = $scope->forVendor();

    if ($action === 'delete') {
        $imgId = (int)($_POST['img_id'] ?? 0);
        echo json_encode($media->deleteImage($productId, $imgId, $vid));
        exit;
    }
    if ($action === 'reorder') {
        $order = is_array($_POST['order'] ?? null) ? $_POST['order'] : [];
        echo json_encode($media->reorderImages($productId, $order, $vid));
        exit;
    }
    if ($action === 'set_primary') {
        $imgId = (int)($_POST['img_id'] ?? 0);
        echo json_encode($media->setPrimaryImage($productId, $imgId, $vid));
        exit;
    }

    echo json_encode(['ok' => false, 'error' => 'Unknown action']);
} catch (Throwable $e) {
    $code = ($e->getCode() === 404) ? 404 : 400;
    http_response_code($code);
    echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
}
