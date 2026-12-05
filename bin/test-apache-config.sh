#!/usr/bin/env bash
# ==============================================================================
# Apache VirtualHost, Redirect & TLS Configuration Test Harness
#
# Usage:
#   ./bin/test-apache-config.sh               # Builds image and runs full suite
#   ./bin/test-apache-config.sh <container>   # Tests an already-running container
# ==============================================================================

set -euo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
IMAGE_TAG="${APACHE_TEST_IMAGE:-jinispotro-apache-test:local}"
TARGET_CONTAINER="${1:-}"
OWN_CONTAINER=""
SHOP_HOST="${SHOP_HOST:-jinishpotro.store}"
ADMIN_HOST_TEST="${ADMIN_HOST:-admin.jinishpotro.store}"
VENDOR_HOST_TEST="${VENDOR_HOST:-vendor.jinishpotro.store}"

PASS=0
FAIL=0

cleanup() {
    if [ -n "$OWN_CONTAINER" ]; then
        docker rm -f "$OWN_CONTAINER" >/dev/null 2>&1 || true
    fi
}
trap cleanup EXIT

check_code() {
    local desc="$1"
    local expected="$2"
    local actual="$3"
    if [ "$actual" = "$expected" ]; then
        echo "  [PASS] ${desc} (HTTP ${actual})"
        PASS=$((PASS + 1))
    else
        echo "  [FAIL] ${desc}: expected HTTP ${expected}, got HTTP ${actual}"
        FAIL=$((FAIL + 1))
    fi
}

check_contains() {
    local desc="$1"
    local needle="$2"
    local haystack="$3"
    if echo "$haystack" | grep -qF "$needle"; then
        echo "  [PASS] ${desc}"
        PASS=$((PASS + 1))
    else
        echo "  [FAIL] ${desc}: missing '${needle}' in '${haystack}'"
        FAIL=$((FAIL + 1))
    fi
}

if [ -z "$TARGET_CONTAINER" ]; then
    echo "=== 1. Building Docker image (${IMAGE_TAG}) ==="
    docker build -t "$IMAGE_TAG" "$ROOT_DIR"

    echo "=== 2. Testing legacy mode (ADMIN_HOST & VENDOR_HOST unset) ==="
    LEGACY_OUT="$(docker run --rm \
        -e SKIP_DB_WAIT=1 \
        -e APP_ROLE=web \
        -e ADMIN_HOST="" \
        -e VENDOR_HOST="" \
        -e FORCE_HTTPS=false \
        "$IMAGE_TAG" bash -c '
            # Run entrypoint setup without starting apache foreground
            sed -n "1,/exec \"\\\$@\"/p" /usr/local/bin/entrypoint.sh | sed "/exec \"\\\$@\"/d" > /tmp/ep.sh
            bash /tmp/ep.sh
            . /etc/apache2/envvars
            apache2ctl -t
            test ! -f /etc/apache2/sites-enabled/010-admin.conf
            test ! -f /etc/apache2/sites-enabled/020-vendor.conf
            echo "LEGACY_OK"
        ' 2>&1)"
    check_contains "Legacy mode apache2ctl -t passes with zero extra vhosts" "LEGACY_OK" "$LEGACY_OUT"

    echo "=== 3. Starting enforced panel container for live curl --resolve tests ==="
    OWN_CONTAINER="jp-apache-test-$$"
    docker run -d --name "$OWN_CONTAINER" \
        -e SKIP_DB_WAIT=1 \
        -e APP_ROLE=web \
        -e APP_ENV=testing \
        -e ADMIN_HOST="$ADMIN_HOST_TEST" \
        -e VENDOR_HOST="$VENDOR_HOST_TEST" \
        -e ADMIN_REDIRECT_ENABLED=true \
        -e FORCE_HTTPS=true \
        -e VENDOR_PORTAL_ENABLED=false \
        "$IMAGE_TAG" >/dev/null
    TARGET_CONTAINER="$OWN_CONTAINER"

    # Wait for Apache inside container
    for _ in $(seq 1 30); do
        if docker exec "$TARGET_CONTAINER" curl -fsS http://localhost/healthz >/dev/null 2>&1; then
            break
        fi
        sleep 1
    done
fi

echo "=== 4. Running apache2ctl -t inside container (${TARGET_CONTAINER}) ==="
docker exec "$TARGET_CONTAINER" bash -c '. /etc/apache2/envvars && apache2ctl -t'

echo "=== 5. Running curl --resolve checks against all hosts ==="

run_curl_code() {
    local url="$1"
    local host="$2"
    local port="$3"
    docker exec "$TARGET_CONTAINER" curl -sk -o /dev/null -w "%{http_code}" --resolve "${host}:${port}:127.0.0.1" "$url"
}

run_curl_headers() {
    local url="$1"
    local host="$2"
    local port="$3"
    docker exec "$TARGET_CONTAINER" curl -sk -D - -o /dev/null --resolve "${host}:${port}:127.0.0.1" "$url" | tr -d '\r'
}

