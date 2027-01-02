<?php
/**
 * Global application configuration.
 * All secrets and environment-specific settings are loaded from .env.
 */
require_once __DIR__ . '/env.php';
require_once __DIR__ . '/../includes/panel.php';

// Composer Autoloader
if (file_exists(dirname(__DIR__) . '/vendor/autoload.php')) {
    require_once dirname(__DIR__) . '/vendor/autoload.php';
}

// PSR-4 fallback for App\* classes so newly added src/ files work without re-running composer dump-autoload
spl_autoload_register(static function (string $class): void {
    if (strncmp($class, 'App\\', 4) !== 0) {
        return;
    }
    $rel = str_replace('\\', '/', substr($class, 4)) . '.php';
    $file = dirname(__DIR__) . '/src/' . $rel;
    if (is_file($file)) {
        require_once $file;
    }
});

// ----- Database -----
define('DB_HOST',    (string)env('DB_HOST', '127.0.0.1'));
define('DB_PORT',    (string)env('DB_PORT', '3306'));
define('DB_NAME',    (string)env('DB_NAME', 'php_admin_panel'));
define('DB_USER',    (string)env('DB_USER', 'root'));
define('DB_PASS',    (string)env('DB_PASS', ''));
define('DB_CHARSET', (string)env('DB_CHARSET', 'utf8mb4'));

// ----- App -----
define('APP_NAME', (string)env('APP_NAME', 'PHP Admin Panel'));
define('APP_ENV',  (string)env('APP_ENV', 'development')); // 'development' or 'production'

// Application Encryption Key (used for encrypting sensitive credentials like SMTP passwords).
define('APP_KEY', (string)env('APP_KEY', 'CHANGE_ME_TO_64_RANDOM_CHARS'));

if (APP_ENV === 'production' && (APP_KEY === '' || APP_KEY === 'CHANGE_ME_TO_64_RANDOM_CHARS' || strlen(APP_KEY) < 32)) {
    error_log('[Security] Refusing to boot in production with missing or weak APP_KEY.');
    if (PHP_SAPI !== 'cli' && !headers_sent()) {
        http_response_code(500);
        header('Content-Type: text/plain; charset=UTF-8');
        echo "Server configuration error.\n";
    } else {
        fwrite(STDERR, "Refusing to boot in production with missing or weak APP_KEY.\n");
    }
    exit(1);
}

/**
 * Detect whether the current request is HTTPS.
 * Proxy-forwarded protocol headers (X-Forwarded-Proto, CloudFront-Forwarded-Proto, etc.)
 * are honored ONLY when the request comes from TRUSTED_PROXIES.
 */
if (!function_exists('is_https')) {
    function is_https(): bool
    {
        if (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off') {
            return true;
        }

        if (isset($_SERVER['SERVER_PORT']) && (int)$_SERVER['SERVER_PORT'] === 443) {
            return true;
        }

        $trustedRaw = (string)(function_exists('env') ? env('TRUSTED_PROXIES', '') : (getenv('TRUSTED_PROXIES') ?: ''));
        if (trim($trustedRaw) === '') {
            return false;
        }

        $remote = trim((string)($_SERVER['REMOTE_ADDR'] ?? ''));
        $trusted = array_values(array_filter(array_map('trim', explode(',', $trustedRaw))));
        if (empty($trusted) || !function_exists('ip_in_cidrs') || !ip_in_cidrs($remote, $trusted)) {
            return false;
        }

        $forwardedProto = $_SERVER['HTTP_X_FORWARDED_PROTO']
            ?? $_SERVER['HTTP_CLOUDFRONT_FORWARDED_PROTO']
            ?? $_SERVER['HTTP_X_FORWARDED_PROTOCOL']
            ?? '';

        if ($forwardedProto !== '') {
            $protos = explode(',', strtolower($forwardedProto));
            if (trim($protos[0]) === 'https') {
                return true;
            }
        }

        if (isset($_SERVER['HTTP_CLOUDFRONT_FORWARDED_PROTO']) && strtolower((string)$_SERVER['HTTP_CLOUDFRONT_FORWARDED_PROTO']) === 'https') {
            return true;
        }

        if (isset($_SERVER['HTTP_X_FORWARDED_SSL']) && strtolower((string)$_SERVER['HTTP_X_FORWARDED_SSL']) === 'on') {
            return true;
        }

        if (isset($_SERVER['HTTP_FRONT_END_HTTPS']) && strtolower((string)$_SERVER['HTTP_FRONT_END_HTTPS']) !== 'off') {
            return true;
        }

        if (isset($_SERVER['HTTP_CF_VISITOR'])) {
            $cf = json_decode((string)$_SERVER['HTTP_CF_VISITOR'], true);
            if (isset($cf['scheme']) && strtolower($cf['scheme']) === 'https') {
                return true;
            }
        }

        return false;
    }
}

