<?php
/**
 * Generic helper functions used throughout the panel.
 */
require_once __DIR__ . '/polyfills.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/FileCache.php';
require_once __DIR__ . '/RateLimiter.php';
require_once __DIR__ . '/cache_invalidation.php';
require_once __DIR__ . '/images.php';
require_once __DIR__ . '/recycle_bin.php';
require_once __DIR__ . '/product_research.php';

// ----------------------------------------------------------------
// Output / escaping
// ----------------------------------------------------------------
function e(?string $value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function url(string $path = ''): string
{
    return BASE_URL . ltrim($path, '/');
}

function admin_url(string $path = ''): string
{
    return ADMIN_URL . ltrim($path, '/');
}

/**
 * Build a full https URL for a given panel ('shop', 'admin', or 'vendor').
 * In legacy mode (no ADMIN_HOST / VENDOR_HOST or absolute panel URL configured),
 * falls back to SITE_URL plus the existing panel path.
 */
function panel_absolute_url(string $panel, string $path = ''): string
{
    $panel = strtolower(trim($panel));
    $cleanPath = ltrim($path, '/');

    $siteBase = (defined('SITE_URL') && SITE_URL) ? rtrim((string)SITE_URL, '/') : '';
    if ($siteBase === '' || !preg_match('#^https?://#i', $siteBase)) {
        $host = $_SERVER['HTTP_HOST'] ?? 'jinishpotro.store';
        $siteBase = 'https://' . $host;
    }

    if ($panel === 'admin') {
        if ($cleanPath === 'admin') {
            $cleanPath = '';
        } elseif (str_starts_with($cleanPath, 'admin/')) {
            $cleanPath = substr($cleanPath, 6);
        }

        $adminUrl = defined('ADMIN_URL') ? (string)ADMIN_URL : '';
        if ($adminUrl !== '' && preg_match('#^https?://#i', $adminUrl)) {
            $origin = rtrim($adminUrl, '/');
            if (str_starts_with(strtolower($origin), 'http://')) {
                $origin = 'https://' . substr($origin, 7);
            }
            return $origin . '/' . $cleanPath;
        }

        $adminHost = defined('ADMIN_HOST') ? trim((string)ADMIN_HOST) : '';
        if ($adminHost !== '') {
            $adminHost = preg_replace('#^https?://#i', '', $adminHost);
            $adminHost = rtrim((string)$adminHost, '/');
            return 'https://' . $adminHost . '/admin/' . $cleanPath;
        }

        return $siteBase . '/admin/' . $cleanPath;
    }

    if ($panel === 'vendor') {
        if ($cleanPath === 'seller') {
            $cleanPath = '';
        } elseif (str_starts_with($cleanPath, 'seller/')) {
            $cleanPath = substr($cleanPath, 7);
        }

        $vendorUrl = defined('VENDOR_URL') ? (string)VENDOR_URL : '';
        if ($vendorUrl !== '' && preg_match('#^https?://#i', $vendorUrl)) {
            $origin = rtrim($vendorUrl, '/');
            if (str_starts_with(strtolower($origin), 'http://')) {
                $origin = 'https://' . substr($origin, 7);
            }
            return $origin . '/' . $cleanPath;
        }

        $vendorHost = defined('VENDOR_HOST') ? trim((string)VENDOR_HOST) : '';
        if ($vendorHost !== '') {
            $vendorHost = preg_replace('#^https?://#i', '', $vendorHost);
            $vendorHost = rtrim((string)$vendorHost, '/');
            return 'https://' . $vendorHost . '/seller/' . $cleanPath;
        }

        return $siteBase . '/seller/' . $cleanPath;
    }

    return $siteBase . '/' . $cleanPath;
}

/**
 * Shortcut for building a full https URL on the admin panel's origin.
 */
function admin_absolute_url(string $path = ''): string
{
    return panel_absolute_url('admin', $path);
}

/**
 * Build a storefront URL safe to use from any panel (admin, vendor, or shop).
 * Resolves to SITE_URL when panel separation is active or running outside the shop panel,
 * while preserving relative paths in legacy single-host mode.
 */
function storefront_url(string $path = ''): string
{
    if ($path !== '' && preg_match('#^https?://#i', $path)) {
        return $path;
    }

    $basePath = defined('BASE_URL') ? (string)BASE_URL : '/';
    if ($basePath !== '/' && $path !== '' && str_starts_with($path, $basePath)) {
        $path = substr($path, strlen($basePath));
    }

    $cleanPath = ltrim($path, '/');
    $resolved = ($cleanPath !== '' && preg_match('/^[a-z0-9_\/-]+\.php(?:\?|$)/i', $cleanPath))
        ? shop_url($cleanPath)
        : url($cleanPath);

    $separated = (function_exists('panels_enforced') && panels_enforced())
        || (defined('VENDOR_HOST') && trim((string)VENDOR_HOST) !== '')
        || (function_exists('current_panel') && current_panel() !== 'shop');

    if (!$separated || preg_match('#^https?://#i', $resolved)) {
        return $resolved;
    }

    $rel = ($basePath !== '/' && str_starts_with($resolved, $basePath))
        ? substr($resolved, strlen($basePath))
        : ltrim($resolved, '/');

    return panel_absolute_url('shop', $rel);
}

/**
 * Build a storefront named route safe to call from admin/vendor panels.
 */
function storefront_route(string $name, array $params = []): string
{
    return storefront_url(route($name, $params));
}

if (!function_exists('shop_url')) {
    /**
     * Build a URL relative to the storefront (project root).
     * Acts as a backward-compatible shim mapping legacy file names to central route().
     */
    function shop_url(string $path = ''): string
    {
        if ($path === '' || $path === '/') {
            return BASE_URL;
        }

        static $legacyMap = [
            'shop.php'                => 'shop',
            'category.php'            => 'category',
            'product.php'             => 'product',
            'cart.php'                => 'cart',
            'checkout.php'            => 'checkout',
            'order_confirmation.php'  => 'order_confirmation',
            'track.php'               => 'track',
            'login.php'               => 'login',
            'register.php'            => 'register',
            'logout.php'              => 'logout',
            'forgot_password.php'     => 'forgot_password',
            'reset_password.php'      => 'reset_password',
            'verify_email.php'        => 'verify_email',
            'resend_verification.php' => 'resend_verification',
            'maintenance.php'         => 'maintenance',
            '404.php'                 => '404',
            'sitemap.php'             => 'sitemap',
        ];

        $cleanPath = ltrim($path, '/');
        $parts = explode('?', $cleanPath, 2);
        $file = $parts[0];
        $queryString = $parts[1] ?? '';

        if (isset($legacyMap[$file])) {
            $params = [];
            if ($queryString !== '') {
                parse_str($queryString, $params);
            }
            return route($legacyMap[$file], $params);
        }

        return BASE_URL . $cleanPath;
    }
}

/**
 * Route registry mapping logical names to physical file paths and clean URL patterns.
 */
function get_route_map(): array
{
    static $map = [
        'home'                => ['file' => '',                                   'pretty' => ''],
        'shop'                => ['file' => 'storefront/shop/index.php',          'pretty' => 'shop'],
        'category'            => ['file' => 'storefront/shop/category.php',       'pretty' => 'category/{slug}'],
        'product'             => ['file' => 'storefront/shop/product.php',        'pretty' => 'product/{slug}'],
        'cart'                => ['file' => 'storefront/cart/index.php',          'pretty' => 'cart'],
        'checkout'            => ['file' => 'storefront/cart/checkout.php',       'pretty' => 'checkout'],
        'order_confirmation'  => ['file' => 'storefront/cart/confirmation.php',   'pretty' => 'order/confirmation'],
        'track'               => ['file' => 'storefront/track/index.php',         'pretty' => 'track'],
        'login'               => ['file' => 'storefront/auth/login.php',          'pretty' => 'login'],
        'register'            => ['file' => 'storefront/auth/register.php',       'pretty' => 'register'],
        'logout'              => ['file' => 'storefront/auth/logout.php',         'pretty' => 'logout'],
        'forgot_password'     => ['file' => 'storefront/auth/forgot-password.php', 'pretty' => 'forgot-password'],
        'reset_password'      => ['file' => 'storefront/auth/reset-password.php',  'pretty' => 'reset-password'],
        'verify_email'        => ['file' => 'storefront/auth/verify-email.php',   'pretty' => 'verify-email'],
        'resend_verification' => ['file' => 'storefront/auth/resend-verification.php', 'pretty' => 'resend-verification'],
        'account'             => ['file' => 'account/index.php',                  'pretty' => 'account'],
        'account_orders'      => ['file' => 'account/orders.php',                 'pretty' => 'account/orders'],
        'account_order'       => ['file' => 'account/order.php',                  'pretty' => 'account/order'],
        'account_invoice'     => ['file' => 'account/invoice.php',                'pretty' => 'account/invoice'],
        'account_addresses'   => ['file' => 'account/addresses.php',              'pretty' => 'account/addresses'],
        'account_profile'     => ['file' => 'account/profile.php',                'pretty' => 'account/profile'],
        'account_security'    => ['file' => 'account/security.php',               'pretty' => 'account/security'],
        'account_wishlist'    => ['file' => 'account/wishlist.php',               'pretty' => 'account/wishlist'],
        'account_export'      => ['file' => 'account/export.php',                 'pretty' => 'account/export'],
        'account_delete'      => ['file' => 'account/delete.php',                 'pretty' => 'account/delete'],
        'page'                => ['file' => 'storefront/pages/view.php',          'pretty' => 'page/{slug}'],
        'contact'             => ['file' => 'storefront/pages/contact.php',       'pretty' => 'contact'],
        'newsletter'          => ['file' => 'storefront/pages/newsletter.php',    'pretty' => 'newsletter'],
        'sitemap'             => ['file' => 'storefront/seo/sitemap.php',         'pretty' => 'sitemap.xml'],
        'maintenance'         => ['file' => 'storefront/errors/maintenance.php',  'pretty' => 'maintenance'],
        '404'                 => ['file' => 'storefront/errors/404.php',          'pretty' => '404'],
        '500'                 => ['file' => 'storefront/errors/500.php',          'pretty' => '500'],
    ];
    return $map;
}

if (!function_exists('shared_state_enabled')) {
    function shared_state_enabled(): bool
    {
        $val = function_exists('env') ? env('SHARED_STATE', '0') : (getenv('SHARED_STATE') ?: '0');
        return $val === true || $val === '1' || strtolower((string)$val) === 'true';
    }
}

/**
 * Determine if pretty URLs are active.
 * When SHARED_STATE=1, reads exclusively from the DB `settings` table (never local file).
 */
function pretty_urls_active(bool $reset = false): bool
{
    static $active = null;
    if ($reset) {
        $active = null;
    }
    if ($active !== null) {
        return $active;
    }
    if (shared_state_enabled()) {
        if (function_exists('setting')) {
            $dbVal = setting('pretty_urls', null);
            if ($dbVal !== null) {
                $active = ((int)$dbVal === 1);
                return $active;
            }
        }
        try {
            $st = db()->prepare("SELECT `value` FROM `settings` WHERE `key_name` = 'pretty_urls' LIMIT 1");
            $st->execute();
            $val = $st->fetchColumn();
            $active = ($val !== false && (int)$val === 1);
            return $active;
        } catch (Throwable $e) {
            $active = false;
            return false;
        }
    }
    if (function_exists('setting')) {
        $dbVal = setting('pretty_urls', null);
        if ($dbVal !== null) {
            $active = ((int)$dbVal === 1);
            return $active;
        }
    }
    $active = file_exists(__DIR__ . '/../storage/pretty_urls.on');
    return $active;
}

/**
 * Central route generator.
 *
 * @param string $name Route name from get_route_map()
 * @param array $params Query / placeholder parameters
 * @return string Complete URL
 */
function route(string $name, array $params = []): string
{
    $map = get_route_map();
    if (!isset($map[$name])) {
        return url($name . (!empty($params) ? '?' . http_build_query($params) : ''));
    }

    $entry = $map[$name];
    $isPretty = pretty_urls_active();

    if ($isPretty && isset($entry['pretty'])) {
        $pattern = $entry['pretty'];
        foreach ($params as $k => $v) {
            $placeholder = '{' . $k . '}';
            if (str_contains($pattern, $placeholder)) {
                $pattern = str_replace($placeholder, rawurlencode((string)$v), $pattern);
                unset($params[$k]);
            }
        }
        $url = BASE_URL . $pattern;
        if (!empty($params)) {
            $url .= '?' . http_build_query($params);
        }
        return $url;
    }

    $file = $entry['file'];
    if ($file === '') {
        return BASE_URL . (!empty($params) ? '?' . http_build_query($params) : '');
    }

    $url = BASE_URL . $file;
    if (!empty($params)) {
        $url .= '?' . http_build_query($params);
    }
    return $url;
}

/**
 * Check if the current request matches a route name.
 */
function route_is(string $name): bool
{
    $map = get_route_map();
    if (!isset($map[$name])) {
        return false;
    }

    $entry = $map[$name];
    $targetFile = $entry['file'];

    $script = str_replace('\\', '/', $_SERVER['SCRIPT_NAME'] ?? '');
    $uriPath = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) ?: '/';

    if ($targetFile === '') {
        return ($script === BASE_URL . 'index.php' || $script === '/index.php' || (basename($script) === 'index.php' && !str_contains($script, '/shop/') && !str_contains($script, '/cart/') && !str_contains($script, '/track/') && !str_contains($script, '/account/') && !str_contains($script, '/auth/') && !str_contains($script, '/pages/') && !str_contains($script, '/errors/')));
    }

    if (str_ends_with($script, '/' . $targetFile) || (basename($script) === basename($targetFile) && str_contains($script, dirname($targetFile)))) {
        return true;
    }

    if (!empty($entry['pretty'])) {
        $cleanPattern = preg_replace('/\{[a-zA-Z0-9_]+\}/', '[^/]+', $entry['pretty']);
        $expected = rtrim(BASE_URL, '/') . '/' . ltrim($cleanPattern, '/');
        if (preg_match('#^' . preg_quote($expected, '#') . '$#', $uriPath)) {
            return true;
        }
    }

    return false;
}

