<?php
/**
 * Test Suite: Web Installer Removal & CLI Admin Provisioner
 */

declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/config/database.php';

$passed = 0;
$failed = 0;

function check_assert(string $label, bool $cond, string $detail = ''): void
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
echo "Installer Removal & CLI Create-Admin Test Suite\n";
echo "==========================================================\n";

// 1. admin/install.php must not exist in the repo or working tree
$installerPath = $root . '/admin/install.php';
check_assert('admin/install.php does not exist on disk', !file_exists($installerPath));

$trackedOut = [];
$trackedRc = 0;
@exec('git -C ' . escapeshellarg($root) . ' ls-files admin/install.php 2>/dev/null', $trackedOut, $trackedRc);
check_assert('admin/install.php is not tracked in git', trim(implode("\n", $trackedOut)) === '');

// 2. bin/create-admin.php syntax and CLI-only refusal
$createAdminPath = $root . '/bin/create-admin.php';
check_assert('bin/create-admin.php exists', file_exists($createAdminPath));

$lintRc = 0;
@exec('php -l ' . escapeshellarg($createAdminPath) . ' >/dev/null 2>&1', $lintOut, $lintRc);
check_assert('bin/create-admin.php passes php -l', $lintRc === 0);

// Test non-CLI SAPI refusal via PHP built-in web server (php_sapi_name() === 'cli-server')
$port = 18941;
$cmd = sprintf('php -S 127.0.0.1:%d -t %s >/dev/null 2>&1 & echo $!', $port, escapeshellarg($root));
$pid = trim((string)shell_exec($cmd));
$nonCliTested = false;
if ($pid !== '' && ctype_digit($pid)) {
    // Wait briefly for server socket
    $status = 0;
    $body = '';
    for ($i = 0; $i < 20; $i++) {
        usleep(50000);
        $ctx = stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 2]]);
        $res = @file_get_contents("http://127.0.0.1:{$port}/bin/create-admin.php", false, $ctx);
        if ($res !== false && isset($http_response_header[0])) {
            $body = $res;
            if (preg_match('/HTTP\/\S+\s+(\d+)/', $http_response_header[0], $m)) {
                $status = (int)$m[1];
            }
            $nonCliTested = true;
            break;
        }
    }
    @exec("kill {$pid} 2>/dev/null");
    check_assert('bin/create-admin.php refuses non-CLI SAPI with HTTP 403', $nonCliTested && $status === 403 && str_contains($body, 'CLI only'), "status={$status}");
} else {
    check_assert('bin/create-admin.php refuses non-CLI SAPI with HTTP 403', false, 'Failed to start php -S');
}

// 3. Apache and .htaccess deny rules for /admin/install.php and /install.php
$htaccess = (string)file_get_contents($root . '/.htaccess');
check_assert('.htaccess returns 404 for /install.php and /admin/install.php', str_contains($htaccess, 'install\\.php') && str_contains($htaccess, 'R=404'));

$apacheConf = (string)file_get_contents($root . '/docker/apache.conf');
$redirectMatches = preg_match_all('/RedirectMatch\s+404\s+.*install\\\\\.php/', $apacheConf);
check_assert('docker/apache.conf returns 404 in both vhosts', $redirectMatches >= 2, "matches={$redirectMatches}");

// 4. End-to-end CLI test (create, reject unconfirmed reset, reset with RESET, verify bcrypt + activity_log)
$testEmail = 'cli_admin_test_' . uniqid() . '@example.com';
$testPass1 = 'TestPass_12345';
$testPass2 = 'TestPass_67890';
$pdo = db();

try {
    $runCli = static function (string $stdin) use ($createAdminPath): array {
        $spec = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $proc = proc_open('php ' . escapeshellarg($createAdminPath), $spec, $pipes);
        fwrite($pipes[0], $stdin);
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $rc = proc_close($proc);
        return ['rc' => $rc, 'stdout' => $stdout, 'stderr' => $stderr];
    };

    $resCreate = $runCli("CLI Test Admin\n{$testEmail}\n{$testPass1}\n");
    check_assert('bin/create-admin.php creates active admin', $resCreate['rc'] === 0, $resCreate['stderr']);
    check_assert('bin/create-admin.php never prints password', !str_contains($resCreate['stdout'] . $resCreate['stderr'], $testPass1));

    $stmt = $pdo->prepare('SELECT * FROM users WHERE email = :email LIMIT 1');
    $stmt->execute([':email' => $testEmail]);
    $row = $stmt->fetch();
    check_assert('Created admin exists as active admin with compatible bcrypt hash',
        is_array($row)
        && $row['role'] === 'admin'
        && $row['status'] === 'active'
        && password_verify($testPass1, (string)$row['password'])
        && !password_needs_rehash((string)$row['password'], PASSWORD_BCRYPT)
    );

    // Existing email without confirmation must abort without resetting password
    $resAbort = $runCli("CLI Test Admin\n{$testEmail}\nno\n{$testPass2}\n");
    check_assert('Existing email without RESET confirmation aborts cleanly', $resAbort['rc'] !== 0);
    $stmt->execute([':email' => $testEmail]);
    $rowAfterAbort = $stmt->fetch();
    check_assert('Aborted reset leaves password unchanged', is_array($rowAfterAbort) && password_verify($testPass1, (string)$rowAfterAbort['password']));

    // Existing email with RESET confirmation resets password
    $resReset = $runCli("CLI Test Admin\n{$testEmail}\nRESET\n{$testPass2}\n");
    check_assert('Existing email with RESET confirmation updates password', $resReset['rc'] === 0, $resReset['stderr']);
    check_assert('Reset output never prints password', !str_contains($resReset['stdout'] . $resReset['stderr'], $testPass2));
    $stmt->execute([':email' => $testEmail]);
    $rowAfterReset = $stmt->fetch();
    check_assert('Reset password verifies with bcrypt', is_array($rowAfterReset) && password_verify($testPass2, (string)$rowAfterReset['password']));

    // Activity log check
    if (is_array($row)) {
        $logStmt = $pdo->prepare('SELECT action, description FROM activity_log WHERE user_id = :uid ORDER BY id DESC');
        $logStmt->execute([':uid' => $row['id']]);
        $logs = $logStmt->fetchAll();
        $logText = json_encode($logs);
        check_assert('activity_log recorded CLI admin actions without passwords',
            count($logs) >= 2 && !str_contains((string)$logText, $testPass1) && !str_contains((string)$logText, $testPass2));
    }
} finally {
    // Cleanup temporary test rows
    try {
        $stmt = $pdo->prepare('SELECT id FROM users WHERE email = :email');
        $stmt->execute([':email' => $testEmail]);
        if ($u = $stmt->fetch()) {
            $pdo->prepare('DELETE FROM activity_log WHERE user_id = :uid')->execute([':uid' => $u['id']]);
            $pdo->prepare('DELETE FROM users WHERE id = :uid')->execute([':uid' => $u['id']]);
        }
    } catch (Throwable $e) {
        // Ignore cleanup errors
    }
}

echo "==========================================================\n";
echo "Results: {$passed} passed, {$failed} failed\n";
echo "==========================================================\n";

exit($failed > 0 ? 1 : 0);
