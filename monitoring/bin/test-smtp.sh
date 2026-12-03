#!/usr/bin/env bash
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
MON_DIR="$(dirname "$SCRIPT_DIR")"
set -a
# shellcheck disable=SC1091
source "${MON_DIR}/.env"
set +a

SMTP_PASS="$(cat "${MON_DIR}/secrets/smtp_password")"
HOST="${ALERTMANAGER_SMTP_SMARTHOST%:*}"
PORT="${ALERTMANAGER_SMTP_SMARTHOST##*:}"
RECIPIENT="${ALERTMANAGER_ALERT_TO%%,*}"

python3 - "$HOST" "$PORT" "$ALERTMANAGER_SMTP_AUTH_USERNAME" "$SMTP_PASS" "$ALERTMANAGER_SMTP_FROM" "$RECIPIENT" <<'PY'
import sys, smtplib
from email.message import EmailMessage

host, port, user, pw, sender, rcpt = sys.argv[1], int(sys.argv[2]), sys.argv[3], sys.argv[4], sys.argv[5], sys.argv[6]
msg = EmailMessage()
msg["Subject"] = "[TEST] jinishpotro: SMTP Connection Verification"
msg["From"] = sender
msg["To"] = rcpt
msg.set_content("This is an independent SMTP verification test from jinishpotro monitoring.")

if port == 465:
    with smtplib.SMTP_SSL(host, port, timeout=15) as s:
        s.login(user, pw)
        s.send_message(msg)
else:
    with smtplib.SMTP(host, port, timeout=15) as s:
        s.starttls()
        s.login(user, pw)
        s.send_message(msg)
print(f"PASS: Test email sent to {rcpt} via {host}:{port}")
PY
