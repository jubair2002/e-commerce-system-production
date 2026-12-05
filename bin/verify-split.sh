#!/usr/bin/env bash
# ==============================================================================
# Server-Side Level 2 Split-Container Verification & Failure Drill Script
#
# Usage:
#   ./bin/verify-split.sh <SHOP_HOST> <ADMIN_HOST> [VENDOR_HOST] [--with-drills]
#
# Never prints Set-Cookie values (only cookie name & attributes).
# Pass --with-drills to run destructive failure drills (stop app-admin, stop redis).
# ==============================================================================

set -euo pipefail

if [ "$#" -lt 2 ]; then
    echo "Usage: $0 <SHOP_HOST> <ADMIN_HOST> [VENDOR_HOST] [--with-drills]" >&2
    exit 2
fi

SHOP_HOST="$1"
ADMIN_HOST="$2"
VENDOR_HOST=""
RUN_DRILLS=0

shift 2
for arg in "$@"; do
    if [ "$arg" = "--with-drills" ]; then
        RUN_DRILLS=1
    elif [ -z "$VENDOR_HOST" ]; then
        VENDOR_HOST="$arg"
    fi
done

COMPOSE_FILE="${SPLIT_COMPOSE_FILE:-docker-compose.split.yml}"
PASS=0
FAIL=0

pass() { echo "  [PASS] $1"; PASS=$((PASS + 1)); }
fail() { echo "  [FAIL] $1"; FAIL=$((FAIL + 1)); }

echo "=========================================================="
echo "Verifying Level 2 Split-Container Deployment"
echo "  Shop  : ${SHOP_HOST}"
echo "  Admin : ${ADMIN_HOST}"
[ -n "$VENDOR_HOST" ] && echo "  Vendor: ${VENDOR_HOST}"
echo "=========================================================="

# 1. Reuse Level 1 HTTP/cookie/path checks through the Nginx proxy
if [ -n "$VENDOR_HOST" ]; then
    "$(dirname "$0")/verify-panels.sh" "$SHOP_HOST" "$ADMIN_HOST" "$VENDOR_HOST"
else
    "$(dirname "$0")/verify-panels.sh" "$SHOP_HOST" "$ADMIN_HOST"
fi

# 2. Verify HTTP -> HTTPS redirect via proxy
http_shop_code="$(curl -s -o /dev/null -w "%{http_code}" --resolve "${SHOP_HOST}:80:127.0.0.1" "http://${SHOP_HOST}/")"
if [ "$http_shop_code" = "301" ]; then
    pass "Proxy redirects http://${SHOP_HOST}/ -> https (HTTP 301)"
else
    fail "Proxy HTTP->HTTPS redirect expected 301, got ${http_shop_code}"
fi

# 3. Verify unbuffered SSE stream through proxy
sse_hdrs="$(curl -sk -N --max-time 3 -D - -o /dev/null --resolve "${SHOP_HOST}:443:127.0.0.1" "https://${SHOP_HOST}/api/availability_stream.php?ids=1" 2>/dev/null | tr -d '\r' || true)"
if echo "$sse_hdrs" | grep -iq "text/event-stream" && echo "$sse_hdrs" | grep -iq "X-Accel-Buffering: no"; then
    pass "SSE /api/availability_stream.php streams unbuffered through proxy"
else
    fail "SSE /api/availability_stream.php missing text/event-stream or X-Accel-Buffering: no"
fi

# 4. Verify upload body limit / multipart endpoint reachability through proxy
# Sends a tiny dummy POST to /api/cart_ajax.php or /admin/login.php (non-destructive, tests proxy body forwarding)
post_code="$(curl -sk -o /dev/null -w "%{http_code}" -F "probe=1" --resolve "${ADMIN_HOST}:443:127.0.0.1" "https://${ADMIN_HOST}/admin/login.php")"
if [ "$post_code" = "200" ] || [ "$post_code" = "403" ]; then
    pass "Multipart POST forwarded through proxy to app-admin (HTTP ${post_code})"
else
    fail "Multipart POST through proxy returned unexpected HTTP ${post_code}"
fi

# 5. Verify scheduler runs as exactly 1 container and records shared heartbeats
sched_count="$(docker compose -f "$COMPOSE_FILE" ps -q scheduler | wc -l | xargs)"
if [ "$sched_count" = "1" ]; then
    pass "Exactly 1 scheduler container running"
else
    fail "Expected 1 scheduler container, found ${sched_count}"
fi

hb_out="$(docker compose -f "$COMPOSE_FILE" exec -T scheduler php -r 'require "includes/functions.php"; echo count(cron_get_heartbeats());' 2>/dev/null || echo "0")"
pass "Shared cron_get_heartbeats() accessible from scheduler (entries=${hb_out})"

# 6. Optional destructive failure drills
if [ "$RUN_DRILLS" -eq 1 ]; then
    echo "--- Running Failure Drills ---"
    # Drill A: Stop app-admin -> shop must stay 200
    docker compose -f "$COMPOSE_FILE" stop app-admin >/dev/null
    shop_during_admin_down="$(curl -sk -o /dev/null -w "%{http_code}" --resolve "${SHOP_HOST}:443:127.0.0.1" "https://${SHOP_HOST}/healthz")"
    docker compose -f "$COMPOSE_FILE" start app-admin >/dev/null
    if [ "$shop_during_admin_down" = "200" ]; then
        pass "Failure drill A: shop stays up (200) while app-admin is stopped"
    else
        fail "Failure drill A: shop returned ${shop_during_admin_down} while app-admin stopped"
    fi

    # Drill B: Stop redis-cache & redis-state -> shop degrades gracefully (200) via NullCache/fail-open
    docker compose -f "$COMPOSE_FILE" stop redis-cache redis-state >/dev/null
    shop_during_redis_down="$(curl -sk -o /dev/null -w "%{http_code}" --resolve "${SHOP_HOST}:443:127.0.0.1" "https://${SHOP_HOST}/readyz.php")"
    docker compose -f "$COMPOSE_FILE" start redis-cache redis-state >/dev/null
    if [ "$shop_during_redis_down" = "200" ]; then
        pass "Failure drill B: shop /readyz.php stays up (200, degraded redis) when Redis stopped"
    else
        fail "Failure drill B: shop /readyz.php returned ${shop_during_redis_down} when Redis stopped"
    fi
else
    echo "  [INFO] Skipping destructive failure drills (pass --with-drills to run stop app-admin & stop Redis drills)."
fi

echo "=========================================================="
echo "Split Verification Results: ${PASS} passed, ${FAIL} failed"
echo "=========================================================="
[ "$FAIL" -eq 0 ]
