<?php
require_once __DIR__ . '/includes/auth.php';
require_permission('categories.manage');

$id        = (int)($_GET['id'] ?? 0);
$pageTitle = $id ? 'Edit category' : 'Add category';
$errors    = [];

// Ensure parent_id column exists for subcategory support
try {
    if (!db()->query("SHOW COLUMNS FROM categories LIKE 'parent_id'")->fetch()) {
        db()->exec("ALTER TABLE `categories` ADD COLUMN `parent_id` INT NULL DEFAULT NULL AFTER `id`, ADD INDEX `idx_categories_parent` (`parent_id`)");
    }
} catch (Throwable $e) {}

$cat = ['id' => 0, 'parent_id' => null, 'name' => '', 'slug' => '', 'description' => '', 'status' => 'active'];
if ($id) {
    $stmt = db()->prepare('SELECT * FROM categories WHERE id = :id');
    $stmt->execute([':id' => $id]);
    if (!($cat = $stmt->fetch())) {
        flash('warning', 'Category not found.');
        admin_redirect('categories.php');
    }
}

$parentOptions = db()->prepare('SELECT id, name FROM categories WHERE id != :id AND (parent_id IS NULL OR parent_id = 0) ORDER BY name ASC');
$parentOptions->execute([':id' => $id]);
$parentCategories = $parentOptions->fetchAll();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();

    $name        = trim($_POST['name']        ?? '');
    $slug        = trim($_POST['slug']        ?? '');
    $description = trim($_POST['description'] ?? '');
    $status      = $_POST['status'] ?? 'active';
    $parentId    = !empty($_POST['parent_id']) ? (int)$_POST['parent_id'] : null;
    if ($parentId === $id) $parentId = null;

    if ($name === '') $errors[] = 'Name is required.';
    if (!in_array($status, ['active', 'inactive'], true)) $status = 'active';

    if (!$errors) {
        $slug = $slug !== '' ? slugify($slug) : slugify($name);
        $slug = unique_slug($slug, 'categories', $id);

        if ($id) {
            db()->prepare(
                'UPDATE categories SET parent_id=:pid, name=:n, slug=:s, description=:d, status=:st WHERE id=:id'
            )->execute([
                ':pid' => $parentId, ':n' => $name, ':s' => $slug, ':d' => $description,
                ':st' => $status, ':id' => $id,
            ]);
            log_activity('category.update', 'Updated category ' . $name);
            flash('success', 'Category updated.');
        } else {
            db()->prepare(
                'INSERT INTO categories (parent_id, name, slug, description, status)
                 VALUES (:pid, :n, :s, :d, :st)'
            )->execute([
                ':pid' => $parentId, ':n' => $name, ':s' => $slug, ':d' => $description, ':st' => $status,
            ]);
            log_activity('category.create', 'Created category ' . $name);
            flash('success', 'Category created.');
        }
        if (class_exists('FileCache')) {
            FileCache::delete('categories:tree');
            FileCache::deletePattern('categories:*');
            FileCache::deletePattern('shop:*');
            FileCache::deletePattern('home:*');
        }
        admin_redirect('categories.php');
    }

    $cat = array_merge($cat, ['name' => $name, 'slug' => $slug, 'description' => $description, 'status' => $status, 'parent_id' => $parentId]);
}

include __DIR__ . '/includes/header.php';
?>

<div class="row">
  <div class="col-lg-8">
    <div class="card">
      <div class="card-body">
        <h5 class="card-title mb-3"><?= $id ? 'Edit category' : 'Add new category' ?></h5>

        <?php foreach ($errors as $err): ?>
          <div class="alert alert-danger py-2"><?= e($err) ?></div>
        <?php endforeach; ?>

        <form method="post" autocomplete="off" novalidate>
          <?= csrf_field() ?>

          <div class="row g-3">
            <div class="col-md-6">
              <label class="form-label">Name <span class="text-danger">*</span></label>
              <input type="text" name="name" class="form-control"
                     value="<?= e($cat['name']) ?>" required>
            </div>
            <div class="col-md-6">
              <label class="form-label">Slug <small class="text-muted">(auto if blank)</small></label>
              <input type="text" name="slug" class="form-control"
                     value="<?= e($cat['slug']) ?>" placeholder="auto-generated">
            </div>
            <div class="col-md-6">
              <label class="form-label">Parent Category <small class="text-muted">(leave empty for top-level)</small></label>
              <select name="parent_id" class="form-select">
                <option value="">— None (Top-level Category) —</option>
                <?php foreach ($parentCategories as $pc): ?>
                  <option value="<?= (int)$pc['id'] ?>" <?= ((int)($cat['parent_id'] ?? 0) === (int)$pc['id']) ? 'selected' : '' ?>>
                    <?= e($pc['name']) ?>
                  </option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="col-md-6">
              <label class="form-label">Status</label>
              <select name="status" class="form-select">
                <option value="active"   <?= $cat['status'] === 'active'   ? 'selected' : '' ?>>Active</option>
                <option value="inactive" <?= $cat['status'] === 'inactive' ? 'selected' : '' ?>>Inactive</option>
              </select>
            </div>
            <div class="col-12">
              <label class="form-label">Description</label>
              <textarea name="description" class="form-control" rows="4"><?= e($cat['description'] ?? '') ?></textarea>
            </div>
          </div>

          <div class="mt-4 d-flex gap-2">
            <button class="btn btn-primary"><i class="bi bi-check2"></i>
              <?= $id ? 'Save changes' : 'Create category' ?></button>
            <a href="<?= e(admin_url('categories.php')) ?>" class="btn btn-light">Cancel</a>
          </div>
        </form>
      </div>
    </div>
  </div>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
