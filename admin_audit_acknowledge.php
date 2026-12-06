<?php
require_once __DIR__ . '/auth_admin.php';
require_admin_login();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    header('Location: admin_dashboard.php?tab=tab-admin-audit#tab-admin-audit');
    exit;
}

$token = $_POST['csrf_token'] ?? '';
$expectedToken = (string)($_SESSION['admin_audit_csrf_token'] ?? '');
if (!is_string($token) || $expectedToken === '' || !hash_equals($expectedToken, $token)) {
    $_SESSION['admin_flash'] = ['type' => 'error', 'message' => 'Your session expired. Reload the audit trail and try again.'];
    header('Location: admin_dashboard.php?tab=tab-admin-audit#tab-admin-audit');
    exit;
}

$auditId = filter_var($_POST['audit_id'] ?? null, FILTER_VALIDATE_INT);
$adminId = (int)($_SESSION['admin_id'] ?? 0);
$adminName = trim((string)($_SESSION['admin_name'] ?? 'Administrator'));

if (!$auditId || $auditId < 1 || $adminId < 1) {
    $_SESSION['admin_flash'] = ['type' => 'error', 'message' => 'Select a valid audit statement to approve.'];
    header('Location: admin_dashboard.php?tab=tab-admin-audit#tab-admin-audit');
    exit;
}

$stmt = thamani_db_prepare(
    $conn,
    'UPDATE admin_audit_trail
     SET acknowledged_by_admin_id = ?, acknowledged_by_name = ?, acknowledged_at = CURRENT_TIMESTAMP
     WHERE id = ? AND admin_id <> ? AND acknowledged_at IS NULL'
);
if (!$stmt) {
    error_log('[Admin Audit Acknowledge Prepare] ' . thamani_db_error($conn));
    $_SESSION['admin_flash'] = ['type' => 'error', 'message' => 'Could not approve this audit statement right now.'];
    header('Location: admin_dashboard.php?tab=tab-admin-audit#tab-admin-audit');
    exit;
}

thamani_db_stmt_bind_param($stmt, 'isii', $adminId, $adminName, $auditId, $adminId);
$updated = thamani_db_stmt_execute($stmt);
if (!$updated) {
    error_log('[Admin Audit Acknowledge Update] ' . thamani_db_stmt_error($stmt));
}
$affectedRows = thamani_db_stmt_affected_rows($stmt);
thamani_db_stmt_close($stmt);

if (!$updated || $affectedRows < 1) {
    $_SESSION['admin_flash'] = [
        'type' => 'error',
        'message' => 'This statement may already be approved, or it requires approval from a different administrator.',
    ];
} else {
    $_SESSION['admin_flash'] = ['type' => 'success', 'message' => 'Audit statement approved and dismissed.'];
}

header('Location: admin_dashboard.php?tab=tab-admin-audit#tab-admin-audit');
exit;
