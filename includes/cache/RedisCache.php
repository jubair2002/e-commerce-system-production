<?php
/**
 * Redis Cache Driver implementing CacheInterface with:
 *  - L1 per-request ArrayCache
 *  - Cluster-safe {ns} hash-tagged versioned keys
 *  - igbinary / JSON serialization + gzcompress (>2KB) + 512KB max guard
 *  - Stampede protection (SET NX PX + 300ms backoff + +/-10% TTL jitter)
 *  - Stale-While-Revalidate (rememberSwr)
 *  - Automatic fail-open fallback to FileCacheDriver
 */
final class RedisCache implements CacheInterface
{
    private const MAX_VALUE_BYTES = 524288; // 512 KB
    private const COMPRESS_THRESHOLD = 2048; // 2 KB
    private const MISS_SENTINEL = "\x00__JP_MISS__\x00";
    private const NEG_SENTINEL  = "\x00__JP_NEG__\x00";

    private ArrayCache $l1;
    private CacheInterface $fallback;
    private array $nsVersionCache = [];
    private array $nsStats = [];
    private int $schemaVersion;

    public function __construct(?CacheInterface $fallback = null)
    {
        $this->l1 = new ArrayCache();
        if ($fallback !== null) {
            $this->fallback = $fallback;
        } else {
            $isShared = function_exists('shared_state_enabled')
                ? shared_state_enabled()
                : ((string)(function_exists('env') ? env('SHARED_STATE', '0') : (getenv('SHARED_STATE') ?: '0')) === '1');
            $this->fallback = $isShared ? new NullCache() : new FileCacheDriver();
        }
        $this->schemaVersion = (int)(function_exists('env') ? env('CACHE_SCHEMA_VERSION', '1') : 1);
        if ($this->schemaVersion < 1) {
            $this->schemaVersion = 1;
        }
    }

    private function inTx(): bool
    {
        if (function_exists('db')) {
            try {
                return db()->inTransaction();
            } catch (Throwable $e) {
                return false;
            }
        }
        return false;
    }

    /**
     * Extract namespace and remainder from a key (e.g. "settings:all" -> ["settings", "all"]).
     */
    private function splitKey(string $key): array
    {
        $clean = ltrim($key, ':');
        if (str_starts_with($clean, 'v2:')) {
            $clean = substr($clean, 3);
        }
        $pos = strpos($clean, ':');
        if ($pos === false) {
            return ['default', $clean];
        }
        $ns = substr($clean, 0, $pos);
        $rest = substr($clean, $pos + 1);
        $ns = preg_replace('/[^a-zA-Z0-9_-]/', '_', $ns) ?: 'default';
        return [$ns, $rest];
    }

    private function nsVersionKey(string $ns): string
    {
        return ConnectionManager::prefix() . '{' . $ns . '}:ver';
    }

    private function getNamespaceVersion($client, string $ns): int
    {
        if (isset($this->nsVersionCache[$ns])) {
            return $this->nsVersionCache[$ns];
        }
        try {
            $val = $client->get($this->nsVersionKey($ns));
            if ($val === false || $val === null) {
                $ver = 1;
            } else {
                $ver = max(1, (int)$val);
            }
            $this->nsVersionCache[$ns] = $ver;
            return $ver;
        } catch (Throwable $e) {
            ConnectionManager::tripBreaker('cache', $e->getMessage());
            return 1;
        }
    }

    private function buildRedisKey($client, string $key): string
    {
        [$ns, $rest] = $this->splitKey($key);
        $ver = $this->getNamespaceVersion($client, $ns);
        return ConnectionManager::prefix() . '{' . $ns . '}:v' . $ver . ':s' . $this->schemaVersion . ':' . $rest;
    }

    private function stat(string $ns, string $metric): void
    {
        $this->nsStats[$ns][$metric] = ($this->nsStats[$ns][$metric] ?? 0) + 1;
    }

