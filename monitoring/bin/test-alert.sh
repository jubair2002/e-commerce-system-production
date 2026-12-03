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
    "summary": "[TEST] মনিটরিং ইমেইল অ্যালার্ট পরীক্ষা",
    "description": "এটি একটি পরীক্ষামূলক অ্যালার্ট (TEST)। Alertmanager থেকে আপনার ইমেইলে অ্যালার্ট পৌঁছাচ্ছে কিনা তা যাচাই করা হচ্ছে।",
    "runbook": "এটি কেবল একটি পরীক্ষা — কোনো পদক্ষেপের প্রয়োজন নেই।"
  },
  "startsAt": "${NOW_UTC}",
  "endsAt": "${END_UTC}"
}]
JSON
)

docker exec -i jp_alertmanager wget -qO- --header="Content-Type: application/json" --post-data="$PAYLOAD" http://127.0.0.1:9093/api/v2/alerts >/dev/null
echo "TEST alert injected into Alertmanager. Check your inbox (group_wait=2m for warning)."
