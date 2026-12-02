<?php
require_once __DIR__ . '/../includes/auth.php';
require_permission('research.manage');
require_once dirname(__DIR__, 2) . '/includes/marketplace_extractor.php';

header('Content-Type: application/json; charset=UTF-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'message' => 'Method not allowed']);
    exit;
}

require_csrf();
$url = trim((string)($_POST['url'] ?? ''));
echo json_encode(marketplace_extract_url($url), JSON_UNESCAPED_UNICODE);
