<?php
/**
 * CLI Cache Warmer: pre-populates hot catalog, settings, categories, and footer pages.
 * Usage: php bin/cache-warm.php
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit(1);
}

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/catalog.php';

$warmed = 0;

// 1. Settings
setting_cache();
$warmed++;

// 2. Footer CMS pages
FileCache::remember('pages:footer', 1800, static function (): array {
    $st = db()->query("SELECT slug, title FROM pages WHERE show_in_footer = 1 AND status = 'published' ORDER BY position ASC, id ASC");
    return $st ? $st->fetchAll() : [];
});
$warmed++;

// 3. Top 50 active products by slug & options
try {
    $rows = db()->query("SELECT id, slug FROM products WHERE status = 'active' AND deleted_at IS NULL ORDER BY id DESC LIMIT 50")->fetchAll();
    foreach ($rows as $r) {
        if (!empty($r['slug'])) {
            product_get_by_slug((string)$r['slug']);
            $warmed++;
        }
        product_options_get((int)$r['id']);
        $warmed++;
    }
} catch (Throwable $e) {
    fwrite(STDERR, "Warning warming products: " . $e->getMessage() . "\n");
}

echo "Cache warm complete: {$warmed} entries checked/populated.\n";
exit(0);
