<?php
/**
 * Centralized Sub-Admin & Role-Based Access Control (RBAC) Controller.
 * Restricted to Main Superadmin (role = 'admin').
 */

require_once __DIR__ . '/auth_admin.php';
require_admin_login();
thamani_ensure_admin_rbac_columns($GLOBALS['conn']);

$redirect = 'admin_dashboard.php?tab=tab-admin-subadmins#tab-admin-subadmins';

if (!admin_is_superadmin()) {
    $_SESSION['admin_flash'] = ['type' => 'error', 'message' => 'Access Denied: Only the Main Administrator can manage sub-admin accounts and roles.'];
    header('Location: admin_dashboard.php');
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    header('Location: ' . $redirect);
    exit;
}

$csrf = (string)($_POST['csrf_token'] ?? '');
$expected = (string)($_SESSION['subadmins_csrf_token'] ?? '');
if ($expected === '' || !hash_equals($expected, $csrf)) {
    $_SESSION['admin_flash'] = ['type' => 'error', 'message' => 'Security token expired. Please reload and try again.'];
    header('Location: ' . $redirect);
    exit;
}

$action = trim((string)($_POST['action'] ?? ''));
$allowedPerms = array_keys(THAMANI_ADMIN_PERMISSIONS);
$rawPerms = $_POST['permissions'] ?? [];
$cleanPerms = is_array($rawPerms) ? array_values(array_intersect($allowedPerms, array_map('strval', $rawPerms))) : [];

if ($action === 'create_subadmin') {
    $fullName = trim((string)($_POST['full_name'] ?? ''));
    $email = trim((string)($_POST['email'] ?? ''));
    $role = trim((string)($_POST['role'] ?? 'subadmin'));
    $password = (string)($_POST['password'] ?? '');
    $customCode = trim((string)($_POST['admin_id'] ?? ''));

    if (!in_array($role, ['subadmin', 'bursar'], true)) {
        $role = 'subadmin';
    }
    if ($role === 'bursar' && empty($cleanPerms)) {
        $cleanPerms = ['fees'];
    }

    if ($fullName === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($password) < 6) {
        $_SESSION['admin_flash'] = ['type' => 'error', 'message' => 'Provide a valid name, email, and password (at least 6 characters).'];
        header('Location: ' . $redirect);
        exit;
    }

    if ($customCode === '') {
        $prefix = $role === 'bursar' ? 'BUR' : 'SUB';
        $customCode = $prefix . '-' . date('Y') . '-' . random_int(100, 999);
    }

    $hash = password_hash($password, PASSWORD_DEFAULT);
    $permsJson = json_encode($cleanPerms);

    $stmt = thamani_db_prepare(
        $GLOBALS['conn'],
        "INSERT INTO admins (admin_id, full_name, email, role, permissions_json, password_hash, must_change_password, is_active)
         VALUES (?, ?, ?, ?, ?, ?, 0, 1)"
    );
    if (!$stmt) {
        $_SESSION['admin_flash'] = ['type' => 'error', 'message' => 'Database error preparing sub-admin account.'];
        header('Location: ' . $redirect);
        exit;
    }
    thamani_db_stmt_bind_param($stmt, 'ssssss', $customCode, $fullName, $email, $role, $permsJson, $hash);
    $ok = thamani_db_stmt_execute($stmt);
    $err = thamani_db_stmt_error($stmt);
    thamani_db_stmt_close($stmt);

    if (!$ok) {
        $_SESSION['admin_flash'] = ['type' => 'error', 'message' => 'Could not create account (email or code may already exist). ' . $err];
    } else {
        thamani_audit_admin_action($GLOBALS['conn'], "Created {$role} account {$customCode} ({$fullName}) with roles: " . implode(', ', $cleanPerms));
        $_SESSION['admin_flash'] = ['type' => 'success', 'message' => "Created {$role} account {$customCode} for {$fullName}."];
    }
} elseif ($action === 'update_subadmin') {
    $targetId = (int)($_POST['id'] ?? 0);
    $role = trim((string)($_POST['role'] ?? 'subadmin'));
    $isActive = ((string)($_POST['is_active'] ?? '1') === '1') ? 1 : 0;

    if ($targetId <= 0 || $targetId === (int)($_SESSION['admin_id'] ?? 0)) {
        $_SESSION['admin_flash'] = ['type' => 'error', 'message' => 'Cannot modify your own active superadmin account here.'];
        header('Location: ' . $redirect);
        exit;
    }
    if (!in_array($role, ['subadmin', 'bursar'], true)) {
        $role = 'subadmin';
    }
    if ($role === 'bursar' && empty($cleanPerms)) {
        $cleanPerms = ['fees'];
    }

    $permsJson = json_encode($cleanPerms);
    $stmt = thamani_db_prepare(
        $GLOBALS['conn'],
        "UPDATE admins SET role = ?, permissions_json = ?, is_active = ? WHERE id = ? AND LOWER(COALESCE(role, 'admin')) <> 'admin'"
    );
    if ($stmt) {
        thamani_db_stmt_bind_param($stmt, 'ssii', $role, $permsJson, $isActive, $targetId);
        thamani_db_stmt_execute($stmt);
        thamani_db_stmt_close($stmt);
        thamani_audit_admin_action($GLOBALS['conn'], "Updated roles for account #{$targetId} ({$role}, active={$isActive}): " . implode(', ', $cleanPerms));
        $_SESSION['admin_flash'] = ['type' => 'success', 'message' => 'Updated sub-admin roles and status.'];
    }
} elseif ($action === 'reset_subadmin_password') {
    $targetId = (int)($_POST['id'] ?? 0);
    $newPass = (string)($_POST['new_password'] ?? '');
    if ($targetId <= 0 || strlen($newPass) < 6) {
        $_SESSION['admin_flash'] = ['type' => 'error', 'message' => 'New password must be at least 6 characters.'];
        header('Location: ' . $redirect);
        exit;
    }
    $hash = password_hash($newPass, PASSWORD_DEFAULT);
    $stmt = thamani_db_prepare(
        $GLOBALS['conn'],
        "UPDATE admins SET password_hash = ? WHERE id = ? AND LOWER(COALESCE(role, 'admin')) <> 'admin'"
    );
    if ($stmt) {
        thamani_db_stmt_bind_param($stmt, 'si', $hash, $targetId);
        thamani_db_stmt_execute($stmt);
        thamani_db_stmt_close($stmt);
        thamani_audit_admin_action($GLOBALS['conn'], "Reset password for sub-admin account #{$targetId}");
        $_SESSION['admin_flash'] = ['type' => 'success', 'message' => 'Password updated for sub-admin account.'];
    }
}

header('Location: ' . $redirect);
exit;
