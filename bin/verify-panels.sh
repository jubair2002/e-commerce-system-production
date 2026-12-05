#!/usr/bin/env bash
# ==============================================================================
# Server-Side Level 1 Panel Separation Verification Script
#
# Runs against a live server on 127.0.0.1 using curl --resolve.
# Never prints Set-Cookie secret/session values (only cookie name & attributes).
#
# Usage:
#   ./bin/verify-panels.sh <SHOP_HOST> <ADMIN_HOST> [VENDOR_HOST]
# Example:
#   ./bin/verify-panels.sh jinishpotro.store admin.jinishpotro.store vendor.jinishpotro.store
# ==============================================================================

set -euo pipefail

if [ "$#" -lt 2 ]; then
    echo "Usage: $0 <SHOP_HOST> <ADMIN_HOST> [VENDOR_HOST]" >&2
    exit 2
fi

SHOP_HOST="$1"
ADMIN_HOST="$2"
VENDOR_HOST="${3:-}"
HTTPS_PORT="${VERIFY_HTTPS_PORT:-443}"
HTTP_PORT="${VERIFY_HTTP_PORT:-80}"
EXPECTED_SHOP_COOKIE="${EXPECTED_SHOP_COOKIE:-PHPSESSID}"
EXPECTED_ADMIN_COOKIE="${EXPECTED_ADMIN_COOKIE:-jp_admin}"

PASS=0
FAIL=0

pass() {
    echo "  [PASS] $1"
    PASS=$((PASS + 1))
}

fail() {
    echo "  [FAIL] $1"
    FAIL=$((FAIL + 1))
}

fetch_headers() {
    local host="$1"
    local port="$2"
    local url="$3"
    curl -sk -D - -o /dev/null --resolve "${host}:${port}:127.0.0.1" "$url" | tr -d '\r'
}

http_code() {
    local host="$1"
    local port="$2"
    local url="$3"
    curl -sk -o /dev/null -w "%{http_code}" --resolve "${host}:${port}:127.0.0.1" "$url"
}

check_status() {
    local desc="$1"
    local expected="$2"
    local actual="$3"
    if [ "$actual" = "$expected" ]; then
        pass "${desc} (HTTP ${actual})"
    else
        fail "${desc}: expected HTTP ${expected}, got HTTP ${actual}"
    fi
}

# Inspect Set-Cookie for expected name and attributes WITHOUT printing the cookie value
check_cookie_attrs() {
    local desc="$1"
    local expected_name="$2"
    local headers="$3"

    local line
    line="$(echo "$headers" | grep -i "^Set-Cookie: *${expected_name}=" | head -n 1 || true)"
    if [ -z "$line" ]; then
        fail "${desc}: missing Set-Cookie '${expected_name}=<redacted>'"
        return
    fi

    # Redact cookie value before any output
    local attrs
    attrs="$(echo "$line" | sed -E 's/^Set-Cookie: *([^=]+)=[^;]*/\1=<redacted>/I')"

    local ok=1
    echo "$line" | grep -iq "HttpOnly" || ok=0
    echo "$line" | grep -iq "Secure" || ok=0
    echo "$line" | grep -iq "SameSite=Lax" || ok=0
    if echo "$line" | grep -iq "Domain="; then
        ok=0
    fi

    if [ "$ok" -eq 1 ]; then
        pass "${desc} (${attrs})"
    else
        fail "${desc}: missing HttpOnly/Secure/SameSite=Lax or unexpected Domain in '${attrs}'"
    fi
}

echo "=========================================================="
echo "Verifying Level 1 Panel Separation"
echo "  Shop  : ${SHOP_HOST}"
echo "  Admin : ${ADMIN_HOST}"
[ -n "$VENDOR_HOST" ] && echo "  Vendor: ${VENDOR_HOST}"
echo "=========================================================="

# 1. Admin host checks
hdr_admin_root="$(fetch_headers "$ADMIN_HOST" "$HTTPS_PORT" "https://${ADMIN_HOST}/")"
code_admin_root="$(echo "$hdr_admin_root" | awk 'NR==1{print $2}')"
check_status "Admin host / redirect to /admin/" "302" "$code_admin_root"

