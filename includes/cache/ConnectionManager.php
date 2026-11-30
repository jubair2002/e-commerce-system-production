<?php
/**
 * ConnectionManager — Sole owner of Redis/Predis client creation, topology,
 * timeouts (150ms), circuit breaker (30s), and Cluster-safe SCAN/Lua helpers.
 *
 * No other file outside includes/cache/ConnectionManager.php may reference
 * Redis, RedisCluster, RedisSentinel, or Predis\Client classes.
 */
final class ConnectionManager
{
    public const CONNECT_TIMEOUT = 0.15; // 150 ms
    public const READ_TIMEOUT    = 0.15; // 150 ms
    public const BREAKER_TTL     = 30;   // 30 s cooldown

    private static array $clients = [];
    private static array $breakerUntil = [];

    /**
     * Load role configuration from env() only.
     */
    public static function roleConfig(string $role): array
    {
        $r = strtoupper($role);
        $url = (string)env("REDIS_{$r}_URL", '');

        $cfg = [
            'mode'            => strtolower((string)env("REDIS_{$r}_MODE", 'standalone')),
            'url'             => $url,
            'host'            => (string)env("REDIS_{$r}_HOST", '127.0.0.1'),
            'port'            => (int)env("REDIS_{$r}_PORT", $role === 'state' ? 6380 : 6379),
            'nodes'           => (string)env("REDIS_{$r}_NODES", ''),
            'sentinel_master' => (string)env("REDIS_{$r}_SENTINEL_MASTER", ''),
            'username'        => (string)env("REDIS_{$r}_USERNAME", ''),
            'password'        => (string)env("REDIS_{$r}_PASSWORD", ''),
            'tls'             => (bool)env("REDIS_{$r}_TLS", false),
            'db'              => (int)env("REDIS_{$r}_DB", 0),
            'read_replica'    => (bool)env("REDIS_{$r}_READ_REPLICA", false),
        ];

        if ($url !== '') {
            $parts = parse_url($url);
            if (is_array($parts)) {
                if (!empty($parts['scheme']) && in_array(strtolower($parts['scheme']), ['rediss', 'tls'], true)) {
                    $cfg['tls'] = true;
                }
                if (!empty($parts['host'])) $cfg['host'] = $parts['host'];
                if (!empty($parts['port'])) $cfg['port'] = (int)$parts['port'];
                if (isset($parts['user']) && $parts['user'] !== '') $cfg['username'] = urldecode($parts['user']);
                if (isset($parts['pass']) && $parts['pass'] !== '') $cfg['password'] = urldecode($parts['pass']);
                if (!empty($parts['path']) && trim($parts['path'], '/') !== '') {
                    $cfg['db'] = (int)trim($parts['path'], '/');
                }
            }
        }

        return $cfg;
    }

    public static function prefix(): string
    {
        $appEnv = defined('APP_ENV') ? APP_ENV : (string)env('APP_ENV', 'production');
        $base = (string)env('REDIS_PREFIX', "jp:{$appEnv}:");
        $schemaVer = (string)env('CACHE_SCHEMA_VERSION', '1');
        return rtrim($base, ':') . ':s' . $schemaVer . ':';
    }

    private static function breakerFile(string $role): string
    {
        return sys_get_temp_dir() . '/jp_redis_cb_' . preg_replace('/[^a-z0-9_]/i', '', $role);
    }

    private static function breakerErrorFile(string $role): string
    {
        return self::breakerFile($role) . '.err';
    }

    public static function isBreakerOpen(string $role): bool
    {
        $now = time();
        if (isset(self::$breakerUntil[$role]) && self::$breakerUntil[$role] > $now) {
            return true;
        }
        $f = self::breakerFile($role);
        if (is_file($f)) {
            $until = (int)@file_get_contents($f);
            if ($until > $now) {
                self::$breakerUntil[$role] = $until;
                return true;
            }
            @unlink($f);
            @unlink(self::breakerErrorFile($role));
        }
        return false;
    }

    public static function tripBreaker(string $role, string $reason = ''): void
    {
        $until = time() + self::BREAKER_TTL;
        self::$breakerUntil[$role] = $until;
        unset(self::$clients[$role]);
        @file_put_contents(self::breakerFile($role), (string)$until);
        if ($reason !== '') {
            @file_put_contents(self::breakerErrorFile($role), $reason);
            error_log("[Redis:{$role}] Circuit breaker opened for " . self::BREAKER_TTL . "s: {$reason}");
        }
    }

    public static function resetBreaker(string $role): void
    {
        unset(self::$breakerUntil[$role], self::$clients[$role]);
        $f = self::breakerFile($role);
        if (is_file($f)) {
            @unlink($f);
        }
        $ef = self::breakerErrorFile($role);
        if (is_file($ef)) {
            @unlink($ef);
        }
    }

    public static function lastError(string $role): ?string
    {
        if (!self::isBreakerOpen($role)) {
            return null;
        }
        $ef = self::breakerErrorFile($role);
        if (is_file($ef)) {
            $msg = trim((string)@file_get_contents($ef));
            return $msg !== '' ? $msg : null;
        }
        return null;
    }

