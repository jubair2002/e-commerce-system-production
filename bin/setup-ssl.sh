#!/usr/bin/env bash
# ==============================================================================
# SSL Certificate Setup & Renewal Guide for jinishpotro.store
#
# Supports optional SSL_EXTRA_DOMAINS (comma-separated list, e.g.:
#   SSL_EXTRA_DOMAINS=admin.jinishpotro.store,vendor.jinishpotro.store)
# ==============================================================================

set -e

DOMAIN="${SSL_DOMAIN:-jinishpotro.store}"
EMAIL="${1:-admin@jinishpotro.store}"
EXTRA_RAW="${SSL_EXTRA_DOMAINS:-}"

DOMAINS=("$DOMAIN" "www.$DOMAIN")
if [ -n "$EXTRA_RAW" ]; then
  IFS=',' read -ra EXTRA_ARR <<< "$EXTRA_RAW"
  for item in "${EXTRA_ARR[@]}"; do
    trimmed="$(echo "$item" | xargs)"
    if [ -n "$trimmed" ]; then
      already=0
      for existing in "${DOMAINS[@]}"; do
        if [ "$existing" = "$trimmed" ]; then
          already=1
          break
        fi
      done
      if [ "$already" -eq 0 ]; then
        DOMAINS+=("$trimmed")
      fi
    fi
  done
fi

CERTBOT_DOMAIN_FLAGS=""
for d in "${DOMAINS[@]}"; do
  CERTBOT_DOMAIN_FLAGS="${CERTBOT_DOMAIN_FLAGS} -d ${d}"
done

echo "=========================================================="
echo " Jinishpotro SSL Certificate Tool"
echo " Domains: ${DOMAINS[*]}"
echo "=========================================================="
echo ""
echo "Required DNS A Records (point to your server's public IPv4):"
for d in "${DOMAINS[@]}"; do
  printf "  %-30s A    <YOUR_SERVER_IP>\n" "$d"
done
echo ""

if ! command -v certbot &>/dev/null; then
  echo "Certbot is not installed. To install on Ubuntu/Debian:"
  echo "  sudo apt update && sudo apt install -y certbot"
  echo ""
fi

echo "Option 1: Initial certificate issuance (standalone Certbot, ports 80/443 free):"
echo "  sudo systemctl stop apache2 2>/dev/null || true"
echo "  sudo certbot certonly --standalone${CERTBOT_DOMAIN_FLAGS} --email ${EMAIL} --agree-tos --no-eff-email"
echo ""
echo "Option 2: Expand an existing certificate to cover new panel subdomains:"
echo "  sudo certbot certonly --standalone --expand${CERTBOT_DOMAIN_FLAGS} --email ${EMAIL} --agree-tos --no-eff-email"
echo ""
echo "Option 3: If certificates already exist under /etc/letsencrypt/live/<domain>/:"
echo "  docker/entrypoint.sh deterministically selects the certificate covering each ServerName."
echo ""
echo "To reload the Docker container with newly issued/expanded certificates:"
echo "  docker compose restart app"
echo "=========================================================="
