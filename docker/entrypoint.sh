#!/usr/bin/env bash
set -e

APP_ROLE="${APP_ROLE:-all}"
echo "=== Starting Jinishpotro Container (APP_ROLE=${APP_ROLE}) ==="

# 1. Export container environment variables to /etc/environment cleanly (idempotent overwrite for cron)
php -r '
$prefixes = ["DB_","AWS_","S3_","STORAGE_","APP_","BASE_","SITE_","ADMIN_","VENDOR_","METRICS_","MAIL_","FORCE_HTTPS","REDIS_","CACHE_","SESSION_","RATE_","TRAFFIC_","TRUSTED_","UPLOADS_","LOCAL_"];
$lines = [];
foreach ($_ENV as $k => $v) {
    foreach ($prefixes as $p) {
        if (str_starts_with($k, $p)) {
            $lines[$k] = "export " . $k . "=" . escapeshellarg((string)$v);
            break;
        }
    }
}
foreach (getenv() as $k => $v) {
    if (isset($lines[$k])) continue;
    foreach ($prefixes as $p) {
        if (str_starts_with($k, $p)) {
            $lines[$k] = "export " . $k . "=" . escapeshellarg((string)$v);
            break;
        }
    }
}
ksort($lines);
$payload = implode("\n", $lines) . "\n";
$tmpEnv = "/etc/environment.tmp";
if (@file_put_contents($tmpEnv, $payload) !== false) {
    @chmod($tmpEnv, 0644);
    @rename($tmpEnv, "/etc/environment");
} else {
    file_put_contents("/etc/environment", $payload);
    @chmod("/etc/environment", 0644);
}
' 2>/dev/null || true

# 2. Wait for MySQL database to be accessible
if [ "${SKIP_DB_WAIT:-0}" != "1" ]; then
echo "Waiting for MySQL database at ${DB_HOST:-db}:${DB_PORT:-3306}..."
php -r '
$host = getenv("DB_HOST") ?: "db";
$port = getenv("DB_PORT") ?: "3306";
$user = getenv("DB_USER") ?: "jinispotro";
$pass = getenv("DB_PASS") ?: "secret123";
$name = getenv("DB_NAME") ?: "php_admin_panel";

$maxRetries = 40;
$retry = 0;
while ($retry < $maxRetries) {
    try {
        $dsn = "mysql:host=$host;port=$port;dbname=$name;charset=utf8mb4";
        $pdo = new PDO($dsn, $user, $pass, [
            PDO::ATTR_TIMEOUT => 3,
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION
        ]);
        echo "Successfully connected to MySQL database ($name)!\n";
        exit(0);
    } catch (Throwable $e) {
        $retry++;
        echo "Waiting for database connection ($retry/$maxRetries)... " . $e->getMessage() . "\n";
        sleep(2);
    }
}
echo "Database connection failed after $maxRetries attempts.\n";
exit(1);
'

# 3. Automatically apply schema migrations (serialized via MySQL GET_LOCK inside bin/migrate.php)
echo "Applying database schema migrations..."
php bin/migrate.php up
fi

# 3b. Multi-container shared-state prerequisite gate (when SHARED_STATE=1)
SHARED_STATE_CLEAN="$(echo "${SHARED_STATE:-0}" | tr '[:upper:]' '[:lower:]' | xargs)"
SKIP_SS_CLEAN="$(echo "${SKIP_SHARED_STATE_CHECK:-false}" | tr '[:upper:]' '[:lower:]' | xargs)"
if [ "$SHARED_STATE_CLEAN" = "1" ] || [ "$SHARED_STATE_CLEAN" = "true" ]; then
    if [ "$SKIP_SS_CLEAN" = "true" ] || [ "$SKIP_SS_CLEAN" = "1" ]; then
        echo "[GATE] WARNING: SKIP_SHARED_STATE_CHECK=${SKIP_SHARED_STATE_CHECK}; bypassing bin/check-shared-state.php!" >&2
    else
        echo "[GATE] Verifying multi-container shared-state readiness..."
        if ! php /var/www/html/bin/check-shared-state.php; then
            echo "[GATE] ERROR: Refusing to start split service because shared-state prerequisites failed." >&2
            echo "[GATE] Fix the configuration above or set SKIP_SHARED_STATE_CHECK=true to override explicitly." >&2
            exit 1
        fi
    fi
fi

