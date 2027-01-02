<?php
/**
 * Thamani High School - Student Enrollment Handler (mysqli)
 * -----------------------------------------------------
 * - Validates all registration fields
 * - Detects duplicate LIN / UNEB index numbers
 * - Inserts student record via mysqli prepared statements
 * - Injects success/error alert HTML into enrollment.html
 *
 * Requires: conn.php exposing a mysqli connection named $conn
 */

session_start();
/** @var mysqli $conn */
define('THAMANI_SKIP_SCHEMA_INIT', true);
require_once __DIR__ . '/conn.php';
require_once __DIR__ . '/sms_helper.php';
require_once __DIR__ . '/bitlink_pay_helper.php';

set_time_limit(60);

$errors  = [];
$success = false;
$applicationReference = '';
$paymentProofPath = null;
$paymentProofStoredFile = null;
$enrollmentsLocked = (thamani_get_setting($conn, 'enrollments_locked', '0') === '1');
$optionalSubjectOptions = ['ICT', 'FN', 'ART', 'TD', 'KISWAHILI', 'LIGANDA', 'MUSIC'];
$seniorFiveCombinationOptions = [
    'PEM/ICT',
    'PCM/ICT',
    'BCM/ICT',
    'PAM/ICT',
    'BCA/ICT',
    'MEG/ICT',
    'MEA/ICT',
    'HEL/SM/HED/ICT',
];

