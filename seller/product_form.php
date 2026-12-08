<?php
/**
 * Seller Portal Product Create/Edit Form (delegates to ProductWriter & ProductMediaService).
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/../includes/catalog.php';
require_once __DIR__ . '/../includes/inventory.php';

use App\Domain\Catalog\ProductMediaService;
use App\Domain\Catalog\ProductWriter;
use App\Domain\Catalog\VendorProductService;
use App\Seller\ActivityLogger;

$sellerUser = vendor_require_login();
$scope = vendor_scoped();
$vid = $scope->forVendor();
$pdo = db();

$id = (int)($_GET['id'] ?? $_POST['product_id'] ?? 0);
$product = null;
if ($id > 0) {
    $product = $scope->ownProduct($id);
    if ($product === null) {
        flash('danger', t('common.not_found'));
        redirect(vendor_url('products.php'));
    }
}

$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $submitMode = (string)($_POST['submit_mode'] ?? 'save');

    $writer = new ProductWriter($pdo);
    $payload = [
        'name'                => $_POST['name'] ?? '',
        'slug'                => $_POST['slug'] ?? '',
        'sku'                 => $_POST['sku'] ?? '',
        'category_id'         => $_POST['category_id'] ?? null,
        'price'               => $_POST['price'] ?? '',
        'sale_price'          => $_POST['sale_price'] ?? '',
        'stock'               => $_POST['stock'] ?? 0,
        'product_type'        => $_POST['product_type'] ?? 'simple',
        'short_description'   => $_POST['short_description'] ?? '',
        'description'         => $_POST['description'] ?? '',
        'brand'               => $_POST['brand'] ?? '',
        'weight_g'            => $_POST['weight_g'] ?? '',
        'low_stock_threshold' => $_POST['low_stock_threshold'] ?? 5,
        'track_inventory'     => !empty($_POST['track_inventory']) ? 1 : 0,
        'allow_backorder'     => !empty($_POST['allow_backorder']) ? 1 : 0,
        'status'              => $_POST['status'] ?? ($product['status'] ?? 'draft'),
    ];

    $res = $writer->save($payload, $id, [
        'actor_type'     => 'vendor',
        'vendor_id'      => $vid,
        'vendor_user_id' => (int)$sellerUser['id'],
    ]);

    if (!$res['ok']) {
        $errors = $res['errors'];
    } else {
        $savedId = $res['product_id'];

        // If editing an already-approved product, snapshot non-price/stock changes
        if ($id > 0 && !empty($res['previous']) && ($res['previous']['approval_status'] ?? '') === 'approved') {
            $updatedRow = $scope->ownProduct($savedId);
            if ($updatedRow) {
                VendorProductService::recordPostApprovalDiff(
                    $pdo,
                    $savedId,
                    $vid,
                    (int)$sellerUser['id'],
                    $res['previous'],
                    $updatedRow
                );
            }
        }

        // Optional image upload with rate limiting + quota check
        if (!empty($_FILES['image']['tmp_name']) && ($_FILES['image']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
            if (class_exists('RateLimiter') && RateLimiter::tooManyAttempts("vendor_upload:{$vid}", 30, 300)) {
                $errors[] = t('products.upload_rate_limit');
            } else {
                if (class_exists('RateLimiter')) {
                    RateLimiter::hit("vendor_upload:{$vid}", 300);
                }
                try {
                    $media = new ProductMediaService($pdo);
                    $media->uploadProductImage($savedId, $_FILES['image'], $vid, true, false);
                } catch (Throwable $ue) {
                    $errors[] = $ue->getMessage();
                }
            }
        }

        if ($submitMode === 'submit_review') {
            VendorProductService::submitForReview($pdo, $savedId, $vid);
            ActivityLogger::log($pdo, $vid, (int)$sellerUser['id'], 'product.submit_review', "Submitted product #{$savedId}");
            flash('success', t('products.submitted'));
        } else {
            ActivityLogger::log($pdo, $vid, (int)$sellerUser['id'], $id > 0 ? 'product.update' : 'product.create', "Saved product #{$savedId}");
            flash('success', t('products.saved'));
        }

        if ($errors === []) {
            redirect(vendor_url('product_form.php?id=' . $savedId));
        }
        $id = $savedId;
        $product = $scope->ownProduct($savedId);
    }
}

$categories = $pdo->query("SELECT id, name FROM categories WHERE status = 'active' ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC);
$images = [];
if ($id > 0) {
    $stImg = $pdo->prepare('SELECT * FROM product_images WHERE product_id = :pid ORDER BY is_primary DESC, position ASC, id ASC');
    $stImg->execute([':pid' => $id]);
    $images = $stImg->fetchAll(PDO::FETCH_ASSOC);
}

$pageTitle = $id > 0 ? t('products.edit') : t('products.add');
require_once __DIR__ . '/includes/header.php';
?>
<div class="d-flex justify-content-between align-items-center mb-3">
  <h1 class="h4 mb-0"><?= e($pageTitle) ?></h1>
  <a href="<?= e(vendor_url('products.php')) ?>" class="btn btn-outline-secondary btn-sm"><?= e(t('common.back')) ?></a>
</div>

<?php if ($product && $product['approval_status'] === 'rejected' && !empty($product['rejection_reason'])): ?>
  <div class="alert alert-danger">
    <strong>Rejected:</strong> <?= e($product['rejection_reason']) ?>
  </div>
<?php endif; ?>

<?php if (!empty($errors)): ?>
  <div class="alert alert-danger">
    <ul class="mb-0"><?php foreach ($errors as $err): ?><li><?= e($err) ?></li><?php endforeach; ?></ul>
  </div>
<?php endif; ?>

<form method="post" enctype="multipart/form-data" class="card border-0 shadow-sm mb-4">
  <div class="card-body">
    <?= csrf_field() ?>
    <?php if ($id > 0): ?><input type="hidden" name="product_id" value="<?= $id ?>"><?php endif; ?>
    <input type="hidden" name="product_type" value="<?= e((string)($product['product_type'] ?? 'simple')) ?>">

    <div class="row g-3">
      <div class="col-md-8">
        <label class="form-label">Product Name *</label>
        <input type="text" name="name" class="form-control" required value="<?= e((string)($_POST['name'] ?? $product['name'] ?? '')) ?>">
      </div>
      <div class="col-md-4">
        <label class="form-label">Category</label>
        <?php $selCat = (int)($_POST['category_id'] ?? $product['category_id'] ?? 0); ?>
        <select name="category_id" class="form-select">
          <option value="">-- Select Category --</option>
          <?php foreach ($categories as $c): ?>
            <option value="<?= (int)$c['id'] ?>" <?= $selCat === (int)$c['id'] ? 'selected' : '' ?>><?= e($c['name']) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="col-md-4">
        <label class="form-label">SKU</label>
        <input type="text" name="sku" class="form-control" value="<?= e((string)($_POST['sku'] ?? $product['sku'] ?? '')) ?>">
      </div>
      <div class="col-md-4">
        <label class="form-label">Price (BDT) *</label>
        <input type="number" step="0.01" min="0" name="price" class="form-control" required value="<?= e((string)($_POST['price'] ?? $product['price'] ?? '')) ?>">
      </div>
      <div class="col-md-4">
        <label class="form-label">Sale Price (BDT)</label>
        <input type="number" step="0.01" min="0" name="sale_price" class="form-control" value="<?= e((string)($_POST['sale_price'] ?? $product['sale_price'] ?? '')) ?>">
      </div>
      <div class="col-md-4">
        <label class="form-label">Stock</label>
        <input type="number" min="0" name="stock" class="form-control" value="<?= (int)($_POST['stock'] ?? $product['stock'] ?? 0) ?>">
      </div>
      <div class="col-md-4">
        <label class="form-label">Brand</label>
        <input type="text" name="brand" class="form-control" value="<?= e((string)($_POST['brand'] ?? $product['brand'] ?? '')) ?>">
      </div>
      <div class="col-md-4">
        <label class="form-label">Weight (g)</label>
        <input type="number" min="0" name="weight_g" class="form-control" value="<?= e((string)($_POST['weight_g'] ?? $product['weight_g'] ?? '')) ?>">
      </div>
      <div class="col-12">
        <label class="form-label">Short Description</label>
        <textarea name="short_description" rows="2" class="form-control"><?= e((string)($_POST['short_description'] ?? $product['short_description'] ?? '')) ?></textarea>
      </div>
      <div class="col-12">
        <label class="form-label">Description</label>
        <textarea name="description" rows="4" class="form-control"><?= e((string)($_POST['description'] ?? $product['description'] ?? '')) ?></textarea>
      </div>
      <div class="col-md-6">
        <label class="form-label">Product Image (PNG/JPG/WebP)</label>
        <input type="file" name="image" accept="image/jpeg,image/png,image/webp" class="form-control">
      </div>
      <div class="col-md-6 d-flex align-items-end gap-3">
        <div class="form-check">
          <input class="form-check-input" type="checkbox" name="track_inventory" value="1" id="ti" <?= ((int)($_POST['track_inventory'] ?? $product['track_inventory'] ?? 1) === 1) ? 'checked' : '' ?>>
          <label class="form-check-label" for="ti">Track Inventory</label>
        </div>
      </div>
    </div>
  </div>
  <div class="card-footer bg-body d-flex justify-content-end gap-2">
    <button type="submit" name="submit_mode" value="save" class="btn btn-outline-primary">
      <?= $id > 0 ? e(t('products.save_changes')) : e(t('products.save_draft')) ?>
    </button>
    <?php if (!$product || in_array($product['approval_status'], ['draft', 'rejected'], true)): ?>
      <button type="submit" name="submit_mode" value="submit_review" class="btn btn-primary"><?= e(t('products.submit_review')) ?></button>
    <?php endif; ?>
  </div>
</form>

<?php if (!empty($images)): ?>
  <div class="card border-0 shadow-sm">
    <div class="card-header bg-body"><h2 class="h6 mb-0">Gallery Images</h2></div>
    <div class="card-body d-flex flex-wrap gap-3">
      <?php foreach ($images as $img): ?>
        <div class="border rounded p-2 text-center" style="width: 140px;">
          <img src="<?= e(product_image_url($img['filename'], 'thumb', $id)) ?>" alt="" class="img-fluid rounded mb-2" style="height: 90px; object-fit: cover;">
          <div class="small text-muted"><?= (int)$img['is_primary'] === 1 ? 'Primary' : 'Gallery' ?></div>
        </div>
      <?php endforeach; ?>
    </div>
  </div>
<?php endif; ?>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
