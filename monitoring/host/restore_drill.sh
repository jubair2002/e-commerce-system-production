#!/usr/bin/env bash
# Non-destructive restore drill: restores the latest .sql.gz backup into a throwaway DB,
# verifies table count, and drops the throwaway DB.
set -euo pipefail

BACKUP_DIR="${BACKUP_DIR:-/opt/jinispotro/backups}"
DB_CONTAINER="${DB_CONTAINER:-jinispotro_db}"
DB_USER="${DB_USER:-root}"
DB_PASS="${DB_PASS:-}"
DRILL_DB="jp_restore_drill_$(date +%s)"

LATEST="$(ls -1t "${BACKUP_DIR}"/*.sql.gz 2>/dev/null | head -n1 || true)"
if [ -z "$LATEST" ]; then
    echo "No .sql.gz backups found in ${BACKUP_DIR}" >&2
    exit 1
fi

echo "Testing restore from: ${LATEST} -> ${DRILL_DB}"
MYSQL_ENV=()
if [ -n "$DB_PASS" ]; then
    MYSQL_ENV=(-e "MYSQL_PWD=${DB_PASS}")
fi

docker exec "${MYSQL_ENV[@]}" "$DB_CONTAINER" mysql -u "$DB_USER" -e "CREATE DATABASE \`${DRILL_DB}\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
trap 'docker exec "${MYSQL_ENV[@]}" "$DB_CONTAINER" mysql -u "$DB_USER" -e "DROP DATABASE IF EXISTS \`${DRILL_DB}\`;" >/dev/null 2>&1 || true' EXIT

gzip -dc "$LATEST" | docker exec -i "${MYSQL_ENV[@]}" "$DB_CONTAINER" mysql -u "$DB_USER" "$DRILL_DB"
TABLES="$(docker exec "${MYSQL_ENV[@]}" "$DB_CONTAINER" mysql -N -s -u "$DB_USER" -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='${DRILL_DB}';")"

if [ "${TABLES:-0}" -lt 10 ]; then
    echo "Restore drill FAILED: expected >= 10 tables, got ${TABLES}" >&2
    exit 1
fi

echo "Restore drill PASSED (${TABLES} tables verified in ${DRILL_DB})."
