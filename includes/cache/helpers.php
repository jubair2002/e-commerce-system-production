<?php
/**
 * Cache & Distributed Lock Helpers.
 *
 * Uses ConnectionManager ('state' role for distributed locks) with automatic
 * fail-open fallback to local flock() when Redis is disabled or unreachable.
 */

if (!function_exists('shared_state_enabled')) {
    function shared_state_enabled(): bool
    {
        $val = function_exists('env') ? env('SHARED_STATE', '0') : (getenv('SHARED_STATE') ?: '0');
        return $val === true || $val === '1' || strtolower((string)$val) === 'true';
    }
}

function cache_driver(): CacheInterface
{
    return FileCache::driver();
}

function cache_bump(string $ns): int
{
    return FileCache::driver()->bumpNamespace($ns);
}

function cache_forget(string $key): bool
{
    return FileCache::delete($key);
}

function cache_stats(): array
{
    return FileCache::driver()->stats();
}

/**
 * Build the Redis state key for temporary actor-scoped state (e.g. CSV import previews).
 */
function state_temp_key(string $key): string
{
    $actorId = (int)($_SESSION['user']['id'] ?? 0);
    return ConnectionManager::prefix() . '{import}:' . $actorId . ':' . $key;
}

/**
 * Store temporary large state (e.g. CSV import previews) in Redis 'state' role (1h TTL)
 * with automatic fallback to $_SESSION when Redis is unavailable.
 */
function state_temp_set(string $key, $value, int $ttl = 3600): void
{
    $client = ConnectionManager::get('state');
    if ($client !== null) {
        try {
            $rKey = state_temp_key($key);
            $json = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($json !== false) {
                if (method_exists($client, 'setex')) {
                    $client->setex($rKey, max(60, $ttl), $json);
                } else {
                    $client->set($rKey, $json, max(60, $ttl));
                }
                unset($_SESSION[$key]);
                return;
            }
        } catch (Throwable $e) {
            ConnectionManager::tripBreaker('state', $e->getMessage());
        }
    }
    $_SESSION[$key] = $value;
}

function state_temp_get(string $key, $default = null)
{
    $client = ConnectionManager::get('state');
    if ($client !== null) {
        try {
            $rKey = state_temp_key($key);
            $raw = $client->get($rKey);
            if ($raw !== false && $raw !== null) {
                $decoded = json_decode((string)$raw, true);
                if (json_last_error() === JSON_ERROR_NONE) {
                    return $decoded;
                }
            }
        } catch (Throwable $e) {
            ConnectionManager::tripBreaker('state', $e->getMessage());
        }
    }
    return $_SESSION[$key] ?? $default;
}

function state_temp_delete(string $key): void
{
    unset($_SESSION[$key]);
    $client = ConnectionManager::get('state');
    if ($client !== null) {
        ConnectionManager::unlinkKeys('state', [state_temp_key($key)]);
    }
}

/**
 * Acquire a distributed lock (Redis state role -> local flock fallback).
 * Returns an opaque token string on success, or null if not acquired.
 */