    private function encode($value): ?string
    {
        if ($value === self::NEG_SENTINEL) {
            return 'N';
        }
        if (function_exists('igbinary_serialize') && !$this->containsObject($value)) {
            $raw = @igbinary_serialize($value);
            if ($raw !== false) {
                $tag = 'i';
            } else {
                $raw = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                $tag = 'j';
            }
        } else {
            $raw = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $tag = 'j';
        }

        if ($raw === false || $raw === null) {
            return null;
        }

        if (strlen($raw) > self::COMPRESS_THRESHOLD && function_exists('gzcompress')) {
            $gz = @gzcompress($raw, 3);
            if ($gz !== false && strlen($gz) < strlen($raw)) {
                $raw = $gz;
                $tag = strtoupper($tag); // 'I' or 'J' = compressed
            }
        }

        $payload = $tag . $raw;
        if (strlen($payload) > self::MAX_VALUE_BYTES) {
            error_log('[RedisCache] Value exceeds 512KB limit (' . strlen($payload) . ' bytes); skipping Redis write.');
            return null;
        }
        return $payload;
    }

    private function decode(string $payload, bool &$isNeg = false)
    {
        $isNeg = false;
        if ($payload === '') {
            return self::MISS_SENTINEL;
        }
        $tag = $payload[0];
        if ($tag === 'N') {
            $isNeg = true;
            return null;
        }
        $body = substr($payload, 1);
        if ($tag === 'I' || $tag === 'J') {
            if (!function_exists('gzuncompress')) {
                return self::MISS_SENTINEL;
            }
            $body = @gzuncompress($body);
            if ($body === false) {
                return self::MISS_SENTINEL;
            }
            $tag = strtolower($tag);
        }

        if ($tag === 'i') {
            if (!function_exists('igbinary_unserialize')) {
                return self::MISS_SENTINEL;
            }
            return @igbinary_unserialize($body);
        }
        if ($tag === 'j') {
            $decoded = json_decode($body, true);
            return (json_last_error() === JSON_ERROR_NONE) ? $decoded : self::MISS_SENTINEL;
        }
        return self::MISS_SENTINEL;
    }

    private function containsObject($value): bool
    {
        if (is_object($value)) {
            return true;
        }
        if (is_array($value)) {
            foreach ($value as $item) {
                if ($this->containsObject($item)) {
                    return true;
                }
            }
        }
        return false;
    }

    public function get(string $key, $default = null)
    {
        if ($this->inTx()) {
            return $default;
        }

        [$ns] = $this->splitKey($key);
        $l1Val = $this->l1->get($key, self::MISS_SENTINEL);
        if ($l1Val !== self::MISS_SENTINEL) {
            if ($l1Val === self::NEG_SENTINEL) {
                $this->stat($ns, 'hits');
                return $default;
            }
            $this->stat($ns, 'hits');
            return $l1Val;
        }

        $client = ConnectionManager::get('cache');
        if ($client === null) {
            return $this->fallback->get($key, $default);
        }

        try {
            $rKey = $this->buildRedisKey($client, $key);
            $raw = $client->get($rKey);
            if ($raw === false || $raw === null) {
                $this->stat($ns, 'misses');
                return $default;
            }
            $isNeg = false;
            $val = $this->decode((string)$raw, $isNeg);
            if ($isNeg) {
                $this->l1->set($key, self::NEG_SENTINEL, 30);
                $this->stat($ns, 'hits');
                return $default;
            }
            if ($val === self::MISS_SENTINEL) {
                $this->stat($ns, 'misses');
                return $default;
            }
            $this->l1->set($key, $val, 60);
            $this->stat($ns, 'hits');
            return $val;
        } catch (Throwable $e) {
            ConnectionManager::tripBreaker('cache', $e->getMessage());
            return $this->fallback->get($key, $default);
        }
    }

    public function set(string $key, $value, int $ttl = 300): bool
    {
        [$ns] = $this->splitKey($key);
        $this->l1->set($key, $value, $ttl);

        $client = ConnectionManager::get('cache');
        if ($client === null) {
            return $this->fallback->set($key, $value, $ttl);
        }

        $encoded = $this->encode($value);
        if ($encoded === null) {
            return false;
        }

        try {
            $rKey = $this->buildRedisKey($client, $key);
            $effectiveTtl = max(1, $ttl);
            if (method_exists($client, 'setex')) {
                $client->setex($rKey, $effectiveTtl, $encoded);
            } else {
                $client->set($rKey, $encoded, $effectiveTtl);
            }
            $this->stat($ns, 'writes');
            return true;
        } catch (Throwable $e) {
            ConnectionManager::tripBreaker('cache', $e->getMessage());
            return $this->fallback->set($key, $value, $ttl);
        }
    }

