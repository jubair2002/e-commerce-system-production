# Product Recycle Bin — Phase 1 Audit

## 1. Existing Product Delete Flows & Foreign Keys

### Delete Call Sites
- `admin/products.php:15-51` — Single delete (`POST action=delete`, requires `products.delete`, CSRF + `log_activity('product.delete', ...)`):
  - Deletes primary `products.file_id` via `storage()->deleteFile()` and local `UPLOADS_PATH . '/products/' . $p['image']`.
  - Deletes all `product_images` rows' `file_id` via `storage()->deleteFile()` and local `UPLOADS_PATH . '/products/' . $g['filename']`.
  - Executes `DELETE FROM products WHERE id = :id`.
  - Calls `cache_invalidate_product()`.
- `admin/products.php:68-96` — Bulk delete (`POST action=bulk`, `bulk_op=delete`, requires `products.delete`, CSRF + `log_activity('product.bulk_delete', ...)`):
  - Loops `products` for `file_id` / `image` cleanup, loops `product_images` for `file_id` / `filename` cleanup.
  - Executes `DELETE FROM products WHERE id IN ($inClause)`.
  - Calls `cache_invalidate_product()`.
- `admin/product_form.php` — Does not delete `products` rows (only deletes obsolete `product_variants` when options change).

### Foreign Key Constraints Referencing `products` / `product_variants` (`sql/schema.sql`)
- `order_items.product_id` → `products(id)` **`ON DELETE SET NULL`** (`fk_oi_product`, line 136); `order_items` preserves `product_name`, `sku`, `unit_price`, `qty` so past orders remain intact.
- `product_options.product_id` → `products(id)` **`ON DELETE CASCADE`** (`fk_po_product`, line 169).
- `product_option_values.option_id` → `product_options(id)` **`ON DELETE CASCADE`**.
- `product_variants.product_id` → `products(id)` **`ON DELETE CASCADE`** (`fk_variant_product`, line 205).
- `product_variant_values.variant_id` → `product_variants(id)` **`ON DELETE CASCADE`** (`fk_pvv_variant`, line 214).
- `product_images.product_id` → `products(id)` **`ON DELETE CASCADE`** (`fk_pi_product`, line 230); `variant_id` → `product_variants(id)` `ON DELETE SET NULL`.
- `wishlists.product_id` → `products(id)` **`ON DELETE CASCADE`** (`fk_wl_product`, line 1070).
- `product_reviews.product_id` → `products(id)` **`ON DELETE CASCADE`** (`fk_pr_product`, line 1209).
- `inventory_movements`, `homepage_section_products`, `product_stats_daily` — no FKs (plain `product_id` columns).

---

## 2. Queries Reading `products` or `product_variants`

