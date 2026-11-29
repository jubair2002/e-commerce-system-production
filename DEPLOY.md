# Production & Local Performance Deployment Guide

This guide details recommended environment configurations for maximum performance, sub-150ms TTFB, and zero-stalling page navigation on both Windows (XAMPP) and Linux (Apache/Nginx) servers.

---

## 1. XAMPP / Windows PHP Configuration (`php.ini`)

Locate your active `php.ini` (e.g. `C:\xampp\php\php.ini`) and configure OPcache and realpath cache:

```ini
; -------------------------------------------------------------
; OPcache Configuration (Dramatically accelerates PHP execution)
; -------------------------------------------------------------
zend_extension=opcache
opcache.enable=1
opcache.enable_cli=1
opcache.memory_consumption=128
opcache.interned_strings_buffer=8
opcache.max_accelerated_files=10000
opcache.validate_timestamps=1
opcache.revalidate_freq=2
opcache.fast_shutdown=1

; -------------------------------------------------------------
; Realpath Cache (Caches file paths to eliminate disk seeks)
; -------------------------------------------------------------
realpath_cache_size=4096K
realpath_cache_ttl=600
```

---

## 2. MySQL / MariaDB Configuration (`my.ini` / `my.cnf`)

Locate `C:\xampp\mysql\bin\my.ini` (or `/etc/mysql/my.cnf` on Linux) under the `[mysqld]` section:

```ini
[mysqld]
; Batch transaction flushes every second instead of synchronous disk fsync per commit
innodb_flush_log_at_trx_commit=2

; Allocate memory buffer for tables and indexes
innodb_buffer_pool_size=256M

; Disable reverse DNS lookups on incoming connections for instant connection establishment
skip-name-resolve

; Use 127.0.0.1 for DB_HOST in .env instead of localhost (avoids Windows named pipe lookup)
```

---

## 3. Apache Web Server Configuration (`httpd.conf`)

Ensure Apache keep-alive and performance modules are enabled:

```apache
# KeepAlive settings: allows browser to reuse open TCP connections
KeepAlive On
MaxKeepAliveRequests 100
KeepAliveTimeout 5

# Ensure these modules are uncommented (no leading #):
LoadModule deflate_module modules/mod_deflate.so
LoadModule expires_module modules/mod_expires.so
LoadModule headers_module modules/mod_headers.so
LoadModule rewrite_module modules/mod_rewrite.so
```

---

## 4. Background Email Queue Worker Setup

Email sending is handled asynchronously via the database queue (`email_queue`) to ensure visitor checkouts and navigation are never stalled by remote SMTP servers.

### Windows (XAMPP Task Scheduler)
1. Open **Task Scheduler** (`taskschd.msc`).
2. Click **Create Basic Task** &rarr; Name: `Store Mail Queue Worker`.
3. Trigger: **Daily** &rarr; Start today.
4. Action: **Start a program**:
   - **Program/script:** `C:\xampp\php\php.exe`
   - **Add arguments:** `C:\xampp\htdocs\SHOP\cron\process_mail_queue.php`
5. After creating, open the task properties &rarr; **Triggers** tab &rarr; Edit trigger &rarr; Check **Repeat task every 1 minute** for a duration of **Indefinitely**.

### Linux / cPanel Cron Job
Add the following entry via `crontab -e`:

```bash
* * * * * /usr/bin/php /var/www/html/cron/process_mail_queue.php >/dev/null 2>&1
```

---

## 5. Built-in Server-Timing Diagnostics

When in development mode (`APP_ENV=development`) or when appending `?timing=1` to any URL, the server dispatches a `Server-Timing` HTTP response header:

```http
Server-Timing: app;dur=12, db;dur=3, q;desc="6 queries"
```

You can view this breakdown in Chrome/Firefox DevTools:
1. Open **DevTools** (`F12`) &rarr; **Network** tab.
2. Click on the main document request &rarr; **Timing** tab.
3. Inspect the **Server Timing** breakdown (`app`, `db`, and total query count).

---

## 6. Production Media Storage & Uploads Configuration

When deploying on a Linux VPS / AWS EC2 / DigitalOcean server with external uploads storage (`UPLOADS_PATH` in `.env`):

### A. Set Correct Directory Permissions
Ensure the web server process user (`www-data` or `nginx`) owns and can write to your external uploads directory:

