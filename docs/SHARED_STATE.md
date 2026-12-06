# Shared State Inventory & Multi-Container Readiness (Level 2 Prerequisite)

This document inventories every local-disk or per-process runtime state in the codebase, explains its purpose, specifies the shared alternative for multi-container deployments (`SHARED_STATE=1`), and documents failure behavior when Redis is unavailable in split mode.

---

## 1. Local-Disk & Per-Process State Inventory

| State / Path | Exact `file:line` | Purpose | Shared Alternative (`SHARED_STATE=1`) |
|---|---|---|---|
| `storage/cache/` (`FileCache` / `FileCacheDriver`) | `includes/cache/FileCacheDriver.php:23`, `includes/FileCache.php:39-46`, `includes/cache/RedisCache.php:27` | 2-char sub-sharded file cache and fail-open fallback when `CACHE_DRIVER=file` or Redis `cache` fails | `CACHE_DRIVER=redis` (`RedisCache` on Redis `cache` role). When `SHARED_STATE=1`, `FileCache` / `FileCacheDriver` is never used as fallback or source of truth (falls back to `NullCache`). |
| `storage/pretty_urls.on` | `includes/functions.php:217`, `admin/settings.php:656` | Local lockfile toggled by Admin Settings to indicate pretty URLs are active | DB `settings` table (`key_name = 'pretty_urls'`). When `SHARED_STATE=1`, `pretty_urls_active()` reads exclusively from `settings` and ignores `storage/pretty_urls.on`. |
| `storage/product_sync.lock` | `cron/product_sync.php:18-24,41-42` | `flock()` mutex preventing overlapping Google Sheets product sync runs | Redis distributed lock (`cache_lock('product_sync', 300)`) on Redis `state` role, falling back to MySQL `GET_LOCK('jp_product_sync', 0)`. Local `flock()` is used only when `SHARED_STATE=0`. |
| `storage/cron_heartbeats.json` | `includes/functions.php:1428-1455` (called by `cron/process_mail_queue.php:118`, `cron/purge_recycle_bin.php:43,99`, `cron/flush_telemetry.php:165`) | JSON file storing last run timestamps/status of cron workers | Redis `state` hash `{cron}:heartbeats` and atomic per-job rows (`cron_hb_<job>`) in DB `settings` table; local JSON file is only a fallback when both Redis and DB are unavailable. |
| `storage/monitor_state.json` & `storage/collect_metrics.lock` | Removed legacy collector (`monitoring/README.md:156`, `monitoring/prometheus/rules/alerts.yml:241`) | Legacy host-metrics collector state/lock (`cron/collect_metrics.php` was removed from the main app) | Container & host metrics are collected by Prometheus, Node Exporter, cAdvisor, and MySQL Exporter; no active PHP writers remain. |
| `storage/monitor_error.log` & `storage/access_log_parser.log` | `includes/traffic.php:235-242`, `cron/parse_access_log.php:11,22-29` | Local diagnostic append log for traffic recording & access-log parser errors | Container stdout/stderr / Graylog GELF / DB logs; non-critical diagnostic file only. |
| `sys_get_temp_dir()/jp_ratelimit/*.rl` (`RateLimiter`) | `includes/RateLimiter.php:21,43-63` | File-backed fixed-window rate-limit counters when `RATE_LIMIT_DRIVER=file` or Redis `state` is unreachable | `RATE_LIMIT_DRIVER=redis` (atomic Lua `INCR` + `EXPIRE` on Redis `state` role). |
| `sys_get_temp_dir()/jp_lock_*.lock` (`cache_lock`) | `includes/cache/helpers.php:130-148,162-170` | Local `flock()` fallback for `cache_lock()` / `cache_unlock()` when Redis `state` is unreachable | Redis `state` role (`SET NX PX` Lua) with MySQL `GET_LOCK()` distributed fallback when `SHARED_STATE=1`. |
| `sys_get_temp_dir()/jp_redis_cb_*` | `includes/cache/ConnectionManager.php:67-74` | Per-container 30s circuit-breaker cooldown marker when Redis is unreachable | Intentionally per-container fast-fail protection (prevents each container from stalling on dead Redis sockets). |
| PHP file sessions & `RedisSessionHandler` file fallback | `config/config.php:182-189`, `includes/cache/RedisSessionHandler.php:45-49,82-87,109-110` | `session.save_handler=files` or container-local `sess_*` fallback files when Redis `state` fails | `SESSION_DRIVER=redis` on Redis `state` role (persistent AOF). |
| Local uploads fallback (`assets/uploads/`, `UPLOADS_PATH`) | `src/Storage/StorageConfig.php`, `src/Storage/LocalStorage.php`, `src/Storage/StorageManager.php`, `uploads.php:52-57` | Local upload storage or S3 failure failover (`STORAGE_FALLBACK=local`) | `STORAGE_PRIMARY=s3` (with S3/IAM credentials) and/or a shared volume mounted across `app-shop`, `app-admin`, `app-seller`, and `scheduler` (`SHARED_STORAGE_VOLUME=1`), with `bin/sync-storage.php` promoting any fallback files. |
| Image variants (`UPLOADS_PATH/cache/`) & GD temp files | `includes/images.php:7-10,15-108`, `uploads.php:122-154`, `src/Storage/ImageProcessor.php:115,168,216` | On-demand resized WebP/JPEG variants and temporary GD processing files | Derived cache only (not source of truth). Shared when `UPLOADS_PATH` is a shared volume; otherwise acts as a per-container read-through cache, and `uploads.php:122-154` falls back gracefully to the base image/S3 if a variant is missing on a sibling container. |
| In-request `ArrayCache` & PHP `OPcache` | `includes/cache/ArrayCache.php`, `docker/php.ini` | Request-scoped memoization and bytecode cache | Intentionally per-request / per-process; no cross-container sharing needed. |
| Database migration lock (`jp_migrate`) | `bin/migrate.php:22-33` | Serializes concurrent container startup migrations | Already uses MySQL `GET_LOCK('jp_migrate', 30)`. |

