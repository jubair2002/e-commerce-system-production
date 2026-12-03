#!/usr/bin/env bash
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
MON_DIR="$(dirname "$SCRIPT_DIR")"
SECRETS_DIR="${MON_DIR}/secrets"

if [ ! -f "${SECRETS_DIR}/jp_exporter_db_password" ] || [ ! -f "${SECRETS_DIR}/jp_metrics_db_password" ]; then
  echo "ERROR: Run ./bin/init-secrets.sh first." >&2
  exit 1
fi

JP_EXP_PW="$(cat "${SECRETS_DIR}/jp_exporter_db_password")"
JP_MET_PW="$(cat "${SECRETS_DIR}/jp_metrics_db_password")"

# Executes inside jinispotro_db using its own MYSQL_ROOT_PASSWORD env var (nothing in host shell history)
docker exec -i jinispotro_db sh -c 'exec mysql -uroot -p"$MYSQL_ROOT_PASSWORD" php_admin_panel' <<SQL
CREATE USER IF NOT EXISTS 'jp_exporter'@'%' IDENTIFIED BY '${JP_EXP_PW}' WITH MAX_USER_CONNECTIONS 5;
ALTER USER 'jp_exporter'@'%' IDENTIFIED BY '${JP_EXP_PW}' WITH MAX_USER_CONNECTIONS 5;
GRANT PROCESS, REPLICATION CLIENT, SELECT ON *.* TO 'jp_exporter'@'%';

CREATE USER IF NOT EXISTS 'jp_metrics'@'%' IDENTIFIED BY '${JP_MET_PW}' WITH MAX_USER_CONNECTIONS 5;
ALTER USER 'jp_metrics'@'%' IDENTIFIED BY '${JP_MET_PW}' WITH MAX_USER_CONNECTIONS 5;
GRANT SELECT ON php_admin_panel.orders TO 'jp_metrics'@'%';
GRANT SELECT ON php_admin_panel.products TO 'jp_metrics'@'%';
GRANT SELECT ON php_admin_panel.product_variants TO 'jp_metrics'@'%';
GRANT SELECT ON php_admin_panel.customers TO 'jp_metrics'@'%';
GRANT SELECT ON php_admin_panel.product_reviews TO 'jp_metrics'@'%';
GRANT SELECT ON php_admin_panel.contact_messages TO 'jp_metrics'@'%';
GRANT SELECT ON php_admin_panel.email_queue TO 'jp_metrics'@'%';
GRANT SELECT ON php_admin_panel.traffic_minute TO 'jp_metrics'@'%';
GRANT SELECT ON php_admin_panel.slow_requests TO 'jp_metrics'@'%';
GRANT SELECT ON php_admin_panel.system_metrics TO 'jp_metrics'@'%';

FLUSH PRIVILEGES;
SQL

echo "MySQL monitoring users (jp_exporter, jp_metrics) created/updated with least privilege."
