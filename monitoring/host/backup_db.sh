#!/usr/bin/env bash
# Version-controlled MySQL backup script for Jinispotro production host.
# Usage:
#   DB_CONTAINER=jinispotro_db DB_NAME=... DB_USER=... DB_PASS=... BACKUP_S3_BUCKET=s3://... ./backup_db.sh
set -euo pipefail

BACKUP_DIR="${BACKUP_DIR:-/opt/jinispotro/backups}"
TEXTFILE_DIR="${HOST_TEXTFILE_DIR:-/opt/jinispotro/monitoring-data/textfile_collector}"
DB_CONTAINER="${DB_CONTAINER:-jinispotro_db}"
DB_NAME="${DB_NAME:-php_admin_panel}"
DB_USER="${DB_USER:-root}"
DB_PASS="${DB_PASS:-}"
RETENTION_DAYS="${RETENTION_DAYS:-14}"
BACKUP_S3_BUCKET="${BACKUP_S3_BUCKET:-}"

mkdir -p "$BACKUP_DIR" "$TEXTFILE_DIR"
STAMP="$(date +%F_%H%M%S)"
OUT_FILE="${BACKUP_DIR}/${DB_NAME}_${STAMP}.sql.gz"
START_TS="$(date +%s)"

if [ -n "$DB_PASS" ]; then
    docker exec -e MYSQL_PWD="$DB_PASS" "$DB_CONTAINER" \
        mysqldump -u "$DB_USER" --single-transaction --routines --triggers --quick "$DB_NAME" \
        | gzip -9 > "$OUT_FILE"
else
    docker exec "$DB_CONTAINER" \
        mysqldump -u "$DB_USER" --single-transaction --routines --triggers --quick "$DB_NAME" \
        | gzip -9 > "$OUT_FILE"
fi

# Verify gzip integrity
gzip -t "$OUT_FILE"
BACKUP_SIZE_BYTES="$(stat -c%s "$OUT_FILE")"

# Ship off-server to S3 if configured
if [ -n "$BACKUP_S3_BUCKET" ] && command -v aws >/dev/null 2>&1; then
    aws s3 cp "$OUT_FILE" "${BACKUP_S3_BUCKET%/}/${DB_NAME}_${STAMP}.sql.gz" --sse AES256
fi

# Prune local backups older than RETENTION_DAYS
find "$BACKUP_DIR" -type f -name "${DB_NAME}_*.sql.gz" -mtime "+${RETENTION_DAYS}" -delete

END_TS="$(date +%s)"
BACKUP_DURATION_SECONDS="$((END_TS - START_TS))"

TMP_PROM="${TEXTFILE_DIR}/jp_backup.prom.$$"
cat > "$TMP_PROM" <<EOF
# HELP jp_backup_last_success_timestamp_seconds Unix timestamp of last successful DB backup
# TYPE jp_backup_last_success_timestamp_seconds gauge
jp_backup_last_success_timestamp_seconds ${END_TS}
# HELP jp_backup_last_size_bytes Size in bytes of last successful DB backup
# TYPE jp_backup_last_size_bytes gauge
jp_backup_last_size_bytes ${BACKUP_SIZE_BYTES}
# HELP jp_backup_last_duration_seconds Duration in seconds of last DB backup
# TYPE jp_backup_last_duration_seconds gauge
jp_backup_last_duration_seconds ${BACKUP_DURATION_SECONDS}
EOF
chmod 644 "$TMP_PROM"
mv -f "$TMP_PROM" "${TEXTFILE_DIR}/jp_backup.prom"

echo "Backup complete: ${OUT_FILE} (${BACKUP_SIZE_BYTES} bytes, ${BACKUP_DURATION_SECONDS}s)"