// Optional: Force HTTPS redirect when FORCE_HTTPS=true in production (excluding localhost and IP addresses)
$forceHttps = function_exists('env') ? env('FORCE_HTTPS', false) : false;
if (($forceHttps === true || $forceHttps === 'true' || $forceHttps === '1') && !is_https() && PHP_SAPI !== 'cli') {
    $currentHost = $_SERVER['HTTP_HOST'] ?? 'localhost';
    $hostOnly = explode(':', $currentHost)[0];
    $isIpOrLocal = in_array($hostOnly, ['localhost', '127.0.0.1', '::1'], true) || filter_var($hostOnly, FILTER_VALIDATE_IP);
    if (!$isIpOrLocal) {
        $dest = 'https://' . $currentHost . ($_SERVER['REQUEST_URI'] ?? '/');
        header('Location: ' . $dest, true, 301);
        exit;
    }
}

// Auto-detect project root URL or use .env override
$envBaseUrl = env('BASE_URL');
if (!empty($envBaseUrl)) {
    define('BASE_URL', rtrim((string)$envBaseUrl, '/') . '/');
} else {
    $rootPath = str_replace('\\', '/', realpath(dirname(__DIR__)) ?: dirname(__DIR__));
    $scriptFilename = isset($_SERVER['SCRIPT_FILENAME']) ? str_replace('\\', '/', realpath($_SERVER['SCRIPT_FILENAME']) ?: $_SERVER['SCRIPT_FILENAME']) : '';
    $scriptName = str_replace('\\', '/', $_SERVER['SCRIPT_NAME'] ?? '');

    $base = '';
    if (!empty($rootPath) && !empty($scriptFilename) && str_starts_with($scriptFilename, $rootPath)) {
        $relScript = substr($scriptFilename, strlen($rootPath));
        if ($relScript !== '' && str_ends_with($scriptName, $relScript)) {
            $base = substr($scriptName, 0, -strlen($relScript));
        }
    }

    if ($base === '') {
        $scriptDir = str_replace('\\', '/', dirname($scriptName));
        $scriptDir = rtrim($scriptDir, '/');
        if (preg_match('#/(admin|account|api|cron|ajax|storefront|shop|cart|auth|track|pages|errors|seo)(/.*)?$#', $scriptDir)) {
            $scriptDir = preg_replace('#/(admin|account|api|cron|ajax|storefront|shop|cart|auth|track|pages|errors|seo)(/.*)?$#', '', $scriptDir);
        }
        $base = $scriptDir;
    }

    define('BASE_URL', ($base === '' || $base === '/' || $base === '.') ? '/' : (rtrim($base, '/') . '/'));
}

define('ADMIN_HOST', trim((string)env('ADMIN_HOST', '')));
define('VENDOR_HOST', trim((string)env('VENDOR_HOST', '')));

$isHttps = is_https();

