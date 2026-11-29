<?php
/**
 * Per-request L1 in-memory array cache.
 */
final class ArrayCache
{
    private array $store = [];

    public function has(string $key): bool
    {
        if (!array_key_exists($key, $this->store)) {
            return false;
        }
        $exp = $this->store[$key]['exp'];
        if ($exp > 0 && $exp < time()) {
            unset($this->store[$key]);
            return false;
        }
        return true;
    }

    public function get(string $key, $default = null)
    {
        if (!$this->has($key)) {
            return $default;
        }
        return $this->store[$key]['data'];
    }

    public function set(string $key, $value, int $ttl = 300): void
    {
        $this->store[$key] = [
            'exp'  => $ttl > 0 ? (time() + $ttl) : 0,
            'data' => $value,
        ];
    }

    public function delete(string $key): void
    {
        unset($this->store[$key]);
    }

    public function clear(): void
    {
        $this->store = [];
    }
}
