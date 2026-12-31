<?php

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

const THAMANI_SESSION_IDLE_TIMEOUT = 300;

function thamani_session_account(): ?array
{
    $accounts = [
        'admin' => 'admin_id',
        'teacher' => 'teacher_id',
        'student' => 'student_id',
        'alumni_editor' => 'alumni_editor_id',
    ];

    foreach ($accounts as $type => $key) {
        if (!empty($_SESSION[$key])) {
            return ['type' => $type, 'id' => (string)$_SESSION[$key]];
        }
    }

    return null;
}

function thamani_session_registry_ready($connection): bool
{
    if (!empty($_SESSION['_session_registry_ready'])) {
        return true;
    }

    $created = thamani_db_query(
        $connection,
        'CREATE TABLE IF NOT EXISTS active_sessions (
            account_type VARCHAR(32) NOT NULL,
            account_id VARCHAR(128) NOT NULL,
            session_id VARCHAR(128) NOT NULL,
            last_activity BIGINT NOT NULL,
            PRIMARY KEY (account_type, account_id)
        )'
    );
    if (!$created) {
        error_log('[Session Registry Create] ' . thamani_db_error($connection));
        return false;
    }

    $_SESSION['_session_registry_ready'] = 1;
    return true;
}

function thamani_register_authenticated_session($connection, string $accountType, string $accountId): bool
{
    if (!thamani_session_registry_ready($connection)) {
        http_response_code(503);
        exit('Unable to establish a secure portal session. Please try again later.');
    }

    $lookup = thamani_db_prepare(
        $connection,
        'SELECT session_id, last_activity FROM active_sessions WHERE account_type = ? AND account_id = ? LIMIT 1'
    );
    if (!$lookup) {
        error_log('[Session Registry Lookup Prepare] ' . thamani_db_error($connection));
        http_response_code(503);
        exit('Unable to establish a secure portal session. Please try again later.');
    }

    thamani_db_stmt_bind_param($lookup, 'ss', $accountType, $accountId);
    if (!thamani_db_stmt_execute($lookup)) {
        error_log('[Session Registry Lookup Execute] ' . thamani_db_stmt_error($lookup));
        thamani_db_stmt_close($lookup);
        http_response_code(503);
        exit('Unable to establish a secure portal session. Please try again later.');
    }
    $result = thamani_db_stmt_get_result($lookup);
    $current = $result ? thamani_db_fetch_assoc($result) : null;
    thamani_db_stmt_close($lookup);

    $now = time();
    if (
        $current
        && (int)$current['last_activity'] >= $now - THAMANI_SESSION_IDLE_TIMEOUT
        && (string)$current['session_id'] !== session_id()
    ) {
        $_SESSION['auth_notice'] = 'This account is already signed in on another device. For your security, only one active portal session is allowed. Try again after that session signs out or becomes inactive for five minutes.';
        return false;
    }

    $save = thamani_db_prepare(
        $connection,
        'INSERT INTO active_sessions (account_type, account_id, session_id, last_activity)
         VALUES (?, ?, ?, ?)
         ON CONFLICT (account_type, account_id)
         DO UPDATE SET session_id = excluded.session_id, last_activity = excluded.last_activity'
    );
    if (!$save) {
        error_log('[Session Registry Save Prepare] ' . thamani_db_error($connection));
        http_response_code(503);
        exit('Unable to establish a secure portal session. Please try again later.');
    }

    $activeSessionId = session_id();
    thamani_db_stmt_bind_param($save, 'sssi', $accountType, $accountId, $activeSessionId, $now);
    $saved = thamani_db_stmt_execute($save);
    if (!$saved) {
        error_log('[Session Registry Save Execute] ' . thamani_db_stmt_error($save));
    }
    thamani_db_stmt_close($save);

    if (!$saved) {
        http_response_code(503);
        exit('Unable to establish a secure portal session. Please try again later.');
    }

    $_SESSION['portal_session_id'] = $activeSessionId;
    $_SESSION['portal_last_activity'] = $now;
    return true;
}

function thamani_clear_authenticated_identity(): void
{
    unset(
        $_SESSION['admin_id'], $_SESSION['admin_code'], $_SESSION['admin_name'], $_SESSION['admin_email'],
        $_SESSION['admin_role'], $_SESSION['admin_permissions'], $_SESSION['must_change_password'], $_SESSION['admin_logged_in_at'],
        $_SESSION['teacher_id'], $_SESSION['teacher_staff_id'], $_SESSION['teacher_name'], $_SESSION['teacher_email'],
        $_SESSION['teacher_department'], $_SESSION['teacher_is_class_teacher'], $_SESSION['teacher_class_teacher_of'],
        $_SESSION['teacher_classes_taught'], $_SESSION['teacher_can_view_enrollments'], $_SESSION['teacher_logged_in_at'],
        $_SESSION['student_id'], $_SESSION['student_name'], $_SESSION['student_class'], $_SESSION['student_stream'],
        $_SESSION['student_must_change_password'], $_SESSION['student_logged_in_at'],
        $_SESSION['alumni_editor_id'], $_SESSION['alumni_editor_name'], $_SESSION['alumni_editor_email'],
        $_SESSION['alumni_editor_logged_in_at'], $_SESSION['portal_session_id'], $_SESSION['portal_last_activity']
    );
}

