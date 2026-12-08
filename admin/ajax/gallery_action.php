<?php
/**
 * AJAX handler for Product Gallery Actions (delegates to App\Domain\Catalog\ProductMediaService).
 */
require_once __DIR__ . '/../includes/auth.php';
require_permission('products.create', 'products.edit');

use App\Domain\Catalog\ProductMediaService;

header('Content-Type: application/json; charset=utf-8');

$action    = $_POST['action'] ?? ($_GET['action'] ?? '');
$productId = (int)($_POST['product_id'] ?? ($_GET['product_id'] ?? 0));

if ($productId <= 0) {
    echo json_encode(['ok' => false, 'error' => 'Invalid product ID']);
    exit;
}

try {
    $media = new ProductMediaService(db());

    if ($action === 'delete') {
        $imgId = (int)($_POST['img_id'] ?? 0);
        echo json_encode($media->deleteImage($productId, $imgId, null));
        exit;
    }

    if ($action === 'reorder') {
        $order = $_POST['order'] ?? [];
        if (!is_array($order)) {
            $order = [];
        }
        echo json_encode($media->reorderImages($productId, $order, null));
        exit;
    }

    if ($action === 'set_primary') {
        $imgId = (int)($_POST['img_id'] ?? 0);
        echo json_encode($media->setPrimaryImage($productId, $imgId, null));
        exit;
    }

    echo json_encode(['ok' => false, 'error' => 'Unknown action']);
} catch (Throwable $e) {
    echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
}
