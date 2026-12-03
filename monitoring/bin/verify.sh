#!/usr/bin/env bash
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
MON_DIR="$(dirname "$SCRIPT_DIR")"
cd "$MON_DIR"

echo "1) Checking container status..."
docker compose ps

echo "2) Checking Prometheus targets..."
docker exec jp_prometheus wget -qO- http://127.0.0.1:9090/api/v1/targets | python3 -c '
import sys, json
data = json.load(sys.stdin)["data"]["activeTargets"]
bad = [t for t in data if t["health"] != "up"]
print(f"Total active targets: {len(data)}, Down: {len(bad)}")
for t in bad:
    print("  DOWN:", t["labels"].get("job"), t["scrapeUrl"], t.get("lastError"))
sys.exit(1 if bad else 0)
'

echo "3) Checking app /metrics.php Bearer auth..."
TOKEN="$(cat "${MON_DIR}/secrets/metrics_token")"
docker exec jp_prometheus wget -qO- --no-check-certificate --header="Authorization: Bearer ${TOKEN}" https://app/metrics.php | head -n 5

echo "4) Checking sql_exporter jp_ metrics..."
docker exec jp_prometheus wget -qO- http://sql-exporter:9399/metrics | grep -E '^jp_' | head -n 10

echo "5) Verifying Asia/Dhaka day boundary in MySQL..."
docker exec jinispotro_db sh -c 'exec mysql -uroot -p"$MYSQL_ROOT_PASSWORD" php_admin_panel -e "SELECT UTC_TIMESTAMP() AS utc_now, CONVERT_TZ(UTC_TIMESTAMP(), '\''+00:00'\'', '\''+06:00'\'') AS dhaka_now, TIMESTAMP(DATE(CONVERT_TZ(UTC_TIMESTAMP(), '\''+00:00'\'', '\''+06:00'\''))) AS dhaka_today_start;"'

echo "6) Checking Grafana health & Prometheus datasource..."
GRAFANA_PW="$(cat "${MON_DIR}/secrets/grafana_admin_password")"
curl -fsS -u "admin:${GRAFANA_PW}" http://127.0.0.1:3000/api/datasources/uid/prometheus-main/health

echo "ALL CHECKS PASSED."