# 4. Ensure upload, cache, and log files exist with correct permissions
if [ -L /var/www/html/uploads ] && [ ! -e /var/www/html/uploads ]; then
    rm -f /var/www/html/uploads
fi
mkdir -p /var/www/html/assets/uploads /var/www/html/storage/cache
touch /var/log/storage-sync.log /var/log/collect-metrics.log /var/log/telemetry-flush.log
chown -R www-data:www-data /var/www/html/assets/uploads /var/www/html/storage /var/log/storage-sync.log /var/log/collect-metrics.log /var/log/telemetry-flush.log
chmod -R 775 /var/www/html/assets/uploads /var/www/html/storage
chmod 0664 /var/log/storage-sync.log /var/log/collect-metrics.log /var/log/telemetry-flush.log

# 5. Scheduler-only mode: run cron in foreground without Apache
if [ "$APP_ROLE" = "scheduler" ]; then
    echo "Running in scheduler-only mode (cron foreground)..."
    exec cron -f
fi

# 6. Start background cron daemon + resilient 60s scheduler loop when APP_ROLE=all
if [ "$APP_ROLE" = "all" ]; then
    echo "Starting background cron daemon..."
    service cron start || true

    # Resilient background loop inheriting full container env (runs as www-data so storage files stay writable)
    (
        while true; do
            sleep 60
            [ -f /var/www/html/cron/flush_telemetry.php ] && su -s /bin/sh www-data -c "php /var/www/html/cron/flush_telemetry.php >> /var/log/telemetry-flush.log 2>&1" || true
            su -s /bin/sh www-data -c "php /var/www/html/cron/process_mail_queue.php >/dev/null 2>&1" || true
        done
    ) &
else
    echo "APP_ROLE=${APP_ROLE}: skipping local cron daemon."
fi

# 7. Deterministic per-host TLS selection & Apache vhost generation
APP_TLS_CLEAN="$(echo "${APP_TLS:-on}" | tr '[:upper:]' '[:lower:]' | xargs)"
echo "Configuring Apache VirtualHosts (APP_TLS=${APP_TLS_CLEAN})..."

select_ssl_for_host() {
    local target_host="$1"
    local result
    result="$(php -r '
        $host = strtolower(trim($argv[1] ?? ""));
        if ($host === "") exit(1);

        $candidates = array_values(array_unique(array_merge(
            [
                "/etc/letsencrypt/live/" . $host . "/fullchain.pem",
                "/etc/letsencrypt/live/jinishpotro.store/fullchain.pem",
                "/etc/letsencrypt/live/www.jinishpotro.store/fullchain.pem",
            ],
            (function () {
                $g = glob("/etc/letsencrypt/live/*/fullchain.pem") ?: [];
                sort($g, SORT_STRING);
                return $g;
            })()
        )));

        $matchesHost = static function (string $pattern, string $host): bool {
            $pattern = strtolower(trim($pattern));
            if ($pattern === $host) return true;
            if (str_starts_with($pattern, "*.")) {
                $suffix = substr($pattern, 1); // ".jinishpotro.store"
                if (str_ends_with($host, $suffix)) {
                    $prefix = substr($host, 0, strlen($host) - strlen($suffix));
                    return $prefix !== "" && !str_contains($prefix, ".");
                }
            }
            return false;
        };

        foreach ($candidates as $cert) {
            $key = dirname($cert) . "/privkey.pem";
            if (!is_file($cert) || !is_file($key)) continue;
            $raw = @file_get_contents($cert);
            if ($raw === false) continue;
            $parsed = @openssl_x509_parse($raw);
            if (!is_array($parsed)) continue;

            $names = [];
            $san = (string)($parsed["extensions"]["subjectAltName"] ?? "");
            if ($san !== "") {
                foreach (explode(",", $san) as $part) {
                    $part = trim($part);
                    if (stripos($part, "DNS:") === 0) {
                        $names[] = trim(substr($part, 4));
                    }
                }
            }
            if (empty($names) && !empty($parsed["subject"]["CN"])) {
                $names[] = (string)$parsed["subject"]["CN"];
            }
            foreach ($names as $n) {
                if ($matchesHost($n, $host)) {
                    echo $cert . "|" . $key;
                    exit(0);
                }
            }
        }
        exit(1);
    ' "$target_host" 2>/dev/null || true)"

    if [ -n "$result" ]; then
        echo "$result"
        return 0
    fi

    echo "[SSL] WARNING: No Let's Encrypt certificate covers '${target_host}'. HSTS includeSubDomains requires valid HTTPS on every enabled subdomain. Generating self-signed fallback..." >&2
    local safe_dir="/etc/ssl/selfsigned/${target_host}"
    mkdir -p "$safe_dir"
    if [ ! -f "${safe_dir}/cert.pem" ] || [ ! -f "${safe_dir}/privkey.pem" ]; then
        openssl req -x509 -nodes -days 365 -newkey rsa:2048 \
            -keyout "${safe_dir}/privkey.pem" \
            -out "${safe_dir}/cert.pem" \
            -subj "/CN=${target_host}" \
            -addext "subjectAltName=DNS:${target_host}" 2>/dev/null \
        || openssl req -x509 -nodes -days 365 -newkey rsa:2048 \
            -keyout "${safe_dir}/privkey.pem" \
            -out "${safe_dir}/cert.pem" \
            -subj "/CN=${target_host}" 2>/dev/null || true
    fi
    echo "${safe_dir}/cert.pem|${safe_dir}/privkey.pem"
}

