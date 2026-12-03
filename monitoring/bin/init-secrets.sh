#!/usr/bin/env bash
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
MON_DIR="$(dirname "$SCRIPT_DIR")"
APP_ENV_FILE="$(dirname "$MON_DIR")/.env"
SECRETS_DIR="${MON_DIR}/secrets"
ENV_FILE="${MON_DIR}/.env"

mkdir -p "$SECRETS_DIR"
chmod 700 "$SECRETS_DIR"

if [ ! -f "$ENV_FILE" ]; then
  cp "${MON_DIR}/.env.example" "$ENV_FILE"
fi
chmod 600 "$ENV_FILE"

gen_pw() {
  openssl rand -base64 24 | tr -dc 'A-Za-z0-9' | head -c 24
}

read_env_val() {
  local key="$1" file="$2"
  if [ -f "$file" ]; then
    grep -E "^${key}=" "$file" | tail -n1 | cut -d'=' -f2- | sed -e 's/^["'\'']//' -e 's/["'\'']$//' || true
  fi
}

# 1. Random passwords (never printed)
[ -f "${SECRETS_DIR}/grafana_admin_password" ] || gen_pw > "${SECRETS_DIR}/grafana_admin_password"
[ -f "${SECRETS_DIR}/jp_exporter_db_password" ] || gen_pw > "${SECRETS_DIR}/jp_exporter_db_password"
[ -f "${SECRETS_DIR}/jp_metrics_db_password" ]  || gen_pw > "${SECRETS_DIR}/jp_metrics_db_password"

# 2. Copy METRICS_TOKEN and Redis passwords from main .env
METRICS_TOKEN="$(read_env_val METRICS_TOKEN "$APP_ENV_FILE")"
if [ -z "$METRICS_TOKEN" ]; then
  echo "WARNING: METRICS_TOKEN not found in ${APP_ENV_FILE}; generating one into secrets/metrics_token (add it to main .env too)."
  METRICS_TOKEN="$(gen_pw)"
fi
printf '%s' "$METRICS_TOKEN" > "${SECRETS_DIR}/metrics_token"

REDIS_CACHE_PW="$(read_env_val REDIS_CACHE_PASSWORD "$APP_ENV_FILE")"
REDIS_STATE_PW="$(read_env_val REDIS_STATE_PASSWORD "$APP_ENV_FILE")"
printf '%s' "$REDIS_CACHE_PW" > "${SECRETS_DIR}/redis_cache_password"
printf '%s' "$REDIS_STATE_PW" > "${SECRETS_DIR}/redis_state_password"

# 3. Build mysqld_exporter .my.cnf and sql_exporter.env
JP_EXP_PW="$(cat "${SECRETS_DIR}/jp_exporter_db_password")"
JP_MET_PW="$(cat "${SECRETS_DIR}/jp_metrics_db_password")"

cat > "${SECRETS_DIR}/mysqld_exporter.cnf" <<EOF
[client]
user=jp_exporter
password=${JP_EXP_PW}
host=jinispotro_db
port=3306
EOF

cat > "${SECRETS_DIR}/sql_exporter.env" <<EOF
SQL_EXPORTER_DSN=mysql://jp_metrics:${JP_MET_PW}@tcp(jinispotro_db:3306)/php_admin_panel?parseTime=true
EOF

# 4. Interactive SMTP configuration
echo "=== Alertmanager SMTP Configuration (STARTTLS 587 / SSL 465; never port 25) ==="
read -rp "SMTP Host (e.g. smtp.gmail.com): " SMTP_HOST
SMTP_HOST="${SMTP_HOST:-smtp.gmail.com}"
read -rp "SMTP Port [587]: " SMTP_PORT
SMTP_PORT="${SMTP_PORT:-587}"
read -rp "SMTP Username: " SMTP_USER
read -rsp "SMTP Password (hidden): " SMTP_PASS
echo ""
read -rp "From Email [${SMTP_USER}]: " SMTP_FROM
SMTP_FROM="${SMTP_FROM:-$SMTP_USER}"
read -rp "Alert Recipient(s) (comma-separated): " ALERT_TO

printf '%s' "$SMTP_PASS" > "${SECRETS_DIR}/smtp_password"

REQ_TLS="true"
if [ "$SMTP_PORT" = "465" ]; then
  REQ_TLS="false"
fi

# Update monitoring/.env safely
sed -i \
  -e "s|^ALERTMANAGER_SMTP_SMARTHOST=.*|ALERTMANAGER_SMTP_SMARTHOST=${SMTP_HOST}:${SMTP_PORT}|" \
  -e "s|^ALERTMANAGER_SMTP_REQUIRE_TLS=.*|ALERTMANAGER_SMTP_REQUIRE_TLS=${REQ_TLS}|" \
  -e "s|^ALERTMANAGER_SMTP_FROM=.*|ALERTMANAGER_SMTP_FROM=${SMTP_FROM}|" \
  -e "s|^ALERTMANAGER_SMTP_AUTH_USERNAME=.*|ALERTMANAGER_SMTP_AUTH_USERNAME=${SMTP_USER}|" \
  -e "s|^ALERTMANAGER_ALERT_TO=.*|ALERTMANAGER_ALERT_TO=${ALERT_TO}|" \
  "$ENV_FILE"

# Render Alertmanager config (kept out of git via .gitignore? Wait: alertmanager.generated.yml has no password)
sed \
  -e "s|__SMTP_SMARTHOST__|${SMTP_HOST}:${SMTP_PORT}|g" \
  -e "s|__SMTP_FROM__|${SMTP_FROM}|g" \
  -e "s|__SMTP_USERNAME__|${SMTP_USER}|g" \
  -e "s|__SMTP_REQUIRE_TLS__|${REQ_TLS}|g" \
  -e "s|__ALERT_TO__|${ALERT_TO}|g" \
  "${MON_DIR}/alertmanager/alertmanager.yml.tmpl" > "${MON_DIR}/alertmanager/alertmanager.generated.yml"

chmod 600 "${SECRETS_DIR}/"*
chmod 600 "${MON_DIR}/alertmanager/alertmanager.generated.yml"

echo "Secrets initialized under ${SECRETS_DIR} (chmod 600)."
echo "Next: run ./bin/create-db-users.sh to create MySQL monitoring users."
