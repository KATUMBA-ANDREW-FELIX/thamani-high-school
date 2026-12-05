<?php
require_once __DIR__ . '/auth_admin.php';
require_admin_login();
require_once __DIR__ . '/conn.php';
require_once __DIR__ . '/public_fee_structure.php';

$redirectUrl = 'admin_dashboard.php?tab=tab-admin-calendar#tab-admin-calendar';
$flashAndRedirect = static function (string $type, string $message) use ($redirectUrl): void {
    $_SESSION['admin_flash'] = ['type' => $type, 'message' => $message];
    header('Location: ' . $redirectUrl);
    exit;
};

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . $redirectUrl);
    exit;
}

$expectedToken = (string)($_SESSION['public_fees_csrf_token'] ?? '');
$postedToken = $_POST['csrf_token'] ?? '';
if ($expectedToken === '' || !is_string($postedToken) || !hash_equals($expectedToken, $postedToken)) {
    $flashAndRedirect('error', 'Your session expired. Please try again.');
}

$errors = [];
$feeStructure = thamani_validate_public_fee_structure($_POST, $errors);
if ($feeStructure === null) {
    $flashAndRedirect('error', implode(' ', array_unique($errors)));
}

$feeJson = json_encode($feeStructure, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
if ($feeJson === false) {
    error_log('[Public Fee Structure Save] Could not encode submitted fees: ' . json_last_error_msg());
    $flashAndRedirect('error', 'Could not save the public fees structure right now.');
}

if (!thamani_set_setting($conn, 'public_fee_structure_v1', $feeJson)) {
    error_log('[Public Fee Structure Save] ' . thamani_db_error($conn));
    $flashAndRedirect('error', 'Could not save the public fees structure right now.');
}

$flashAndRedirect('success', 'Public fees structure updated.');
