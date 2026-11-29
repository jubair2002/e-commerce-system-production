# Cache Invalidation Matrix

| Namespace / Key | Driver | TTL | Invalidated By | Notes |
|---|---|---|---|---|
| `settings:all` (`settings` ns) | Cache | 3600s | `update_setting()`, `settings_save()` -> `cache_bump('settings')` | Also syncs `pretty_urls` across containers |
| `categories:tree` (`categories` ns) | Cache | 300-600s | `admin/categories.php`, `admin/category_form.php`, `admin/product_import.php` | Bumps `categories`, `shop`, `home`, `search`, `sitemap` |
| `products:*`, `products:slug:{sha1}`, `products:options:{id}` | Cache | 120-600s | `product_form.php`, `products.php`, `gallery_action.php`, `product_import.php`, `stock.changed` hook | Negative cache (30s) on missing slug |
| `reviews:p:{productId}` (`reviews` ns) | Cache | 300s | `product_recalculate_rating()`, `admin/reviews.php` | Bumps `reviews`, `products` |
| `pages:footer`, `pages:{slug}` (`pages` ns) | Cache | 1800s | `admin/pages.php`, `admin/page_form.php` | Bumps `pages`, `sitemap` |
| `banners:*` (`banners` ns) | Cache | 600s | `admin/banners.php`, `admin/banner_form.php` | Bumps `banners`, `home` |
| `shipping:*` (`shipping` ns) | Cache | 600s | `admin/settings.php` shipping CRUD | Bumps `shipping` |
| `search:popular_cats`, `search:q:{sha1}` | Cache | 120-600s | Product/category mutations | Bumps `search` |
| `sitemap:xml` (`sitemap` ns) | Cache (SWR) | 1800s + 3600s stale | Product/category/CMS mutations | Served stale while refreshing under stampede lock |
| `availability:p:{id}:{isAdmin}` | Cache | 3s | `stock.changed` hook, `product_form.php` | `send_etag_response()` excludes `server_time` so 304 works |
| **Never Cached** | — | — | — | Cart (`cart_load`), coupon validation, checkout totals, order stock checks, customer-private pages, CSRF tokens |

## Transaction Safety
- `FileCacheDriver::get()` and `RedisCache::get()` return miss (`$default`) when `db()->inTransaction()` is true.
- `CacheInvalidator::invalidate()` defers namespace bumps and key deletions while `db()->inTransaction()` is true; call `cache_flush_deferred()` after `commit()` or `cache_discard_deferred()` on `rollBack()`.
