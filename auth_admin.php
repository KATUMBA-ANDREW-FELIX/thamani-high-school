<?php
/**
 * Admin session guard helpers.
 */

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once __DIR__ . '/conn.php';
require_once __DIR__ . '/auth_session.php';

function thamani_audit_admin_action($connection, string $description): bool {
    $adminId = (int)($_SESSION['admin_id'] ?? 0);
    if ($adminId <= 0) {
        return false;
    }

    $adminName = trim((string)($_SESSION['admin_name'] ?? 'Administrator'));
    $stmt = thamani_db_prepare(
        $connection,
        'INSERT INTO admin_audit_trail (admin_id, admin_name, action_description) VALUES (?, ?, ?)'
    );
    if (!$stmt) {
        error_log('[Admin Audit Trail Prepare] ' . thamani_db_error($connection));
        return false;
    }

    thamani_db_stmt_bind_param($stmt, 'iss', $adminId, $adminName, $description);
    $saved = thamani_db_stmt_execute($stmt);
    if (!$saved) {
        error_log('[Admin Audit Trail Insert] ' . thamani_db_stmt_error($stmt));
    }
    thamani_db_stmt_close($stmt);
    return $saved;
}

function thamani_audit_admin_request($connection): void {
    static $recorded = false;
    $script = basename((string)($_SERVER['SCRIPT_NAME'] ?? ''));
    if (
        $recorded
        || (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST')
        || empty($_SESSION['admin_id'])
        || $script === 'admin_audit_acknowledge.php'
    ) {
        return;
    }
    $recorded = true;

    $action = $_POST['action'] ?? '';
    $action = is_string($action) ? preg_replace('/[^A-Za-z0-9_-]/', '', substr($action, 0, 60)) : '';
    $readOnlyActions = [
        'admin_sms_actions.php' => [
            'get_sms_settings',
            'check_sms_balance',
            'get_contacts',
            'preview_recipients',
            'get_sms_logs',
            'get_credential_targets',
            'get_sms_wallet',
        ],
        'admin_fees_actions.php' => [
            'check_student_fees_api',
            'test_bank_connection',
        ],
    ];
    if (in_array($action, $readOnlyActions[$script] ?? [], true)) {
        return;
    }

    $type = $_POST['type'] ?? '';
    $type = is_string($type) ? preg_replace('/[^A-Za-z0-9_-]/', '', substr($type, 0, 40)) : '';
    $recordId = $_POST['id'] ?? $_POST['event_id'] ?? $_POST['student_id'] ?? '';
    $recordId = is_scalar($recordId) && preg_match('/^\d{1,12}$/', (string)$recordId)
        ? (string)$recordId
        : '';

    $routeLabels = [
        'admin_add_teacher.php' => 'teacher registration',
        'admin_edit_teacher.php' => 'teacher profile update',
        'admin_reporting_actions.php' => 'academic reporting settings',
        'admin_calendar_actions.php' => 'calendar management',
        'admin_edit_student_profile.php' => 'student profile update',
        'admin_fees_actions.php' => 'fees management',
        'admin_public_fees_actions.php' => 'public fee structure',
        'admin_site_announcement_actions.php' => 'site-wide banner settings',
        'admin_sms_actions.php' => 'SMS management',
        'admin_save_timetable.php' => 'timetable management',
        'admin_upload_calendar.php' => 'calendar document upload',
        'admin_home_article_actions.php' => 'home page article management',
        'admin_upload_gallery.php' => 'gallery management',
        'admin_upload_student_profile.php' => 'student profile update',
        'admin_change_password.php' => 'administrator password change',
        'enrollment_status_update.php' => 'student enrollment status update',
        'register_alumni.php' => 'alumni record registration',
        'save_duty_roster.php' => 'duty roster management',
        'delete_item.php' => 'record deletion',
    ];

    $description = 'Submitted ' . ($routeLabels[$script] ?? 'an administrative request');
    if ($action !== '') {
        $description .= ' (' . str_replace('_', ' ', $action) . ')';
    }
    if ($type !== '') {
        $description .= ' for ' . str_replace('_', ' ', $type);
    }
    if ($recordId !== '') {
        $description .= ' record #' . $recordId;
    }

    thamani_audit_admin_action($connection, $description);
}

const THAMANI_ADMIN_PERMISSIONS = [
    'overview'    => 'Dashboard Overview',
    'teachers'    => 'Teachers & Staff',
    'audit'       => 'Audit Trail',
    'enrollment'  => 'Student Enrollments & Lock',
    'profiles'    => 'Student Profiles',
    'fees'        => 'Fees Module & Bursar Tools',
    'alumni'      => 'Alumni Management',
    'calendar'    => 'Calendar & Public Fees',
    'timetables'  => 'Class Timetables',
    'duty_roster' => 'TOD Duty Roster',
    'reporting'   => 'Academic Reporting Control',
    'sms'         => 'SMS Messaging',
    'gallery'     => 'Gallery',
    'site_settings' => 'Site-Wide Banner',
];

function thamani_ensure_admin_rbac_columns($connection): void {
    static $done = false;
    if ($done || !$connection) {
        return;
    }
    if (!thamani_db_column_exists($connection, 'admins', 'role')) {
        $sql = ($connection->driver === 'pgsql')
            ? "ALTER TABLE admins ADD COLUMN IF NOT EXISTS role VARCHAR(30) DEFAULT 'admin'"
            : "ALTER TABLE admins ADD COLUMN role TEXT DEFAULT 'admin'";
        thamani_db_query($connection, $sql);
    }
    if (!thamani_db_column_exists($connection, 'admins', 'permissions_json')) {
        $sql = ($connection->driver === 'pgsql')
            ? "ALTER TABLE admins ADD COLUMN IF NOT EXISTS permissions_json TEXT"
            : "ALTER TABLE admins ADD COLUMN permissions_json TEXT";
        thamani_db_query($connection, $sql);
    }
    $done = true;
}

function admin_is_superadmin(): bool {
    return !empty($_SESSION['admin_id']) && strtolower((string)($_SESSION['admin_role'] ?? 'admin')) === 'admin';
}

function admin_has_permission(string $perm): bool {
    if (empty($_SESSION['admin_id'])) {
        return false;
    }
    $role = strtolower((string)($_SESSION['admin_role'] ?? 'admin'));
    if ($role === 'admin') {
        return true;
    }
    if ($role === 'bursar' && $perm === 'fees') {
        return true;
    }
    $perms = $_SESSION['admin_permissions'] ?? [];
    return is_array($perms) && in_array($perm, $perms, true);
}

function require_admin_permission(string $perm): void {
    require_admin_login();
    if (!admin_has_permission($perm)) {
        $_SESSION['admin_flash'] = ['type' => 'error', 'message' => 'Access Denied: You do not have permission for that section.'];
        header('Location: admin_dashboard.php');
        exit;
    }
}

function require_admin_login(): void {
    thamani_validate_authenticated_session($GLOBALS['conn']);
    if (empty($_SESSION['admin_id'])) {
        header('Location: login.php');
        exit;
    }
    if (strtolower((string)($_SESSION['admin_role'] ?? 'admin')) === 'bursar') {
        header('Location: fees_status.php');
        exit;
    }
    thamani_audit_admin_request($GLOBALS['conn']);
}

function require_fees_access(): void {
    thamani_validate_authenticated_session($GLOBALS['conn']);
    if (empty($_SESSION['admin_id']) || !admin_has_permission('fees')) {
        header('Location: login.php');
        exit;
    }
    thamani_audit_admin_request($GLOBALS['conn']);
}

function can_manage_enrollments($connection): bool {
    thamani_validate_authenticated_session($connection);
    if (!empty($_SESSION['admin_id']) && admin_has_permission('enrollment')) {
        return true;
    }
    $teacherId = (int)($_SESSION['teacher_id'] ?? 0);
    if ($teacherId > 0) {
        $stmt = thamani_db_prepare($connection, "SELECT can_view_enrollments, is_active FROM teachers WHERE id = ? LIMIT 1");
        if ($stmt) {
            thamani_db_stmt_bind_param($stmt, 'i', $teacherId);
            thamani_db_stmt_execute($stmt);
            $res = thamani_db_stmt_get_result($stmt);
            $row = $res ? thamani_db_fetch_assoc($res) : null;
            thamani_db_stmt_close($stmt);
            if ($row && (int)$row['is_active'] === 1 && (int)$row['can_view_enrollments'] === 1) {
                $_SESSION['teacher_can_view_enrollments'] = 1;
                return true;
            }
        }
        $_SESSION['teacher_can_view_enrollments'] = 0;
    }
    return false;
}

function require_admin_password_changed(): void {
    if (!empty($_SESSION['admin_must_change_password'])) {
        // For now we don't have a password change flow for admins — just let them in.
        // Later: header('Location: admin-change-password.php');
    }
}

function current_admin(): array {
    return [
        'id'       => (string)($_SESSION['admin_id'] ?? ''),
        'admin_id' => (string)($_SESSION['admin_code'] ?? $_SESSION['admin_admin_id'] ?? 'ADM-2026-001'),
        'name'     => (string)($_SESSION['admin_name'] ?? 'System Administrator'),
        'email'    => (string)($_SESSION['admin_email'] ?? 'admin@thamani.ac.ug'),
        'role'     => (string)($_SESSION['admin_role'] ?? 'admin'),
    ];
}