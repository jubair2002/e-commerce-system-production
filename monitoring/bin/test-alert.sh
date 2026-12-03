#!/usr/bin/env bash
set -euo pipefail

NOW_UTC="$(date -u +%Y-%m-%dT%H:%M:%SZ)"
END_UTC="$(date -u -d '+5 minutes' +%Y-%m-%dT%H:%M:%SZ)"

PAYLOAD=$(cat <<JSON
[{
  "labels": {
    "alertname": "TestAlert",
    "severity": "warning",
    "env": "prod",
    "instance": "jinishpotro.store"
  },
  "annotations": {
    "summary": "[TEST] Monitoring Email Alert Verification",
    "description": "This is a TEST alert to verify Alertmanager email delivery.",
    "runbook": "No action required — this is only a test."
  },
  "startsAt": "${NOW_UTC}",
  "endsAt": "${END_UTC}"
}]
JSON
)

docker exec -i jp_alertmanager wget -qO- --header="Content-Type: application/json" --post-data="$PAYLOAD" http://127.0.0.1:9093/api/v2/alerts >/dev/null
echo "TEST alert injected into Alertmanager. Check your inbox (group_wait=2m for warning)."
