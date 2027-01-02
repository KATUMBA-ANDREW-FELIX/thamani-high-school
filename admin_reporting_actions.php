<?php
/**
 * Thamani High School - Academic Reporting Actions Controller
 * -------------------------------------------------------------
 * Admin endpoint for managing exam reporting windows, subject teacher assignments,
 * and customizable grading scales.
 */

require_once 'auth_admin.php';
require_admin_login();
require_once 'conn.php';
require_once 'sms_helper.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: admin_dashboard.php?tab=tab-admin-reporting#tab-admin-reporting');
    exit;
}

$action = trim($_POST['action'] ?? '');
$redirectTab = 'admin_dashboard.php?tab=tab-admin-reporting#tab-admin-reporting';

switch ($action) {
    case 'create_window':
        $title          = trim($_POST['title'] ?? '');
        $year           = trim($_POST['academic_year'] ?? date('Y'));
        $term           = trim($_POST['term'] ?? 'Term I');
        $type           = trim($_POST['assessment_type'] ?? 'EOT');
        $isOpen         = isset($_POST['is_open']) ? 1 : 0;
        $isPublished    = isset($_POST['is_published']) ? 1 : 0;
        $showPositions  = isset($_POST['show_positions']) ? 1 : 0;

        if ($title === '') {
            $title = "{$year} {$term} - " . strtoupper($type);
        }

        $stmt = thamani_db_prepare($conn, "INSERT INTO reporting_windows (title, academic_year, term, assessment_type, is_open, is_published, show_positions) VALUES (?, ?, ?, ?, ?, ?, ?)");
        if ($stmt) {
            thamani_db_stmt_bind_param($stmt, "ssssiii", $title, $year, $term, $type, $isOpen, $isPublished, $showPositions);
            thamani_db_stmt_execute($stmt);
            thamani_db_stmt_close($stmt);
            $_SESSION['admin_flash'] = ['type' => 'success', 'message' => "Reporting Window '{$title}' created successfully."];
        } else {
            $_SESSION['admin_flash'] = ['type' => 'error', 'message' => "Failed to create reporting window."];
        }
        break;

    case 'toggle_window_open':
        $id     = (int)($_POST['window_id'] ?? 0);
        $status = (int)($_POST['status'] ?? 0);
        $stmt   = thamani_db_prepare($conn, "UPDATE reporting_windows SET is_open = ? WHERE id = ?");
        if ($stmt) {
            thamani_db_stmt_bind_param($stmt, "ii", $status, $id);
            thamani_db_stmt_execute($stmt);
            thamani_db_stmt_close($stmt);
            $msg = $status === 1 ? "Reporting Window opened for teacher marks entry." : "Reporting Window closed and locked.";
            $_SESSION['admin_flash'] = ['type' => 'success', 'message' => $msg];
        }
        break;

    case 'toggle_window_published':
        $id     = (int)($_POST['window_id'] ?? 0);
        $status = (int)($_POST['status'] ?? 0);
        $sendSms = isset($_POST['send_sms']) && (int)$_POST['send_sms'] === 1;
        $stmt   = thamani_db_prepare($conn, "UPDATE reporting_windows SET is_published = ? WHERE id = ?");
        if ($stmt) {
            thamani_db_stmt_bind_param($stmt, "ii", $status, $id);
            thamani_db_stmt_execute($stmt);
            thamani_db_stmt_close($stmt);
            $msg = $status === 1 ? "Results published to Student & Parent portals." : "Results unpublished from student view.";

            if ($status === 1 && $sendSms) {
                $title = '';
                $titleStmt = thamani_db_prepare($conn, "SELECT title FROM reporting_windows WHERE id = ? LIMIT 1");
                if ($titleStmt) {
                    thamani_db_stmt_bind_param($titleStmt, 'i', $id);
                    thamani_db_stmt_execute($titleStmt);
                    $titleResult = thamani_db_stmt_get_result($titleStmt);
                    if ($titleResult && $titleRow = thamani_db_fetch_assoc($titleResult)) {
                        $title = (string)$titleRow['title'];
                    }
                    thamani_db_stmt_close($titleStmt);
                }

                $recipientStmt = thamani_db_prepare($conn,
                    "SELECT DISTINCT s.full_name, s.guardian_name, s.guardian_phone
                       FROM student_marks sm
                       JOIN students s ON s.id = sm.student_id
                      WHERE sm.window_id = ?
                        AND s.guardian_phone IS NOT NULL
                        AND TRIM(s.guardian_phone) <> ''");
                $phones = [];
                $phoneNames = [];
                if ($recipientStmt) {
                    thamani_db_stmt_bind_param($recipientStmt, 'i', $id);
                    thamani_db_stmt_execute($recipientStmt);
                    $recipientResult = thamani_db_stmt_get_result($recipientStmt);
                    if ($recipientResult) {
                        while ($recipient = thamani_db_fetch_assoc($recipientResult)) {
                            $phone = normalize_ug_phone((string)$recipient['guardian_phone']);
                            if (!is_valid_ug_phone($phone) || isset($phoneNames[$phone])) continue;
                            $phones[] = $phone;
                            $phoneNames[$phone] = (string)($recipient['guardian_name'] ?: $recipient['full_name']);
                        }
                    }
                    thamani_db_stmt_close($recipientStmt);
                }

                $smsMessage = "Thamani High School: {$title} results have been published. Please log in to the Parent/Student portal to view the report card.";
                $creds = get_egosms_credentials($conn);
                $sentCount = 0;
                $creditsUsed = 0;
                $smsError = '';

                if (empty($phones)) {
                    $smsError = 'No valid guardian phone numbers were found for students in this report window.';
                } elseif (empty($creds['username']) || empty($creds['password'])) {
                    $smsError = 'SMS credentials are not configured.';
                } elseif (bitlink_pay_get_wallet_balance($conn) < (count($phones) * egosms_credit_count($smsMessage))) {
                    $smsError = 'SMS credits are insufficient for the selected parent recipients.';
                } else {
                    $lastRaw = '';
                    $lastStatus = 'SUCCESS';
                    foreach (array_chunk($phones, 1000) as $phoneChunk) {
                        $smsResult = egosms_send($phoneChunk, $smsMessage, $creds['username'], $creds['password']);
                        $sentCount += (int)$smsResult['sent_count'];
                        $creditsUsed += (int)($smsResult['credit_count'] ?? 0);
                        $lastRaw = (string)$smsResult['raw'];
                        if (!$smsResult['success']) {
                            $lastStatus = $sentCount > 0 ? 'PARTIAL' : 'FAILED';
                            $smsError = (string)($smsResult['error'] ?? '');
                        }
                    }
                    log_sms_batch(
                        $conn,
                        (int)($_SESSION['admin_id'] ?? 0),
                        'admin',
                        $sentCount,
                        'Report Publication',
                        $smsMessage,
                        $sentCount === count($phones) ? 'SUCCESS' : $lastStatus,
                        $lastRaw
                    );
                    if ($creditsUsed > 0) {
                        bitlink_pay_adjust_wallet_balance($conn, -$creditsUsed);
                    }
                }

                if ($sentCount > 0) {
                    $msg .= " SMS sent to {$sentCount} parent/guardian recipient(s).";
                } elseif ($smsError !== '') {
                    $msg .= " SMS was not sent: {$smsError}";
                }
            }
            $_SESSION['admin_flash'] = ['type' => 'success', 'message' => $msg];
        }
        break;

    case 'toggle_show_positions':
        $id     = (int)($_POST['window_id'] ?? 0);
        $status = (int)($_POST['status'] ?? 0);
        $stmt   = thamani_db_prepare($conn, "UPDATE reporting_windows SET show_positions = ? WHERE id = ?");
        if ($stmt) {
            thamani_db_stmt_bind_param($stmt, "ii", $status, $id);
            thamani_db_stmt_execute($stmt);
            thamani_db_stmt_close($stmt);
            $msg = $status === 1 ? "Stream ranking/positions set to SHOW on report cards." : "Stream ranking/positions HIDE from report cards.";
            $_SESSION['admin_flash'] = ['type' => 'success', 'message' => $msg];
        }
        break;

    case 'toggle_show_points':
        $id     = (int)($_POST['window_id'] ?? 0);
        $status = (int)($_POST['status'] ?? 0);
        $stmt   = thamani_db_prepare($conn, "UPDATE reporting_windows SET show_points = ? WHERE id = ?");
        if ($stmt) {
            thamani_db_stmt_bind_param($stmt, "ii", $status, $id);
            thamani_db_stmt_execute($stmt);
            thamani_db_stmt_close($stmt);
            $msg = $status === 1 ? "Points / Aggregates column set to SHOW on report cards." : "Points / Aggregates column DISABLED & HIDDEN from report cards.";
            $_SESSION['admin_flash'] = ['type' => 'success', 'message' => $msg];
        }
        break;

    case 'update_level_points_config':
        $id = (int)($_POST['window_id'] ?? 0);
        $preset = trim($_POST['preset'] ?? 'custom');
        $disabledLevels = $_POST['disabled_levels'] ?? [];

        $showPoints = 1;
        $disabledStr = '';

        if ($preset === 'all_enabled') {
            $showPoints = 1;
            $disabledStr = '';
        } else if ($preset === 'all_disabled') {
            $showPoints = 0;
            $disabledStr = '';
        } else if ($preset === 'o_level_disabled') {
            $showPoints = 1;
            $disabledStr = 'Senior 1,Senior 2,Senior 3,Senior 4';
        } else if ($preset === 'a_level_disabled') {
            $showPoints = 1;
            $disabledStr = 'Senior 5,Senior 6';
        } else {
            $showPoints = 1;
            if (is_array($disabledLevels)) {
                $cleanLevels = array_filter(array_map('trim', $disabledLevels));
                $disabledStr = implode(',', $cleanLevels);
                if (count($cleanLevels) >= 6) {
                    $showPoints = 0;
                    $disabledStr = '';
                }
            } else if (is_string($disabledLevels)) {
                $disabledStr = trim($disabledLevels);
            }
        }

        $stmt = thamani_db_prepare($conn, "UPDATE reporting_windows SET show_points = ?, disabled_points_levels = ? WHERE id = ?");
        if ($stmt) {
            thamani_db_stmt_bind_param($stmt, "isi", $showPoints, $disabledStr, $id);
            thamani_db_stmt_execute($stmt);
            thamani_db_stmt_close($stmt);
            $_SESSION['admin_flash'] = ['type' => 'success', 'message' => "Points column configuration by class level updated."];
        }
        break;

    case 'delete_window':
        $id = (int)($_POST['window_id'] ?? 0);
        if ($id > 0) {
            $stmt = thamani_db_prepare($conn, "DELETE FROM reporting_windows WHERE id = ?");
            if ($stmt) {
                thamani_db_stmt_bind_param($stmt, "i", $id);
                thamani_db_stmt_execute($stmt);
                thamani_db_stmt_close($stmt);
                $_SESSION['admin_flash'] = ['type' => 'success', 'message' => "Reporting Window deleted."];
            }
        }
        break;

    case 'assign_subject_teacher':
        $teacherId  = (int)($_POST['teacher_id'] ?? 0);
        $subject    = trim($_POST['subject'] ?? '');
        $classLevel = trim($_POST['class_level'] ?? '');
        $stream     = trim($_POST['stream'] ?? 'All Streams');

        if ($teacherId <= 0 || $subject === '' || $classLevel === '') {
            $_SESSION['admin_flash'] = ['type' => 'error', 'message' => "All fields are required to assign a subject teacher."];
            break;
        }

        $teacherCheck = thamani_db_prepare($conn, 'SELECT classes_taught FROM teachers WHERE id = ? LIMIT 1');
        if (!$teacherCheck) {
            error_log('[Subject Teacher Assignment Teacher Check Prepare] ' . thamani_db_error($conn));
            $_SESSION['admin_flash'] = ['type' => 'error', 'message' => 'Could not verify the selected teacher.'];
            break;
        }
        thamani_db_stmt_bind_param($teacherCheck, 'i', $teacherId);
        $teacherCheckExecuted = thamani_db_stmt_execute($teacherCheck);
        $teacherCheckResult = $teacherCheckExecuted ? thamani_db_stmt_get_result($teacherCheck) : false;
        $selectedTeacher = $teacherCheckResult ? thamani_db_fetch_assoc($teacherCheckResult) : null;
        if (!$teacherCheckExecuted) {
            error_log('[Subject Teacher Assignment Teacher Check] ' . thamani_db_stmt_error($teacherCheck));
        }
        thamani_db_stmt_close($teacherCheck);
        if (!$teacherCheckExecuted || !$selectedTeacher) {
            $_SESSION['admin_flash'] = ['type' => 'error', 'message' => 'The selected teacher could not be found.'];
            break;
        }

        $existingAssignment = thamani_db_prepare(
            $conn,
            'SELECT id FROM teacher_subject_assignments
             WHERE teacher_id = ? AND subject = ? AND class_level = ? AND stream = ? LIMIT 1'
        );
        if (!$existingAssignment) {
            error_log('[Subject Teacher Assignment Duplicate Check Prepare] ' . thamani_db_error($conn));
            $_SESSION['admin_flash'] = ['type' => 'error', 'message' => 'Could not verify the requested subject assignment.'];
            break;
        }
        thamani_db_stmt_bind_param($existingAssignment, 'isss', $teacherId, $subject, $classLevel, $stream);
        $existingAssignmentExecuted = thamani_db_stmt_execute($existingAssignment);
        $existingAssignmentResult = $existingAssignmentExecuted ? thamani_db_stmt_get_result($existingAssignment) : false;
        $duplicateAssignment = $existingAssignmentResult ? thamani_db_fetch_assoc($existingAssignmentResult) : null;
        if (!$existingAssignmentExecuted) {
            error_log('[Subject Teacher Assignment Duplicate Check] ' . thamani_db_stmt_error($existingAssignment));
        }
        thamani_db_stmt_close($existingAssignment);
        if (!$existingAssignmentExecuted) {
            $_SESSION['admin_flash'] = ['type' => 'error', 'message' => 'Could not verify the requested subject assignment.'];
            break;
        }
        if ($duplicateAssignment) {
            $_SESSION['admin_flash'] = ['type' => 'error', 'message' => 'This teacher already has that subject assignment for the selected class and stream.'];
            break;
        }

        $assignmentCounts = thamani_db_prepare(
            $conn,
            'SELECT COUNT(DISTINCT subject) AS subject_count
             FROM teacher_subject_assignments WHERE teacher_id = ?'
        );
        if (!$assignmentCounts) {
            error_log('[Subject Teacher Assignment Counts Prepare] ' . thamani_db_error($conn));
            $_SESSION['admin_flash'] = ['type' => 'error', 'message' => 'Could not check the teacher assignment limits.'];
            break;
        }
        thamani_db_stmt_bind_param($assignmentCounts, 'i', $teacherId);
        $countsExecuted = thamani_db_stmt_execute($assignmentCounts);
        $countsResult = $countsExecuted ? thamani_db_stmt_get_result($assignmentCounts) : false;
        $counts = $countsResult ? thamani_db_fetch_assoc($countsResult) : null;
        if (!$countsExecuted) {
            error_log('[Subject Teacher Assignment Counts] ' . thamani_db_stmt_error($assignmentCounts));
        }
        thamani_db_stmt_close($assignmentCounts);
        if (!$countsExecuted || !$counts) {
            $_SESSION['admin_flash'] = ['type' => 'error', 'message' => 'Could not check the teacher assignment limits.'];
            break;
        }

        $hasSubject = thamani_db_prepare(
            $conn,
            'SELECT id FROM teacher_subject_assignments WHERE teacher_id = ? AND subject = ? LIMIT 1'
        );
        if (!$hasSubject) {
            error_log('[Subject Teacher Assignment Subject Check Prepare] ' . thamani_db_error($conn));
            $_SESSION['admin_flash'] = ['type' => 'error', 'message' => 'Could not check the teacher subject limit.'];
            break;
        }
        thamani_db_stmt_bind_param($hasSubject, 'is', $teacherId, $subject);
        $hasSubjectExecuted = thamani_db_stmt_execute($hasSubject);
        $hasSubjectResult = $hasSubjectExecuted ? thamani_db_stmt_get_result($hasSubject) : false;
        $subjectAlreadyAssigned = $hasSubjectResult ? thamani_db_fetch_assoc($hasSubjectResult) : null;
        if (!$hasSubjectExecuted) {
            error_log('[Subject Teacher Assignment Subject Check] ' . thamani_db_stmt_error($hasSubject));
        }
        thamani_db_stmt_close($hasSubject);
        if (!$hasSubjectExecuted) {
            $_SESSION['admin_flash'] = ['type' => 'error', 'message' => 'Could not check the teacher subject limit.'];
            break;
        }
        if (!$subjectAlreadyAssigned && (int)$counts['subject_count'] >= 2) {
            $_SESSION['admin_flash'] = ['type' => 'error', 'message' => 'A teacher can be assigned a maximum of 2 subjects.'];
            break;
        }

        $teacherClasses = array_filter(array_map('trim', explode(',', (string)($selectedTeacher['classes_taught'] ?? ''))));
        $assignedClasses = thamani_db_prepare(
            $conn,
            'SELECT DISTINCT class_level FROM teacher_subject_assignments WHERE teacher_id = ?'
        );
        if (!$assignedClasses) {
            error_log('[Subject Teacher Assignment Class Check Prepare] ' . thamani_db_error($conn));
            $_SESSION['admin_flash'] = ['type' => 'error', 'message' => 'Could not check the teacher class limit.'];
            break;
        }
        thamani_db_stmt_bind_param($assignedClasses, 'i', $teacherId);
        $classesExecuted = thamani_db_stmt_execute($assignedClasses);
        $classesResult = $classesExecuted ? thamani_db_stmt_get_result($assignedClasses) : false;
        $teacherClasses = array_fill_keys($teacherClasses, true);
        if ($classesResult) {
            while ($assignedClass = thamani_db_fetch_assoc($classesResult)) {
                $assignedClassName = trim((string)($assignedClass['class_level'] ?? ''));
                if ($assignedClassName !== '') {
                    $teacherClasses[$assignedClassName] = true;
                }
            }
        }
        if (!$classesExecuted) {
            error_log('[Subject Teacher Assignment Class Check] ' . thamani_db_stmt_error($assignedClasses));
        }
        thamani_db_stmt_close($assignedClasses);
        if (!$classesExecuted) {
            $_SESSION['admin_flash'] = ['type' => 'error', 'message' => 'Could not check the teacher class limit.'];
            break;
        }
        if (!isset($teacherClasses[$classLevel]) && count($teacherClasses) >= 3) {
            $_SESSION['admin_flash'] = ['type' => 'error', 'message' => 'A teacher can be assigned a maximum of 3 classes.'];
            break;
        }

        $ins = thamani_db_prepare($conn, "INSERT INTO teacher_subject_assignments (teacher_id, subject, class_level, stream) VALUES (?, ?, ?, ?)");
        if ($ins) {
            thamani_db_stmt_bind_param($ins, "isss", $teacherId, $subject, $classLevel, $stream);
            $saved = thamani_db_stmt_execute($ins);
            if (!$saved) {
                error_log('[Subject Teacher Assignment Insert] ' . thamani_db_stmt_error($ins));
            }
            thamani_db_stmt_close($ins);
            $_SESSION['admin_flash'] = $saved
                ? ['type' => 'success', 'message' => "Teacher assigned to {$subject} ({$classLevel} - {$stream}) successfully."]
                : ['type' => 'error', 'message' => 'Could not save the requested subject assignment.'];
        } else {
            error_log('[Subject Teacher Assignment Insert Prepare] ' . thamani_db_error($conn));
            $_SESSION['admin_flash'] = ['type' => 'error', 'message' => 'Could not save the requested subject assignment.'];
        }
        break;

    case 'delete_subject_assignment':
        $id = (int)($_POST['assignment_id'] ?? 0);
        if ($id > 0) {
            $stmt = thamani_db_prepare($conn, "DELETE FROM teacher_subject_assignments WHERE id = ?");
            if ($stmt) {
                thamani_db_stmt_bind_param($stmt, "i", $id);
                thamani_db_stmt_execute($stmt);
                thamani_db_stmt_close($stmt);
                $_SESSION['admin_flash'] = ['type' => 'success', 'message' => "Subject assignment removed."];
            }
        }
        break;

    case 'save_grading_scale':
        $scaleName  = trim($_POST['scale_name'] ?? 'O-Level Standard');
        $minScore   = floatval($_POST['min_score'] ?? 0);
        $maxScore   = floatval($_POST['max_score'] ?? 100);
        $grade      = trim($_POST['grade'] ?? 'D1');
        $points     = (int)($_POST['points'] ?? 1);
        $remark     = trim($_POST['remark'] ?? '');
        $edLevel    = trim($_POST['education_level'] ?? 'O-Level');

        $stmt = thamani_db_prepare($conn, "INSERT INTO grading_scales (scale_name, min_score, max_score, grade, points, remark, education_level) VALUES (?, ?, ?, ?, ?, ?, ?)");
        if ($stmt) {
            thamani_db_stmt_bind_param($stmt, "sddsiss", $scaleName, $minScore, $maxScore, $grade, $points, $remark, $edLevel);
            thamani_db_stmt_execute($stmt);
            thamani_db_stmt_close($stmt);
            $_SESSION['admin_flash'] = ['type' => 'success', 'message' => "Grade boundary rule '{$grade}' added to {$edLevel} scale."];
        }
        break;

    case 'delete_grading_scale':
        $id = (int)($_POST['scale_id'] ?? 0);
        if ($id > 0) {
            $stmt = thamani_db_prepare($conn, "DELETE FROM grading_scales WHERE id = ?");
            if ($stmt) {
                thamani_db_stmt_bind_param($stmt, "i", $id);
                thamani_db_stmt_execute($stmt);
                thamani_db_stmt_close($stmt);
                $_SESSION['admin_flash'] = ['type' => 'success', 'message' => "Grade rule removed."];
            }
        }
        break;

    case 'add_stream':
        $streamName = trim($_POST['stream_name'] ?? '');
        $streamCode = trim($_POST['stream_code'] ?? '');
        $desc       = trim($_POST['description'] ?? '');

        if ($streamName === '') {
            $_SESSION['admin_flash'] = ['type' => 'error', 'message' => "Stream name is required."];
            break;
        }

        $chk = thamani_db_prepare($conn, "SELECT id FROM school_streams WHERE stream_name = ? LIMIT 1");
        if ($chk) {
            thamani_db_stmt_bind_param($chk, "s", $streamName);
            thamani_db_stmt_execute($chk);
            $resC = thamani_db_stmt_get_result($chk);
            if ($resC && thamani_db_fetch_assoc($resC)) {
                thamani_db_stmt_close($chk);
                $_SESSION['admin_flash'] = ['type' => 'error', 'message' => "Stream name '{$streamName}' already exists."];
                break;
            }
            thamani_db_stmt_close($chk);
        }

        $ins = thamani_db_prepare($conn, "INSERT INTO school_streams (stream_name, stream_code, description, is_active) VALUES (?, ?, ?, 1)");
        if ($ins) {
            thamani_db_stmt_bind_param($ins, "sss", $streamName, $streamCode, $desc);
            thamani_db_stmt_execute($ins);
            thamani_db_stmt_close($ins);
            $_SESSION['admin_flash'] = ['type' => 'success', 'message' => "Custom Stream '{$streamName}' created successfully! System-wide selection menus updated."];
        }
        break;

    case 'edit_stream':
        $id         = (int)($_POST['stream_id'] ?? 0);
        $streamName = trim($_POST['stream_name'] ?? '');
        $streamCode = trim($_POST['stream_code'] ?? '');
        $desc       = trim($_POST['description'] ?? '');
        $isActive   = isset($_POST['is_active']) ? (int)$_POST['is_active'] : 1;

        if ($id <= 0 || $streamName === '') {
            $_SESSION['admin_flash'] = ['type' => 'error', 'message' => "Stream ID and name are required."];
            break;
        }

        $upd = thamani_db_prepare($conn, "UPDATE school_streams SET stream_name = ?, stream_code = ?, description = ?, is_active = ? WHERE id = ?");
        if ($upd) {
            thamani_db_stmt_bind_param($upd, "sssii", $streamName, $streamCode, $desc, $isActive, $id);
            thamani_db_stmt_execute($upd);
            thamani_db_stmt_close($upd);
            $_SESSION['admin_flash'] = ['type' => 'success', 'message' => "Stream '{$streamName}' updated successfully."];
        }
        break;

    case 'toggle_stream_status':
        $id     = (int)($_POST['stream_id'] ?? 0);
        $status = (int)($_POST['status'] ?? 0);
        $stmt   = thamani_db_prepare($conn, "UPDATE school_streams SET is_active = ? WHERE id = ?");
        if ($stmt) {
            thamani_db_stmt_bind_param($stmt, "ii", $status, $id);
            thamani_db_stmt_execute($stmt);
            thamani_db_stmt_close($stmt);
            $msg = $status === 1 ? "Stream activated for system usage." : "Stream deactivated.";
            $_SESSION['admin_flash'] = ['type' => 'success', 'message' => $msg];
        }
        break;

    case 'delete_stream':
        $id = (int)($_POST['stream_id'] ?? 0);
        if ($id > 0) {
            $stmt = thamani_db_prepare($conn, "DELETE FROM school_streams WHERE id = ?");
            if ($stmt) {
                thamani_db_stmt_bind_param($stmt, "i", $id);
                thamani_db_stmt_execute($stmt);
                thamani_db_stmt_close($stmt);
                $_SESSION['admin_flash'] = ['type' => 'success', 'message' => "Custom stream removed."];
            }
        }
        break;
}

header('Location: ' . $redirectTab);
exit;