```bash
# Example if UPLOADS_PATH=/var/www/uploads
sudo mkdir -p /var/www/uploads
sudo chown -R www-data:www-data /var/www/uploads
sudo chmod -R 775 /var/www/uploads
```

### B. Create Static Web Server Storage Symlink (Recommended)
Creating a symbolic link from your project root to `UPLOADS_PATH` enables Apache and Nginx to serve images directly from disk with sub-millisecond static file speeds:

```bash
# Automatic link provisioner:
php storage_link.php

# Or manually via shell:
ln -s /var/www/uploads /var/www/html/uploads
```
*(You can also click **Regenerate Storage Symlink** in Admin Panel &rarr; Settings &rarr; General).*

### C. Apache Server Configuration
If running Apache, ensure `mod_rewrite` is enabled and `.htaccess` overrides are allowed:

```bash
sudo a2enmod rewrite
```

In `/etc/apache2/apache2.conf` (or your VirtualHost configuration):
```apache
<Directory /var/www/html/>
    Options Indexes FollowSymLinks
    AllowOverride All
    Require all granted
</Directory>
```
Restart Apache:
```bash
sudo systemctl restart apache2
```

### D. NGINX Server Configuration
If running Nginx, either:
1. Use the storage symlink (Nginx automatically follows symlinks by default), OR
2. Add an explicit alias location in your server block `/etc/nginx/sites-available/default`:

```nginx
# Direct static media delivery from UPLOADS_PATH
location /uploads/ {
    alias /var/www/uploads/;
    try_files $uri $uri/ /uploads.php?file=$1;
    access_log off;
    expires 30d;
    add_header Cache-Control "public, max-age=2592000, immutable";
}
```
Reload Nginx:
```bash
sudo nginx -t && sudo systemctl reload nginx
```


## Redis Setup (Ubuntu + Apache `mod_php`)
1. Install Redis & PHP extensions:
   ```bash
   sudo apt update && sudo apt install -y redis-server php-redis php-igbinary
   ```
2. Run two hardened Redis instances (`6379` for `cache`, `6380` for `state`):
   - Copy `docker/redis/redis-cache.conf` -> `/etc/redis/redis-cache.conf` (`port 6379`, `bind 127.0.0.1`, `requirepass <CACHE_PASS>`, `maxmemory 512mb`, `maxmemory-policy allkeys-lru`, `save ""`, `appendonly no`).
   - Copy `docker/redis/redis-state.conf` -> `/etc/redis/redis-state.conf` (`port 6380`, `bind 127.0.0.1`, `requirepass <STATE_PASS>`, `maxmemory 256mb`, `maxmemory-policy volatile-ttl`, `appendonly yes`, `appendfsync everysec`).
   - Optionally create a dedicated ACL user limited to `@read @write @string @hash @list @keyspace -@dangerous` and keep `FLUSHALL`/`DEBUG` disabled.
   - Start both systemd units and restart Apache (`sudo systemctl restart apache2`).
   - Ensure `ufw` does not expose ports `6379` or `6380` externally (`sudo ufw deny 6379 && sudo ufw deny 6380`).
3. Verify with `php bin/redis-check.php`.

## Windows XAMPP Setup
- Run Redis via **Docker Desktop**, **WSL2** (`sudo service redis-server start`), or **Memurai**.
- Install `php_redis.dll` matching your PHP thread-safety/version in `php/ext/` and enable `extension=redis` in `php.ini`, OR rely on the bundled `predis/predis` pure-PHP fallback (`composer install`).
- Schedule cron scripts (`cron/collect_metrics.php`, `cron/flush_telemetry.php`, `cron/process_mail_queue.php`, `cron/rebuild_sales_summary.php`, `cron/analytics_rollup.php`, `cron/cleanup_logs.php`, `cron/customer_maintenance.php`, `bin/sync-storage.php`, `bin/cleanup-orphans.php`) via Windows Task Scheduler.

## Updated Crontab (All Modes)
See `docker/cron/crontab` for the full schedule including `flush_telemetry.php` (`* * * * *`), `rebuild_sales_summary.php` (`*/30 * * * *`), `analytics_rollup.php` (`0 1 * * *`), `purge_recycle_bin.php` (`15 3 * * *`), and `cleanup_logs.php` (`30 3 * * *`).
