<?php
/**
 * Reserved Vendor Portal Entry Placeholder.
 * Returns 404 unless VENDOR_PORTAL_ENABLED=true.
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/config/env.php';
require_once dirname(__DIR__) . '/includes/panel.php';

require_panel('vendor');

$enabled = env('VENDOR_PORTAL_ENABLED', false);
$isEnabled = ($enabled === true || $enabled === 'true' || $enabled === '1');

if (!$isEnabled) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=UTF-8');
    echo "404 Not Found\n";
    exit;
}

http_response_code(200);
header('Content-Type: text/html; charset=UTF-8');
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Vendor Portal — Not Ready</title>
</head>
<body>
<h1>Vendor Portal</h1>
<p>The vendor portal is reserved and not yet enabled.</p>
</body>
</html>