sed -i '/^export APACHE_SSL_CERT=/d;/^export APACHE_SSL_KEY=/d;/^export APACHE_ADMIN_SSL_/d;/^export APACHE_VENDOR_SSL_/d' /etc/apache2/envvars 2>/dev/null || true

if [ "$APP_TLS_CLEAN" = "off" ] || [ "$APP_TLS_CLEAN" = "false" ] || [ "$APP_TLS_CLEAN" = "0" ]; then
    echo "[SSL] APP_TLS=${APP_TLS_CLEAN}: skipping Apache TLS setup (TLS terminated at reverse proxy)."
else
    SHOP_HOST="${SHOP_PRIMARY_HOST:-jinishpotro.store}"
    SHOP_SSL_PAIR="$(select_ssl_for_host "$SHOP_HOST")"
    SSL_CERT_PATH="${SHOP_SSL_PAIR%%|*}"
    SSL_KEY_PATH="${SHOP_SSL_PAIR#*|}"
    echo "[SSL] Shop ($SHOP_HOST) using cert: $SSL_CERT_PATH"

    export APACHE_SSL_CERT="$SSL_CERT_PATH"
    export APACHE_SSL_KEY="$SSL_KEY_PATH"
    echo "export APACHE_SSL_CERT=\"$SSL_CERT_PATH\"" >> /etc/apache2/envvars
    echo "export APACHE_SSL_KEY=\"$SSL_KEY_PATH\"" >> /etc/apache2/envvars
fi

# Clean previous generated panel vhosts
rm -f /etc/apache2/sites-enabled/010-admin.conf /etc/apache2/sites-available/010-admin.conf \
      /etc/apache2/sites-enabled/020-vendor.conf /etc/apache2/sites-available/020-vendor.conf

ADMIN_HOST_CLEAN="$(echo "${ADMIN_HOST:-}" | xargs)"
VENDOR_HOST_CLEAN="$(echo "${VENDOR_HOST:-}" | xargs)"
ADMIN_REDIR_CLEAN="$(echo "${ADMIN_REDIRECT_ENABLED:-true}" | tr '[:upper:]' '[:lower:]' | xargs)"
FORCE_HTTPS_CLEAN="$(echo "${FORCE_HTTPS:-false}" | tr '[:upper:]' '[:lower:]' | xargs)"
if [ "$APP_TLS_CLEAN" = "off" ] || [ "$APP_TLS_CLEAN" = "false" ] || [ "$APP_TLS_CLEAN" = "0" ]; then
    FORCE_HTTPS_CLEAN="false"
fi

# Always start from the repository base config for 000-default.conf
cp /var/www/html/docker/apache.conf /etc/apache2/sites-available/000-default.conf

# When APP_TLS=off, strip port-443 vhost and mod_remoteip from 000-default.conf so PHP sees real proxy IP
if [ "$APP_TLS_CLEAN" = "off" ] || [ "$APP_TLS_CLEAN" = "false" ] || [ "$APP_TLS_CLEAN" = "0" ]; then
    php -r '
        $conf = (string)file_get_contents("/etc/apache2/sites-available/000-default.conf");
        $conf = preg_replace("/<IfModule mod_ssl\.c>.*<\/IfModule>/s", "", $conf);
        $conf = preg_replace("/\s*<IfModule mod_remoteip\.c>.*?<\/IfModule>/s", "", $conf);
        file_put_contents("/etc/apache2/sites-available/000-default.conf", $conf);
    '
