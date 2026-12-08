<?php
/**
 * Vendor Portal Authentication, Panel Guard, Session Isolation & Scope Helpers.
 */

declare(strict_types=1);

require_once __DIR__ . '/../../config/env.php';
require_once __DIR__ . '/../../includes/panel.php';

require_panel('vendor');

$vendorPortalEnabled = env('VENDOR_PORTAL_ENABLED', false);
if (!($vendorPortalEnabled === true || $vendorPortalEnabled === 'true' || $vendorPortalEnabled === '1')) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=UTF-8');
    echo "404 Not Found\n";
    exit;
}

if (!defined('JP_PANEL_GUARDED')) {
    define('JP_PANEL_GUARDED', true);
}

require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/RateLimiter.php';
require_once __DIR__ . '/../../includes/mailer.php';

use App\Seller\ActivityLogger;
use App\Seller\I18n;
use App\Seller\ScopedQuery;

if (!function_exists('t')) {
    /**
     * Translate a seller portal UI string.
     *
     * @param array<string, string|int|float> $vars
     */
    function t(string $key, array $vars = []): string
    {
        return I18n::get($key, $vars);
    }
}

if (!function_exists('vendor_url')) {
    function vendor_url(string $path = ''): string
    {
        $base = defined('VENDOR_URL') ? VENDOR_URL : (BASE_URL . 'seller/');
        return $base . ltrim($path, '/');
    }
}

function vendor_ensure_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    if (function_exists('panel_configure_session')) {
        panel_configure_session();
    }
    if (!headers_sent()) {
        session_start();
    } else {
        @session_start();
    }
}

function vendor_auth_attempt_log(string $scope, string $identifier, string $ip, bool $success): void
{
    if (class_exists('RateLimiter', false)) {
        $idKey = $identifier !== '' ? "auth:{$scope}:id:" . strtolower(trim($identifier)) : '';
        $ipKey = $ip !== '' ? "auth:{$scope}:ip:{$ip}" : '';
        if ($success) {
            if ($idKey !== '') {
                RateLimiter::clear($idKey);
            }
        } else {
            if ($idKey !== '') {
                RateLimiter::hit($idKey, 900);
            }
            if ($ipKey !== '') {
                RateLimiter::hit($ipKey, 900);
            }
        }
    }
    try {
        $identHash = hash('sha256', strtolower(trim($identifier)));
        $stmt = db()->prepare(
            'INSERT INTO auth_attempts (scope, identifier_hash, ip, success, created_at)
             VALUES (:scope, :hash, :ip, :succ, NOW())'
        );
        $stmt->execute([
            ':scope' => $scope,
            ':hash'  => $identHash,
            ':ip'    => $ip,
            ':succ'  => $success ? 1 : 0,
        ]);
    } catch (Throwable $e) {
    }
}

/**
 * Attempt vendor user login. Returns ['ok' => bool, 'error' => ?string].
 *
 * @return array{ok: bool, error: ?string}
 */
function vendor_attempt_login(string $email, string $password): array
{
    $email = strtolower(trim($email));
    $ip = function_exists('get_client_ip') ? get_client_ip() : ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');

    if ($email === '' || $password === '') {
        return ['ok' => false, 'error' => t('auth.invalid_credentials')];
    }

    if (function_exists('auth_is_rate_limited') && auth_is_rate_limited('vendor_login', $email, $ip)) {
        return ['ok' => false, 'error' => t('auth.rate_limited')];
    }

    $stmt = db()->prepare(
        'SELECT vu.*, v.name AS vendor_name, v.slug AS vendor_slug, v.status AS vendor_status
         FROM vendor_users vu
         INNER JOIN vendors v ON v.id = vu.vendor_id
         WHERE vu.email = :email
         LIMIT 1'
    );
    $stmt->execute([':email' => $email]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$user || $user['password_hash'] === '' || !password_verify($password, (string)$user['password_hash'])) {
        vendor_auth_attempt_log('vendor_login', $email, $ip, false);
        return ['ok' => false, 'error' => t('auth.invalid_credentials')];
    }

    if ((string)$user['status'] !== 'active') {
        vendor_auth_attempt_log('vendor_login', $email, $ip, false);
        return ['ok' => false, 'error' => t('auth.invalid_credentials')];
    }

    if ((string)$user['vendor_status'] !== 'active') {
        vendor_auth_attempt_log('vendor_login', $email, $ip, false);
        return ['ok' => false, 'error' => t('auth.vendor_suspended')];
    }

    vendor_ensure_session();
    if (!headers_sent()) {
        session_regenerate_id(true);
    }

    $_SESSION['vendor_user'] = [
        'id'          => (int)$user['id'],
        'vendor_id'   => (int)$user['vendor_id'],
        'name'        => (string)$user['name'],
        'email'       => (string)$user['email'],
        'role'        => (string)$user['role'],
        'vendor_name' => (string)$user['vendor_name'],
        'vendor_slug' => (string)$user['vendor_slug'],
    ];

    db()->prepare('UPDATE vendor_users SET last_login_at = NOW() WHERE id = :id')
        ->execute([':id' => (int)$user['id']]);

    vendor_auth_attempt_log('vendor_login', $email, $ip, true);
    ActivityLogger::log(db(), (int)$user['vendor_id'], (int)$user['id'], 'login', 'Vendor user signed in', $ip);

    return ['ok' => true, 'error' => null];
}

