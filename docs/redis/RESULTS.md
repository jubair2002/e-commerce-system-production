# Cache & ETag Verification Results (Prompt 4)

- **Central Invalidation (`includes/cache_invalidation.php`):**
  - `CacheInvalidator` defers namespace bumps and key deletions inside active DB transactions and flushes on `cache_flush_deferred()`.
  - `stock.changed` hook automatically invalidates `products`, `shop`, `home`, and `availability` namespaces.
- **ETag 304 Fix (`api/availability.php`):**
  - `send_etag_response()` now computes ETag over the payload excluding volatile `server_time`, restoring HTTP `304 Not Modified` hits for unchanged stock payloads.
- **New Cache-Aside Paths:**
  - `pages:footer` (30m TTL) in both Coza and legacy footers.
  - `products:slug:{sha1}` (120s TTL + 30s negative cache) in `product_get_by_slug()`.
  - `reviews:p:{productId}` (5m TTL) in `storefront/shop/product.php`.
  - `search:popular_cats` (10m) & `search:q:{sha1}` (2m) in `api/search_suggest.php`.
  - `sitemap:xml` (30m fresh + 60m stale SWR) in `storefront/seo/sitemap.php`.