# Healthcheck on localhost must stay 200 (never redirected by FORCE_HTTPS)
code="$(docker exec "$TARGET_CONTAINER" curl -s -o /dev/null -w "%{http_code}" http://localhost/healthz)"
check_code "http://localhost/healthz -> 200 (Docker healthcheck)" "200" "$code"

# FORCE_HTTPS on shop HTTP (80): plain HTTP -> 301 to HTTPS
code="$(run_curl_code "http://${SHOP_HOST}/healthz" "$SHOP_HOST" 80)"
check_code "http://${SHOP_HOST}/healthz -> 200 (healthz exempt from HTTPS redirect)" "200" "$code"

hdr_http_shop="$(run_curl_headers "http://${SHOP_HOST}/" "$SHOP_HOST" 80)"
code="$(echo "$hdr_http_shop" | awk 'NR==1{print $2}')"
check_code "http://${SHOP_HOST}/ -> 301 (FORCE_HTTPS)" "301" "$code"
check_contains "http://${SHOP_HOST}/ redirects to https://${SHOP_HOST}/" "Location: https://${SHOP_HOST}/" "$hdr_http_shop"

# Shop /admin/* redirect (302 preserving query string, no loop)
hdr_adm_http="$(run_curl_headers "http://${SHOP_HOST}/admin/orders.php?x=1" "$SHOP_HOST" 80)"
code="$(echo "$hdr_adm_http" | awk 'NR==1{print $2}')"
check_code "http://${SHOP_HOST}/admin/orders.php?x=1 -> 302" "302" "$code"
check_contains "Location preserves query string to ADMIN_HOST" "Location: https://${ADMIN_HOST_TEST}/admin/orders.php?x=1" "$hdr_adm_http"

hdr_adm_https="$(run_curl_headers "https://${SHOP_HOST}/admin/orders.php?x=1" "$SHOP_HOST" 443)"
code="$(echo "$hdr_adm_https" | awk 'NR==1{print $2}')"
check_code "https://${SHOP_HOST}/admin/orders.php?x=1 -> 302" "302" "$code"
check_contains "HTTPS shop /admin redirect targets ADMIN_HOST with ?x=1" "Location: https://${ADMIN_HOST_TEST}/admin/orders.php?x=1" "$hdr_adm_https"

# Admin host allowed & disallowed paths
code="$(run_curl_code "https://${ADMIN_HOST_TEST}/healthz" "$ADMIN_HOST_TEST" 443)"
check_code "https://${ADMIN_HOST_TEST}/healthz -> 200" "200" "$code"

code="$(run_curl_code "https://${ADMIN_HOST_TEST}/assets/css/style.css" "$ADMIN_HOST_TEST" 443)"
check_code "https://${ADMIN_HOST_TEST}/assets/css/style.css -> 200" "200" "$code"

# /uploads/ and /assets/uploads/ rewrites through uploads.php on admin host (returns SVG placeholder)
upl_body="$(docker exec "$TARGET_CONTAINER" curl -sk --resolve "${ADMIN_HOST_TEST}:443:127.0.0.1" "https://${ADMIN_HOST_TEST}/uploads/does_not_exist.jpg")"
check_contains "https://${ADMIN_HOST_TEST}/uploads/* routes via uploads.php" "<svg" "$upl_body"

assets_upl_body="$(docker exec "$TARGET_CONTAINER" curl -sk --resolve "${ADMIN_HOST_TEST}:443:127.0.0.1" "https://${ADMIN_HOST_TEST}/assets/uploads/does_not_exist.jpg")"
check_contains "https://${ADMIN_HOST_TEST}/assets/uploads/* routes via uploads.php" "<svg" "$assets_upl_body"

# Admin root / redirects 302 to /admin/
hdr_admin_root="$(run_curl_headers "https://${ADMIN_HOST_TEST}/" "$ADMIN_HOST_TEST" 443)"
code="$(echo "$hdr_admin_root" | awk 'NR==1{print $2}')"
check_code "https://${ADMIN_HOST_TEST}/ -> 302 redirect to /admin/" "302" "$code"
check_contains "Admin root redirects Location to /admin/" "/admin/" "$hdr_admin_root"

# Disallowed paths on admin host MUST return 404 with NO redirect
for denied_path in "/checkout" "/shop" "/account" "/metrics.php" "/admin/install.php" "/install.php"; do
    code="$(run_curl_code "https://${ADMIN_HOST_TEST}${denied_path}" "$ADMIN_HOST_TEST" 443)"
    check_code "https://${ADMIN_HOST_TEST}${denied_path} -> 404" "404" "$code"
done

# HTTP disallowed path on admin host MUST return 404 with no redirect
code="$(run_curl_code "http://${ADMIN_HOST_TEST}/checkout" "$ADMIN_HOST_TEST" 80)"
check_code "http://${ADMIN_HOST_TEST}/checkout -> 404 (no redirect)" "404" "$code"