| File : Line | Filters `status='active'`? | Must exclude trashed (`deleted_at IS NULL`)? | Note |
|---|---|---|---|
| `index.php:62,82,105,126,151,402` | Yes (`status='active'`) | Yes (defense-in-depth + status) | Homepage categories, new arrivals, best sellers, featured, custom grids, banner count |
| `index.php:184` | No (`r.status='approved'`) | No (historical approved review link) | Links to product; clicking trashed product returns 404 |
| `storefront/shop/index.php:70,112,128` | Yes (`p.status='active'`) | Yes | Catalog grid & variant attribute filter counts |
| `storefront/shop/category.php:137,149` | Yes (`p.status='active'`) | Yes | Category listing |
| `storefront/shop/product.php:20,172` | Yes (`p.status='active'`) | Yes | Product detail & related products (returns 404 when trashed) |
| `storefront/seo/sitemap.php:28` | Yes (`status='active'`) | Yes | XML sitemap |
| `api/availability.php:51` | Non-admin: Yes; Admin: No | Yes (`p.deleted_at IS NULL`) | Trashed products treated as unavailable on storefront |
| `api/availability_stream.php:51` | No (`product_variants`) | Yes (join `products` or filter) | SSE stream |
| `api/search_suggest.php:24,62` | Yes (`p.status='active'`) | Yes | Autocomplete suggestions |
| `api/review.php:73` | Yes (`status='active'`) | Yes | Review submission check |
| `includes/catalog.php:17` | No (`product_get`) | No (internal/admin/order restock) | Used by `stock_restore_for_order`, `recycle_bin`, etc. |
| `includes/catalog.php:34` | Yes (`product_get_by_slug`) | Yes | Storefront slug lookup |
| `includes/shop_bootstrap.php:472` | Checks `$p['status'] !== 'active'` | Yes (`!empty($p['deleted_at'])`) | `cart_load()` purges inactive/trashed items |
| `account/wishlist.php:72` | No | Yes (`p.deleted_at IS NULL`) | Customer wishlist should not show trashed products |
| `account/export.php:66` | No | Yes (`p.deleted_at IS NULL`) | GDPR export |
| `account/order.php:182` | No (`LEFT JOIN`) | **No** (historical order view) | Past order must still show product name/slug |
| `includes/inventory.php:53,175` | No | `stock_adjust`: No (cancel restock must work); `stock_check_low`: **Yes** | `stock_check_low` must NOT email for trashed products (`deleted_at IS NOT NULL`) |
| `admin/products.php:149,161` | Filterable | **Yes** (`p.deleted_at IS NULL`) | Main admin product list & counts |
| `admin/products.php:61,65` | No | **Yes** (`deleted_at IS NULL`) | Bulk activate/deactivate must not touch trashed products |
| `admin/product_form.php:28` | No | Redirect to `recycle_bin.php` if trashed | Prevents editing trashed products |
| `admin/dashboard.php:32-49` | Mixed | **Yes** (`deleted_at IS NULL`) | Total, active, out-of-stock, featured, valuation, low stock |
| `admin/inventory.php:82,95,192,215` | No | **Yes** (`p.deleted_at IS NULL`) | Overview, CSV stock import lookup |
| `admin/inventory.php:262,306` | No (`LEFT JOIN`) | **No** (historical ledger) | Movement history still shows product name |
| `admin/categories.php:48` | No | **Yes** (`p.deleted_at IS NULL`) | Category product count |
| `admin/includes/header.php:69` | Yes (`status='active'`) | **Yes** (`deleted_at IS NULL`) | Low-stock navbar notification count |
| `admin/analytics_product.php:18` & `includes/analytics.php:355,918,939,1064,1093` | No | Historical revenue/sales: **No**; active catalog/inventory reports: **Yes** | Past sales still show trashed product names |
| `metrics.php:100,105` | Yes (`status='active'`) | Yes (`deleted_at IS NULL`) | Prometheus metrics |
| `bin/cache-warm.php:31` | Yes (`status='active'`) | Yes (`deleted_at IS NULL`) | Cache warmer |
| `bin/cleanup-orphans.php:82` | No | **No** (intentionally checks `products.file_id` so trashed product files are NOT purged!) | Keeps trashed files safe until permanent purge |
| `sql/schema.sql:327` (`v_product_stock`) | No | No (view joins `products p`) | Filtered by callers |

---

## 3. Unique Indexes & Duplicate Checks
- `products.slug`: `VARCHAR(220) NOT NULL UNIQUE` (`sql/schema.sql:73`).
- `products.sku`: `VARCHAR(80) DEFAULT NULL` with non-unique index `idx_products_sku` (`sql/schema.sql:74,90`).
- `product_variants.sku`: `VARCHAR(80) DEFAULT NULL` (check `product_form.php:175,238`).
- `admin/product_form.php:173-183, 237-246`: Checks `products.sku` and `product_variants.sku` with `id <> ?`. Needs to detect if the conflicting `products.id` has `deleted_at IS NOT NULL` and report: `"used by a product in the Recycle Bin: restore it or delete it permanently"`. Also check `slug` conflicts against trashed products!
- `admin/product_import.php:322, 522, 730, 802`: Loads all `products` into `$existingProducts['sku:...']`. Currently upserts any matched SKU — must detect `deleted_at IS NOT NULL`, block/error the row with the Recycle Bin conflict message, and never silently update a trashed product!

---

## 4. `products.status` Column Definition
- Defined in `sql/schema.sql:81` as:
  `` `status` ENUM('active','inactive','draft') NOT NULL DEFAULT 'active' ``
- Allowed values: `'active'`, `'inactive'`, `'draft'`. No new ENUM value will be added.

---

## 5. Permission Catalog & RBAC Presets (`includes/permissions.php`)
- `products.delete` is under `catalog` (`includes/permissions.php:56-59`).
- Roles that currently have `products.delete`:
  - `admin` (`['*']` wildcard)
  - `manager` (explicit list includes `'products.delete'`)