---

## 2. Behavior When Redis Is Down in Split Mode (`SHARED_STATE=1`)

In multi-container (Level 2) mode, `redis-cache` (ephemeral `allkeys-lru`) and `redis-state` (persistent AOF `volatile-ttl`) provide the shared runtime plane. If Redis becomes unreachable while `SHARED_STATE=1`:

1. **Circuit Breaker (`ConnectionManager`)**: Each container trips a 30-second per-container circuit breaker (`jp_redis_cb_cache` / `jp_redis_cb_state`) on the first socket error so requests do not hang waiting on TCP timeouts.
2. **Application Cache (`CACHE_DRIVER=redis`)**: `RedisCache` fails over to `NullCache` (NOT `FileCacheDriver`), avoiding stale container-local disk caches. Requests recompute from MySQL directly (higher DB load, but data stays consistent across containers).
3. **Sessions (`SESSION_DRIVER=redis`)**: `RedisSessionHandler` fails open to container-local `sess_*` files in `sys_get_temp_dir()`. Existing sessions stored in Redis cannot be read until `redis-state` recovers, and new sessions are local to the handling container (note: since `app-shop` and `app-admin` are separated by subdomain, single-replica per panel still preserves sticky local fallback, though multi-replica per panel requires `redis-state` to be up).
4. **Distributed Locks (`cache_lock`)**: Locks fall back from Redis `state` to MySQL `GET_LOCK(...)` when `SHARED_STATE=1`, preserving mutual exclusion for `cron/product_sync.php` across containers without touching local disk.
5. **Rate Limiter (`RATE_LIMIT_DRIVER=redis`)**: Falls back to per-container temp counters in `sys_get_temp_dir()/jp_ratelimit`; effective rate limits become per-container rather than cluster-wide until `redis-state` recovers.
6. **Telemetry Buffer (`TRAFFIC_BUFFER_DRIVER=redis`)**: `traffic_record()` falls back to buffering directly in MySQL or dropping non-critical telemetry rather than blocking responses.
7. **Cron Heartbeats (`cron_record_heartbeat`)**: Writes persist to the DB `settings` table (`cron_hb_<job>`) in addition to Redis `state`, so heartbeat visibility survives Redis outages.
8. **Pretty URLs (`pretty_urls_active`)**: Read directly from DB `settings` (`pretty_urls`), unaffected by Redis outages (other than settings cache miss).
