<?php
/**
 * NullCache driver (CACHE_DRIVER=none).
 */
final class NullCache implements CacheInterface
{
    public function get(string $key, $default = null)
    {
        return $default;
    }

    public function set(string $key, $value, int $ttl = 300): bool
    {
        return false;
    }

    public function delete(string $key): bool
    {
        return true;
    }

    public function deletePattern(string $pattern): int
    {
        return 0;
    }

    public function remember(string $key, int $ttl, callable $callback, bool $negativeCache = false)
    {
        return $callback();
    }

    public function rememberSwr(string $key, int $ttl, int $staleTtl, callable $callback)
    {
        return $callback();
    }

    public function flush(): bool
    {
        return true;
    }

    public function bumpNamespace(string $ns): int
    {
        return 1;
    }

    public function stats(): array
    {
        return [];
    }
}
