# Jinishpotro Monitoring Stack (Prometheus + Grafana + Alertmanager)

Production monitoring stack for `jinishpotro.store` running as Docker Compose project `jp-monitoring`.

---

## 1. Architecture & Memory Budget (~1.38 GB / 1.5 GB Target)

| Service | Pinned Image | Memory Limit | Purpose |
|---|---|---|---|
| `prometheus` | `prom/prometheus:v2.55.1` | `512m` | 15d / 5GB retention, rule evaluation, scraping |
| `alertmanager` | `prom/alertmanager:v0.27.0` | `96m` | Email alerts (STARTTLS 587 / SSL 465) |
| `grafana` | `grafana/grafana-oss:11.3.1` | `256m` | 6 provisioned dashboards (`127.0.0.1:3000` only) |
| `node-exporter` | `prom/node-exporter:v1.8.2` | `48m` | Host CPU/RAM/Disk/Net + textfile collector |
| `cadvisor` | `gcr.io/cadvisor/cadvisor:v0.49.1` | `192m` | Docker container CPU, RAM, and restarts |
| `mysqld-exporter` | `prom/mysqld-exporter:v0.15.1` | `64m` | MySQL 8.0 (`jinispotro_db`) internal metrics |
| `redis-exporter-cache` | `oliver006/redis_exporter:v1.66.0` | `32m` | `redis-cache:6379` metrics |
| `redis-exporter-state` | `oliver006/redis_exporter:v1.66.0` | `32m` | `redis-state:6379` metrics |
| `blackbox-exporter` | `prom/blackbox-exporter:v0.25.0` | `48m` | HTTP probes & SSL/TLS certificate expiry |
| `sql-exporter` | `burningalchemist/sql_exporter:0.15.0` | `96m` | Custom business metrics (`jp_*`) every 60s |

- **App network:** `e-commerce-system-production_jinispotro_net` (external)
- **Internal network:** `monitoring_net`

---

## 2. Security Model

- **Only Grafana exposes a port:** Prometheus (`9090`), Alertmanager (`9093`), and all exporters remain internal only. Grafana binds to `${GRAFANA_BIND_IP:-0.0.0.0}:3000` so you can connect via your subdomain or `http://65.2.174.187:3000` (anonymous access and sign-up are disabled; login requires `admin` + `monitoring/secrets/grafana_admin_password`).
- **Subdomain & HTTPS:** Set `GF_SERVER_ROOT_URL=https://your-subdomain.jinishpotro.store` and `GF_COOKIE_SECURE=true` in `monitoring/.env` (or `false` if testing plain HTTP on `:3000`). Open only port `3000` (or `443` if behind Nginx/Cloudflare) in your AWS Security Group.
- **`metrics.php` restriction & Docker NAT note:**
  - `docker/apache.conf` uses `SetEnvIf Authorization` to pass Bearer tokens to PHP and `<Files "metrics.php">` to allow only `127.0.0.1`, `10.0.0.0/8`, `172.16.0.0/12`, `192.168.0.0/16`.
  - `mod_remoteip` trusts `X-Forwarded-For` only from those private proxy ranges. Because Docker `userland-proxy` or certain NAT setups can rewrite external client source IPs to a bridge gateway (`172.x.x.1`), verify from an external machine after deploying that `metrics.php` returns `403 Forbidden`:
    ```bash
    curl -i https://jinishpotro.store/metrics.php
    ```
  - **Internal Prometheus TLS note:** Prometheus scrapes `https://app/metrics.php` inside the Docker network where the hostname is `app`, while the certificate is issued for `jinishpotro.store` (or self-signed fallback). `insecure_skip_verify: true` is used only for this internal hop; Blackbox checks public TLS with `insecure_skip_verify: false`.

---

## 3. First-Time Setup (In Order)

