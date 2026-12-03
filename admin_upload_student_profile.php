<?php
require_once 'auth_admin.php';
require_admin_login();
require_once 'conn.php';

$redirectTo = 'admin_dashboard.php?tab=tab-admin-student-profiles#tab-admin-student-profiles';
$flashAndRedirect = function (string $type, string $message) use ($redirectTo): void {
    $_SESSION['admin_flash'] = ['type' => $type, 'message' => $message];
    header('Location: ' . $redirectTo);
    exit;
};

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . $redirectTo);
    exit;
}

$postMax = trim((string)ini_get('post_max_size'));
$postMaxBytes = (int)$postMax;
$postMaxUnit = strtolower(substr($postMax, -1));
if ($postMaxUnit === 'k') {
    $postMaxBytes *= 1024;
} elseif ($postMaxUnit === 'm') {
    $postMaxBytes *= 1024 * 1024;
} elseif ($postMaxUnit === 'g') {
    $postMaxBytes *= 1024 * 1024 * 1024;
}
$contentLength = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);
if ($postMaxBytes > 0 && $contentLength > $postMaxBytes) {
    $flashAndRedirect('error', 'The upload exceeds the server request limit (' . $postMax . '). Please choose a smaller image or contact ICT.');
}

$expectedToken = (string)($_SESSION['student_profiles_csrf_token'] ?? '');
$postedToken = $_POST['csrf_token'] ?? '';
if ($expectedToken === '' || !is_string($postedToken) || !hash_equals($expectedToken, $postedToken)) {
    $flashAndRedirect('error', 'Your session expired. Please try again.');
}

$studentId = filter_var($_POST['student_id'] ?? null, FILTER_VALIDATE_INT);
if (!$studentId || $studentId < 1) {
    $flashAndRedirect('error', 'Please select a valid enrolled student.');
}

$studentStmt = thamani_db_prepare($conn, "SELECT profile_image_path FROM students WHERE id = ? AND status = 'Enrolled' LIMIT 1");
if (!$studentStmt) {
    error_log('[Student Profile Upload Prepare] ' . thamani_db_error($conn));
    $flashAndRedirect('error', 'Could not load the enrolled student record.');
}
thamani_db_stmt_bind_param($studentStmt, 'i', $studentId);
$studentExecuted = thamani_db_stmt_execute($studentStmt);
$studentResult = $studentExecuted ? thamani_db_stmt_get_result($studentStmt) : false;
$student = $studentResult ? thamani_db_fetch_assoc($studentResult) : null;
if (!$studentExecuted) {
    error_log('[Student Profile Upload Fetch] ' . thamani_db_stmt_error($studentStmt));
}
thamani_db_stmt_close($studentStmt);
if (!$student) {
    $flashAndRedirect('error', 'That student is no longer enrolled or could not be found.');
}

$file = $_FILES['profile_picture'] ?? null;
$uploadError = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
if (!$file || $uploadError !== UPLOAD_ERR_OK) {
    $uploadErrorMessage = [
        UPLOAD_ERR_INI_SIZE => 'The picture exceeds the server upload limit (' . ini_get('upload_max_filesize') . ').',
        UPLOAD_ERR_FORM_SIZE => 'The picture is too large for this form.',
        UPLOAD_ERR_PARTIAL => 'The picture upload was interrupted. Please try again.',
        UPLOAD_ERR_NO_FILE => 'Choose a picture, then click Save Picture.',
        UPLOAD_ERR_NO_TMP_DIR => 'The server upload temporary folder is missing. Please contact ICT.',
        UPLOAD_ERR_CANT_WRITE => 'The server could not write the uploaded file. Please contact ICT.',
        UPLOAD_ERR_EXTENSION => 'A server extension stopped the upload. Please contact ICT.',
    ][$uploadError] ?? 'The picture upload failed (error ' . $uploadError . '). Please try again.';
    $flashAndRedirect('error', $uploadErrorMessage);
}
if ((int)$file['size'] > 256 * 1024) {
    $flashAndRedirect('error', 'The resized profile picture must be 256 KB or smaller. Please select it again.');
}

$imageInfo = @getimagesize($file['tmp_name']);
$fileInfo = function_exists('finfo_open') ? finfo_open(FILEINFO_MIME_TYPE) : false;
$mime = $fileInfo ? finfo_file($fileInfo, $file['tmp_name']) : '';
if ($fileInfo) {
    finfo_close($fileInfo);
}
if (
    !$imageInfo
    || $mime !== 'image/jpeg'
    || $imageInfo['mime'] !== 'image/jpeg'
    || $imageInfo[0] > 360
    || $imageInfo[1] > 450
) {
    $flashAndRedirect('error', 'The picture could not be resized. Please select it again from the admin dashboard.');
}

$uploadDir = __DIR__ . '/uploads/student_profiles/';
if (!is_dir($uploadDir) && !mkdir($uploadDir, 0755, true) && !is_dir($uploadDir)) {
    error_log('[Student Profile Upload] Could not create profile image directory.');
    $flashAndRedirect('error', 'Picture storage is unavailable. Please contact ICT.');
}
if (!is_writable($uploadDir)) {
    $flashAndRedirect('error', 'Picture storage is not writable. Please contact ICT.');
}

$filename = 'student_' . (int)$studentId . '_' . bin2hex(random_bytes(12)) . '.jpg';
$absolutePath = $uploadDir . $filename;
$relativePath = 'uploads/student_profiles/' . $filename;
if (!move_uploaded_file($file['tmp_name'], $absolutePath)) {
    error_log('[Student Profile Upload] Failed to move uploaded file.');
    $flashAndRedirect('error', 'The picture could not be saved. Please try again.');
}

$update = thamani_db_prepare($conn, "UPDATE students SET profile_image_path = ? WHERE id = ? AND status = 'Enrolled'");
if (!$update) {
    @unlink($absolutePath);
    error_log('[Student Profile Upload Update Prepare] ' . thamani_db_error($conn));
    $flashAndRedirect('error', 'Could not save the student picture.');
}
thamani_db_stmt_bind_param($update, 'si', $relativePath, $studentId);
$saved = thamani_db_stmt_execute($update);
if (!$saved) {
    error_log('[Student Profile Upload Update] ' . thamani_db_stmt_error($update));
}
thamani_db_stmt_close($update);
if (!$saved) {
    @unlink($absolutePath);
    $flashAndRedirect('error', 'Could not save the student picture.');
}

$oldPath = (string)($student['profile_image_path'] ?? '');
$oldPrefix = 'uploads/student_profiles/';
if (str_starts_with($oldPath, $oldPrefix)) {
    $oldFilename = basename($oldPath);
    if ($oldFilename !== $filename) {
        $oldAbsolutePath = $uploadDir . $oldFilename;
        if (is_file($oldAbsolutePath)) {
            @unlink($oldAbsolutePath);
        }
    }
}

$flashAndRedirect('success', 'Student profile picture uploaded successfully.');
