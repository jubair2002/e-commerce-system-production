<?php
/**
 * Entry point of the private API, for other systems of the business. Every address under
 * /api/v1 comes here. Callers need a key from Admin > API Access: docs/PRIVATE_API.md.
 */
declare(strict_types=1);

use App\Domain\Order\OrderPlacementService;
use App\Support\Api\ApiClients;
use App\Support\Api\PrivateApi;

define('JP_PRIVATE_API', true); // no session, no cookies
require_once __DIR__ . '/../../includes/shop_bootstrap.php';

$path = (string)strtok((string)($_SERVER['REQUEST_URI'] ?? ''), '?');
$sent = array_change_key_case(getallheaders()); // Apache keeps Authorization out of $_SERVER

[$status, $body, $headers] = (new PrivateApi(db(), new ApiClients(db()), new OrderPlacementService(db()), APP_KEY))->handle([
    'method'        => (string)($_SERVER['REQUEST_METHOD'] ?? ''),
    'path'          => '/' . trim(substr($path, (int)strpos($path, '/api/v1') + strlen('/api/v1')), '/'),
    'authorization' => trim((string)($sent['authorization'] ?? '')),
    'body'          => (string)file_get_contents('php://input', false, null, 0, 65537),
    'ip'            => get_client_ip(),
    'secure'        => is_https() || APP_ENV !== 'production',
]);

http_response_code($status);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
foreach ($headers as $name => $value) {
    header("{$name}: {$value}");
}
echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
app_finish_response();
