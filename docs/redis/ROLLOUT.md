# Redis Staged Rollout Runbook

## Phase 0: Pre-flight (Default Drivers)
1. Deploy code with default `.env` flags (`CACHE_DRIVER=file`, `SESSION_DRIVER=files`, `RATE_LIMIT_DRIVER=file`, `TRAFFIC_BUFFER_DRIVER=db`).
2. Start `redis-cache` (6379, `allkeys-lru`) and `redis-state` (6380, `volatile-ttl` + AOF).
3. Run `php bin/redis-check.php` and `php bin/redis-lint.php` to verify connectivity and architecture compliance.

## Phase 1: Enable Cache Driver
1. Set `CACHE_DRIVER=redis`.
2. Run `php bin/cache-warm.php` to pre-warm settings, footer pages, and top 50 products.
3. Verify `/healthz` and `/readyz` return HTTP 200 and `?timing=1` shows `RedisCache` hits.

## Phase 2: Enable Distributed Sessions & Rate Limiting
1. Set `SESSION_DRIVER=redis`, `RATE_LIMIT_DRIVER=redis`, and `TRUSTED_PROXIES=<proxy-cidr>`.
2. Verify login, logout (`session_regenerate_id(true)`), and `api/availability.php` 304 ETag responses.

## Phase 3: Enable Telemetry Buffering
1. Set `TRAFFIC_BUFFER_DRIVER=redis`.
2. Verify `cron/flush_telemetry.php` is active (`* * * * *`) and drains `{telemetry}:traffic:dirty` and `{telemetry}:analytics:queue`.

## Instant Rollback
Set any driver flag back to `file` / `files` / `db` and reload PHP-FPM / Apache — zero schema changes or data migrations required.