/**
 * Redirect to a path or route relative to project root.
 */
function redirect(string $path, int $code = 302): void
{
    $map = get_route_map();
    if (isset($map[$path])) {
        header('Location: ' . route($path), true, $code);
        exit;
    }
    if (str_starts_with($path, 'http://') || str_starts_with($path, 'https://')) {
        header('Location: ' . $path, true, $code);
        exit;
    }
    header('Location: ' . url($path), true, $code);
    exit;
}

/** Redirect to a path relative to the admin panel (ADMIN_URL). */
function admin_redirect(string $path): void
{
    $target = (str_starts_with($path, 'http://') || str_starts_with($path, 'https://'))
        ? $path
        : admin_url($path);
    header('Location: ' . $target);
    exit;
}

// ----------------------------------------------------------------
// CSRF
// ----------------------------------------------------------------
function csrf_token(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="_csrf" value="' . e(csrf_token()) . '">';
}

function csrf_verify(?string $token = null): bool
{
    if ($token === null) {
        $token = $_POST['_csrf'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? null;
    }
    return !empty($token)
        && !empty($_SESSION['csrf_token'])
        && hash_equals($_SESSION['csrf_token'], $token);
}

function require_csrf(): void
{
    if ($_SERVER['REQUEST_METHOD'] === 'POST'
        && !csrf_verify($_POST['_csrf'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? null)) {
        http_response_code(403);
        die('Invalid CSRF token.');
    }
}

// ----------------------------------------------------------------
// Flash messages
// ----------------------------------------------------------------

if (!function_exists('ip_in_cidrs')) {
function ip_in_cidrs(string $ip, array $cidrs): bool
{
    if ($ip === '' || !filter_var($ip, FILTER_VALIDATE_IP)) {
        return false;
    }
    $ipBin = @inet_pton($ip);
    if ($ipBin === false) {
        return false;
    }
    foreach ($cidrs as $cidr) {
        $cidr = trim($cidr);
        if ($cidr === '') {
            continue;
        }
        if ($cidr === '*') {
            return true;
        }
        if (!str_contains($cidr, '/')) {
            $cidrBin = @inet_pton($cidr);
            if ($ip === $cidr || ($cidrBin !== false && $ipBin === $cidrBin)) {
                return true;
            }
            continue;
        }
        [$subnet, $bits] = explode('/', $cidr, 2);
        $subBin = @inet_pton($subnet);
        if ($subBin === false || strlen($subBin) !== strlen($ipBin)) {
            continue;
        }
        $bits = (int)$bits;
        $maxBits = strlen($ipBin) * 8;
        if ($bits < 0 || $bits > $maxBits) {
            continue;
        }
        $bytes = intdiv($bits, 8);
        $rem   = $bits % 8;
        if ($bytes > 0 && substr($ipBin, 0, $bytes) !== substr($subBin, 0, $bytes)) {
            continue;
        }
        if ($rem > 0) {
            $mask = (~((1 << (8 - $rem)) - 1)) & 0xFF;
            if ((ord($ipBin[$bytes]) & $mask) !== (ord($subBin[$bytes]) & $mask)) {
                continue;
            }
        }
        return true;
    }
    return false;
}
}

if (!function_exists('get_client_ip')) {
/**
 * Returns the client IP address, trusting proxy headers only from TRUSTED_PROXIES.
 */
function get_client_ip(): string
{
    $remote = trim((string)($_SERVER['REMOTE_ADDR'] ?? ''));
    $trustedRaw = (string)(function_exists('env') ? env('TRUSTED_PROXIES', '') : (getenv('TRUSTED_PROXIES') ?: ''));
    if ($trustedRaw === '') {
        return $remote;
    }

    $trusted = array_filter(array_map('trim', explode(',', $trustedRaw)));
    if (empty($trusted) || !ip_in_cidrs($remote, $trusted)) {
        return $remote;
    }

    if (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
        $parts = array_reverse(array_map('trim', explode(',', $_SERVER['HTTP_X_FORWARDED_FOR'])));
        foreach ($parts as $candidate) {
            if (filter_var($candidate, FILTER_VALIDATE_IP) && !ip_in_cidrs($candidate, $trusted)) {
                return $candidate;
            }
        }
    }
    if (!empty($_SERVER['HTTP_X_REAL_IP']) && filter_var(trim($_SERVER['HTTP_X_REAL_IP']), FILTER_VALIDATE_IP)) {
        return trim($_SERVER['HTTP_X_REAL_IP']);
    }
    if (!empty($_SERVER['HTTP_CLIENT_IP']) && filter_var(trim($_SERVER['HTTP_CLIENT_IP']), FILTER_VALIDATE_IP)) {
        return trim($_SERVER['HTTP_CLIENT_IP']);
    }
    return $remote;
}
}

function flash(string $type, string $message, ?string $linkUrl = null, ?string $linkLabel = null): void
{
    $_SESSION['_flash'][] = [
        'type'       => $type,
        'message'    => $message,
        'link_url'   => $linkUrl,
        'link_label' => $linkLabel,
    ];
}

function flash_with_link(string $type, string $message, string $linkUrl, string $linkLabel): void
{
    flash($type, $message, $linkUrl, $linkLabel);
}

function get_flashes(): array
{
    $messages = $_SESSION['_flash'] ?? [];
    unset($_SESSION['_flash']);
    return $messages;
}

// ----------------------------------------------------------------
// Validation
// ----------------------------------------------------------------
function input(string $key, $default = ''): string
{
    return trim((string)($_POST[$key] ?? $_GET[$key] ?? $default));
}

function old(string $key, $default = ''): string
{
    return e($_SESSION['_old'][$key] ?? $default);
}

function set_old(array $data): void
{
    $_SESSION['_old'] = $data;
}

function clear_old(): void
{
    unset($_SESSION['_old']);
}

// ----------------------------------------------------------------
// Settings (key/value table)
// ----------------------------------------------------------------
// Settings (key/value table cached at boot with 60 min TTL)
// ----------------------------------------------------------------
function &setting_cache(): array
{
    static $cache = null;
    if ($cache === null) {
        $cached = FileCache::get('settings:all');
        if (is_array($cached)) {
            $cache = $cached;
            return $cache;
        }

        $cache = [];
        try {
            $rows = db()->query('SELECT key_name, value FROM settings')->fetchAll();
            foreach ($rows as $r) {
                $cache[$r['key_name']] = $r['value'];
            }
            FileCache::set('settings:all', $cache, 3600); // 60 min TTL
        } catch (Throwable $e) {
            // Settings table may not exist yet during install.
        }
    }
    return $cache;
}

function setting(string $key, ?string $default = null): ?string
{
    $cache = &setting_cache();
    return $cache[$key] ?? $default;
}

function update_setting(string $key, string $value): void
{
    $stmt = db()->prepare(
        'INSERT INTO settings (key_name, value) VALUES (:k, :v)
         ON DUPLICATE KEY UPDATE value = VALUES(value)'
    );
    $stmt->execute([':k' => $key, ':v' => $value]);
    $cache = &setting_cache();
    $cache[$key] = $value;
    FileCache::delete('settings:all');
    if (function_exists('cache_bump')) {
        cache_bump('settings');
    }
}

/**
 * Validates and saves whitelisted settings pairs according to rules.
 */
function settings_save(array $pairs, array $rules, string $tabName = 'settings'): array
{
    $errors = [];
    $changed = [];

    foreach ($rules as $key => $rule) {
        if (!array_key_exists($key, $pairs) && ($rule['type'] ?? '') !== 'bool') {
            continue;
        }

        $raw = $pairs[$key] ?? '';
        $type = $rule['type'] ?? 'text';
        $val = null;

        switch ($type) {
            case 'bool':
                $val = (!empty($raw) && $raw !== '0') ? '1' : '0';
                break;

            case 'int':
                $num = (int)$raw;
                if (isset($rule['min']) && $num < $rule['min']) {
                    $errors[] = "Value for '{$key}' cannot be less than {$rule['min']}.";
                    continue 2;
                }
                if (isset($rule['max']) && $num > $rule['max']) {
                    $errors[] = "Value for '{$key}' cannot be greater than {$rule['max']}.";
                    continue 2;
                }
                $val = (string)$num;
                break;

            case 'decimal':
                $dec = (float)$raw;
                if (isset($rule['min']) && $dec < $rule['min']) {
                    $errors[] = "Value for '{$key}' cannot be less than {$rule['min']}.";
                    continue 2;
                }
                if (isset($rule['max']) && $dec > $rule['max']) {
                    $errors[] = "Value for '{$key}' cannot be greater than {$rule['max']}.";
                    continue 2;
                }
                $val = number_format($dec, 2, '.', '');
                break;

            case 'enum':
                $allowed = $rule['choices'] ?? [];
                if (!in_array($raw, $allowed, true)) {
                    $errors[] = "Invalid option for '{$key}'.";
                    continue 2;
                }
                $val = (string)$raw;
                break;

            case 'hex':
                $rawHex = trim((string)$raw);
                if (!preg_match('/^#[0-9a-fA-F]{3,8}$/', $rawHex)) {
                    $errors[] = "Invalid hex color format for '{$key}'. Example: #111111.";
                    continue 2;
                }
                $val = $rawHex;
                break;

            case 'email':
                $rawEmail = trim((string)$raw);
                if ($rawEmail !== '' && !filter_var($rawEmail, FILTER_VALIDATE_EMAIL)) {
                    $errors[] = "Invalid email format for '{$key}'.";
                    continue 2;
                }
                $val = $rawEmail;
                break;

            case 'url':
                $rawUrl = trim((string)$raw);
                if ($rawUrl !== '' && !filter_var($rawUrl, FILTER_VALIDATE_URL) && !str_starts_with($rawUrl, '/')) {
                    $errors[] = "Invalid URL format for '{$key}'.";
                    continue 2;
                }
                $val = $rawUrl;
                break;

            case 'text':
            default:
                $val = trim((string)$raw);
                break;
        }

        $current = setting($key, null);
        if ($current !== $val) {
            update_setting($key, $val);
            $changed[] = $key;
        }
    }

    if ($changed) {
        log_activity('settings.update', "tab: {$tabName}; changed keys: " . implode(',', $changed));
    }

    return ['ok' => empty($errors), 'errors' => $errors, 'changed' => $changed];
}

// ----------------------------------------------------------------
// Schema verification
// ----------------------------------------------------------------
/**
 * Safe schema check: checks information_schema once per request for
 * the core upgrade tables (product_variants and email_templates).
 */
function schema_ready(): bool
{
    static $ready = null;
    if ($ready !== null) {
        return $ready;
    }
    try {
        $stmt = db()->prepare(
            "SELECT COUNT(*) FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = :db AND TABLE_NAME IN ('product_variants', 'email_templates')"
        );
        $stmt->execute([':db' => DB_NAME]);
        $ready = ((int)$stmt->fetchColumn() === 2);
    } catch (Throwable $e) {
        $ready = false;
    }
    return $ready;
}

// Ensure timezone from settings is applied if loaded
$configuredTz = setting('timezone', 'Asia/Dhaka');
if (!empty($configuredTz) && date_default_timezone_get() !== $configuredTz) {
    @date_default_timezone_set($configuredTz);
}


// ----------------------------------------------------------------
// Activity log
// ----------------------------------------------------------------
function log_activity(string $action, string $description = ''): void
{
    try {
        $stmt = db()->prepare(
            'INSERT INTO activity_log (user_id, action, description, ip_address)
             VALUES (:uid, :action, :desc, :ip)'
        );
        $stmt->execute([
            ':uid'    => $_SESSION['user']['id'] ?? null,
            ':action' => $action,
            ':desc'   => $description,
            ':ip'     => $_SERVER['REMOTE_ADDR'] ?? null,
        ]);
    } catch (Throwable $e) {
        // Silent — logging must never break the request.
    }
}

// ----------------------------------------------------------------
// Misc UI helpers
// ----------------------------------------------------------------
function active_if(bool $condition, string $class = 'active'): string
{
    return $condition ? $class : '';
}

function format_date(?string $datetime, string $format = 'M j, Y H:i'): string
{
    if (empty($datetime)) return '—';
    $ts = strtotime($datetime);
    return $ts ? date($format, $ts) : e($datetime);
}

function avatar_url(?string $avatar, ?string $name = ''): string
{
    if (!empty($avatar)) {
        if (str_starts_with($avatar, 'http://') || str_starts_with($avatar, 'https://') || str_starts_with($avatar, 'data:')) {
            return $avatar;
        }

        // Try StorageManager resolution (handles files table by ID, storage_key, or provider URL)
        if (function_exists('storage')) {
            try {
                $storageUrl = storage()->getUrl($avatar);
                if (!empty($storageUrl) && !str_contains($storageUrl, 'assets/uploads/' . $avatar)) {
                    return $storageUrl;
                }
                // If storage returned a valid S3 URL or existing file URL
                if (!empty($storageUrl) && !file_exists(UPLOADS_PATH . '/' . ltrim($avatar, '/')) && str_starts_with($storageUrl, 'http')) {
                    return $storageUrl;
                }
            } catch (Throwable $e) {}
        }

        $clean = ltrim($avatar, '/');
        // 1. Direct file in UPLOADS_PATH
        if (file_exists(UPLOADS_PATH . '/' . $clean)) {
            return UPLOADS_URL . $clean;
        }
        // 2. In UPLOADS_PATH/avatars/
        if (file_exists(UPLOADS_PATH . '/avatars/' . $clean)) {
            return UPLOADS_URL . 'avatars/' . $clean;
        }
        // 3. If $avatar already has 'avatars/' prefix, check without it
        if (str_starts_with($clean, 'avatars/') && file_exists(UPLOADS_PATH . '/' . substr($clean, 8))) {
            return UPLOADS_URL . substr($clean, 8);
        }
        // 4. In-repo fallbacks
        if (file_exists(ROOT_PATH . '/assets/uploads/' . $clean)) {
            return BASE_URL . 'assets/uploads/' . $clean;
        }
        if (file_exists(ROOT_PATH . '/assets/uploads/avatars/' . $clean)) {
            return BASE_URL . 'assets/uploads/avatars/' . $clean;
        }
    }
    // Fallback: use ui-avatars.com (no key required).
    $initials = urlencode($name ? $name : 'User');
    return "https://ui-avatars.com/api/?name={$initials}&background=4f46e5&color=fff&size=128";
}

// ----------------------------------------------------------------
// E-commerce helpers
// ----------------------------------------------------------------

/** Convert a string to a URL-safe slug. */
function slugify(string $text): string
{
    $text = preg_replace('~[^\pL\d]+~u', '-', $text);
    $text = iconv('utf-8', 'us-ascii//TRANSLIT//IGNORE', $text) ?: $text;
    $text = preg_replace('~[^-\w]+~', '', $text);
    $text = strtolower(trim($text, '-'));
    $text = preg_replace('~-+~', '-', $text);
    return $text ?: 'n-a';
}

/** Make a slug unique within a table by appending -1, -2, ... if needed. */
function unique_slug(string $base, string $table, int $excludeId = 0): string
{
    $slug = $base;
    $i    = 1;
    $sql  = "SELECT id FROM `$table` WHERE slug = :s AND id <> :id LIMIT 1";
    while (true) {
        $stmt = db()->prepare($sql);
        $stmt->execute([':s' => $slug, ':id' => $excludeId]);
        if (!$stmt->fetch()) return $slug;
        $slug = $base . '-' . (++$i);
    }
}

/** Format a numeric price using the configured currency symbol. */
function price(?float $amount): string
{
    $symbol = setting('currency_symbol', '$');
    if ($amount === null) return '—';
    return $symbol . number_format((float)$amount, 2);
}

/** Alias for price() */
function format_price($amount): string
{
    return price($amount !== null ? (float)$amount : null);
}

/**
 * Translate an uploaded-file error code into a human-readable message.
 * See https://www.php.net/manual/en/features.file-upload.errors.php
 */
function upload_error_message(int $code): string
{
    switch ($code) {
        case UPLOAD_ERR_OK:         return '';
        case UPLOAD_ERR_INI_SIZE:   return 'File is larger than the server allows (upload_max_filesize).';
        case UPLOAD_ERR_FORM_SIZE:  return 'File is larger than the form allows.';
        case UPLOAD_ERR_PARTIAL:    return 'File was only partially uploaded — please retry.';
        case UPLOAD_ERR_NO_FILE:    return 'No file was selected.';
        case UPLOAD_ERR_NO_TMP_DIR: return 'Server is missing a temporary upload folder.';
        case UPLOAD_ERR_CANT_WRITE: return 'Server could not write the file to disk.';
        case UPLOAD_ERR_EXTENSION:  return 'A PHP extension blocked the upload.';
    }
    return 'Unknown upload error.';
}

/** Return URL to product image (or a placeholder), with support for pre-generated responsive WebP variants and S3/StorageManager. */
function product_image_url(?string $image, string $size = 'full', ?int $productId = null): string
{
    if (!empty($image)) {
        if (str_starts_with($image, 'http://') || str_starts_with($image, 'https://') || str_starts_with($image, 'data:')) {
            if (function_exists('is_https') && is_https() && str_starts_with($image, 'http://')) {
                $image = 'https://' . substr($image, 7);
            }
            return $image;
        }

        // 1. Try StorageManager resolution (files table lookup by ID, storage_key, or S3 public/signed URL)
        if (function_exists('storage')) {
            try {
                $storageUrl = storage()->getUrl($image, ['size' => $size]);
                if (!empty($storageUrl) && !str_contains($storageUrl, 'assets/uploads/' . $image)) {
                    if (function_exists('is_https') && is_https() && str_starts_with($storageUrl, 'http://')) {
                        $storageUrl = 'https://' . substr($storageUrl, 7);
                    }
                    return $storageUrl;
                }
                // If storage returned a valid URL and local file doesn't exist, use storage URL
                if (!empty($storageUrl) && str_starts_with($storageUrl, 'http') && !file_exists(UPLOADS_PATH . '/products/' . ltrim($image, '/'))) {
                    if (function_exists('is_https') && is_https() && str_starts_with($storageUrl, 'http://')) {
                        $storageUrl = 'https://' . substr($storageUrl, 7);
                    }
                    return $storageUrl;
                }
            } catch (Throwable $e) {}
        }

        $clean = ltrim($image, '/');

        // Check if pre-generated responsive variant exists when a specific size is requested
        if ($size !== 'full') {
            $baseName = pathinfo($clean, PATHINFO_FILENAME);
            // 1. Check /uploads/products/{productId}/{size}_{baseName}.webp
            if ($productId !== null && file_exists(UPLOADS_PATH . '/products/' . $productId . '/' . $size . '_' . $baseName . '.webp')) {
                return UPLOADS_URL . 'products/' . $productId . '/' . $size . '_' . $baseName . '.webp';
            }
            // 2. Check /uploads/products/{size}_{baseName}.webp
            if (file_exists(UPLOADS_PATH . '/products/' . $size . '_' . $baseName . '.webp')) {
                return UPLOADS_URL . 'products/' . $size . '_' . $baseName . '.webp';
            }
        }

        // 1. In UPLOADS_PATH/products/
        if (file_exists(UPLOADS_PATH . '/products/' . $clean)) {
            return UPLOADS_URL . 'products/' . $clean;
        }
        // 2. Direct in UPLOADS_PATH
        if (file_exists(UPLOADS_PATH . '/' . $clean)) {
            return UPLOADS_URL . $clean;
        }
        // 3. Fallback in ROOT_PATH/assets/uploads/products/
        if (file_exists(ROOT_PATH . '/assets/uploads/products/' . $clean)) {
            return BASE_URL . 'assets/uploads/products/' . $clean;
        }
        // 4. Fallback in ROOT_PATH/assets/uploads/
        if (file_exists(ROOT_PATH . '/assets/uploads/' . $clean)) {
            return BASE_URL . 'assets/uploads/' . $clean;
        }
    }
    // Clean, subtle editorial placeholder SVG
    return 'data:image/svg+xml;utf8,' . rawurlencode(
        '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 200 250" width="200" height="250">' .
        '<rect width="200" height="250" fill="#f4f4f5"/>' .
        '<path d="M70 105 L130 105 L125 160 L75 160 Z" fill="none" stroke="#d4d4d8" stroke-width="2.5" stroke-linejoin="round"/>' .
        '<path d="M85 105 C85 90 115 90 115 105" fill="none" stroke="#d4d4d8" stroke-width="2.5"/>' .
        '</svg>'
    );
}

/**
 * Build a srcset from the stored variants of an image, e.g. ['thumbnail' => 300, 'card' => 600].
 * Returns '' when the variants do not exist, so callers fall back to the plain src.
 */
function image_variant_srcset(?string $image, array $widths): string
{
    if (empty($image) || preg_match('#^(?:https?:|data:)#', $image) || !function_exists('storage')) {
        return '';
    }
    try {
        $original = storage()->getUrl($image);
        $parts = [];
        foreach ($widths as $size => $width) {
            $variantUrl = storage()->getUrl($image, ['size' => $size]);
            if ($variantUrl !== '' && $variantUrl !== $original) {
                $parts[] = str_replace([' ', ','], ['%20', '%2C'], $variantUrl) . ' ' . (int)$width . 'w';
            }
        }
        return implode(', ', $parts);
    } catch (Throwable $e) {
        return '';
    }
}

/** Return URL to store logo (or null if none exists), optionally as a smaller stored variant. */
function store_logo_url(?string $logo = null, ?string $size = null): ?string
{
    $logo = $logo ?? (function_exists('setting') ? setting('store_logo') : null);
    if (empty($logo)) return null;
    if (str_starts_with($logo, 'http://') || str_starts_with($logo, 'https://')) {
        return $logo;
    }
    if (function_exists('storage')) {
        try {
            $storageUrl = storage()->getUrl($logo, $size !== null ? ['size' => $size] : []);
            $isVariant  = $size !== null && $storageUrl !== '' && $storageUrl !== storage()->getUrl($logo);
            if (!empty($storageUrl) && ($isVariant || str_starts_with($storageUrl, 'http'))) {
                return $storageUrl;
            }
        } catch (Throwable $e) {}
    }
    $clean = ltrim($logo, '/');
    if (file_exists(UPLOADS_PATH . '/branding/' . $clean)) {
        return UPLOADS_URL . 'branding/' . $clean;
    }
    if (file_exists(UPLOADS_PATH . '/store/' . $clean)) {
        return UPLOADS_URL . 'store/' . $clean;
    }
    if (file_exists(UPLOADS_PATH . '/' . $clean)) {
        return UPLOADS_URL . $clean;
    }
    if (file_exists(ROOT_PATH . '/assets/uploads/branding/' . $clean)) {
        return BASE_URL . 'assets/uploads/branding/' . $clean;
    }
    if (file_exists(ROOT_PATH . '/assets/uploads/store/' . $clean)) {
        return BASE_URL . 'assets/uploads/store/' . $clean;
    }
    if (file_exists(ROOT_PATH . '/assets/uploads/' . $clean)) {
        return BASE_URL . 'assets/uploads/' . $clean;
    }
    return null;
}

/** Return URL for uploaded file (fallback helper). */
function upload_url(?string $path = ''): string
{
    if (empty($path)) return '';
    if (str_starts_with($path, 'http://') || str_starts_with($path, 'https://')) {
        return $path;
    }
    if (function_exists('storage')) {
        try {
            $storageUrl = storage()->getUrl($path);
            if (!empty($storageUrl) && str_starts_with($storageUrl, 'http')) {
                return $storageUrl;
            }
        } catch (Throwable $e) {}
    }
    $clean = ltrim($path, '/');
    if (defined('UPLOADS_URL')) {
        return UPLOADS_URL . $clean;
    }
    return base_url('assets/uploads/' . $clean);
}

/** Convert standard color name to hex code. */
function color_name_to_hex(?string $name): ?string
{
    if (empty($name)) return null;
    $clean = strtolower(trim($name));
    if (str_starts_with($clean, '#')) return $clean;
    $palette = [
        'black'          => '#000000',
        'white'          => '#ffffff',
        'red'            => '#ef4444',
        'blue'           => '#3b82f6',
        'navy'           => '#1e3a8a',
        'green'          => '#10b981',
        'dark green'     => '#065f46',
        'yellow'         => '#eab308',
        'orange'         => '#f97316',
        'purple'         => '#a855f7',
        'pink'           => '#ec4899',
        'rose gold'      => '#fb7185',
        'gray'           => '#6b7280',
        'grey'           => '#6b7280',
        'silver'         => '#e2e8f0',
        'gold'           => '#eab308',
        'brown'          => '#78350f',
        'beige'          => '#f5f5dc',
        'teal'           => '#14b8a6',
        'cyan'           => '#06b6d4',
        'violet'         => '#8b5cf6',
        'lavender'       => '#c084fc',
        'midnight green' => '#14532d',
        'space gray'     => '#4b5563',
        'graphite'       => '#374151',
        'sierra blue'    => '#93c5fd',
        'deep purple'    => '#581c87',
        'starlight'      => '#fafaf9',
    ];
    if (isset($palette[$clean])) return $palette[$clean];
    foreach ($palette as $k => $hex) {
        if (str_contains($clean, $k)) return $hex;
    }
    return '#3b82f6';
}

/** Return URL to store favicon (or null if none exists). */
function store_favicon_url(?string $fav = null): ?string
{
    $fav = $fav ?? (function_exists('setting') ? setting('store_favicon') : null);
    if (empty($fav)) return null;
    if (str_starts_with($fav, 'http://') || str_starts_with($fav, 'https://')) {
        return $fav;
    }
    if (function_exists('storage')) {
        try {
            $storageUrl = storage()->getUrl($fav);
            if (!empty($storageUrl) && str_starts_with($storageUrl, 'http')) {
                return $storageUrl;
            }
        } catch (Throwable $e) {}
    }
    $clean = ltrim($fav, '/');
    if (file_exists(UPLOADS_PATH . '/branding/' . $clean)) {
        return UPLOADS_URL . 'branding/' . $clean;
    }
    if (file_exists(UPLOADS_PATH . '/' . $clean)) {
        return UPLOADS_URL . $clean;
    }
    if (file_exists(ROOT_PATH . '/assets/uploads/branding/' . $clean)) {
        return BASE_URL . 'assets/uploads/branding/' . $clean;
    }
    if (file_exists(ROOT_PATH . '/assets/uploads/' . $clean)) {
        return BASE_URL . 'assets/uploads/' . $clean;
    }
    return null;
}

/** Where a banner's text and button can sit, as value => label. */
function banner_text_positions(): array
{
    return [
        'top-left'    => 'Top left',    'top-center'    => 'Top centre',    'top-right'    => 'Top right',
        'middle-left' => 'Middle left', 'middle-center' => 'Middle centre', 'middle-right' => 'Middle right',
        'bottom-left' => 'Bottom left', 'bottom-center' => 'Bottom centre', 'bottom-right' => 'Bottom right',
    ];
}

/**
 * Text position of a banner on 'desktop' or 'mobile'. Banners without a saved choice use the middle
 * left, except the hero on phones, where the top left keeps the text off the photo's subject.
 */
function banner_text_position(array $banner, string $device): string
{
    $saved = $banner['text_pos_' . $device] ?? null;
    if (is_string($saved) && isset(banner_text_positions()[$saved])) {
        return $saved;
    }
    return ($device === 'mobile' && ($banner['placement'] ?? '') === 'hero') ? 'top-left' : 'middle-left';
}

/** Return URL to banner image (or null if none exists). */
function banner_image_url(?string $image): ?string
{
    if (empty($image)) return null;
    if (str_starts_with($image, 'http://') || str_starts_with($image, 'https://')) {
        return $image;
    }
    if (function_exists('storage')) {
        try {
            $storageUrl = storage()->getUrl($image);
            if (!empty($storageUrl) && str_starts_with($storageUrl, 'http')) {
                return $storageUrl;
            }
        } catch (Throwable $e) {}
    }
    $clean = ltrim($image, '/');
    if (file_exists(UPLOADS_PATH . '/banners/' . $clean)) {
        return UPLOADS_URL . 'banners/' . $clean;
    }
    if (file_exists(UPLOADS_PATH . '/' . $clean)) {
        return UPLOADS_URL . $clean;
    }
    if (file_exists(ROOT_PATH . '/assets/uploads/banners/' . $clean)) {
        return BASE_URL . 'assets/uploads/banners/' . $clean;
    }
    if (file_exists(ROOT_PATH . '/assets/uploads/' . $clean)) {
        return BASE_URL . 'assets/uploads/' . $clean;
    }
    return null;
}

/** Return clean SVG placeholder for categories when no image is uploaded. */
function category_placeholder_url(): string
{
    return 'data:image/svg+xml;utf8,' . rawurlencode(
        '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 600 450" width="600" height="450">' .
        '<defs><linearGradient id="cbg" x1="0%" y1="0%" x2="100%" y2="100%"><stop offset="0%" stop-color="#f8fafc"/><stop offset="100%" stop-color="#e2e8f0"/></linearGradient></defs>' .
        '<rect width="600" height="450" fill="url(#cbg)"/>' .
        '<circle cx="300" cy="190" r="44" fill="#ffffff" stroke="#cbd5e1" stroke-width="2"/>' .
        '<path d="M280 190 L320 190 M300 170 L300 210" stroke="#64748b" stroke-width="2.5" stroke-linecap="round"/>' .
        '<text x="300" y="270" text-anchor="middle" fill="#64748b" font-family="-apple-system,BlinkMacSystemFont,Segoe UI,Roboto,sans-serif" font-size="13" font-weight="700" letter-spacing="3">COLLECTION</text>' .
        '</svg>'
    );
}

/** Return URL to category image (or clean SVG placeholder if none exists). */
function category_image_url(?string $image): string
{
    if (!empty($image)) {
        if (str_starts_with($image, 'http://') || str_starts_with($image, 'https://') || str_starts_with($image, 'data:')) {
            return $image;
        }
        if (function_exists('storage')) {
            try {
                $storageUrl = storage()->getUrl($image);
                if (!empty($storageUrl) && str_starts_with($storageUrl, 'http')) {
                    return $storageUrl;
                }
            } catch (Throwable $e) {}
        }
        $clean = ltrim($image, '/');
        if (file_exists(UPLOADS_PATH . '/categories/' . $clean)) {
            return UPLOADS_URL . 'categories/' . $clean;
        }
        if (file_exists(UPLOADS_PATH . '/' . $clean)) {
            return UPLOADS_URL . $clean;
        }
        if (file_exists(ROOT_PATH . '/assets/uploads/categories/' . $clean)) {
            return BASE_URL . 'assets/uploads/categories/' . $clean;
        }
        if (file_exists(ROOT_PATH . '/assets/uploads/' . $clean)) {
            return BASE_URL . 'assets/uploads/' . $clean;
        }
    }
    return category_placeholder_url();
}

/**
 * Render an inline SVG icon referencing the central SVG sprite.
 */
function icon(string $name, string $class = '', string $title = ''): string
{
    $safeName = preg_replace('/[^a-z0-9_-]/i', '', $name);
    $cls = trim('i ' . $class);
    $spriteUrl = url('assets/img/icons.svg');
    
    $titleHtml = '';
    $aria = 'aria-hidden="true"';
    if ($title !== '') {
        $aria = 'role="img" aria-label="' . e($title) . '"';
        $titleHtml = '<title>' . e($title) . '</title>';
    }

    return '<svg class="' . e($cls) . '" ' . $aria . '>' . $titleHtml . '<use href="' . e($spriteUrl) . '#' . $safeName . '"></use></svg>';
}

/**
 * Calculate pagination window of pages to display (default up to 15 pages).
 * Returns array of elements: integers for page numbers, or string '...' for ellipsis.
 */
function pagination_window(int $currentPage, int $totalPages, int $maxOptions = 15): array
{
    if ($totalPages <= 1) {
        return [];
    }

    if ($totalPages <= $maxOptions) {
        return range(1, $totalPages);
    }

    $half = (int)floor($maxOptions / 2);
    $start = max(1, $currentPage - $half);
    $end = min($totalPages, $start + $maxOptions - 1);

    if ($end - $start + 1 < $maxOptions) {
        $start = max(1, $end - $maxOptions + 1);
    }

    $pages = [];
    if ($start > 1) {
        $pages[] = 1;
        if ($start > 2) {
            $pages[] = '...';
        }
    }

    for ($i = $start; $i <= $end; $i++) {
        if (!in_array($i, $pages, true)) {
            $pages[] = $i;
        }
    }

    if ($end < $totalPages) {
        if ($end < $totalPages - 1) {
            $pages[] = '...';
        }
        $pages[] = $totalPages;
    }

    return $pages;
}

/**
 * Render Bootstrap pagination HTML with 1-15 windowed page options.
 */
function render_admin_pagination(int $currentPage, int $totalPages, array $queryParams = [], int $maxOptions = 15, string $pageParam = 'page'): string
{
    if ($totalPages <= 1) {
        return '';
    }

    $window = pagination_window($currentPage, $totalPages, $maxOptions);
    $html = '<nav aria-label="Table pagination"><ul class="pagination pagination-sm justify-content-center mb-0">';

    // First & Prev buttons
    if ($currentPage > 1) {
        $firstUrl = '?' . http_build_query(array_merge($queryParams, [$pageParam => 1]));
        $html .= '<li class="page-item"><a class="page-link" href="' . e($firstUrl) . '" title="First Page">&laquo;&laquo;</a></li>';
        $prevUrl = '?' . http_build_query(array_merge($queryParams, [$pageParam => $currentPage - 1]));
        $html .= '<li class="page-item"><a class="page-link" href="' . e($prevUrl) . '">&laquo; Prev</a></li>';
    } else {
        $html .= '<li class="page-item disabled"><span class="page-link">&laquo;&laquo;</span></li>';
        $html .= '<li class="page-item disabled"><span class="page-link">&laquo; Prev</span></li>';
    }

    foreach ($window as $item) {
        if ($item === '...') {
            $html .= '<li class="page-item disabled"><span class="page-link">&hellip;</span></li>';
        } elseif ((int)$item === $currentPage) {
            $html .= '<li class="page-item active" aria-current="page"><span class="page-link">' . (int)$item . '</span></li>';
        } else {
            $url = '?' . http_build_query(array_merge($queryParams, [$pageParam => (int)$item]));
            $html .= '<li class="page-item"><a class="page-link" href="' . e($url) . '">' . (int)$item . '</a></li>';
        }
    }

    // Next & Last buttons
    if ($currentPage < $totalPages) {
        $nextUrl = '?' . http_build_query(array_merge($queryParams, [$pageParam => $currentPage + 1]));
        $html .= '<li class="page-item"><a class="page-link" href="' . e($nextUrl) . '">Next &raquo;</a></li>';
        $lastUrl = '?' . http_build_query(array_merge($queryParams, [$pageParam => $totalPages]));
        $html .= '<li class="page-item"><a class="page-link" href="' . e($lastUrl) . '" title="Last Page">&raquo;&raquo;</a></li>';
    } else {
        $html .= '<li class="page-item disabled"><span class="page-link">Next &raquo;</span></li>';
        $html .= '<li class="page-item disabled"><span class="page-link">&raquo;&raquo;</span></li>';
    }

    $html .= '</ul></nav>';
    return $html;
}

/**
 * Render storefront editorial pagination HTML with 1-15 windowed page options.
 */
function render_editorial_pagination(int $currentPage, int $totalPages, array $queryParams = [], int $maxOptions = 15, string $pageParam = 'page'): string
{
    if ($totalPages <= 1) {
        return '';
    }

    $window = pagination_window($currentPage, $totalPages, $maxOptions);
    $html = '<nav aria-label="Page navigation"><ul class="editorial-pagination">';

    // Previous Button
    $leftIcon = function_exists('icon') ? icon('chevron-left') : '&lsaquo;';
    if ($currentPage > 1) {
        $prevUrl = '?' . http_build_query(array_merge($queryParams, [$pageParam => $currentPage - 1]));
        $html .= '<li class="pagination-prev"><a href="' . e($prevUrl) . '" aria-label="Previous page">' . $leftIcon . '</a></li>';
    } else {
        $html .= '<li class="pagination-prev disabled"><span class="is-disabled" aria-hidden="true">' . $leftIcon . '</span></li>';
    }

    foreach ($window as $item) {
        if ($item === '...') {
            $html .= '<li class="pagination-ellipsis"><span class="border-0">&hellip;</span></li>';
        } elseif ((int)$item === $currentPage) {
            $html .= '<li class="active"><span aria-current="page">' . (int)$item . '</span></li>';
        } else {
            $url = '?' . http_build_query(array_merge($queryParams, [$pageParam => (int)$item]));
            $html .= '<li><a href="' . e($url) . '">' . (int)$item . '</a></li>';
        }
    }

    // Next Button
    $rightIcon = function_exists('icon') ? icon('chevron-right') : '&rsaquo;';
    if ($currentPage < $totalPages) {
        $nextUrl = '?' . http_build_query(array_merge($queryParams, [$pageParam => $currentPage + 1]));
        $html .= '<li class="pagination-next"><a href="' . e($nextUrl) . '" aria-label="Next page">' . $rightIcon . '</a></li>';
    } else {
        $html .= '<li class="pagination-next disabled"><span class="is-disabled" aria-hidden="true">' . $rightIcon . '</span></li>';
    }

    $html .= '</ul></nav>';
    return $html;
}

/**
 * Render storefront Cozastore pagination HTML with circular numbers.
 */
function render_coza_pagination(int $currentPage, int $totalPages, array $queryParams = [], int $maxOptions = 10, string $pageParam = 'page'): string
{
    if ($totalPages <= 1) {
        return '';
    }

    $window = pagination_window($currentPage, $totalPages, $maxOptions);
    $html = '<div class="flex-c-m flex-w w-full p-t-38 m-lr--7" aria-label="Page navigation">';

    if ($currentPage > 1) {
        $prevUrl = '?' . http_build_query(array_merge($queryParams, [$pageParam => $currentPage - 1]));
        $html .= '<a href="' . htmlspecialchars($prevUrl, ENT_QUOTES, 'UTF-8') . '" class="flex-c-m how-pagination1 trans-04 m-all-7" aria-label="Previous page"><i class="zmdi zmdi-chevron-left"></i></a>';
    }

    foreach ($window as $item) {
        if ($item === '...') {
            $html .= '<span class="flex-c-m stext-106 cl6 m-all-7">&hellip;</span>';
        } elseif ((int)$item === $currentPage) {
            $html .= '<span class="flex-c-m how-pagination1 trans-04 m-all-7 active-pagination1" aria-current="page">' . (int)$item . '</span>';
        } else {
            $url = '?' . http_build_query(array_merge($queryParams, [$pageParam => (int)$item]));
            $html .= '<a href="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '" class="flex-c-m how-pagination1 trans-04 m-all-7">' . (int)$item . '</a>';
        }
    }

    if ($currentPage < $totalPages) {
        $nextUrl = '?' . http_build_query(array_merge($queryParams, [$pageParam => $currentPage + 1]));
        $html .= '<a href="' . htmlspecialchars($nextUrl, ENT_QUOTES, 'UTF-8') . '" class="flex-c-m how-pagination1 trans-04 m-all-7" aria-label="Next page"><i class="zmdi zmdi-chevron-right"></i></a>';
    }

    $html .= '</div>';
    return $html;
}

/**
 * Ensure custom homepage product grid tables exist (self-healing).
 */
function homepage_sections_ensure_tables(): void
{
    static $checked = false;
    if ($checked) {
        return;
    }
    $checked = true;
    try {
        $pdo = db();
        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS `homepage_sections` (
                `id` INT AUTO_INCREMENT PRIMARY KEY,
                `title` VARCHAR(120) NOT NULL,
                `subtitle` VARCHAR(255) NULL DEFAULT NULL,
                `slug` VARCHAR(120) NOT NULL UNIQUE,
                `max_items` INT NOT NULL DEFAULT 8,
                `sort_order` INT NOT NULL DEFAULT 0,
                `is_active` TINYINT(1) NOT NULL DEFAULT 1,
                `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS `homepage_section_products` (
                `section_id` INT NOT NULL,
                `product_id` INT NOT NULL,
                `sort_order` INT NOT NULL DEFAULT 0,
                PRIMARY KEY (`section_id`, `product_id`),
                KEY `idx_hsp_product` (`product_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
    } catch (Throwable $e) {
        // Ignore on read-only / restricted contexts
    }
}

/**
 * Fetch custom homepage product grids.
 */
function homepage_sections_get(bool $activeOnly = false): array
{
    try {
        homepage_sections_ensure_tables();
        $where = $activeOnly ? 'WHERE hs.is_active = 1' : '';
        return db()->query(
            "SELECT hs.*, COUNT(hsp.product_id) AS product_count
             FROM homepage_sections hs
             LEFT JOIN homepage_section_products hsp ON hsp.section_id = hs.id
             {$where}
             GROUP BY hs.id
             ORDER BY hs.sort_order ASC, hs.id ASC"
        )->fetchAll() ?: [];
    } catch (Throwable $e) {
        return [];
    }
}

/**
 * Fetch custom homepage section IDs assigned to a product.
 */
function homepage_product_section_ids(int $productId): array
{
    if ($productId <= 0) {
        return [];
    }
    try {
        homepage_sections_ensure_tables();
        $stmt = db()->prepare("SELECT section_id FROM homepage_section_products WHERE product_id = :pid");
        $stmt->execute([':pid' => $productId]);
        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []);
    } catch (Throwable $e) {
        return [];
    }
}

/**
 * Sync custom homepage section assignments for a product.
 */
function homepage_product_sync_sections(int $productId, array $sectionIds): void
{
    if ($productId <= 0) {
        return;
    }
    try {
        homepage_sections_ensure_tables();
        $pdo = db();
        $pdo->prepare("DELETE FROM homepage_section_products WHERE product_id = :pid")
            ->execute([':pid' => $productId]);

        $cleanIds = [];
        foreach ($sectionIds as $sid) {
            $sid = (int)$sid;
            if ($sid > 0) {
                $cleanIds[$sid] = $sid;
            }
        }
        if ($cleanIds) {
            $validStmt = $pdo->query("SELECT id FROM homepage_sections")->fetchAll(PDO::FETCH_COLUMN) ?: [];
            $validMap  = array_flip(array_map('intval', $validStmt));
            $ins = $pdo->prepare("INSERT IGNORE INTO homepage_section_products (section_id, product_id, sort_order) VALUES (:sid, :pid, 0)");
            foreach ($cleanIds as $sid) {
                if (isset($validMap[$sid])) {
                    $ins->execute([':sid' => $sid, ':pid' => $productId]);
                }
            }
        }
    } catch (Throwable $e) {
        // Non-fatal
    }
}

/**
 * Record a cron job execution heartbeat.
 * In shared-state mode (SHARED_STATE=1), writes to Redis 'state' and/or DB `settings`
 * rather than relying on container-local storage/cron_heartbeats.json.
 */
function cron_record_heartbeat(string $jobName, string $status = 'ok', string $note = ''): void
{
    $entry = [
        'last_run_at' => date('Y-m-d H:i:s'),
        'last_run_ts' => time(),
        'status'      => $status,
        'note'        => $note,
    ];

    if (shared_state_enabled()) {
        $persisted = false;
        if (class_exists('ConnectionManager')) {
            $client = ConnectionManager::get('state');
            if ($client !== null) {
                try {
                    $hKey = ConnectionManager::prefix() . '{cron}:heartbeats';
                    $client->hset($hKey, $jobName, json_encode($entry, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
                    $client->expire($hKey, 604800);
                    $persisted = true;
                } catch (Throwable $e) {
                    ConnectionManager::tripBreaker('state', $e->getMessage());
                }
            }
        }
        try {
            $safeJob = preg_replace('/[^a-zA-Z0-9_.-]/', '_', $jobName);
            $stmt = db()->prepare(
                "INSERT INTO `settings` (`key_name`, `value`) VALUES (:k, :v)
                 ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)"
            );
            $stmt->execute([
                ':k' => 'cron_hb_' . $safeJob,
                ':v' => json_encode($entry, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ]);
            $persisted = true;
        } catch (Throwable $e) {
            // Fall through to file fallback only if both Redis and DB failed
        }
        if ($persisted) {
            return;
        }
    }

    try {
        $dir = defined('ROOT_PATH') ? ROOT_PATH . '/storage' : dirname(__DIR__) . '/storage';
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $file = $dir . '/cron_heartbeats.json';
        $data = [];
        if (file_exists($file)) {
            $raw = @file_get_contents($file);
            if ($raw) {
                $data = json_decode($raw, true) ?: [];
            }
        }
        $data[$jobName] = $entry;
        @file_put_contents($file, json_encode($data, JSON_PRETTY_PRINT), LOCK_EX);
    } catch (Throwable $e) {
        // Non-fatal
    }
}

/**
 * Read recorded cron job heartbeats (Redis/DB in SHARED_STATE=1 mode, JSON file otherwise).
 */
function cron_get_heartbeats(): array
{
    if (shared_state_enabled()) {
        $out = [];
        if (class_exists('ConnectionManager')) {
            $client = ConnectionManager::get('state');
            if ($client !== null) {
                try {
                    $hKey = ConnectionManager::prefix() . '{cron}:heartbeats';
                    $all = $client->hgetall($hKey);
                    if (is_array($all)) {
                        foreach ($all as $job => $json) {
                            $decoded = json_decode((string)$json, true);
                            if (is_array($decoded)) {
                                $out[(string)$job] = $decoded;
                            }
                        }
                    }
                } catch (Throwable $e) {
                    ConnectionManager::tripBreaker('state', $e->getMessage());
                }
            }
        }
        try {
            $stmt = db()->query("SELECT `key_name`, `value` FROM `settings` WHERE `key_name` LIKE 'cron_hb_%'");
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $job = substr((string)$row['key_name'], 8);
                if (!isset($out[$job])) {
                    $decoded = json_decode((string)$row['value'], true);
                    if (is_array($decoded)) {
                        $out[$job] = $decoded;
                    }
                }
            }
        } catch (Throwable $e) {}
        if (!empty($out)) {
            return $out;
        }
    }

    $dir = defined('ROOT_PATH') ? ROOT_PATH . '/storage' : dirname(__DIR__) . '/storage';
    $file = $dir . '/cron_heartbeats.json';
    if (!is_file($file)) {
        return [];
    }
    $raw = @file_get_contents($file);
    $decoded = $raw ? json_decode($raw, true) : null;
    return is_array($decoded) ? $decoded : [];
}

/**
 * Self-healing schema check for internal testing identity & unit economics columns on products.
 */
function product_validation_ensure_columns(): void
{
    static $checked = false;
    if ($checked) {
        return;
    }
    $checked = true;
    try {
        $pdo  = db();
        $cols = $pdo->query("SHOW COLUMNS FROM `products`")->fetchAll(PDO::FETCH_COLUMN) ?: [];
        $adds = [
            'testing_code'        => "ALTER TABLE `products` ADD COLUMN `testing_code` VARCHAR(64) NULL DEFAULT NULL AFTER `sku`",
            'testing_status'      => "ALTER TABLE `products` ADD COLUMN `testing_status` VARCHAR(24) NOT NULL DEFAULT 'testing' AFTER `testing_code`",
            'cost_rmb'            => "ALTER TABLE `products` ADD COLUMN `cost_rmb` DECIMAL(10,2) NULL DEFAULT NULL AFTER `sale_price`",
            'rmb_exchange_rate'   => "ALTER TABLE `products` ADD COLUMN `rmb_exchange_rate` DECIMAL(8,4) NULL DEFAULT NULL AFTER `cost_rmb`",
            'cost_bdt'            => "ALTER TABLE `products` ADD COLUMN `cost_bdt` DECIMAL(10,2) NULL DEFAULT NULL AFTER `rmb_exchange_rate`",
            'freight_customs_bdt' => "ALTER TABLE `products` ADD COLUMN `freight_customs_bdt` DECIMAL(10,2) NOT NULL DEFAULT 0.00 AFTER `cost_bdt`",
        ];
        foreach ($adds as $col => $sql) {
            if (!in_array($col, $cols, true)) {
                $pdo->exec($sql);
            }
        }
        $idxStmt = $pdo->query("SHOW INDEX FROM `products` WHERE Key_name = 'idx_products_testing_code'");
        if (!$idxStmt || !$idxStmt->fetch()) {
            $pdo->exec("CREATE INDEX `idx_products_testing_code` ON `products` (`testing_code`)");
        }
    } catch (Throwable $e) {
        // Non-fatal
    }
}

/**
 * Allowed internal testing status labels.
 */
function product_validation_statuses(): array
{
    return [
        'candidate' => ['label' => 'Candidate', 'badge' => 'text-bg-secondary'],
        'testing'   => ['label' => 'Testing',   'badge' => 'text-bg-info'],
        'validated' => ['label' => 'Validated', 'badge' => 'text-bg-primary'],
        'winner'    => ['label' => 'Winner',    'badge' => 'text-bg-success'],
        'dropped'   => ['label' => 'Dropped',   'badge' => 'text-bg-danger'],
    ];
}

/**
 * Generate a unique internal testing identity code (e.g. TST-261130-A1B2).
 */
function product_generate_testing_code(?int $productId = null): string
{
    if ($productId !== null && $productId > 0) {
        return 'TST-' . str_pad((string)$productId, 5, '0', STR_PAD_LEFT);
    }
    return 'TST-' . date('ymd') . '-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 4));
}

/**
 * Compute per-unit economics (BDT) for a product row.
 */
function product_unit_economics(array $p): array
{
    $defaultRate = (float)(function_exists('setting') ? setting('sourcing_rmb_bdt_rate', '16.50') : '16.50');
    if ($defaultRate <= 0) {
        $defaultRate = 16.50;
    }

    $costRmb = isset($p['cost_rmb']) && $p['cost_rmb'] !== null && $p['cost_rmb'] !== ''
        ? (float)$p['cost_rmb']
        : null;
    $rate = isset($p['rmb_exchange_rate']) && $p['rmb_exchange_rate'] !== null && (float)$p['rmb_exchange_rate'] > 0
        ? (float)$p['rmb_exchange_rate']
        : $defaultRate;

    $costBdt = isset($p['cost_bdt']) && $p['cost_bdt'] !== null && $p['cost_bdt'] !== ''
        ? (float)$p['cost_bdt']
        : ($costRmb !== null ? round($costRmb * $rate, 2) : null);

    $freightBdt = isset($p['freight_customs_bdt']) && $p['freight_customs_bdt'] !== null
        ? (float)$p['freight_customs_bdt']
        : 0.0;

    $salePrice = isset($p['sale_price']) && $p['sale_price'] !== null && (float)$p['sale_price'] > 0
        ? (float)$p['sale_price']
        : null;
    $sellingPrice = $salePrice ?? (float)($p['price'] ?? 0);

    $hasCost = ($costBdt !== null);
    $landedCost = $hasCost ? round($costBdt + $freightBdt, 2) : ($freightBdt > 0 ? round($freightBdt, 2) : null);
    $grossMarginBdt = ($landedCost !== null) ? round($sellingPrice - $landedCost, 2) : null;
    $grossMarginPct = ($grossMarginBdt !== null && $sellingPrice > 0)
        ? round(($grossMarginBdt / $sellingPrice) * 100, 1)
        : null;

    return [
        'cost_rmb'            => $costRmb,
        'rmb_exchange_rate'   => $rate,
        'cost_bdt'            => $costBdt,
        'freight_customs_bdt' => round($freightBdt, 2),
        'landed_cost_bdt'     => $landedCost,
        'selling_price_bdt'   => round($sellingPrice, 2),
        'gross_margin_bdt'    => $grossMarginBdt,
        'gross_margin_pct'    => $grossMarginPct,
    ];
}