fi

# When ADMIN_HOST or VENDOR_HOST or FORCE_HTTPS are set, configure shop redirects & panel vhosts
if [ -n "$ADMIN_HOST_CLEAN" ] || [ -n "$VENDOR_HOST_CLEAN" ] || [ "$FORCE_HTTPS_CLEAN" = "true" ] || [ "$FORCE_HTTPS_CLEAN" = "1" ]; then
    ADMIN_HOST_CLEAN="$ADMIN_HOST_CLEAN" \
    VENDOR_HOST_CLEAN="$VENDOR_HOST_CLEAN" \
    ADMIN_REDIR_CLEAN="$ADMIN_REDIR_CLEAN" \
    FORCE_HTTPS_CLEAN="$FORCE_HTTPS_CLEAN" \
    php -r '
        $adminHost = trim((string)getenv("ADMIN_HOST_CLEAN"));
        $vendorHost = trim((string)getenv("VENDOR_HOST_CLEAN"));
        $adminRedir = in_array(strtolower(trim((string)getenv("ADMIN_REDIR_CLEAN"))), ["true", "1", "yes"], true);
        $forceHttps = in_array(strtolower(trim((string)getenv("FORCE_HTTPS_CLEAN"))), ["true", "1", "yes"], true);

        $shopHttpRules = [];
        $shopHttpsRules = [];

        if ($adminHost !== "" && $adminRedir) {
            $hostNoPort = explode(":", $adminHost)[0];
            $hostRegex = preg_quote($hostNoPort, "/");
            $shopHttpRules[] = "    RewriteEngine On";
            $shopHttpRules[] = "    RewriteCond %{HTTP_HOST} !^" . $hostRegex . "(:[0-9]+)?$ [NC]";
            $shopHttpRules[] = "    RewriteRule ^/admin(/.*)?$ https://" . $adminHost . "/admin\$1 [R=302,L]";

            $shopHttpsRules[] = "    RewriteEngine On";
            $shopHttpsRules[] = "    RewriteCond %{HTTP_HOST} !^" . $hostRegex . "(:[0-9]+)?$ [NC]";
            $shopHttpsRules[] = "    RewriteRule ^/admin(/.*)?$ https://" . $adminHost . "/admin\$1 [R=302,L]";
        }

        if ($forceHttps) {
            if (empty($shopHttpRules)) {
                $shopHttpRules[] = "    RewriteEngine On";
            }
            $shopHttpRules[] = "    RewriteCond %{ENV:REDIRECT_STATUS} ^\$";
            $shopHttpRules[] = "    RewriteCond %{HTTP_HOST} !^(localhost|127\\.0\\.0\\.1|\\[::1\\])(:\\d+)?$ [NC]";
            $shopHttpRules[] = "    RewriteCond %{REQUEST_URI} !^/healthz/?$";
            $shopHttpRules[] = "    RewriteCond %{HTTPS} !=on";
            $shopHttpRules[] = "    RewriteCond %{HTTP:X-Forwarded-Proto} !https [NC]";
            $shopHttpRules[] = "    RewriteCond %{HTTP:CloudFront-Forwarded-Proto} !https [NC]";
            $shopHttpRules[] = "    RewriteCond %{HTTP:X-Forwarded-SSL} !on [NC]";
            $shopHttpRules[] = "    RewriteRule ^ https://%{HTTP_HOST}%{REQUEST_URI} [R=301,L]";
        }

        $conf = (string)file_get_contents("/etc/apache2/sites-available/000-default.conf");
        if (!empty($shopHttpRules)) {
            $block = "\n" . implode("\n", $shopHttpRules) . "\n";
            $conf = preg_replace_callback(
                "/(<VirtualHost \*:80>.*?RedirectMatch 404 \"[^\"]+\")/s",
                static fn(array $m): string => $m[1] . $block,
                $conf,
                1
            );
        }
        if (!empty($shopHttpsRules)) {
            $block = "\n" . implode("\n", $shopHttpsRules) . "\n";
            $conf = preg_replace_callback(
                "/(<VirtualHost \*:443>.*?RedirectMatch 404 \"[^\"]+\")/s",
                static fn(array $m): string => $m[1] . $block,
                $conf,
                1
            );
        }
        file_put_contents("/etc/apache2/sites-available/000-default.conf", $conf);
    '