1. **Create host data directories and set permissions:**
   ```bash
   sudo mkdir -p /opt/jinispotro/monitoring-data/{prometheus,alertmanager,grafana,textfile_collector}
   sudo chown -R 65534:65534 /opt/jinispotro/monitoring-data/prometheus /opt/jinispotro/monitoring-data/alertmanager
   sudo chown -R 472:472 /opt/jinispotro/monitoring-data/grafana
   sudo chmod 755 /opt/jinispotro/monitoring-data/textfile_collector
   ```

2. **Initialize secrets and SMTP configuration:**
   ```bash
   cd ~/e-commerce-system-production/monitoring
   ./bin/init-secrets.sh
   ```

3. **Create least-privilege MySQL monitoring users (`jp_exporter`, `jp_metrics`):**
   ```bash
   ./bin/create-db-users.sh
   ```

4. **Start the monitoring stack:**
   ```bash
   docker compose --env-file .env up -d
   ```

5. **Verify targets, SMTP, and test alert:**
   ```bash
   ./bin/verify.sh
   ./bin/test-smtp.sh
   ./bin/test-alert.sh
   ```

6. **Offline config validation commands:**
   ```bash
   docker compose -f monitoring/docker-compose.yml config -q
   docker run --rm -v "$(pwd)/monitoring/prometheus:/etc/prometheus:ro" --entrypoint promtool prom/prometheus:v2.55.1 check config /etc/prometheus/prometheus.yml
   docker run --rm -v "$(pwd)/monitoring/prometheus:/etc/prometheus:ro" --entrypoint promtool prom/prometheus:v2.55.1 check rules /etc/prometheus/rules/alerts.yml
   docker run --rm -v "$(pwd)/monitoring/alertmanager:/etc/alertmanager:ro" --entrypoint amtool prom/alertmanager:v0.27.0 check-config /etc/alertmanager/alertmanager.generated.yml
   ```

---

## 4. Host Backup & Cleanup Integration

Without modifying `/opt` directly, append the provided snippets to `/opt/jinispotro/backup_db.sh` and `/opt/jinispotro/cleanup.sh`:
- `monitoring/host/backup_db.sh.snippet` (`jp_backup_last_success_timestamp_seconds`, `jp_backup_last_size_bytes`, `jp_backup_last_duration_seconds`)
- `monitoring/host/cleanup.sh.snippet` (`jp_cleanup_last_success_timestamp_seconds`, `jp_cleanup_freed_bytes`)

Both write to a temp file and atomically `mv -f` into `/opt/jinispotro/monitoring-data/textfile_collector/*.prom`.

---

## 5. Daily Operations

- **Start:** `cd ~/e-commerce-system-production/monitoring && docker compose --env-file .env up -d`
- **Stop (preserving data):** `docker compose down`
- **Upgrade an image version:** Update the tag in `docker-compose.yml`, then run `docker compose pull && docker compose up -d`
- **Back up monitoring data:**
  ```bash
  sudo tar -czf /opt/jinispotro/monitoring-backup-$(date +%F).tar.gz -C /opt/jinispotro monitoring-data
  ```
- **Restore monitoring data:** Stop the stack (`docker compose down`), extract the archive into `/opt/jinispotro`, and start again (`up -d`).

---

## 7. Multi-Host & Split-Container Monitoring (Level 1 & Level 2)

When subdomain separation (`ADMIN_HOST` / `VENDOR_HOST`) and/or `docker-compose.split.yml` are active:

### Blackbox Probes for Every Host
Update `monitoring/prometheus/targets/blackbox_http.yml` to probe each subdomain independently (remember `https://jinishpotro.store/admin/login.php` redirects `302` to `ADMIN_HOST` once `ADMIN_REDIRECT_ENABLED=true`):
```yaml
- targets:
    - https://jinishpotro.store/
    - https://jinishpotro.store/shop
    - https://jinishpotro.store/healthz
    - https://admin.jinishpotro.store/admin/login.php
    - https://admin.jinishpotro.store/healthz
    # Optional when VENDOR_HOST is active:
    # - https://vendor.jinishpotro.store/healthz
  labels:
    site: jinishpotro
```