if (!thamani_db_column_exists($conn, 'students', 'application_reference')) {
    if (!thamani_db_query($conn, "ALTER TABLE students ADD COLUMN application_reference " . ($conn->driver === 'pgsql' ? 'VARCHAR(100)' : 'TEXT'))) {
        error_log('[Enrollment Application Reference] Could not add the application_reference column.');
    }
}
foreach (['optional_subject', 'desired_combination'] as $enrollmentColumn) {
    if (!thamani_db_column_exists($conn, 'students', $enrollmentColumn)
        && !thamani_db_query($conn, "ALTER TABLE students ADD COLUMN {$enrollmentColumn} TEXT")) {
        error_log("[Enrollment Schema] Could not add the {$enrollmentColumn} column.");
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $enrollmentsLocked) {
    $errors[] = 'Student enrollments are currently locked by the Administration. Please contact the Admissions Office.';
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {

    // ---------- 1. Collect + trim inputs ----------
    $full_name             = trim($_POST['full_name']             ?? '');
    $date_of_birth         = trim($_POST['date_of_birth']         ?? '');
    $gender                = trim($_POST['gender']                ?? '');
    $nationality           = trim($_POST['nationality']           ?? '');
    $lin_number            = trim($_POST['lin_number']            ?? '');
    $previous_school       = trim($_POST['previous_school']       ?? '');
    $class_level           = trim($_POST['class_level']           ?? '');
    $optional_subject      = isset($_POST['optional_subject']) && is_string($_POST['optional_subject']) ? trim($_POST['optional_subject']) : '';
    $optionalSubjectChoice = isset($_POST['optional_subject_choice']) && is_string($_POST['optional_subject_choice']) ? trim($_POST['optional_subject_choice']) : '';
    $optionalSubjectOther  = isset($_POST['optional_subject_other']) && is_string($_POST['optional_subject_other']) ? trim($_POST['optional_subject_other']) : '';
    $desired_combination   = isset($_POST['desired_combination']) && is_string($_POST['desired_combination']) ? trim($_POST['desired_combination']) : '';
    $desiredCombinationChoice = isset($_POST['desired_combination_choice']) && is_string($_POST['desired_combination_choice']) ? trim($_POST['desired_combination_choice']) : '';
    $desiredCombinationOther = isset($_POST['desired_combination_other']) && is_string($_POST['desired_combination_other']) ? trim($_POST['desired_combination_other']) : '';
    $stream                = '';
    $guardian_name         = trim($_POST['guardian_name']         ?? '');
    $guardian_relationship = trim($_POST['guardian_relationship'] ?? '');
    $guardian_phone        = trim($_POST['guardian_phone']        ?? '');
    $guardian_email        = trim($_POST['guardian_email']        ?? '');
    $guardian_address      = trim($_POST['guardian_address']      ?? '');
    $guardian_occupation   = trim($_POST['guardian_occupation']   ?? '');
    $emergency_name        = trim($_POST['emergency_name']        ?? '');
    $emergency_phone       = trim($_POST['emergency_phone']       ?? '');
    $medical_notes         = trim($_POST['medical_notes']         ?? '');
    $declaration           = isset($_POST['declaration']) ? 1 : 0;

    // ---------- 2. Allowed values (server-side whitelist) ----------
    $allowedClasses = ['Senior 1','Senior 2','Senior 3','Senior 5'];
    $allowedGenders = ['Male','Female'];
    $allowedRels    = ['Father','Mother','Uncle','Aunt','Sibling','Guardian','Other'];

    // ---------- 3. Validate ----------

    // Student name
    if ($full_name === '') {
        $errors[] = 'Full student name is required.';
    } elseif (!preg_match("/^[\p{L}\s'\-\.]{2,150}$/u", $full_name)) {
        $errors[] = 'Full student name contains invalid characters.';
    }

    // Date of birth
    if ($date_of_birth === '') {
        $errors[] = 'Date of birth is required.';
    } else {
        $d = DateTime::createFromFormat('Y-m-d', $date_of_birth);
        if (!$d || $d->format('Y-m-d') !== $date_of_birth) {
            $errors[] = 'Date of birth is not a valid date.';
        } else {
            $today     = new DateTime();
            $age       = $d->diff($today)->y;
            $maxAge    = 30;
            if ($d > $today) {
                $errors[] = 'Date of birth cannot be in the future.';
            } elseif ($age < 9 || $age > $maxAge) {
                $errors[] = "Student age must be between 9 and {$maxAge} years.";
            }
        }
    }

    // Gender
    if ($gender === '') {
        $errors[] = 'Gender is required.';
    } elseif (!in_array($gender, $allowedGenders, true)) {
        $errors[] = 'Invalid gender selection.';
    }

    // Nationality
    if ($nationality === '') {
        $errors[] = 'Nationality is required.';
    } elseif (mb_strlen($nationality) > 60) {
        $errors[] = 'Nationality must be 60 characters or fewer.';
    }

    // LIN / UNEB index
    if ($lin_number === '') {
        $errors[] = 'LIN / UNEB index number is required.';
    } elseif (!preg_match("/^[A-Za-z0-9\/\-]{4,30}$/", $lin_number)) {
        $errors[] = 'LIN / UNEB index must be 4–30 characters (letters, numbers, / and - only).';
    }

    // Previous school
    if ($previous_school === '') {
        $errors[] = 'Previous / current school is required.';
    } elseif (mb_strlen($previous_school) > 150) {
        $errors[] = 'Previous school name must be 150 characters or fewer.';
    }

    // Class
    if ($class_level === '') {
        $errors[] = 'Class level is required.';
    } elseif (!in_array($class_level, $allowedClasses, true)) {
        $errors[] = 'Invalid class level selected.';
    }

    if (in_array($class_level, ['Senior 1', 'Senior 2', 'Senior 3'], true)) {
        if ($optionalSubjectChoice === 'Other') {
            if ($optionalSubjectOther === '') {
                $errors[] = 'Enter your other optional subject.';
            } else {
                $optional_subject = $optionalSubjectOther;
            }
        } elseif ($optionalSubjectChoice !== '') {
            if (!in_array($optionalSubjectChoice, $optionalSubjectOptions, true)) {
                $errors[] = 'Select a valid optional subject.';
            } elseif ($optionalSubjectOther !== '') {
                $errors[] = 'Choose Other from the optional subject list before entering a custom subject.';
            } else {
                $optional_subject = $optionalSubjectChoice;
            }
        } elseif ($optionalSubjectOther !== '') {
            $errors[] = 'Choose Other from the optional subject list before entering a custom subject.';
        }
        if ($optional_subject !== '' && mb_strlen($optional_subject) > 100) {
            $errors[] = 'Optional subject must be 100 characters or fewer.';
        }
        $desired_combination = '';
    } elseif ($class_level === 'Senior 5') {
        if ($desiredCombinationChoice === 'Other') {
            if ($desiredCombinationOther === '') {
                $errors[] = 'Enter your other Senior 5 combination.';
            } else {
                $desired_combination = $desiredCombinationOther;
            }
        } elseif ($desiredCombinationChoice !== '') {
            if (!in_array($desiredCombinationChoice, $seniorFiveCombinationOptions, true)) {
                $errors[] = 'Select a valid Senior 5 combination.';
            } elseif ($desiredCombinationOther !== '') {
                $errors[] = 'Choose Other from the combination list before entering a custom combination.';
            } else {
                $desired_combination = $desiredCombinationChoice;
            }
        } elseif ($desiredCombinationOther !== '') {
            $errors[] = 'Choose Other from the combination list before entering a custom combination.';
        }
        if ($desired_combination === '') {
            $errors[] = 'Your desired Senior 5 combination is required.';
        } elseif (mb_strlen($desired_combination) > 255) {
            $errors[] = 'Desired combination must be 255 characters or fewer.';
        }
        $optional_subject = '';
    } else {
        $optional_subject = '';
        $desired_combination = '';
    }

    // Guardian name
    if ($guardian_name === '') {
        $errors[] = 'Parent / guardian name is required.';
    } elseif (!preg_match("/^[\p{L}\s'\-\.]{2,150}$/u", $guardian_name)) {
        $errors[] = 'Parent / guardian name contains invalid characters.';
    }

    // Relationship
    if ($guardian_relationship === '') {
        $errors[] = 'Relationship to student is required.';
    } elseif (!in_array($guardian_relationship, $allowedRels, true)) {
        $errors[] = 'Invalid relationship selection.';
    }

    // Guardian phone
    if ($guardian_phone === '') {
        $errors[] = 'Parent / guardian phone number is required.';
    } elseif (!preg_match('/^[0-9]{10}$/', $guardian_phone)) {
        $errors[] = 'Parent / guardian phone number must contain exactly 10 digits.';
    }

    // Guardian email (optional)
    if ($guardian_email !== '' && !filter_var($guardian_email, FILTER_VALIDATE_EMAIL)) {
        $errors[] = 'Parent / guardian email address is not valid.';
    }
    if (mb_strlen($guardian_email) > 150) {
        $errors[] = 'Parent / guardian email must be 150 characters or fewer.';
    }

    // Guardian address (optional)
    if (mb_strlen($guardian_address) > 255) {
        $errors[] = 'Physical address must be 255 characters or fewer.';
    }

    // Guardian occupation (optional)
    if (mb_strlen($guardian_occupation) > 100) {
        $errors[] = 'Occupation must be 100 characters or fewer.';
    }

    // Emergency contact (optional, but if one is set, validate)
    if ($emergency_name !== '' && mb_strlen($emergency_name) > 150) {
        $errors[] = 'Emergency contact name must be 150 characters or fewer.';
    }
    if ($emergency_phone !== '' && !preg_match('/^[0-9]{10}$/', $emergency_phone)) {
        $errors[] = 'Emergency contact phone number must contain exactly 10 digits.';
    }

    // Medical notes (optional)
    if (mb_strlen($medical_notes) > 500) {
        $errors[] = 'Medical notes must be 500 characters or fewer.';
    }

    $paymentProofInfo = $_FILES['payment_proof'] ?? null;
    if (!is_array($paymentProofInfo) || !isset($paymentProofInfo['error']) || is_array($paymentProofInfo['error'])) {
        $errors[] = 'Proof of application fee payment is required.';
    } elseif ($paymentProofInfo['error'] === UPLOAD_ERR_NO_FILE) {
        $errors[] = 'Please upload proof of application fee payment.';
    } elseif ($paymentProofInfo['error'] !== UPLOAD_ERR_OK) {
        $errors[] = 'The payment proof image could not be uploaded. Please try again.';
    } elseif (!isset($paymentProofInfo['size']) || !is_numeric($paymentProofInfo['size']) || (int)$paymentProofInfo['size'] > 10 * 1024 * 1024) {
        $errors[] = 'The payment proof image must be no larger than 10MB.';
    }

    // Declaration
    if ($declaration !== 1) {
        $errors[] = 'You must accept the declaration to submit the application.';
    }

    // Helper for processing file uploads (PDF, DOC, images, NO videos)
    $handleDocUpload = function(array $fileInfo, string $prefix, string $linNum) use (&$errors): ?string {
        if (!isset($fileInfo['error']) || $fileInfo['error'] === UPLOAD_ERR_NO_FILE) {
            return null;
        }

        if ($fileInfo['error'] !== UPLOAD_ERR_OK) {
            $errors[] = "Error uploading {$prefix} document. Code: {$fileInfo['error']}";
            return null;
        }

        // 10MB limit
        if ($fileInfo['size'] > 10 * 1024 * 1024) {
            $errors[] = "The {$prefix} document exceeds the maximum size of 10MB.";
            return null;
        }

        $allowedExts = ['pdf', 'doc', 'docx', 'txt', 'rtf', 'odt', 'png', 'jpg', 'jpeg', 'webp'];
        $ext = strtolower(pathinfo($fileInfo['name'], PATHINFO_EXTENSION));

        if (!in_array($ext, $allowedExts, true)) {
            $errors[] = "Invalid file format for {$prefix} document. Allowed: PDF, DOC, DOCX, PNG, JPG. Video files are strictly prohibited.";
            return null;
        }

        // Validate MIME type to reject video formats
        $mime = '';
        if (function_exists('mime_content_type') && !empty($fileInfo['tmp_name'])) {
            $mime = @mime_content_type($fileInfo['tmp_name']) ?: '';
        }
        if (str_starts_with($mime, 'video/')) {
            $errors[] = "Video uploads are not allowed for {$prefix} documents.";
            return null;
        }

        $uploadDir = __DIR__ . '/uploads/enrollment_docs/';
        if (!is_dir($uploadDir)) {
            @mkdir($uploadDir, 0755, true);
        }

        $sanitizedLin = preg_replace('/[^a-zA-Z0-9_\-]/', '_', $linNum);
        $filename = $prefix . '_' . ($sanitizedLin ?: 'student') . '_' . time() . '_' . bin2hex(random_bytes(3)) . '.' . $ext;
        $targetPath = $uploadDir . $filename;
        $relativePath = 'uploads/enrollment_docs/' . $filename;

        if (!move_uploaded_file($fileInfo['tmp_name'], $targetPath)) {
            $errors[] = "Failed to save the uploaded {$prefix} document.";
            return null;
        }

        return $relativePath;
    };

    $academicDocPath       = !empty($_FILES['academic_doc'])       ? $handleDocUpload($_FILES['academic_doc'], 'academic', $lin_number) : null;
    $recommendationDocPath = !empty($_FILES['recommendation_doc']) ? $handleDocUpload($_FILES['recommendation_doc'], 'recommendation', $lin_number) : null;
    $medicalDocPath        = !empty($_FILES['medical_doc'])        ? $handleDocUpload($_FILES['medical_doc'], 'medical', $lin_number) : null;

    if (empty($errors)) {
        $paymentProofTempPath = $paymentProofInfo['tmp_name'] ?? '';
        $paymentProofImage = is_string($paymentProofTempPath) && is_uploaded_file($paymentProofTempPath)
            ? @getimagesize($paymentProofTempPath)
            : false;
        $paymentProofMime = is_array($paymentProofImage) ? ($paymentProofImage['mime'] ?? '') : '';
        $paymentProofTypes = [
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
        ];

        if (!isset($paymentProofTypes[$paymentProofMime])) {
            $errors[] = 'Payment proof must be a valid JPG, PNG, or WebP image.';
        } else {
            $paymentProofDir = __DIR__ . '/uploads/payment_proofs/';
            if (!is_dir($paymentProofDir) && !mkdir($paymentProofDir, 0700, true) && !is_dir($paymentProofDir)) {
                $errors[] = 'The payment proof could not be saved. Please contact the Admissions Office.';
            } else {
                $paymentProofFilename = 'payment_proof_' . bin2hex(random_bytes(16)) . '.' . $paymentProofTypes[$paymentProofMime];
                $paymentProofStoredFile = $paymentProofDir . $paymentProofFilename;
                if (!move_uploaded_file($paymentProofTempPath, $paymentProofStoredFile)) {
                    $paymentProofStoredFile = null;
                    $errors[] = 'The payment proof could not be saved. Please try again.';
                } else {
                    $paymentProofPath = 'uploads/payment_proofs/' . $paymentProofFilename;
                }
            }
        }
    }

    // ---------- 4. Database insert ----------
    if (empty($errors)) {
        // 4a. Duplicate LIN check
        $checkSql  = "SELECT id FROM students WHERE lin_number = ? LIMIT 1";
        $checkStmt = thamani_db_prepare($conn, $checkSql);

        if ($checkStmt === false) {
            error_log('[Enrollment Check Prepare] ' . thamani_db_error($conn));
            $errors[] = 'A system error occurred. Please try again later.';
        } else {
            thamani_db_stmt_bind_param($checkStmt, "s", $lin_number);
            thamani_db_stmt_execute($checkStmt);
            thamani_db_stmt_store_result($checkStmt);

            if (thamani_db_stmt_num_rows($checkStmt) > 0) {
                $errors[] = 'A student with this LIN / UNEB index number is already registered.';
            }
            thamani_db_stmt_close($checkStmt);
        }

        // 4b. Insert
        if (empty($errors)) {
            $insertSql = "INSERT INTO students (
                            full_name, date_of_birth, gender, nationality,
                            lin_number, previous_school, class_level, stream,
                            optional_subject, desired_combination,
                            guardian_name, guardian_relationship, guardian_phone,
                            guardian_email, guardian_address, guardian_occupation,
                            emergency_name, emergency_phone, medical_notes,
                            academic_doc_path, recommendation_doc_path, medical_doc_path, proof_of_payment_path,
                            status, registered_at
                          ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'Pending', NOW())";

            $stmt = thamani_db_prepare($conn, $insertSql);

            if ($stmt === false) {
                error_log('[Enrollment Insert Prepare] ' . thamani_db_error($conn));
                $errors[] = 'A system error occurred while saving your application. Please try again later.';
            } else {
                // Convert empty optional fields to NULL
                $guardianEmail      = $guardian_email      !== '' ? $guardian_email      : null;
                $guardianAddress    = $guardian_address    !== '' ? $guardian_address    : null;
                $guardianOccupation = $guardian_occupation !== '' ? $guardian_occupation : null;
                $emergencyName      = $emergency_name      !== '' ? $emergency_name      : null;
                $emergencyPhone     = $emergency_phone     !== '' ? $emergency_phone     : null;
                $medicalNotes       = $medical_notes       !== '' ? $medical_notes       : null;
                $optionalSubjectValue = $optional_subject !== '' ? $optional_subject : null;
                $desiredCombinationValue = $desired_combination !== '' ? $desired_combination : null;

                // Stream is intentionally blank until an administrator assigns placement.
                $types = "sssssssssssssssssssssss";

                thamani_db_stmt_bind_param(
                    $stmt,
                    $types,
                    $full_name,
                    $date_of_birth,
                    $gender,
                    $nationality,
                    $lin_number,
                    $previous_school,
                    $class_level,
                    $stream,
                    $optionalSubjectValue,
                    $desiredCombinationValue,
                    $guardian_name,
                    $guardian_relationship,
                    $guardian_phone,
                    $guardianEmail,
                    $guardianAddress,
                    $guardianOccupation,
                    $emergencyName,
                    $emergencyPhone,
                    $medicalNotes,
                    $academicDocPath,
                    $recommendationDocPath,
                    $medicalDocPath,
                    $paymentProofPath
                );

                if (thamani_db_stmt_execute($stmt)) {
                    $newStudentId = thamani_db_insert_id($conn);
                    if ($newStudentId <= 0) {
                        $idLookup = thamani_db_prepare($conn, "SELECT id FROM students WHERE lin_number = ? ORDER BY id DESC LIMIT 1");
                        if ($idLookup) {
                            thamani_db_stmt_bind_param($idLookup, "s", $lin_number);
                            thamani_db_stmt_execute($idLookup);
                            $idRes = thamani_db_stmt_get_result($idLookup);
                            if ($idRes && $idRow = thamani_db_fetch_assoc($idRes)) {
                                $newStudentId = (int)$idRow['id'];
                            }
                            thamani_db_stmt_close($idLookup);
                        }
                    }
                    if ($newStudentId > 0) {
                        $applicationReference = 'THA-' . date('Y') . '-' . str_pad((string)$newStudentId, 6, '0', STR_PAD_LEFT);
                        $refUpdate = thamani_db_prepare($conn, "UPDATE students SET application_reference = ? WHERE id = ?");
                        if ($refUpdate) {
                            thamani_db_stmt_bind_param($refUpdate, "si", $applicationReference, $newStudentId);
                            if (!thamani_db_stmt_execute($refUpdate)) {
                                error_log('[Enrollment Application Reference Update] ' . thamani_db_stmt_error($refUpdate));
                            }
                            thamani_db_stmt_close($refUpdate);
                        }

                        $generatedPayCode = generate_student_pay_code($conn, $newStudentId, $class_level, $stream, date('Y-m-d'));
                        $updPc = thamani_db_prepare($conn, "UPDATE students SET pay_code = ? WHERE id = ?");
                        if ($updPc) {
                            thamani_db_stmt_bind_param($updPc, "si", $generatedPayCode, $newStudentId);
                            thamani_db_stmt_execute($updPc);
                            thamani_db_stmt_close($updPc);
                        }
                        
                        $defClassFee = (str_contains($class_level, 'Senior 5') || str_contains($class_level, 'Senior 6')) ? 950000.0 : 850000.0;
                        if (function_exists('thamani_get_class_fee')) {
                            $defClassFee = thamani_get_class_fee($conn, $class_level);
                        }
                        
                        $insFee = thamani_db_prepare($conn, "INSERT INTO student_fees (student_id, class_level, term, total_fee, paid_amount, balance, status, pay_code) VALUES (?, ?, 'Term III 2026', ?, 0, ?, 'UNPAID', ?)");
                        if ($insFee) {
                            thamani_db_stmt_bind_param($insFee, "isdds", $newStudentId, $class_level, $defClassFee, $defClassFee, $generatedPayCode);
                            thamani_db_stmt_execute($insFee);
                            thamani_db_stmt_close($insFee);
                        }

                        $smsCreds = get_egosms_credentials($conn);
                        $smsMessage = "Thamani High School: Application {$applicationReference} received for {$full_name}. "
                            . "Keep this reference and use it with your parent/guardian phone number to track your application.";
                        $smsResult = egosms_send(
                            $guardian_phone,
                            $smsMessage,
                            $smsCreds['username'],
                            $smsCreds['password']
                        );
                        if (!$smsResult['success']) {
                            error_log('[Enrollment Confirmation SMS] ' . ($smsResult['error'] ?: 'SMS send failed.'));
                        }

                        if ($guardian_email !== '') {
                            $emailSubject = "Thamani High School application {$applicationReference}";
                            $emailPlain = "Dear {$guardian_name},\n\n"
                                . "Your application for {$full_name} was received successfully.\n"
                                . "Application reference: {$applicationReference}\n\n"
                                . "Use this reference together with the parent/guardian phone number to track the application.\n\n"
                                . "Thamani High School";
                            $emailHtml = '<p>Dear ' . htmlspecialchars($guardian_name, ENT_QUOTES, 'UTF-8') . ',</p>'
                                . '<p>Your application for ' . htmlspecialchars($full_name, ENT_QUOTES, 'UTF-8') . ' was received successfully.</p>'
                                . '<p><strong>Application reference:</strong> ' . htmlspecialchars($applicationReference, ENT_QUOTES, 'UTF-8') . '</p>'
                                . '<p>Use this reference together with the parent/guardian phone number to track the application.</p>'
                                . '<p>Thamani High School</p>';
                            if (!bitlink_pay_send_email(
                                $guardian_email,
                                $guardian_name,
                                $emailSubject,
                                $emailPlain,
                                $emailHtml,
                                'tech@steimacademyug.com',
                                'Thamani High School'
                            )) {
                                error_log('[Enrollment Confirmation Email] Brevo/native email send failed.');
                            }
                        }
                    }
                    $success = true;
                    $_POST   = []; // clear form so it renders empty after success
                } else {
                    error_log('[Enrollment Insert Execute] ' . thamani_db_stmt_error($stmt));
                    $errors[] = 'A system error occurred while saving your application. Please try again later.';
                }
                thamani_db_stmt_close($stmt);
            }
        }
    }
}

if (!$success && $paymentProofStoredFile !== null && is_file($paymentProofStoredFile) && !unlink($paymentProofStoredFile)) {
    error_log('[Enrollment Payment Proof Cleanup] Failed to remove an unlinked payment proof upload.');
}

// ---------- 5. Build flash messages ----------
$flashHtml = '';

if ($enrollmentsLocked && empty($errors)) {
    $flashHtml = <<<HTML
        <div class="mb-6 bg-amber-50 border border-amber-200 text-amber-900 px-5 py-4 rounded-xl flex items-start gap-3">
            <div>
                <p class="font-bold">Enrollments Currently Locked</p>
                <p class="text-sm">New student enrollments are temporarily locked by the School Administration.</p>
            </div>
        </div>
    HTML;
}

if (!empty($errors)) {
    $items = '';
    foreach ($errors as $err) {
        $safe   = htmlspecialchars($err, ENT_QUOTES, 'UTF-8');
        $items .= "<li>{$safe}</li>";
    }
    $flashHtml = <<<HTML
        <div class="mb-6 bg-red-50 border border-red-200 text-red-800 px-5 py-4 rounded-xl flex items-start gap-3">
            <svg xmlns="http://www.w3.org/2000/svg" class="w-5 h-5 flex-shrink-0 mt-0.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
            <div>
                <p class="font-bold mb-1">Please fix the following:</p>
                <ul class="list-disc list-inside text-sm space-y-0.5">{$items}</ul>
            </div>
        </div>
    HTML;
}

if ($success) {
    $safeApplicationReference = htmlspecialchars($applicationReference, ENT_QUOTES, 'UTF-8');
    $flashHtml = <<<HTML
        <div class="mb-6 bg-green-50 border border-green-200 text-green-800 px-5 py-4 rounded-xl flex items-start gap-3">
            <svg xmlns="http://www.w3.org/2000/svg" class="w-5 h-5 flex-shrink-0 mt-0.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg>
            <div>
                <p class="font-bold">Application submitted successfully!</p>
                <p class="text-sm">Your enrollment application has been received and is pending review. The Admissions Office will contact you shortly.</p>
                <p class="text-sm mt-2">Application reference: <strong class="font-mono">{$safeApplicationReference}</strong></p>
            </div>
        </div>
    HTML;
}

// ---------- 6. Render template with flash injected ----------
ob_start();
require './enrollment.html';
$html = ob_get_clean();

$html = str_replace('<!-- ENROLLMENT_FLASH_MESSAGES -->', $flashHtml, $html);

echo $html;