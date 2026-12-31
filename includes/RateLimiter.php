<?php
/**
 * RateLimiter — Fixed-window rate limiter on Redis 'state' role (Lua atomic INCR+EXPIRE)
 * with automatic fail-open fallback to local file counters in sys_get_temp_dir().
 */
final class RateLimiter
{
    private static function useRedis(): bool
    {
        $driver = strtolower((string)(function_exists('env') ? env('RATE_LIMIT_DRIVER', 'file') : (getenv('RATE_LIMIT_DRIVER') ?: 'file')));
        return $driver === 'redis' && class_exists('ConnectionManager', false) && ConnectionManager::get('state') !== null;
    }

    private static function redisKey(string $bucket): string
    {
        return ConnectionManager::prefix() . '{rl}:' . sha1($bucket);
    }

    private static function filePath(string $bucket): string
    {
        $dir = rtrim(sys_get_temp_dir(), '/\\') . '/jp_ratelimit';
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        return $dir . '/' . sha1($bucket) . '.rl';
    }

    public static function hit(string $bucket, int $decaySeconds = 900): int
    {
        $decaySeconds = max(1, $decaySeconds);
        if (self::useRedis()) {
            $res = ConnectionManager::evalLua(
                'state',
                "local c = redis.call('incr', KEYS[1])\nif c == 1 then redis.call('expire', KEYS[1], tonumber(ARGV[1])) end\nreturn c",
                [self::redisKey($bucket)],
                [(string)$decaySeconds]
            );
            if ($res !== null) {
                return (int)$res;
            }
        }

        // File fallback
        $file = self::filePath($bucket);
        $fp = @fopen($file, 'c+');
        if ($fp === false) {
            return 1;
        }
        @flock($fp, LOCK_EX);
        $raw = stream_get_contents($fp);
        $data = $raw ? @json_decode($raw, true) : null;
        $now = time();
        if (!is_array($data) || ($data['exp'] ?? 0) <= $now) {
            $data = ['count' => 1, 'exp' => $now + $decaySeconds];
        } else {
            $data['count'] = (int)($data['count'] ?? 0) + 1;
        }
        ftruncate($fp, 0);
        rewind($fp);
        fwrite($fp, json_encode($data));
        @flock($fp, LOCK_UN);
        @fclose($fp);
        return (int)$data['count'];
    }

    public static function count(string $bucket, int $decaySeconds = 900): int
    {
        if (self::useRedis()) {
            $client = ConnectionManager::get('state');
            if ($client !== null) {
                try {
                    $val = $client->get(self::redisKey($bucket));
                    return ($val === false || $val === null) ? 0 : (int)$val;
                } catch (Throwable $e) {
                    ConnectionManager::tripBreaker('state', $e->getMessage());
                }
            }
        }

        $file = self::filePath($bucket);
        if (!is_file($file)) {
            return 0;
        }
        $raw = @file_get_contents($file);
        $data = $raw ? @json_decode($raw, true) : null;
        if (!is_array($data) || ($data['exp'] ?? 0) <= time()) {
            return 0;
        }
        return (int)($data['count'] ?? 0);
    }

    public static function tooManyAttempts(string $bucket, int $maxAttempts, int $decaySeconds = 900): bool
    {
        return self::count($bucket, $decaySeconds) >= $maxAttempts;
    }

    /**
     * Atomically check and increment. Returns true if allowed, false if rate-limited.
     */
    public static function attempt(string $bucket, int $maxAttempts, int $decaySeconds = 900): bool
    {
        if (self::tooManyAttempts($bucket, $maxAttempts, $decaySeconds)) {
            return false;
        }
        $count = self::hit($bucket, $decaySeconds);
        return $count <= $maxAttempts;
    }

    public static function clear(string $bucket): void
    {
        if (self::useRedis()) {
            ConnectionManager::unlinkKeys('state', [self::redisKey($bucket)]);
        }
        $file = self::filePath($bucket);
        if (is_file($file)) {
            @unlink($file);
        }
    }
}

if (!function_exists('auth_is_rate_limited')) {
    /**
     * Check whether an authentication attempt should be rate-limited.
     *
     * RateLimiter picks Redis or files itself, so its counters are read for every driver. The
     * auth_attempts table alone is not enough: it has no scope for admin, seller or OTP attempts.
     */
    function auth_is_rate_limited(string $scope, string $identifier, string $ip): bool
    {
        $identifier = strtolower(trim($identifier));
        if ($identifier !== '' && RateLimiter::tooManyAttempts("auth:{$scope}:id:{$identifier}", 5, 900)) {
            return true;
        }
        if ($ip !== '' && RateLimiter::tooManyAttempts("auth:{$scope}:ip:{$ip}", 20, 900)) {
            return true;
        }
        if (function_exists('auth_rate_limited')) {
            return auth_rate_limited($scope, $identifier, $ip);
        }
        return false;
    }
}
