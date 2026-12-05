<?php
/**
 * RedisSessionHandler — Distributed session handler on Redis 'state' role.
 *
 * Features:
 *  - Cluster-safe {sess:<id>} hash tag (data + lock in same slot)
 *  - Per-session distributed lock (SET NX PX 5000, Lua release)
 *  - Content-based TTL: SESSION_TTL_ADMIN (8h), SESSION_TTL (24h), SESSION_TTL_ANON (30m)
 *  - SessionUpdateTimestampHandlerInterface (strict_mode validateId + updateTimestamp)
 *  - Automatic fail-open fallback to local files when Redis 'state' is down
 */
final class RedisSessionHandler implements SessionHandlerInterface, SessionUpdateTimestampHandlerInterface
{
    private const LOCK_TTL_MS  = 5000;
    private const LOCK_WAIT_MS = 2000;

    private string $fallbackDir = '';
    private array $lockTokens = [];

    private function dataKey(string $id): string
    {
        return ConnectionManager::prefix() . '{sess:' . $id . '}';
    }

    private function lockKey(string $id): string
    {
        return ConnectionManager::prefix() . '{sess:' . $id . '}:lock';
    }

    public function ttlForData(string $data): int
    {
        $ttlAdmin = (int)(function_exists('env') ? env('SESSION_TTL_ADMIN', '28800') : 28800);
        $ttlUser  = (int)(function_exists('env') ? env('SESSION_TTL', '86400') : 86400);
        $ttlAnon  = (int)(function_exists('env') ? env('SESSION_TTL_ANON', '1800') : 1800);

        if (preg_match('/(?:^|[;}])user\|a:/', $data)) {
            return max(300, $ttlAdmin);
        }
        if (preg_match('/(?:^|[;}])(?:customer\|a:|cart\||applied_coupon\||checkout_token\||last_placed_order\|)/', $data)) {
            return max(300, $ttlUser);
        }
        return max(60, $ttlAnon);
    }

    private function fallbackFile(string $id): string
    {
        $safe = preg_replace('/[^a-zA-Z0-9,-]/', '_', $id);
        return $this->fallbackDir . '/sess_' . $safe;
    }

    public function open(string $path, string $name): bool
    {
        $dir = $path !== '' ? $path : sys_get_temp_dir();
        if (!is_dir($dir)) {
            @mkdir($dir, 0770, true);
        }
        $this->fallbackDir = rtrim($dir, '/\\');
        return true;
    }

    public function close(): bool
    {
        foreach (array_keys($this->lockTokens) as $id) {
            $this->releaseLock($id);
        }
        return true;
    }

    public function read(string $id): string|false
    {
        $client = ConnectionManager::get('state');
        if ($client !== null) {
            $this->acquireLock($id);
            try {
                $val = $client->get($this->dataKey($id));
                return ($val === false || $val === null) ? '' : (string)$val;
            } catch (Throwable $e) {
                ConnectionManager::tripBreaker('state', $e->getMessage());
            }
        }

        $file = $this->fallbackFile($id);
        if (is_file($file)) {
            $raw = @file_get_contents($file);
            return $raw === false ? '' : $raw;
        }
        return '';
    }

    public function write(string $id, string $data): bool
    {
        $ttl = $this->ttlForData($data);
        $client = ConnectionManager::get('state');

        try {
            if ($client !== null) {
                try {
                    if (method_exists($client, 'setex')) {
                        $client->setex($this->dataKey($id), $ttl, $data);
                    } else {
                        $client->set($this->dataKey($id), $data, $ttl);
                    }
                    return true;
                } catch (Throwable $e) {
                    ConnectionManager::tripBreaker('state', $e->getMessage());
                }
            }

            $file = $this->fallbackFile($id);
            return @file_put_contents($file, $data, LOCK_EX) !== false;
        } finally {
            $this->releaseLock($id);
        }
    }

    public function destroy(string $id): bool
    {
        $this->releaseLock($id);
        $client = ConnectionManager::get('state');
        if ($client !== null) {
            try {
                ConnectionManager::unlinkKeys('state', [$this->dataKey($id), $this->lockKey($id)]);
            } catch (Throwable $e) {
                ConnectionManager::tripBreaker('state', $e->getMessage());
            }
        }
        $file = $this->fallbackFile($id);
        if (is_file($file)) {
            @unlink($file);
        }
        return true;
    }

    public function gc(int $max_lifetime): int|false
    {
        // Redis handles TTL expiration natively; clean stale fallback files if any
        if ($this->fallbackDir === '' || !is_dir($this->fallbackDir)) {
            return 0;
        }
        $count = 0;
        $cutoff = time() - $max_lifetime;
        foreach (glob($this->fallbackDir . '/sess_*') ?: [] as $file) {
            if (@filemtime($file) < $cutoff) {
                if (@unlink($file)) {
                    $count++;
                }
            }
        }
        return $count;
    }

    public function validateId(string $id): bool
    {
        if (!preg_match('/^[a-zA-Z0-9,-]{16,128}$/', $id)) {
            return false;
        }
        $client = ConnectionManager::get('state');
        if ($client !== null) {
            try {
                return (int)$client->exists($this->dataKey($id)) > 0;
            } catch (Throwable $e) {
                ConnectionManager::tripBreaker('state', $e->getMessage());
            }
        }
        return is_file($this->fallbackFile($id));
    }

    public function updateTimestamp(string $id, string $data): bool
    {
        $ttl = $this->ttlForData($data);
        $client = ConnectionManager::get('state');
        try {
            if ($client !== null) {
                try {
                    if ((int)$client->expire($this->dataKey($id), $ttl) === 1) {
                        return true;
                    }
                    // Key missing (e.g. rotated); write it
                    if (method_exists($client, 'setex')) {
                        $client->setex($this->dataKey($id), $ttl, $data);
                    } else {
                        $client->set($this->dataKey($id), $data, $ttl);
                    }
                    return true;
                } catch (Throwable $e) {
                    ConnectionManager::tripBreaker('state', $e->getMessage());
                }
            }
            $file = $this->fallbackFile($id);
            if (is_file($file)) {
                return @touch($file);
            }
            return @file_put_contents($file, $data, LOCK_EX) !== false;
        } finally {
            $this->releaseLock($id);
        }
    }

    private function acquireLock(string $id): void
    {
        $token = bin2hex(random_bytes(8));
        $lockKey = $this->lockKey($id);
        $deadline = microtime(true) + (self::LOCK_WAIT_MS / 1000.0);

        do {
            $res = ConnectionManager::evalLua(
                'state',
                "if redis.call('set', KEYS[1], ARGV[1], 'NX', 'PX', ARGV[2]) then return 1 else return 0 end",
                [$lockKey],
                [$token, (string)self::LOCK_TTL_MS]
            );
            if ((int)$res === 1) {
                $this->lockTokens[$id] = $token;
                return;
            }
            if (microtime(true) >= $deadline) {
                // Fail-open: proceed without lock rather than hanging request
                return;
            }
            usleep(25000);
        } while (true);
    }

    private function releaseLock(string $id): void
    {
        if (!isset($this->lockTokens[$id])) {
            return;
        }
        $token = $this->lockTokens[$id];
        unset($this->lockTokens[$id]);

        ConnectionManager::evalLua(
            'state',
            "if redis.call('get', KEYS[1]) == ARGV[1] then return redis.call('del', KEYS[1]) else return 0 end",
            [$this->lockKey($id)],
            [$token]
        );
    }
}
