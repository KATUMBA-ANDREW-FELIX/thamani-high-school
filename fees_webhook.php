<?php
/**
 * SchoolPay Uganda Webhook Endpoint (HTTPS only).
 * Register this URL in the SchoolPay school portal.
 */

require_once __DIR__ . '/fees_lib.php';

header('Content-Type: application/json; charset=UTF-8');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    echo json_encode(['status' => 'ERROR', 'message' => 'Method not allowed.']);
    exit;
}

$rawBody = file_get_contents('php://input') ?: '';
$result = fees_handle_webhook($GLOBALS['conn'], $rawBody, fees_is_https_request());

http_response_code($result['http_code']);
echo json_encode($result['body']);