- `editor` and `support` do NOT have `products.delete`.
- New permissions to add under `catalog`:
  - `recycle_bin.view` (granted to `admin` via `*`, `manager`)
  - `recycle_bin.restore` (granted to `admin` via `*`, `manager`)
  - `recycle_bin.purge` (granted to `admin` via `*` — super admin / wildcard roles only)

---

## 6. Flash Messages (`includes/functions.php:366` & `admin/includes/header.php:234-239`)
- `flash(string $type, string $message)` stores `['type' => $type, 'message' => $message]` in `$_SESSION['_flash']`.
- `admin/includes/header.php:236` renders `<?= e($f['message']) ?>` (HTML-escaped).
- To support safe links (e.g. "View Recycle Bin" or "Edit product") without raw HTML injection, we will add optional `link_url` and `link_label` fields (`flash_with_link()`), rendered with `e()` in `admin/includes/header.php`.

---

## Phase 2 & 3 Implementation Summary (Final)

### Added Files
- `migrations/005_recycle_bin.up.sql` & `migrations/005_recycle_bin.down.sql` — additive `deleted_at`, `deleted_by`, `deleted_prev_status`, and `idx_products_deleted_at`.
- `includes/recycle_bin.php` — `product_recycle_bin_ensure_columns()`, `product_recycle_bin_count()`, `product_trash()`, `product_restore()`, `product_purge()`.
- `admin/recycle_bin.php` — Recycle Bin admin UI (filters, pagination, one-click restore, bulk restore/purge, empty bin, retention days setting).
- `cron/purge_recycle_bin.php` — CLI auto-purge cron (`--dry-run`, `--verbose`, batch of 50, `cache_lock`, heartbeat).
- `tests/test_recycle_bin_suite.php` — Automated test suite.
- `docs/recycle_bin/QA.md` — Manual QA checklist.

### Modified Files & Queries
- `sql/schema.sql` — Mirrored `deleted_at`, `deleted_by`, `deleted_prev_status`, `idx_products_deleted_at` on `products`.
- `includes/functions.php` — Included `recycle_bin.php`; added `flash_with_link()` and optional safe link params to `flash()`.
- `includes/permissions.php` — Added `recycle_bin.view`, `recycle_bin.restore`, `recycle_bin.purge`; granted `view` + `restore` to `manager`.
- `includes/inventory.php` — `stock_check_low()` skips trashed/inactive products (`!empty($product['deleted_at'])`).
- `includes/catalog.php` — `product_get_by_slug()` adds `AND deleted_at IS NULL`.
- `includes/shop_bootstrap.php` — `cart_load()` purges items where `!empty($product['deleted_at'])`.
- `admin/includes/header.php` — Safely renders flash links via `e()`; low-stock navbar count adds `AND deleted_at IS NULL`.
- `admin/includes/sidebar.php` — Added **Recycle Bin** link with live counter badge.
- `admin/products.php` — Single & bulk delete call `product_trash()`; list, counts, and bulk activate/deactivate exclude `deleted_at IS NOT NULL`; updated labels/confirms to "Move to Recycle Bin".
- `admin/product_form.php` — Redirects trashed products to `recycle_bin.php`; checks slug & SKU (product + variant) conflicts against trashed products.
- `admin/product_import.php` — Rejects CSV rows matching trashed products with a Recycle Bin conflict message; guards update query against trashed rows.
- `admin/dashboard.php` — KPIs, valuation, low-stock, and recent products exclude `deleted_at IS NULL`.
- `admin/inventory.php` — Overview simple/variant queries and CSV SKU lookup exclude `p.deleted_at IS NULL`.
- `admin/categories.php` — Category product count excludes `p.deleted_at IS NULL`.
- `account/wishlist.php`, `account/export.php` — Exclude `p.deleted_at IS NULL`.
- `api/availability.php`, `api/search_suggest.php`, `storefront/shop/product.php`, `storefront/seo/sitemap.php`, `metrics.php`, `bin/cache-warm.php` — Exclude `deleted_at IS NULL`.
- `docker/cron/crontab`, `DEPLOY.md`, `Deployment.txt` — Scheduled `cron/purge_recycle_bin.php` daily at `03:15`.