fi

write_panel_vhost() {
    local panel="$1"
    local host="$2"
    local cert="$3"
    local key="$4"
    local out_file="$5"

    local allow_conds=""
    local root_redirect=""
    if [ "$panel" = "admin" ]; then
        allow_conds=$(cat <<'EOF'
    RewriteCond %{ENV:REDIRECT_STATUS} ^$
    RewriteCond %{REQUEST_URI} !^/$
    RewriteCond %{REQUEST_URI} !^/admin(?:/.*)?$
    RewriteCond %{REQUEST_URI} !^/assets/
    RewriteCond %{REQUEST_URI} !^/uploads/
    RewriteCond %{REQUEST_URI} !^/api/availability\.php$
    RewriteCond %{REQUEST_URI} !^/healthz/?$
EOF
)
        root_redirect='    RewriteRule ^/?$ /admin/ [R=302,L]'
    else
        allow_conds=$(cat <<'EOF'
    RewriteCond %{ENV:REDIRECT_STATUS} ^$
    RewriteCond %{REQUEST_URI} !^/$
    RewriteCond %{REQUEST_URI} !^/seller(?:/.*)?$
    RewriteCond %{REQUEST_URI} !^/assets/
    RewriteCond %{REQUEST_URI} !^/uploads/
    RewriteCond %{REQUEST_URI} !^/healthz/?$
EOF
)
        root_redirect='    RewriteRule ^/?$ /seller/ [R=302,L]'
    fi

    local force_block=""
    if [ "$FORCE_HTTPS_CLEAN" = "true" ] || [ "$FORCE_HTTPS_CLEAN" = "1" ]; then
        force_block=$(cat <<'EOF'

    RewriteCond %{ENV:REDIRECT_STATUS} ^$
    RewriteCond %{HTTP_HOST} !^(localhost|127\.0\.0\.1|\[::1\])(:\d+)?$ [NC]
    RewriteCond %{REQUEST_URI} !^/healthz/?$
    RewriteCond %{HTTPS} !=on
    RewriteCond %{HTTP:X-Forwarded-Proto} !https [NC]
    RewriteCond %{HTTP:CloudFront-Forwarded-Proto} !https [NC]
    RewriteCond %{HTTP:X-Forwarded-SSL} !on [NC]
    RewriteRule ^ https://%{HTTP_HOST}%{REQUEST_URI} [R=301,L]
EOF
)
    fi

    local remoteip_block=""
    if [ "$APP_TLS_CLEAN" != "off" ] && [ "$APP_TLS_CLEAN" != "false" ] && [ "$APP_TLS_CLEAN" != "0" ]; then
        remoteip_block=$(cat <<'EOF'

    <IfModule mod_remoteip.c>
        RemoteIPHeader X-Forwarded-For
        RemoteIPTrustedProxy 10.0.0.0/8
        RemoteIPTrustedProxy 172.16.0.0/12
        RemoteIPTrustedProxy 192.168.0.0/16
    </IfModule>
EOF
)
    fi

    cat > "$out_file" <<EOF
# Auto-generated ${panel} panel VirtualHost (${host})
<VirtualHost *:80>
    ServerName ${host}
    DocumentRoot /var/www/html

    SetEnv APP_PANEL ${panel}

    RedirectMatch 404 "^/(?:admin/)?install\.php$"

    RewriteEngine On
    RewriteRule ^/(?:admin/)?install\.php$ - [R=404,L]
${allow_conds}
    RewriteRule ^ - [R=404,L]
${force_block}
${root_redirect}

    <Directory /var/www/html>
        Options -Indexes +FollowSymLinks
        AllowOverride All
        Require all granted
    </Directory>

    <Location "/">
        ErrorDocument 404 "404 Not Found"
        ErrorDocument 500 "500 Internal Server Error"
    </Location>

    <IfModule mod_headers.c>
        Header always set X-Frame-Options "SAMEORIGIN"
        Header always set X-Content-Type-Options "nosniff"
        Header always set X-XSS-Protection "1; mode=block"
        Header always set Referrer-Policy "strict-origin-when-cross-origin"
    </IfModule>
${remoteip_block}

    SetEnvIf User-Agent "^curl" dontlog

    ErrorLog \${APACHE_LOG_DIR}/${panel}_error.log
    CustomLog \${APACHE_LOG_DIR}/${panel}_access.log combined env=!dontlog
</VirtualHost>
EOF

    if [ "$APP_TLS_CLEAN" != "off" ] && [ "$APP_TLS_CLEAN" != "false" ] && [ "$APP_TLS_CLEAN" != "0" ]; then
        cat >> "$out_file" <<EOF

<IfModule mod_ssl.c>
<VirtualHost *:443>
    ServerName ${host}
    DocumentRoot /var/www/html

    SetEnv APP_PANEL ${panel}

    SSLEngine on
    SSLCertificateFile ${cert}
    SSLCertificateKeyFile ${key}

    SSLProtocol all -SSLv3 -TLSv1 -TLSv1.1
    SSLCipherSuite ECDHE-ECDSA-AES128-GCM-SHA256:ECDHE-RSA-AES128-GCM-SHA256:ECDHE-ECDSA-AES256-GCM-SHA384:ECDHE-RSA-AES256-GCM-SHA384:DHE-RSA-AES128-GCM-SHA256:DHE-RSA-AES256-GCM-SHA384
    SSLHonorCipherOrder off
    SSLSessionTickets off

    RedirectMatch 404 "^/(?:admin/)?install\.php$"

    RewriteEngine On
    RewriteRule ^/(?:admin/)?install\.php$ - [R=404,L]
${allow_conds}
    RewriteRule ^ - [R=404,L]
${root_redirect}

    <Directory /var/www/html>
        Options -Indexes +FollowSymLinks
        AllowOverride All
        Require all granted
    </Directory>

    <Location "/">
        ErrorDocument 404 "404 Not Found"
        ErrorDocument 500 "500 Internal Server Error"
    </Location>

    <IfModule mod_headers.c>
        Header always set X-Frame-Options "SAMEORIGIN"
        Header always set X-Content-Type-Options "nosniff"
        Header always set X-XSS-Protection "1; mode=block"
        Header always set Referrer-Policy "strict-origin-when-cross-origin"
        Header always set Strict-Transport-Security "max-age=31536000; includeSubDomains"
    </IfModule>
${remoteip_block}

    SetEnvIf User-Agent "^curl" dontlog

    ErrorLog \${APACHE_LOG_DIR}/${panel}_ssl_error.log
    CustomLog \${APACHE_LOG_DIR}/${panel}_ssl_access.log combined env=!dontlog
</VirtualHost>
</IfModule>
EOF
    fi
}

