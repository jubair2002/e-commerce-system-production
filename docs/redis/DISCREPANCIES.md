# Redis Implementation Discrepancies

1. **`docs/REDIS_INTEL.md` not present in repository:**
   - Prompt 0 references `docs/REDIS_INTEL.md`, which does not exist in `docs/`. All file paths, function signatures, and schema details were verified directly against the live codebase (`config/`, `includes/`, `admin/`, `api/`, `storefront/`, `cron/`, `bin/`).
2. **`router.php` `test_sess` guard:**
   - `config/config.php:183` already restricts `$_GET['test_sess']` to `APP_ENV === 'testing'`, whereas `router.php:54` accepted `$_GET['test_sess']` unconditionally. Fixed in Prompt 3 to require `APP_ENV === 'testing'`.
3. **`api/wishlist.php` `$_SESSION['_csrf']`:**
   - `api/wishlist.php` previously read `$_SESSION['_csrf']` instead of `csrf_verify()` (`$_SESSION['csrf_token']`). Already fixed on `main` (`1de3b64`).
4. **Redis extension on host:**
   - Host PHP 8.5 CLI does not have `ext-redis` or `redis-server` installed locally; `predis/predis` provides pure-PHP fallback and Docker (`php:8.2-apache`) builds `pecl install redis igbinary` + `redis:7.4-alpine` containers.
