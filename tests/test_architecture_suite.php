<?php
/**
 * Architecture & Dependency Checker Test Suite
 */

declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/bin/check-architecture.php';

$passed = 0;
$failed = 0;

function arch_assert(string $label, bool $cond, string $detail = ''): void
{
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "  [PASS] {$label}\n";
    } else {
        $failed++;
        echo "  [FAIL] {$label}" . ($detail !== '' ? " - {$detail}" : '') . "\n";
    }
}

echo "==========================================================\n";
echo "Architecture Boundary & PSR-4 Structure Test Suite\n";
echo "==========================================================\n";

// 1. Required directories and READMEs exist, no top-level vendor/ source folder committed
foreach (['src/Domain', 'src/Admin', 'src/Seller', 'src/Support'] as $dir) {
    arch_assert("{$dir}/README.md exists", is_file($root . '/' . $dir . '/README.md'));
}
arch_assert('CODEOWNERS exists', is_file($root . '/CODEOWNERS'));
arch_assert('docs/ARCHITECTURE.md exists', is_file($root . '/docs/ARCHITECTURE.md'));

// 2. composer.json maps App\\ to src/ and autoloader resolves App\Storage alongside new layers
$composer = json_decode((string)file_get_contents($root . '/composer.json'), true);
arch_assert('composer.json maps App\\ PSR-4 prefix to src/',
    ($composer['autoload']['psr-4']['App\\'] ?? '') === 'src/');

if (is_file($root . '/vendor/autoload.php')) {
    require_once $root . '/vendor/autoload.php';
    arch_assert('Composer autoloads existing App\\Storage\\StorageConfig',
        class_exists(\App\Storage\StorageConfig::class));
}

// 3. Real repository passes bin/check-architecture.php with 0 violations
$repoViolations = scan_architecture_violations($root);
arch_assert('Repository has 0 architecture dependency violations', empty($repoViolations),
    json_encode($repoViolations));

$cliRc = 0;
$cliOut = [];
exec('php ' . escapeshellarg($root . '/bin/check-architecture.php') . ' 2>&1', $cliOut, $cliRc);
arch_assert('bin/check-architecture.php CLI exits 0 on repository', $cliRc === 0, implode("\n", $cliOut));

// 4. Synthetic violation detection for every boundary rule
$tmpProj = sys_get_temp_dir() . '/jp_arch_test_' . uniqid();
try {
    $samples = [
        'src/Domain/OrderRule.php'      => "<?php\nnamespace App\\Domain;\nuse App\\Admin\\OrderAdmin;\n",
        'src/Domain/StockRule.php'      => "<?php\nnamespace App\\Domain;\nrequire_once __DIR__ . '/../../storefront/shop/index.php';\n",
        'src/Admin/BadAdmin.php'        => "<?php\nnamespace App\\Admin;\nuse App\\Seller\\Payout;\n",
        'src/Seller/BadSeller.php'      => "<?php\nnamespace App\\Seller;\nuse App\\Admin\\Users;\n",
        'storefront/shop/BadShop.php'   => "<?php\nuse App\\Admin\\Dashboard;\n",
        'account/BadAccount.php'        => "<?php\nuse App\\Seller\\VendorPanel;\n",
        'api/BadApi.php'                => "<?php\nrequire_once __DIR__ . '/../admin/includes/auth.php';\n",
        'src/Domain/CleanRule.php'      => "<?php\nnamespace App\\Domain;\n// App\\Admin in comment must be ignored\n",
        'src/Admin/CleanAdmin.php'      => "<?php\nnamespace App\\Admin;\nuse App\\Domain\\Order;\nuse App\\Support\\Panel;\n",
        'storefront/shop/CleanShop.php' => "<?php\nuse App\\Domain\\Cart;\nuse App\\Support\\Url;\n",
    ];
    foreach ($samples as $rel => $content) {
        $full = $tmpProj . '/' . $rel;
        @mkdir(dirname($full), 0775, true);
        file_put_contents($full, $content);
    }

    $v = scan_architecture_violations($tmpProj);
    $vFiles = array_column($v, 'file');
    arch_assert('Detects Domain -> Admin violation with file:line',
        in_array('src/Domain/OrderRule.php', $vFiles, true));
    arch_assert('Detects Domain -> storefront require violation',
        in_array('src/Domain/StockRule.php', $vFiles, true));
    arch_assert('Detects Admin -> Seller violation',
        in_array('src/Admin/BadAdmin.php', $vFiles, true));
    arch_assert('Detects Seller -> Admin violation',
        in_array('src/Seller/BadSeller.php', $vFiles, true));
    arch_assert('Detects storefront -> Admin violation',
        in_array('storefront/shop/BadShop.php', $vFiles, true));
    arch_assert('Detects account -> Seller violation',
        in_array('account/BadAccount.php', $vFiles, true));
    arch_assert('Detects api -> admin include violation',
        in_array('api/BadApi.php', $vFiles, true));
    arch_assert('Allows valid dependencies and ignores comments',
        !in_array('src/Domain/CleanRule.php', $vFiles, true)
        && !in_array('src/Admin/CleanAdmin.php', $vFiles, true)
        && !in_array('storefront/shop/CleanShop.php', $vFiles, true)
    );
} finally {
    // Cleanup temp tree
    if (is_dir($tmpProj)) {
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($tmpProj, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($tmpProj);
    }
}

echo "==========================================================\n";
echo "Results: {$passed} passed, {$failed} failed\n";
echo "==========================================================\n";

exit($failed > 0 ? 1 : 0);
