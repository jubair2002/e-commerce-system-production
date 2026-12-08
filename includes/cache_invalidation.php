<?php
/**
 * Central Cache Invalidation & Deferred-in-Transaction Flush.
 *
 * Ensures cache bumps/deletes never mask uncommitted DB writes and always
 * fire cleanly after commit (or immediately outside transactions).
 */

final class CacheInvalidator
{
    private static array $deferredNamespaces = [];
    private static array $deferredKeys = [];

    private static function inTx(): bool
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

    public static function invalidate(array $namespaces, array $keys = []): void
    {
        if (self::inTx()) {
            foreach ($namespaces as $ns) {
                self::$deferredNamespaces[$ns] = true;
            }
            foreach ($keys as $k) {
                self::$deferredKeys[$k] = true;
            }
            return;
        }

        self::applyNow($namespaces, $keys);
    }

    public static function flushDeferred(): void
    {
        if (empty(self::$deferredNamespaces) && empty(self::$deferredKeys)) {
            return;
        }
        $ns = array_keys(self::$deferredNamespaces);
        $keys = array_keys(self::$deferredKeys);
        self::$deferredNamespaces = [];
        self::$deferredKeys = [];
        self::applyNow($ns, $keys);
    }

    public static function discardDeferred(): void
    {
        self::$deferredNamespaces = [];
        self::$deferredKeys = [];
    }

    private static function applyNow(array $namespaces, array $keys): void
    {
        if (!class_exists('FileCache', false)) {
            return;
        }
        foreach (array_unique($namespaces) as $ns) {
            if (function_exists('cache_bump')) {
                cache_bump($ns);
            }
            FileCache::deletePattern($ns . ':*');
        }
        foreach (array_unique($keys) as $k) {
            FileCache::delete($k);
        }
    }
}

function cache_invalidate_namespaces(array $namespaces, array $keys = []): void
{
    CacheInvalidator::invalidate($namespaces, $keys);
}

function cache_flush_deferred(): void
{
    CacheInvalidator::flushDeferred();
}

function cache_discard_deferred(): void
{
    CacheInvalidator::discardDeferred();
}

function cache_invalidate_product(?int $productId = null, ?string $slug = null): void
{
    $keys = [];
    if ($productId !== null && $productId > 0) {
        $keys[] = "availability:p:{$productId}:0";
        $keys[] = "availability:p:{$productId}:1";
        $keys[] = "reviews:p:{$productId}";
    }
    if ($slug !== null && $slug !== '') {
        $keys[] = "product:slug:{$slug}";
    }
    CacheInvalidator::invalidate(['products', 'home', 'shop', 'search', 'availability', 'sitemap'], $keys);
}

function cache_invalidate_category(): void
{
    CacheInvalidator::invalidate(['categories', 'shop', 'home', 'search', 'sitemap'], ['categories:tree']);
}

function cache_invalidate_cms(?string $slug = null): void
{
    $keys = ['pages:footer'];
    if ($slug !== null && $slug !== '') {
        $keys[] = "pages:{$slug}";
    }
    CacheInvalidator::invalidate(['pages', 'sitemap'], $keys);
}

function cache_invalidate_banners(): void
{
    CacheInvalidator::invalidate(['banners', 'home']);
}

function cache_invalidate_shipping(): void
{
    CacheInvalidator::invalidate(['shipping']);
}

function cache_invalidate_reviews(?int $productId = null): void
{
    $keys = [];
    if ($productId !== null && $productId > 0) {
        $keys[] = "reviews:p:{$productId}";
    }
    CacheInvalidator::invalidate(['reviews', 'products'], $keys);
}

function cache_invalidate_vendor(?int $vendorId = null): void
{
    CacheInvalidator::invalidate(['products', 'home', 'shop', 'search', 'availability', 'sitemap', 'categories']);
}

if (function_exists('hook_on')) {
    hook_on('stock.changed', static function (array $payload = []): void {
        $pid = isset($payload['product_id']) ? (int)$payload['product_id'] : null;
        $keys = [];
        if ($pid !== null && $pid > 0) {
            $keys[] = "availability:p:{$pid}:0";
            $keys[] = "availability:p:{$pid}:1";
        }
        CacheInvalidator::invalidate(['products', 'shop', 'home', 'availability'], $keys);
    });

    foreach (['vendor.suspended', 'vendor.activated', 'vendor.product.approved', 'vendor.product.rejected', 'vendor.product.held'] as $vEvent) {
        hook_on($vEvent, static function (array $payload = []): void {
            $vid = isset($payload['vendor_id']) ? (int)$payload['vendor_id'] : null;
            cache_invalidate_vendor($vid);
        });
    }
}
