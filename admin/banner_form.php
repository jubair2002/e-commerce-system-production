<?php
require_once __DIR__ . '/includes/auth.php';
require_permission('banners.manage');

$id = (int)($_GET['id'] ?? 0);
$banner = null;

// Self-healing schema migration for banner media_type, video_url, and customizable colors
try {
    $pdo = db();
    $cols = $pdo->query("SHOW COLUMNS FROM storefront_banners")->fetchAll(PDO::FETCH_COLUMN);
    $addCols = [
        'media_type'        => "ALTER TABLE storefront_banners ADD COLUMN media_type VARCHAR(16) NOT NULL DEFAULT 'image' AFTER file_id",
        'video_url'         => "ALTER TABLE storefront_banners ADD COLUMN video_url VARCHAR(500) NULL DEFAULT NULL AFTER media_type",
        'title_color'       => "ALTER TABLE storefront_banners ADD COLUMN title_color VARCHAR(20) NULL DEFAULT '#ffffff' AFTER video_url",
        'subtitle_color'    => "ALTER TABLE storefront_banners ADD COLUMN subtitle_color VARCHAR(20) NULL DEFAULT '#e2e8f0' AFTER title_color",
        'button_bg_color'   => "ALTER TABLE storefront_banners ADD COLUMN button_bg_color VARCHAR(20) NULL DEFAULT '#111827' AFTER subtitle_color",
        'button_text_color' => "ALTER TABLE storefront_banners ADD COLUMN button_text_color VARCHAR(20) NULL DEFAULT '#ffffff' AFTER button_bg_color",
    ];
    foreach ($addCols as $colName => $sql) {
        if (!in_array($colName, $cols, true)) {
            $pdo->exec($sql);
        }
    }
} catch (Throwable $e) {}

if ($id > 0) {
    $stmt = db()->prepare("SELECT * FROM storefront_banners WHERE id = :id");
    $stmt->execute([':id' => $id]);
    $banner = $stmt->fetch();
    if (!$banner) {
        flash('warning', 'Banner not found.');
        admin_redirect('banners.php');
    }
}

$pageTitle = $banner ? 'Edit Banner: ' . $banner['title'] : 'Add New Banner';

$categoriesList = [];
try {
    $categoriesList = db()->query("SELECT name, slug FROM categories WHERE status = 'active' ORDER BY name ASC")->fetchAll();
} catch (Throwable $e) {}