function cache_lock(string $name, int $ttlSeconds = 30, int $waitMs = 0): ?string
{
    global $__jp_lock_handles;
    if (!is_array($__jp_lock_handles)) {
        $__jp_lock_handles = [];
    }

    $ttlMs = max(1000, $ttlSeconds * 1000);
    $token = bin2hex(random_bytes(16));
    $safeName = preg_replace('/[^a-zA-Z0-9_:-]/', '_', $name);
    $lockKey = ConnectionManager::prefix() . '{lock}:' . $safeName;
    $deadline = microtime(true) + ($waitMs / 1000.0);

    $client = ConnectionManager::get('state');
    if ($client !== null) {
        do {
            $ok = ConnectionManager::evalLua(
                'state',
                "if redis.call('set', KEYS[1], ARGV[1], 'NX', 'PX', ARGV[2]) then return 1 else return 0 end",
                [$lockKey],
                [$token, (string)$ttlMs]
            );
            if ((int)$ok === 1) {
                return 'r:' . $token;
            }
            if ($waitMs <= 0 || microtime(true) >= $deadline) {
                return null;
            }
            usleep(25000);
        } while (true);
    }

    // When SHARED_STATE=1, use MySQL GET_LOCK instead of container-local flock()
    if (shared_state_enabled() && function_exists('db')) {
        $dbLockName = 'jp_lock_' . substr(sha1($safeName), 0, 48);
        try {
            $pdo = db();
            do {
                $st = $pdo->prepare('SELECT GET_LOCK(:name, 0)');
                $st->execute([':name' => $dbLockName]);
                if ((int)$st->fetchColumn() === 1) {
                    return 'db:' . $dbLockName;
                }
                if ($waitMs <= 0 || microtime(true) >= $deadline) {
                    return null;
                }
                usleep(25000);
            } while (true);
        } catch (Throwable $e) {
            return null;
        }
    }

    // Fallback: local flock() in sys_get_temp_dir()
    $lockFile = rtrim(sys_get_temp_dir(), '/\\') . '/jp_lock_' . sha1($safeName) . '.lock';
    $fp = @fopen($lockFile, 'c+');
    if ($fp === false) {
        return null;
    }

    do {
        if (@flock($fp, LOCK_EX | LOCK_NB)) {
            $fToken = 'f:' . $token;
            $__jp_lock_handles[$fToken] = $fp;
            return $fToken;
        }
        if ($waitMs <= 0 || microtime(true) >= $deadline) {
            @fclose($fp);
            return null;
        }
        usleep(25000);
    } while (true);
}

/**
 * Release a lock previously acquired by cache_lock().
 */
function cache_unlock(string $name, ?string $token): bool
{
    if ($token === null || $token === '') {
        return false;
    }

    if (str_starts_with($token, 'db:')) {
        if (function_exists('db')) {
            try {
                $dbLockName = substr($token, 3);
                $st = db()->prepare('SELECT RELEASE_LOCK(:name)');
                $st->execute([':name' => $dbLockName]);
                return (int)$st->fetchColumn() === 1;
            } catch (Throwable $e) {
                return false;
            }
        }
        return false;
    }

    if (str_starts_with($token, 'f:')) {
        $safeName = preg_replace('/[^a-zA-Z0-9_:-]/', '_', $name);
        $lockFile = rtrim(sys_get_temp_dir(), '/\\') . '/jp_lock_' . sha1($safeName) . '.lock';
        // We can't easily share static $fileHandles across functions without a helper class;
        // use a global registry for open lock file pointers.
        global $__jp_lock_handles;
        if (isset($__jp_lock_handles[$token]) && is_resource($__jp_lock_handles[$token])) {
            @flock($__jp_lock_handles[$token], LOCK_UN);
            @fclose($__jp_lock_handles[$token]);
            unset($__jp_lock_handles[$token]);
            return true;
        }
        if (file_exists($lockFile)) {
            @unlink($lockFile);
        }
        return true;
    }

    $rawToken = str_starts_with($token, 'r:') ? substr($token, 2) : $token;
    $safeName = preg_replace('/[^a-zA-Z0-9_:-]/', '_', $name);
    $lockKey = ConnectionManager::prefix() . '{lock}:' . $safeName;

    $res = ConnectionManager::evalLua(
        'state',
        "if redis.call('get', KEYS[1]) == ARGV[1] then return redis.call('del', KEYS[1]) else return 0 end",
        [$lockKey],
        [$rawToken]
    );
    return (int)$res === 1;
}

if (PHP_SAPI !== 'cli' && !empty($_GET['timing'])) {
    register_shutdown_function(static function (): void {
        if (!class_exists('FileCache', false)) {
            return;
        }
        $headers = headers_list();
        $isJson = false;
        foreach ($headers as $h) {
            if (stripos($h, 'Content-Type:') === 0 && stripos($h, 'application/json') !== false) {
                $isJson = true;
                break;
            }
        }
        if ($isJson) {
            return;
        }
        $stats = cache_stats();
        $dbInfo = class_exists('DebugPDO', false)
            ? ['queries' => DebugPDO::$queryCount, 'db_ms' => round(DebugPDO::$totalMs, 2)]
            : [];
        echo "\n<!-- timing-cache-stats: " . json_encode(['cache' => $stats, 'db' => $dbInfo]) . " -->\n";
    });
}