    public function delete(string $key): bool
    {
        $this->l1->delete($key);
        $this->fallback->delete($key);

        $client = ConnectionManager::get('cache');
        if ($client === null) {
            return true;
        }

        try {
            $rKey = $this->buildRedisKey($client, $key);
            ConnectionManager::unlinkKeys('cache', [$rKey]);
            return true;
        } catch (Throwable $e) {
            ConnectionManager::tripBreaker('cache', $e->getMessage());
            return false;
        }
    }

    public function deletePattern(string $pattern): int
    {
        $this->l1->clear();
        $deleted = $this->fallback->deletePattern($pattern);

        $client = ConnectionManager::get('cache');
        if ($client === null) {
            return $deleted;
        }

        try {
            [$ns, $rest] = $this->splitKey($pattern);
            $ver = $this->getNamespaceVersion($client, $ns);
            $redisPattern = ConnectionManager::prefix() . '{' . $ns . '}:v' . $ver . ':s' . $this->schemaVersion . ':' . $rest;
            if (!str_contains($redisPattern, '*')) {
                $redisPattern .= '*';
            }
            $keys = ConnectionManager::scanKeys('cache', $redisPattern, 200);
            if (!empty($keys)) {
                $deleted += ConnectionManager::unlinkKeys('cache', $keys);
            }
            return $deleted;
        } catch (Throwable $e) {
            ConnectionManager::tripBreaker('cache', $e->getMessage());
            return $deleted;
        }
    }

    public function remember(string $key, int $ttl, callable $callback, bool $negativeCache = false)
    {
        $cached = $this->get($key, self::MISS_SENTINEL);
        if ($cached !== self::MISS_SENTINEL) {
            return $cached;
        }

        $client = ConnectionManager::get('cache');
        if ($client === null) {
            return $this->fallback->remember($key, $ttl, $callback, $negativeCache);
        }

        [$ns] = $this->splitKey($key);
        $lockKey = ConnectionManager::prefix() . '{' . $ns . '}:lock:' . sha1($key);
        $acquired = false;

        try {
            $acquired = $this->acquireStampedeLock($client, $lockKey, 5000);
        } catch (Throwable $e) {
            $acquired = false;
        }

        if ($acquired) {
            try {
                // Double-check after acquiring lock
                $again = $this->get($key, self::MISS_SENTINEL);
                if ($again !== self::MISS_SENTINEL) {
                    return $again;
                }

                $fresh = $callback();
                if ($fresh === null && $negativeCache) {
                    $this->setRawSentinel($client, $key, min(30, max(5, $ttl)));
                    return null;
                }
                if ($fresh !== null) {
                    $this->set($key, $fresh, $this->jitterTtl($ttl));
                }
                return $fresh;
            } finally {
                $this->releaseStampedeLock($client, $lockKey);
            }
        }

        // Wait up to 300ms for lock holder to populate cache
        for ($i = 0; $i < 6; $i++) {
            usleep(50000);
            $this->l1->delete($key);
            $val = $this->get($key, self::MISS_SENTINEL);
            if ($val !== self::MISS_SENTINEL) {
                return $val;
            }
        }

        // Fail-open: compute locally
        $fresh = $callback();
        if ($fresh !== null) {
            $this->set($key, $fresh, $this->jitterTtl($ttl));
        }
        return $fresh;
    }

