<?php
/**
 * Interactive CLI Admin Provisioner
 *
 * Creates or updates an active administrator account from the command line.
 * Replaces the removed web installer.
 *
 * Usage:
 *   docker compose exec app php bin/create-admin.php
 */

declare(strict_types=1);

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    echo "Forbidden: CLI only.\n";
    exit(1);
}

require_once dirname(__DIR__) . '/config/database.php';

/**
 * Read a line from STDIN with prompt.
 */
function cli_prompt(string $label): string
{
    fwrite(STDOUT, $label);
    $line = fgets(STDIN);
    if ($line === false) {
        return '';
    }
    return trim($line);
}

/**
 * Read a password from STDIN with echo suppressed when running on a TTY.
 */
function cli_prompt_hidden(string $label): string
{
    fwrite(STDOUT, $label);
    $isTty = function_exists('stream_isatty') ? @stream_isatty(STDIN) : false;

    if ($isTty && DIRECTORY_SEPARATOR === '/') {
        @shell_exec('stty -echo');
        try {
            $line = fgets(STDIN);
        } finally {
            @shell_exec('stty echo');
            fwrite(STDOUT, PHP_EOL);
        }
        return $line === false ? '' : rtrim($line, "\r\n");
    }

    $line = fgets(STDIN);
    return $line === false ? '' : rtrim($line, "\r\n");
}

/**
 * Check whether the users table has the optional RBAC permissions column.
 */
function users_has_permissions_column(PDO $pdo): bool
{
    try {
        $stmt = $pdo->query("SHOW COLUMNS FROM `users` LIKE 'permissions'");
        return (bool)$stmt->fetch();
    } catch (Throwable $e) {
        return false;
    }
}

/**
 * Write an activity_log entry in the existing application style (never recording passwords).
 */
function cli_log_admin_activity(PDO $pdo, ?int $userId, string $action, string $description): void
{
    try {
        $stmt = $pdo->prepare(
            'INSERT INTO activity_log (user_id, action, description, ip_address)
             VALUES (:uid, :action, :desc, :ip)'
        );
        $stmt->execute([
            ':uid'    => $userId,
            ':action' => $action,
            ':desc'   => $description,
            ':ip'     => 'cli',
        ]);
    } catch (Throwable $e) {
        // Silent: logging must not break CLI provisioning if activity_log is unavailable.
    }
}

$name = cli_prompt('Admin name [Super Admin]: ');
if ($name === '') {
    $name = 'Super Admin';
}

$email = cli_prompt('Admin email: ');
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    fwrite(STDERR, "Error: A valid email address is required.\n");
    exit(1);
}

$pdo = db();
$existingStmt = $pdo->prepare('SELECT id, name, email, role, status FROM users WHERE email = :email LIMIT 1');
$existingStmt->execute([':email' => $email]);
$existing = $existingStmt->fetch();

if ($existing) {
    fwrite(STDOUT, "User '{$existing['email']}' already exists (ID #{$existing['id']}, role: {$existing['role']}, status: {$existing['status']}).\n");
    $confirm = cli_prompt("Type RESET to confirm resetting this user's password and activating admin access: ");
    if ($confirm !== 'RESET') {
        fwrite(STDOUT, "Aborted. Existing account was not modified.\n");
        exit(1);
    }
}

// Minimum password length matches existing rules (admin/user_form.php, admin/profile.php: 6 chars).
$minLength = 6;
$password = cli_prompt_hidden("Admin password (min {$minLength} chars): ");
if (strlen($password) < $minLength) {
    fwrite(STDERR, "Error: Password must be at least {$minLength} characters.\n");
    exit(1);
}

// Match admin/includes/auth.php attempt_login() hashing and password_needs_rehash compatibility.
$hash = password_hash($password, PASSWORD_BCRYPT);
$password = '';
unset($password);

$hasPermissions = users_has_permissions_column($pdo);

if ($existing) {
    if ($hasPermissions) {
        $upd = $pdo->prepare(
            'UPDATE users
             SET name = :name, password = :password, role = :role, permissions = :permissions, status = :status, updated_at = NOW()
             WHERE id = :id'
        );
        $upd->execute([
            ':name'        => $name,
            ':password'    => $hash,
            ':role'        => 'admin',
            ':permissions' => json_encode(['*']),
            ':status'      => 'active',
            ':id'          => (int)$existing['id'],
        ]);
    } else {
        $upd = $pdo->prepare(
            'UPDATE users
             SET name = :name, password = :password, role = :role, status = :status, updated_at = NOW()
             WHERE id = :id'
        );
        $upd->execute([
            ':name'     => $name,
            ':password' => $hash,
            ':role'     => 'admin',
            ':status'   => 'active',
            ':id'       => (int)$existing['id'],
        ]);
    }
    $userId = (int)$existing['id'];
    cli_log_admin_activity($pdo, $userId, 'user.password_reset', "Reset password and ensured active admin role for user #{$userId} ({$email}) via CLI");
    fwrite(STDOUT, "Admin user #{$userId} ({$email}) updated and active.\n");
} else {
    if ($hasPermissions) {
        $ins = $pdo->prepare(
            'INSERT INTO users (name, email, password, role, permissions, status, created_at, updated_at)
             VALUES (:name, :email, :password, :role, :permissions, :status, NOW(), NOW())'
        );
        $ins->execute([
            ':name'        => $name,
            ':email'       => $email,
            ':password'    => $hash,
            ':role'        => 'admin',
            ':permissions' => json_encode(['*']),
            ':status'      => 'active',
        ]);
    } else {
        $ins = $pdo->prepare(
            'INSERT INTO users (name, email, password, role, status, created_at, updated_at)
             VALUES (:name, :email, :password, :role, :status, NOW(), NOW())'
        );
        $ins->execute([
            ':name'     => $name,
            ':email'    => $email,
            ':password' => $hash,
            ':role'     => 'admin',
            ':status'   => 'active',
        ]);
    }
    $userId = (int)$pdo->lastInsertId();
    cli_log_admin_activity($pdo, $userId, 'user.create', "Created active admin user #{$userId} ({$email}) via CLI");
    fwrite(STDOUT, "Active admin user #{$userId} ({$email}) created.\n");
}