$envAdminUrl = trim((string)env('ADMIN_URL', ''));
if ($envAdminUrl !== '') {
    $adminUrl = rtrim($envAdminUrl, '/') . '/';
    if ($isHttps && str_starts_with(strtolower($adminUrl), 'http://')) {
        $adminUrl = 'https://' . substr($adminUrl, 7);
    }
    define('ADMIN_URL', $adminUrl);
} else {
    define('ADMIN_URL', BASE_URL . 'admin/');
}

$envVendorUrl = trim((string)env('VENDOR_URL', ''));
if ($envVendorUrl !== '') {
    $vendorUrl = rtrim($envVendorUrl, '/') . '/';
    if ($isHttps && str_starts_with(strtolower($vendorUrl), 'http://')) {
        $vendorUrl = 'https://' . substr($vendorUrl, 7);
    }
    define('VENDOR_URL', $vendorUrl);
} else {
    define('VENDOR_URL', BASE_URL . 'seller/');
}

// Absolute site URL (used in emails and background tasks; storefront-only)
$envSiteUrl = env('SITE_URL');
if (!empty($envSiteUrl)) {
    $siteUrl = rtrim((string)$envSiteUrl, '/') . '/';
    if ($isHttps && str_starts_with(strtolower($siteUrl), 'http://')) {
        $siteUrl = 'https://' . substr($siteUrl, 7);
    }
    define('SITE_URL', $siteUrl);
} else {
    $scheme = $isHttps ? 'https://' : 'http://';
    $host   = $_SERVER['HTTP_HOST'] ?? 'localhost';
    $hostOnlyLower = strtolower(explode(':', (string)$host)[0]);
    if (ADMIN_HOST !== '' && $hostOnlyLower === strtolower(ADMIN_HOST) && str_starts_with($hostOnlyLower, 'admin.')) {
        $host = substr((string)$host, 6);
    } elseif (VENDOR_HOST !== '' && $hostOnlyLower === strtolower(VENDOR_HOST) && str_starts_with($hostOnlyLower, 'vendor.')) {
        $host = substr((string)$host, 7);
    }
    define('SITE_URL', rtrim($scheme . $host . BASE_URL, '/') . '/');
}

// ----- Paths -----
define('ROOT_PATH',     dirname(__DIR__));
define('INCLUDES_PATH', ROOT_PATH . '/includes');
$envUploadsPath = env('UPLOADS_PATH');
$envUploadsUrl  = env('UPLOADS_URL');
define('UPLOADS_PATH',  !empty($envUploadsPath) ? rtrim($envUploadsPath, '/') : ROOT_PATH . '/assets/uploads');

if (!empty($envUploadsUrl)) {
    $rawUrl = (string)$envUploadsUrl;
    if (preg_match('#^https?://#i', $rawUrl)) {
        if ($isHttps && str_starts_with(strtolower($rawUrl), 'http://')) {
            $rawUrl = 'https://' . substr($rawUrl, 7);
        }
        define('UPLOADS_URL', rtrim($rawUrl, '/') . '/');
    } else {
        $trimmed = trim($rawUrl, '/');
        define('UPLOADS_URL', BASE_URL . ($trimmed !== '' ? $trimmed . '/' : ''));
    }
} else {
    define('UPLOADS_URL', BASE_URL . 'assets/uploads/');
}

// Automatically ensure uploads subdirectories and storage symlink exist if custom UPLOADS_PATH is used
if (UPLOADS_PATH !== ROOT_PATH . '/assets/uploads' && is_dir(UPLOADS_PATH)) {
    foreach (['products', 'avatars', 'banners', 'branding', 'categories', 'cache'] as $subDir) {
        $targetSub = UPLOADS_PATH . '/' . $subDir;
        if (!is_dir($targetSub)) {
            @mkdir($targetSub, 0775, true);
        }
    }
    $symlinkTarget = ROOT_PATH . '/uploads';
    if (!file_exists($symlinkTarget) && function_exists('symlink')) {
        @symlink(UPLOADS_PATH, $symlinkTarget);
    }
}