hdr_admin_login="$(fetch_headers "$ADMIN_HOST" "$HTTPS_PORT" "https://${ADMIN_HOST}/admin/login.php")"
code_admin_login="$(echo "$hdr_admin_login" | awk 'NR==1{print $2}')"
check_status "Admin host /admin/login.php" "200" "$code_admin_login"
check_cookie_attrs "Admin session cookie" "$EXPECTED_ADMIN_COOKIE" "$hdr_admin_login"

for blocked in "/checkout" "/shop" "/account" "/admin/install.php" "/metrics.php"; do
    c="$(http_code "$ADMIN_HOST" "$HTTPS_PORT" "https://${ADMIN_HOST}${blocked}")"
    check_status "Admin host ${blocked}" "404" "$c"
done

c_avail="$(http_code "$ADMIN_HOST" "$HTTPS_PORT" "https://${ADMIN_HOST}/api/availability.php?ids=1")"
check_status "Admin host /api/availability.php" "200" "$c_avail"

c_admin_hz="$(http_code "$ADMIN_HOST" "$HTTPS_PORT" "https://${ADMIN_HOST}/healthz")"
check_status "Admin host /healthz" "200" "$c_admin_hz"

# 2. Shop host checks
hdr_shop_track="$(fetch_headers "$SHOP_HOST" "$HTTPS_PORT" "https://${SHOP_HOST}/track")"
code_shop_track="$(echo "$hdr_shop_track" | awk 'NR==1{print $2}')"
if [ "$code_shop_track" = "200" ]; then
    pass "Shop host /track (HTTP 200)"
else
    # Fallback if pretty URLs are disabled
    hdr_shop_track="$(fetch_headers "$SHOP_HOST" "$HTTPS_PORT" "https://${SHOP_HOST}/storefront/track/index.php")"
    code_shop_track="$(echo "$hdr_shop_track" | awk 'NR==1{print $2}')"
    check_status "Shop host /storefront/track/index.php" "200" "$code_shop_track"
fi
check_cookie_attrs "Shop session cookie" "$EXPECTED_SHOP_COOKIE" "$hdr_shop_track"

c_shop_hz="$(http_code "$SHOP_HOST" "$HTTPS_PORT" "https://${SHOP_HOST}/healthz")"
check_status "Shop host /healthz" "200" "$c_shop_hz"

# Shop /admin/orders.php?x=1 -> 302 to https://ADMIN_HOST/admin/orders.php?x=1
hdr_redir="$(fetch_headers "$SHOP_HOST" "$HTTPS_PORT" "https://${SHOP_HOST}/admin/orders.php?x=1")"
code_redir="$(echo "$hdr_redir" | awk 'NR==1{print $2}')"
check_status "Shop host /admin/orders.php?x=1 redirect" "302" "$code_redir"
loc_redir="$(echo "$hdr_redir" | awk 'tolower($1)=="location:"{print $2}')"
expected_loc="https://${ADMIN_HOST}/admin/orders.php?x=1"
if [ "$loc_redir" = "$expected_loc" ]; then
    pass "Shop /admin redirect Location matches '${expected_loc}'"
else
    fail "Shop /admin redirect Location expected '${expected_loc}', got '${loc_redir}'"
fi

# 3. Optional vendor host checks
if [ -n "$VENDOR_HOST" ]; then
    c_ven_hz="$(http_code "$VENDOR_HOST" "$HTTPS_PORT" "https://${VENDOR_HOST}/healthz")"
    check_status "Vendor host /healthz" "200" "$c_ven_hz"

    c_ven_seller="$(http_code "$VENDOR_HOST" "$HTTPS_PORT" "https://${VENDOR_HOST}/seller/")"
    if [ "$c_ven_seller" = "404" ] || [ "$c_ven_seller" = "200" ]; then
        pass "Vendor host /seller/ reachable/guarded cleanly (HTTP ${c_ven_seller})"
    else
        fail "Vendor host /seller/ unexpected HTTP ${c_ven_seller}"
    fi

    for vblocked in "/shop" "/checkout" "/admin/login.php" "/metrics.php"; do
        cv="$(http_code "$VENDOR_HOST" "$HTTPS_PORT" "https://${VENDOR_HOST}${vblocked}")"
        check_status "Vendor host ${vblocked}" "404" "$cv"
    done
fi

echo "=========================================================="
echo "Results: ${PASS} passed, ${FAIL} failed"
echo "=========================================================="
[ "$FAIL" -eq 0 ]