    public static function breakerState(string $role): string
    {
        return self::isBreakerOpen($role) ? 'open' : 'closed';
    }

    /**
     * Lazy-connect and return Redis or Predis client for role ('cache'|'state'), or null on failure.
     */
    public static function get(string $role)
    {
        if (isset(self::$clients[$role])) {
            return self::$clients[$role];
        }
        if (self::isBreakerOpen($role)) {
            return null;
        }

        $cfg = self::roleConfig($role);
        try {
            $client = self::connectRole($role, $cfg);
            self::$clients[$role] = $client;
            return $client;
        } catch (Throwable $e) {
            self::tripBreaker($role, $e->getMessage());
            return null;
        }
    }

    public static function isHealthy(string $role): bool
    {
        $c = self::get($role);
        if (!$c) return false;
        try {
            $res = $c->ping();
            return $res === true || strtoupper((string)$res) === 'PONG' || str_contains((string)$res, 'PONG');
        } catch (Throwable $e) {
            self::tripBreaker($role, $e->getMessage());
            return false;
        }
    }

    private static function connectRole(string $role, array $cfg)
    {
        $mode = $cfg['mode'];
        $hasExtRedis = extension_loaded('redis');

        if ($mode === 'cluster') {
            $seeds = array_values(array_filter(array_map('trim', explode(',', $cfg['nodes']))));
            if (empty($seeds)) {
                $seeds = [($cfg['tls'] ? 'tls://' : '') . $cfg['host'] . ':' . $cfg['port']];
            }
            if ($hasExtRedis && class_exists('RedisCluster')) {
                $auth = $cfg['password'] !== ''
                    ? ($cfg['username'] !== '' ? [$cfg['username'], $cfg['password']] : $cfg['password'])
                    : null;
                return new RedisCluster(null, $seeds, self::CONNECT_TIMEOUT, self::READ_TIMEOUT, true, $auth);
            }
            if (class_exists('Predis\\Client')) {
                $opts = ['cluster' => 'redis', 'parameters' => ['timeout' => self::CONNECT_TIMEOUT, 'read_write_timeout' => self::READ_TIMEOUT]];
                if ($cfg['password'] !== '') $opts['parameters']['password'] = $cfg['password'];
                if ($cfg['username'] !== '') $opts['parameters']['username'] = $cfg['username'];
                return new Predis\Client($seeds, $opts);
            }
            throw new RuntimeException('No Redis cluster driver available.');
        }

        if ($mode === 'sentinel') {
            $nodes = array_values(array_filter(array_map('trim', explode(',', $cfg['nodes']))));
            $masterName = $cfg['sentinel_master'] ?: 'mymaster';
            if ($hasExtRedis && class_exists('RedisSentinel')) {
                $resolvedHost = $cfg['host'];
                $resolvedPort = $cfg['port'];
                foreach ($nodes as $n) {
                    [$sh, $sp] = array_pad(explode(':', $n, 2), 2, 26379);
                    try {
                        $s = new RedisSentinel(['host' => $sh, 'port' => (int)$sp, 'connectTimeout' => self::CONNECT_TIMEOUT]);
                        $addr = $s->getMasterAddrByName($masterName);
                        if (is_array($addr) && count($addr) >= 2) {
                            $resolvedHost = $addr[0];
                            $resolvedPort = (int)$addr[1];
                            break;
                        }
                    } catch (Throwable $e) {}
                }
                $cfg['host'] = $resolvedHost;
                $cfg['port'] = $resolvedPort;
            } elseif (class_exists('Predis\\Client') && !empty($nodes)) {
                $sentinels = array_map(fn($n) => str_contains($n, '://') ? $n : "tcp://{$n}", $nodes);
                $opts = ['replication' => 'sentinel', 'service' => $masterName, 'parameters' => ['timeout' => self::CONNECT_TIMEOUT, 'read_write_timeout' => self::READ_TIMEOUT, 'database' => $cfg['db']]];
                if ($cfg['password'] !== '') $opts['parameters']['password'] = $cfg['password'];
                return new Predis\Client($sentinels, $opts);
            }
        }

        // Standalone (default)
        if ($hasExtRedis && class_exists('Redis')) {
            $r = new Redis();
            $host = ($cfg['tls'] ? 'tls://' : '') . $cfg['host'];
            $ok = @$r->pconnect($host, $cfg['port'], self::CONNECT_TIMEOUT, "jp_{$role}");
            if (!$ok) {
                throw new RuntimeException("pconnect failed to {$host}:{$cfg['port']}");
            }
            $r->setOption(Redis::OPT_READ_TIMEOUT, self::READ_TIMEOUT);
            if ($cfg['password'] !== '') {
                $authArg = $cfg['username'] !== '' ? [$cfg['username'], $cfg['password']] : $cfg['password'];
                if (!$r->auth($authArg)) {
                    throw new RuntimeException('Redis AUTH failed');
                }
            }
            if ($cfg['db'] > 0) {
                $r->select($cfg['db']);
            }
            return $r;
        }

        if (class_exists('Predis\\Client')) {
            $params = [
                'scheme'             => $cfg['tls'] ? 'tls' : 'tcp',
                'host'               => $cfg['host'],
                'port'               => $cfg['port'],
                'database'           => $cfg['db'],
                'timeout'            => self::CONNECT_TIMEOUT,
                'read_write_timeout' => self::READ_TIMEOUT,
                'persistent'         => "jp_{$role}",
            ];
            if ($cfg['password'] !== '') $params['password'] = $cfg['password'];
            if ($cfg['username'] !== '') $params['username'] = $cfg['username'];
            $c = new Predis\Client($params);
            $c->connect();
            return $c;
        }

        throw new RuntimeException('Neither ext-redis nor predis/predis is installed.');
    }