    public function rememberSwr(string $key, int $ttl, int $staleTtl, callable $callback)
    {
        $client = ConnectionManager::get('cache');
        if ($client === null) {
            return $this->fallback->rememberSwr($key, $ttl, $staleTtl, $callback);
        }

        $envelope = $this->get($key, self::MISS_SENTINEL);
        $now = time();

        if (is_array($envelope) && array_key_exists('v', $envelope) && isset($envelope['exp'])) {
            if ($now <= (int)$envelope['exp']) {
                return $envelope['v'];
            }
            // Stale: try non-blocking lock to refresh; if busy, serve stale immediately
            [$ns] = $this->splitKey($key);
            $lockKey = ConnectionManager::prefix() . '{' . $ns . '}:swrlock:' . sha1($key);
            if (!$this->acquireStampedeLock($client, $lockKey, 5000)) {
                return $envelope['v'];
            }
            try {
                $fresh = $callback();
                $this->set($key, ['v' => $fresh, 'exp' => $now + $ttl], $ttl + max(1, $staleTtl));
                return $fresh;
            } finally {
                $this->releaseStampedeLock($client, $lockKey);
            }
        }

        // Cold miss
        $fresh = $callback();
        $this->set($key, ['v' => $fresh, 'exp' => $now + $ttl], $ttl + max(1, $staleTtl));
        return $fresh;
    }

    public function bumpNamespace(string $ns): int
    {
        $ns = preg_replace('/[^a-zA-Z0-9_-]/', '_', $ns) ?: 'default';
        $this->l1->clear();
        unset($this->nsVersionCache[$ns]);
        $this->fallback->bumpNamespace($ns);

        $client = ConnectionManager::get('cache');
        if ($client === null) {
            return 0;
        }

        try {
            $verKey = $this->nsVersionKey($ns);
            $newVer = (int)$client->incr($verKey);
            $this->nsVersionCache[$ns] = max(1, $newVer);
            return $newVer;
        } catch (Throwable $e) {
            ConnectionManager::tripBreaker('cache', $e->getMessage());
            return 0;
        }
    }

    public function flush(): bool
    {
        $this->l1->clear();
        $this->nsVersionCache = [];
        $this->fallback->flush();

        $client = ConnectionManager::get('cache');
        if ($client === null) {
            return true;
        }

        try {
            $keys = ConnectionManager::scanKeys('cache', ConnectionManager::prefix() . '*', 200);
            if (!empty($keys)) {
                ConnectionManager::unlinkKeys('cache', $keys);
            }
            return true;
        } catch (Throwable $e) {
            ConnectionManager::tripBreaker('cache', $e->getMessage());
            return false;
        }
    }

    public function stats(): array
    {
        return [
            'driver'  => 'redis',
            'healthy' => ConnectionManager::isHealthy('cache'),
            'breaker' => ConnectionManager::breakerState('cache'),
            'ns'      => $this->nsStats,
        ];
    }

    private function jitterTtl(int $ttl): int
    {
        if ($ttl < 10) {
            return max(1, $ttl);
        }
        $delta = max(1, (int)round($ttl * 0.1));
        return max(1, $ttl + random_int(-$delta, $delta));
    }

    private function setRawSentinel($client, string $key, int $ttl): void
    {
        $this->l1->set($key, self::NEG_SENTINEL, $ttl);
        try {
            $rKey = $this->buildRedisKey($client, $key);
            if (method_exists($client, 'setex')) {
                $client->setex($rKey, $ttl, 'N');
            } else {
                $client->set($rKey, 'N', $ttl);
            }
        } catch (Throwable $e) {
            // Ignore negative cache write failure
        }
    }

    private function acquireStampedeLock($client, string $lockKey, int $ttlMs): bool
    {
        try {
            // phpredis supports ['nx', 'px' => $ttlMs]; Predis supports 'PX', $ttlMs, 'NX'
            $res = ConnectionManager::evalLua(
                'cache',
                "if redis.call('set', KEYS[1], '1', 'NX', 'PX', ARGV[1]) then return 1 else return 0 end",
                [$lockKey],
                [(string)$ttlMs]
            );
            return (int)$res === 1;
        } catch (Throwable $e) {
            return false;
        }
    }

    private function releaseStampedeLock($client, string $lockKey): void
    {
        try {
            ConnectionManager::unlinkKeys('cache', [$lockKey]);
        } catch (Throwable $e) {
            // Ignore
        }
    }
}
