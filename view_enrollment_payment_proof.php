<?php
require_once __DIR__ . '/auth_admin.php';

$conn = $GLOBALS['conn'];
thamani_validate_authenticated_session($conn);
$isAdmin = !empty($_SESSION['admin_id']) && ($_SESSION['admin_role'] ?? 'admin') !== 'bursar';
$isDelegated = !$isAdmin && can_manage_enrollments($conn);

if (!$isAdmin && !$isDelegated) {
    if (!empty($_SESSION['teacher_id'])) {
        $_SESSION['teacher_flash'] = [
            'type' => 'error',
            'message' => 'Access denied: you are not allowed to view enrollment payment proofs.'
        ];
        header('Location: teacher_dashboard.php');
    } else {
        header('Location: login.php');
    }
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    http_response_code(405);
    header('Allow: GET');
    exit('Method not allowed.');
}

$studentIdInput = $_GET['id'] ?? '';
if (!is_string($studentIdInput) || !preg_match('/^[1-9][0-9]{0,11}$/', $studentIdInput)) {
    http_response_code(400);
    exit('Invalid request.');
}

$studentId = (int)$studentIdInput;
$stmt = thamani_db_prepare($conn, 'SELECT proof_of_payment_path FROM students WHERE id = ? LIMIT 1');
if ($stmt === false) {
    error_log('[Enrollment Payment Proof Fetch Prepare] ' . thamani_db_error($conn));
    http_response_code(500);
    exit('Unable to load payment proof.');
}

thamani_db_stmt_bind_param($stmt, 'i', $studentId);
if (!thamani_db_stmt_execute($stmt)) {
    error_log('[Enrollment Payment Proof Fetch] ' . thamani_db_stmt_error($stmt));
    thamani_db_stmt_close($stmt);
    http_response_code(500);
    exit('Unable to load payment proof.');
}

$result = thamani_db_stmt_get_result($stmt);
$student = $result ? thamani_db_fetch_assoc($result) : null;
thamani_db_stmt_close($stmt);

$storedPath = is_array($student) ? (string)($student['proof_of_payment_path'] ?? '') : '';
if (!preg_match('#^uploads/payment_proofs/payment_proof_[a-f0-9]{32}\.(jpg|png|webp)$#', $storedPath)) {
    http_response_code(404);
    exit('Payment proof not found.');
}

$extension = strtolower(pathinfo($storedPath, PATHINFO_EXTENSION));
$contentTypes = [
    'jpg' => 'image/jpeg',
    'png' => 'image/png',
    'webp' => 'image/webp',
];
$imagePath = __DIR__ . '/uploads/payment_proofs/' . basename($storedPath);
$imageInfo = is_file($imagePath) && is_readable($imagePath) ? @getimagesize($imagePath) : false;
if (!is_array($imageInfo) || ($imageInfo['mime'] ?? '') !== $contentTypes[$extension]) {
    http_response_code(404);
    exit('Payment proof not found.');
}

$image = fopen($imagePath, 'rb');
if ($image === false) {
    error_log('[Enrollment Payment Proof Read] Unable to open payment proof file.');
    http_response_code(500);
    exit('Unable to load payment proof.');
}

$fileSize = filesize($imagePath);
if ($fileSize === false) {
    fclose($image);
    error_log('[Enrollment Payment Proof Read] Unable to determine payment proof file size.');
    http_response_code(500);
    exit('Unable to load payment proof.');
}

header('Content-Type: ' . $contentTypes[$extension]);
header('Content-Disposition: inline; filename="payment-proof-' . $studentId . '.' . $extension . '"');
header('Content-Length: ' . (string)$fileSize);
header('Cache-Control: private, no-store, max-age=0');
header('X-Content-Type-Options: nosniff');
if (fpassthru($image) === false) {
    error_log('[Enrollment Payment Proof Stream] Failed while streaming payment proof file.');
}
fclose($image);
