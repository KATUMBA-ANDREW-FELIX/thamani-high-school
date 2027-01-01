<?php
/**
 * Thamani High School - Change Student Enrollment Status
 * ---------------------------------------------------
 * - Admin only
 * - Updates the `status` field on a student record
 * - Returns to enrollment_view.php with a flash message
 */

require_once 'auth_admin.php';

/** @var mysqli $conn */
require_once __DIR__ . '/conn.php';
require_once __DIR__ . '/auth_student.php';

if (!can_manage_enrollments($conn)) {
    header('Location: login.php');
    exit;
}

// ---------- Only accept POST ----------
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: enrollment_view.php');
    exit;
}

$studentId = (int)($_POST['student_id'] ?? 0);
$newStatus = trim($_POST['new_status'] ?? '');
$stream = trim($_POST['stream'] ?? '');

$allowedStatuses = ['Pending', 'Enrolled', 'Rejected'];

$rawRedirect = $_POST['redirect_to'] ?? (!empty($_SESSION['admin_id']) ? 'admin_dashboard.php?tab=tab-admin-enrollment#tab-admin-enrollment' : 'enrollment_view.php');
$baseTarget  = explode('#', explode('?', $rawRedirect)[0])[0];
if (!in_array($baseTarget, ['admin_dashboard.php', 'enrollment_view.php'], true)) {
    $redirectTo = !empty($_SESSION['admin_id']) ? 'admin_dashboard.php?tab=tab-admin-enrollment#tab-admin-enrollment' : 'enrollment_view.php';
} else {
    $redirectTo = ($rawRedirect === 'admin_dashboard.php') ? 'admin_dashboard.php?tab=tab-admin-enrollment#tab-admin-enrollment' : $rawRedirect;
}

$setFlash = function($type, $msg) use ($redirectTo) {
    $payload = ['type' => $type, 'message' => $msg];
    $_SESSION['admin_flash']  = $payload;
    $_SESSION['enroll_flash'] = $payload;
    header('Location: ' . $redirectTo);
    exit;
};

if (thamani_get_setting($conn, 'enrollments_locked', '0') === '1') {
    $setFlash('error', 'Administration enrollments are currently locked. Unlock them before making changes.');
}

// ---------- Validate input ----------
if ($studentId <= 0) {
    $setFlash('error', 'Invalid student selected.');
}

if (!in_array($newStatus, $allowedStatuses, true)) {
    $setFlash('error', 'Invalid status value.');
}

if ($newStatus === 'Enrolled') {
    $allowedStreams = get_system_streams($conn);
    if ($stream === '' || !in_array($stream, $allowedStreams, true)) {
        $setFlash('error', 'Select a valid stream before enrolling this student.');
    }
}

// ---------- Confirm student exists ----------
$check = thamani_db_prepare(
    $conn,
    "SELECT id, full_name, status, stream, password_hash, class_level, registered_at FROM students WHERE id = ? LIMIT 1"
);

if ($check === false) {
    error_log('[Enrollment Status Check] ' . thamani_db_error($conn));
    $setFlash('error', 'System error. Please try again.');
}

thamani_db_stmt_bind_param($check, "i", $studentId);
thamani_db_stmt_execute($check);
$res = thamani_db_stmt_get_result($check);
$student = $res ? thamani_db_fetch_assoc($res) : null;
thamani_db_stmt_close($check);

if (!$student) {
    $setFlash('error', 'Student not found.');
}

// ---------- Skip if no change ----------
if (
    $student['status'] === $newStatus
    && !($newStatus === 'Enrolled' && $stream !== '' && $stream !== (string)$student['stream'])
) {
    $setFlash('info', "{$student['full_name']} is already marked as {$newStatus}.");
}

// ---------- Update the status and initialize a temporary password for new student accounts ----------
$needsTemporaryPassword = $newStatus === 'Enrolled' && empty($student['password_hash']);
$temporaryHash = $needsTemporaryPassword
    ? password_hash(THAMANI_STUDENT_DEFAULT_PASSWORD, PASSWORD_DEFAULT)
    : null;
