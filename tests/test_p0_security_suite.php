<?php
/**
 * P0 Security & Reliability Test Suite (P0.1 - P0.13).
 */

declare(strict_types=1);

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/mailer.php';

use App\Domain\Catalog\HtmlSanitizer;
use App\Domain\Import\SafeImageFetcher;

$pass = 0;
$fail = 0;
function okP0(bool $cond, string $label): void
{
    global $pass, $fail;
    if ($cond) {
        $pass++;
        echo "[PASS] {$label}\n";
    } else {
        $fail++;
        echo "[FAIL] {$label}\n";
    }
}

// P0.1: HtmlSanitizer
$xss = '<p onmouseover="alert(1)">Hello <strong>World</strong><script>alert(2)</script><a href="javascript:alert(3)" onclick="x()">Bad</a><a href="https://example.com" target="_blank">Good</a><svg onload="alert(4)"></svg></p>';
$clean = HtmlSanitizer::sanitize($xss);
okP0(!str_contains($clean, 'onmouseover') && !str_contains($clean, 'onclick') && !str_contains($clean, 'onload'), 'HtmlSanitizer strips event handlers');
okP0(!str_contains($clean, '<script') && !str_contains($clean, '<svg') && !str_contains($clean, 'javascript:'), 'HtmlSanitizer strips script, svg, javascript: URI');
okP0(str_contains($clean, '<strong>World</strong>') && str_contains($clean, 'https://example.com') && str_contains($clean, 'noopener noreferrer'), 'HtmlSanitizer preserves safe tags and adds noopener noreferrer');

// P0.2: shop.js uses escapeHtml & safeUrl
$shopJs = (string)file_get_contents(__DIR__ . '/../assets/js/shop.js');
okP0(str_contains($shopJs, 'const esc =') && str_contains($shopJs, 'safeUrl('), 'shop.js escapes search suggestion output');

// P0.3: tracking page has no display_errors
$trackPhp = (string)file_get_contents(__DIR__ . '/../storefront/track/index.php');
okP0(!str_contains($trackPhp, "ini_set('display_errors'") && str_contains($trackPhp, 'RateLimiter::tooManyAttempts'), 'Tracking page removes display_errors and uses server-side RateLimiter');

// P0.7: APP_KEY production guard refuses weak/default key
$cfgSrc = (string)file_get_contents(__DIR__ . '/../config/config.php');
$confSrc = (string)file_get_contents(__DIR__ . '/../storefront/cart/confirmation.php');
okP0(
    str_contains($cfgSrc, "APP_ENV === 'production'") && str_contains($cfgSrc, 'CHANGE_ME_TO_64_RANDOM_CHARS')
    && !str_contains($confSrc, 'secret-key-fallback'),
    'Production APP_KEY guard present and secret-key-fallback removed from confirmation.php'
);

// P0.8: SafeImageFetcher blocks SSRF targets
okP0(SafeImageFetcher::validateUrl('http://169.254.169.254/latest/meta-data/') === null, 'SSRF: blocks EC2 metadata 169.254.169.254');
okP0(SafeImageFetcher::validateUrl('http://127.0.0.1:6379/') === null, 'SSRF: blocks loopback 127.0.0.1:6379');
okP0(SafeImageFetcher::validateUrl('http://10.0.0.1/img.jpg') === null, 'SSRF: blocks RFC1918 10.0.0.1');
okP0(SafeImageFetcher::validateUrl('http://192.168.1.1/img.jpg') === null, 'SSRF: blocks RFC1918 192.168.1.1');
okP0(SafeImageFetcher::validateUrl('file:///etc/passwd') === null, 'SSRF: blocks file:// scheme');
okP0(SafeImageFetcher::validateUrl('https://8.8.8.8:8443/test.png') === null, 'SSRF: blocks non-standard port 8443');

// P0.13: mail_recover_stuck_sending
$pdo = db();
$suffix = bin2hex(random_bytes(4));
$pdo->prepare("INSERT INTO email_queue (template_slug, to_email, subject, body_html, status, attempts, scheduled_at) VALUES ('t', ?, 'S1', '<p>1</p>', 'sending', 1, DATE_SUB(NOW(), INTERVAL 15 MINUTE))")
    ->execute(["p0a-{$suffix}@example.com"]);
$idPend = (int)$pdo->lastInsertId();
$pdo->prepare("INSERT INTO email_queue (template_slug, to_email, subject, body_html, status, attempts, scheduled_at) VALUES ('t', ?, 'S2', '<p>2</p>', 'sending', 3, DATE_SUB(NOW(), INTERVAL 15 MINUTE))")
    ->execute(["p0b-{$suffix}@example.com"]);
$idFail = (int)$pdo->lastInsertId();
$pdo->prepare("INSERT INTO email_queue (template_slug, to_email, subject, body_html, status, attempts, scheduled_at) VALUES ('t', ?, 'S3', '<p>3</p>', 'sending', 0, NOW())")
    ->execute(["p0c-{$suffix}@example.com"]);
$idFresh = (int)$pdo->lastInsertId();

$rec = mail_recover_stuck_sending(10);
$stPend  = $pdo->query("SELECT status FROM email_queue WHERE id = {$idPend}")->fetchColumn();
$stFail  = $pdo->query("SELECT status FROM email_queue WHERE id = {$idFail}")->fetchColumn();
$stFresh = $pdo->query("SELECT status FROM email_queue WHERE id = {$idFresh}")->fetchColumn();
okP0($rec >= 2 && $stPend === 'pending' && $stFail === 'failed' && $stFresh === 'sending', 'mail_recover_stuck_sending resets stale rows and preserves active ones');

$pdo->prepare("DELETE FROM email_queue WHERE id IN (?, ?, ?)")->execute([$idPend, $idFail, $idFresh]);

echo "\nP0 Security & Reliability Tests: {$pass} passed, {$fail} failed\n";
exit($fail > 0 ? 1 : 0);
