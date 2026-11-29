# Horizontal Scaling Guide

## Topology Support (Config-Only)
`ConnectionManager` supports `standalone`, `sentinel`, and `cluster` via `REDIS_{CACHE|STATE}_MODE`:
- **Standalone:** `REDIS_{ROLE}_HOST`, `REDIS_{ROLE}_PORT` (or `REDIS_{ROLE}_URL`).
- **Sentinel:** `REDIS_{ROLE}_MODE=sentinel`, `REDIS_{ROLE}_NODES=host1:26379,host2:26379`, `REDIS_{ROLE}_SENTINEL_MASTER=mymaster`.
- **Cluster:** `REDIS_{ROLE}_MODE=cluster`, `REDIS_{ROLE}_NODES=node1:6379,node2:6379`.

## Cluster-Safe Key Design
- Cache keys: `{prefix}{ns}:v{N}:s{schema}:{rest}` and `{prefix}{ns}:ver` share `{ns}` hash tag.
- Sessions: `{prefix}{sess:<id>}` and `{prefix}{sess:<id>}:lock` share `{sess:<id>}` hash tag.
- Telemetry: `{prefix}{telemetry}:*` shares `{telemetry}` hash tag for atomic Lua & `LMOVE`.

## Multi-Container Deployment
- Use `docker-compose.scale.yml` (`docker compose --profile scale up -d --scale app=3`).
- `APP_ROLE=web` on scaled app replicas; `APP_ROLE=scheduler` on a single cron/worker container.
- All crons use `cache_lock()` on `redis-state` so only one scheduler instance executes each job.
