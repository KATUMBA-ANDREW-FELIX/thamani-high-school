<?php
require_once __DIR__ . '/auth_admin.php';
require_admin_permission('profiles');

$redirectUrl = 'admin_dashboard.php?tab=tab-admin-student-profiles#tab-admin-student-profiles';
$flashAndRedirect = static function (string $type, string $message) use ($redirectUrl): void {
    $_SESSION['admin_flash'] = ['type' => $type, 'message' => $message];
    header('Location: ' . $redirectUrl);
    exit;
};

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . $redirectUrl);
    exit;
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

$fieldNames = [
    'full_name', 'date_of_birth', 'gender', 'nationality', 'lin_number',
    'previous_school', 'class_level', 'stream', 'optional_subject', 'desired_combination',
    'guardian_name', 'guardian_relationship', 'guardian_phone', 'guardian_email',
    'guardian_address', 'guardian_occupation', 'emergency_name', 'emergency_phone',
    'medical_notes',
];
$values = [];
foreach ($fieldNames as $fieldName) {
    $value = $_POST[$fieldName] ?? '';
    if (!is_string($value)) {
        $flashAndRedirect('error', 'Please enter valid student profile details.');
    }
    $values[$fieldName] = trim($value);
}

$limits = [
    'full_name' => 150,
    'date_of_birth' => 10,
    'gender' => 20,
    'nationality' => 100,
    'lin_number' => 30,
    'previous_school' => 150,
    'class_level' => 50,
    'stream' => 50,
    'optional_subject' => 100,
    'desired_combination' => 255,
    'guardian_name' => 150,
    'guardian_relationship' => 100,
    'guardian_phone' => 50,
    'guardian_email' => 255,
    'guardian_address' => 1000,
    'guardian_occupation' => 100,
    'emergency_name' => 150,
    'emergency_phone' => 50,
    'medical_notes' => 5000,
];
foreach ($limits as $fieldName => $maxLength) {
    if (mb_strlen($values[$fieldName]) > $maxLength) {
        $flashAndRedirect('error', 'One or more profile fields exceed their maximum length.');
    }
}

if ($values['full_name'] === '' || !preg_match("/^[\p{L}\s'\-\.]{2,150}$/u", $values['full_name'])) {
    $flashAndRedirect('error', 'Enter a valid student name.');
}
if ($values['date_of_birth'] !== '') {
    $birthDate = DateTime::createFromFormat('!Y-m-d', $values['date_of_birth']);
    if (!$birthDate || $birthDate->format('Y-m-d') !== $values['date_of_birth']) {
        $flashAndRedirect('error', 'Enter a valid date of birth.');
    }
}
if (!in_array($values['gender'], ['', 'Male', 'Female'], true)) {
    $flashAndRedirect('error', 'Select a valid gender.');
}
if ($values['lin_number'] === '' || !preg_match('/^[A-Za-z0-9\/-]{4,30}$/', $values['lin_number'])) {
    $flashAndRedirect('error', 'Enter a valid index number (4–30 letters, numbers, / or -).');
}
if (!in_array($values['class_level'], ['Senior 1', 'Senior 2', 'Senior 3', 'Senior 4', 'Senior 5', 'Senior 6'], true)) {
    $flashAndRedirect('error', 'Select a valid class level.');
}
if ($values['guardian_name'] === '' || !preg_match("/^[\p{L}\s'\-\.]{2,150}$/u", $values['guardian_name'])) {
    $flashAndRedirect('error', 'Enter a valid parent or guardian name.');
}
if (!in_array($values['guardian_relationship'], ['Father', 'Mother', 'Uncle', 'Aunt', 'Sibling', 'Guardian', 'Other'], true)) {
    $flashAndRedirect('error', 'Select a valid guardian relationship.');
}
if ($values['guardian_phone'] === '' || !preg_match('/^[0-9+().\s-]+$/', $values['guardian_phone'])) {
    $flashAndRedirect('error', 'Enter a valid guardian phone number.');
}
if ($values['guardian_email'] !== '' && !filter_var($values['guardian_email'], FILTER_VALIDATE_EMAIL)) {
    $flashAndRedirect('error', 'Enter a valid guardian email address.');
}