$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();

    $title      = trim((string)($_POST['title'] ?? ''));
    $subtitle   = trim((string)($_POST['subtitle'] ?? ''));
    $buttonText = trim((string)($_POST['button_text'] ?? ''));
    $buttonUrl  = trim((string)($_POST['button_url'] ?? ''));
    $placement  = in_array($_POST['placement'] ?? '', ['hero', 'promo_strip', 'category_row'], true) ? $_POST['placement'] : 'hero';
    $position   = (int)($_POST['position'] ?? 0);
    $startsAt   = !empty($_POST['starts_at']) ? $_POST['starts_at'] : null;
    $endsAt     = !empty($_POST['ends_at']) ? $_POST['ends_at'] : null;
    $status     = in_array($_POST['status'] ?? '', ['active', 'inactive'], true) ? $_POST['status'] : 'active';
    $mediaType  = in_array($_POST['media_type'] ?? '', ['image', 'video'], true) ? $_POST['media_type'] : 'image';
    $videoUrl   = trim((string)($_POST['video_url'] ?? ''));

    $sanitizeHex = static function (?string $v, string $fallback): string {
        $v = trim((string)$v);
        return preg_match('/^#[0-9a-fA-F]{6}$/', $v) ? $v : $fallback;
    };
    $titleColor      = $sanitizeHex($_POST['title_color'] ?? null, '#ffffff');
    $subtitleColor   = $sanitizeHex($_POST['subtitle_color'] ?? null, '#e2e8f0');
    $buttonBgColor   = $sanitizeHex($_POST['button_bg_color'] ?? null, '#111827');
    $buttonTextColor = $sanitizeHex($_POST['button_text_color'] ?? null, '#ffffff');

    if ($title === '') {
        $errors[] = 'Banner title is required.';
    }

    $imageName = $banner['image'] ?? null;

    $bannerFileId = $banner['file_id'] ?? null;

    // Handle explicit removal of existing image
    if (($_POST['remove_image'] ?? '0') === '1' && empty($_FILES['image']['tmp_name'])) {
        if (!empty($banner['file_id']) && function_exists('storage')) {
            try {
                storage()->deleteFile((int)$banner['file_id']);
            } catch (Throwable $e) {}
        }
        if (!empty($imageName)) {
            $destDir = UPLOADS_PATH . '/banners';
            if (file_exists($destDir . '/' . $imageName)) {
                @unlink($destDir . '/' . $imageName);
            }
        }
        $imageName    = null;
        $bannerFileId = null;
    }

    // Handle explicit removal of existing video
    if (($_POST['remove_video'] ?? '0') === '1' && empty($_FILES['video_file']['tmp_name'])) {
        $videoUrl = '';
    }

    // Handle video upload if selected
    if (!empty($_FILES['video_file']['tmp_name']) && is_uploaded_file($_FILES['video_file']['tmp_name'])) {
        try {
            $storedVid = storage()->storeUploadedFile('banner', $_FILES['video_file'], [
                'owner_type' => 'banner_video',
                'owner_id'   => $id ?: null,
                'visibility' => 'public',
            ]);
            $videoUrl  = $storedVid['storage_key'];
            $mediaType = 'video';
        } catch (Throwable $e) {
            $errors[] = 'Failed to upload banner video: ' . $e->getMessage();
        }
    }

    // Handle image upload via StorageManager
    if (!empty($_FILES['image']['tmp_name']) && is_uploaded_file($_FILES['image']['tmp_name'])) {
        try {
            $stored = storage()->storeUploadedFile('banner', $_FILES['image'], [
                'owner_type' => 'banner',
                'owner_id'   => $id ?: null,
                'visibility' => 'public',
            ]);

            // Clean up old banner file
            if (!empty($banner['file_id']) && function_exists('storage')) {
                storage()->deleteFile((int)$banner['file_id']);
            }
            if (!empty($imageName)) {
                $destDir = UPLOADS_PATH . '/banners';
                if (file_exists($destDir . '/' . $imageName)) {
                    @unlink($destDir . '/' . $imageName);
                }
            }

            $imageName    = $stored['storage_key'];
            $bannerFileId = $stored['id'];
        } catch (Throwable $e) {
            $errors[] = 'Failed to upload banner image: ' . $e->getMessage();
        }
    }

    if (!$errors) {
        if ($banner) {
            db()->prepare(
                "UPDATE storefront_banners
                 SET title = :t, subtitle = :sub, button_text = :bt, button_url = :bu,
                     image = :img, file_id = :fid, media_type = :mt, video_url = :vu,
                     title_color = :tc, subtitle_color = :sc, button_bg_color = :bbc, button_text_color = :btc,
                     placement = :pl, position = :pos, starts_at = :st, ends_at = :en, status = :stat
                 WHERE id = :id"
            )->execute([
                ':t'    => $title,
                ':sub'  => $subtitle ?: null,
                ':bt'   => $buttonText ?: null,
                ':bu'   => $buttonUrl ?: null,
                ':img'  => $imageName,
                ':fid'  => $bannerFileId,
                ':mt'   => $mediaType,
                ':vu'   => $videoUrl ?: null,
                ':tc'   => $titleColor,
                ':sc'   => $subtitleColor,
                ':bbc'  => $buttonBgColor,
                ':btc'  => $buttonTextColor,
                ':pl'   => $placement,
                ':pos'  => $position,
                ':st'   => $startsAt,
                ':en'   => $endsAt,
                ':stat' => $status,
                ':id'   => $id,
            ]);
            log_activity('banner.update', "Updated banner #{$id}: {$title}");
            flash('success', 'Banner updated successfully.');
        } else {
            db()->prepare(
                "INSERT INTO storefront_banners (title, subtitle, button_text, button_url, image, file_id, media_type, video_url, title_color, subtitle_color, button_bg_color, button_text_color, placement, position, starts_at, ends_at, status)
                 VALUES (:t, :sub, :bt, :bu, :img, :fid, :mt, :vu, :tc, :sc, :bbc, :btc, :pl, :pos, :st, :en, :stat)"
            )->execute([
                ':t'    => $title,
                ':sub'  => $subtitle ?: null,
                ':bt'   => $buttonText ?: null,
                ':bu'   => $buttonUrl ?: null,
                ':img'  => $imageName,
                ':fid'  => $bannerFileId,
                ':mt'   => $mediaType,
                ':vu'   => $videoUrl ?: null,
                ':tc'   => $titleColor,
                ':sc'   => $subtitleColor,
                ':bbc'  => $buttonBgColor,
                ':btc'  => $buttonTextColor,
                ':pl'   => $placement,
                ':pos'  => $position,
                ':st'   => $startsAt,
                ':en'   => $endsAt,
                ':stat' => $status,
            ]);
            log_activity('banner.create', "Created banner: {$title}");
            flash('success', 'Banner created successfully.');
        }
        if (class_exists('FileCache')) {
            cache_invalidate_banners();
        }
        admin_redirect('banners.php');
    }
}

