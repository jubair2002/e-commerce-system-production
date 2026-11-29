# Redis Operations & Troubleshooting

## Diagnostic Commands
- `php bin/redis-check.php` — verifies `cache` & `state` connectivity, latency, and circuit breaker state.
- `php bin/redis-audit.php` — scans prefixed keys, checks missing TTLs (excluding `:ver` keys), and flags values > 512KB.
- `php bin/cache-warm.php` — pre-warms hot settings, footer pages, and top 50 products.
- `php bin/redis-lint.php` — static check enforcing `ConnectionManager` isolation and Cluster-safe patterns.

## Circuit Breaker
- Connect/read timeout: `150ms`.
- Cooldown: `30s` file-backed circuit breaker in `sys_get_temp_dir()`.
- When open, all reads/writes fail-open to `FileCacheDriver`, local file sessions, local `RateLimiter` files, `flock()`, or direct MySQL.

## Cache Flushing
- Admin UI: **Settings -> Storefront -> Flush Application Cache** (`flush_app_cache`).
- Namespace bump: `cache_bump('products')` increments `{prefix}{products}:ver` in O(1) without blocking Redis.