/**
 * Current authenticated vendor user (re-validated against DB to catch suspensions/deactivations).
 *
 * @return array<string, mixed>|null
 */
function current_vendor_user(): ?array
{
    vendor_ensure_session();
    $sess = $_SESSION['vendor_user'] ?? null;
    if (!is_array($sess) || empty($sess['id']) || empty($sess['vendor_id'])) {
        return null;
    }

    static $cached = null;
    static $cachedUid = 0;
    $uid = (int)$sess['id'];
    if ($cached !== null && $cachedUid === $uid) {
        return $cached;
    }

    $stmt = db()->prepare(
        'SELECT vu.id, vu.vendor_id, vu.name, vu.email, vu.role, vu.status AS user_status,
                v.name AS vendor_name, v.slug AS vendor_slug, v.status AS vendor_status,
                v.storage_quota_bytes, v.bkash_number
         FROM vendor_users vu
         INNER JOIN vendors v ON v.id = vu.vendor_id
         WHERE vu.id = :id AND vu.vendor_id = :vid
         LIMIT 1'
    );
    $stmt->execute([':id' => $uid, ':vid' => (int)$sess['vendor_id']]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$row || $row['user_status'] !== 'active' || $row['vendor_status'] !== 'active') {
        unset($_SESSION['vendor_user']);
        $cached = null;
        $cachedUid = 0;
        return null;
    }

    $cached = [
        'id'                  => (int)$row['id'],
        'vendor_id'           => (int)$row['vendor_id'],
        'name'                => (string)$row['name'],
        'email'               => (string)$row['email'],
        'role'                => (string)$row['role'],
        'vendor_name'         => (string)$row['vendor_name'],
        'vendor_slug'         => (string)$row['vendor_slug'],
        'storage_quota_bytes' => (int)$row['storage_quota_bytes'],
        'bkash_number'        => $row['bkash_number'],
    ];
    $cachedUid = $uid;
    return $cached;
}

function current_vendor_id(): ?int
{
    $u = current_vendor_user();
    return $u !== null ? (int)$u['vendor_id'] : null;
}

function vendor_is_logged_in(): bool
{
    return current_vendor_user() !== null;
}

function vendor_is_owner(): bool
{
    $u = current_vendor_user();
    return $u !== null && ($u['role'] ?? '') === 'owner';
}

function vendor_require_login(): array
{
    $u = current_vendor_user();
    if ($u === null) {
        flash('error', t('auth.vendor_suspended'));
        redirect(vendor_url('login.php'));
    }
    return $u;
}

function vendor_require_owner(): array
{
    $u = vendor_require_login();
    if (($u['role'] ?? '') !== 'owner') {
        http_response_code(403);
        echo t('common.forbidden');
        exit;
    }
    return $u;
}

function vendor_scoped(): ScopedQuery
{
    $u = vendor_require_login();
    return new ScopedQuery(db(), (int)$u['vendor_id']);
}

