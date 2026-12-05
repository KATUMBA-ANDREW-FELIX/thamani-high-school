<?php

require_once __DIR__ . '/conn.php';
require_once __DIR__ . '/auth_session.php';
header('Cache-Control: no-store');

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || ($_SERVER['HTTP_X_SESSION_HEARTBEAT'] ?? '') !== '1') {
    http_response_code(405);
    exit;
}

if (!thamani_session_account() || !thamani_validate_authenticated_session($GLOBALS['conn'])) {
    http_response_code(401);
    exit;
}

http_response_code(204);
