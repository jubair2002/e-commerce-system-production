# Secrets & `APP_KEY` Rotation Guide

## What `APP_KEY` Protects
1. **Encrypted Settings (`includes/crypto.php`):**
   - `app_encrypt()` / `app_decrypt()` derive an AES-256-GCM / HMAC key from `APP_KEY` to encrypt sensitive database settings such as `mail_password_enc` (SMTP password) and `s3_secret_enc` / `storage_s3_secret`.
2. **Signed Storage URLs (`src/Storage/LocalStorage.php`):**
   - `LocalStorage::signedUrl()` uses `APP_KEY` for HMAC-SHA256 signatures on private/expiring local downloads.
3. **Analytics & Telemetry Visitor Hashing (`includes/analytics.php`):**
   - `APP_KEY` salts anonymous visitor/session hashes so raw IPs are not stored in `analytics_events`.

## Rotating `APP_KEY` Safely
Because encrypted DB settings cannot be decrypted with a new key unless re-encrypted first:
1. Export or decrypt existing secrets while the **old** `APP_KEY` is still active (e.g. note SMTP password and S3 secret in Admin Settings, or run a rotation script using the old key).
2. Generate a new 64-hex-character key:
   ```bash
   php -r "echo bin2hex(random_bytes(32)) . PHP_EOL;"
   ```
3. Update `APP_KEY` in `.env` and restart containers (`docker compose up -d`).
4. Re-save SMTP password and S3 credentials in **Admin → Settings** so they are re-encrypted with the new `APP_KEY`.
5. Note: Existing signed local URLs and visitor hashes will rotate cleanly on next request.

## Redis Passwords
- Set strong random passwords for `REDIS_CACHE_PASSWORD` and `REDIS_STATE_PASSWORD` in `.env`:
  ```bash
  openssl rand -hex 24
  ```
- Neither Redis service publishes ports to the public internet in `docker-compose.yml`.
