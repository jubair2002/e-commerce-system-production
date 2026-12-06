<?php
/**
 * FileCache — Backward-compatible Cache Facade.
 *
 * Preserves the static FileCache API while routing operations to the
 * configured driver (CACHE_DRIVER=file|redis|none) via CacheInterface.
 */

require_once __DIR__ . '/cache/CacheInterface.php';
require_once __DIR__ . '/cache/ArrayCache.php';
require_once __DIR__ . '/cache/NullCache.php';
require_once __DIR__ . '/cache/FileCacheDriver.php';
require_once __DIR__ . '/cache/ConnectionManager.php';
require_once __DIR__ . '/cache/RedisCache.php';
require_once __DIR__ . '/cache/helpers.php';

final class FileCache
{
    /** Version prefix prepended to all keys. */
    public const VERSION = 'v2:';

    private static ?CacheInterface $driver = null;
    private static ?FileCacheDriver $fileDriver = null;

    private static function fileDriver(): FileCacheDriver
    {
        if (self::$fileDriver === null) {
            self::$fileDriver = new FileCacheDriver();
        }
        return self::$fileDriver;
    }

    public static function driver(): CacheInterface
    {
        if (self::$driver !== null) {
            return self::$driver;
        }

        $mode = strtolower((string)(function_exists('env') ? env('CACHE_DRIVER', 'file') : (getenv('CACHE_DRIVER') ?: 'file')));
        $isShared = shared_state_enabled();
        if ($mode === 'redis') {
            self::$driver = new RedisCache($isShared ? new NullCache() : self::fileDriver());
        } elseif ($mode === 'none' || $mode === 'null' || $isShared) {
            self::$driver = new NullCache();
        } else {
            self::$driver = self::fileDriver();
        }

        return self::$driver;
    }

    /**
     * Reset cached driver instance (used by tests when changing CACHE_DRIVER).
     */
    public static function resetDriver(?CacheInterface $custom = null): void
    {
        self::$driver = $custom;
        self::$fileDriver = null;
    }

    public static function getStorageDir(): string
    {
        return self::fileDriver()->getStorageDir();
    }

    public static function normalizeKey(string $key): string
    {
        return self::fileDriver()->normalizeKey($key);
    }

    public static function getFilePath(string $normalizedKey): string
    {
        return self::fileDriver()->getFilePath($normalizedKey);
    }

    public static function get(string $key, $default = null)
    {
        return self::driver()->get($key, $default);
    }

    public static function set(string $key, $value, int $ttl = 300): bool
    {
        return self::driver()->set($key, $value, $ttl);
    }

    public static function delete(string $key): bool
    {
        return self::driver()->delete($key);
    }

    public static function deletePattern(string $pattern): int
    {
        return self::driver()->deletePattern($pattern);
    }

    public static function remember(string $key, int $ttl, callable $fn)
    {
        return self::driver()->remember($key, $ttl, $fn);
    }

    public static function flush(): bool
    {
        return self::driver()->flush();
    }
}