function vendor_logout(): void
{
    vendor_ensure_session();
    $u = $_SESSION['vendor_user'] ?? null;
    if (is_array($u) && !empty($u['vendor_id'])) {
        $ip = function_exists('get_client_ip') ? get_client_ip() : null;
        ActivityLogger::log(db(), (int)$u['vendor_id'], (int)($u['id'] ?? 0), 'logout', 'Vendor user signed out', $ip);
    }
    unset($_SESSION['vendor_user']);
    if (session_status() === PHP_SESSION_ACTIVE && !headers_sent()) {
        session_regenerate_id(true);
    }
}

/**
 * Create a single-use hashed token for email_verify (set-password) or password_reset.
 */
function vendor_issue_token(int $vendorUserId, string $type, int $ttlHours = 72): string
{
    $raw = bin2hex(random_bytes(32));
    $hash = hash('sha256', $raw);
    $expiresAt = gmdate('Y-m-d H:i:s', time() + max(1, $ttlHours) * 3600);
    // Use DB NOW() + INTERVAL so timezone matches expires_at > NOW()
    $stmt = db()->prepare(
        'INSERT INTO vendor_user_tokens (vendor_user_id, type, token_hash, expires_at, created_at)
         VALUES (:uid, :type, :hash, DATE_ADD(NOW(), INTERVAL :hrs HOUR), NOW())'
    );
    $stmt->execute([
        ':uid'  => $vendorUserId,
        ':type' => $type,
        ':hash' => $hash,
        ':hrs'  => max(1, $ttlHours),
    ]);
    return $raw;
}

/**
 * Validate a token without consuming it (for rendering the form).
 *
 * @return array<string, mixed>|null
 */
function vendor_peek_token(string $rawToken, string $type): ?array
{
    $rawToken = trim($rawToken);
    if ($rawToken === '' || strlen($rawToken) < 16) {
        return null;
    }
    $hash = hash('sha256', $rawToken);
    $stmt = db()->prepare(
        'SELECT t.*, vu.email, vu.name, vu.vendor_id, vu.status AS user_status, v.status AS vendor_status
         FROM vendor_user_tokens t
         INNER JOIN vendor_users vu ON vu.id = t.vendor_user_id
         INNER JOIN vendors v ON v.id = vu.vendor_id
         WHERE t.token_hash = :hash
           AND t.type = :type
           AND t.used_at IS NULL
           AND t.expires_at > NOW()
         LIMIT 1'
    );
    $stmt->execute([':hash' => $hash, ':type' => $type]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row !== false ? $row : null;
}

/**
 * Atomically consume a single-use token and set the new password.
 */
function vendor_consume_token_and_set_password(string $rawToken, string $type, string $newPassword): bool
{
    $rawToken = trim($rawToken);
    if ($rawToken === '' || strlen($newPassword) < 8) {
        return false;
    }
    $hash = hash('sha256', $rawToken);
    $pdo = db();
    $ownTx = !$pdo->inTransaction();
    if ($ownTx) {
        $pdo->beginTransaction();
    }
    try {
        $stmt = $pdo->prepare(
            'SELECT t.id, t.vendor_user_id, vu.vendor_id
             FROM vendor_user_tokens t
             INNER JOIN vendor_users vu ON vu.id = t.vendor_user_id
             WHERE t.token_hash = :hash
               AND t.type = :type
               AND t.used_at IS NULL
               AND t.expires_at > NOW()
             LIMIT 1
             FOR UPDATE'
        );
        $stmt->execute([':hash' => $hash, ':type' => $type]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            if ($ownTx) {
                $pdo->rollBack();
            }
            return false;
        }

        $pwHash = password_hash($newPassword, PASSWORD_DEFAULT);
        $pdo->prepare('UPDATE vendor_users SET password_hash = :pw WHERE id = :uid')
            ->execute([':pw' => $pwHash, ':uid' => (int)$row['vendor_user_id']]);

        $pdo->prepare('UPDATE vendor_user_tokens SET used_at = NOW() WHERE id = :id')
            ->execute([':id' => (int)$row['id']]);

        if ($ownTx) {
            $pdo->commit();
        }
        ActivityLogger::log(
            $pdo,
            (int)$row['vendor_id'],
            (int)$row['vendor_user_id'],
            'password_set',
            'Password updated via ' . $type . ' token',
            function_exists('get_client_ip') ? get_client_ip() : null
        );
        return true;
    } catch (Throwable $e) {
        if ($ownTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        return false;
    }
}