### Per-Container Labels (cAdvisor & Prometheus Scrape)
In `docker-compose.split.yml`, cAdvisor automatically exposes separate series per container name (`proxy`, `app-shop`, `app-admin`, `app-seller`, `scheduler`, `db`, `redis-cache`, `redis-state`) via the `name` / `container_label_com_docker_compose_service` labels.
For Prometheus `jinispotro_app` scraping `/metrics.php` in split mode, scrape `http://app-shop:80/metrics.php` (since `app-shop` owns `/metrics.php`, `APP_TLS=off`, and `app-admin` / `app-seller` deny `/metrics.php` with `404`), setting `scheme: http` on the internal Docker hop and adding `panel: shop` / `service: app-shop` labels in `monitoring/prometheus/targets/app.yml`.

---

*Original monitoring guide notes follow:*

- **Add a new server target:** Add `- targets: ['10.0.1.25:9100']` to `monitoring/prometheus/targets/node.yml` (or the appropriate `targets/*.yml` file) without editing `docker-compose.yml`.
- **Add a new `sql_exporter` custom metric** in `monitoring/sql_exporter/collectors/jinishpotro_business.collector.yml` (always use the `jp_` prefix):
  ```yaml
  - metric_name: jp_orders_shipped_today
    type: gauge
    help: "Orders marked shipped today (Asia/Dhaka)"
    values: [val]
    query: |
      SELECT COUNT(*) AS val
      FROM orders
      WHERE status = 'shipped'
        AND updated_at >= TIMESTAMP(DATE(CONVERT_TZ(UTC_TIMESTAMP(), '+00:00', '+06:00')));
  ```
  Then run `docker compose restart sql-exporter`.

---

## 7. Failure Drills & Troubleshooting

### Failure Drills
| Drill | Action | Expected Alert |
|---|---|---|
| Stop Redis Cache | `docker stop jp_redis_cache` (or `redis-cache`) | `RedisDown` (`role="cache"`), `AppRedisDown` |
| Stop App | `docker compose stop app` | `SiteDown` (after 2m; inhibits `High5xxRate` / `ScrapeTargetDown`) |
| Break Metrics Token | Put wrong value in `secrets/metrics_token` and reload | `ScrapeTargetDown` (`job="jinispotro_app"`) |

### Troubleshooting
| Symptom | Cause | Fix |
|---|---|---|
| No data in Grafana | Targets down or `app_net` not attached | Run `./bin/verify.sh` and confirm main app stack is up |
| `metrics.php` returns 401 | `secrets/metrics_token` mismatches main `.env` `METRICS_TOKEN` | Re-run `./bin/init-secrets.sh` or sync tokens |
| `sql_exporter` errors | Missing `jp_metrics` DB user or grants | Run `./bin/create-db-users.sh` and check `docker logs jp_sql_exporter` |
| No alert emails | Wrong SMTP host/port/password or port 25 used | Run `./bin/test-smtp.sh` and verify port 587 STARTTLS |

---

## 8. Commands Never to Run

1. **`docker compose down -v`** — removes volumes/data.
2. **Exposing `9090`, `9093`, `9100`, `9104`, `9399`, or `3000` publicly** in AWS Security Groups.
3. **Committing `monitoring/.env` or `monitoring/secrets/`** to Git.

---

## 9. Not Implemented / Schema Notes

- All requested business metrics are supported by `sql/schema.sql` and implemented in `jinishpotro_business.collector.yml`.
- Because `cron/collect_metrics.php` was removed from the main app, `jp_system_metrics_last_row_age_seconds` returns `-1` when `system_metrics` is empty; you may remove or silence `CollectMetricsCronStale` in `alerts.yml` if not using the legacy PHP collector.
