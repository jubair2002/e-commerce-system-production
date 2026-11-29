<?php
/**
 * Static Redis Architecture Linter.
 *
 * Enforces Prompt 0 invariants:
 *  1. Only includes/cache/ConnectionManager.php may reference Redis/Predis classes.
 *  2. No raw KEYS *, FLUSHALL, or FLUSHDB calls in application code.
 *  3. No PHP serialize()/unserialize() on objects in RedisCache.php.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit(1);
}

$root = dirname(__DIR__);
$scanDirs = ['includes', 'admin', 'api', 'storefront', 'cron', 'bin', 'config'];
$violations = [];

foreach ($scanDirs as $dir) {
    $fullDir = $root . '/' . $dir;
    if (!is_dir($fullDir)) {
        continue;
    }
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($fullDir, FilesystemIterator::SKIP_DOTS)
    );
    foreach ($it as $file) {
        if (!$file->isFile() || $file->getExtension() !== 'php') {
            continue;
        }
        $rel = str_replace($root . '/', '', $file->getPathname());
        if (str_starts_with($rel, 'includes/lib/') || $rel === 'bin/redis-lint.php') {
            continue;
        }
        $content = file_get_contents($file->getPathname());
        if ($content === false) {
            continue;
        }

        // Rule 1: Only ConnectionManager.php may reference Redis/RedisCluster/RedisSentinel/Predis\Client
        if ($rel !== 'includes/cache/ConnectionManager.php') {
            if (preg_match('/\b(new\s+Redis(?:Cluster|Sentinel)?|RedisCluster::|RedisSentinel::|Predis\\\\Client)\b/', $content, $m)) {
                $violations[] = "{$rel}: Direct Redis/Predis class reference ({$m[1]}) outside ConnectionManager.php";
            }
        }

        // Rule 2: No dangerous Redis commands
        if ($rel !== 'includes/cache/ConnectionManager.php') {
            if (preg_match('/->\s*(keys|flushAll|flushDB)\s*\(/i', $content, $m)) {
                $violations[] = "{$rel}: Forbidden Redis command ->{$m[1]}()";
            }
        }

        // Rule 3: No serialize/unserialize in RedisCache.php
        if ($rel === 'includes/cache/RedisCache.php') {
            if (preg_match('/\b(serialize|unserialize)\s*\(/', $content, $m) && !str_contains($m[0], 'igbinary_')) {
                // Check line-by-line to ignore igbinary_serialize / igbinary_unserialize
                foreach (explode("\n", $content) as $ln => $line) {
                    if (preg_match('/(?<![a-zA-Z0-9_])(serialize|unserialize)\s*\(/', $line)) {
                        $violations[] = "{$rel}:" . ($ln + 1) . ": Forbidden PHP serialize()/unserialize() in RedisCache";
                    }
                }
            }
        }
    }
}

if (!empty($violations)) {
    foreach ($violations as $v) {
        fwrite(STDERR, "LINT VIOLATION: {$v}\n");
    }
    exit(1);
}

echo "Redis architecture lint passed (0 violations).\n";
exit(0);
