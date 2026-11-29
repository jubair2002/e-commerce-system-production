<?php
/**
 * File-based Cache Driver (atomic tmp+rename, 2-char sub-sharding, L1 ArrayCache).
 */
final class FileCacheDriver implements CacheInterface
{
    public const VERSION = 'v2:';

    private ?string $storageDir = null;
    private ArrayCache $l1;
    private array $nsStats = [];

    public function __construct(?string $storageDir = null)
    {
        $this->storageDir = $storageDir;
        $this->l1 = new ArrayCache();
    }

    public function getStorageDir(): string
    {
        if ($this->storageDir === null) {
            $root = defined('ROOT_PATH') ? ROOT_PATH : dirname(__DIR__, 2);
            $this->storageDir = $root . '/storage/cache';
        }
        if (!is_dir($this->storageDir)) {
            @mkdir($this->storageDir, 0775, true);
        }
        return $this->storageDir;
    }

    public function normalizeKey(string $key): string
    {
        if (str_starts_with($key, self::VERSION)) {
            return $key;
        }
        return self::VERSION . ltrim($key, ':');
    }

    public function getFilePath(string $normalizedKey): string
    {
        $hash = sha1($normalizedKey);
        $subDir = $this->getStorageDir() . '/' . substr($hash, 0, 2);
        if (!is_dir($subDir)) {
            @mkdir($subDir, 0775, true);
        }
        return $subDir . '/' . $hash . '.cache';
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

    private function nsOf(string $key): string
    {
        $clean = str_starts_with($key, self::VERSION) ? substr($key, strlen(self::VERSION)) : $key;
        $pos = strpos($clean, ':');
        return $pos !== false ? substr($clean, 0, $pos) : 'default';
    }

    private function stat(string $ns, string $metric): void
    {
        $this->nsStats[$ns][$metric] = ($this->nsStats[$ns][$metric] ?? 0) + 1;
    }

    public function get(string $key, $default = null)
    {
        if ($this->inTx()) {
            return $default;
        }

        $normKey = $this->normalizeKey($key);
        $ns = $this->nsOf($normKey);

        if ($this->l1->has($normKey)) {
            $this->stat($ns, 'hits');
            return $this->l1->get($normKey);
        }

        $filePath = $this->getFilePath($normKey);
        if (!file_exists($filePath)) {
            $this->stat($ns, 'misses');
            return $default;
        }

        $content = @file_get_contents($filePath);
        if ($content === false || strlen($content) < 10) {
            $this->stat($ns, 'misses');
            return $default;
        }

        $payload = @unserialize($content, ['allowed_classes' => false]);
        if (!is_array($payload) || !isset($payload['exp'], $payload['key']) || !array_key_exists('data', $payload)) {
            @unlink($filePath);
            $this->stat($ns, 'misses');
            return $default;
        }

        if ($payload['key'] !== $normKey) {
            $this->stat($ns, 'misses');
            return $default;
        }

        if ($payload['exp'] > 0 && $payload['exp'] < time()) {
            @unlink($filePath);
            $this->stat($ns, 'misses');
            return $default;
        }

        $this->l1->set($normKey, $payload['data'], $payload['exp'] > 0 ? max(1, (int)$payload['exp'] - time()) : 0);
        $this->stat($ns, 'hits');
        return $payload['data'];
    }

    public function set(string $key, $value, int $ttl = 300): bool
    {
        if ($this->inTx()) {
            return false;
        }
        if (is_object($value)) {
            return false;
        }

        $normKey = $this->normalizeKey($key);
        $filePath = $this->getFilePath($normKey);
        $dir = dirname($filePath);

        $payload = [
            'key'  => $normKey,
            'exp'  => $ttl > 0 ? (time() + $ttl) : 0,
            'data' => $value,
        ];

        $serialized = serialize($payload);
        $tmpFile = @tempnam($dir, 'tmp_c_');
        if ($tmpFile === false) {
            return false;
        }

        if (@file_put_contents($tmpFile, $serialized, LOCK_EX) === false) {
            @unlink($tmpFile);
            return false;
        }

        @chmod($tmpFile, 0664);
        if (!@rename($tmpFile, $filePath)) {
            @unlink($tmpFile);
            return false;
        }

        $this->l1->set($normKey, $value, $ttl);
        return true;
    }

    public function delete(string $key): bool
    {
        $normKey = $this->normalizeKey($key);
        $this->l1->delete($normKey);
        $filePath = $this->getFilePath($normKey);
        if (file_exists($filePath)) {
            return @unlink($filePath);
        }
        return true;
    }

    public function deletePattern(string $pattern): int
    {
        $this->l1->clear();
        $dir = $this->getStorageDir();
        if (!is_dir($dir)) {
            return 0;
        }

        $prefix = str_starts_with($pattern, self::VERSION)
            ? $pattern
            : (self::VERSION . ltrim($pattern, ':'));

        $regexPattern = '/^' . str_replace(['\*', '\?'], ['.*', '.'], preg_quote($prefix, '/')) . '$/i';
        $deleted = 0;

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($iterator as $item) {
            if ($item->isFile() && $item->getExtension() === 'cache') {
                $content = @file_get_contents($item->getPathname());
                if ($content !== false) {
                    $payload = @unserialize($content, ['allowed_classes' => false]);
                    if (is_array($payload) && isset($payload['key'])) {
                        if (preg_match($regexPattern, $payload['key'])) {
                            if (@unlink($item->getPathname())) {
                                $deleted++;
                            }
                        }
                    } else {
                        @unlink($item->getPathname());
                    }
                }
            }
        }

        return $deleted;
    }

    public function remember(string $key, int $ttl, callable $callback, bool $negativeCache = false)
    {
        $sentinel = "__CACHE_MISS__";
        $val = $this->get($key, $sentinel);
        if ($val !== $sentinel) {
            return $val;
        }
        $fresh = $callback();
        if (!$this->inTx() && ($fresh !== null || $negativeCache)) {
            $this->set($key, $fresh, $ttl);
        }
        return $fresh;
    }

    public function rememberSwr(string $key, int $ttl, int $staleTtl, callable $callback)
    {
        return $this->remember($key, $ttl, $callback);
    }

    public function flush(): bool
    {
        $this->l1->clear();
        $dir = $this->getStorageDir();
        if (!is_dir($dir)) {
            return true;
        }
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $item) {
            if ($item->isFile() && $item->getExtension() === 'cache') {
                @unlink($item->getPathname());
            }
        }
        return true;
    }

    public function bumpNamespace(string $ns): int
    {
        $this->deletePattern($ns . ':*');
        return 1;
    }

    public function stats(): array
    {
        return $this->nsStats;
    }
}
