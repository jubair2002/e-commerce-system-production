<?php
/**
 * Layered Architecture & Dependency Boundary Checker (CLI / CI)
 *
 * Scans src/ and entry folders (admin, seller, storefront, account, api) for
 * dependency violations:
 *  - Domain (src/Domain) may not reference Admin, Seller, Support, storefront, account, or api
 *  - Admin (src/Admin, admin/) may not reference Seller, storefront, account, or api
 *  - Seller (src/Seller, seller/) may not reference Admin, storefront, account, or api
 *  - src/Admin and src/Seller may depend only on Domain and Support (within App\*)
 *  - storefront/, account/, api/ may use Domain and Support, never Admin or Seller
 *
 * Usage:
 *   php bin/check-architecture.php
 */

declare(strict_types=1);

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    echo "Forbidden: CLI only.\n";
    exit(1);
}

/**
 * Determine which architectural layer a relative path belongs to.
 */
function arch_layer_for_path(string $relPath): ?string
{
    $rel = ltrim(str_replace('\\', '/', $relPath), '/');
    $map = [
        'src/Domain/'  => 'domain',
        'src/Admin/'   => 'src_admin',
        'src/Seller/'  => 'src_seller',
        'src/Support/' => 'support',
        'src/Storage/' => 'storage',
        'admin/'       => 'entry_admin',
        'seller/'      => 'entry_seller',
        'storefront/'  => 'storefront',
        'account/'     => 'account',
        'api/'         => 'api',
    ];
    foreach ($map as $prefix => $layer) {
        if (str_starts_with($rel, $prefix)) {
            return $layer;
        }
    }
    return null;
}

/**
 * Return forbidden App\* namespace prefixes and forbidden path targets for a layer.
 *
 * @return array{forbidden_ns: string[], forbidden_paths: string[], allowed_app_ns: ?string[]}
 */
function arch_rules_for_layer(string $layer): array
{
    switch ($layer) {
        case 'domain':
            return [
                'forbidden_ns'    => ['App\\Admin', 'App\\Seller', 'App\\Support', 'App\\Storage'],
                'forbidden_paths' => ['admin', 'seller', 'storefront', 'account', 'api', 'src/Admin', 'src/Seller', 'src/Support', 'src/Storage'],
                'allowed_app_ns'  => ['App\\Domain'],
            ];
        case 'src_admin':
            return [
                'forbidden_ns'    => ['App\\Seller'],
                'forbidden_paths' => ['seller', 'storefront', 'account', 'api', 'src/Seller'],
                'allowed_app_ns'  => ['App\\Admin', 'App\\Domain', 'App\\Support'],
            ];
        case 'src_seller':
            return [
                'forbidden_ns'    => ['App\\Admin'],
                'forbidden_paths' => ['admin', 'storefront', 'account', 'api', 'src/Admin'],
                'allowed_app_ns'  => ['App\\Seller', 'App\\Domain', 'App\\Support'],
            ];
        case 'entry_admin':
            return [
                'forbidden_ns'    => ['App\\Seller'],
                'forbidden_paths' => ['seller', 'storefront', 'account', 'api', 'src/Seller'],
                'allowed_app_ns'  => null,
            ];
        case 'entry_seller':
            return [
                'forbidden_ns'    => ['App\\Admin'],
                'forbidden_paths' => ['admin', 'storefront', 'account', 'api', 'src/Admin'],
                'allowed_app_ns'  => null,
            ];
        case 'support':
            return [
                'forbidden_ns'    => ['App\\Admin', 'App\\Seller'],
                'forbidden_paths' => ['admin', 'seller', 'storefront', 'account', 'api', 'src/Admin', 'src/Seller'],
                'allowed_app_ns'  => null,
            ];
        case 'storefront':
        case 'account':
        case 'api':
            return [
                'forbidden_ns'    => ['App\\Admin', 'App\\Seller'],
                'forbidden_paths' => ['admin', 'seller', 'src/Admin', 'src/Seller'],
                'allowed_app_ns'  => ['App\\Domain', 'App\\Support', 'App\\Storage'],
            ];
        case 'storage':
            return [
                'forbidden_ns'    => ['App\\Admin', 'App\\Seller'],
                'forbidden_paths' => ['admin', 'seller', 'storefront', 'account', 'api', 'src/Admin', 'src/Seller'],
                'allowed_app_ns'  => null,
            ];
        default:
            return ['forbidden_ns' => [], 'forbidden_paths' => [], 'allowed_app_ns' => null];
    }
}

/**
 * Scan PHP files under src/ and entry folders and return violations.
 *
 * @return array<int, array{file:string, line:int, message:string}>
 */