$updateSql = $newStatus === 'Enrolled'
    ? ($needsTemporaryPassword
        ? "UPDATE students SET status = ?, stream = ?, password_hash = ?, must_change_password = 1 WHERE id = ?"
        : "UPDATE students SET status = ?, stream = ? WHERE id = ?")
    : ($needsTemporaryPassword
        ? "UPDATE students SET status = ?, password_hash = ?, must_change_password = 1 WHERE id = ?"
        : "UPDATE students SET status = ? WHERE id = ?");
$upd = thamani_db_prepare($conn, $updateSql);

if ($upd === false) {
    error_log('[Enrollment Status Prepare] ' . thamani_db_error($conn));
    $setFlash('error', 'System error while updating.');
}

if ($newStatus === 'Enrolled' && $needsTemporaryPassword) {
    thamani_db_stmt_bind_param($upd, 'sssi', $newStatus, $stream, $temporaryHash, $studentId);
} elseif ($newStatus === 'Enrolled') {
    thamani_db_stmt_bind_param($upd, 'ssi', $newStatus, $stream, $studentId);
} elseif ($needsTemporaryPassword) {
    thamani_db_stmt_bind_param($upd, 'ssi', $newStatus, $temporaryHash, $studentId);
} else {
    thamani_db_stmt_bind_param($upd, "si", $newStatus, $studentId);
}

if (thamani_db_stmt_execute($upd)) {
    thamani_db_stmt_close($upd);

    if ($newStatus === 'Enrolled') {
        $payCode = generate_student_pay_code(
            $conn,
            $studentId,
            (string)$student['class_level'],
            $stream,
            (string)$student['registered_at']
        );
        $studentPayCodeUpdate = thamani_db_prepare($conn, 'UPDATE students SET pay_code = ? WHERE id = ?');
        if (!$studentPayCodeUpdate) {
            error_log('[Enrollment Pay Code Prepare] ' . thamani_db_error($conn));
            $setFlash('error', 'Student enrolled, but the payment code could not be updated. Contact the administrator.');
        }
        thamani_db_stmt_bind_param($studentPayCodeUpdate, 'si', $payCode, $studentId);
        $payCodeSaved = thamani_db_stmt_execute($studentPayCodeUpdate);
        if (!$payCodeSaved) {
            error_log('[Enrollment Pay Code Update] ' . thamani_db_stmt_error($studentPayCodeUpdate));
        }
        thamani_db_stmt_close($studentPayCodeUpdate);
        if (!$payCodeSaved) {
            $setFlash('error', 'Student enrolled, but the payment code could not be updated. Contact the administrator.');
        }

        $feePayCodeUpdate = thamani_db_prepare($conn, 'UPDATE student_fees SET pay_code = ? WHERE student_id = ?');
        if (!$feePayCodeUpdate) {
            error_log('[Enrollment Fee Pay Code Prepare] ' . thamani_db_error($conn));
            $setFlash('error', 'Student enrolled, but the fee account payment code could not be synchronized.');
        }
        thamani_db_stmt_bind_param($feePayCodeUpdate, 'si', $payCode, $studentId);
        $feePayCodeSaved = thamani_db_stmt_execute($feePayCodeUpdate);
        if (!$feePayCodeSaved) {
            error_log('[Enrollment Fee Pay Code Update] ' . thamani_db_stmt_error($feePayCodeUpdate));
        }
        thamani_db_stmt_close($feePayCodeUpdate);
        if (!$feePayCodeSaved) {
            $setFlash('error', 'Student enrolled, but the fee account payment code could not be synchronized.');
        }
    }

    $setFlash('success', "{$student['full_name']} has been marked as {$newStatus}.");
} else {
    error_log('[Enrollment Status Execute] ' . thamani_db_stmt_error($upd));
    thamani_db_stmt_close($upd);
    $setFlash('error', 'Could not update the student status.');
}