<?php
/**
 * Panel Resolver, Guards, Session Naming & Admin IP Allowlist
 *
 * Panels:
 *  - shop   : Public storefront (default; CLI/cron also resolve to shop)
 *  - admin  : Admin control panel (SetEnv APP_PANEL admin)
 *  - vendor : Reserved vendor portal (SetEnv APP_PANEL vendor)
 *
 * Legacy mode: when ADMIN_HOST is empty, panels_enforced() is false and
 * panel guards / separate panel session names are inactive.
 */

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
            $cidr = trim((string)$cidr);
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

if (!function_exists('panel_env_raw')) {
    function panel_env_raw(string $key, string $default = ''): string
    {
        if (function_exists('env')) {
            $v = env($key, $default);
            return is_string($v) ? $v : ($v === null ? $default : (string)$v);
        }
        $v = $_ENV[$key] ?? $_SERVER[$key] ?? getenv($key);
        if ($v === false || $v === null || $v === '') {
            return $default;
        }
        return (string)$v;
    }
}

if (!function_exists('resolve_panel_value')) {
    function resolve_panel_value(?string $raw): string
    {
        $val = strtolower(trim((string)$raw));
        return in_array($val, ['shop', 'admin', 'vendor'], true) ? $val : 'shop';
    }
}

if (!function_exists('current_panel')) {
    /**
     * Resolve the active panel from vhost-level APP_PANEL env (never from HTTP headers).
     * Valid values: shop, admin, vendor. Unknown values, CLI, and cron resolve to shop.
     */
    function current_panel(): string
    {
        if (PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg') {
            return 'shop';
        }

        $raw = $_SERVER['APP_PANEL'] ?? null;
        if (($raw === null || $raw === '') && function_exists('apache_getenv')) {
            $ag = @apache_getenv('APP_PANEL');
            if ($ag !== false && $ag !== '') {
                $raw = $ag;
            }
        }
        if ($raw === null || $raw === '') {
            $raw = $_ENV['APP_PANEL'] ?? null;
        }
        if ($raw === null || $raw === '') {
            $g = getenv('APP_PANEL');
            $raw = ($g === false) ? '' : $g;
        }

        return resolve_panel_value((string)$raw);
    }
}

if (!function_exists('panels_enforced')) {
    /**
     * Panel separation is active only when ADMIN_HOST is configured (non-empty).
     */
    function panels_enforced(): bool
    {
        $adminHost = defined('ADMIN_HOST')
            ? trim((string)ADMIN_HOST)
            : trim(panel_env_raw('ADMIN_HOST', ''));
        return $adminHost !== '';
    }
}

if (!function_exists('panel_session_name')) {
    /**
     * Determine the session cookie name for a panel.
     * Returns null when the PHP default session name should remain unchanged.
     */
    function panel_session_name(?string $panel = null): ?string
    {
        if (!panels_enforced()) {
            return null;
        }

        $p = $panel !== null ? resolve_panel_value($panel) : current_panel();
        if ($p === 'admin') {
            $custom = trim(panel_env_raw('SESSION_NAME_ADMIN', ''));
            return $custom !== '' ? $custom : 'jp_admin';
        }
        if ($p === 'vendor') {
            $custom = trim(panel_env_raw('SESSION_NAME_VENDOR', ''));
            return $custom !== '' ? $custom : 'jp_vendor';
        }

        $customShop = trim(panel_env_raw('SESSION_NAME_SHOP', ''));
        return $customShop !== '' ? $customShop : null;
    }
}

if (!function_exists('panel_configure_session')) {
    /**
     * Configure panel-specific session name and secure host-only cookie attributes
     * before session_start().
     */
    function panel_configure_session(): void
    {
        if (session_status() !== PHP_SESSION_NONE || headers_sent()) {
            return;
        }

        $targetName = panel_session_name();
        if ($targetName !== null && $targetName !== '' && session_name() !== $targetName) {
            session_name($targetName);
        }

        $secure = function_exists('is_https') ? is_https() : false;
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.cookie_httponly', '1');
        if ($secure) {
            ini_set('session.cookie_secure', '1');
        }
        session_set_cookie_params([
            'lifetime' => 0,
            'path'     => '/',
            'httponly' => true,
            'secure'   => $secure,
            'samesite' => 'Lax',
        ]);
    }
}

if (!function_exists('panel_guard_allows')) {
    function panel_guard_allows(string $panel, $allowed, bool $enforced): bool
    {
        if (!$enforced) {
            return true;
        }
        $allowedList = is_array($allowed) ? $allowed : [$allowed];
        return in_array($panel, $allowedList, true);
    }
}

if (!function_exists('require_panel')) {
    /**
     * Enforce panel isolation when panels_enforced() is true.
     * Responds with a plain 404 and exits if the current panel is not allowed.
     *
     * @param string|array $allowed Allowed panel name(s): 'shop', 'admin', 'vendor'
     */
    function require_panel($allowed): void
    {
        if (PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg') {
            return;
        }
        if (!panel_guard_allows(current_panel(), $allowed, panels_enforced())) {
            http_response_code(404);
            if (!headers_sent()) {
                header('Content-Type: text/plain; charset=UTF-8');
            }
            echo "404 Not Found\n";
            exit;
        }
    }
}

if (!function_exists('admin_ip_allowed')) {
    function admin_ip_allowed(string $clientIp, string $allowedRaw): bool
    {
        $allowedRaw = trim($allowedRaw);
        if ($allowedRaw === '') {
            return true;
        }
        $cidrs = array_values(array_filter(
            array_map('trim', explode(',', $allowedRaw)),
            static fn(string $v): bool => $v !== ''
        ));
        if (empty($cidrs)) {
            return true;
        }
        return ip_in_cidrs($clientIp, $cidrs);
    }
}

if (!function_exists('enforce_admin_ip_allowlist')) {
    /**
     * Enforce optional ADMIN_ALLOWED_IPS (comma-separated IPv4/IPv6 IPs or CIDRs).
     * Never restricts /healthz and responds 404 (never 403) when blocked.
     */
    function enforce_admin_ip_allowlist(): void
    {
        if (PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg') {
            return;
        }
        $uriPath = (string)(parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) ?? '');
        if (preg_match('#/healthz(?:\.php)?/?$#', $uriPath)) {
            return;
        }

        $allowedRaw = trim(panel_env_raw('ADMIN_ALLOWED_IPS', ''));
        if ($allowedRaw === '') {
            return;
        }

        $clientIp = get_client_ip();
        if (!admin_ip_allowed($clientIp, $allowedRaw)) {
            http_response_code(404);
            if (!headers_sent()) {
                header('Content-Type: text/plain; charset=UTF-8');
            }
            echo "404 Not Found\n";
            exit;
        }
    }
}