function scan_architecture_violations(string $rootDir): array
{
    $root = rtrim(str_replace('\\', '/', $rootDir), '/');
    $scanDirs = ['src', 'admin', 'seller', 'storefront', 'account', 'api'];
    $violations = [];

    foreach ($scanDirs as $dir) {
        $fullDir = $root . '/' . $dir;
        if (!is_dir($fullDir)) {
            continue;
        }
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($fullDir, FilesystemIterator::SKIP_DOTS)
        );
        foreach ($it as $fileInfo) {
            if (!$fileInfo->isFile() || strtolower($fileInfo->getExtension()) !== 'php') {
                continue;
            }
            $absPath = str_replace('\\', '/', $fileInfo->getPathname());
            $relPath = ltrim(substr($absPath, strlen($root)), '/');
            $layer = arch_layer_for_path($relPath);
            if ($layer === null) {
                continue;
            }
            $rules = arch_rules_for_layer($layer);
            $code = @file_get_contents($absPath);
            if ($code === false || $code === '') {
                continue;
            }

            $tokens = @token_get_all($code);
            $inUse = false;
            $useLine = 0;
            $useBuffer = '';
            $inRequire = false;
            $reqLine = 0;
            $reqLiterals = [];

            $flushUse = static function () use (&$inUse, &$useBuffer, &$useLine, $layer, $rules, $relPath, &$violations): void {
                if (!$inUse) {
                    return;
                }
                $ns = ltrim(trim($useBuffer), '\\');
                $inUse = false;
                $useBuffer = '';

                if (!str_starts_with($ns, 'App\\')) {
                    return;
                }

                foreach ($rules['forbidden_ns'] as $forb) {
                    if ($ns === $forb || str_starts_with($ns, $forb . '\\')) {
                        $violations[] = [
                            'file'    => $relPath,
                            'line'    => $useLine,
                            'message' => "Layer '{$layer}' cannot import '{$ns}'",
                        ];
                        return;
                    }
                }

                if ($rules['allowed_app_ns'] !== null) {
                    $ok = false;
                    foreach ($rules['allowed_app_ns'] as $allowed) {
                        if ($ns === $allowed || str_starts_with($ns, $allowed . '\\')) {
                            $ok = true;
                            break;
                        }
                    }
                    if (!$ok) {
                        $violations[] = [
                            'file'    => $relPath,
                            'line'    => $useLine,
                            'message' => "Layer '{$layer}' may only depend on " . implode(', ', $rules['allowed_app_ns']) . " (found '{$ns}')",
                        ];
                    }
                }
            };

            $flushRequire = static function () use (&$inRequire, &$reqLiterals, &$reqLine, $layer, $rules, $relPath, &$violations): void {
                if (!$inRequire) {
                    return;
                }
                $joined = implode('', $reqLiterals);
                $inRequire = false;
                $reqLiterals = [];

                $norm = str_replace('\\', '/', $joined);
                foreach ($rules['forbidden_paths'] as $fp) {
                    $fpNorm = trim($fp, '/');
                    if (preg_match('#(^|/)' . preg_quote($fpNorm, '#') . '(/|$)#i', $norm)) {
                        $violations[] = [
                            'file'    => $relPath,
                            'line'    => $reqLine,
                            'message' => "Layer '{$layer}' cannot include/require path '{$joined}' (matches forbidden '{$fpNorm}')",
                        ];
                        return;
                    }
                }
            };

            $count = count($tokens);
            for ($i = 0; $i < $count; $i++) {
                $tok = $tokens[$i];
                if (!is_array($tok)) {
                    if ($tok === ';' || $tok === ',') {
                        $flushUse();
                        if ($tok === ';') {
                            $flushRequire();
                        }
                    }
                    continue;
                }

                [$id, $text, $line] = $tok;
                if ($id === T_COMMENT || $id === T_DOC_COMMENT || $id === T_WHITESPACE) {
                    continue;
                }

                // Ignore namespace declaration itself
                if ($id === T_NAMESPACE) {
                    continue;
                }

                if ($id === T_USE) {
                    $inUse = true;
                    $useLine = $line;
                    $useBuffer = '';
                    continue;
                }

                if ($inUse) {
                    if ($id === T_AS) {
                        $flushUse();
                    } elseif ($id === T_STRING || $id === T_NAME_QUALIFIED || $id === T_NAME_FULLY_QUALIFIED || $id === T_NS_SEPARATOR) {
                        $useBuffer .= $text;
                    }
                    continue;
                }

                if (in_array($id, [T_REQUIRE, T_REQUIRE_ONCE, T_INCLUDE, T_INCLUDE_ONCE], true)) {
                    $inRequire = true;
                    $reqLine = $line;
                    $reqLiterals = [];
                    continue;
                }

                if ($inRequire) {
                    if ($id === T_CONSTANT_ENCAPSED_STRING) {
                        $reqLiterals[] = substr($text, 1, -1);
                    }
                    continue;
                }

                // Inline FQCN / qualified App\* references outside use statements
                if (($id === T_NAME_QUALIFIED || $id === T_NAME_FULLY_QUALIFIED) && str_contains($text, 'App\\')) {
                    $ns = ltrim($text, '\\');
                    foreach ($rules['forbidden_ns'] as $forb) {
                        if ($ns === $forb || str_starts_with($ns, $forb . '\\')) {
                            $violations[] = [
                                'file'    => $relPath,
                                'line'    => $line,
                                'message' => "Layer '{$layer}' cannot reference '{$ns}'",
                            ];
                            break;
                        }
                    }
                }
            }
        }
    }

    return $violations;
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    $root = dirname(__DIR__);
    $violations = scan_architecture_violations($root);

    if (!empty($violations)) {
        fwrite(STDERR, "Architecture dependency violations detected:\n");
        foreach ($violations as $v) {
            fwrite(STDERR, sprintf("  %s:%d: %s\n", $v['file'], $v['line'], $v['message']));
        }
        exit(1);
    }

    echo "Architecture check passed (0 dependency violations).\n";
    exit(0);
}
