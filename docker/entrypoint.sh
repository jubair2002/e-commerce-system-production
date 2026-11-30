#!/usr/bin/env bash
set -e

APP_ROLE="${APP_ROLE:-all}"
echo "=== Starting Jinishpotro Container (APP_ROLE=${APP_ROLE}) ==="

# 1. Export container environment variables to /etc/environment cleanly (properly quoted + exported for cron)
php -r '
$prefixes = ["DB_","AWS_","S3_","STORAGE_","APP_","BASE_","SITE_","METRICS_","MAIL_","FORCE_HTTPS","REDIS_","CACHE_","SESSION_","RATE_","TRAFFIC_","TRUSTED_","UPLOADS_","LOCAL_"];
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
file_put_contents("/etc/environment", implode("\n", $lines) . "\n");
@chmod("/etc/environment", 0644);
' 2>/dev/null || true

# 2. Wait for MySQL database to be accessible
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

# 4. Ensure upload, cache, and log files exist with correct permissions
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
    echo "Collecting initial system metrics..."
    su -s /bin/sh www-data -c "php /var/www/html/cron/collect_metrics.php >> /var/log/collect-metrics.log 2>&1" || true

    # Resilient background loop inheriting full container env (runs as www-data so storage files stay writable)
    (
        while true; do
            sleep 60
            su -s /bin/sh www-data -c "php /var/www/html/cron/collect_metrics.php >> /var/log/collect-metrics.log 2>&1" || true
            [ -f /var/www/html/cron/flush_telemetry.php ] && su -s /bin/sh www-data -c "php /var/www/html/cron/flush_telemetry.php >> /var/log/telemetry-flush.log 2>&1" || true
            su -s /bin/sh www-data -c "php /var/www/html/cron/process_mail_queue.php >/dev/null 2>&1" || true
        done
    ) &
else
    echo "APP_ROLE=${APP_ROLE}: skipping local cron daemon."
fi

# 7. Configure SSL Certificate for Apache (Port 443)
echo "Configuring SSL for Apache web server..."
SSL_CERT_PATH=""
SSL_KEY_PATH=""

for cert_candidate in \
    /etc/letsencrypt/live/jinishpotro.store/fullchain.pem \
    /etc/letsencrypt/live/www.jinishpotro.store/fullchain.pem \
    $(find /etc/letsencrypt/live -name "fullchain.pem" 2>/dev/null); do
    key_candidate="$(dirname "$cert_candidate")/privkey.pem"
    if [ -f "$cert_candidate" ] && [ -f "$key_candidate" ]; then
        SSL_CERT_PATH="$cert_candidate"
        SSL_KEY_PATH="$key_candidate"
        echo "[SSL] Found Let's Encrypt certificate at $SSL_CERT_PATH"
        break
    fi
done

if [ -z "$SSL_CERT_PATH" ]; then
    echo "[SSL] No Let's Encrypt certificates found. Generating self-signed fallback certificate..."
    mkdir -p /etc/ssl/selfsigned
    if [ ! -f /etc/ssl/selfsigned/cert.pem ] || [ ! -f /etc/ssl/selfsigned/privkey.pem ]; then
        openssl req -x509 -nodes -days 365 -newkey rsa:2048 \
            -keyout /etc/ssl/selfsigned/privkey.pem \
            -out /etc/ssl/selfsigned/cert.pem \
            -subj "/CN=jinishpotro.store" 2>/dev/null || true
    fi
    SSL_CERT_PATH="/etc/ssl/selfsigned/cert.pem"
    SSL_KEY_PATH="/etc/ssl/selfsigned/privkey.pem"
fi

export APACHE_SSL_CERT="$SSL_CERT_PATH"
export APACHE_SSL_KEY="$SSL_KEY_PATH"
sed -i '/^export APACHE_SSL_CERT=/d;/^export APACHE_SSL_KEY=/d' /etc/apache2/envvars 2>/dev/null || true
echo "export APACHE_SSL_CERT=\"$SSL_CERT_PATH\"" >> /etc/apache2/envvars
echo "export APACHE_SSL_KEY=\"$SSL_KEY_PATH\"" >> /etc/apache2/envvars

echo "=== Jinishpotro is ready to serve requests on ports 80 and 443 ==="
exec "$@"