function thamani_validate_authenticated_session($connection): bool
{
    $account = thamani_session_account();
    if (!$account) {
        return true;
    }

    if (!thamani_session_registry_ready($connection)) {
        http_response_code(503);
        exit('Unable to validate your portal session. Please try again later.');
    }

    $sessionId = (string)($_SESSION['portal_session_id'] ?? '');
    $lookup = thamani_db_prepare(
        $connection,
        'SELECT session_id, last_activity FROM active_sessions WHERE account_type = ? AND account_id = ? LIMIT 1'
    );
    if (!$lookup) {
        error_log('[Session Validation Prepare] ' . thamani_db_error($connection));
        http_response_code(503);
        exit('Unable to validate your portal session. Please try again later.');
    }

    thamani_db_stmt_bind_param($lookup, 'ss', $account['type'], $account['id']);
    if (!thamani_db_stmt_execute($lookup)) {
        error_log('[Session Validation Execute] ' . thamani_db_stmt_error($lookup));
        thamani_db_stmt_close($lookup);
        http_response_code(503);
        exit('Unable to validate your portal session. Please try again later.');
    }
    $result = thamani_db_stmt_get_result($lookup);
    $registered = $result ? thamani_db_fetch_assoc($result) : null;
    thamani_db_stmt_close($lookup);

    if (
        !$registered
        || $sessionId === ''
        || !hash_equals($sessionId, session_id())
        || !hash_equals((string)$registered['session_id'], $sessionId)
    ) {
        $_SESSION['auth_notice'] = 'Your portal session is no longer active. Please sign in again.';
        thamani_clear_authenticated_identity();
        return false;
    }

    $now = time();
    if ((int)$registered['last_activity'] < $now - THAMANI_SESSION_IDLE_TIMEOUT) {
        $delete = thamani_db_prepare(
            $connection,
            'DELETE FROM active_sessions WHERE account_type = ? AND account_id = ? AND session_id = ?'
        );
        if ($delete) {
            thamani_db_stmt_bind_param($delete, 'sss', $account['type'], $account['id'], $sessionId);
            if (!thamani_db_stmt_execute($delete)) {
                error_log('[Session Expiry Delete] ' . thamani_db_stmt_error($delete));
            }
            thamani_db_stmt_close($delete);
        } else {
            error_log('[Session Expiry Delete Prepare] ' . thamani_db_error($connection));
        }
        $_SESSION['auth_notice'] = 'You were signed out after five minutes of inactivity. Please sign in again.';
        thamani_clear_authenticated_identity();
        return false;
    }

    $touch = thamani_db_prepare(
        $connection,
        'UPDATE active_sessions SET last_activity = ? WHERE account_type = ? AND account_id = ? AND session_id = ?'
    );
    if (!$touch) {
        error_log('[Session Activity Prepare] ' . thamani_db_error($connection));
        http_response_code(503);
        exit('Unable to update your portal session. Please try again later.');
    }
    thamani_db_stmt_bind_param($touch, 'isss', $now, $account['type'], $account['id'], $sessionId);
    $touched = thamani_db_stmt_execute($touch);
    if (!$touched) {
        error_log('[Session Activity Execute] ' . thamani_db_stmt_error($touch));
    }
    thamani_db_stmt_close($touch);

    if (!$touched) {
        http_response_code(503);
        exit('Unable to update your portal session. Please try again later.');
    }

    $_SESSION['portal_last_activity'] = $now;
    return true;
}

function thamani_end_authenticated_session($connection): void
{
    $account = thamani_session_account();
    $sessionId = (string)($_SESSION['portal_session_id'] ?? '');

    if ($account && $sessionId !== '' && thamani_session_registry_ready($connection)) {
        $delete = thamani_db_prepare(
            $connection,
            'DELETE FROM active_sessions WHERE account_type = ? AND account_id = ? AND session_id = ?'
        );
        if ($delete) {
            thamani_db_stmt_bind_param($delete, 'sss', $account['type'], $account['id'], $sessionId);
            if (!thamani_db_stmt_execute($delete)) {
                error_log('[Session Logout Delete] ' . thamani_db_stmt_error($delete));
            }
            thamani_db_stmt_close($delete);
        } else {
            error_log('[Session Logout Prepare] ' . thamani_db_error($connection));
        }
    }

    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(
            session_name(), '', time() - 42000,
            $params['path'], $params['domain'], $params['secure'], $params['httponly']
        );
    }
    session_destroy();
}
