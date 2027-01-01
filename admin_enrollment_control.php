<?php
/**
 * Admin Enrollment Lock & Delegation Controller (Main Admin only).
 */

require_once __DIR__ . '/auth_admin.php';
require_admin_login();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    header('Location: admin_dashboard.php?tab=tab-admin-enrollment#tab-admin-enrollment');
    exit;
}

$redirect = 'admin_dashboard.php?tab=tab-admin-enrollment#tab-admin-enrollment';
$csrf = (string)($_POST['csrf_token'] ?? '');
$expected = (string)($_SESSION['enrollment_control_csrf_token'] ?? '');

if ($expected === '' || !hash_equals($expected, $csrf)) {
    $_SESSION['admin_flash'] = ['type' => 'error', 'message' => 'Security token expired. Please reload and try again.'];
    header('Location: ' . $redirect);
    exit;
}

$action = trim((string)($_POST['action'] ?? ''));

if ($action === 'toggle_lock') {
    $lockVal = ((string)($_POST['lock'] ?? '0') === '1') ? '1' : '0';
    $saved = thamani_set_setting($GLOBALS['conn'], 'enrollments_locked', $lockVal);
    $label = $lockVal === '1' ? 'Locked administration enrollments' : 'Unlocked administration enrollments';
    if ($saved) {
        thamani_audit_admin_action($GLOBALS['conn'], $label);
        $_SESSION['admin_flash'] = ['type' => 'success', 'message' => $label . '.'];
    } else {
        $_SESSION['admin_flash'] = ['type' => 'error', 'message' => 'Could not update the enrollment lock setting. Please try again.'];
    }
} elseif ($action === 'set_delegation') {
    $teacherId = (int)($_POST['teacher_id'] ?? 0);
    $grant = ((string)($_POST['grant'] ?? '0') === '1') ? 1 : 0;

    if ($teacherId <= 0) {
        $_SESSION['admin_flash'] = ['type' => 'error', 'message' => 'Please select a valid staff member.'];
        header('Location: ' . $redirect);
        exit;
    }

    $stmt = thamani_db_prepare($GLOBALS['conn'], "UPDATE teachers SET can_view_enrollments = ? WHERE id = ?");
    if ($stmt) {
        thamani_db_stmt_bind_param($stmt, 'ii', $grant, $teacherId);
        thamani_db_stmt_execute($stmt);
        thamani_db_stmt_close($stmt);
        $verb = $grant === 1 ? 'Delegated enrollment control to' : 'Revoked enrollment control from';
        thamani_audit_admin_action($GLOBALS['conn'], "{$verb} teacher #{$teacherId}");
        $_SESSION['admin_flash'] = ['type' => 'success', 'message' => "{$verb} selected staff member."];
    } else {
        $_SESSION['admin_flash'] = ['type' => 'error', 'message' => 'Could not update delegation setting.'];
    }
} else {
    $_SESSION['admin_flash'] = ['type' => 'error', 'message' => 'Unknown enrollment control action.'];
}

header('Location: ' . $redirect);
exit;