    /**
     * Evaluate a Lua script uniformly across phpredis and Predis.
     */
    public static function evalLua(string $role, string $script, array $keys = [], array $args = [])
    {
        $client = self::get($role);
        if (!$client) return null;

        try {
            if (extension_loaded('redis') && ($client instanceof Redis || $client instanceof RedisCluster)) {
                return $client->eval($script, array_merge($keys, $args), count($keys));
            }
            // Predis: eval($script, $numkeys, ...$keysAndArgs)
            return $client->eval($script, count($keys), ...array_merge($keys, $args));
        } catch (Throwable $e) {
            self::tripBreaker($role, $e->getMessage());
            return null;
        }
    }

    /**
     * Cluster-safe key scanner (never uses KEYS).
     */
    public static function scanKeys(string $role, string $pattern, int $batch = 200): array
    {
        $client = self::get($role);
        if (!$client) return [];
        $found = [];

        try {
            if (extension_loaded('redis') && $client instanceof RedisCluster) {
                foreach ($client->_masters() as $master) {
                    $it = null;
                    while ($keys = $client->scan($it, $master, $pattern, $batch)) {
                        foreach ($keys as $k) $found[] = $k;
                        if (count($found) >= 10000) break 2;
                    }
                }
                return $found;
            }

            if (extension_loaded('redis') && $client instanceof Redis) {
                $it = null;
                while ($keys = $client->scan($it, $pattern, $batch)) {
                    foreach ($keys as $k) $found[] = $k;
                    if (count($found) >= 10000) break;
                }
                return $found;
            }

            // Predis SCAN loop
            $cursor = '0';
            do {
                $res = $client->scan($cursor, ['MATCH' => $pattern, 'COUNT' => $batch]);
                $cursor = (string)($res[0] ?? '0');
                foreach (($res[1] ?? []) as $k) {
                    $found[] = $k;
                }
                if (count($found) >= 10000) break;
            } while ($cursor !== '0');
        } catch (Throwable $e) {
            self::tripBreaker($role, $e->getMessage());
        }

        return $found;
    }

    /**
     * Unlink keys in batches across phpredis / Predis.
     */
    public static function unlinkKeys(string $role, array $keys): int
    {
        if (empty($keys)) return 0;
        $client = self::get($role);
        if (!$client) return 0;
        $deleted = 0;
        try {
            foreach (array_chunk($keys, 200) as $chunk) {
                if (method_exists($client, 'unlink')) {
                    $deleted += (int)$client->unlink($chunk);
                } else {
                    $deleted += (int)$client->del($chunk);
                }
            }
        } catch (Throwable $e) {
            self::tripBreaker($role, $e->getMessage());
        }
        return $deleted;
    }

    /**
     * Return safe, fail-open diagnostic stats for a Redis role.
     */
    public static function stats(string $role): array
    {
        $base = [
            'healthy' => self::isHealthy($role),
            'breaker' => self::breakerState($role),
            'error'   => self::lastError($role),
            'used_memory_human' => null,
            'connected_clients' => null,
            'uptime_in_seconds' => null,
            'hit_rate_pct'      => null,
            'keys_count'        => null,
        ];
        $client = self::get($role);
        if (!$client) {
            return $base;
        }
        try {
            $info = $client->info();
            if (is_array($info)) {
                $flat = [];
                foreach ($info as $k => $v) {
                    if (is_array($v)) {
                        foreach ($v as $sk => $sv) {
                            $flat[$sk] = $sv;
                        }
                    } else {
                        $flat[$k] = $v;
                    }
                }
                $base['used_memory_human'] = $flat['used_memory_human'] ?? null;
                $base['connected_clients'] = isset($flat['connected_clients']) ? (int)$flat['connected_clients'] : null;
                $base['uptime_in_seconds'] = isset($flat['uptime_in_seconds']) ? (int)$flat['uptime_in_seconds'] : null;
                $hits   = (int)($flat['keyspace_hits'] ?? 0);
                $misses = (int)($flat['keyspace_misses'] ?? 0);
                if ($hits + $misses > 0) {
                    $base['hit_rate_pct'] = round(($hits / ($hits + $misses)) * 100, 1);
                }
            }
            if (method_exists($client, 'dbSize')) {
                $base['keys_count'] = (int)$client->dbSize();
            } elseif (method_exists($client, 'dbsize')) {
                $base['keys_count'] = (int)$client->dbsize();
            }
        } catch (Throwable $e) {
            // Fail-open diagnostics
        }
        return $base;
    }
}
