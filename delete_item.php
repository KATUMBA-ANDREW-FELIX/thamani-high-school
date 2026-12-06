<?php
/**
 * Thamani High School - Universal Item Deletion Handler
 * ----------------------------------------------------
 * Allows Admins to delete any record/file.
 * Allows Teachers to delete items they uploaded/created.
 */

session_start();

$isAdmin   = !empty($_SESSION['admin_id']);
$isTeacher = !empty($_SESSION['teacher_id']);

if (!$isAdmin && !$isTeacher) {
    header('Location: login.php');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: admin_dashboard.php');
    exit;
}

require_once 'conn.php';
require_once 'auth_admin.php';
require_once 'cloudinary_helper.php';

$type       = trim($_POST['type']        ?? '');
$id         = (int)($_POST['id']         ?? 0);

if ($isAdmin && function_exists('thamani_audit_admin_action')) {
    $safeType = preg_replace('/[^A-Za-z0-9_-]/', '', substr($type, 0, 40));
    thamani_audit_admin_action($conn, 'Submitted record deletion for ' . $safeType . ' record #' . max(0, $id));
}

$tabMap = [
    'teacher'     => 'tab-admin-teachers',
    'student'     => 'tab-admin-enrollment',
    'alumni'      => 'tab-admin-alumni',
    'calendar'    => 'tab-admin-calendar',
    'gallery'     => 'tab-admin-gallery',
    'timetable'   => 'tab-admin-timetables',
    'duty_roster' => 'tab-admin-roster'
];
$defaultTab = $tabMap[$type] ?? 'tab-admin-overview';
$defaultRedirect = $isAdmin ? "admin_dashboard.php?tab={$defaultTab}#{$defaultTab}" : 'teacher_dashboard.php';

$rawRedirect = trim($_POST['redirect_to'] ?? $defaultRedirect);
$baseTarget  = explode('#', explode('?', $rawRedirect)[0])[0];
$allowedTargets = ['admin_dashboard.php', 'teacher_dashboard.php', 'enrollment_view.php', 'alumni_view.php', 'library.php', 'gallery.php', 'calendar.php'];

if (!in_array($baseTarget, $allowedTargets, true)) {
    $redirectTo = $defaultRedirect;
} else {
    if ($rawRedirect === 'admin_dashboard.php') {
        $redirectTo = "admin_dashboard.php?tab={$defaultTab}#{$defaultTab}";
    } else {
        $redirectTo = $rawRedirect;
    }
}

$setFlash = function($flashType, $msg) use ($redirectTo) {
    $payload = ['type' => $flashType, 'message' => $msg];
    $_SESSION['admin_flash']   = $payload;
    $_SESSION['library_flash'] = $payload;
    $_SESSION['calendar_flash'] = $payload;
    $_SESSION['gallery_flash']  = $payload;
    $_SESSION['enroll_flash']   = $payload;
    header('Location: ' . $redirectTo);
    exit;
};

if ($id <= 0) {
    $setFlash('error', 'Invalid item selected for deletion.');
}

$currentTeacherId = (int)($_SESSION['teacher_id'] ?? 0);

