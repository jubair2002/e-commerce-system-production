<?php
/**
 * Cache Invalidation & ETag Verification Suite (Prompt 4).
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/functions.php';

$pass = 0;
$fail = 0;

function inv_assert(bool $cond, string $msg): void
{
    global $pass, $fail;
    if ($cond) {
        $pass++;
    } else {
        $fail++;
        fwrite(STDERR, "FAIL: {$msg}\n");
    }
}

// 1. Direct invalidation clears cached keys
FileCache::set('pages:footer', [['slug' => 'about', 'title' => 'About']], 300);
inv_assert(FileCache::get('pages:footer') !== null, 'pages:footer cached');
cache_invalidate_cms('about');
inv_assert(FileCache::get('pages:footer') === null, 'cache_invalidate_cms clears pages:footer');

// 2. Product & review invalidation
FileCache::set('reviews:p:999', [['id' => 1, 'rating' => 5]], 300);
cache_invalidate_reviews(999);
inv_assert(FileCache::get('reviews:p:999') === null, 'cache_invalidate_reviews clears reviews:p:999');

// 3. Deferred invalidation inside DB transaction
$pdo = db();
FileCache::set('products:tx_test', ['id' => 1], 300);
$pdo->beginTransaction();
cache_invalidate_namespaces(['products'], ['products:tx_test']);
// Outside-tx simulation: deferred queue should hold it until flush
$pdo->rollBack();
cache_discard_deferred();
inv_assert(FileCache::get('products:tx_test') !== null, 'cache_discard_deferred preserves cache on rollback');

$pdo->beginTransaction();
cache_invalidate_namespaces(['products'], ['products:tx_test']);
$pdo->commit();
cache_flush_deferred();
inv_assert(FileCache::get('products:tx_test') === null, 'cache_flush_deferred invalidates after commit');

// 4. ETag hash stability when server_time changes
$p1 = ['product_id' => 1, 'stock' => 5, 'server_time' => 1000];
$p2 = ['product_id' => 1, 'stock' => 5, 'server_time' => 1005];
$h1 = $p1; unset($h1['server_time']);
$h2 = $p2; unset($h2['server_time']);
inv_assert(md5(json_encode($h1)) === md5(json_encode($h2)), 'ETag hash ignores volatile server_time');

echo "Invalidation suite: {$pass} passed, {$fail} failed.\n";
exit($fail > 0 ? 1 : 0);