$studentLookup = thamani_db_prepare($conn, "SELECT id FROM students WHERE id = ? AND status = 'Enrolled' LIMIT 1");
if (!$studentLookup) {
    error_log('[Student Profile Edit Lookup Prepare] ' . thamani_db_error($conn));
    $flashAndRedirect('error', 'Could not load the enrolled student record.');
}
thamani_db_stmt_bind_param($studentLookup, 'i', $studentId);
$studentLookupExecuted = thamani_db_stmt_execute($studentLookup);
$studentLookupResult = $studentLookupExecuted ? thamani_db_stmt_get_result($studentLookup) : false;
$student = $studentLookupResult ? thamani_db_fetch_assoc($studentLookupResult) : null;
if (!$studentLookupExecuted) {
    error_log('[Student Profile Edit Lookup] ' . thamani_db_stmt_error($studentLookup));
}
thamani_db_stmt_close($studentLookup);
if (!$student) {
    $flashAndRedirect('error', 'That student is no longer enrolled or could not be found.');
}

$indexLookup = thamani_db_prepare($conn, 'SELECT id FROM students WHERE lin_number = ? AND id <> ? LIMIT 1');
if (!$indexLookup) {
    error_log('[Student Profile Edit Index Lookup Prepare] ' . thamani_db_error($conn));
    $flashAndRedirect('error', 'Could not verify the student index number.');
}
thamani_db_stmt_bind_param($indexLookup, 'si', $values['lin_number'], $studentId);
$indexLookupExecuted = thamani_db_stmt_execute($indexLookup);
$indexLookupResult = $indexLookupExecuted ? thamani_db_stmt_get_result($indexLookup) : false;
$duplicateIndex = $indexLookupResult ? thamani_db_fetch_assoc($indexLookupResult) : null;
if (!$indexLookupExecuted) {
    error_log('[Student Profile Edit Index Lookup] ' . thamani_db_stmt_error($indexLookup));
}
thamani_db_stmt_close($indexLookup);
if (!$indexLookupExecuted) {
    $flashAndRedirect('error', 'Could not verify the student index number.');
}
if ($duplicateIndex) {
    $flashAndRedirect('error', 'That index number is already assigned to another student.');
}

$update = thamani_db_prepare(
    $conn,
    'UPDATE students
        SET full_name = ?, date_of_birth = ?, gender = ?, nationality = ?, lin_number = ?,
            previous_school = ?, class_level = ?, stream = ?, optional_subject = ?, desired_combination = ?,
            guardian_name = ?, guardian_relationship = ?, guardian_phone = ?, guardian_email = ?,
            guardian_address = ?, guardian_occupation = ?, emergency_name = ?, emergency_phone = ?, medical_notes = ?
      WHERE id = ? AND status = \'Enrolled\''
);
if (!$update) {
    error_log('[Student Profile Edit Prepare] ' . thamani_db_error($conn));
    $flashAndRedirect('error', 'Could not save the student profile right now.');
}

thamani_db_stmt_bind_param(
    $update,
    str_repeat('s', 19) . 'i',
    $values['full_name'],
    $values['date_of_birth'],
    $values['gender'],
    $values['nationality'],
    $values['lin_number'],
    $values['previous_school'],
    $values['class_level'],
    $values['stream'],
    $values['optional_subject'],
    $values['desired_combination'],
    $values['guardian_name'],
    $values['guardian_relationship'],
    $values['guardian_phone'],
    $values['guardian_email'],
    $values['guardian_address'],
    $values['guardian_occupation'],
    $values['emergency_name'],
    $values['emergency_phone'],
    $values['medical_notes'],
    $studentId
);
$saved = thamani_db_stmt_execute($update);
if (!$saved) {
    error_log('[Student Profile Edit Execute] ' . thamani_db_stmt_error($update));
}
thamani_db_stmt_close($update);

if (!$saved) {
    $flashAndRedirect('error', 'Could not save the student profile right now.');
}

$flashAndRedirect('success', 'Student profile updated successfully.');
