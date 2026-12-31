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
        'title_font'        => "ALTER TABLE storefront_banners ADD COLUMN title_font VARCHAR(100) NULL DEFAULT 'inherit' AFTER title_color",
        'subtitle_color'    => "ALTER TABLE storefront_banners ADD COLUMN subtitle_color VARCHAR(20) NULL DEFAULT '#e2e8f0' AFTER title_font",
        'button_bg_color'   => "ALTER TABLE storefront_banners ADD COLUMN button_bg_color VARCHAR(20) NULL DEFAULT '#111827' AFTER subtitle_color",
        'button_text_color' => "ALTER TABLE storefront_banners ADD COLUMN button_text_color VARCHAR(20) NULL DEFAULT '#ffffff' AFTER button_bg_color",
        'text_pos_desktop'  => "ALTER TABLE storefront_banners ADD COLUMN text_pos_desktop VARCHAR(16) NULL DEFAULT NULL AFTER button_text_color",
        'text_pos_mobile'   => "ALTER TABLE storefront_banners ADD COLUMN text_pos_mobile VARCHAR(16) NULL DEFAULT NULL AFTER text_pos_desktop",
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

$bannerFontOptions = [
    'inherit'                            => 'Store Default',
    "'Playfair Display', Georgia, serif" => 'Playfair Display (Editorial Serif)',
    "'Montserrat', sans-serif"           => 'Montserrat (Modern Bold)',
    "'Poppins', sans-serif"              => 'Poppins (Clean Geometric)',
    "'Oswald', sans-serif"               => 'Oswald (Condensed Display)',
    "'Lora', Georgia, serif"             => 'Lora (Classic Serif)',
    "'Hind Siliguri', sans-serif"        => 'Hind Siliguri (Bangla & English)',
    "'Space Grotesk', sans-serif"        => 'Space Grotesk (Tech / Minimal)',
    "'Courier New', monospace"           => 'Courier New (Monospace)',
];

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
    $rawTitleFont    = trim((string)($_POST['title_font'] ?? 'inherit'));
    $titleFont       = array_key_exists($rawTitleFont, $bannerFontOptions) ? $rawTitleFont : 'inherit';
    $subtitleColor   = $sanitizeHex($_POST['subtitle_color'] ?? null, '#e2e8f0');
    $buttonBgColor   = $sanitizeHex($_POST['button_bg_color'] ?? null, '#111827');
    $buttonTextColor = $sanitizeHex($_POST['button_text_color'] ?? null, '#ffffff');

    $sanitizePosition = static fn($v): ?string => is_string($v) && isset(banner_text_positions()[$v]) ? $v : null;
    $textPosDesktop   = $sanitizePosition($_POST['text_pos_desktop'] ?? null);
    $textPosMobile    = $sanitizePosition($_POST['text_pos_mobile'] ?? null);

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
                     title_color = :tc, title_font = :tf, subtitle_color = :sc, button_bg_color = :bbc, button_text_color = :btc,
                     text_pos_desktop = :tpd, text_pos_mobile = :tpm,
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
                ':tf'   => $titleFont,
                ':sc'   => $subtitleColor,
                ':bbc'  => $buttonBgColor,
                ':btc'  => $buttonTextColor,
                ':tpd'  => $textPosDesktop,
                ':tpm'  => $textPosMobile,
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
                "INSERT INTO storefront_banners (title, subtitle, button_text, button_url, image, file_id, media_type, video_url, title_color, title_font, subtitle_color, button_bg_color, button_text_color, text_pos_desktop, text_pos_mobile, placement, position, starts_at, ends_at, status)
                 VALUES (:t, :sub, :bt, :bu, :img, :fid, :mt, :vu, :tc, :tf, :sc, :bbc, :btc, :tpd, :tpm, :pl, :pos, :st, :en, :stat)"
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
                ':tf'   => $titleFont,
                ':sc'   => $subtitleColor,
                ':bbc'  => $buttonBgColor,
                ':btc'  => $buttonTextColor,
                ':tpd'  => $textPosDesktop,
                ':tpm'  => $textPosMobile,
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
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Hind+Siliguri:wght@500;700&family=Lora:wght@600;700&family=Montserrat:wght@600;700&family=Oswald:wght@500;700&family=Playfair+Display:wght@600;700&family=Poppins:wght@500;700&family=Space+Grotesk:wght@500;700&display=swap" rel="stylesheet">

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

          <?php
            $curTitleColor   = $_POST['title_color'] ?? ($banner['title_color'] ?? '#ffffff');
            $curTitleFont    = $_POST['title_font'] ?? ($banner['title_font'] ?? 'inherit');
            if (!array_key_exists($curTitleFont, $bannerFontOptions)) {
                $curTitleFont = 'inherit';
            }
            $curSubColor     = $_POST['subtitle_color'] ?? ($banner['subtitle_color'] ?? '#e2e8f0');
            $curBtnBgColor   = $_POST['button_bg_color'] ?? ($banner['button_bg_color'] ?? '#111827');
            $curBtnTextColor = $_POST['button_text_color'] ?? ($banner['button_text_color'] ?? '#ffffff');
            $curMediaType    = $_POST['media_type'] ?? ($banner['media_type'] ?? 'image');
            $curVideoUrl     = $_POST['video_url'] ?? ($banner['video_url'] ?? '');
            $curPlacement    = $_POST['placement'] ?? ($banner['placement'] ?? 'category_row');
            $posSource       = ['placement' => $curPlacement] + $_POST + ($banner ?: []);
            $curTextPos      = ['desktop' => banner_text_position($posSource, 'desktop'), 'mobile' => banner_text_position($posSource, 'mobile')];
          ?>

          <div class="row g-3 mb-3">
            <div class="col-md-7">
              <label class="form-label fw-semibold">Title <span class="text-danger">*</span></label>
              <input type="text" name="title" id="bannerTitleInput" class="form-control"
                     value="<?= e($_POST['title'] ?? ($banner['title'] ?? '')) ?>"
                     placeholder="e.g. Modern Essentials for Everyday Living" required
                     oninput="updateBannerPreview()">
            </div>
            <div class="col-md-5">
              <label class="form-label fw-semibold">Title Font</label>
              <select name="title_font" id="titleFontSelect" class="form-select" onchange="updateBannerPreview()">
                <?php foreach ($bannerFontOptions as $fontVal => $fontLabel): ?>
                  <option value="<?= e($fontVal) ?>" style="font-family: <?= e($fontVal) ?>;" <?= $curTitleFont === $fontVal ? 'selected' : '' ?>>
                    <?= e($fontLabel) ?>
                  </option>
                <?php endforeach; ?>
              </select>
              <div class="form-text">Applies to this banner's title only. Store Default is Playfair Display on the hero slider and Poppins on other banners.</div>
            </div>
          </div>

          <div class="mb-3">
            <label class="form-label fw-semibold">Subtitle / Caption</label>
            <textarea name="subtitle" id="bannerSubInput" class="form-control" rows="2"
                      placeholder="e.g. Discover intentional design crafted for durability and comfort."
                      oninput="updateBannerPreview()"><?= e($_POST['subtitle'] ?? ($banner['subtitle'] ?? '')) ?></textarea>
          </div>

          <div class="row g-3 mb-3">
            <div class="col-md-6">
              <label class="form-label fw-semibold">Button Text</label>
              <input type="text" name="button_text" id="bannerBtnTextInput" class="form-control"
                     value="<?= e($_POST['button_text'] ?? ($banner['button_text'] ?? '')) ?>"
                     placeholder="e.g. Explore Collection"
                     oninput="updateBannerPreview()">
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

          <!-- Color Customization Controls -->
          <div class="row g-3 mb-3 p-3 bg-light rounded border">
            <div class="col-12">
              <span class="small fw-semibold text-secondary"><i class="bi bi-palette me-1"></i> Banner Text &amp; Button Colors</span>
            </div>
            <div class="col-6 col-md-3">
              <label class="form-label small fw-semibold mb-1">Title Color</label>
              <input type="color" name="title_color" id="titleColorInput" class="form-control form-control-color w-100"
                     value="<?= e($curTitleColor) ?>"
                     oninput="updateBannerPreview()" onchange="updateBannerPreview()">
            </div>
            <div class="col-6 col-md-3">
              <label class="form-label small fw-semibold mb-1">Subtitle Color</label>
              <input type="color" name="subtitle_color" id="subColorInput" class="form-control form-control-color w-100"
                     value="<?= e($curSubColor) ?>"
                     oninput="updateBannerPreview()" onchange="updateBannerPreview()">
            </div>
            <div class="col-6 col-md-3">
              <label class="form-label small fw-semibold mb-1">Button Background</label>
              <input type="color" name="button_bg_color" id="btnBgColorInput" class="form-control form-control-color w-100"
                     value="<?= e($curBtnBgColor) ?>"
                     oninput="updateBannerPreview()" onchange="updateBannerPreview()">
            </div>
            <div class="col-6 col-md-3">
              <label class="form-label small fw-semibold mb-1">Button Text</label>
              <input type="color" name="button_text_color" id="btnTextColorInput" class="form-control form-control-color w-100"
                     value="<?= e($curBtnTextColor) ?>"
                     oninput="updateBannerPreview()" onchange="updateBannerPreview()">
            </div>
          </div>

          <!-- Text & Button Position -->
          <style>
            .jp-pos-grid { display: inline-grid; grid-template-columns: repeat(3, 44px); gap: 4px; padding: 6px; background: #fff; border: 1px solid #dee2e6; border-radius: 8px; }
            .jp-pos-grid .btn { height: 34px; padding: 0; display: flex; align-items: center; justify-content: center; }
            .jp-pos-grid .btn::before { content: ""; width: 8px; height: 8px; border-radius: 50%; background: currentColor; }
            #previewDeviceToggle .btn.active { background: var(--bs-primary, #0d6efd) !important; color: #fff !important; }
          </style>
          <div class="row g-3 mb-3 p-3 bg-light rounded border" id="bannerPositionWrap">
            <div class="col-12">
              <span class="small fw-semibold text-secondary"><i class="bi bi-grid-3x3-gap me-1"></i> Text &amp; Button Position</span>
            </div>
            <?php foreach (['desktop' => 'Desktop &amp; tablet', 'mobile' => 'Phone'] as $device => $deviceLabel): ?>
            <div class="col-sm-6">
              <div class="form-label small fw-semibold mb-1"><?= $deviceLabel ?>: <span id="posLabel-<?= $device ?>" class="fw-normal"></span></div>
              <div class="jp-pos-grid" role="radiogroup" aria-label="Text position on <?= $device === 'mobile' ? 'phones' : 'desktop and tablet' ?>">
                <?php foreach (banner_text_positions() as $posVal => $posLabel): ?>
                <input type="radio" class="btn-check" name="text_pos_<?= $device ?>" id="pos-<?= $device ?>-<?= $posVal ?>" value="<?= $posVal ?>" data-label="<?= e($posLabel) ?>" <?= $curTextPos[$device] === $posVal ? 'checked' : '' ?> onchange="onBannerPositionPicked('<?= $device ?>')">
                <label class="btn btn-sm btn-outline-primary" for="pos-<?= $device ?>-<?= $posVal ?>" title="<?= e($posLabel) ?>" aria-label="<?= e($posLabel) ?>"></label>
                <?php endforeach; ?>
              </div>
            </div>
            <?php endforeach; ?>
            <div class="col-12 form-text mt-2">Pick the emptiest part of your photo so the text does not cover the product.</div>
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
                Recommended sizes — <strong>Hero Slider:</strong> <code>1920 × 800 px</code> (12:5 wide, main subject right of centre; phones crop the sides) · <strong>Promo Strip:</strong> <code>1200 × 480 px</code> (5:2 landscape) · <strong>Category Showcase:</strong> <code>800 × 800 px</code> (1:1 square). Formats: JPG, PNG, WebP.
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
              <input type="file" name="video_file" id="bannerVideoFileInput" class="form-control mb-2" accept="video/mp4,video/webm" onchange="onBannerVideoSelected(this)">
              <input type="hidden" name="remove_video" id="removeBannerVideoInput" value="0">
              <div class="d-flex justify-content-between align-items-center mb-1">
                <label class="form-label small fw-semibold mb-0">Or Video URL / Storage Key</label>
                <?php if (!empty($curVideoUrl)): ?>
                  <button type="button" class="btn btn-sm btn-outline-danger py-0 px-2" onclick="removeBannerVideo()" title="Remove video attachment">
                    <i class="bi bi-trash me-1"></i> Remove Video
                  </button>
                <?php endif; ?>
              </div>
              <input type="text" name="video_url" id="bannerVideoUrlInput" class="form-control" value="<?= e($curVideoUrl) ?>" placeholder="https://... or banner/2026/...mp4" oninput="updateBannerPreview()" onchange="updateBannerPreview()">
            </div>
          </div>
          <?php
            $resolvedCurVideoUrl = '';
            if ($curVideoUrl !== '') {
                $resolvedCurVideoUrl = (str_starts_with($curVideoUrl, 'http') || str_starts_with($curVideoUrl, '/'))
                    ? $curVideoUrl
                    : banner_image_url($curVideoUrl);
            }
          ?>
          <script>
            var bannerPreviewState = {
              savedImageUrl: <?= json_encode($bannerUrl ?: '') ?>,
              selectedImageUrl: '',
              savedVideoUrl: <?= json_encode($resolvedCurVideoUrl ?: '') ?>,
              selectedVideoUrl: ''
            };

            function toggleBannerMediaType(type) {
              document.getElementById('bannerImageUploadWrap').style.display = (type === 'video') ? 'none' : 'block';
              document.getElementById('bannerVideoUploadWrap').style.display = (type === 'video') ? 'block' : 'none';
              updateBannerPreview();
            }
            function removeBannerImage() {
              var fileInput = document.getElementById('bannerImageInput');
              var removeInput = document.getElementById('removeBannerImageInput');
              var box = document.getElementById('bannerCurrentImageBox');
              if (fileInput) fileInput.value = '';
              if (removeInput) removeInput.value = '1';
              bannerPreviewState.savedImageUrl = '';
              bannerPreviewState.selectedImageUrl = '';
              if (box) {
                box.classList.remove('d-inline-flex');
                box.classList.add('d-none');
              }
              updateBannerPreview();
            }
            function onBannerImageSelected(input) {
              var removeInput = document.getElementById('removeBannerImageInput');
              var box = document.getElementById('bannerCurrentImageBox');
              var thumb = document.getElementById('bannerCurrentImageThumb');
              var label = document.getElementById('bannerCurrentImageLabel');
              if (removeInput) removeInput.value = '0';
              if (input.files && input.files[0]) {
                var file = input.files[0];
                var url = URL.createObjectURL(file);
                bannerPreviewState.selectedImageUrl = url;
                if (thumb) thumb.src = url;
                if (label) label.textContent = file.name;
                if (box) {
                  box.classList.remove('d-none');
                  box.classList.add('d-inline-flex');
                }
              }
              updateBannerPreview();
            }
            function onBannerVideoSelected(input) {
              var rv = document.getElementById('removeBannerVideoInput');
              if (rv) rv.value = '0';
              if (input.files && input.files[0]) {
                bannerPreviewState.selectedVideoUrl = URL.createObjectURL(input.files[0]);
              } else {
                bannerPreviewState.selectedVideoUrl = '';
              }
              updateBannerPreview();
            }
            function removeBannerVideo() {
              var vf = document.getElementById('bannerVideoFileInput');
              var vu = document.getElementById('bannerVideoUrlInput');
              var rv = document.getElementById('removeBannerVideoInput');
              if (vf) vf.value = '';
              if (vu) vu.value = '';
              if (rv) rv.value = '1';
              bannerPreviewState.savedVideoUrl = '';
              bannerPreviewState.selectedVideoUrl = '';
              updateBannerPreview();
            }
            var bannerPreviewDevice = 'desktop';
            var bannerPosTouched = <?= json_encode(['desktop' => !empty($banner['text_pos_desktop']) || isset($_POST['text_pos_desktop']), 'mobile' => !empty($banner['text_pos_mobile']) || isset($_POST['text_pos_mobile'])]) ?>;

            function setBannerPreviewDevice(device) {
              bannerPreviewDevice = device;
              updateBannerPreview();
            }

            function onBannerPositionPicked(device) {
              bannerPosTouched[device] = true;
              setBannerPreviewDevice(device);
            }

            // Mirrors banner_text_position(): until someone picks, the default follows the placement
            function onBannerPlacementChanged(placement) {
              if (!bannerPosTouched.mobile) {
                document.getElementById('pos-mobile-' + (placement === 'hero' ? 'top-left' : 'middle-left')).checked = true;
              }
              updateBannerPreview();
            }

            // Mirrors the data-pos-d / data-pos-m rules in coza-custom.css
            function previewBannerPosition(placement, card, scrim, sub) {
              var positioned = placement !== 'category_row';
              document.getElementById('bannerPositionWrap').style.display = positioned ? '' : 'none';
              document.getElementById('previewDeviceToggle').style.display = positioned ? '' : 'none';
              ['desktop', 'mobile'].forEach(function (d) {
                document.getElementById('posLabel-' + d).textContent = document.querySelector('[name="text_pos_' + d + '"]:checked').dataset.label;
                document.getElementById('previewDevice-' + d).classList.toggle('active', d === bannerPreviewDevice);
              });

              var phone = positioned && bannerPreviewDevice === 'mobile';
              var pos = positioned ? document.querySelector('[name="text_pos_' + bannerPreviewDevice + '"]:checked').value.split('-') : ['middle', 'center'];
              var flex = { top: 'flex-start', left: 'flex-start', middle: 'center', center: 'center', bottom: 'flex-end', right: 'flex-end' };
              card.style.justifyContent = flex[pos[0]];
              card.style.alignItems = flex[pos[1]];
              card.style.setProperty('text-align', pos[1], 'important');
              // Heroes and promos show the subtitle above the title, category cards below it
              var title = document.getElementById('prevTitle');
              title.parentNode.insertBefore(positioned ? sub : title, positioned ? title : sub);
              sub.style.marginLeft = pos[1] === 'left' ? '0' : 'auto';
              sub.style.marginRight = pos[1] === 'right' ? '0' : 'auto';
              card.style.maxWidth = phone ? '300px' : '';
              card.style.marginLeft = card.style.marginRight = 'auto';
              card.style.backgroundPosition = (phone && placement === 'hero' ? { left: '72%', center: '50%', right: '28%' }[pos[1]] : '50%') + ' center';

              var angle = { left: '90deg', right: '270deg' }[pos[1]];
              if (placement === 'hero' && pos[0] !== 'middle' && (phone || pos[1] === 'center')) {
                angle = pos[0] === 'top' ? '180deg' : '0deg';
              }
              scrim.style.background = angle && positioned
                ? 'linear-gradient(' + angle + ', rgba(15,23,42,0.66) 0%, rgba(15,23,42,0.26) 55%, rgba(15,23,42,0.04) 100%)'
                : 'rgba(15, 23, 42, 0.45)';
            }

            function updateBannerPreview() {
              var titleInput = document.getElementById('bannerTitleInput');
              var fontSelect = document.getElementById('titleFontSelect');
              var subInput = document.getElementById('bannerSubInput');
              var btnTextInput = document.getElementById('bannerBtnTextInput');
              var titleColor = document.getElementById('titleColorInput');
              var subColor = document.getElementById('subColorInput');
              var btnBgColor = document.getElementById('btnBgColorInput');
              var btnTextColor = document.getElementById('btnTextColorInput');
              var placementSelect = document.getElementById('bannerPlacementSelect');
              var videoRadio = document.getElementById('mediaTypeVideo');
              var videoUrlInput = document.getElementById('bannerVideoUrlInput');

              var prevCard = document.getElementById('livePreviewCard');
              var prevScrim = document.getElementById('livePreviewScrim');
              var prevVideo = document.getElementById('livePreviewVideo');
              var prevTitle = document.getElementById('prevTitle');
              var prevSub = document.getElementById('prevSub');
              var prevBtn = document.getElementById('prevBtn');
              var prevHint = document.getElementById('livePreviewHint');

              if (!prevCard) return;

              if (prevTitle && titleInput) {
                prevTitle.textContent = titleInput.value.trim() || 'Banner Title';
              }
              if (prevTitle && fontSelect) {
                // "Store Default" is not one font: the storefront uses a serif on the main banner
                var storeDefault = placementSelect && placementSelect.value === 'hero' ? "'Playfair Display', Georgia, serif" : "'Poppins', sans-serif";
                prevTitle.style.fontFamily = (!fontSelect.value || fontSelect.value === 'inherit') ? storeDefault : fontSelect.value;
              }
              if (prevTitle && titleColor) {
                prevTitle.style.color = titleColor.value;
              }
              if (prevSub && subInput) {
                prevSub.textContent = subInput.value.trim() || 'Banner Subtitle text goes here.';
              }
              if (prevSub && subColor) {
                prevSub.style.color = subColor.value;
              }
              if (prevBtn && btnTextInput) {
                prevBtn.textContent = btnTextInput.value.trim() || 'Explore Now';
              }
              if (prevBtn && btnBgColor) {
                prevBtn.style.backgroundColor = btnBgColor.value;
                prevBtn.style.borderColor = btnBgColor.value;
              }
              if (prevBtn && btnTextColor) {
                prevBtn.style.color = btnTextColor.value;
              }

              var isVideo = videoRadio && videoRadio.checked;
              var rawVid = videoUrlInput ? videoUrlInput.value.trim() : '';
              var activeVidUrl = bannerPreviewState.selectedVideoUrl || ((rawVid && (rawVid.indexOf('http') === 0 || rawVid.indexOf('/') === 0)) ? rawVid : bannerPreviewState.savedVideoUrl);
              var activeImgUrl = bannerPreviewState.selectedImageUrl || bannerPreviewState.savedImageUrl;

              if (isVideo && activeVidUrl && prevVideo) {
                prevCard.style.backgroundImage = 'none';
                prevCard.style.backgroundColor = '#0f172a';
                if (prevVideo.getAttribute('src') !== activeVidUrl) {
                  prevVideo.setAttribute('src', activeVidUrl);
                  prevVideo.load();
                }
                prevVideo.style.display = 'block';
                if (prevScrim) prevScrim.style.display = 'block';
              } else {
                if (prevVideo) {
                  prevVideo.pause();
                  prevVideo.style.display = 'none';
                }
                if (activeImgUrl) {
                  prevCard.style.backgroundImage = "url('" + activeImgUrl.replace(/'/g, "\\'") + "')";
                  prevCard.style.backgroundSize = 'cover';
                  prevCard.style.backgroundPosition = 'center';
                  if (prevScrim) prevScrim.style.display = 'block';
                } else {
                  prevCard.style.backgroundImage = 'linear-gradient(135deg, #1f2937, #111827)';
                  if (prevScrim) prevScrim.style.display = 'none';
                }
              }

              if (placementSelect && prevHint) {
                var pl = placementSelect.value;
                if (pl === 'hero') {
                  prevCard.style.minHeight = '240px';
                  prevHint.textContent = 'Preview approximates Hero Slider styling.';
                } else if (pl === 'promo_strip') {
                  prevCard.style.minHeight = bannerPreviewDevice === 'mobile' ? '150px' : '190px';
                  prevHint.textContent = 'Preview approximates Promo Strip styling.';
                } else {
                  prevCard.style.minHeight = '260px';
                  prevHint.textContent = 'Preview approximates Category Showcase card styling.';
                }
                previewBannerPosition(pl, prevCard, prevScrim, prevSub);
              }
            }
            document.addEventListener('DOMContentLoaded', updateBannerPreview);
          </script>

          <div class="row g-3 mb-3">
            <div class="col-md-5">
              <label class="form-label fw-semibold">Placement</label>
              <?php $pl = $curPlacement; ?>
              <select name="placement" id="bannerPlacementSelect" class="form-select" onchange="onBannerPlacementChanged(this.value)">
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
      <div class="card-header bg-white py-3 border-bottom d-flex justify-content-between align-items-center">
        <h6 class="mb-0 fw-semibold"><i class="bi bi-eye text-primary me-2"></i> Live Storefront Preview</h6>
        <div class="btn-group btn-group-sm" id="previewDeviceToggle" role="group" aria-label="Preview size">
          <button type="button" class="btn btn-outline-secondary active" id="previewDevice-desktop" onclick="setBannerPreviewDevice('desktop')">Desktop</button>
          <button type="button" class="btn btn-outline-secondary" id="previewDevice-mobile" onclick="setBannerPreviewDevice('mobile')">Phone</button>
        </div>
      </div>
      <div class="card-body p-4">
        <?php
          $prevTitleText = trim((string)($_POST['title'] ?? ($banner['title'] ?? '')));
          $prevSubText   = trim((string)($_POST['subtitle'] ?? ($banner['subtitle'] ?? '')));
          $prevBtnText   = trim((string)($_POST['button_text'] ?? ($banner['button_text'] ?? '')));
          $prevBgStyle   = !empty($bannerUrl)
              ? "background-image: url('" . e($bannerUrl) . "'); background-size: cover; background-position: center;"
              : "background: linear-gradient(135deg, #1f2937, #111827);";
        ?>
        <div id="livePreviewCard" class="p-4 rounded border text-center position-relative overflow-hidden"
             style="min-height: 240px; display: flex; flex-direction: column; justify-content: center; align-items: center; <?= $prevBgStyle ?>">
          <video id="livePreviewVideo" autoplay muted loop playsinline
                 style="position: absolute; inset: 0; width: 100%; height: 100%; object-fit: cover; z-index: 0; display: none;"></video>
          <div id="livePreviewScrim"
               style="position: absolute; inset: 0; background: rgba(15, 23, 42, 0.45); z-index: 1; display: <?= !empty($bannerUrl) ? 'block' : 'none' ?>;"></div>
          <div class="position-relative" style="z-index: 2;">
            <h4 id="prevTitle" class="fw-bold mb-2" style="color: <?= e($curTitleColor) ?>; font-family: <?= e($curTitleFont) ?>;">
              <?= e($prevTitleText !== '' ? $prevTitleText : 'Banner Title') ?>
            </h4>
            <p id="prevSub" class="small mb-3" style="max-width: 320px; color: <?= e($curSubColor) ?>;">
              <?= e($prevSubText !== '' ? $prevSubText : 'Banner Subtitle text goes here.') ?>
            </p>
            <button type="button" id="prevBtn" class="btn btn-sm px-3 fw-semibold" style="background-color: <?= e($curBtnBgColor) ?>; border-color: <?= e($curBtnBgColor) ?>; color: <?= e($curBtnTextColor) ?>;">
              <?= e($prevBtnText !== '' ? $prevBtnText : 'Explore Now') ?>
            </button>
          </div>
        </div>
        <div id="livePreviewHint" class="text-muted small mt-2 text-center">
          Preview approximates hero banner styling on desktop.
        </div>
      </div>
    </div>
  </div>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