$showPageTitle = false; // page renders its own heading block

include __DIR__ . '/includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center mb-4">
  <div>
    <a href="<?= e(admin_url('banners.php')) ?>" class="text-decoration-none small text-muted">
      <i class="bi bi-arrow-left"></i> Back to Banners
    </a>
    <h3 class="mt-1 mb-0"><?= $banner ? 'Edit Banner' : 'Create New Banner' ?></h3>
  </div>
</div>

<?php if ($errors): ?>
  <div class="alert alert-danger alert-dismissible fade show mb-4">
    <ul class="mb-0 ps-3">
      <?php foreach ($errors as $e): ?>
        <li><?= e($e) ?></li>
      <?php endforeach; ?>
    </ul>
    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
  </div>
<?php endif; ?>

<div class="row g-4">
  <!-- Left: Banner Form -->
  <div class="col-lg-7">
    <div class="card shadow-sm border-0">
      <div class="card-body p-4">
        <form method="post" enctype="multipart/form-data">
          <?= csrf_field() ?>

          <div class="mb-3">
            <label class="form-label fw-semibold">Title <span class="text-danger">*</span></label>
            <input type="text" name="title" id="bannerTitleInput" class="form-control"
                   value="<?= e($_POST['title'] ?? ($banner['title'] ?? '')) ?>"
                   placeholder="e.g. Modern Essentials for Everyday Living" required
                   oninput="document.getElementById('prevTitle').textContent = this.value || 'Banner Title';">
          </div>

          <div class="mb-3">
            <label class="form-label fw-semibold">Subtitle / Caption</label>
            <textarea name="subtitle" id="bannerSubInput" class="form-control" rows="2"
                      placeholder="e.g. Discover intentional design crafted for durability and comfort."
                      oninput="document.getElementById('prevSub').textContent = this.value || 'Banner Subtitle text goes here.';"><?= e($_POST['subtitle'] ?? ($banner['subtitle'] ?? '')) ?></textarea>
          </div>

          <div class="row g-3 mb-3">
            <div class="col-md-6">
              <label class="form-label fw-semibold">Button Text</label>
              <input type="text" name="button_text" id="bannerBtnTextInput" class="form-control"
                     value="<?= e($_POST['button_text'] ?? ($banner['button_text'] ?? '')) ?>"
                     placeholder="e.g. Explore Collection"
                     oninput="document.getElementById('prevBtn').textContent = this.value || 'Shop Now';">
            </div>
            <div class="col-md-6">
              <label class="form-label fw-semibold">Button Destination URL</label>
              <input type="text" name="button_url" id="bannerBtnUrlInput" class="form-control"
                     value="<?= e($_POST['button_url'] ?? ($banner['button_url'] ?? '')) ?>"
                     placeholder="e.g. /storefront/shop/index.php or /storefront/shop/category.php?slug=women">
              <?php if (!empty($categoriesList)): ?>
                <div class="mt-1">
                  <select class="form-select form-select-sm text-muted" onchange="if(this.value){ document.getElementById('bannerBtnUrlInput').value = this.value; }">
                    <option value="">-- Quick Link: Pick a Store Page or Category --</option>
                    <option value="/storefront/shop/index.php">All Products (/storefront/shop/index.php)</option>
                    <?php foreach ($categoriesList as $cl): ?>
                      <option value="/storefront/shop/category.php?slug=<?= e($cl['slug']) ?>"><?= e($cl['name']) ?> Category (/storefront/shop/category.php?slug=<?= e($cl['slug']) ?>)</option>
                    <?php endforeach; ?>
                  </select>
                </div>
              <?php endif; ?>
            </div>
          </div>

          <?php
            $curTitleColor   = $_POST['title_color'] ?? ($banner['title_color'] ?? '#ffffff');
            $curSubColor     = $_POST['subtitle_color'] ?? ($banner['subtitle_color'] ?? '#e2e8f0');
            $curBtnBgColor   = $_POST['button_bg_color'] ?? ($banner['button_bg_color'] ?? '#111827');
            $curBtnTextColor = $_POST['button_text_color'] ?? ($banner['button_text_color'] ?? '#ffffff');
            $curMediaType    = $_POST['media_type'] ?? ($banner['media_type'] ?? 'image');
            $curVideoUrl     = $_POST['video_url'] ?? ($banner['video_url'] ?? '');
          ?>

          <!-- Color Customization Controls -->
          <div class="row g-3 mb-3 p-3 bg-light rounded border">
            <div class="col-12">
              <span class="small fw-semibold text-secondary"><i class="bi bi-palette me-1"></i> Banner Text &amp; Button Colors</span>
            </div>
            <div class="col-6 col-md-3">
              <label class="form-label small fw-semibold mb-1">Title Color</label>
              <input type="color" name="title_color" id="titleColorInput" class="form-control form-control-color w-100"
                     value="<?= e($curTitleColor) ?>"
                     oninput="document.getElementById('prevTitle').style.color = this.value;">
            </div>
            <div class="col-6 col-md-3">
              <label class="form-label small fw-semibold mb-1">Subtitle Color</label>
              <input type="color" name="subtitle_color" id="subColorInput" class="form-control form-control-color w-100"
                     value="<?= e($curSubColor) ?>"
                     oninput="document.getElementById('prevSub').style.color = this.value;">
            </div>
            <div class="col-6 col-md-3">
              <label class="form-label small fw-semibold mb-1">Button Background</label>
              <input type="color" name="button_bg_color" id="btnBgColorInput" class="form-control form-control-color w-100"
                     value="<?= e($curBtnBgColor) ?>"
                     oninput="var b=document.getElementById('prevBtn'); b.style.backgroundColor=this.value; b.style.borderColor=this.value;">
            </div>
            <div class="col-6 col-md-3">
              <label class="form-label small fw-semibold mb-1">Button Text</label>
              <input type="color" name="button_text_color" id="btnTextColorInput" class="form-control form-control-color w-100"
                     value="<?= e($curBtnTextColor) ?>"
                     oninput="document.getElementById('prevBtn').style.color = this.value;">
            </div>
          </div>

          <!-- Media Type & Upload (Image or Video) -->
          <div class="mb-3 p-3 bg-light rounded border">
            <label class="form-label fw-semibold">Background Media Type</label>
            <div class="d-flex gap-3 mb-3">
              <div class="form-check">
                <input class="form-check-input" type="radio" name="media_type" id="mediaTypeImage" value="image" <?= $curMediaType === 'image' ? 'checked' : '' ?> onchange="toggleBannerMediaType('image')">
                <label class="form-check-label fw-semibold" for="mediaTypeImage"><i class="bi bi-image me-1"></i> Image</label>
              </div>
              <div class="form-check">
                <input class="form-check-input" type="radio" name="media_type" id="mediaTypeVideo" value="video" <?= $curMediaType === 'video' ? 'checked' : '' ?> onchange="toggleBannerMediaType('video')">
                <label class="form-check-label fw-semibold" for="mediaTypeVideo"><i class="bi bi-camera-video me-1"></i> Video (MP4 / WebM)</label>
              </div>
            </div>

            <div id="bannerImageUploadWrap" style="display: <?= $curMediaType === 'video' ? 'none' : 'block' ?>;">
              <label class="form-label small fw-semibold">Banner Background Image</label>
              <input type="file" name="image" id="bannerImageInput" class="form-control" accept="image/png,image/jpeg,image/webp" onchange="onBannerImageSelected(this)">
              <input type="hidden" name="remove_image" id="removeBannerImageInput" value="0">
              <div class="form-text" id="bannerSizeHint">
                Recommended sizes — <strong>Hero Slider:</strong> <code>1920 × 640 px</code> (3:1 wide) · <strong>Promo Strip:</strong> <code>1200 × 480 px</code> (5:2 landscape) · <strong>Category Showcase:</strong> <code>800 × 800 px</code> (1:1 square). Formats: JPG, PNG, WebP.
              </div>
              <?php $bannerUrl = !empty($banner['image']) ? banner_image_url($banner['image']) : null; ?>
              <div id="bannerCurrentImageBox" class="mt-2 p-2 bg-white rounded border align-items-center gap-2 <?= $bannerUrl ? 'd-inline-flex' : 'd-none' ?>">
                <img id="bannerCurrentImageThumb" src="<?= $bannerUrl ? e($bannerUrl) : '' ?>" alt="Current image" style="max-height: 80px;" class="rounded">
                <span id="bannerCurrentImageLabel" class="small text-muted"><?= e($banner['image'] ?? '') ?></span>
                <button type="button" class="btn btn-sm btn-outline-danger ms-2" onclick="removeBannerImage()" title="Remove attached image">
                  <i class="bi bi-trash me-1"></i> Remove
                </button>
              </div>
            </div>

            <div id="bannerVideoUploadWrap" style="display: <?= $curMediaType === 'video' ? 'block' : 'none' ?>;">
              <label class="form-label small fw-semibold">Upload Video (MP4 / WebM, max 50MB)</label>
              <input type="file" name="video_file" id="bannerVideoFileInput" class="form-control mb-2" accept="video/mp4,video/webm">
              <input type="hidden" name="remove_video" id="removeBannerVideoInput" value="0">
              <div class="d-flex justify-content-between align-items-center mb-1">
                <label class="form-label small fw-semibold mb-0">Or Video URL / Storage Key</label>
                <?php if (!empty($curVideoUrl)): ?>
                  <button type="button" class="btn btn-sm btn-outline-danger py-0 px-2" onclick="removeBannerVideo()" title="Remove video attachment">
                    <i class="bi bi-trash me-1"></i> Remove Video
                  </button>
                <?php endif; ?>
              </div>
              <input type="text" name="video_url" id="bannerVideoUrlInput" class="form-control" value="<?= e($curVideoUrl) ?>" placeholder="https://... or banner/2026/...mp4">
            </div>
          </div>
          <script>
            function toggleBannerMediaType(type) {
              document.getElementById('bannerImageUploadWrap').style.display = (type === 'video') ? 'none' : 'block';
              document.getElementById('bannerVideoUploadWrap').style.display = (type === 'video') ? 'block' : 'none';
            }
            function removeBannerImage() {
              var fileInput = document.getElementById('bannerImageInput');
              var removeInput = document.getElementById('removeBannerImageInput');
              var box = document.getElementById('bannerCurrentImageBox');
              var preview = document.getElementById('livePreviewCard');
              if (fileInput) fileInput.value = '';
              if (removeInput) removeInput.value = '1';
              if (box) {
                box.classList.remove('d-inline-flex');
                box.classList.add('d-none');
              }
              if (preview) {
                preview.style.backgroundImage = 'linear-gradient(135deg, #1f2937, #111827)';
              }
            }
            function onBannerImageSelected(input) {
              var removeInput = document.getElementById('removeBannerImageInput');
              var box = document.getElementById('bannerCurrentImageBox');
              var thumb = document.getElementById('bannerCurrentImageThumb');
              var label = document.getElementById('bannerCurrentImageLabel');
              var preview = document.getElementById('livePreviewCard');
              if (removeInput) removeInput.value = '0';
              if (input.files && input.files[0]) {
                var file = input.files[0];
                var url = URL.createObjectURL(file);
                if (thumb) thumb.src = url;
                if (label) label.textContent = file.name;
                if (box) {
                  box.classList.remove('d-none');
                  box.classList.add('d-inline-flex');
                }
                if (preview) {
                  preview.style.backgroundImage = "linear-gradient(rgba(15,23,42,0.45), rgba(15,23,42,0.45)), url('" + url + "')";
                  preview.style.backgroundSize = 'cover';
                  preview.style.backgroundPosition = 'center';
                }
              }
            }
            function removeBannerVideo() {
              var vf = document.getElementById('bannerVideoFileInput');
              var vu = document.getElementById('bannerVideoUrlInput');
              var rv = document.getElementById('removeBannerVideoInput');
              if (vf) vf.value = '';
              if (vu) vu.value = '';
              if (rv) rv.value = '1';
            }
          </script>

          <div class="row g-3 mb-3">
            <div class="col-md-5">
              <label class="form-label fw-semibold">Placement</label>
              <?php $pl = $_POST['placement'] ?? ($banner['placement'] ?? 'category_row'); ?>
              <select name="placement" class="form-select">
                <option value="category_row" <?= $pl === 'category_row' ? 'selected' : '' ?>>Category Showcase (Cards above Product Overview)</option>
                <option value="hero" <?= $pl === 'hero' ? 'selected' : '' ?>>Hero Slider (Homepage Slider)</option>
                <option value="promo_strip" <?= $pl === 'promo_strip' ? 'selected' : '' ?>>Promo Strip</option>
              </select>
            </div>
            <div class="col-md-3">
              <label class="form-label fw-semibold">Sort Position</label>
              <input type="number" name="position" class="form-control"
                     value="<?= e($_POST['position'] ?? ($banner['position'] ?? 0)) ?>">
            </div>
            <div class="col-md-4">
              <label class="form-label fw-semibold">Status</label>
              <?php $st = $_POST['status'] ?? ($banner['status'] ?? 'active'); ?>
              <select name="status" class="form-select">
                <option value="active" <?= $st === 'active' ? 'selected' : '' ?>>Active</option>
                <option value="inactive" <?= $st === 'inactive' ? 'selected' : '' ?>>Inactive</option>
              </select>
            </div>
          </div>

          <div class="row g-3 mb-4">
            <div class="col-md-6">
              <label class="form-label small fw-semibold">Schedule Start Time (Optional)</label>
              <input type="datetime-local" name="starts_at" class="form-control"
                     value="<?= !empty($banner['starts_at']) ? date('Y-m-d\TH:i', strtotime($banner['starts_at'])) : '' ?>">
            </div>
            <div class="col-md-6">
              <label class="form-label small fw-semibold">Schedule End Time (Optional)</label>
              <input type="datetime-local" name="ends_at" class="form-control"
                     value="<?= !empty($banner['ends_at']) ? date('Y-m-d\TH:i', strtotime($banner['ends_at'])) : '' ?>">
            </div>
          </div>

          <div class="d-flex gap-2">
            <button type="submit" class="btn btn-primary px-4">
              <i class="bi bi-save me-1"></i> Save Banner
            </button>
            <a href="<?= e(admin_url('banners.php')) ?>" class="btn btn-outline-secondary">
              Cancel
            </a>
          </div>
        </form>
      </div>
    </div>
  </div>

  <!-- Right: Live Preview Card -->
  <div class="col-lg-5">
    <div class="card shadow-sm border-0 sticky-top" style="top: 90px;">
      <div class="card-header bg-white py-3 border-bottom">
        <h6 class="mb-0 fw-semibold"><i class="bi bi-eye text-primary me-2"></i> Live Storefront Preview</h6>
      </div>
      <div class="card-body p-4">
        <?php $prevBgStyle = !empty($bannerUrl) ? "background-image: linear-gradient(rgba(15,23,42,0.45), rgba(15,23,42,0.45)), url('" . e($bannerUrl) . "'); background-size: cover; background-position: center;" : "background: linear-gradient(135deg, #1f2937, #111827);"; ?>
        <div id="livePreviewCard" class="p-4 rounded border text-center position-relative overflow-hidden"
             style="min-height: 240px; display: flex; flex-direction: column; justify-content: center; align-items: center; <?= $prevBgStyle ?>">
          <h4 id="prevTitle" class="fw-bold mb-2" style="color: <?= e($curTitleColor) ?>;">
            <?= e($banner['title'] ?? 'Banner Title') ?>
          </h4>
          <p id="prevSub" class="small mb-3" style="max-width: 320px; color: <?= e($curSubColor) ?>;">
            <?= e($banner['subtitle'] ?? 'Banner Subtitle text goes here.') ?>
          </p>
          <button type="button" id="prevBtn" class="btn btn-sm px-3 fw-semibold" style="background-color: <?= e($curBtnBgColor) ?>; border-color: <?= e($curBtnBgColor) ?>; color: <?= e($curBtnTextColor) ?>;">
            <?= e($banner['button_text'] ?? 'Explore Now') ?>
          </button>
        </div>
        <div class="text-muted small mt-2 text-center">
          Preview approximates hero banner styling on desktop.
        </div>
      </div>
    </div>
  </div>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