// Request ID & Global Exception Handler (P3.9)
if (!defined('APP_REQUEST_ID')) {
    define('APP_REQUEST_ID', bin2hex(random_bytes(8)));
}
if (PHP_SAPI !== 'cli' && !headers_sent()) {
    header('X-Request-Id: ' . APP_REQUEST_ID);
}
if (APP_ENV === 'production' && PHP_SAPI !== 'cli') {
    set_exception_handler(static function (Throwable $e): void {
        error_log(sprintf(
            '[req:%s] Uncaught %s: %s in %s:%d',
            APP_REQUEST_ID,
            get_class($e),
            $e->getMessage(),
            $e->getFile(),
            $e->getLine()
        ));
        if (!headers_sent()) {
            http_response_code(500);
            header('Content-Type: text/plain; charset=UTF-8');
        }
        echo "An unexpected error occurred (Ref: " . APP_REQUEST_ID . ").\n";
        exit(1);
    });
}

// ----- Error handling -----
if (APP_ENV === 'development') {
    error_reporting(E_ALL);
    ini_set('display_errors', '1');
} else {
    error_reporting(0);
    ini_set('display_errors', '0');
}

// ----- Session -----
// The private API (api/v1) identifies callers by key and uses no session or cookies
if (session_status() === PHP_SESSION_NONE && !headers_sent() && !defined('JP_PRIVATE_API')) {
    panel_configure_session();
    $sessionDriver = strtolower((string)env('SESSION_DRIVER', 'files'));
    if ($sessionDriver === 'redis') {
        require_once __DIR__ . '/../includes/cache/ConnectionManager.php';
        require_once __DIR__ . '/../includes/cache/RedisSessionHandler.php';
        if (ConnectionManager::isHealthy('state')) {
            session_set_save_handler(new RedisSessionHandler(), true);
        }
    }
    // Session fixation protection: test_sess only permitted during testing environment
    if (APP_ENV === 'testing' && !empty($_GET['test_sess']) && preg_match('/^[a-zA-Z0-9,-]+$/', $_GET['test_sess'])) {
        session_id($_GET['test_sess']);
    }
    session_start();
}

// Global HTTP security headers
if (!headers_sent()) {
    header('X-Frame-Options: SAMEORIGIN');
    header('X-Content-Type-Options: nosniff');
    header('X-XSS-Protection: 1; mode=block');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header("Content-Security-Policy-Report-Only: default-src 'self'; img-src 'self' data: https:; script-src 'self' 'unsafe-inline' https://cdn.jsdelivr.net https://fonts.googleapis.com https://challenges.cloudflare.com; style-src 'self' 'unsafe-inline' https://fonts.googleapis.com https://cdn.jsdelivr.net; font-src 'self' data: https://fonts.gstatic.com; connect-src 'self' https://challenges.cloudflare.com; frame-src 'self' https://challenges.cloudflare.com; frame-ancestors 'self'");

    $host = $_SERVER['HTTP_HOST'] ?? '';
    if (strpos($host, ':') !== false) {
        $host = explode(':', $host)[0];
    }
    $isLocalOrIp = in_array($host, ['localhost', '127.0.0.1', '::1', ''], true) || filter_var($host, FILTER_VALIDATE_IP);
    if (is_https() && !$isLocalOrIp && APP_ENV === 'production') {
        header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
    }
}

// Default timezone - guarded for when settings table is not yet created
$appTimezone = 'Asia/Dhaka';
if (function_exists('setting')) {
    try {
        $stz = setting('timezone', 'Asia/Dhaka');
        if (!empty($stz)) {
            $appTimezone = $stz;
        }
    } catch (Throwable $e) {}
}
date_default_timezone_set($appTimezone);

/** Convenience helper for StorageManager */
if (!function_exists('storage')) {
    function storage(): \App\Storage\StorageManager
    {
        return \App\Storage\StorageManager::getInstance();
    }
}