# HTTP allowed path on admin host redirects 301 to HTTPS (FORCE_HTTPS)
hdr_admin_http="$(run_curl_headers "http://${ADMIN_HOST_TEST}/admin/login.php" "$ADMIN_HOST_TEST" 80)"
code="$(echo "$hdr_admin_http" | awk 'NR==1{print $2}')"
check_code "http://${ADMIN_HOST_TEST}/admin/login.php -> 301 (FORCE_HTTPS)" "301" "$code"
check_contains "Admin HTTP redirects to HTTPS admin host" "Location: https://${ADMIN_HOST_TEST}/admin/login.php" "$hdr_admin_http"

# Vendor host routes
code="$(run_curl_code "https://${VENDOR_HOST_TEST}/healthz" "$VENDOR_HOST_TEST" 443)"
check_code "https://${VENDOR_HOST_TEST}/healthz -> 200" "200" "$code"

code="$(run_curl_code "https://${VENDOR_HOST_TEST}/seller/" "$VENDOR_HOST_TEST" 443)"
check_code "https://${VENDOR_HOST_TEST}/seller/ -> 404 (VENDOR_PORTAL_ENABLED=false)" "404" "$code"

hdr_vendor_root="$(run_curl_headers "https://${VENDOR_HOST_TEST}/" "$VENDOR_HOST_TEST" 443)"
code="$(echo "$hdr_vendor_root" | awk 'NR==1{print $2}')"
check_code "https://${VENDOR_HOST_TEST}/ -> 302 redirect to /seller/" "302" "$code"
check_contains "Vendor root redirects Location to /seller/" "/seller/" "$hdr_vendor_root"

for vdenied in "/shop" "/admin/login.php" "/api/availability.php"; do
    code="$(run_curl_code "https://${VENDOR_HOST_TEST}${vdenied}" "$VENDOR_HOST_TEST" 443)"
    check_code "https://${VENDOR_HOST_TEST}${vdenied} -> 404" "404" "$code"
done

# Deterministic TLS selection check (multi-SAN cert vs per-host cert)
if [ -n "$OWN_CONTAINER" ]; then
    SSL_TEST="$(docker run --rm \
        -e SKIP_DB_WAIT=1 \
        -e APP_ROLE=web \
        -e ADMIN_HOST="$ADMIN_HOST_TEST" \
        -e VENDOR_HOST="$VENDOR_HOST_TEST" \
        "$IMAGE_TAG" bash -c '
            mkdir -p /etc/letsencrypt/live/zzz-other.example \
                     /etc/letsencrypt/live/admin.jinishpotro.store \
                     /etc/letsencrypt/live/jinishpotro.store
            openssl req -x509 -nodes -days 1 -newkey rsa:2048 \
                -keyout /etc/letsencrypt/live/zzz-other.example/privkey.pem \
                -out /etc/letsencrypt/live/zzz-other.example/fullchain.pem \
                -subj "/CN=other.example" -addext "subjectAltName=DNS:other.example" 2>/dev/null
            openssl req -x509 -nodes -days 1 -newkey rsa:2048 \
                -keyout /etc/letsencrypt/live/jinishpotro.store/privkey.pem \
                -out /etc/letsencrypt/live/jinishpotro.store/fullchain.pem \
                -subj "/CN=jinishpotro.store" -addext "subjectAltName=DNS:jinishpotro.store,DNS:www.jinishpotro.store" 2>/dev/null
            openssl req -x509 -nodes -days 1 -newkey rsa:2048 \
                -keyout /etc/letsencrypt/live/admin.jinishpotro.store/privkey.pem \
                -out /etc/letsencrypt/live/admin.jinishpotro.store/fullchain.pem \
                -subj "/CN=admin.jinishpotro.store" -addext "subjectAltName=DNS:admin.jinishpotro.store" 2>/dev/null
            sed -n "1,/exec \"\\\$@\"/p" /usr/local/bin/entrypoint.sh | sed "/exec \"\\\$@\"/d" > /tmp/ep.sh
            bash /tmp/ep.sh 2>&1
        ')"
    check_contains "Shop selects jinishpotro.store cert deterministically" "[SSL] Shop (jinishpotro.store) using cert: /etc/letsencrypt/live/jinishpotro.store/fullchain.pem" "$SSL_TEST"
    check_contains "Admin selects admin.jinishpotro.store cert deterministically" "[SSL] Admin (${ADMIN_HOST_TEST}) using cert: /etc/letsencrypt/live/admin.jinishpotro.store/fullchain.pem" "$SSL_TEST"
    check_contains "Vendor logs warning when no matching Let'\''s Encrypt cert exists" "WARNING: No Let's Encrypt certificate covers '${VENDOR_HOST_TEST}'" "$SSL_TEST"
fi

echo "=========================================================="
echo "Results: ${PASS} passed, ${FAIL} failed"
echo "=========================================================="
[ "$FAIL" -eq 0 ]