switch ($type) {
    // ============================================================
    // 1. TEACHER RECORD (Admin only)
    // ============================================================
    case 'teacher':
        if (!$isAdmin) {
            $setFlash('error', 'Only administrators can delete teacher records.');
        }
        $stmt = thamani_db_prepare($conn, "DELETE FROM teachers WHERE id = ?");
        if ($stmt) {
            thamani_db_stmt_bind_param($stmt, "i", $id);
            if (thamani_db_stmt_execute($stmt)) {
                thamani_db_stmt_close($stmt);
                $setFlash('success', 'Teacher record deleted successfully.');
            } else {
                thamani_db_stmt_close($stmt);
                $setFlash('error', 'Failed to delete teacher record.');
            }
        } else {
            $setFlash('error', 'Database error preparing teacher deletion.');
        }
        break;

    // ============================================================
    // 2. STUDENT ENROLLMENT RECORD (Admin only)
    // ============================================================
    case 'student':
        if (!$isAdmin) {
            $setFlash('error', 'Only administrators can delete student enrollment records.');
        }
        $stmt = thamani_db_prepare($conn, "DELETE FROM students WHERE id = ?");
        if ($stmt) {
            thamani_db_stmt_bind_param($stmt, "i", $id);
            if (thamani_db_stmt_execute($stmt)) {
                thamani_db_stmt_close($stmt);
                $setFlash('success', 'Student record deleted successfully.');
            } else {
                thamani_db_stmt_close($stmt);
                $setFlash('error', 'Failed to delete student record.');
            }
        } else {
            $setFlash('error', 'Database error preparing student deletion.');
        }
        break;

    // ============================================================
    // 3. ALUMNI RECORD (Admin only)
    // ============================================================
    case 'alumni':
        if (!$isAdmin) {
            $setFlash('error', 'Only administrators can delete alumni records.');
        }
        $stmt = thamani_db_prepare($conn, "DELETE FROM alumni WHERE id = ?");
        if ($stmt) {
            thamani_db_stmt_bind_param($stmt, "i", $id);
            if (thamani_db_stmt_execute($stmt)) {
                thamani_db_stmt_close($stmt);
                $setFlash('success', 'Alumni record deleted successfully.');
            } else {
                thamani_db_stmt_close($stmt);
                $setFlash('error', 'Failed to delete alumni record.');
            }
        } else {
            $setFlash('error', 'Database error preparing alumni deletion.');
        }
        break;

    // ============================================================
    // 4. CALENDAR & FEES DOCUMENT (Admin OR Uploader)
    // ============================================================
    case 'calendar':
        $check = thamani_db_prepare($conn, "SELECT id, title, file_path, stored_name, uploaded_by FROM calendar_documents WHERE id = ? LIMIT 1");
        if (!$check) { $setFlash('error', 'Database error checking calendar document.'); }
        thamani_db_stmt_bind_param($check, "i", $id);
        thamani_db_stmt_execute($check);
        $res = thamani_db_stmt_get_result($check);
        $item = $res ? thamani_db_fetch_assoc($res) : null;
        thamani_db_stmt_close($check);

        if (!$item) {
            $setFlash('error', 'Calendar document not found.');
        }

        // Permission check: Admin or Uploader
        if (!$isAdmin && (int)$item['uploaded_by'] !== $currentTeacherId) {
            $setFlash('error', 'You do not have permission to delete this document.');
        }

        // Delete physical file or Cloudinary resource if present
        if (!empty($item['file_path']) && (str_starts_with($item['file_path'], 'http://') || str_starts_with($item['file_path'], 'https://'))) {
            cloudinary_delete($item['stored_name'], 'raw');
        } else {
            if (!empty($item['file_path']) && file_exists(__DIR__ . '/' . $item['file_path'])) {
                @unlink(__DIR__ . '/' . $item['file_path']);
            }
            if (!empty($item['stored_name']) && file_exists(__DIR__ . '/calendar_docs/' . $item['stored_name'])) {
                @unlink(__DIR__ . '/calendar_docs/' . $item['stored_name']);
            }
        }

        $del = thamani_db_prepare($conn, "DELETE FROM calendar_documents WHERE id = ?");
        if (!$del) { $setFlash('error', 'Database error deleting calendar document.'); }
        thamani_db_stmt_bind_param($del, "i", $id);
        if (thamani_db_stmt_execute($del)) {
            thamani_db_stmt_close($del);
            $setFlash('success', 'Document "' . $item['title'] . '" deleted successfully.');
        } else {
            thamani_db_stmt_close($del);
            $setFlash('error', 'Failed to delete document from database.');
        }
        break;

    // ============================================================
    // 5. GALLERY PHOTO (Admin OR Uploader)
    // ============================================================
    case 'gallery':
        $check = thamani_db_prepare($conn, "SELECT id, title, file_path, stored_name, uploaded_by FROM gallery_photos WHERE id = ? LIMIT 1");
        if (!$check) { $setFlash('error', 'Database error checking gallery photo.'); }
        thamani_db_stmt_bind_param($check, "i", $id);
        thamani_db_stmt_execute($check);
        $res = thamani_db_stmt_get_result($check);
        $item = $res ? thamani_db_fetch_assoc($res) : null;
        thamani_db_stmt_close($check);

        if (!$item) {
            $setFlash('error', 'Gallery photo not found.');
        }

        // Permission check: Admin or Uploader
        if (!$isAdmin && (int)$item['uploaded_by'] !== $currentTeacherId) {
            $setFlash('error', 'You do not have permission to delete this photo.');
        }

        // Delete physical file or Cloudinary resource if present
        if (!empty($item['file_path']) && (str_starts_with($item['file_path'], 'http://') || str_starts_with($item['file_path'], 'https://'))) {
            cloudinary_delete($item['stored_name'], 'image');
        } else {
            if (!empty($item['file_path']) && file_exists(__DIR__ . '/' . $item['file_path'])) {
                @unlink(__DIR__ . '/' . $item['file_path']);
            }
            if (!empty($item['stored_name']) && file_exists(__DIR__ . '/gallery_images/' . $item['stored_name'])) {
                @unlink(__DIR__ . '/gallery_images/' . $item['stored_name']);
            }
        }

        $del = thamani_db_prepare($conn, "DELETE FROM gallery_photos WHERE id = ?");
        if (!$del) { $setFlash('error', 'Database error deleting gallery photo.'); }
        thamani_db_stmt_bind_param($del, "i", $id);
        if (thamani_db_stmt_execute($del)) {
            thamani_db_stmt_close($del);
            $setFlash('success', 'Photo "' . $item['title'] . '" deleted successfully.');
        } else {
            thamani_db_stmt_close($del);
            $setFlash('error', 'Failed to delete photo from database.');
        }
        break;

    // ============================================================
    // 6. LIBRARY RESOURCE (Admin OR Uploader)
    // ============================================================
    case 'library':
        $check = thamani_db_prepare($conn, "SELECT id, title, file_path, stored_name, uploaded_by FROM library_resources WHERE id = ? LIMIT 1");
        if (!$check) { $setFlash('error', 'Database error checking library resource.'); }
        thamani_db_stmt_bind_param($check, "i", $id);
        thamani_db_stmt_execute($check);
        $res = thamani_db_stmt_get_result($check);
        $item = $res ? thamani_db_fetch_assoc($res) : null;
        thamani_db_stmt_close($check);

        if (!$item) {
            $setFlash('error', 'Library resource not found.');
        }

        // Permission check: Admin or Uploader
        if (!$isAdmin && (int)$item['uploaded_by'] !== $currentTeacherId) {
            $setFlash('error', 'You do not have permission to delete this library resource.');
        }

        // Delete physical file or Cloudinary resource if present
        if (!empty($item['file_path']) && (str_starts_with($item['file_path'], 'http://') || str_starts_with($item['file_path'], 'https://'))) {
            cloudinary_delete($item['stored_name'], 'raw');
        } else {
            if (!empty($item['file_path']) && file_exists(__DIR__ . '/' . $item['file_path'])) {
                @unlink(__DIR__ . '/' . $item['file_path']);
            }
            if (!empty($item['stored_name']) && file_exists(__DIR__ . '/library/' . $item['stored_name'])) {
                @unlink(__DIR__ . '/library/' . $item['stored_name']);
            }
        }

        $del = thamani_db_prepare($conn, "DELETE FROM library_resources WHERE id = ?");
        if (!$del) { $setFlash('error', 'Database error deleting library resource.'); }
        thamani_db_stmt_bind_param($del, "i", $id);
        if (thamani_db_stmt_execute($del)) {
            thamani_db_stmt_close($del);
            $setFlash('success', 'Resource "' . $item['title'] . '" deleted successfully.');
        } else {
            thamani_db_stmt_close($del);
            $setFlash('error', 'Failed to delete library resource from database.');
        }
        break;

    // ============================================================
    // 7. CLASS TIMETABLE RECORD (Admin only)
    // ============================================================
    case 'timetable':
        if (!$isAdmin) {
            $setFlash('error', 'Only administrators can delete class timetables.');
        }
        $check = thamani_db_prepare($conn, "SELECT id, title, file_path FROM class_timetables WHERE id = ? LIMIT 1");
        if (!$check) { $setFlash('error', 'Database error checking class timetable.'); }
        thamani_db_stmt_bind_param($check, "i", $id);
        thamani_db_stmt_execute($check);
        $res = thamani_db_stmt_get_result($check);
        $item = $res ? thamani_db_fetch_assoc($res) : null;
        thamani_db_stmt_close($check);

        if (!$item) {
            $setFlash('error', 'Class timetable not found.');
        }

        if (!empty($item['file_path']) && file_exists(__DIR__ . '/' . $item['file_path'])) {
            @unlink(__DIR__ . '/' . $item['file_path']);
        }

        $stmt = thamani_db_prepare($conn, "DELETE FROM class_timetables WHERE id = ?");
        if ($stmt) {
            thamani_db_stmt_bind_param($stmt, "i", $id);
            if (thamani_db_stmt_execute($stmt)) {
                thamani_db_stmt_close($stmt);
                $setFlash('success', 'Timetable record deleted successfully.');
            } else {
                thamani_db_stmt_close($stmt);
                $setFlash('error', 'Failed to delete timetable record.');
            }
        } else {
            $setFlash('error', 'Database error preparing timetable deletion.');
        }
        break;

    // ============================================================
    // 8. TEACHER ON DUTY ROSTER RECORD (Admin OR Authorized Teacher)
    // ============================================================
    case 'duty_roster':
        $canDelete = false;
        if ($isAdmin) {
            $canDelete = true;
        } else if ($isTeacher) {
            $tStmt = thamani_db_prepare($conn, "SELECT can_manage_duty_roster FROM teachers WHERE id = ? LIMIT 1");
            if ($tStmt) {
                thamani_db_stmt_bind_param($tStmt, "i", $currentTeacherId);
                thamani_db_stmt_execute($tStmt);
                $tRes = thamani_db_stmt_get_result($tStmt);
                $tData = $tRes ? thamani_db_fetch_assoc($tRes) : null;
                thamani_db_stmt_close($tStmt);
                if (!empty($tData['can_manage_duty_roster'])) {
                    $canDelete = true;
                }
            }
        }
        if (!$canDelete) {
            $setFlash('error', 'You do not have permission to delete Duty Roster entries.');
        }
        $stmt = thamani_db_prepare($conn, "DELETE FROM teacher_duty_rosters WHERE id = ?");
        if ($stmt) {
            thamani_db_stmt_bind_param($stmt, "i", $id);
            if (thamani_db_stmt_execute($stmt)) {
                thamani_db_stmt_close($stmt);
                $setFlash('success', 'Duty roster entry deleted successfully.');
            } else {
                thamani_db_stmt_close($stmt);
                $setFlash('error', 'Failed to delete duty roster entry.');
            }
        } else {
            $setFlash('error', 'Database error preparing duty roster deletion.');
        }
        break;

    // ============================================================
    // 9. TEACHER PERSONAL SCHEDULE RECORD (Teacher owner OR Admin)
    // ============================================================
    case 'personal_schedule':
        $check = thamani_db_prepare($conn, "SELECT id, teacher_id, subject FROM teacher_personal_schedules WHERE id = ? LIMIT 1");
        if (!$check) { $setFlash('error', 'Database error checking schedule entry.'); }
        thamani_db_stmt_bind_param($check, "i", $id);
        thamani_db_stmt_execute($check);
        $res = thamani_db_stmt_get_result($check);
        $item = $res ? thamani_db_fetch_assoc($res) : null;
        thamani_db_stmt_close($check);

        if (!$item) {
            $setFlash('error', 'Schedule entry not found.');
        }

        if (!$isAdmin && (int)$item['teacher_id'] !== $currentTeacherId) {
            $setFlash('error', 'You do not have permission to delete this schedule entry.');
        }

        $stmt = thamani_db_prepare($conn, "DELETE FROM teacher_personal_schedules WHERE id = ?");
        if ($stmt) {
            thamani_db_stmt_bind_param($stmt, "i", $id);
            if (thamani_db_stmt_execute($stmt)) {
                thamani_db_stmt_close($stmt);
                $setFlash('success', 'Teaching schedule entry deleted successfully.');
            } else {
                thamani_db_stmt_close($stmt);
                $setFlash('error', 'Failed to delete schedule entry.');
            }
        } else {
            $setFlash('error', 'Database error preparing schedule deletion.');
        }
        break;

    default:
        $setFlash('error', 'Invalid deletion request.');
}

$setFlash('info', 'Action processed.');
?>
