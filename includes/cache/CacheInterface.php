<?php
/**
 * Cache driver contract for FileCache facade.
 */
interface CacheInterface
{
    public function get(string $key, $default = null);

    public function set(string $key, $value, int $ttl = 300): bool;

    public function delete(string $key): bool;

    public function deletePattern(string $pattern): int;

    public function remember(string $key, int $ttl, callable $callback, bool $negativeCache = false);

    public function rememberSwr(string $key, int $ttl, int $staleTtl, callable $callback);

    public function flush(): bool;

    public function bumpNamespace(string $ns): int;

    public function stats(): array;
}
