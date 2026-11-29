<?php
/**
 * Lightweight Liveness Probe (/healthz).
 * No session, no DB, no traffic recording.
 */
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');
http_response_code(200);
echo json_encode(['status' => 'ok', 'ts' => time()]);