if [ -n "$ADMIN_HOST_CLEAN" ]; then
    ADMIN_CERT=""
    ADMIN_KEY=""
    if [ "$APP_TLS_CLEAN" != "off" ] && [ "$APP_TLS_CLEAN" != "false" ] && [ "$APP_TLS_CLEAN" != "0" ]; then
        ADMIN_SSL_PAIR="$(select_ssl_for_host "$ADMIN_HOST_CLEAN")"
        ADMIN_CERT="${ADMIN_SSL_PAIR%%|*}"
        ADMIN_KEY="${ADMIN_SSL_PAIR#*|}"
        echo "[SSL] Admin ($ADMIN_HOST_CLEAN) using cert: $ADMIN_CERT"
    fi
    write_panel_vhost "admin" "$ADMIN_HOST_CLEAN" "$ADMIN_CERT" "$ADMIN_KEY" "/etc/apache2/sites-available/010-admin.conf"
    a2ensite 010-admin >/dev/null
fi

if [ -n "$VENDOR_HOST_CLEAN" ]; then
    VENDOR_CERT=""
    VENDOR_KEY=""
    if [ "$APP_TLS_CLEAN" != "off" ] && [ "$APP_TLS_CLEAN" != "false" ] && [ "$APP_TLS_CLEAN" != "0" ]; then
        VENDOR_SSL_PAIR="$(select_ssl_for_host "$VENDOR_HOST_CLEAN")"
        VENDOR_CERT="${VENDOR_SSL_PAIR%%|*}"
        VENDOR_KEY="${VENDOR_SSL_PAIR#*|}"
        echo "[SSL] Vendor ($VENDOR_HOST_CLEAN) using cert: $VENDOR_CERT"
    fi
    write_panel_vhost "vendor" "$VENDOR_HOST_CLEAN" "$VENDOR_CERT" "$VENDOR_KEY" "/etc/apache2/sites-available/020-vendor.conf"
    a2ensite 020-vendor >/dev/null
fi

echo "=== Jinishpotro is ready ==="
exec "$@"
