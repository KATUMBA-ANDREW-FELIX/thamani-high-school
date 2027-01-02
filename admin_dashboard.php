<?php
require_once 'auth_admin.php';
require_admin_login();

$admin = current_admin();
$hour  = (int)date('G');
$greeting = $hour < 12 ? 'Good morning' : ($hour < 17 ? 'Good afternoon' : 'Good evening');

if (!function_exists('format_thamani_date')) {
    function format_thamani_date($value, string $format = 'd M Y'): string {
        if ($value === null || $value === '') {
            return 'N/A';
        }

        $timestamp = strtotime((string)$value);
        return $timestamp !== false ? date($format, $timestamp) : 'N/A';
    }
}

function calendar_event_badge_class(string $category): string {
    $classes = [
        'Election' => 'calendar-event-tag-election',
        'Assembly' => 'calendar-event-tag-assembly',
        'Campaign' => 'calendar-event-tag-campaign',
        'Meeting' => 'calendar-event-tag-meeting',
        'Other' => 'calendar-event-tag-other',
    ];
    return $classes[$category] ?? $classes['Other'];
}

require_once 'conn.php';
require_once 'public_fee_structure.php';
require_once 'bank_api_helper.php';
require_once 'sms_helper.php';
$adminPublicFees = thamani_public_fee_structure_load($conn);

// ---------- Stat counters ----------
function safeCount($conn, string $sql): int {
    $res = thamani_db_query($conn, $sql);
    if (!$res) return 0;
    $row = thamani_db_fetch_assoc($res);
    return $row ? (int)reset($row) : 0;
}

$totalStudents   = safeCount($conn, "SELECT COUNT(*) FROM students");
$totalAlumni     = safeCount($conn, "SELECT COUNT(*) FROM alumni");
$totalBooks      = safeCount($conn, "SELECT COUNT(*) FROM library_resources WHERE is_active = 1");
$totalPhotos     = safeCount($conn, "SELECT COUNT(*) FROM gallery_photos WHERE is_active = 1");
$totalCalendar   = safeCount($conn, "SELECT COUNT(*) FROM calendar_documents WHERE is_active = 1");
$pendingStudents = safeCount($conn, "SELECT COUNT(*) FROM students WHERE status = 'Pending'");
$enrolledStudents= safeCount($conn, "SELECT COUNT(*) FROM students WHERE status = 'Enrolled'");
$rejectedStudents= safeCount($conn, "SELECT COUNT(*) FROM students WHERE status = 'Rejected'");
$totalTeachers   = safeCount($conn, "SELECT COUNT(*) FROM teachers");

$profileStudents = [];
$profileStudentsRes = thamani_db_query(
    $conn,
    "SELECT id, full_name, date_of_birth, gender, nationality, lin_number, previous_school, class_level, stream, optional_subject, desired_combination,
            guardian_name, guardian_relationship, guardian_phone, guardian_email, guardian_address, guardian_occupation,
            emergency_name, emergency_phone, medical_notes, registered_at, profile_image_path
     FROM students
     WHERE status = 'Enrolled'
     ORDER BY class_level ASC, full_name ASC"
);
if ($profileStudentsRes) {
    while ($r = thamani_db_fetch_assoc($profileStudentsRes)) $profileStudents[] = $r;
} else {
    error_log('[Admin Student Profiles Fetch] ' . thamani_db_error($conn));
}

$allStudents = [];
$rs = thamani_db_query($conn, "SELECT id, full_name, date_of_birth, gender, nationality, lin_number, previous_school, class_level, stream, optional_subject, desired_combination, guardian_name, guardian_relationship, guardian_phone, guardian_email, guardian_address, guardian_occupation, emergency_name, emergency_phone, medical_notes, academic_doc_path, recommendation_doc_path, medical_doc_path, proof_of_payment_path, status, registered_at, last_login FROM students ORDER BY registered_at DESC");
if ($rs) while ($r = thamani_db_fetch_assoc($rs)) $allStudents[] = $r;
$recentStudents = array_slice($allStudents, 0, 5);
$enrollmentsLocked = (thamani_get_setting($conn, 'enrollments_locked', '0') === '1');
if (empty($_SESSION['enrollment_control_csrf_token'])) {
    $_SESSION['enrollment_control_csrf_token'] = bin2hex(random_bytes(32));
}
$enrollmentControlCsrfToken = $_SESSION['enrollment_control_csrf_token'];

$feesClasses = [
    'Senior 1' => 'Senior One',
    'Senior 2' => 'Senior Two',
    'Senior 3' => 'Senior Three',
    'Senior 4' => 'Senior Four',
    'Senior 5' => 'Senior Five',
    'Senior 6' => 'Senior Six',
];
$requestedFeesClass = $_GET['fees_class'] ?? 'Senior 1';
$feesSelectedClass = is_string($requestedFeesClass) && isset($feesClasses[$requestedFeesClass])
    ? $requestedFeesClass
    : 'Senior 1';
$feesStudents = [];
$feesStudentsQuery = thamani_db_query(
    $conn,
    "SELECT id, full_name, class_level, stream, lin_number, status FROM students WHERE class_level = '{$feesSelectedClass}' AND status = 'Enrolled' ORDER BY full_name ASC"
);
if ($feesStudentsQuery) {
    while ($r = thamani_db_fetch_assoc($feesStudentsQuery)) $feesStudents[] = $r;
} else {
    error_log('Fees section student query failed: ' . thamani_db_error($conn));
}

// ---------- Bank Integrations & Fee Engine Data Queries ----------
$classFeesLocked = thamani_get_setting($conn, 'class_fees_locked', '0') === '1';
$allBankIntegrations = [];
$rBk = thamani_db_query($conn, "SELECT id, bank_code, bank_name, account_number, api_endpoint, api_key, secret_key, webhook_url, webhook_secret, environment, is_active, last_sync_at FROM bank_integrations ORDER BY id ASC");
if ($rBk) while ($r = thamani_db_fetch_assoc($rBk)) $allBankIntegrations[] = $r;

$allClassFeeRates = [];
$rCFR = thamani_db_query($conn, "SELECT class_level, fee_amount FROM class_fee_rates");
if ($rCFR) {
    while ($r = thamani_db_fetch_assoc($rCFR)) {
        $allClassFeeRates[$r['class_level']] = (float)$r['fee_amount'];
    }
}

$classStudentCounts = [];
$rSC = thamani_db_query($conn, "SELECT class_level, COUNT(*) as cnt FROM students WHERE status = 'Enrolled' GROUP BY class_level");
if ($rSC) {
    while ($r = thamani_db_fetch_assoc($rSC)) {
        $classStudentCounts[$r['class_level']] = (int)$r['cnt'];
    }
}

$allBankTransactions = [];
$rTx = thamani_db_query($conn, "SELECT id, transaction_ref, student_id, lin_number, student_name, bank_code, payment_channel, amount, payment_date, receipt_number, status FROM bank_transactions ORDER BY payment_date DESC LIMIT 100");
if ($rTx) while ($r = thamani_db_fetch_assoc($rTx)) $allBankTransactions[] = $r;

// Student Fee Ledger (Joined with Students Table)
$allStudentFeeAccounts = [];
$rFeeAcc = thamani_db_query($conn, "
    SELECT s.id as student_id, s.full_name, s.lin_number, s.pay_code, s.class_level, s.stream, s.status as student_status,
           sf.id as fee_id, sf.term, sf.total_fee, sf.paid_amount, sf.balance, sf.status as fee_status, sf.updated_at
    FROM students s
    LEFT JOIN student_fees sf ON s.id = sf.student_id
    WHERE s.status = 'Enrolled'
    ORDER BY s.class_level ASC, s.full_name ASC
");
if ($rFeeAcc) while ($r = thamani_db_fetch_assoc($rFeeAcc)) $allStudentFeeAccounts[] = $r;

// Fee Summary KPIs
$totalExpectedFees = 0.0;
$totalCollectedFees = 0.0;
$totalOutstandingFees = 0.0;
$fullyPaidCount = 0;
$partialPaidCount = 0;
$unpaidCount = 0;

foreach ($allStudentFeeAccounts as $fa) {
    $cLevel = $fa['class_level'];
    $dFee = (str_contains($cLevel, 'A-Level') || str_contains($cLevel, 'Senior 5') || str_contains($cLevel, 'Senior 6')) ? 950000.0 : 850000.0;
    
    $tf = ($fa['total_fee'] !== null && (float)$fa['total_fee'] > 0) ? (float)$fa['total_fee'] : $dFee;
    $pa = (float)($fa['paid_amount'] ?? 0);
    $bal = max(0.0, $tf - $pa);
    $st = $bal <= 0 && $tf > 0 ? 'PAID' : ($pa > 0 ? 'PARTIAL' : 'UNPAID');

    $totalExpectedFees += $tf;
    $totalCollectedFees += $pa;
    $totalOutstandingFees += $bal;

    if ($st === 'PAID') $fullyPaidCount++;
    elseif ($st === 'PARTIAL') $partialPaidCount++;
    else $unpaidCount++;
}

$allAlumni = [];
$ra = thamani_db_query($conn, "SELECT id, name, year, profession, phone, email FROM alumni ORDER BY id DESC");
if ($ra) while ($r = thamani_db_fetch_assoc($ra)) $allAlumni[] = $r;
$recentAlumni = array_slice($allAlumni, 0, 5);

$allTeachers = [];
$rt = thamani_db_query($conn, "SELECT id, staff_id, full_name, email, phone, department, is_class_teacher, class_teacher_of, class_teacher_stream, classes_taught, can_view_enrollments, can_manage_duty_roster, can_send_sms, is_active, created_at, last_login FROM teachers ORDER BY created_at DESC");
if ($rt) while ($r = thamani_db_fetch_assoc($rt)) $allTeachers[] = $r;

$allCalendar = [];
$rc = thamani_db_query($conn, "SELECT id, title, doc_type, description, file_path, file_name, file_size, show_on_home, pin_to_top, uploaded_at FROM calendar_documents WHERE is_active = 1 ORDER BY uploaded_at DESC");
if ($rc) while ($r = thamani_db_fetch_assoc($rc)) $allCalendar[] = $r;

$homeArticles = [];
$homeArticlesResult = thamani_db_query($conn, "SELECT id, title, content, image_path, is_published, created_at FROM home_articles ORDER BY created_at DESC, id DESC");
if ($homeArticlesResult) {
    while ($r = thamani_db_fetch_assoc($homeArticlesResult)) $homeArticles[] = $r;
} else {
    error_log('[Admin Home Articles Fetch] ' . thamani_db_error($conn));
}

$allCalendarEvents = [];
$calendarEventsLoadError = '';
$calendarEventsRes = thamani_db_query(
    $conn,
    "SELECT id, title, description, event_date, event_time, location, category, visibility
     FROM calendar_events
     ORDER BY event_date ASC, CASE WHEN event_time IS NULL THEN 1 ELSE 0 END ASC, event_time ASC, id ASC"
);
if ($calendarEventsRes) {
    while ($r = thamani_db_fetch_assoc($calendarEventsRes)) $allCalendarEvents[] = $r;
} else {
    error_log('[Admin Calendar Events Fetch] ' . thamani_db_error($conn));
    $calendarEventsLoadError = 'Could not load calendar events. Please refresh the page.';
}

$allGallery = [];
$rg = thamani_db_query($conn, "SELECT id, title, caption, category, file_path, uploaded_at FROM gallery_photos WHERE is_active = 1 ORDER BY uploaded_at DESC");
if ($rg) while ($r = thamani_db_fetch_assoc($rg)) $allGallery[] = $r;

$allClassTimetables = [];
$rct = thamani_db_query($conn, "SELECT id, title, class_level, stream, schedule_json, file_name, file_path, file_size, created_at FROM class_timetables ORDER BY created_at DESC");
if ($rct) while ($r = thamani_db_fetch_assoc($rct)) $allClassTimetables[] = $r;

$allDutyRosters = [];
$rdr = thamani_db_query($conn, "SELECT id, week_title, senior_duty_teacher, assistant_duty_teacher, primary_focus_area, notes, created_by, created_by_role, created_at FROM teacher_duty_rosters ORDER BY id ASC");
if ($rdr) while ($r = thamani_db_fetch_assoc($rdr)) $allDutyRosters[] = $r;

$allReportingWindows = [];
$rwRes = thamani_db_query($conn, "SELECT id, title, academic_year, term, assessment_type, is_open, is_published, show_positions, show_points, created_at FROM reporting_windows ORDER BY id DESC");
if ($rwRes) while ($r = thamani_db_fetch_assoc($rwRes)) $allReportingWindows[] = $r;

$reportSmsRecipientCounts = [];
foreach ($allReportingWindows as $reportWindow) {
    $reportSmsRecipientCounts[(int)$reportWindow['id']] = 0;
    $recipientStmt = thamani_db_prepare($conn,
        "SELECT DISTINCT s.guardian_phone
           FROM student_marks sm
           JOIN students s ON s.id = sm.student_id
          WHERE sm.window_id = ?
            AND s.guardian_phone IS NOT NULL
            AND TRIM(s.guardian_phone) <> ''");
    if ($recipientStmt) {
        thamani_db_stmt_bind_param($recipientStmt, 'i', $reportWindow['id']);
        thamani_db_stmt_execute($recipientStmt);
        $recipientRes = thamani_db_stmt_get_result($recipientStmt);
        $recipientPhones = [];
        if ($recipientRes) {
            while ($recipient = thamani_db_fetch_assoc($recipientRes)) {
                $phone = normalize_ug_phone((string)$recipient['guardian_phone']);
                if (is_valid_ug_phone($phone)) $recipientPhones[$phone] = true;
            }
        }
        thamani_db_stmt_close($recipientStmt);
        $reportSmsRecipientCounts[(int)$reportWindow['id']] = count($recipientPhones);
    }
}

$allSubjectAssignments = [];
$saRes = thamani_db_query($conn, "SELECT tsa.id, tsa.teacher_id, tsa.subject, tsa.class_level, tsa.stream, t.full_name as teacher_name, t.staff_id FROM teacher_subject_assignments tsa LEFT JOIN teachers t ON tsa.teacher_id = t.id ORDER BY tsa.class_level ASC, tsa.stream ASC, tsa.subject ASC");
if ($saRes) while ($r = thamani_db_fetch_assoc($saRes)) $allSubjectAssignments[] = $r;

$teacherSubjects = [];
foreach ($allSubjectAssignments as $assignment) {
    $teacherId = (int)$assignment['teacher_id'];
    $subject = trim((string)$assignment['subject']);
    if ($teacherId > 0 && $subject !== '') {
        $teacherSubjects[$teacherId][$subject] = $subject;
    }
}
foreach ($allTeachers as &$teacherRow) {
    $teacherRow['subjects_taught'] = array_values($teacherSubjects[(int)$teacherRow['id']] ?? []);
}
unset($teacherRow);

$ugSubjects = [
    'Mathematics', 'Physics', 'Chemistry', 'Biology',
    'English Language', 'Literature in English', 'Geography', 'History',
    'Entrepreneurship', 'Agriculture', 'Computer Studies / ICT',
    'CRE', 'IRE', 'Christian Religious Education (CRE)', 'Islamic Religious Education (IRE)',
    'Fine Art', 'Physical Education', 'Luganda', 'Commerce / Entrepreneurship',
    'Sub-Mathematics', 'General Paper (GP)'
];

$allGradingScales = [];
$gsRes = thamani_db_query($conn, "SELECT id, scale_name, min_score, max_score, grade, points, remark, education_level FROM grading_scales ORDER BY education_level ASC, min_score DESC");
if ($gsRes) while ($r = thamani_db_fetch_assoc($gsRes)) $allGradingScales[] = $r;

$allSystemStreamsDetails = get_all_system_streams_details($conn);
$systemStreamsList = get_system_streams($conn);

// ---------- Active Tab Handling ----------
// Generate CSRF token for SMS actions (stored in session, embedded in JS)
$smsCsrfToken = bin2hex(random_bytes(32));
$_SESSION['sms_csrf_token'] = $smsCsrfToken;
if (empty($_SESSION['calendar_events_csrf_token'])) {
    $_SESSION['calendar_events_csrf_token'] = bin2hex(random_bytes(32));
}
$calendarEventsCsrfToken = $_SESSION['calendar_events_csrf_token'];
if (empty($_SESSION['home_articles_csrf_token'])) {
    $_SESSION['home_articles_csrf_token'] = bin2hex(random_bytes(32));
}
$homeArticlesCsrfToken = $_SESSION['home_articles_csrf_token'];
if (empty($_SESSION['public_fees_csrf_token'])) {
    $_SESSION['public_fees_csrf_token'] = bin2hex(random_bytes(32));
}
$publicFeesCsrfToken = $_SESSION['public_fees_csrf_token'];
if (empty($_SESSION['site_announcement_csrf_token'])) {
    $_SESSION['site_announcement_csrf_token'] = bin2hex(random_bytes(32));
}
$siteAnnouncementCsrfToken = $_SESSION['site_announcement_csrf_token'];
$siteAnnouncement = thamani_get_setting(
    $conn,
    'site_announcement_bar',
    '📍 Thamani High School, Kakiri | 📞 Enquiries: 0782 690 261 | ✉️ support@thamanihighschool.org | Term III Active'
);
if (empty($_SESSION['student_profiles_csrf_token'])) {
    $_SESSION['student_profiles_csrf_token'] = bin2hex(random_bytes(32));
}
$studentProfilesCsrfToken = $_SESSION['student_profiles_csrf_token'];
if (empty($_SESSION['admin_audit_csrf_token'])) {
    $_SESSION['admin_audit_csrf_token'] = bin2hex(random_bytes(32));
}
$adminAuditCsrfToken = $_SESSION['admin_audit_csrf_token'];
$adminAuditRows = [];
$adminAuditResult = thamani_db_query(
    $conn,
    'SELECT id, admin_id, admin_name, action_description, created_at,
            acknowledged_by_admin_id, acknowledged_by_name, acknowledged_at
     FROM admin_audit_trail
     ORDER BY CASE WHEN acknowledged_at IS NULL THEN 0 ELSE 1 END, created_at DESC
     LIMIT 100'
);
if ($adminAuditResult) {
    while ($auditRow = thamani_db_fetch_assoc($adminAuditResult)) {
        $adminAuditRows[] = $auditRow;
    }
} else {
    error_log('[Admin Audit Trail Fetch] ' . thamani_db_error($conn));
}

$allowedAdminTabs = [
    'tab-admin-overview',
    'tab-admin-audit',
    'tab-admin-teachers',
    'tab-admin-enrollment',
    'tab-admin-student-profiles',
    'tab-admin-fees',
    'tab-admin-alumni',
    'tab-admin-calendar',
    'tab-admin-gallery',
    'tab-admin-timetables',
    'tab-admin-roster',
    'tab-admin-reporting',
    'tab-admin-sms',
    'tab-admin-site-settings'
];
$activeAdminTab = $_GET['tab'] ?? $_GET['tab_id'] ?? '';
if (!in_array($activeAdminTab, $allowedAdminTabs, true)) {
    $activeAdminTab = 'tab-admin-overview';
}
if ($activeAdminTab === 'tab-admin-site-settings' && !admin_has_permission('site_settings')) {
    $activeAdminTab = 'tab-admin-overview';
}

// ---------- Flash messages ----------
$flashHtml = '';
if (!empty($_SESSION['admin_flash'])) {
    $flash = $_SESSION['admin_flash'];
    unset($_SESSION['admin_flash']);
    $colorMap = [
        'success' => ['bg-green-50', 'border-green-200', 'text-green-800'],
        'error'   => ['bg-red-50',   'border-red-200',   'text-red-800'],
        'info'    => ['bg-blue-50',  'border-blue-200',  'text-blue-800'],
    ];
    [$bg, $border, $text] = $colorMap[$flash['type']] ?? $colorMap['info'];
    $safeMsg = htmlspecialchars($flash['message'], ENT_QUOTES, 'UTF-8');
    $flashHtml = <<<HTML
        <div class="mb-6 {$bg} border {$border} {$text} px-5 py-4 rounded-xl text-sm font-semibold flex items-start gap-3 shadow-sm">
            <svg xmlns="http://www.w3.org/2000/svg" class="w-5 h-5 flex-shrink-0 mt-0.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="12" y1="16" x2="12" y2="12"/><line x1="12" y1="8" x2="12.01" y2="8"/></svg>
            <span>{$safeMsg}</span>
        </div>
    HTML;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Admin Dashboard - THAMANI HIGH SCHOOL - Kakiri</title>
    <link rel="icon" type="image/ico" href="favicon.ico" />
    <link rel="stylesheet" href="css/tailwind.min.css">
    <script src="https://unpkg.com/lucide@latest"></script>
    <script src="https://cdn.jsdelivr.net/npm/xlsx@0.18.5/dist/xlsx.full.min.js"></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/mammoth/1.6.0/mammoth.browser.min.js"></script>
    <style>
        .tab-btn.active {
            background-color: #1F2937 !important;
            color: #D4AF37 !important;
            border-color: #D4AF37 !important;
            box-shadow: 0 4px 12px rgba(31, 41, 55, 0.15);
        }
        .tab-btn.active i { color: #D4AF37 !important; }
        .calendar-events-table { min-width: 900px; }
        .calendar-event-tag-election { background: #ede9fe; color: #5b21b6; }
        .calendar-event-tag-assembly { background: #dbeafe; color: #1e40af; }
        .calendar-event-tag-campaign { background: #ffedd5; color: #9a3412; }
        .calendar-event-tag-meeting { background: #dcfce7; color: #166534; }
        .calendar-event-tag-other { background: #f3f4f6; color: #374151; }
        #tab-admin-reporting .reporting-banner { border-left: 4px solid #D4AF37; }
        #tab-admin-reporting .reporting-table { min-width: 100%; }
        #tab-admin-reporting .reporting-table--windows { min-width: 1180px; }
        #tab-admin-reporting .reporting-table--assignments { min-width: 820px; }
        #tab-admin-reporting .reporting-table--grading { min-width: 920px; }
        #tab-admin-reporting .reporting-table--streams { min-width: 860px; }
        #tab-admin-reporting .reporting-table-actions {
            display: flex;
            flex-wrap: wrap;
            justify-content: flex-end;
            gap: .5rem;
            min-width: 28rem;
        }
        #tab-admin-reporting .reporting-table-actions form { display: inline-flex; }
        #page-loader {
            position: fixed; inset: 0; background: #1F2937;
            display: flex; align-items: center; justify-content: center;
            z-index: 9999; transition: opacity .3s ease, visibility .3s ease;
        }
        #page-loader.hidden { opacity: 0; visibility: hidden; pointer-events: none; display: none !important; }
    </style>
</head>
<body class="bg-gray-50/70 text-gray-900 font-sans flex flex-col min-h-screen">

    <div id="page-loader">
        <div class="text-center">
            <img src="thamani-logo.png" alt="Thamani High School"
                 class="h-20 w-auto mx-auto mb-4 animate-pulse" onerror="this.style.display='none'">
            <div class="w-12 h-12 border-4 border-brand-gold border-t-transparent rounded-full animate-spin mx-auto"></div>
        </div>
    </div>
    <script>
        setTimeout(function() {
            var l = document.getElementById('page-loader');
            if (l) { l.classList.add('hidden'); l.style.display = 'none'; }
        }, 50);
    </script>

    <!-- Top Announcement Bar -->
    <div class="bg-gray-950 text-white text-xs py-2 px-3 sm:px-6 border-b border-brand-gold/30">
        <div class="max-w-7xl mx-auto w-full flex justify-between items-center gap-2">
            <span class="truncate max-w-[210px] sm:max-w-none text-[11px] sm:text-xs">📍 Kakiri Main Campus, Wakiso</span>
            <span class="hidden md:inline text-gray-300">📞 Enquiries: +256 414 123 456 | ✉️ info@thamani.ac.ug</span>
            <span class="bg-brand-gold text-gray-950 px-2.5 py-0.5 rounded-full font-extrabold uppercase tracking-wider text-[10px] shadow-sm shrink-0 whitespace-nowrap">Admin Session</span>
        </div>
    </div>

    <!-- Main Clean Header Navigation Bar -->
    <nav class="sticky top-0 z-50 bg-white/95 backdrop-blur-md border-b border-gray-200/80 shadow-sm">
        <div class="max-w-7xl mx-auto px-3 sm:px-6 lg:px-8">
            <div class="flex justify-between h-16 sm:h-20 items-center">
                <div class="flex items-center min-w-0 flex-1 mr-2">
                    <a href="admin_dashboard.php" class="flex items-center gap-2 sm:gap-3 min-w-0 group">
                        <img class="h-9 sm:h-12 w-auto shrink-0 transition-transform group-hover:scale-105" src="thamani-logo.png" alt="Thamani High School Logo" onerror="this.src='favicon.svg'">
                        <div class="flex flex-col min-w-0">
                            <span class="text-base sm:text-xl lg:text-2xl font-black tracking-tight text-gray-900 truncate leading-tight">Thamani High School</span>
                            <span class="text-[9px] sm:text-[11px] font-bold text-amber-600 tracking-widest uppercase flex items-center gap-1 truncate">
                                <span class="w-1.5 h-1.5 rounded-full bg-amber-500 inline-block animate-ping shrink-0"></span>
                                Admin Control Panel
                            </span>
                        </div>
                    </a>
                </div>
                
                <!-- Clean, Light Action Controls -->
                <div class="hidden md:flex items-center gap-3 flex-shrink-0">
                    <a href="home.php" class="px-4 py-2.5 rounded-xl text-xs font-black text-gray-800 bg-gray-100 hover:bg-gray-200 transition-all flex items-center gap-1.5 border border-gray-200 shadow-sm">
                        <i data-lucide="globe" class="w-4 h-4 text-amber-600"></i> Main Website
                    </a>
                    <a href="alumni_editor.php" class="px-4 py-2.5 rounded-xl text-xs font-black text-brand-green bg-brand-lightGreen hover:bg-green-100 transition-all flex items-center gap-1.5 border border-green-200 shadow-sm">
                        <i data-lucide="graduation-cap" class="w-4 h-4"></i> Alumni Page
                    </a>

                    <button onclick="switchAdminTab('tab-admin-overview');" class="px-4 py-2.5 rounded-xl text-xs font-black text-gray-900 bg-white border border-gray-300 shadow-sm hover:bg-gray-900 hover:text-white transition-all flex items-center gap-1.5">
                        <i data-lucide="layout-dashboard" class="w-4 h-4 text-amber-500"></i> Dashboard
                    </button>

                    <div class="hidden xl:flex flex-col text-right px-3 border-l border-gray-200">
                        <span class="text-[10px] text-gray-400 font-extrabold uppercase tracking-wider">Administrator</span>
                        <span class="text-xs font-bold text-gray-900"><?= htmlspecialchars($admin['name']) ?></span>
                    </div>

                    <button type="button" onclick="openModal('modal-admin-change-password');" class="px-3.5 py-2.5 rounded-xl text-xs font-bold text-gray-800 bg-gray-100 hover:bg-gray-200 transition-colors flex items-center gap-1.5 border border-gray-200 shadow-sm">
                        <i data-lucide="key-round" class="w-3.5 h-3.5 text-amber-600"></i> Password
                    </button>

                    <a href="admin_logout.php"
                       class="px-4 py-2.5 rounded-xl text-xs font-extrabold text-gray-950 bg-brand-gold hover:bg-yellow-400 transition-all flex items-center gap-1.5 shadow-sm active:scale-95">
                        <i data-lucide="log-out" class="w-3.5 h-3.5"></i> Logout
                    </a>
                </div>

                <div class="md:hidden flex items-center">
                    <button onclick="toggleMobileMenu();" class="inline-flex items-center justify-center p-2 rounded-xl text-gray-700 hover:text-gray-900 hover:bg-gray-100 focus:outline-none">
                        <i data-lucide="menu" class="w-6 h-6"></i>
                    </button>
                </div>
            </div>
        </div>
        <div id="mobile-menu" class="hidden md:hidden bg-white border-t border-gray-200 px-4 pt-3 pb-5 space-y-2">
            <a href="home.php" class="w-full text-left px-4 py-2.5 rounded-xl text-sm font-bold text-gray-900 bg-gray-50 border border-gray-200 block">🌐 Main Website</a>
            <a href="alumni_editor.php" class="w-full text-left px-4 py-2.5 rounded-xl text-sm font-bold text-brand-green bg-brand-lightGreen border border-green-200 block">Alumni Page Editor</a>
            <button onclick="switchAdminTab('tab-admin-overview'); toggleMobileMenu();" class="w-full text-left px-4 py-2.5 rounded-xl text-sm font-bold text-gray-900 bg-gray-50 border border-gray-200">Dashboard</button>
            <button onclick="openModal('modal-admin-change-password'); toggleMobileMenu();" class="w-full text-left px-4 py-2.5 rounded-xl text-sm font-semibold text-gray-800 hover:bg-gray-100">Change Password</button>
            <div class="pt-3 border-t border-gray-100">
                <a href="admin_logout.php" class="w-full py-2.5 rounded-xl font-bold text-gray-950 bg-brand-gold text-center block shadow">Logout</a>
            </div>
        </div>
    </nav>

    <main class="flex-grow">
        <section class="py-10 max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">

            <!-- Welcome Banner -->
            <div class="flex flex-wrap justify-between items-center mb-10 gap-6 bg-gradient-to-r from-gray-950 via-slate-900 to-gray-950 text-white p-8 md:p-10 rounded-3xl shadow-xl border-b-4 border-brand-gold">
                <div class="max-w-2xl">
                    <span class="bg-brand-gold text-gray-950 px-4 py-1 rounded-full text-xs font-black uppercase tracking-wider inline-block mb-2 shadow-sm">Admin Control Panel</span>
                    <h1 class="text-3xl md:text-4xl font-extrabold tracking-tight text-white"><?= $greeting ?>, <?= htmlspecialchars((string)($admin['name'] ?? 'System Administrator')) ?></h1>
                    <p class="text-sm text-gray-300 mt-2 leading-relaxed">Manage school operations seamlessly: student enrollments, teacher directory, alumni network, digital library, and academic schedules.</p>
                    <div class="flex items-center gap-4 text-xs text-gray-400 mt-4 pt-3 border-t border-gray-800">
                        <span>Admin ID: <strong class="text-amber-400 font-mono"><?= htmlspecialchars((string)($admin['admin_id'] ?? 'ADM-2026-001')) ?></strong></span>
                        <span>·</span>
                        <span>Last login: <strong class="text-gray-200"><?= !empty($_SESSION['admin_logged_in_at']) ? date('d M Y, g:ia', (int)$_SESSION['admin_logged_in_at']) : date('d M Y') ?></strong></span>
                    </div>
                </div>
                <div class="flex gap-3 flex-wrap items-center">
                    <button onclick="openModal('modal-add-teacher');" class="px-5 py-3 bg-brand-gold text-gray-950 font-black rounded-xl text-xs flex items-center gap-2 shadow-lg hover:bg-yellow-400 transition-all hover:-translate-y-0.5 active:scale-95">
                        <i data-lucide="user-plus" class="w-4 h-4"></i> Add Teacher
                    </button>
                    <button onclick="openModal('modal-upload-calendar');" class="px-5 py-3 bg-gray-800 text-white border border-amber-500/30 hover:bg-gray-700 font-bold rounded-xl text-xs flex items-center gap-2 shadow-md transition-all hover:-translate-y-0.5">
                        <i data-lucide="calendar-plus" class="w-4 h-4 text-amber-400"></i> Upload Calendar/Fees
                    </button>
                    <button onclick="openModal('modal-upload-gallery');" class="px-5 py-3 bg-white text-gray-900 font-bold rounded-xl text-xs flex items-center gap-2 shadow-md hover:bg-gray-100 transition-all">
                        <i data-lucide="image-plus" class="w-4 h-4 text-amber-600"></i> Add Gallery Photo
                    </button>
                </div>
            </div>

            <?= $flashHtml ?>

            <!-- Overview Stat Cards -->
            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-6 mb-10">
                <div class="bg-white p-6 rounded-2xl shadow-sm border border-gray-200/80 hover:border-amber-400/50 hover:shadow-md transition-all">
                    <div class="flex items-center justify-between mb-4">
                        <div class="w-12 h-12 rounded-2xl bg-amber-500/10 text-amber-600 flex items-center justify-center">
                            <i data-lucide="users" class="w-6 h-6"></i>
                        </div>
                        <span class="text-[11px] font-extrabold text-gray-400 uppercase tracking-wider">Students</span>
                    </div>
                    <div class="text-3xl font-black text-gray-900"><?= $totalStudents ?></div>
                    <div class="text-xs text-gray-500 mt-2 flex justify-between items-center">
                        <span><?= $pendingStudents ?> pending</span>
                        <button type="button" onclick="switchAdminTab('tab-admin-enrollment');" class="font-extrabold text-amber-600 hover:underline">View →</button>
                    </div>
                </div>

                <div class="bg-white p-6 rounded-2xl shadow-sm border border-gray-200/80 hover:border-amber-400/50 hover:shadow-md transition-all">
                    <div class="flex items-center justify-between mb-4">
                        <div class="w-12 h-12 rounded-2xl bg-slate-100 text-gray-900 flex items-center justify-center">
                            <i data-lucide="user-cog" class="w-6 h-6"></i>
                        </div>
                        <span class="text-[11px] font-extrabold text-gray-400 uppercase tracking-wider">Teachers</span>
                    </div>
                    <div class="text-3xl font-black text-gray-900"><?= $totalTeachers ?></div>
                    <div class="text-xs text-gray-500 mt-2 flex justify-between items-center">
                        <span>Staff</span>
                        <button type="button" onclick="switchAdminTab('tab-admin-teachers');" class="font-extrabold text-amber-600 hover:underline">Manage →</button>
                    </div>
                </div>

                <div class="bg-white p-6 rounded-2xl shadow-sm border border-gray-200/80 hover:border-amber-400/50 hover:shadow-md transition-all">
                    <div class="flex items-center justify-between mb-4">
                        <div class="w-12 h-12 rounded-2xl bg-amber-500/10 text-amber-600 flex items-center justify-center">
                            <i data-lucide="graduation-cap" class="w-6 h-6"></i>
                        </div>
                        <span class="text-[11px] font-extrabold text-gray-400 uppercase tracking-wider">Alumni</span>
                    </div>
                    <div class="text-3xl font-black text-gray-900"><?= $totalAlumni ?></div>
                    <div class="text-xs text-gray-500 mt-2 flex justify-between items-center">
                        <span>Registered</span>
                        <button type="button" onclick="switchAdminTab('tab-admin-alumni');" class="font-extrabold text-amber-600 hover:underline">View →</button>
                    </div>
                </div>

                <div class="bg-white p-6 rounded-2xl shadow-sm border border-gray-200/80 hover:border-amber-400/50 hover:shadow-md transition-all">
                    <div class="flex items-center justify-between mb-4">
                        <div class="w-12 h-12 rounded-2xl bg-slate-100 text-gray-900 flex items-center justify-center">
                            <i data-lucide="book-open" class="w-6 h-6"></i>
                        </div>
                        <span class="text-[11px] font-extrabold text-gray-400 uppercase tracking-wider">Library</span>
                    </div>
                    <div class="text-3xl font-black text-gray-900"><?= $totalBooks ?></div>
                    <div class="text-xs text-gray-500 mt-2 flex justify-between items-center">
                        <span>Resources</span>
                        <a href="library.php" class="font-extrabold text-amber-600 hover:underline">View →</a>
                    </div>
                </div>

                <div class="bg-white p-6 rounded-2xl shadow-sm border border-gray-200/80 hover:border-amber-400/50 hover:shadow-md transition-all">
                    <div class="flex items-center justify-between mb-4">
                        <div class="w-12 h-12 rounded-2xl bg-amber-500/10 text-amber-600 flex items-center justify-center">
                            <i data-lucide="image" class="w-6 h-6"></i>
                        </div>
                        <span class="text-[11px] font-extrabold text-gray-400 uppercase tracking-wider">Gallery</span>
                    </div>
                    <div class="text-3xl font-black text-gray-900"><?= $totalPhotos ?></div>
                    <div class="text-xs text-gray-500 mt-2 flex justify-between items-center">
                        <span>Photos</span>
                        <button type="button" onclick="switchAdminTab('tab-admin-gallery');" class="font-extrabold text-amber-600 hover:underline">View →</button>
                    </div>
                </div>
            </div>

            <!-- Dynamic Tab Bar Navigation (Main Workstation Navigation) -->
            <div class="bg-gray-200/70 p-1.5 rounded-2xl flex flex-wrap gap-2 mb-10 border border-gray-300/60 shadow-inner">
                <button onclick="switchAdminTab('tab-admin-overview');" id="btn-tab-admin-overview" class="tab-btn <?= $activeAdminTab === 'tab-admin-overview' ? 'active text-gray-900 bg-white shadow-sm' : 'text-gray-700 hover:text-gray-900 hover:bg-white/70' ?> px-6 py-3 rounded-xl text-xs font-black tracking-wide uppercase transition-all flex items-center gap-2">
                    <i data-lucide="layout-dashboard" class="w-4 h-4"></i> Overview
                </button>
                <button onclick="switchAdminTab('tab-admin-teachers');" id="btn-tab-admin-teachers" class="tab-btn <?= $activeAdminTab === 'tab-admin-teachers' ? 'active text-gray-900 bg-white shadow-sm' : 'text-gray-700 hover:text-gray-900 hover:bg-white/70' ?> px-6 py-3 rounded-xl text-xs font-bold transition-all flex items-center gap-2">
                    <i data-lucide="user-cog" class="w-4 h-4"></i> Teachers & Staff
                </button>
                <button onclick="switchAdminTab('tab-admin-audit');" id="btn-tab-admin-audit" class="tab-btn <?= $activeAdminTab === 'tab-admin-audit' ? 'active text-gray-900 bg-white shadow-sm' : 'text-gray-700 hover:text-gray-900 hover:bg-white/70' ?> px-6 py-3 rounded-xl text-xs font-bold transition-all flex items-center gap-2">
                    <i data-lucide="shield-alert" class="w-4 h-4"></i> Audit Trail
                </button>
                <button onclick="switchAdminTab('tab-admin-enrollment');" id="btn-tab-admin-enrollment" class="tab-btn <?= $activeAdminTab === 'tab-admin-enrollment' ? 'active text-gray-900 bg-white shadow-sm' : 'text-gray-700 hover:text-gray-900 hover:bg-white/70' ?> px-6 py-3 rounded-xl text-xs font-bold transition-all flex items-center gap-2">
                    <i data-lucide="user-plus" class="w-4 h-4"></i> Enrollments (<?= $totalStudents ?>)
                </button>
                <button onclick="switchAdminTab('tab-admin-student-profiles');" id="btn-tab-admin-student-profiles" class="tab-btn <?= $activeAdminTab === 'tab-admin-student-profiles' ? 'active text-gray-900 bg-white shadow-sm' : 'text-gray-700 hover:text-gray-900 hover:bg-white/70' ?> px-6 py-3 rounded-xl text-xs font-bold transition-all flex items-center gap-2">
                    <i data-lucide="contact-round" class="w-4 h-4"></i> Student Profiles (<?= count($profileStudents) ?>)
                </button>
                <button onclick="switchAdminTab('tab-admin-fees');" id="btn-tab-admin-fees" class="tab-btn <?= $activeAdminTab === 'tab-admin-fees' ? 'active text-gray-900 bg-white shadow-sm' : 'text-gray-700 hover:text-gray-900 hover:bg-white/70' ?> px-6 py-3 rounded-xl text-xs font-bold transition-all flex items-center gap-2">
                    <i data-lucide="wallet-cards" class="w-4 h-4"></i> Fees
                </button>
                <button onclick="switchAdminTab('tab-admin-alumni');" id="btn-tab-admin-alumni" class="tab-btn <?= $activeAdminTab === 'tab-admin-alumni' ? 'active text-gray-900 bg-white shadow-sm' : 'text-gray-700 hover:text-gray-900 hover:bg-white/70' ?> px-6 py-3 rounded-xl text-xs font-bold transition-all flex items-center gap-2">
                    <i data-lucide="graduation-cap" class="w-4 h-4"></i> Alumni (<?= $totalAlumni ?>)
                </button>
                <button onclick="switchAdminTab('tab-admin-calendar');" id="btn-tab-admin-calendar" class="tab-btn <?= $activeAdminTab === 'tab-admin-calendar' ? 'active text-gray-900 bg-white shadow-sm' : 'text-gray-700 hover:text-gray-900 hover:bg-white/70' ?> px-6 py-3 rounded-xl text-xs font-bold transition-all flex items-center gap-2">
                    <i data-lucide="calendar-days" class="w-4 h-4"></i> Calendar & Fees
                </button>
                <button onclick="switchAdminTab('tab-admin-timetables');" id="btn-tab-admin-timetables" class="tab-btn <?= $activeAdminTab === 'tab-admin-timetables' ? 'active text-gray-900 bg-white shadow-sm' : 'text-gray-700 hover:text-gray-900 hover:bg-white/70' ?> px-6 py-3 rounded-xl text-xs font-bold transition-all flex items-center gap-2">
                    <i data-lucide="clock" class="w-4 h-4"></i> Class Timetables
                </button>
                <button onclick="switchAdminTab('tab-admin-roster');" id="btn-tab-admin-roster" class="tab-btn <?= $activeAdminTab === 'tab-admin-roster' ? 'active text-gray-900 bg-white shadow-sm' : 'text-gray-700 hover:text-gray-900 hover:bg-white/70' ?> px-6 py-3 rounded-xl text-xs font-bold transition-all flex items-center gap-2">
                    <i data-lucide="calendar-check" class="w-4 h-4"></i> TOD Duty Roster
                </button>
                <button onclick="switchAdminTab('tab-admin-reporting');" id="btn-tab-admin-reporting" class="tab-btn <?= $activeAdminTab === 'tab-admin-reporting' ? 'active text-gray-900 bg-white shadow-sm' : 'text-gray-700 hover:text-gray-900 hover:bg-white/70' ?> px-6 py-3 rounded-xl text-xs font-bold transition-all flex items-center gap-2">
                    <i data-lucide="file-bar-chart-2" class="w-4 h-4 text-amber-500"></i> Academic Reporting Control
                </button>
                <button onclick="switchAdminTab('tab-admin-sms');" id="btn-tab-admin-sms" class="tab-btn <?= $activeAdminTab === 'tab-admin-sms' ? 'active text-gray-900 bg-white shadow-sm' : 'text-gray-700 hover:text-gray-900 hover:bg-white/70' ?> px-6 py-3 rounded-xl text-xs font-bold transition-all flex items-center gap-2">
                    <i data-lucide="message-square" class="w-4 h-4"></i> SMS
                </button>
                <button onclick="switchAdminTab('tab-admin-gallery');" id="btn-tab-admin-gallery" class="tab-btn <?= $activeAdminTab === 'tab-admin-gallery' ? 'active text-gray-900 bg-white shadow-sm' : 'text-gray-700 hover:text-gray-900 hover:bg-white/70' ?> px-6 py-3 rounded-xl text-xs font-bold transition-all flex items-center gap-2">
                    <i data-lucide="image" class="w-4 h-4"></i> Gallery
                </button>
                <?php if (admin_has_permission('site_settings')): ?>
                    <button onclick="switchAdminTab('tab-admin-site-settings');" id="btn-tab-admin-site-settings" class="tab-btn <?= $activeAdminTab === 'tab-admin-site-settings' ? 'active text-gray-900 bg-white shadow-sm' : 'text-gray-700 hover:text-gray-900 hover:bg-white/70' ?> px-6 py-3 rounded-xl text-xs font-bold transition-all flex items-center gap-2">
                        <i data-lucide="megaphone" class="w-4 h-4"></i> Site Banner
                    </button>
                <?php endif; ?>
            </div>

            <!-- TAB 1: OVERVIEW -->
            <div id="tab-admin-overview" class="admin-tab-content <?= $activeAdminTab === 'tab-admin-overview' ? '' : 'hidden' ?> space-y-6">
                <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">

                    <!-- Recent Enrollments Card -->
                    <div class="bg-white p-6 rounded-2xl shadow-sm border border-gray-100">
                        <div class="flex justify-between items-center mb-4">
                            <h3 class="text-lg font-bold text-gray-900 flex items-center gap-2">
                                <i data-lucide="user-plus" class="w-5 h-5 text-amber-600"></i> Latest Enrollments
                            </h3>
                            <button onclick="switchAdminTab('tab-admin-enrollment');" class="text-xs font-bold text-amber-600 hover:underline">See all →</button>
                        </div>
                        <?php if (empty($recentStudents)): ?>
                            <p class="text-sm text-gray-500 py-8 text-center">No enrollments yet.</p>
                        <?php else: ?>
                            <ul class="divide-y divide-gray-100">
                                <?php foreach ($recentStudents as $s): ?>
                                    <li class="py-3 flex justify-between items-center gap-3">
                                        <div class="min-w-0">
                                            <div class="font-bold text-gray-900 truncate"><?= htmlspecialchars($s['full_name']) ?></div>
                                            <div class="text-xs text-gray-500"><?= htmlspecialchars($s['class_level']) ?> · Stream <?= htmlspecialchars($s['stream']) ?></div>
                                        </div>
                                        <span class="text-xs font-bold px-2.5 py-1 rounded-full whitespace-nowrap
                                            <?= $s['status'] === 'Enrolled' ? 'bg-green-100 text-green-800' : ($s['status'] === 'Rejected' ? 'bg-red-100 text-red-800' : 'bg-yellow-100 text-yellow-800') ?>">
                                            <?= htmlspecialchars($s['status']) ?>
                                        </span>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                        <?php endif; ?>
                    </div>

                    <!-- Recent Alumni Card -->
                    <div class="bg-white p-6 rounded-2xl shadow-sm border border-gray-100">
                        <div class="flex justify-between items-center mb-4">
                            <h3 class="text-lg font-bold text-gray-900 flex items-center gap-2">
                                <i data-lucide="graduation-cap" class="w-5 h-5 text-amber-600"></i> Latest Alumni
                            </h3>
                            <button onclick="switchAdminTab('tab-admin-alumni');" class="text-xs font-bold text-amber-600 hover:underline">See all →</button>
                        </div>
                        <?php if (empty($recentAlumni)): ?>
                            <p class="text-sm text-gray-500 py-8 text-center">No alumni registrations yet.</p>
                        <?php else: ?>
                            <ul class="divide-y divide-gray-100">
                                <?php foreach ($recentAlumni as $a): ?>
                                    <li class="py-3">
                                        <div class="font-bold text-gray-900 truncate"><?= htmlspecialchars($a['name']) ?></div>
                                        <div class="text-xs text-gray-500">Class of <?= htmlspecialchars((string)$a['year']) ?> · <?= htmlspecialchars($a['profession']) ?></div>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                        <?php endif; ?>
                    </div>

                </div>

                <!-- Quick Actions Grid -->
                <div class="bg-white p-6 rounded-2xl shadow-sm border border-gray-100">
                    <h3 class="text-lg font-bold text-gray-900 mb-4 flex items-center gap-2">
                        <i data-lucide="zap" class="w-5 h-5 text-amber-600"></i> Quick Actions
                    </h3>
                    <div class="grid grid-cols-2 md:grid-cols-5 gap-4">
                        <button onclick="openModal('modal-add-teacher');" class="p-5 rounded-xl border border-gray-200 hover:border-amber-400 hover:shadow-md transition-all group text-left bg-gray-50/50">
                            <i data-lucide="user-plus" class="w-7 h-7 text-amber-600 mb-3"></i>
                            <div class="font-bold text-gray-900 group-hover:text-amber-600 text-sm">Add Teacher</div>
                            <div class="text-xs text-gray-500 mt-1">Register new staff</div>
                        </button>

                        <button onclick="openModal('modal-register-alumni');" class="p-5 rounded-xl border border-gray-200 hover:border-amber-400 hover:shadow-md transition-all group text-left bg-gray-50/50">
                            <i data-lucide="user-check" class="w-7 h-7 text-amber-600 mb-3"></i>
                            <div class="font-bold text-gray-900 group-hover:text-amber-600 text-sm">Register Alumni</div>
                            <div class="text-xs text-gray-500 mt-1">Add graduate student</div>
                        </button>

                        <button onclick="openModal('modal-admin-change-password');" class="p-5 rounded-xl border border-gray-200 hover:border-amber-400 hover:shadow-md transition-all group text-left bg-gray-50/50">
                            <i data-lucide="key-round" class="w-7 h-7 text-gray-800 mb-3"></i>
                            <div class="font-bold text-gray-900 text-sm">Change Password</div>
                            <div class="text-xs text-gray-500 mt-1">Update credentials</div>
                        </button>

                        <button onclick="openModal('modal-upload-calendar');" class="p-5 rounded-xl border border-gray-200 hover:border-amber-400 hover:shadow-md transition-all group text-left bg-gray-50/50">
                            <i data-lucide="calendar-plus" class="w-7 h-7 text-amber-600 mb-3"></i>
                            <div class="font-bold text-gray-900 group-hover:text-amber-600 text-sm">Upload Calendar</div>
                            <div class="text-xs text-gray-500 mt-1">Publish circular/fees</div>
                        </button>

                        <button onclick="openModal('modal-upload-gallery');" class="p-5 rounded-xl border border-gray-200 hover:border-amber-400 hover:shadow-md transition-all group text-left bg-gray-50/50">
                            <i data-lucide="image-plus" class="w-7 h-7 text-amber-600 mb-3"></i>
                            <div class="font-bold text-gray-900 group-hover:text-amber-600 text-sm">Add Photo</div>
                            <div class="text-xs text-gray-500 mt-1">Public gallery image</div>
                        </button>
                    </div>
                </div>
            </div>

            <!-- TAB 2: TEACHERS & STAFF -->
            <div id="tab-admin-teachers" class="admin-tab-content hidden space-y-6">
                <div class="bg-white p-6 rounded-2xl shadow-sm border border-gray-100">
                    <div class="flex flex-wrap justify-between items-center mb-6 gap-4 border-b border-gray-100 pb-4">
                        <div>
                            <h3 class="text-xl font-black text-gray-900 flex items-center gap-2">
                                <i data-lucide="user-cog" class="w-6 h-6 text-amber-600"></i> Teachers & Academic Staff Roster
                            </h3>
                            <p class="text-xs text-gray-500 mt-1">Registered teachers can log in with their Staff ID and default password (<code class="bg-amber-100 text-amber-900 px-1.5 py-0.5 rounded font-mono font-bold">Admin@2026</code>).</p>
                        </div>
                        <div class="flex flex-wrap items-center gap-3">
                            <a href="alumni_editor.php" class="inline-flex items-center gap-2 rounded-xl bg-brand-green px-4 py-2 text-xs font-extrabold text-white shadow hover:bg-brand-darkGreen">
                                <i data-lucide="file-pen-line" class="h-4 w-4 text-brand-gold"></i> Public Page Editor
                            </a>
                            <div class="relative">
                                <i data-lucide="search" class="w-4 h-4 text-gray-400 absolute left-3 top-1/2 -translate-y-1/2"></i>
                                <input type="text" id="search-teachers" onkeyup="filterTeachers();" placeholder="Search teacher or ID..." class="pl-9 pr-4 py-2 border border-gray-300 rounded-xl text-xs focus:ring-2 focus:ring-amber-500 focus:outline-none w-64">
                            </div>
                            <button onclick="openModal('modal-add-teacher');" class="px-4 py-2 bg-gray-900 text-amber-400 font-extrabold rounded-xl text-xs hover:bg-gray-800 shadow flex items-center gap-1.5">
                                <i data-lucide="user-plus" class="w-4 h-4"></i> Add Teacher
                            </button>
                        </div>
                    </div>
                    <div class="overflow-x-auto">
                        <table class="w-full text-left text-sm border-collapse" id="table-teachers">
                            <thead>
                                <tr class="bg-gray-100 text-gray-700 font-bold border-b border-gray-200">
                                    <th class="p-3.5">Staff ID</th>
                                    <th class="p-3.5">Full Name & Roles</th>
                                    <th class="p-3.5">Email</th>
                                    <th class="p-3.5">Department</th>
                                    <th class="p-3.5">Classes Taught</th>
                                    <th class="p-3.5">Status</th>
                                    <th class="p-3.5">Registered</th>
                                    <th class="p-3.5">Last Login</th>
                                    <th class="p-3.5 text-right">Actions</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100">
                                <?php if (!empty($allTeachers)): ?>
                                    <?php foreach ($allTeachers as $t): ?>
                                        <tr class="hover:bg-gray-50 teacher-row">
                                            <td class="p-3.5 font-mono text-xs font-bold text-amber-700 search-target"><?= htmlspecialchars($t['staff_id']) ?></td>
                                            <td class="p-3.5 font-bold text-gray-900 search-target">
                                                <div class="flex items-center gap-1.5 flex-wrap">
                                                    <span><?= htmlspecialchars($t['full_name']) ?></span>
                                                    <?php if ((int)$t['is_class_teacher'] === 1): ?>
                                                        <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[10px] font-black bg-amber-100 text-amber-900 border border-amber-300">
                                                            <i data-lucide="star" class="w-3 h-3 text-amber-600 fill-amber-500"></i> Class Teacher: <?= htmlspecialchars($t['class_teacher_of']) ?> (<?= htmlspecialchars($t['class_teacher_stream'] ?: 'Stream A') ?>)
                                                        </span>
                                                    <?php endif; ?>
                                                    <?php if ((int)($t['can_view_enrollments'] ?? 0) === 1): ?>
                                                        <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[10px] font-black bg-blue-100 text-blue-900 border border-blue-300" title="Permitted by admin to view enrolling applicants">
                                                            <i data-lucide="user-check" class="w-3 h-3 text-blue-600"></i> Enrollment Access
                                                        </span>
                                                    <?php endif; ?>
                                                    <?php if ((int)($t['can_manage_duty_roster'] ?? 0) === 1): ?>
                                                        <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[10px] font-black bg-emerald-100 text-emerald-900 border border-emerald-300" title="Permitted by admin to manage Teacher On Duty Roster">
                                                            <i data-lucide="shield-check" class="w-3 h-3 text-emerald-600"></i> TOD Roster Access
                                                        </span>
                                                    <?php endif; ?>
                                                    <?php if ((int)($t['can_send_sms'] ?? 0) === 1): ?>
                                                        <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[10px] font-black bg-rose-100 text-rose-900 border border-rose-300" title="Permitted by admin to send SMS">
                                                            <i data-lucide="message-square" class="w-3 h-3 text-rose-600"></i> SMS Access
                                                        </span>
                                                    <?php endif; ?>
                                                </div>
                                            </td>
                                            <td class="p-3.5 text-xs text-gray-600 search-target"><?= htmlspecialchars($t['email']) ?></td>
                                            <td class="p-3.5 text-xs font-semibold text-gray-700 search-target"><?= htmlspecialchars($t['department'] ?: 'Academic') ?></td>
                                            <td class="p-3.5 text-xs text-gray-700 search-target">
                                                <span class="px-2 py-1 bg-gray-100 rounded-lg font-mono text-[11px]"><?= htmlspecialchars($t['classes_taught'] ?: 'None Specified') ?></span>
                                            </td>
                                            <td class="p-3.5">
                                                <span class="text-xs font-bold px-2.5 py-1 rounded-full <?= (int)$t['is_active'] === 1 ? 'bg-green-100 text-green-800' : 'bg-red-100 text-red-800' ?>">
                                                    <?= (int)$t['is_active'] === 1 ? 'Active' : 'Disabled' ?>
                                                </span>
                                            </td>
                                            <td class="p-3.5 text-xs text-gray-500 font-mono"><?= format_thamani_date($t['created_at'] ?? null) ?></td>
                                            <td class="p-3.5 text-xs text-gray-600"><?= !empty($t['last_login']) ? format_thamani_date($t['last_login'], 'd M Y, h:i A') : 'Never' ?></td>
                                            <td class="p-3.5 text-right whitespace-nowrap space-x-1">
                                                <button type="button" onclick="openEditTeacherModal(<?= htmlspecialchars(json_encode($t), ENT_QUOTES, 'UTF-8') ?>);" class="inline-flex items-center gap-1 px-3 py-1.5 bg-amber-600 text-white font-bold rounded-xl text-xs hover:bg-amber-700 transition-colors shadow-sm">
                                                    <i data-lucide="edit-3" class="w-3.5 h-3.5"></i> Edit
                                                </button>
                                                <form action="delete_item.php" method="post" class="inline" onsubmit="return confirm('Are you sure you want to delete teacher record for <?= htmlspecialchars(addslashes($t['full_name'])) ?>?');">
                                                    <input type="hidden" name="type" value="teacher">
                                                    <input type="hidden" name="id" value="<?= (int)$t['id'] ?>">
                                                    <input type="hidden" name="redirect_to" value="admin_dashboard.php?tab=tab-admin-teachers#tab-admin-teachers">
                                                    <button type="submit" class="inline-flex items-center gap-1 px-3 py-1.5 bg-red-600 text-white font-bold rounded-xl text-xs hover:bg-red-700 transition-colors shadow-sm">
                                                        <i data-lucide="trash-2" class="w-3.5 h-3.5"></i> Delete
                                                    </button>
                                                </form>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <tr><td colspan="9" class="p-8 text-center text-gray-500 text-sm">No teachers registered yet.</td></tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            <div id="tab-admin-audit" class="admin-tab-content <?= $activeAdminTab === 'tab-admin-audit' ? '' : 'hidden' ?> space-y-6">
                <div class="bg-white p-6 rounded-2xl shadow-sm border border-gray-100">
                    <div class="mb-6 border-b border-gray-100 pb-4">
                        <h3 class="text-xl font-black text-gray-900 flex items-center gap-2">
                            <i data-lucide="shield-alert" class="w-6 h-6 text-red-600"></i> Administrator Audit Trail
                        </h3>
                        <p class="text-xs text-gray-500 mt-1">Admin-submitted changes are recorded with the administrator and timestamp. Another administrator must approve a statement before it can be dismissed; approved entries remain in the history.</p>
                    </div>
                    <div class="space-y-3">
                        <?php if (!$adminAuditRows): ?>
                            <div class="rounded-xl border border-gray-200 bg-gray-50 p-5 text-sm text-gray-500">No administrator actions have been recorded yet.</div>
                        <?php else: ?>
                            <?php foreach ($adminAuditRows as $auditRow): ?>
                                <?php $isAcknowledged = !empty($auditRow['acknowledged_at']); ?>
                                <article class="flex items-start justify-between gap-4 rounded-xl border p-4 <?= $isAcknowledged ? 'border-gray-200 bg-gray-50' : 'border-red-300 bg-red-50' ?>">
                                    <div class="min-w-0">
                                        <p class="text-sm font-bold <?= $isAcknowledged ? 'text-gray-800' : 'text-red-900' ?>">
                                            <?= $isAcknowledged ? 'Approved audit entry' : 'Admin action submitted' ?>:
                                            <?= htmlspecialchars((string)$auditRow['admin_name'], ENT_QUOTES, 'UTF-8') ?>
                                            (Admin #<?= (int)$auditRow['admin_id'] ?>)
                                            <?= htmlspecialchars((string)$auditRow['action_description'], ENT_QUOTES, 'UTF-8') ?>
                                        </p>
                                        <p class="mt-1 text-xs <?= $isAcknowledged ? 'text-gray-500' : 'text-red-700' ?>">
                                            <?= htmlspecialchars(format_thamani_date($auditRow['created_at'] ?? null, 'd M Y, h:i A'), ENT_QUOTES, 'UTF-8') ?>
                                            <?php if ($isAcknowledged): ?>
                                                · Approved by <?= htmlspecialchars((string)$auditRow['acknowledged_by_name'], ENT_QUOTES, 'UTF-8') ?>
                                                on <?= htmlspecialchars(format_thamani_date($auditRow['acknowledged_at'], 'd M Y, h:i A'), ENT_QUOTES, 'UTF-8') ?>
                                            <?php endif; ?>
                                        </p>
                                    </div>
                                    <?php if (!$isAcknowledged): ?>
                                        <?php if ((int)$auditRow['admin_id'] !== (int)$admin['id']): ?>
                                            <form action="admin_audit_acknowledge.php" method="post" class="shrink-0" onsubmit="return confirm('Approve and dismiss this statement? The audit entry will remain in history.');">
                                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($adminAuditCsrfToken, ENT_QUOTES, 'UTF-8') ?>">
                                                <input type="hidden" name="audit_id" value="<?= (int)$auditRow['id'] ?>">
                                                <button type="submit" class="rounded-lg p-2 text-red-700 hover:bg-red-100" title="Approve and dismiss" aria-label="Approve and dismiss audit statement">
                                                    <i data-lucide="x" class="h-5 w-5"></i>
                                                </button>
                                            </form>
                                        <?php else: ?>
                                            <span class="shrink-0 text-[11px] font-semibold text-red-700">Requires another admin</span>
                                        <?php endif; ?>
                                    <?php endif; ?>
                                </article>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <!-- ══════════════════════════════════════════════════════════════════ -->
            <!-- TAB: SMS CENTRE                                                    -->
            <!-- ══════════════════════════════════════════════════════════════════ -->
            <div id="tab-admin-sms" class="admin-tab-content <?= $activeAdminTab === 'tab-admin-sms' ? '' : 'hidden' ?> space-y-6">

                <!-- Header -->
                <div class="bg-white p-5 rounded-2xl shadow-sm border border-gray-100 flex flex-wrap items-center justify-between gap-4">
                    <div>
                        <h3 class="text-xl font-black text-gray-900 flex items-center gap-2">
                            <i data-lucide="message-square" class="w-6 h-6 text-rose-700"></i> School SMS Centre
                        </h3>
                        <p class="text-sm text-gray-500 mt-1">Manage contacts, compose and send bulk or individual messages, and review delivery history.</p>
                    </div>
                    <div class="flex flex-wrap items-center gap-2.5">
                        <div id="sms-notice" class="hidden rounded-lg border px-4 py-2 text-sm max-w-sm" role="status" aria-live="polite"></div>
                        <div class="rounded-xl border-2 border-orange-500 bg-orange-50 px-4 py-2 flex items-center gap-2 tabular-nums" aria-live="polite">
                            <i data-lucide="message-circle" class="w-5 h-5 text-orange-600"></i>
                            <span class="text-xs font-black uppercase tracking-wide text-orange-950">SMS Balance</span>
                            <strong id="sms-dash-wallet-balance" class="text-xl leading-none font-black text-orange-600">20</strong>
                            <span class="text-xs font-bold text-orange-950">credits</span>
                            <span class="text-[11px] font-semibold text-orange-900">(1 credit = up to 160 characters; 161–320 = 2 credits)</span>
                        </div>
                        <button type="button" onclick="openBitlinkSmsTopupModal();" class="rounded-xl bg-orange-600 hover:bg-orange-500 text-white px-4 py-2 text-xs font-black transition flex items-center gap-1.5 shadow-sm">
                            <i data-lucide="plus-circle" class="w-4 h-4"></i> Buy More SMS · bitlink pay
                        </button>
                    </div>
                </div>

                <!-- MODAL: BUY MORE SMS VIA BITLINK PAY (Yo! Uganda Mobile Money) -->
                <div id="modal-bitlink-sms-topup" class="fixed inset-0 bg-black/70 z-50 flex items-center justify-center p-3 sm:p-6 hidden overflow-hidden backdrop-blur-sm">
                    <div class="bg-white rounded-3xl max-w-lg w-full shadow-2xl overflow-hidden border border-slate-200 flex flex-col my-auto max-h-[92vh]">
                        <div class="px-6 py-4 flex justify-between items-center bg-[#0b1220] text-white shrink-0">
                            <div>
                                <div class="text-[11px] font-bold uppercase tracking-widest text-[#fb923c]">bitlink pay</div>
                                <h3 class="text-base sm:text-lg font-black mt-0.5">Buy More SMS Credits</h3>
                            </div>
                            <button type="button" onclick="closeBitlinkSmsTopupModal();" class="text-slate-400 hover:text-white p-1 rounded-lg"><i data-lucide="x" class="w-5 h-5"></i></button>
                        </div>
                        <form id="bitlink-sms-topup-form" class="p-6 space-y-4 overflow-y-auto">
                            <div id="bitlink-topup-status" class="hidden rounded-xl border px-4 py-3 text-xs font-semibold"></div>

                            <div>
                                <label class="block text-xs font-bold text-gray-700 uppercase mb-1.5">Choose SMS Bundle</label>
                                <div class="grid grid-cols-2 gap-2" id="bitlink-bundle-cards">
                                    <button type="button" data-sms-pack="300" class="bitlink-pack-btn rounded-xl border border-gray-200 p-3 text-left hover:border-orange-500 transition">
                                        <div class="text-sm font-black text-gray-900">300 SMS</div>
                                        <div class="text-[11px] text-gray-500">Starter Pack</div>
                                    </button>
                                    <button type="button" data-sms-pack="600" class="bitlink-pack-btn rounded-xl border-2 border-orange-500 bg-orange-50/40 p-3 text-left transition">
                                        <div class="text-sm font-black text-gray-900">600 SMS</div>
                                        <div class="text-[11px] text-orange-700 font-semibold">Termly Pack</div>
                                    </button>
                                    <button type="button" data-sms-pack="1200" class="bitlink-pack-btn rounded-xl border border-gray-200 p-3 text-left hover:border-orange-500 transition">
                                        <div class="text-sm font-black text-gray-900">1,200 SMS</div>
                                        <div class="text-[11px] text-gray-500">School Pack</div>
                                    </button>
                                    <button type="button" data-sms-pack="3000" class="bitlink-pack-btn rounded-xl border border-gray-200 p-3 text-left hover:border-orange-500 transition">
                                        <div class="text-sm font-black text-gray-900">3,000 SMS</div>
                                        <div class="text-[11px] text-gray-500">Bulk Campus Pack</div>
                                    </button>
                                </div>
                            </div>

                            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                                <label class="text-xs font-bold text-gray-700">SMS Credits to Buy *
                                    <input type="number" id="bitlink-sms-units" name="sms_units" value="600" min="20" max="500000" step="10" required class="mt-1 w-full rounded-xl border border-gray-300 px-3 py-2 text-sm font-mono font-bold">
                                </label>
                                <label class="text-xs font-bold text-gray-700">Mobile Money Phone (MTN / Airtel) *
                                    <input type="tel" id="bitlink-payer-phone" name="payer_phone" placeholder="0772 123 456" required class="mt-1 w-full rounded-xl border border-gray-300 px-3 py-2 text-sm font-mono">
                                </label>
                            </div>

                            <label class="block text-xs font-bold text-gray-700">Thamani Receipt Email (bitlink pay receipt) *
                                <input type="email" id="bitlink-receipt-email" name="receipt_email" value="info@thamani.ac.ug" required class="mt-1 w-full rounded-xl border border-gray-300 px-3 py-2 text-sm">
                            </label>

                            <div class="rounded-2xl bg-slate-50 border border-slate-200 p-4 space-y-1.5 text-xs">
                                <div class="flex justify-between text-slate-700 font-bold">
                                    <span>SMS Rate</span>
                                    <span class="font-mono">UGX 40 per SMS</span>
                                </div>
                                <div class="flex justify-between text-slate-600">
                                    <span>SMS Subtotal (<span id="bitlink-calc-units">600</span> SMS)</span>
                                    <span id="bitlink-calc-subtotal" class="font-mono font-semibold">UGX 24,000</span>
                                </div>
                                <div class="flex justify-between text-slate-600">
                                    <span>Collection / processing fees</span>
                                    <span id="bitlink-calc-fees" class="font-mono font-semibold">UGX 0</span>
                                </div>
                                <div class="flex justify-between text-slate-900 font-black text-sm pt-2 border-t border-slate-200">
                                    <span>Total to Pay</span>
                                    <span id="bitlink-calc-total" class="font-mono text-orange-600">UGX 24,000</span>
                                </div>
                            </div>

                            <div class="flex items-center justify-between gap-3 pt-1">
                                <span class="text-[11px] text-slate-400 font-semibold">Powered by <strong class="text-slate-700">bitlink pay</strong></span>
                                <div class="flex gap-2">
                                    <button type="button" onclick="closeBitlinkSmsTopupModal();" class="rounded-xl border border-gray-300 px-4 py-2.5 text-xs font-bold text-gray-700 hover:bg-gray-50">Close</button>
                                    <button type="submit" id="bitlink-pay-submit-btn" class="rounded-xl bg-[#0b1220] hover:bg-slate-800 text-white px-5 py-2.5 text-xs font-black transition flex items-center gap-1.5 shadow">
                                        <span class="text-[#fb923c]">●</span> Pay with bitlink pay
                                    </button>
                                </div>
                            </div>
                        </form>
                    </div>
                </div>

                <!-- ── Send Portal Login Credentials via SMS ─────────────────── -->
                <div class="bg-white rounded-2xl shadow-sm border border-amber-200 p-5 space-y-4">
                    <div class="flex flex-wrap items-center justify-between gap-2 border-b border-gray-100 pb-3">
                        <div>
                            <h4 class="font-black text-gray-900 flex items-center gap-2">
                                <i data-lucide="key-round" class="w-4 h-4 text-amber-600"></i> Send Portal Login Credentials via SMS
                            </h4>
                            <p class="text-xs text-gray-500 mt-0.5">Dispatch personalized portal login IDs, passwords, and PayCodes to Parents/Guardians, Teachers, Alumni Editors, or any individual via Ego SMS.</p>
                        </div>
                    </div>

                    <form id="sms-dash-credentials-dispatch-form" class="space-y-4">
                        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3">
                            <label class="text-xs font-bold text-gray-700">Recipient Group
                                <select id="cred-target-group" name="target_group" class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm font-semibold">
                                    <option value="parents">Parents / Guardians (Student Portal)</option>
                                    <option value="teachers">Teachers (Staff Portal)</option>
                                    <option value="other">Other Person / Alumni Editor / Custom</option>
                                </select>
                            </label>

                            <!-- Parents options -->
                            <label id="cred-parent-class-wrap" class="text-xs font-bold text-gray-700">Filter by Class
                                <select id="cred-class-level" name="class_level" class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm">
                                    <option value="ALL">All Enrolled Classes (S1–S6)</option>
                                    <option value="Senior 1">Senior 1</option>
                                    <option value="Senior 2">Senior 2</option>
                                    <option value="Senior 3">Senior 3</option>
                                    <option value="Senior 4">Senior 4</option>
                                    <option value="Senior 5">Senior 5</option>
                                    <option value="Senior 6">Senior 6</option>
                                </select>
                            </label>
                            <label id="cred-parent-student-wrap" class="text-xs font-bold text-gray-700">Or One Specific Student/Parent
                                <select id="cred-student-id" name="student_id" class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm">
                                    <option value="0">All in selected class</option>
                                </select>
                            </label>

                            <!-- Teachers options -->
                            <label id="cred-teacher-wrap" class="hidden text-xs font-bold text-gray-700 sm:col-span-2">Select Teacher(s)
                                <select id="cred-teacher-id" name="teacher_id" class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm">
                                    <option value="0">All Active Teachers</option>
                                </select>
                            </label>

                            <!-- Other / Custom options -->
                            <label id="cred-other-picker-wrap" class="hidden text-xs font-bold text-gray-700 sm:col-span-2">Quick-fill from Contact / Alumni (Optional)
                                <select id="cred-other-preset" class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm">
                                    <option value="">-- Type manually below or pick a saved person --</option>
                                </select>
                            </label>

                            <!-- Password to send -->
                            <div class="text-xs font-bold text-gray-700">Portal Password to Send
                                <div class="mt-1 flex gap-1.5">
                                    <input type="text" id="cred-temp-password" name="temp_password" value="Admin@2026" required class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm font-mono">
                                    <button type="button" id="cred-gen-pwd" class="rounded-lg border border-gray-300 px-2.5 py-2 text-xs font-bold hover:bg-gray-50 shrink-0" title="Generate random password">Random</button>
                                </div>
                            </div>
                        </div>

                        <!-- Other Person manual fields -->
                        <div id="cred-other-fields" class="hidden grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3 p-3.5 rounded-xl bg-gray-50 border border-gray-200">
                            <input type="hidden" id="cred-alumnus-id" name="alumnus_id" value="0">
                            <label class="text-xs font-bold text-gray-700">Recipient Name
                                <input type="text" id="cred-recipient-name" name="recipient_name" placeholder="e.g. Eng. Mugisha David" class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm bg-white">
                            </label>
                            <label class="text-xs font-bold text-gray-700">Phone Number <span class="text-rose-600">*</span>
                                <input type="text" id="cred-recipient-phone" name="recipient_phone" placeholder="0772 123 456" class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm bg-white font-mono">
                            </label>
                            <label class="text-xs font-bold text-gray-700">Login ID / Email <span class="text-rose-600">*</span>
                                <input type="text" id="cred-login-identifier" name="login_identifier" placeholder="Email, Staff ID, or LIN" class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm bg-white font-mono">
                            </label>
                            <label class="text-xs font-bold text-gray-700">Portal Role Label
                                <select id="cred-role-label" name="role_label" class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm bg-white">
                                    <option value="Alumni Page Editor">Alumni Page Editor</option>
                                    <option value="Staff Portal">Staff Portal</option>
                                    <option value="Student Portal">Student Portal</option>
                                    <option value="Admin Portal">Admin Portal</option>
                                    <option value="Portal Access">General Portal Access</option>
                                </select>
                            </label>
                            <label class="sm:col-span-2 lg:col-span-4 inline-flex items-center gap-2 text-xs font-semibold text-amber-900 cursor-pointer">
                                <input type="checkbox" id="cred-grant-alumni-editor" name="grant_alumni_editor" value="1" class="rounded border-gray-300 text-amber-600">
                                <span>Also activate this Alumnus in the database as an <strong>Alumni Page Editor</strong> with the password above</span>
                            </label>
                        </div>

                        <div class="flex flex-wrap items-center justify-between gap-3 pt-1">
                            <label id="cred-sync-pwd-wrap" class="inline-flex items-center gap-2 text-xs font-semibold text-gray-700 cursor-pointer select-none">
                                <input type="checkbox" id="cred-sync-password" name="sync_password" value="1" checked class="rounded border-gray-300 text-amber-600 focus:ring-amber-500">
                                <span>Set / reset recipient portal password(s) to the password above and require password change on first login</span>
                            </label>
                            <button type="submit" id="cred-send-btn" class="rounded-lg bg-amber-500 hover:bg-amber-400 px-5 py-2.5 text-sm font-black text-gray-950 transition flex items-center gap-2 shadow-sm">
                                <i data-lucide="key-round" class="w-4 h-4"></i> Send Portal Credentials SMS
                            </button>
                        </div>
                    </form>
                </div>

                <!-- ── Contact Book ────────────────────────────────────────────── -->
                <div class="bg-white rounded-2xl shadow-sm border border-gray-100 p-5 space-y-4">
                    <div class="flex items-center justify-between border-b border-gray-100 pb-3">
                        <div>
                            <h4 class="font-black text-gray-900 flex items-center gap-2"><i data-lucide="book-user" class="w-4 h-4 text-amber-600"></i> Contact Book</h4>
                            <p class="text-xs text-gray-500 mt-0.5">Active contacts are available as SMS recipients.</p>
                        </div>
                    </div>
                    <form id="sms-dash-contact-form" class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3">
                        <input type="hidden" name="contact_id" id="sms-dash-contact-id">
                        <label class="text-xs font-bold text-gray-700">Full name
                            <input name="full_name" required maxlength="255" class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm">
                        </label>
                        <label class="text-xs font-bold text-gray-700">Phone
                            <input name="phone" required inputmode="tel" placeholder="0772 123 456" class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm">
                        </label>
                        <label class="text-xs font-bold text-gray-700">Category
                            <select name="category" class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm">
                                <option>Parents</option><option>Teachers</option><option>Staff</option><option>Alumni</option><option>Other</option>
                            </select>
                        </label>
                        <label class="text-xs font-bold text-gray-700">Class level
                            <input name="class_level" maxlength="50" placeholder="Optional" class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm">
                        </label>
                        <label class="text-xs font-bold text-gray-700">Stream
                            <input name="stream" maxlength="50" placeholder="Optional" class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm">
                        </label>
                        <label class="text-xs font-bold text-gray-700 sm:col-span-2">Notes
                            <input name="notes" maxlength="1000" class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm">
                        </label>
                        <div class="flex items-end gap-2">
                            <button id="sms-dash-contact-save" class="rounded-lg bg-amber-500 px-4 py-2.5 text-sm font-bold text-gray-950 hover:bg-amber-400 transition">Add contact</button>
                            <button type="button" id="sms-dash-contact-cancel" class="hidden rounded-lg border border-gray-300 px-3 py-2.5 text-sm font-bold hover:bg-gray-50">Cancel</button>
                        </div>
                    </form>
                    <!-- Filter + import toolbar -->
                    <div class="flex flex-wrap items-center justify-between gap-3 border-t border-gray-100 pt-3">
                        <label class="text-xs font-bold text-gray-700">Filter by category
                            <select id="sms-dash-contact-filter" class="ml-2 rounded-lg border border-gray-300 px-3 py-2 text-sm font-normal">
                                <option>All</option><option>Parents</option><option>Teachers</option><option>Staff</option><option>Alumni</option><option>Other</option>
                            </select>
                        </label>
                        <div class="flex flex-wrap gap-2">
                            <button type="button" data-import="parents" class="sms-dash-import rounded-lg border border-gray-300 px-3 py-2 text-xs font-bold hover:bg-gray-50 transition"><i data-lucide="user-round-plus" class="w-3.5 h-3.5 inline -mt-0.5"></i> Import guardians</button>
                            <button type="button" data-import="teachers" class="sms-dash-import rounded-lg border border-gray-300 px-3 py-2 text-xs font-bold hover:bg-gray-50 transition"><i data-lucide="user-round-plus" class="w-3.5 h-3.5 inline -mt-0.5"></i> Import teachers</button>
                            <button type="button" id="sms-dash-refresh-contacts" class="rounded-lg bg-gray-900 px-3 py-2 text-xs font-bold text-white hover:bg-gray-700 transition">Refresh</button>
                        </div>
                    </div>
                    <!-- Contacts table -->
                    <div class="overflow-x-auto">
                        <table class="w-full text-left text-sm">
                            <thead><tr class="border-y border-gray-200 bg-gray-50 text-xs uppercase text-gray-500">
                                <th class="p-2.5">Name</th>
                                <th class="p-2.5">Phone</th>
                                <th class="p-2.5">Category</th>
                                <th class="p-2.5">Class / Stream</th>
                                <th class="p-2.5">Status</th>
                                <th class="p-2.5 text-right">Actions</th>
                            </tr></thead>
                            <tbody id="sms-dash-contact-rows">
                                <tr><td colspan="6" class="p-5 text-center text-gray-400"><i data-lucide="loader-2" class="w-4 h-4 inline animate-spin mr-2"></i>Loading contacts…</td></tr>
                            </tbody>
                        </table>
                    </div>
                </div>

                <!-- ── Compose & Send ─────────────────────────────────────────── -->
                <div class="bg-white rounded-2xl shadow-sm border border-gray-100 p-5">
                    <h4 class="font-black text-gray-900 flex items-center gap-2 border-b border-gray-100 pb-3 mb-4">
                        <i data-lucide="send" class="w-4 h-4 text-rose-600"></i> Compose & Send
                    </h4>
                    <div class="grid grid-cols-1 lg:grid-cols-3 gap-5">
                        <div class="lg:col-span-2 space-y-3">
                            <label class="block text-xs font-bold text-gray-700">Recipients
                                <select id="sms-dash-category" class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2.5 text-sm">
                                    <option value="All">All active contacts</option>
                                    <option>Parents</option><option>Teachers</option><option>Staff</option><option>Alumni</option><option>Other</option>
                                </select>
                            </label>
                            <label class="block text-xs font-bold text-gray-700">Or send to one contact
                                <select id="sms-dash-individual" class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2.5 text-sm">
                                    <option value="0">No individual selected (use category above)</option>
                                </select>
                            </label>
                            <label class="block text-xs font-bold text-gray-700">Message
                                <textarea id="sms-dash-message" rows="5" maxlength="1600" required class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2.5 text-sm resize-y" placeholder="Type your message here…"></textarea>
                            </label>
                            <div class="flex flex-wrap items-center gap-2">
                                <span id="sms-dash-char-count" class="text-xs text-gray-500 tabular-nums">0 / 1600 chars · 0 SMS parts</span>
                                <div class="ml-auto flex gap-2">
                                    <button id="sms-dash-preview" type="button" class="rounded-lg border border-gray-300 px-4 py-2 text-sm font-bold hover:bg-gray-50 transition"><i data-lucide="eye" class="w-3.5 h-3.5 inline -mt-0.5 mr-1"></i>Preview</button>
                                    <button id="sms-dash-send" type="button" class="rounded-lg bg-rose-700 px-5 py-2 text-sm font-bold text-white hover:bg-rose-800 transition flex items-center gap-2">
                                        <i data-lucide="send" class="w-3.5 h-3.5"></i> Send SMS
                                    </button>
                                </div>
                            </div>
                        </div>
                        <!-- Recipient preview sidebar -->
                        <div class="border-t border-gray-100 pt-4 lg:border-t-0 lg:border-l lg:pl-5 lg:pt-0">
                            <h5 class="text-sm font-bold text-gray-800">Recipient preview <span id="sms-dash-recipient-count" class="text-gray-400 font-normal"></span></h5>
                            <ul id="sms-dash-recipient-preview" class="mt-2 max-h-72 overflow-y-auto divide-y divide-gray-100 text-xs text-gray-600">
                                <li class="py-3 text-gray-400">Click Preview to see recipients.</li>
                            </ul>
                        </div>
                    </div>
                </div>

                <!-- ── SMS Batch Logs ──────────────────────────────────────────── -->
                <div class="bg-white rounded-2xl shadow-sm border border-gray-100 p-5">
                    <div class="flex items-center justify-between border-b border-gray-100 pb-3 mb-3">
                        <h4 class="font-black text-gray-900 flex items-center gap-2">
                            <i data-lucide="history" class="w-4 h-4 text-gray-500"></i> Recent SMS Batches
                        </h4>
                        <button type="button" id="sms-dash-refresh-logs" class="rounded-lg border border-gray-300 px-3 py-2 text-xs font-bold hover:bg-gray-50 transition">Refresh</button>
                    </div>
                    <div class="overflow-x-auto">
                        <table class="w-full text-left text-sm">
                            <thead><tr class="border-y border-gray-200 bg-gray-50 text-xs uppercase text-gray-500">
                                <th class="p-2.5">Time</th>
                                <th class="p-2.5">Recipients</th>
                                <th class="p-2.5">Filter</th>
                                <th class="p-2.5">Sent by</th>
                                <th class="p-2.5">Message preview</th>
                                <th class="p-2.5">Status</th>
                            </tr></thead>
                            <tbody id="sms-dash-log-rows">
                                <tr><td colspan="6" class="p-5 text-center text-gray-400"><i data-lucide="loader-2" class="w-4 h-4 inline animate-spin mr-2"></i>Loading history…</td></tr>
                            </tbody>
                        </table>
                    </div>
                </div>

            </div>
            <!-- / SMS CENTRE TAB -->

            <!-- TAB 3: STUDENT ENROLLMENTS (FULL MANAGEMENT) -->
            <div id="tab-admin-enrollment" class="admin-tab-content hidden space-y-6">
                <div class="bg-white p-6 rounded-2xl shadow-sm border border-gray-100">
                    <div class="flex flex-wrap justify-between items-center mb-6 gap-4 border-b border-gray-100 pb-4">
                        <div>
                            <h3 class="text-xl font-black text-gray-900 flex items-center gap-2">
                                <i data-lucide="users" class="w-6 h-6 text-amber-600"></i> Student Enrollment Registry
                                <?php if ($enrollmentsLocked): ?>
                                    <span class="px-2.5 py-0.5 text-[11px] font-extrabold rounded-full bg-red-100 text-red-800">LOCKED</span>
                                <?php else: ?>
                                    <span class="px-2.5 py-0.5 text-[11px] font-extrabold rounded-full bg-green-100 text-green-800">OPEN</span>
                                <?php endif; ?>
                            </h3>
                            <p class="text-xs text-gray-500 mt-1">Review application details, filter by class or admission status, lock enrollments, or delegate control.</p>
                        </div>
                        <div class="flex items-center gap-3 flex-wrap">
                            <!-- Lock / Unlock Enrollments -->
                            <form method="post" action="admin_enrollment_control.php" class="inline">
                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($enrollmentControlCsrfToken) ?>">
                                <input type="hidden" name="action" value="toggle_lock">
                                <input type="hidden" name="lock" value="<?= $enrollmentsLocked ? '0' : '1' ?>">
                                <button type="submit" class="px-3.5 py-2 rounded-xl text-xs font-extrabold shadow-sm flex items-center gap-1.5 <?= $enrollmentsLocked ? 'bg-green-600 hover:bg-green-700 text-white' : 'bg-red-600 hover:bg-red-700 text-white' ?>">
                                    <i data-lucide="<?= $enrollmentsLocked ? 'unlock' : 'lock' ?>" class="w-4 h-4"></i>
                                    <?= $enrollmentsLocked ? 'Unlock Enrollments' : 'Lock Enrollments' ?>
                                </button>
                            </form>
                            <!-- Status Filter Buttons -->
                            <div class="flex bg-gray-100 p-1 rounded-xl gap-1 border border-gray-200">
                                <button onclick="setStudentStatusFilter('ALL');" id="status-btn-all" class="px-3 py-1.5 rounded-lg text-xs font-bold bg-white text-gray-900 shadow-sm">All (<?= $totalStudents ?>)</button>
                                <button onclick="setStudentStatusFilter('Pending');" id="status-btn-pending" class="px-3 py-1.5 rounded-lg text-xs font-bold text-amber-700 hover:bg-white/50">Pending (<?= $pendingStudents ?>)</button>
                                <button onclick="setStudentStatusFilter('Enrolled');" id="status-btn-enrolled" class="px-3 py-1.5 rounded-lg text-xs font-bold text-green-700 hover:bg-white/50">Enrolled (<?= $enrolledStudents ?>)</button>
                                <button onclick="setStudentStatusFilter('Rejected');" id="status-btn-rejected" class="px-3 py-1.5 rounded-lg text-xs font-bold text-red-700 hover:bg-white/50">Rejected (<?= $rejectedStudents ?>)</button>
                            </div>

                            <!-- Search Input -->
                            <div class="relative">
                                <i data-lucide="search" class="w-4 h-4 text-gray-400 absolute left-3 top-1/2 -translate-y-1/2"></i>
                                <input type="text" id="search-students" onkeyup="filterStudents();" placeholder="Search student or LIN..." class="pl-9 pr-4 py-2 border border-gray-300 rounded-xl text-xs focus:ring-2 focus:ring-amber-500 focus:outline-none w-56">
                            </div>

                            <a href="enrollment.php" class="px-4 py-2 bg-amber-500 text-gray-950 font-extrabold rounded-xl text-xs hover:bg-amber-400 shadow flex items-center gap-1.5">
                                <i data-lucide="plus" class="w-4 h-4"></i> New Student
                            </a>
                        </div>
                    </div>

                    <!-- Delegation Control Panel -->
                    <?php $delegatedTeachers = array_values(array_filter($allTeachers, fn($t) => (int)($t['can_view_enrollments'] ?? 0) === 1)); ?>
                    <div class="mb-5 p-4 rounded-xl bg-gray-50 border border-gray-200 flex flex-wrap items-center justify-between gap-4">
                        <div class="text-xs">
                            <span class="font-extrabold text-gray-800 uppercase tracking-wider">Delegated Enrollment Controllers:</span>
                            <?php if (empty($delegatedTeachers)): ?>
                                <span class="text-gray-500 ml-1">None (Main Administrator only)</span>
                            <?php else: ?>
                                <span class="inline-flex flex-wrap gap-1.5 ml-2">
                                    <?php foreach ($delegatedTeachers as $dt): ?>
                                        <form method="post" action="admin_enrollment_control.php" class="inline-flex items-center gap-1 bg-white border border-gray-300 rounded-lg px-2 py-1">
                                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($enrollmentControlCsrfToken) ?>">
                                            <input type="hidden" name="action" value="set_delegation">
                                            <input type="hidden" name="teacher_id" value="<?= (int)$dt['id'] ?>">
                                            <input type="hidden" name="grant" value="0">
                                            <span class="font-bold text-gray-800"><?= htmlspecialchars($dt['full_name']) ?></span>
                                            <button type="submit" title="Revoke delegation" class="text-red-600 hover:text-red-800 font-bold ml-1">&times;</button>
                                        </form>
                                    <?php endforeach; ?>
                                </span>
                            <?php endif; ?>
                        </div>
                        <form method="post" action="admin_enrollment_control.php" class="flex items-center gap-2">
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($enrollmentControlCsrfToken) ?>">
                            <input type="hidden" name="action" value="set_delegation">
                            <input type="hidden" name="grant" value="1">
                            <select name="teacher_id" required class="px-3 py-1.5 border border-gray-300 rounded-lg text-xs bg-white">
                                <option value="">-- Delegate to Staff --</option>
                                <?php foreach ($allTeachers as $t): if ((int)($t['is_active'] ?? 1) !== 1 || (int)($t['can_view_enrollments'] ?? 0) === 1) continue; ?>
                                    <option value="<?= (int)$t['id'] ?>"><?= htmlspecialchars($t['full_name']) ?> (<?= htmlspecialchars($t['staff_id']) ?>)</option>
                                <?php endforeach; ?>
                            </select>
                            <button type="submit" class="px-3 py-1.5 bg-gray-900 text-white rounded-lg text-xs font-bold hover:bg-gray-800">Delegate Control</button>
                        </form>
                    </div>

                    <div class="overflow-x-auto">
                        <table class="w-full text-left text-sm border-collapse" id="table-students">
                            <thead>
                                <tr class="bg-gray-100 text-gray-700 font-bold border-b border-gray-200">
                                    <th class="p-3.5">#</th>
                                    <th class="p-3.5">Student Name</th>
                                    <th class="p-3.5">Class & Stream</th>
                                    <th class="p-3.5">LIN / UNEB Index</th>
                                    <th class="p-3.5">Guardian Contact</th>
                                    <th class="p-3.5">Status</th>
                                    <th class="p-3.5">Last Login</th>
                                    <th class="p-3.5 text-right">Actions</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100">
                                <?php if (!empty($allStudents)): ?>
                                    <?php foreach ($allStudents as $i => $s): 
                                        $sStatus = $s['status'] ?: 'Pending';
                                        $statusClass = $sStatus === 'Enrolled' ? 'bg-green-100 text-green-800' : ($sStatus === 'Rejected' ? 'bg-red-100 text-red-800' : 'bg-yellow-100 text-yellow-800');
                                    ?>
                                        <tr class="hover:bg-gray-50 student-row" data-status="<?= htmlspecialchars($sStatus) ?>">
                                            <td class="p-3.5 font-mono text-xs text-gray-400"><?= $i + 1 ?></td>
                                            <td class="p-3.5">
                                                <div class="font-bold text-gray-900 search-target"><?= htmlspecialchars($s['full_name']) ?></div>
                                                <div class="text-xs text-gray-500"><?= htmlspecialchars($s['gender'] ?? '') ?> · <?= htmlspecialchars($s['nationality'] ?? 'Ugandan') ?></div>
                                            </td>
                                            <td class="p-3.5">
                                                <span class="px-2.5 py-1 rounded bg-gray-100 text-gray-800 font-bold text-xs">
                                                    <?= htmlspecialchars($s['class_level']) ?> · <?= htmlspecialchars($s['stream']) ?>
                                                </span>
                                            </td>
                                            <td class="p-3.5 font-mono text-xs text-amber-700 font-bold search-target"><?= htmlspecialchars($s['lin_number']) ?></td>
                                            <td class="p-3.5">
                                                <div class="text-sm font-medium text-gray-900 search-target"><?= htmlspecialchars($s['guardian_name']) ?></div>
                                                <div class="text-xs text-gray-500 search-target"><?= htmlspecialchars($s['guardian_phone']) ?></div>
                                            </td>
                                            <td class="p-3.5">
                                                <span class="text-xs font-bold px-2.5 py-1 rounded-full uppercase <?= $statusClass ?>">
                                                    <?= htmlspecialchars($sStatus) ?>
                                                </span>
                                            </td>
                                            <td class="p-3.5 text-xs text-gray-600"><?= !empty($s['last_login']) ? format_thamani_date($s['last_login'], 'd M Y, h:i A') : 'Never' ?></td>
                                            <td class="p-3.5 text-right whitespace-nowrap">
                                                <button onclick='showStudentModal(<?= json_encode($s, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_HEX_TAG) ?>)'
                                                        class="inline-flex items-center gap-1.5 px-3.5 py-1.5 bg-gray-900 text-amber-400 font-bold rounded-xl text-xs hover:bg-gray-800 transition-colors shadow-sm">
                                                    <i data-lucide="eye" class="w-3.5 h-3.5"></i> Full Profile
                                                </button>
                                                <form action="delete_item.php" method="post" class="inline ml-1" onsubmit="return confirm('Are you sure you want to delete student record for <?= htmlspecialchars(addslashes($s['full_name'])) ?>?');">
                                                    <input type="hidden" name="type" value="student">
                                                    <input type="hidden" name="id" value="<?= (int)$s['id'] ?>">
                                                    <input type="hidden" name="redirect_to" value="admin_dashboard.php?tab=tab-admin-enrollment#tab-admin-enrollment">
                                                    <button type="submit" class="inline-flex items-center gap-1 px-3 py-1.5 bg-red-600 text-white font-bold rounded-xl text-xs hover:bg-red-700 transition-colors shadow-sm">
                                                        <i data-lucide="trash-2" class="w-3.5 h-3.5"></i> Delete
                                                    </button>
                                                </form>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <tr><td colspan="8" class="p-12 text-center text-gray-500 text-sm">No student enrollments registered yet.</td></tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            <div id="tab-admin-student-profiles" class="admin-tab-content <?= $activeAdminTab === 'tab-admin-student-profiles' ? '' : 'hidden' ?> space-y-6">
                <div class="bg-white p-6 rounded-2xl shadow-sm border border-gray-100">
                    <div class="mb-6 border-b border-gray-100 pb-4">
                        <h3 class="text-xl font-black text-gray-900 flex items-center gap-2">
                            <i data-lucide="contact-round" class="w-6 h-6 text-amber-600"></i> Enrolled Student Profiles
                        </h3>
                        <p class="text-xs text-gray-500 mt-1">Review and edit enrolled student details, and add or replace profile pictures. Details are grouped for easier reading.</p>
                    </div>
                    <?php if (!$profileStudentsRes): ?>
                        <p class="rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">Student profiles could not be loaded. Please refresh or contact ICT.</p>
                    <?php elseif (empty($profileStudents)): ?>
                        <p class="rounded-xl border border-dashed border-gray-200 px-4 py-8 text-center text-sm text-gray-500">There are no enrolled students to display.</p>
                    <?php else: ?>
                        <div class="grid grid-cols-1 gap-6">
                            <?php foreach ($profileStudents as $profileStudent): ?>
                                <?php
                                    $profileSections = [
                                        'Personal information' => [
                                            'Date of birth' => $profileStudent['date_of_birth'] ?? '',
                                            'Gender' => $profileStudent['gender'] ?? '',
                                            'Nationality' => $profileStudent['nationality'] ?? '',
                                            'Previous school' => $profileStudent['previous_school'] ?? '',
                                        ],
                                        'Class placement' => [
                                            'Class' => $profileStudent['class_level'] ?? '',
                                            'Stream' => $profileStudent['stream'] ?? '',
                                            'Optional subject' => $profileStudent['optional_subject'] ?? '',
                                            'Desired combination' => $profileStudent['desired_combination'] ?? '',
                                        ],
                                        'Parent / guardian' => [
                                            'Name' => $profileStudent['guardian_name'] ?? '',
                                            'Relationship' => $profileStudent['guardian_relationship'] ?? '',
                                            'Phone' => $profileStudent['guardian_phone'] ?? '',
                                            'Email' => $profileStudent['guardian_email'] ?? '',
                                            'Address' => $profileStudent['guardian_address'] ?? '',
                                            'Occupation' => $profileStudent['guardian_occupation'] ?? '',
                                        ],
                                        'Emergency & medical' => [
                                            'Emergency contact' => $profileStudent['emergency_name'] ?? '',
                                            'Emergency phone' => $profileStudent['emergency_phone'] ?? '',
                                            'Medical notes' => $profileStudent['medical_notes'] ?? '',
                                            'Registered' => $profileStudent['registered_at'] ?? '',
                                        ],
                                    ];
                                ?>
                                <article class="overflow-hidden rounded-2xl border border-gray-200 bg-white shadow-sm">
                                    <div class="flex flex-col gap-4 border-b border-gray-100 bg-gray-50/80 p-5 sm:flex-row sm:items-center sm:justify-between">
                                        <div class="flex min-w-0 items-center gap-4">
                                            <?php if (!empty($profileStudent['profile_image_path'])): ?>
                                                <img src="<?= htmlspecialchars((string)$profileStudent['profile_image_path'], ENT_QUOTES, 'UTF-8') ?>" alt="Profile of <?= htmlspecialchars((string)$profileStudent['full_name'], ENT_QUOTES, 'UTF-8') ?>" class="student-profile-avatar h-16 w-16 rounded-full border border-gray-200 object-cover">
                                            <?php else: ?>
                                                <div class="student-profile-avatar flex h-16 w-16 shrink-0 items-center justify-center rounded-full bg-gray-200 text-gray-500"><i data-lucide="user-round" class="h-7 w-7"></i></div>
                                            <?php endif; ?>
                                            <div class="min-w-0">
                                                <div class="flex flex-wrap items-center gap-2">
                                                    <h4 class="truncate text-lg font-black text-gray-900"><?= htmlspecialchars((string)$profileStudent['full_name'], ENT_QUOTES, 'UTF-8') ?></h4>
                                                    <span class="rounded-full bg-green-100 px-2.5 py-1 text-[10px] font-extrabold uppercase tracking-wide text-green-800">Enrolled</span>
                                                </div>
                                                <div class="mt-2 flex flex-wrap gap-x-5 gap-y-1 text-xs text-gray-600">
                                                    <span><strong class="font-bold text-gray-800"><?= htmlspecialchars((string)($profileStudent['class_level'] ?? '—'), ENT_QUOTES, 'UTF-8') ?> / <?= htmlspecialchars((string)($profileStudent['stream'] ?? '—'), ENT_QUOTES, 'UTF-8') ?></strong></span>
                                                    <span>Index number: <strong class="font-mono text-gray-900"><?= htmlspecialchars((string)($profileStudent['lin_number'] ?? '—'), ENT_QUOTES, 'UTF-8') ?></strong></span>
                                                    <span>Guardian: <strong class="text-gray-900"><?= htmlspecialchars((string)($profileStudent['guardian_phone'] ?? 'Not provided'), ENT_QUOTES, 'UTF-8') ?></strong></span>
                                                </div>
                                            </div>
                                        </div>
                                        <?php if (admin_has_permission('profiles')): ?>
                                            <button type="button" onclick="openStudentProfileEditor(this)" data-student="<?= htmlspecialchars(json_encode($profileStudent, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE), ENT_QUOTES, 'UTF-8') ?>" class="inline-flex shrink-0 items-center justify-center gap-2 rounded-xl bg-gray-900 px-4 py-2.5 text-xs font-bold text-white shadow-sm transition hover:bg-gray-700">
                                                <i data-lucide="pencil" class="h-4 w-4 text-amber-400"></i> Edit profile
                                            </button>
                                        <?php endif; ?>
                                    </div>
                                    <div class="grid grid-cols-1 gap-4 p-5 lg:grid-cols-2">
                                        <?php foreach ($profileSections as $sectionTitle => $profileFields): ?>
                                            <section class="rounded-xl border border-gray-100 bg-gray-50/70 p-4">
                                                <h5 class="mb-4 flex items-center gap-2 text-xs font-extrabold uppercase tracking-wider text-green-900">
                                                    <i data-lucide="circle-user-round" class="h-4 w-4 text-amber-600"></i>
                                                    <?= htmlspecialchars($sectionTitle, ENT_QUOTES, 'UTF-8') ?>
                                                </h5>
                                                <dl class="grid grid-cols-1 gap-x-5 gap-y-4 sm:grid-cols-2">
                                                    <?php foreach ($profileFields as $fieldLabel => $fieldValue): ?>
                                                        <div class="<?= in_array($fieldLabel, ['Address', 'Medical notes'], true) ? 'sm:col-span-2' : '' ?>">
                                                            <dt class="text-[10px] font-bold uppercase tracking-wide text-gray-500"><?= htmlspecialchars($fieldLabel, ENT_QUOTES, 'UTF-8') ?></dt>
                                                            <dd class="mt-1 break-words text-sm font-medium text-gray-900 whitespace-pre-wrap"><?= htmlspecialchars((string)($fieldValue !== '' ? $fieldValue : 'Not provided'), ENT_QUOTES, 'UTF-8') ?></dd>
                                                        </div>
                                                    <?php endforeach; ?>
                                                </dl>
                                            </section>
                                        <?php endforeach; ?>
                                    </div>
                                    <div class="flex flex-col gap-3 border-t border-gray-100 bg-white p-5 sm:flex-row sm:items-end sm:justify-between">
                                        <div>
                                            <p class="text-xs font-bold text-gray-800">Profile picture</p>
                                            <p class="mt-1 text-[11px] text-gray-500">JPEG, PNG, or WebP up to 5 MB. The image is resized before saving.</p>
                                        </div>
                                        <form action="admin_upload_student_profile.php" method="post" enctype="multipart/form-data" class="student-profile-picture-form flex flex-wrap items-center gap-2">
                                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($studentProfilesCsrfToken, ENT_QUOTES, 'UTF-8') ?>">
                                            <input type="hidden" name="student_id" value="<?= (int)$profileStudent['id'] ?>">
                                            <input type="file" name="profile_picture" accept="image/jpeg,image/png,image/webp" required class="max-w-full text-xs file:mr-2 file:rounded-lg file:border-0 file:bg-gray-100 file:px-3 file:py-2 file:text-xs file:font-bold">
                                            <button type="submit" class="inline-flex items-center gap-1.5 rounded-lg bg-green-800 px-4 py-2.5 text-xs font-bold text-white hover:bg-green-900">
                                                <i data-lucide="save" class="h-3.5 w-3.5"></i> Save picture
                                            </button>
                                        </form>
                                    </div>
                                </article>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>
            </div>

            <?php if (admin_has_permission('profiles')): ?>
                <div id="modal-edit-student-profile" class="fixed inset-0 z-50 hidden flex items-center justify-center overflow-hidden bg-black/70 p-3 backdrop-blur-sm sm:p-6">
                    <div class="my-auto flex max-h-[94vh] w-full max-w-5xl flex-col overflow-hidden rounded-2xl border border-gray-200 bg-white shadow-2xl">
                        <div class="flex shrink-0 items-center justify-between border-b border-gray-100 px-5 py-4 sm:px-7">
                            <div>
                                <h3 class="text-lg font-black text-gray-900">Edit student profile</h3>
                                <p class="mt-1 text-xs text-gray-500">Update student, placement, guardian, and emergency details.</p>
                            </div>
                            <button type="button" onclick="closeModal('modal-edit-student-profile')" aria-label="Close edit profile" class="rounded-lg p-2 text-gray-500 hover:bg-gray-100"><i data-lucide="x" class="h-5 w-5"></i></button>
                        </div>
                        <form id="student-profile-edit-form" action="admin_edit_student_profile.php" method="post" class="min-h-0 flex-grow overflow-y-auto">
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($studentProfilesCsrfToken, ENT_QUOTES, 'UTF-8') ?>">
                            <input type="hidden" name="student_id" value="">
                            <div class="grid grid-cols-1 gap-6 p-5 sm:grid-cols-2 sm:p-7 xl:grid-cols-3">
                                <section class="space-y-4">
                                    <h4 class="border-b border-gray-100 pb-2 text-xs font-extrabold uppercase tracking-wide text-amber-700">Student details</h4>
                                    <label class="block text-xs font-bold text-gray-700">Full name<input name="full_name" required maxlength="150" class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2.5 text-sm"></label>
                                    <label class="block text-xs font-bold text-gray-700">Date of birth<input type="date" name="date_of_birth" class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2.5 text-sm"></label>
                                    <label class="block text-xs font-bold text-gray-700">Gender<select name="gender" class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2.5 text-sm"><option value="">Not provided</option><option>Male</option><option>Female</option></select></label>
                                    <label class="block text-xs font-bold text-gray-700">Nationality<input name="nationality" maxlength="100" class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2.5 text-sm"></label>
                                    <label class="block text-xs font-bold text-gray-700">Index number<input name="lin_number" required maxlength="30" class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2.5 text-sm"></label>
                                    <label class="block text-xs font-bold text-gray-700">Previous school<input name="previous_school" maxlength="150" class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2.5 text-sm"></label>
                                </section>
                                <section class="space-y-4">
                                    <h4 class="border-b border-gray-100 pb-2 text-xs font-extrabold uppercase tracking-wide text-amber-700">Class placement</h4>
                                    <label class="block text-xs font-bold text-gray-700">Class<select name="class_level" required class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2.5 text-sm"><?php foreach (['Senior 1', 'Senior 2', 'Senior 3', 'Senior 4', 'Senior 5', 'Senior 6'] as $classOption): ?><option value="<?= htmlspecialchars($classOption, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($classOption, ENT_QUOTES, 'UTF-8') ?></option><?php endforeach; ?></select></label>
                                    <label class="block text-xs font-bold text-gray-700">Stream<input name="stream" maxlength="50" class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2.5 text-sm"></label>
                                    <label class="block text-xs font-bold text-gray-700">Optional subject<input name="optional_subject" maxlength="100" class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2.5 text-sm"></label>
                                    <label class="block text-xs font-bold text-gray-700">Desired combination<input name="desired_combination" maxlength="255" class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2.5 text-sm"></label>
                                </section>
                                <section class="space-y-4">
                                    <h4 class="border-b border-gray-100 pb-2 text-xs font-extrabold uppercase tracking-wide text-amber-700">Parent / guardian</h4>
                                    <label class="block text-xs font-bold text-gray-700">Name<input name="guardian_name" required maxlength="150" class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2.5 text-sm"></label>
                                    <label class="block text-xs font-bold text-gray-700">Relationship<select name="guardian_relationship" required class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2.5 text-sm"><option value="">Select relationship</option><?php foreach (['Father', 'Mother', 'Uncle', 'Aunt', 'Sibling', 'Guardian', 'Other'] as $relationshipOption): ?><option value="<?= htmlspecialchars($relationshipOption, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($relationshipOption, ENT_QUOTES, 'UTF-8') ?></option><?php endforeach; ?></select></label>
                                    <label class="block text-xs font-bold text-gray-700">Phone<input name="guardian_phone" required maxlength="50" class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2.5 text-sm"></label>
                                    <label class="block text-xs font-bold text-gray-700">Email<input type="email" name="guardian_email" maxlength="255" class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2.5 text-sm"></label>
                                    <label class="block text-xs font-bold text-gray-700">Address<textarea name="guardian_address" maxlength="1000" rows="2" class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2.5 text-sm"></textarea></label>
                                    <label class="block text-xs font-bold text-gray-700">Occupation<input name="guardian_occupation" maxlength="100" class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2.5 text-sm"></label>
                                </section>
                                <section class="space-y-4 sm:col-span-2 xl:col-span-3">
                                    <h4 class="border-b border-gray-100 pb-2 text-xs font-extrabold uppercase tracking-wide text-amber-700">Emergency &amp; medical</h4>
                                    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                                        <label class="block text-xs font-bold text-gray-700">Emergency contact name<input name="emergency_name" maxlength="150" class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2.5 text-sm"></label>
                                        <label class="block text-xs font-bold text-gray-700">Emergency phone<input name="emergency_phone" maxlength="50" class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2.5 text-sm"></label>
                                        <label class="block text-xs font-bold text-gray-700 sm:col-span-2">Medical notes<textarea name="medical_notes" maxlength="5000" rows="3" class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2.5 text-sm"></textarea></label>
                                    </div>
                                </section>
                            </div>
                            <div class="flex shrink-0 flex-wrap justify-end gap-2 border-t border-gray-100 bg-gray-50 px-5 py-4 sm:px-7">
                                <button type="button" onclick="closeModal('modal-edit-student-profile')" class="rounded-xl border border-gray-300 px-4 py-2.5 text-xs font-bold text-gray-700 hover:bg-white">Cancel</button>
                                <button type="submit" class="inline-flex items-center gap-2 rounded-xl bg-green-800 px-5 py-2.5 text-xs font-bold text-white hover:bg-green-900"><i data-lucide="save" class="h-4 w-4"></i> Save profile</button>
                            </div>
                        </form>
                    </div>
                </div>
            <?php endif; ?>

            <!-- TAB: SCHOOL FEES & BANK API INTEGRATION -->
            <div id="tab-admin-fees" class="admin-tab-content <?= $activeAdminTab === 'tab-admin-fees' ? '' : 'hidden' ?> space-y-6">
                
                <!-- 1. Top Section: Bank API Integration Hub -->
                <div class="bg-gradient-to-r from-gray-950 via-slate-900 to-gray-950 text-white p-6 rounded-3xl shadow-xl border-b-4 border-amber-500">
                    <div class="flex flex-wrap justify-between items-center gap-4 mb-6">
                        <div>
                            <span class="bg-amber-500 text-gray-950 px-3 py-0.5 rounded-full text-xs font-black uppercase tracking-wider inline-block mb-1 shadow-sm">Direct Bank API Telemetry Engine</span>
                            <h3 class="text-2xl font-black text-white flex items-center gap-2">
                                <i data-lucide="landmark" class="w-7 h-7 text-amber-400"></i> Bank API Live Telemetry & Fee Ledger
                            </h3>
                            <p class="text-xs text-gray-300 mt-1">Read-only real-time feed connected to Ugandan bank APIs (Centenary, Stanbic, Equity, MTN MoMo, Airtel). All student fee deposits, paid amounts, and balances update automatically from bank transactions.</p>
                        </div>
                        <div class="flex items-center gap-2 flex-wrap">
                            <button type="button" onclick="openAddBankModal();" class="px-4 py-2.5 bg-emerald-600 hover:bg-emerald-500 text-white font-black rounded-xl text-xs flex items-center gap-1.5 shadow-md transition-all hover:scale-105">
                                <i data-lucide="plus-circle" class="w-4 h-4"></i> Add Bank / Webhook
                            </button>

                            <?php if ($classFeesLocked): ?>
                                <span class="px-3.5 py-2.5 bg-emerald-500/20 text-emerald-300 border border-emerald-500/40 font-extrabold rounded-xl text-xs flex items-center gap-1.5 shadow-sm">
                                    <i data-lucide="lock" class="w-4 h-4 text-emerald-400"></i> Class Fees Locked
                                </span>
                                <form action="admin_fees_actions.php" method="post" class="inline">
                                    <input type="hidden" name="action" value="unlock_fees_structure">
                                    <button type="submit" class="px-3.5 py-2.5 bg-gray-800 hover:bg-gray-700 text-amber-300 font-bold rounded-xl text-xs flex items-center gap-1.5 shadow border border-gray-700 transition-all">
                                        <i data-lucide="unlock" class="w-4 h-4"></i> Unlock Fees
                                    </button>
                                </form>
                            <?php else: ?>
                                <span class="px-3.5 py-2.5 bg-amber-500/20 text-amber-300 border border-amber-500/40 font-extrabold rounded-xl text-xs flex items-center gap-1.5 shadow-sm">
                                    <i data-lucide="unlock" class="w-4 h-4 text-amber-400"></i> Fee Structure Unlocked
                                </span>
                                <form action="admin_fees_actions.php" method="post" class="inline" onsubmit="return confirm('Lock in class fees for all classes? When locked, class fee rates become read-only to preserve financial auditing integrity.');">
                                    <input type="hidden" name="action" value="lock_fees_structure">
                                    <button type="submit" class="px-4 py-2.5 bg-emerald-600 hover:bg-emerald-500 text-white font-extrabold rounded-xl text-xs flex items-center gap-1.5 shadow transition-all">
                                        <i data-lucide="lock" class="w-4 h-4"></i> Lock In Class Fees
                                    </button>
                                </form>
                            <?php endif; ?>

                            <form action="admin_fees_actions.php" method="post" class="inline">
                                <input type="hidden" name="action" value="pull_all_bank_feeds">
                                <button type="submit" class="px-4 py-2.5 bg-gradient-to-r from-amber-500 to-amber-400 text-gray-950 font-black rounded-xl text-xs text-white hover:from-amber-400 hover:to-amber-300 shadow-md flex items-center gap-1.5 transition-all hover:scale-[1.02]">
                                    <i data-lucide="download-cloud" class="w-4 h-4"></i> Pull &amp; Reconcile Everything From Bank Feeds
                                </button>
                            </form>
                        </div>
                    </div>

                    <!-- Connected Bank API & Webhook Cards Grid -->
                    <div class="grid grid-cols-1 sm:grid-cols-2 md:grid-cols-3 lg:grid-cols-6 gap-4">
                        <?php 
                        $bankStyleMap = [
                            'SCHOOLPAY' => ['bg' => 'bg-purple-950/80 border-purple-500/50', 'text' => 'text-purple-400', 'badge' => 'bg-purple-500/20 text-purple-300'],
                            'CENTENARY' => ['bg' => 'bg-emerald-950/80 border-emerald-500/50', 'text' => 'text-emerald-400', 'badge' => 'bg-emerald-500/20 text-emerald-300'],
                            'STANBIC'   => ['bg' => 'bg-blue-950/80 border-blue-500/50', 'text' => 'text-blue-400', 'badge' => 'bg-blue-500/20 text-blue-300'],
                            'EQUITY'    => ['bg' => 'bg-red-950/80 border-red-500/50', 'text' => 'text-red-400', 'badge' => 'bg-red-500/20 text-red-300'],
                            'MTN_MOMO'  => ['bg' => 'bg-yellow-950/80 border-yellow-500/50', 'text' => 'text-yellow-400', 'badge' => 'bg-yellow-500/20 text-yellow-300'],
                            'AIRTEL_MONEY' => ['bg' => 'bg-rose-950/80 border-rose-500/50', 'text' => 'text-rose-400', 'badge' => 'bg-rose-500/20 text-rose-300'],
                        ];
                        ?>
                        <?php foreach ($allBankIntegrations as $bk): ?>
                            <?php 
                                $code = $bk['bank_code'];
                                $style = $bankStyleMap[$code] ?? ['bg' => 'bg-slate-900/90 border-slate-700', 'text' => 'text-amber-400', 'badge' => 'bg-slate-800 text-amber-300'];
                                $isActive = (int)$bk['is_active'] === 1;
                                $whUrl = !empty($bk['webhook_url']) ? $bk['webhook_url'] : bank_api_default_webhook_url($code);
                                $bkSafe = $bk;
                                $bkSafe['secret_key'] = '';
                                $bkSafe['webhook_secret'] = '';
                                $bkSafe['has_secret'] = !empty($bk['secret_key']);
                                $bkSafe['has_webhook_secret'] = !empty($bk['webhook_secret']);
                                $bkSafe['default_webhook_url'] = bank_api_default_webhook_url($code);
                            ?>
                            <div class="rounded-2xl p-4 border <?= $style['bg'] ?> flex flex-col justify-between space-y-3 relative shadow-md">
                                <div>
                                    <div class="flex items-center justify-between gap-1 mb-2">
                                        <span class="text-[10px] font-black uppercase px-2 py-0.5 rounded-md <?= $style['badge'] ?>">
                                            <?= htmlspecialchars($bk['bank_code']) ?>
                                        </span>
                                        <span class="inline-flex items-center gap-1 text-[10px] font-bold shrink-0 <?= $isActive ? 'text-emerald-400' : 'text-gray-400' ?>">
                                            <span class="w-2 h-2 rounded-full <?= $isActive ? 'bg-emerald-400 animate-pulse' : 'bg-gray-500' ?>"></span>
                                            <?= $isActive ? strtoupper($bk['environment']) : 'OFF' ?>
                                        </span>
                                    </div>
                                    <h4 class="font-extrabold text-xs text-white truncate" title="<?= htmlspecialchars($bk['bank_name']) ?>"><?= htmlspecialchars($bk['bank_name']) ?></h4>
                                    <div class="text-[11px] font-mono text-gray-300 mt-1 truncate">Acc: <strong><?= htmlspecialchars($bk['account_number'] ?: '—') ?></strong></div>

                                    <!-- Webhook Callback URL Box -->
                                    <div class="mt-2.5 bg-black/50 p-2 rounded-xl border border-white/10 text-[10px] font-mono text-amber-300 flex items-center justify-between gap-1 overflow-hidden">
                                        <span class="truncate" title="<?= htmlspecialchars($whUrl) ?>">🔗 <?= htmlspecialchars($whUrl) ?></span>
                                        <button type="button" onclick="navigator.clipboard.writeText('<?= htmlspecialchars($whUrl, ENT_QUOTES) ?>'); alert('Webhook URL for <?= htmlspecialchars($bk['bank_code'], ENT_QUOTES) ?> copied to clipboard!');" class="text-amber-400 hover:text-white shrink-0 p-1 rounded hover:bg-white/10" title="Copy Webhook URL">
                                            <i data-lucide="copy" class="w-3.5 h-3.5"></i>
                                        </button>
                                    </div>
                                </div>

                                <div class="pt-3 border-t border-white/10 space-y-2">
                                    <div class="text-[10px] text-gray-400 flex justify-between">
                                        <span>Last Sync:</span>
                                        <span class="font-mono text-gray-300 truncate"><?= !empty($bk['last_sync_at']) ? format_thamani_date($bk['last_sync_at'], 'H:i, d M') : 'Never' ?></span>
                                    </div>

                                    <div class="flex items-center gap-1 pt-1 flex-wrap">
                                        <button type="button" onclick="openConfigureBankModal(<?= htmlspecialchars(json_encode($bkSafe), ENT_QUOTES, 'UTF-8') ?>);" class="flex-grow py-1.5 px-2 bg-white/10 hover:bg-white/20 text-white rounded-lg text-[11px] font-bold text-center transition-colors">
                                            ⚙️ Edit
                                        </button>

                                        <button type="button" onclick="testBankApiConnection('<?= htmlspecialchars($bk['bank_code'], ENT_QUOTES) ?>', this);" class="px-2 py-1.5 rounded-lg text-[11px] font-bold bg-sky-500/20 text-sky-300 border border-sky-500/30 hover:bg-sky-500/40" title="Test Live Bank API Connection">
                                            Ping
                                        </button>

                                        <form action="admin_fees_actions.php" method="post" class="inline">
                                            <input type="hidden" name="action" value="sync_bank_api">
                                            <input type="hidden" name="bank_code" value="<?= htmlspecialchars($bk['bank_code']) ?>">
                                            <button type="submit" class="px-2 py-1.5 rounded-lg text-[11px] font-bold bg-amber-500/20 text-amber-300 border border-amber-500/30 hover:bg-amber-500/40" title="Sync Payments From This Bank API">
                                                Sync
                                            </button>
                                        </form>

                                        <form action="admin_fees_actions.php" method="post" class="inline">
                                            <input type="hidden" name="action" value="toggle_bank_status">
                                            <input type="hidden" name="bank_code" value="<?= htmlspecialchars($bk['bank_code']) ?>">
                                            <input type="hidden" name="status" value="<?= $isActive ? 0 : 1 ?>">
                                            <button type="submit" class="px-2 py-1.5 rounded-lg text-[11px] font-bold border <?= $isActive ? 'bg-emerald-500/20 text-emerald-300 border-emerald-500/30 hover:bg-emerald-500/40' : 'bg-red-500/20 text-red-300 border-red-500/30 hover:bg-red-500/40' ?>" title="<?= $isActive ? 'Deactivate Bank API' : 'Activate Bank API' ?>">
                                                <?= $isActive ? 'ON' : 'OFF' ?>
                                            </button>
                                        </form>

                                        <form action="admin_fees_actions.php" method="post" class="inline" onsubmit="return confirm('Are you sure you want to DELETE bank integration <?= htmlspecialchars($bk['bank_code']) ?>?');">
                                            <input type="hidden" name="action" value="delete_bank_integration">
                                            <input type="hidden" name="bank_code" value="<?= htmlspecialchars($bk['bank_code']) ?>">
                                            <button type="submit" class="p-1.5 rounded-lg text-[11px] font-bold bg-rose-500/20 text-rose-300 border border-rose-500/30 hover:bg-rose-500/40" title="Delete Bank Integration">
                                                <i data-lucide="trash-2" class="w-3.5 h-3.5"></i>
                                            </button>
                                        </form>
                                    </div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>

                <!-- 2. Real-time Fee Collection Summary KPI Cards -->
                <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-5">
                    <div class="bg-white p-5 rounded-2xl border border-gray-200/80 shadow-sm flex flex-col justify-between">
                        <div class="flex items-center justify-between mb-3">
                            <span class="text-xs font-extrabold text-gray-400 uppercase tracking-wider">Total Expected Fees</span>
                            <div class="w-9 h-9 rounded-xl bg-amber-100 text-amber-700 flex items-center justify-center font-bold text-xs">UGX</div>
                        </div>
                        <div class="text-2xl font-black text-gray-900 font-mono">UGX <?= number_format($totalExpectedFees) ?></div>
                        <div class="text-xs text-gray-500 mt-2">Term III 2026 Total Ledger</div>
                    </div>

                    <div class="bg-white p-5 rounded-2xl border border-emerald-200 shadow-sm bg-emerald-50/20 flex flex-col justify-between">
                        <div class="flex items-center justify-between mb-3">
                            <span class="text-xs font-extrabold text-emerald-800 uppercase tracking-wider">Collected via Banks</span>
                            <div class="w-9 h-9 rounded-xl bg-emerald-100 text-emerald-700 flex items-center justify-center">
                                <i data-lucide="check-circle-2" class="w-5 h-5"></i>
                            </div>
                        </div>
                        <div class="text-2xl font-black text-emerald-700 font-mono">UGX <?= number_format($totalCollectedFees) ?></div>
                        <div class="text-xs text-emerald-800 font-bold mt-2 flex items-center gap-1">
                            <?php $collRate = $totalExpectedFees > 0 ? round(($totalCollectedFees / $totalExpectedFees) * 100, 1) : 0; ?>
                            <span><?= $collRate ?>% Collection Rate</span>
                        </div>
                    </div>

                    <div class="bg-white p-5 rounded-2xl border border-rose-200 shadow-sm bg-rose-50/20 flex flex-col justify-between">
                        <div class="flex items-center justify-between mb-3">
                            <span class="text-xs font-extrabold text-rose-800 uppercase tracking-wider">Outstanding Balance</span>
                            <div class="w-9 h-9 rounded-xl bg-rose-100 text-rose-700 flex items-center justify-center">
                                <i data-lucide="alert-circle" class="w-5 h-5"></i>
                            </div>
                        </div>
                        <div class="text-2xl font-black text-rose-700 font-mono">UGX <?= number_format($totalOutstandingFees) ?></div>
                        <div class="text-xs text-rose-800 font-bold mt-2"><?= $unpaidCount ?> Unpaid / Overdue Students</div>
                    </div>

                    <div class="bg-white p-5 rounded-2xl border border-gray-200/80 shadow-sm flex flex-col justify-between">
                        <div class="flex items-center justify-between mb-3">
                            <span class="text-xs font-extrabold text-gray-400 uppercase tracking-wider">Payment Status Breakdown</span>
                            <div class="w-9 h-9 rounded-xl bg-blue-100 text-blue-700 flex items-center justify-center">
                                <i data-lucide="pie-chart" class="w-5 h-5"></i>
                            </div>
                        </div>
                        <div class="flex items-center gap-2 font-mono text-sm font-black">
                            <span class="px-2 py-1 rounded bg-emerald-100 text-emerald-800" title="Fully Paid"><?= $fullyPaidCount ?> Paid</span>
                            <span class="px-2 py-1 rounded bg-amber-100 text-amber-800" title="Partial Payment"><?= $partialPaidCount ?> Partial</span>
                            <span class="px-2 py-1 rounded bg-rose-100 text-rose-800" title="Unpaid"><?= $unpaidCount ?> Unpaid</span>
                        </div>
                        <div class="w-full bg-gray-200 h-2 rounded-full overflow-hidden mt-3 flex">
                            <?php $totalSt = max(1, count($allStudentFeeAccounts)); ?>
                            <div class="bg-emerald-500 h-full" style="width: <?= round(($fullyPaidCount/$totalSt)*100) ?>%"></div>
                            <div class="bg-amber-500 h-full" style="width: <?= round(($partialPaidCount/$totalSt)*100) ?>%"></div>
                            <div class="bg-rose-500 h-full" style="width: <?= round(($unpaidCount/$totalSt)*100) ?>%"></div>
                        </div>
                    </div>
                </div>

                <!-- 3. Class Fee Setter & Rates Grid Section -->
                <div class="bg-white p-6 rounded-3xl shadow-sm border border-gray-200/80 space-y-5">
                    <div class="flex flex-wrap items-center justify-between pb-4 border-b border-gray-200 gap-4">
                        <div class="flex items-center gap-3">
                            <div class="w-10 h-10 rounded-xl bg-amber-100 text-amber-700 flex items-center justify-center shrink-0">
                                <i data-lucide="sliders" class="w-5 h-5"></i>
                            </div>
                            <div>
                                <h4 class="font-black text-gray-900 text-lg">Set Class Fee Rates Overview &amp; Adjuster</h4>
                                <p class="text-xs text-gray-500 mt-0.5">Configure default term fees per class level (S1 to S6). Fee changes apply uniformly across all students in that class level.</p>
                            </div>
                        </div>
                        <div class="flex items-center gap-2.5">
                            <button type="button" onclick="openModal('modal-annual-class-transition');" class="px-4 py-2 bg-gradient-to-r from-purple-700 to-indigo-800 hover:from-purple-600 hover:to-indigo-700 text-white font-extrabold rounded-xl text-xs flex items-center gap-2 shadow-md transition-all hover:scale-[1.02]">
                                <i data-lucide="arrow-up-circle" class="w-4 h-4 text-purple-300"></i> Annual Class Transition &amp; Promotion
                            </button>

                            <?php if ($classFeesLocked): ?>
                                <span class="px-3.5 py-2 bg-emerald-100 text-emerald-900 border border-emerald-300 font-extrabold rounded-xl text-xs flex items-center gap-1.5 shadow-xs">
                                    <i data-lucide="lock" class="w-4 h-4 text-emerald-700"></i> Fee Rates Locked
                                </span>
                            <?php else: ?>
                                <span class="px-3.5 py-2 bg-amber-100 text-amber-900 border border-amber-300 font-extrabold rounded-xl text-xs flex items-center gap-1.5 shadow-xs">
                                    <i data-lucide="edit-3" class="w-4 h-4 text-amber-700"></i> Fee Rates Unlocked
                                </span>
                            <?php endif; ?>
                        </div>
                    </div>

                    <!-- 6 Class Level Cards Responsive Grid -->
                    <div class="grid grid-cols-1 sm:grid-cols-2 md:grid-cols-3 lg:grid-cols-6 gap-4">
                        <?php foreach ($feesClasses as $cVal => $cLbl): ?>
                            <?php 
                                $currentFee = $allClassFeeRates[$cVal] ?? (str_contains($cVal, 'Senior 5') || str_contains($cVal, 'Senior 6') ? 950000.0 : 850000.0);
                                $stCount = $classStudentCounts[$cVal] ?? 0;
                                $projectedRev = $currentFee * $stCount;
                            ?>
                            <div class="rounded-2xl p-4 border border-gray-200 bg-white hover:border-amber-400 hover:shadow-md transition-all flex flex-col justify-between space-y-3">
                                <div>
                                    <div class="flex items-center justify-between gap-1 mb-2">
                                        <span class="text-xs font-black text-gray-900 uppercase tracking-wide truncate" title="<?= htmlspecialchars($cLbl) ?>"><?= htmlspecialchars($cLbl) ?></span>
                                        <span class="text-[10px] font-extrabold px-2 py-0.5 rounded-full bg-amber-100 text-amber-900 border border-amber-200/80 shrink-0 whitespace-nowrap">
                                            <?= $stCount ?> Enrolled
                                        </span>
                                    </div>
                                    <div class="text-lg font-black text-gray-900 font-mono tracking-tight">
                                        UGX <?= number_format($currentFee) ?>
                                    </div>
                                    <div class="text-[11px] font-medium text-gray-400">per student / term</div>

                                    <div class="mt-2.5 bg-slate-50 p-2 rounded-xl border border-slate-200/80 text-[11px] font-mono text-slate-600 flex justify-between items-center">
                                        <span>Projected:</span>
                                        <strong class="text-emerald-700 font-bold">UGX <?= number_format($projectedRev) ?></strong>
                                    </div>
                                </div>

                                <div class="pt-2.5 border-t border-gray-100">
                                    <?php if ($classFeesLocked): ?>
                                        <div class="w-full py-1.5 px-2.5 bg-emerald-50 text-emerald-800 rounded-xl text-[11px] font-bold text-center border border-emerald-200 flex items-center justify-center gap-1">
                                            <i data-lucide="lock" class="w-3.5 h-3.5 text-emerald-600"></i> Locked
                                        </div>
                                    <?php else: ?>
                                        <form action="admin_fees_actions.php" method="post" class="space-y-1.5">
                                            <input type="hidden" name="action" value="set_class_fee">
                                            <input type="hidden" name="class_level" value="<?= htmlspecialchars($cVal) ?>">
                                            <div class="relative">
                                                <span class="absolute left-2.5 top-1/2 -translate-y-1/2 text-[10px] font-bold text-gray-400 pointer-events-none">UGX</span>
                                                <input type="number" name="fee_amount" value="<?= (int)$currentFee ?>" min="0" step="10000" required class="w-full pl-9 pr-2 py-1.5 bg-gray-50 border border-gray-300 rounded-xl text-xs font-mono font-bold text-gray-900 focus:ring-2 focus:ring-amber-500 focus:outline-none">
                                            </div>
                                            <button type="submit" class="w-full py-1.5 bg-gray-900 hover:bg-gray-800 text-amber-400 font-extrabold rounded-xl text-xs shadow flex items-center justify-center gap-1.5 transition-colors">
                                                <i data-lucide="save" class="w-3.5 h-3.5"></i> Update Rate
                                            </button>
                                        </form>
                                    <?php endif; ?>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>

                    <!-- 4. Student Fee Ledger Table -->
                    <div>
                        <div class="flex flex-wrap justify-between items-center mb-4 gap-4 pb-3 border-b border-gray-100">
                            <div>
                                <h4 class="text-lg font-black text-gray-900 flex items-center gap-2">
                                    <i data-lucide="book-open-check" class="w-5 h-5 text-amber-600"></i> Student Fee Ledger & Bank Reconciliation
                                </h4>
                                <p class="text-xs text-gray-500 mt-1">Review student billing records, total fees expected, total paid via bank, and current balances.</p>
                            </div>

                            <div class="w-full bg-amber-50 border border-amber-200 text-amber-900 px-4 py-3 rounded-2xl text-xs font-semibold flex items-center gap-2 mb-2">
                                <i data-lucide="shield-alert" class="w-4.5 h-4.5 text-amber-600 shrink-0"></i>
                                <span><strong>Billing Policy:</strong> Individual student fee adjustments are disabled. School fees are assigned uniformly per class level (e.g. S1–S4 or S5–S6) to maintain billing consistency and bank statement reconciliation.</span>
                            </div>

                            <div id="bank-live-feedback" class="hidden w-full rounded-2xl border px-4 py-3 text-xs font-semibold"></div>

                            <div class="flex items-center gap-3 flex-wrap">
                                <button type="button" onclick="sendBulkFeeReminderSms(0, this);" class="px-3.5 py-2 bg-rose-700 hover:bg-rose-800 text-white font-bold rounded-xl text-xs flex items-center gap-1.5 shadow-sm transition-colors">
                                    <i data-lucide="message-square-text" class="w-3.5 h-3.5"></i> Send Unpaid Reminders (Ego SMS)
                                </button>
                                <!-- Filter Dropdown -->
                                <select id="fee-status-filter" onchange="filterFeeLedgerTable();" class="px-3.5 py-2 bg-gray-50 border border-gray-300 rounded-xl text-xs font-bold text-gray-800 focus:ring-2 focus:ring-amber-500">
                                    <option value="ALL">Filter: All Statuses</option>
                                    <option value="PAID">🟢 Fully Paid</option>
                                    <option value="PARTIAL">🟡 Partial Payment</option>
                                    <option value="UNPAID">🔴 Unpaid / Overdue</option>
                                </select>

                                <!-- Class Filter -->
                                <select id="fee-class-filter" onchange="filterFeeLedgerTable();" class="px-3.5 py-2 bg-gray-50 border border-gray-300 rounded-xl text-xs font-bold text-gray-800 focus:ring-2 focus:ring-amber-500">
                                    <option value="ALL">All Classes</option>
                                    <?php foreach ($feesClasses as $cVal => $cLbl): ?>
                                        <option value="<?= htmlspecialchars($cVal) ?>"><?= htmlspecialchars($cLbl) ?></option>
                                    <?php endforeach; ?>
                                </select>

                                <!-- Stream Filter -->
                                <select id="fee-stream-filter" onchange="filterFeeLedgerTable();" class="px-3.5 py-2 bg-gray-50 border border-gray-300 rounded-xl text-xs font-bold text-gray-800 focus:ring-2 focus:ring-amber-500">
                                    <option value="ALL">All Streams</option>
                                    <?php foreach ($systemStreamsList as $strmOpt): ?>
                                        <option value="<?= htmlspecialchars($strmOpt) ?>"><?= htmlspecialchars($strmOpt) ?></option>
                                    <?php endforeach; ?>
                                </select>

                                <!-- Search Input -->
                                <div class="relative">
                                    <i data-lucide="search" class="w-4 h-4 text-gray-400 absolute left-3 top-1/2 -translate-y-1/2"></i>
                                    <input type="text" id="search-fee-ledger" onkeyup="filterFeeLedgerTable();" placeholder="Search student or LIN..." class="pl-9 pr-4 py-2 border border-gray-300 rounded-xl text-xs focus:ring-2 focus:ring-amber-500 focus:outline-none w-56">
                                </div>
                            </div>
                        </div>

                        <div class="overflow-x-auto rounded-2xl border border-gray-200 shadow-sm">
                            <table class="w-full text-left text-xs border-collapse" id="table-fee-ledger">
                                <thead>
                                    <tr class="bg-gray-100 text-gray-700 font-extrabold uppercase tracking-wider text-[11px] border-b border-gray-200">
                                        <th class="p-3.5">#</th>
                                        <th class="p-3.5">Student Name</th>
                                        <th class="p-3.5">Class &amp; Stream</th>
                                        <th class="p-3.5">LIN / System PayCode</th>
                                        <th class="p-3.5 text-right">School Fee</th>
                                        <th class="p-3.5 text-right">Amount Paid</th>
                                        <th class="p-3.5 text-right">Outstanding Balance</th>
                                        <th class="p-3.5 text-center">Status</th>
                                        <th class="p-3.5 text-right">Live Bank / SMS</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-gray-200 font-medium">
                                    <?php if (!empty($allStudentFeeAccounts)): ?>
                                        <?php foreach ($allStudentFeeAccounts as $idx => $fa): ?>
                                            <?php 
                                                $cLvl = $fa['class_level'];
                                                $strmVal = $fa['stream'] ?: 'Stream A';
                                                $defF = (str_contains($cLvl, 'A-Level') || str_contains($cLvl, 'Senior 5') || str_contains($cLvl, 'Senior 6')) ? 950000.0 : 850000.0;
                                                $totFee = ($fa['total_fee'] !== null && (float)$fa['total_fee'] > 0) ? (float)$fa['total_fee'] : $defF;
                                                $paidAmt = (float)($fa['paid_amount'] ?? 0);
                                                $bal = max(0.0, $totFee - $paidAmt);
                                                $st = $bal <= 0 && $totFee > 0 ? 'PAID' : ($paidAmt > 0 ? 'PARTIAL' : 'UNPAID');

                                                $badgeStyle = $st === 'PAID' ? 'bg-emerald-100 text-emerald-900 border-emerald-300' : ($st === 'PARTIAL' ? 'bg-amber-100 text-amber-900 border-amber-300' : 'bg-rose-100 text-rose-900 border-rose-300');
                                            ?>
                                            <tr class="hover:bg-gray-50 transition-colors fee-ledger-row" data-status="<?= $st ?>" data-class="<?= htmlspecialchars($cLvl) ?>" data-stream="<?= htmlspecialchars($strmVal) ?>">
                                                <td class="p-3.5 font-mono text-gray-400"><?= $idx + 1 ?></td>
                                                <td class="p-3.5">
                                                    <div class="font-bold text-gray-900 text-sm search-target"><?= htmlspecialchars($fa['full_name']) ?></div>
                                                    <div class="text-[11px] text-gray-500">Student ID #<?= (int)$fa['student_id'] ?></div>
                                                </td>
                                                <td class="p-3.5">
                                                    <span class="px-2.5 py-1 rounded bg-gray-100 text-gray-800 font-bold text-xs border border-gray-200">
                                                        <?= htmlspecialchars($fa['class_level']) ?> · <?= htmlspecialchars($fa['stream'] ?: 'Stream A') ?>
                                                    </span>
                                                </td>
                                                <td class="p-3.5">
                                                    <div class="font-mono text-xs font-bold text-gray-900 search-target"><?= htmlspecialchars($fa['lin_number'] ?: '—') ?></div>
                                                    <?php if (!empty($fa['pay_code'])): ?>
                                                        <div class="mt-1 inline-block px-2 py-0.5 rounded bg-purple-100 text-purple-950 border border-purple-300 font-mono text-[11px] font-black tracking-wide search-target" title="System PayCode for SchoolPay &amp; Bank Payments">
                                                            💳 <?= htmlspecialchars($fa['pay_code']) ?>
                                                        </div>
                                                    <?php endif; ?>
                                                </td>
                                                <td class="p-3.5 text-right font-mono font-bold text-gray-900 text-sm">UGX <?= number_format($totFee) ?></td>
                                                <td class="p-3.5 text-right font-mono font-bold text-emerald-700 text-sm">UGX <?= number_format($paidAmt) ?></td>
                                                <td class="p-3.5 text-right font-mono font-black <?= $bal > 0 ? 'text-rose-700' : 'text-gray-400' ?> text-sm">
                                                    UGX <?= number_format($bal) ?>
                                                </td>
                                                <td class="p-3.5 text-center">
                                                    <span class="px-2.5 py-1 rounded-full text-[10px] font-black uppercase border <?= $badgeStyle ?>">
                                                        <?= $st === 'PAID' ? '✓ FULLY PAID' : ($st === 'PARTIAL' ? '⏳ PARTIAL' : '⚠️ UNPAID') ?>
                                                    </span>
                                                </td>
                                                <td class="p-3.5 text-right whitespace-nowrap space-x-1">
                                                    <button type="button" onclick="checkSingleStudentBankFees(<?= (int)$fa['student_id'] ?>, this);"
                                                            class="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg bg-slate-900 hover:bg-slate-700 text-amber-300 font-bold text-[11px] transition-colors"
                                                            title="Query active Bank APIs for this student">
                                                        <i data-lucide="refresh-cw" class="w-3 h-3"></i> Check Bank
                                                    </button>
                                                    <?php if ($bal > 0): ?>
                                                        <button type="button" onclick="sendBulkFeeReminderSms(<?= (int)$fa['student_id'] ?>, this);"
                                                                class="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg bg-rose-50 hover:bg-rose-100 text-rose-700 border border-rose-200 font-bold text-[11px] transition-colors"
                                                                title="Send fee balance SMS reminder to guardian via Ego SMS">
                                                            <i data-lucide="send" class="w-3 h-3"></i> Remind
                                                        </button>
                                                    <?php endif; ?>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    <?php else: ?>
                                        <tr>
                                            <td colspan="9" class="p-10 text-center text-gray-500 text-sm">
                                                No student fee accounts found. Enrolled students will appear here automatically.
                                            </td>
                                        </tr>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>

                    <!-- 5. Recent Bank Transactions Feed -->
                    <div class="pt-6 border-t border-gray-100">
                        <div class="flex justify-between items-center mb-4">
                            <div>
                                <h4 class="text-lg font-black text-gray-900 flex items-center gap-2">
                                    <i data-lucide="history" class="w-5 h-5 text-emerald-600"></i> Live Bank Transactions & Receipts Log
                                </h4>
                                <p class="text-xs text-gray-500 mt-0.5">Real-time stream of fee payments received via Centenary Bank, Stanbic FlexiPay, Equity, and Mobile Money.</p>
                            </div>
                            <span class="text-xs font-mono text-gray-400 font-bold"><?= count($allBankTransactions) ?> Transactions Logged</span>
                        </div>

                        <div class="overflow-x-auto rounded-2xl border border-gray-200">
                            <table class="w-full text-left text-xs border-collapse">
                                <thead>
                                    <tr class="bg-gray-100 text-gray-700 font-extrabold uppercase tracking-wider text-[11px] border-b border-gray-200">
                                        <th class="p-3.5">Tx Reference</th>
                                        <th class="p-3.5">Student Name & LIN</th>
                                        <th class="p-3.5">Bank & Channel</th>
                                        <th class="p-3.5 text-right">Amount (UGX)</th>
                                        <th class="p-3.5">Receipt #</th>
                                        <th class="p-3.5 text-center">Status</th>
                                        <th class="p-3.5 text-right">Date & Time</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-gray-200 font-medium">
                                    <?php if (!empty($allBankTransactions)): ?>
                                        <?php foreach ($allBankTransactions as $tx): ?>
                                            <tr class="hover:bg-gray-50 transition-colors">
                                                <td class="p-3.5 font-mono text-xs font-bold text-gray-900"><?= htmlspecialchars($tx['transaction_ref']) ?></td>
                                                <td class="p-3.5">
                                                    <div class="font-bold text-gray-900"><?= htmlspecialchars($tx['student_name'] ?: 'Unknown Student') ?></div>
                                                    <div class="text-[10px] text-amber-700 font-mono font-bold"><?= htmlspecialchars($tx['lin_number'] ?: 'LIN N/A') ?></div>
                                                </td>
                                                <td class="p-3.5">
                                                    <span class="font-bold text-gray-800 block"><?= htmlspecialchars($tx['bank_code']) ?></span>
                                                    <span class="text-[10px] text-gray-500 block"><?= htmlspecialchars($tx['payment_channel'] ?: 'API Sync') ?></span>
                                                </td>
                                                <td class="p-3.5 text-right font-mono font-black text-emerald-700 text-sm">+ UGX <?= number_format((float)$tx['amount']) ?></td>
                                                <td class="p-3.5 font-mono text-xs text-gray-600 font-bold"><?= htmlspecialchars($tx['receipt_number']) ?></td>
                                                <td class="p-3.5 text-center">
                                                    <span class="px-2 py-0.5 rounded-full text-[10px] font-black bg-emerald-100 text-emerald-900 border border-emerald-300">
                                                        ✓ SUCCESS
                                                    </span>
                                                </td>
                                                <td class="p-3.5 text-right font-mono text-xs text-gray-500"><?= format_thamani_date($tx['payment_date'] ?? null, 'd M Y, g:ia') ?></td>
                                            </tr>
                                        <?php endforeach; ?>
                                    <?php else: ?>
                                        <tr>
                                            <td colspan="7" class="p-8 text-center text-gray-500 text-xs">
                                                No bank transactions recorded yet. Click "Sync Bank APIs Now" or "Record Bank Payment" above.
                                            </td>
                                        </tr>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>

            <!-- MODAL: CONFIGURE BANK / WEBHOOK INTEGRATION -->
            <div id="modal-configure-bank-api" class="fixed inset-0 bg-black/70 z-50 flex items-center justify-center p-3 sm:p-6 hidden overflow-hidden backdrop-blur-sm">
                <div class="bg-white rounded-3xl max-w-xl w-full shadow-2xl overflow-hidden border border-gray-100 flex flex-col my-auto max-h-[90vh]">
                    <div class="px-6 py-4 border-b border-gray-100 flex justify-between items-center bg-gray-950 text-white shrink-0">
                        <h3 class="text-base sm:text-lg font-black flex items-center gap-2">
                            <i data-lucide="key" class="w-5 h-5 text-amber-400"></i> <span id="bank-modal-title">Configure Bank / Webhook Integration</span>
                        </h3>
                        <button type="button" onclick="closeModal('modal-configure-bank-api');" class="text-gray-400 hover:text-white p-1 rounded-lg"><i data-lucide="x" class="w-5 h-5"></i></button>
                    </div>
                    <form action="admin_fees_actions.php" method="post" class="p-6 space-y-4 overflow-y-auto">
                        <input type="hidden" name="action" id="bank-cfg-action" value="save_bank_config">

                        <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                            <div>
                                <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Bank Code (Identifier) <span class="text-amber-600">*</span></label>
                                <input type="text" name="bank_code" id="bank-cfg-code" required placeholder="e.g. KCB or DFCU" class="w-full px-3 py-2 border border-gray-300 rounded-xl text-sm font-mono uppercase font-bold focus:ring-2 focus:ring-amber-500 focus:outline-none">
                            </div>
                            <div>
                                <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Bank / Provider Name <span class="text-amber-600">*</span></label>
                                <input type="text" name="bank_name" id="bank-cfg-name" required placeholder="e.g. KCB Bank Uganda" class="w-full px-3 py-2 border border-gray-300 rounded-xl text-sm font-bold text-gray-900 focus:ring-2 focus:ring-amber-500 focus:outline-none">
                            </div>
                        </div>

                        <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                            <div>
                                <label class="block text-xs font-bold text-gray-700 uppercase mb-1">School Account / Merchant ID <span class="text-amber-600">*</span></label>
                                <input type="text" name="account_number" id="bank-cfg-account" required placeholder="e.g. 3100045892" class="w-full px-3 py-2 border border-gray-300 rounded-xl text-sm font-mono focus:ring-2 focus:ring-amber-500 focus:outline-none">
                            </div>
                            <div>
                                <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Environment Mode</label>
                                <select name="environment" id="bank-cfg-env" class="w-full px-3 py-2 border border-gray-300 rounded-xl text-sm font-bold focus:ring-2 focus:ring-amber-500">
                                    <option value="production">🟢 Production (Live Bank API)</option>
                                    <option value="sandbox">🟡 Sandbox (Test Server)</option>
                                </select>
                            </div>
                        </div>

                        <div>
                            <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Bank API Endpoint URL</label>
                            <input type="url" name="api_endpoint" id="bank-cfg-endpoint" placeholder="https://api.bank.co.ug/v1/payments" class="w-full px-3 py-2 border border-gray-300 rounded-xl text-sm font-mono focus:ring-2 focus:ring-amber-500 focus:outline-none">
                        </div>

                        <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                            <div>
                                <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Client ID / API Key</label>
                                <input type="text" name="api_key" id="bank-cfg-key" placeholder="API Key string" class="w-full px-3 py-2 border border-gray-300 rounded-xl text-sm font-mono focus:ring-2 focus:ring-amber-500 focus:outline-none">
                            </div>
                            <div>
                                <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Client Secret Key</label>
                                <input type="password" name="secret_key" id="bank-cfg-secret" placeholder="Secret Key" class="w-full px-3 py-2 border border-gray-300 rounded-xl text-sm font-mono focus:ring-2 focus:ring-amber-500 focus:outline-none">
                            </div>
                        </div>

                        <div class="p-4 bg-amber-50 rounded-2xl border border-amber-200 space-y-3">
                            <h4 class="text-xs font-black text-amber-900 uppercase flex items-center gap-1.5">
                                <i data-lucide="webhook" class="w-4 h-4 text-amber-600"></i> Bank Webhook / Callback Endpoint Settings
                            </h4>
                            <div>
                                <label class="block text-[11px] font-bold text-amber-900 mb-1">Custom Webhook Callback URL</label>
                                <input type="text" name="webhook_url" id="bank-cfg-webhook" placeholder="http://localhost:8080/admin_fees_actions.php?webhook=1&bank=..." class="w-full px-3 py-2 border border-amber-300 rounded-xl text-xs font-mono bg-white focus:ring-2 focus:ring-amber-500 focus:outline-none">
                            </div>
                            <div>
                                <label class="block text-[11px] font-bold text-amber-900 mb-1">Webhook Signing Secret Token (Optional)</label>
                                <input type="password" name="webhook_secret" id="bank-cfg-whsecret" placeholder="e.g. whsec_99182377" class="w-full px-3 py-2 border border-amber-300 rounded-xl text-xs font-mono bg-white focus:ring-2 focus:ring-amber-500 focus:outline-none">
                            </div>
                        </div>

                        <div class="pt-4 border-t border-gray-100 flex justify-end gap-2 shrink-0">
                            <button type="button" onclick="closeModal('modal-configure-bank-api');" class="px-4 py-2.5 rounded-xl text-xs font-bold text-gray-700 bg-gray-100 hover:bg-gray-200">Cancel</button>
                            <button type="submit" class="px-5 py-2.5 rounded-xl text-xs font-black text-gray-950 bg-amber-500 hover:bg-amber-400 shadow flex items-center gap-1.5">
                                <i data-lucide="save" class="w-4 h-4"></i> <span id="bank-modal-submit-text">Save Integration</span>
                            </button>
                        </div>
                    </form>
                </div>
            </div>





            <!-- TAB 4: ALUMNI NETWORK -->
            <div id="tab-admin-alumni" class="admin-tab-content hidden space-y-6">
                <div class="bg-white p-6 rounded-2xl shadow-sm border border-gray-100">
                    <div class="flex flex-wrap justify-between items-center mb-6 gap-4 border-b border-gray-100 pb-4">
                        <div>
                            <h3 class="text-xl font-black text-gray-900 flex items-center gap-2">
                                <i data-lucide="graduation-cap" class="w-6 h-6 text-amber-600"></i> Alumni Registry
                            </h3>
                            <p class="text-xs text-gray-500 mt-1">Directory of Thamani High School past graduates and alumni members.</p>
                        </div>
                        <div class="flex items-center gap-3">
                            <div class="relative">
                                <i data-lucide="search" class="w-4 h-4 text-gray-400 absolute left-3 top-1/2 -translate-y-1/2"></i>
                                <input type="text" id="search-alumni" onkeyup="filterAlumni();" placeholder="Search alumni or year..." class="pl-9 pr-4 py-2 border border-gray-300 rounded-xl text-xs focus:ring-2 focus:ring-amber-500 focus:outline-none w-64">
                            </div>
                            <button onclick="openModal('modal-register-alumni');" class="px-4 py-2 bg-gray-900 text-amber-400 font-extrabold rounded-xl text-xs hover:bg-gray-800 shadow flex items-center gap-1.5">
                                <i data-lucide="user-check" class="w-4 h-4"></i> Add Alumni
                            </button>
                        </div>
                    </div>
                    <div class="overflow-x-auto">
                        <table class="w-full text-left text-sm border-collapse" id="table-alumni">
                            <thead>
                                <tr class="bg-gray-100 text-gray-700 font-bold border-b border-gray-200">
                                    <th class="p-3.5">Full Name</th>
                                    <th class="p-3.5">Graduation Year</th>
                                    <th class="p-3.5">Profession / Field</th>
                                    <th class="p-3.5">Phone Number</th>
                                    <th class="p-3.5">Email Address</th>
                                    <th class="p-3.5 text-right">Actions</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100">
                                <?php if (!empty($allAlumni)): ?>
                                    <?php foreach ($allAlumni as $a): ?>
                                        <tr class="hover:bg-gray-50 alumni-row">
                                            <td class="p-3.5 font-bold text-gray-900 search-target"><?= htmlspecialchars($a['name']) ?></td>
                                            <td class="p-3.5">
                                                <span class="px-2.5 py-1 rounded bg-amber-100 text-amber-900 font-extrabold text-xs search-target"><?= htmlspecialchars((string)$a['year']) ?></span>
                                            </td>
                                            <td class="p-3.5 text-gray-700 search-target"><?= htmlspecialchars($a['profession']) ?></td>
                                            <td class="p-3.5 text-xs text-gray-600 font-mono search-target"><?= htmlspecialchars($a['phone'] ?: '—') ?></td>
                                            <td class="p-3.5"><a href="mailto:<?= htmlspecialchars($a['email']) ?>" class="text-amber-700 font-medium hover:underline search-target"><?= htmlspecialchars($a['email']) ?></a></td>
                                            <td class="p-3.5 text-right whitespace-nowrap">
                                                <form action="delete_item.php" method="post" class="inline" onsubmit="return confirm('Are you sure you want to delete alumni record for <?= htmlspecialchars(addslashes($a['name'])) ?>?');">
                                                    <input type="hidden" name="type" value="alumni">
                                                    <input type="hidden" name="id" value="<?= (int)$a['id'] ?>">
                                                    <input type="hidden" name="redirect_to" value="admin_dashboard.php?tab=tab-admin-alumni#tab-admin-alumni">
                                                    <button type="submit" class="inline-flex items-center gap-1 px-3 py-1.5 bg-red-600 text-white font-bold rounded-xl text-xs hover:bg-red-700 transition-colors shadow-sm">
                                                        <i data-lucide="trash-2" class="w-3.5 h-3.5"></i> Delete
                                                    </button>
                                                </form>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <tr><td colspan="6" class="p-8 text-center text-gray-500 text-sm">No alumni members registered yet.</td></tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            <!-- TAB 5: CALENDAR & FEES -->
            <div id="tab-admin-calendar" class="admin-tab-content hidden space-y-6">
                <div class="bg-white p-6 rounded-2xl shadow-sm border border-gray-100">
                    <div class="mb-6 border-b border-gray-100 pb-4">
                        <h3 class="text-xl font-black text-gray-900 flex items-center gap-2">
                            <i data-lucide="badge-dollar-sign" class="w-6 h-6 text-amber-600"></i> Public Fees Structure
                        </h3>
                        <p class="text-xs text-gray-500 mt-1">Edit the fees and discounts shown on the public Calendar &amp; Fees page.</p>
                    </div>
                    <form action="admin_public_fees_actions.php" method="post" class="space-y-6">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($publicFeesCsrfToken, ENT_QUOTES, 'UTF-8') ?>">
                        <div class="grid md:grid-cols-3 gap-4">
                            <div>
                                <label for="public-fees-year" class="block text-xs font-bold text-gray-700 uppercase mb-1">Fee year</label>
                                <input id="public-fees-year" name="year" type="number" min="2020" max="2100" step="1" required value="<?= htmlspecialchars($adminPublicFees['year'], ENT_QUOTES, 'UTF-8') ?>" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-amber-500 focus:outline-none">
                            </div>
                            <div class="md:col-span-2">
                                <label for="public-fees-description" class="block text-xs font-bold text-gray-700 uppercase mb-1">Fee description</label>
                                <input id="public-fees-description" name="description" type="text" maxlength="300" value="<?= htmlspecialchars($adminPublicFees['description'], ENT_QUOTES, 'UTF-8') ?>" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-amber-500 focus:outline-none">
                            </div>
                        </div>

                        <div class="grid lg:grid-cols-2 gap-6">
                            <fieldset class="space-y-3">
                                <legend class="text-sm font-bold text-gray-900 mb-3">School Fees</legend>
                                <?php foreach ($adminPublicFees['school_fees'] as $index => $fee): ?>
                                    <div class="grid sm:grid-cols-[1fr_180px] gap-3 p-3 rounded-xl bg-gray-50 border border-gray-100">
                                        <div>
                                            <label for="school-fee-name-<?= $index ?>" class="block text-xs font-semibold text-gray-600 mb-1">Fee name</label>
                                            <input id="school-fee-name-<?= $index ?>" name="school_fees[<?= $index ?>][name]" type="text" maxlength="100" required value="<?= htmlspecialchars($fee['name'], ENT_QUOTES, 'UTF-8') ?>" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-amber-500 focus:outline-none">
                                        </div>
                                        <div>
                                            <label for="school-fee-amount-<?= $index ?>" class="block text-xs font-semibold text-gray-600 mb-1">Amount (UGX)</label>
                                            <input id="school-fee-amount-<?= $index ?>" name="school_fees[<?= $index ?>][amount]" type="number" min="0" max="2000000000" step="1" required value="<?= (int)$fee['amount'] ?>" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-amber-500 focus:outline-none">
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            </fieldset>

                            <fieldset class="space-y-3">
                                <legend class="text-sm font-bold text-gray-900 mb-3">Functional Fees</legend>
                                <?php foreach ($adminPublicFees['functional_fees'] as $index => $fee): ?>
                                    <div class="grid sm:grid-cols-[1fr_120px_150px] gap-3 p-3 rounded-xl bg-gray-50 border border-gray-100">
                                        <div>
                                            <label for="functional-fee-name-<?= $index ?>" class="block text-xs font-semibold text-gray-600 mb-1">Fee name</label>
                                            <input id="functional-fee-name-<?= $index ?>" name="functional_fees[<?= $index ?>][name]" type="text" maxlength="100" required value="<?= htmlspecialchars($fee['name'], ENT_QUOTES, 'UTF-8') ?>" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-amber-500 focus:outline-none">
                                        </div>
                                        <div>
                                            <label for="functional-fee-frequency-<?= $index ?>" class="block text-xs font-semibold text-gray-600 mb-1">Frequency</label>
                                            <select id="functional-fee-frequency-<?= $index ?>" name="functional_fees[<?= $index ?>][frequency]" required class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-amber-500 focus:outline-none">
                                                <?php foreach (['Termly', 'Annual', 'One-time'] as $frequency): ?>
                                                    <option value="<?= $frequency ?>" <?= $fee['frequency'] === $frequency ? 'selected' : '' ?>><?= $frequency ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                        </div>
                                        <div>
                                            <label for="functional-fee-amount-<?= $index ?>" class="block text-xs font-semibold text-gray-600 mb-1">Amount (UGX)</label>
                                            <input id="functional-fee-amount-<?= $index ?>" name="functional_fees[<?= $index ?>][amount]" type="number" min="0" max="2000000000" step="1" required value="<?= (int)$fee['amount'] ?>" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-amber-500 focus:outline-none">
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            </fieldset>
                        </div>

                        <fieldset>
                            <legend class="text-sm font-bold text-gray-900 mb-3">Discounts &amp; Scholarships</legend>
                            <div class="grid lg:grid-cols-3 gap-4">
                                <?php foreach ($adminPublicFees['discounts'] as $index => $discount): ?>
                                    <div class="space-y-3 p-4 rounded-xl bg-gray-50 border border-gray-100">
                                        <div>
                                            <label for="discount-title-<?= $index ?>" class="block text-xs font-semibold text-gray-600 mb-1">Title</label>
                                            <input id="discount-title-<?= $index ?>" name="discounts[<?= $index ?>][title]" type="text" maxlength="100" required value="<?= htmlspecialchars($discount['title'], ENT_QUOTES, 'UTF-8') ?>" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-amber-500 focus:outline-none">
                                        </div>
                                        <div>
                                            <label for="discount-description-<?= $index ?>" class="block text-xs font-semibold text-gray-600 mb-1">Description</label>
                                            <textarea id="discount-description-<?= $index ?>" name="discounts[<?= $index ?>][description]" rows="4" maxlength="500" required class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-amber-500 focus:outline-none"><?= htmlspecialchars($discount['description'], ENT_QUOTES, 'UTF-8') ?></textarea>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        </fieldset>

                        <div class="flex justify-end">
                            <button type="submit" class="inline-flex items-center gap-2 px-5 py-3 bg-brand-maroon text-white font-bold rounded-xl text-sm hover:bg-red-900 transition-colors shadow-sm">
                                <i data-lucide="save" class="w-4 h-4"></i> Save Public Fees
                            </button>
                        </div>
                    </form>
                </div>

                <div class="bg-white p-6 rounded-2xl shadow-sm border border-gray-100">
                    <div class="mb-6 border-b border-gray-100 pb-4">
                        <h3 class="text-xl font-black text-gray-900 flex items-center gap-2">
                            <i data-lucide="newspaper" class="w-6 h-6 text-amber-600"></i> Home Page Articles
                        </h3>
                        <p class="text-xs text-gray-500 mt-1">Write an article and optionally add a cover image. Published articles appear under Latest News on the home page.</p>
                    </div>
                    <form action="admin_home_article_actions.php" method="post" enctype="multipart/form-data" class="grid md:grid-cols-2 gap-4 mb-8">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($homeArticlesCsrfToken, ENT_QUOTES, 'UTF-8') ?>">
                        <input type="hidden" name="action" value="create">
                        <div class="md:col-span-2">
                            <label for="home-article-title" class="block text-xs font-bold text-gray-700 uppercase mb-1">Article title <span class="text-amber-600">*</span></label>
                            <input id="home-article-title" name="title" type="text" required maxlength="255" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-amber-500 focus:outline-none">
                        </div>
                        <div class="md:col-span-2">
                            <label for="home-article-content" class="block text-xs font-bold text-gray-700 uppercase mb-1">Article text <span class="text-amber-600">*</span></label>
                            <textarea id="home-article-content" name="content" required maxlength="20000" rows="8" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-amber-500 focus:outline-none" placeholder="Write the article here..."></textarea>
                            <p class="text-[11px] text-gray-500 mt-1">Maximum 20,000 characters. Line breaks are preserved on the home page.</p>
                        </div>
                        <div>
                            <label for="home-article-image" class="block text-xs font-bold text-gray-700 uppercase mb-1">Cover image <span class="text-gray-400 font-normal normal-case">(optional, JPG / PNG / WebP, up to 5 MB)</span></label>
                            <input id="home-article-image" name="cover_image" type="file" accept="image/jpeg,image/png,image/webp" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-xs bg-gray-50">
                        </div>
                        <div class="flex items-end">
                            <button type="submit" class="inline-flex items-center gap-2 px-5 py-3 bg-brand-green text-white font-bold rounded-xl text-sm hover:bg-brand-darkGreen transition-colors shadow-sm">
                                <i data-lucide="send" class="w-4 h-4"></i> Publish Article
                            </button>
                        </div>
                    </form>
                    <div class="space-y-3">
                        <?php if (!empty($homeArticles)): ?>
                            <?php foreach ($homeArticles as $article): ?>
                                <article class="flex flex-col sm:flex-row sm:items-center gap-4 rounded-xl border border-gray-200 p-4">
                                    <?php if (!empty($article['image_path'])): ?>
                                        <img src="<?= htmlspecialchars((string)$article['image_path'], ENT_QUOTES, 'UTF-8') ?>" alt="" class="h-20 w-full sm:w-28 rounded-lg object-cover">
                                    <?php endif; ?>
                                    <div class="min-w-0 flex-1">
                                        <div class="flex items-center gap-2 flex-wrap">
                                            <h4 class="font-bold text-gray-900"><?= htmlspecialchars((string)$article['title'], ENT_QUOTES, 'UTF-8') ?></h4>
                                            <span class="px-2 py-0.5 rounded-full text-[10px] font-bold uppercase <?= (int)$article['is_published'] === 1 ? 'bg-green-100 text-green-800' : 'bg-gray-100 text-gray-600' ?>">
                                                <?= (int)$article['is_published'] === 1 ? 'Published' : 'Unpublished' ?>
                                            </span>
                                        </div>
                                        <p class="mt-1 text-xs text-gray-600 line-clamp-2"><?= htmlspecialchars((string)$article['content'], ENT_QUOTES, 'UTF-8') ?></p>
                                        <p class="mt-1 text-[11px] text-gray-400"><?= format_thamani_date($article['created_at'] ?? null) ?></p>
                                    </div>
                                    <form action="admin_home_article_actions.php" method="post" onsubmit="return confirm('Delete this home page article?');">
                                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($homeArticlesCsrfToken, ENT_QUOTES, 'UTF-8') ?>">
                                        <input type="hidden" name="action" value="delete">
                                        <input type="hidden" name="article_id" value="<?= (int)$article['id'] ?>">
                                        <button type="submit" class="inline-flex items-center gap-1.5 px-3 py-2 bg-red-600 text-white font-bold rounded-lg text-xs hover:bg-red-700">
                                            <i data-lucide="trash-2" class="w-3.5 h-3.5"></i> Delete
                                        </button>
                                    </form>
                                </article>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <p class="rounded-xl border border-dashed border-gray-200 px-4 py-6 text-center text-sm text-gray-500">No articles have been published yet.</p>
                        <?php endif; ?>
                    </div>
                </div>

                <div class="bg-white p-6 rounded-2xl shadow-sm border border-gray-100">
                    <div class="flex flex-col sm:flex-row sm:justify-between sm:items-center gap-4 mb-6 border-b border-gray-100 pb-4">
                        <div>
                            <h3 class="text-xl font-black text-gray-900 flex items-center gap-2">
                                <i data-lucide="calendar-days" class="w-6 h-6 text-amber-600"></i> Published Calendar & Fees Documents
                            </h3>
                            <p class="text-xs text-gray-500 mt-1">All official circulars, timetables, and fee structures visible to parents, teachers, and students.</p>
                        </div>
                        <div class="flex flex-wrap gap-3">
                            <button onclick="openModal('modal-upload-calendar');" class="px-4 py-3 bg-white text-gray-800 border border-gray-300 font-bold rounded-xl text-sm hover:bg-gray-50 flex items-center gap-2">
                                <i data-lucide="upload" class="w-4 h-4 text-amber-600"></i> Upload Document
                            </button>
                            <button onclick="openCalendarEventModal();" class="px-4 py-3 bg-gray-900 text-white font-bold rounded-xl text-sm hover:bg-gray-700 flex items-center gap-2">
                                <i data-lucide="calendar-plus" class="w-4 h-4 text-amber-400"></i> Create New Event
                            </button>
                        </div>
                    </div>
                    <div class="overflow-x-auto">
                        <table class="w-full text-left text-sm border-collapse">
                            <thead>
                                <tr class="bg-gray-100 text-gray-700 font-bold border-b border-gray-200">
                                    <th class="p-3.5">Document Title</th>
                                    <th class="p-3.5">Category</th>
                                    <th class="p-3.5">File Size</th>
                                    <th class="p-3.5">Uploaded Date</th>
                                    <th class="p-3.5 text-right">Actions</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100">
                                <?php if (!empty($allCalendar)): ?>
                                    <?php foreach ($allCalendar as $c): 
                                        $sz = (int)$c['file_size'];
                                        $szFmt = $sz >= 1048576 ? round($sz/1048576,1).' MB' : ($sz >= 1024 ? round($sz/1024,1).' KB' : $sz.' B');
                                    ?>
                                        <tr class="hover:bg-gray-50">
                                            <td class="p-3.5 font-bold text-gray-900"><?= htmlspecialchars($c['title']) ?></td>
                                            <td class="p-3.5"><span class="text-xs font-bold uppercase px-2.5 py-1 rounded bg-gray-100 text-gray-700"><?= htmlspecialchars($c['doc_type']) ?></span></td>
                                            <td class="p-3.5 text-xs text-gray-500 font-mono"><?= $szFmt ?></td>
                                            <td class="p-3.5 text-xs text-gray-500 font-mono"><?= format_thamani_date($c['uploaded_at'] ?? null) ?></td>
                                            <td class="p-3.5 text-right whitespace-nowrap">
                                                <form action="admin_document_actions.php" method="post" class="inline">
                                                    <input type="hidden" name="id" value="<?= (int)$c['id'] ?>">
                                                    <input type="hidden" name="show_on_home" value="<?= (int)!empty($c['show_on_home']) ?>">
                                                    <input type="hidden" name="pin_to_top" value="<?= (int)!empty($c['pin_to_top']) ?>">
                                                    <button type="submit" name="action" value="toggle_home" class="inline-flex items-center gap-1 px-3 py-1.5 <?= !empty($c['show_on_home']) ? 'bg-amber-500 text-gray-900' : 'bg-gray-200 text-gray-700' ?> font-bold rounded-xl text-xs hover:opacity-80">
                                                        <i data-lucide="newspaper" class="w-3.5 h-3.5"></i> <?= !empty($c['show_on_home']) ? 'News On' : 'News Off' ?>
                                                    </button>
                                                </form>
                                                <?php if (!empty($c['show_on_home'])): ?>
                                                <form action="admin_document_actions.php" method="post" class="inline">
                                                    <input type="hidden" name="id" value="<?= (int)$c['id'] ?>">
                                                    <input type="hidden" name="show_on_home" value="1">
                                                    <input type="hidden" name="pin_to_top" value="<?= (int)!empty($c['pin_to_top']) ?>">
                                                    <button type="submit" name="action" value="toggle_pin" class="inline-flex items-center gap-1 px-3 py-1.5 <?= !empty($c['pin_to_top']) ? 'bg-brand-maroon text-white' : 'bg-gray-200 text-gray-700' ?> font-bold rounded-xl text-xs hover:opacity-80">
                                                        <i data-lucide="pin" class="w-3.5 h-3.5"></i> <?= !empty($c['pin_to_top']) ? 'Pinned' : 'Pin Top' ?>
                                                    </button>
                                                </form>
                                                <?php endif; ?>
                                                <a href="<?= htmlspecialchars($c['file_path']) ?>" target="_blank"
                                                   class="inline-flex items-center gap-1 px-3.5 py-1.5 bg-gray-900 text-white font-bold rounded-xl text-xs hover:bg-gray-800 transition-colors">
                                                    <i data-lucide="download" class="w-3.5 h-3.5 text-amber-400"></i> Open File
                                                </a>
                                                <form action="delete_item.php" method="post" class="inline ml-1" onsubmit="return confirm('Are you sure you want to delete document <?= htmlspecialchars(addslashes($c['title'])) ?>?');">
                                                    <input type="hidden" name="type" value="calendar">
                                                    <input type="hidden" name="id" value="<?= (int)$c['id'] ?>">
                                                    <input type="hidden" name="redirect_to" value="admin_dashboard.php?tab=tab-admin-calendar#tab-admin-calendar">
                                                    <button type="submit" class="inline-flex items-center gap-1 px-3 py-1.5 bg-red-600 text-white font-bold rounded-xl text-xs hover:bg-red-700 transition-colors shadow-sm">
                                                        <i data-lucide="trash-2" class="w-3.5 h-3.5"></i> Delete
                                                    </button>
                                                </form>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <tr><td colspan="5" class="p-8 text-center text-gray-500 text-sm">No calendar or fee documents uploaded yet.</td></tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

                <div class="bg-white p-6 rounded-2xl shadow-sm border border-gray-100">
                    <div class="flex flex-col sm:flex-row sm:justify-between sm:items-end gap-3 mb-6 border-b border-gray-100 pb-4">
                        <div>
                            <h3 class="text-xl font-black text-gray-900 flex items-center gap-2">
                                <i data-lucide="calendar-check-2" class="w-6 h-6 text-amber-600"></i> Manage Events
                            </h3>
                            <p class="text-xs text-gray-500 mt-1">Create and maintain upcoming school events displayed on the public calendar.</p>
                        </div>
                        <span class="text-xs font-bold text-gray-500"><?= count($allCalendarEvents) ?> event<?= count($allCalendarEvents) === 1 ? '' : 's' ?></span>
                    </div>

                    <?php if ($calendarEventsLoadError !== ''): ?>
                        <p class="p-4 rounded-xl border border-red-200 bg-red-50 text-sm font-semibold text-red-800"><?= htmlspecialchars($calendarEventsLoadError, ENT_QUOTES, 'UTF-8') ?></p>
                    <?php else: ?>
                        <div class="overflow-x-auto">
                            <table class="calendar-events-table w-full text-left text-sm border-collapse">
                                <thead>
                                    <tr class="bg-gray-100 text-gray-700 font-bold border-b border-gray-200">
                                        <th class="p-3.5">Event</th>
                                        <th class="p-3.5">Date</th>
                                        <th class="p-3.5">Time &amp; Location</th>
                                        <th class="p-3.5">Category</th>
                                        <th class="p-3.5">Visibility</th>
                                        <th class="p-3.5 text-right">Actions</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-gray-100">
                                    <?php if (!empty($allCalendarEvents)): ?>
                                        <?php foreach ($allCalendarEvents as $event): ?>
                                            <?php
                                                $eventTimeValue = !empty($event['event_time']) ? substr((string)$event['event_time'], 0, 5) : '';
                                                $eventTimeLabel = $eventTimeValue !== '' ? date('g:i A', strtotime($eventTimeValue)) : 'Not set';
                                                $eventDescription = (string)($event['description'] ?? '');
                                            ?>
                                            <tr class="hover:bg-gray-50">
                                                <td class="p-3.5">
                                                    <div class="font-bold text-gray-900"><?= htmlspecialchars($event['title'], ENT_QUOTES, 'UTF-8') ?></div>
                                                    <?php if ($eventDescription !== ''): ?>
                                                        <div class="text-xs text-gray-500 mt-1 max-w-md truncate"><?= htmlspecialchars($eventDescription, ENT_QUOTES, 'UTF-8') ?></div>
                                                    <?php endif; ?>
                                                </td>
                                                <td class="p-3.5 whitespace-nowrap text-gray-700"><?= htmlspecialchars(format_thamani_date($event['event_date'] ?? null, 'D, d M Y'), ENT_QUOTES, 'UTF-8') ?></td>
                                                <td class="p-3.5 text-gray-600">
                                                    <div><?= htmlspecialchars($eventTimeLabel, ENT_QUOTES, 'UTF-8') ?></div>
                                                    <div class="text-xs text-gray-500 mt-1"><?= htmlspecialchars($event['location'] ?: 'Location not set', ENT_QUOTES, 'UTF-8') ?></div>
                                                </td>
                                                <td class="p-3.5">
                                                    <span class="inline-flex px-2.5 py-1 rounded-full text-xs font-bold <?= calendar_event_badge_class((string)$event['category']) ?>">
                                                        <?= htmlspecialchars($event['category'], ENT_QUOTES, 'UTF-8') ?>
                                                    </span>
                                                </td>
                                                <td class="p-3.5">
                                                    <span class="inline-flex px-2.5 py-1 rounded-full text-xs font-bold <?= $event['visibility'] === 'public' ? 'bg-green-100 text-green-800' : 'bg-gray-100 text-gray-700' ?>">
                                                        <?= htmlspecialchars(ucfirst($event['visibility']), ENT_QUOTES, 'UTF-8') ?>
                                                    </span>
                                                </td>
                                                <td class="p-3.5 text-right whitespace-nowrap">
                                                    <button type="button"
                                                            data-edit-calendar-event
                                                            data-event-id="<?= (int)$event['id'] ?>"
                                                            data-event-title="<?= htmlspecialchars($event['title'], ENT_QUOTES, 'UTF-8') ?>"
                                                            data-event-description="<?= htmlspecialchars($eventDescription, ENT_QUOTES, 'UTF-8') ?>"
                                                            data-event-date="<?= htmlspecialchars((string)$event['event_date'], ENT_QUOTES, 'UTF-8') ?>"
                                                            data-event-time="<?= htmlspecialchars($eventTimeValue, ENT_QUOTES, 'UTF-8') ?>"
                                                            data-event-location="<?= htmlspecialchars((string)($event['location'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"
                                                            data-event-category="<?= htmlspecialchars($event['category'], ENT_QUOTES, 'UTF-8') ?>"
                                                            data-event-visibility="<?= htmlspecialchars($event['visibility'], ENT_QUOTES, 'UTF-8') ?>"
                                                            class="inline-flex items-center gap-1.5 px-3 py-2 bg-gray-900 text-white font-bold rounded-lg text-xs hover:bg-gray-700">
                                                        <i data-lucide="pencil" class="w-3.5 h-3.5"></i> Edit
                                                    </button>
                                                    <form action="admin_calendar_actions.php" method="post" class="inline-block ml-1" onsubmit="return confirm('Delete this calendar event?');">
                                                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($calendarEventsCsrfToken, ENT_QUOTES, 'UTF-8') ?>">
                                                        <input type="hidden" name="action" value="delete_event">
                                                        <input type="hidden" name="event_id" value="<?= (int)$event['id'] ?>">
                                                        <button type="submit" class="inline-flex items-center gap-1.5 px-3 py-2 bg-red-50 text-red-700 border border-red-200 font-bold rounded-lg text-xs hover:bg-red-100">
                                                            <i data-lucide="trash-2" class="w-3.5 h-3.5"></i> Delete
                                                        </button>
                                                    </form>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    <?php else: ?>
                                        <tr>
                                            <td colspan="6" class="p-8 text-center text-gray-500 text-sm">No events have been added yet. Create an event to publish it on the public calendar.</td>
                                        </tr>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </div>
            </div>

            <?php if (admin_has_permission('site_settings')): ?>
                <div id="tab-admin-site-settings" class="admin-tab-content <?= $activeAdminTab === 'tab-admin-site-settings' ? '' : 'hidden' ?> space-y-6">
                    <div class="bg-white p-6 sm:p-8 rounded-2xl shadow-sm border border-gray-100 max-w-3xl">
                        <div class="mb-6 border-b border-gray-100 pb-4">
                            <h3 class="text-xl font-black text-gray-900 flex items-center gap-2">
                                <i data-lucide="megaphone" class="w-6 h-6 text-amber-600"></i> Site-Wide Banner
                            </h3>
                            <p class="text-sm text-gray-500 mt-2">This message appears above the navigation on the main website pages. Save it once to update the banner everywhere.</p>
                        </div>
                        <form action="admin_site_announcement_actions.php" method="post" class="space-y-4">
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($siteAnnouncementCsrfToken, ENT_QUOTES, 'UTF-8') ?>">
                            <div>
                                <label for="site-announcement" class="block text-xs font-bold text-gray-700 uppercase mb-1.5">Banner message</label>
                                <textarea id="site-announcement" name="announcement" rows="3" maxlength="500" class="w-full px-4 py-3 border border-gray-300 rounded-xl text-sm focus:ring-2 focus:ring-amber-500 focus:border-amber-500" placeholder="Enter the message to show above the navigation"><?= htmlspecialchars($siteAnnouncement, ENT_QUOTES, 'UTF-8') ?></textarea>
                                <p class="text-xs text-gray-500 mt-1.5">Up to 500 characters. Leave blank to hide the banner.</p>
                            </div>
                            <button type="submit" class="px-5 py-3 bg-gray-900 text-white font-bold rounded-xl text-sm hover:bg-gray-800 shadow flex items-center gap-2">
                                <i data-lucide="save" class="w-4 h-4 text-amber-400"></i> Save Banner
                            </button>
                        </form>
                    </div>
                </div>
            <?php endif; ?>

            <!-- TAB 6: GALLERY -->
            <div id="tab-admin-gallery" class="admin-tab-content hidden space-y-6">
                <div class="bg-white p-6 rounded-2xl shadow-sm border border-gray-100">
                    <div class="flex justify-between items-center mb-6 border-b border-gray-100 pb-4">
                        <div>
                            <h3 class="text-xl font-black text-gray-900 flex items-center gap-2">
                                <i data-lucide="image" class="w-6 h-6 text-amber-600"></i> School Photo Gallery
                            </h3>
                            <p class="text-xs text-gray-500 mt-1">High resolution photos published to the public school gallery.</p>
                        </div>
                        <button onclick="openModal('modal-upload-gallery');" class="px-4 py-2 bg-gray-900 text-amber-400 font-extrabold rounded-xl text-xs hover:bg-gray-800 shadow flex items-center gap-1.5">
                            <i data-lucide="plus" class="w-4 h-4"></i> Upload Photo
                        </button>
                    </div>
                    <?php if (!empty($allGallery)): ?>
                        <div class="grid grid-cols-2 md:grid-cols-3 lg:grid-cols-4 gap-4">
                            <?php foreach ($allGallery as $g): ?>
                                <div class="bg-white rounded-xl overflow-hidden border border-gray-200 hover:shadow-md transition-shadow group">
                                    <img src="<?= htmlspecialchars($g['file_path']) ?>" alt="<?= htmlspecialchars($g['title']) ?>"
                                         class="w-full h-44 object-cover bg-gray-100" loading="lazy">
                                    <div class="p-3.5">
                                        <div class="text-sm font-bold text-gray-900 truncate"><?= htmlspecialchars($g['title']) ?></div>
                                        <div class="text-xs text-gray-500 mt-1 flex justify-between items-center mb-2">
                                            <span class="uppercase font-extrabold text-amber-700"><?= htmlspecialchars($g['category']) ?></span>
                                            <span><?= format_thamani_date($g['uploaded_at'] ?? null) ?></span>
                                        </div>
                                        <div class="pt-2 border-t border-gray-100 flex justify-end">
                                            <form action="delete_item.php" method="post" class="inline" onsubmit="return confirm('Are you sure you want to delete photo <?= htmlspecialchars(addslashes($g['title'])) ?>?');">
                                                <input type="hidden" name="type" value="gallery">
                                                <input type="hidden" name="id" value="<?= (int)$g['id'] ?>">
                                                <input type="hidden" name="redirect_to" value="admin_dashboard.php?tab=tab-admin-gallery#tab-admin-gallery">
                                                <button type="submit" class="inline-flex items-center gap-1 px-2.5 py-1 bg-red-600 text-white font-bold rounded-lg text-xs hover:bg-red-700 transition-colors shadow-sm">
                                                    <i data-lucide="trash-2" class="w-3 h-3"></i> Delete
                                                </button>
                                            </form>
                                        </div>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php else: ?>
                        <p class="text-sm text-gray-500 py-12 text-center">No gallery photos uploaded yet.</p>
                    <?php endif; ?>
                </div>
            </div>

            <!-- TAB 7: CLASS & STREAM TIMETABLES ROSTER -->
            <div id="tab-admin-timetables" class="admin-tab-content hidden space-y-6">
                <div class="bg-white p-6 rounded-2xl shadow-sm border border-gray-100">
                    <div class="flex flex-wrap justify-between items-center mb-6 gap-4 border-b border-gray-100 pb-4">
                        <div>
                            <h3 class="text-xl font-black text-gray-900 flex items-center gap-2">
                                <i data-lucide="clock" class="w-6 h-6 text-amber-600"></i> Class & Stream Timetable Management
                            </h3>
                            <p class="text-xs text-gray-500 mt-1">Build weekly Monday–Sunday timetables with custom time slots, set global all-class programs, or import from Excel/Word tables.</p>
                        </div>
                        <div class="flex items-center gap-3 flex-wrap">
                            <button onclick="openBuilderTimetableModal();" class="px-4 py-2.5 bg-amber-600 text-white font-extrabold rounded-xl text-xs hover:bg-amber-700 shadow flex items-center gap-1.5 transition-transform hover:-translate-y-0.5">
                                <i data-lucide="plus-circle" class="w-4 h-4"></i> + Build / Import Timetable
                            </button>
                            <button onclick="openModal('modal-upload-timetable');" class="px-4 py-2.5 bg-gray-900 text-amber-400 font-extrabold rounded-xl text-xs hover:bg-gray-800 shadow flex items-center gap-1.5">
                                <i data-lucide="file-up" class="w-4 h-4"></i> Upload Document (PDF/Doc)
                            </button>
                        </div>
                    </div>

                    <div class="overflow-x-auto">
                        <table class="w-full text-left text-sm border-collapse" id="table-timetables">
                            <thead>
                                <tr class="bg-gray-100 text-gray-700 font-bold border-b border-gray-200">
                                    <th class="p-3.5">Timetable Title</th>
                                    <th class="p-3.5">Target Class & Stream</th>
                                    <th class="p-3.5">Schedule Type</th>
                                    <th class="p-3.5">Document Attachment</th>
                                    <th class="p-3.5">Created Date</th>
                                    <th class="p-3.5 text-right">Actions</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100">
                                <?php if (!empty($allClassTimetables)): ?>
                                    <?php foreach ($allClassTimetables as $tt): ?>
                                        <?php 
                                            $slots = json_decode($tt['schedule_json'] ?: '[]', true) ?: [];
                                            $slotCount = count($slots);
                                        ?>
                                        <tr class="hover:bg-gray-50">
                                            <td class="p-3.5 font-bold text-gray-900 flex items-center gap-2">
                                                <i data-lucide="calendar" class="w-4 h-4 text-amber-600"></i>
                                                <?= htmlspecialchars($tt['title']) ?>
                                            </td>
                                            <td class="p-3.5">
                                                <span class="px-2.5 py-1 rounded-full bg-amber-100 text-amber-900 font-extrabold text-xs border border-amber-200">
                                                    <?= htmlspecialchars($tt['class_level']) ?> (<?= htmlspecialchars($tt['stream']) ?>)
                                                </span>
                                            </td>
                                            <td class="p-3.5 text-xs text-gray-600 font-medium">
                                                <?php if ($slotCount > 0): ?>
                                                    <span class="inline-flex items-center gap-1 text-green-700 font-bold bg-green-50 px-2 py-0.5 rounded border border-green-200">
                                                        <i data-lucide="check-circle-2" class="w-3 h-3"></i> <?= $slotCount ?> Custom Time Slots (Mon–Sun)
                                                    </span>
                                                <?php else: ?>
                                                    <span class="text-gray-400 font-italic">Document Attachment Only</span>
                                                <?php endif; ?>
                                            </td>
                                            <td class="p-3.5 text-xs text-gray-600">
                                                <?php if (!empty($tt['file_path'])): ?>
                                                    <a href="<?= htmlspecialchars($tt['file_path']) ?>" target="_blank" download class="inline-flex items-center gap-1 text-amber-700 font-bold hover:underline">
                                                        <i data-lucide="download" class="w-3.5 h-3.5"></i> <?= htmlspecialchars($tt['file_name'] ?: 'Download Document') ?>
                                                    </a>
                                                <?php else: ?>
                                                    <span class="text-gray-400">—</span>
                                                <?php endif; ?>
                                            </td>
                                            <td class="p-3.5 text-xs text-gray-500 font-mono"><?= format_thamani_date($tt['created_at'] ?? null) ?></td>
                                            <td class="p-3.5 text-right whitespace-nowrap space-x-1">
                                                <?php if ($slotCount > 0): ?>
                                                    <button type="button" onclick="viewTimetableDetails(<?= htmlspecialchars(json_encode($tt), ENT_QUOTES, 'UTF-8') ?>);" class="inline-flex items-center gap-1 px-3 py-1.5 bg-gray-900 text-amber-400 font-bold rounded-xl text-xs hover:bg-gray-800 transition-colors shadow-sm">
                                                        <i data-lucide="eye" class="w-3.5 h-3.5"></i> View Grid
                                                    </button>
                                                <?php endif; ?>
                                                <form action="delete_item.php" method="post" class="inline" onsubmit="return confirm('Are you sure you want to delete timetable <?= htmlspecialchars(addslashes($tt['title'])) ?>?');">
                                                    <input type="hidden" name="type" value="timetable">
                                                    <input type="hidden" name="id" value="<?= (int)$tt['id'] ?>">
                                                    <input type="hidden" name="redirect_to" value="admin_dashboard.php?tab=tab-admin-timetables#tab-admin-timetables">
                                                    <button type="submit" class="inline-flex items-center gap-1 px-3 py-1.5 bg-red-600 text-white font-bold rounded-xl text-xs hover:bg-red-700 transition-colors shadow-sm">
                                                        <i data-lucide="trash-2" class="w-3.5 h-3.5"></i> Delete
                                                    </button>
                                                </form>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <tr><td colspan="6" class="p-8 text-center text-gray-500 text-sm">No class timetables published yet.</td></tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            <!-- TAB 8: TEACHER ON DUTY (TOD) ROSTER -->
            <div id="tab-admin-roster" class="admin-tab-content hidden space-y-6">
                <div class="bg-white p-6 rounded-2xl shadow-sm border border-gray-100">
                    <div class="flex flex-wrap justify-between items-center mb-6 gap-4 border-b border-gray-100 pb-4">
                        <div>
                            <h3 class="text-xl font-black text-gray-900 flex items-center gap-2">
                                <i data-lucide="calendar-check" class="w-6 h-6 text-brand-green"></i> Teacher On Duty (TOD) Roster Management
                            </h3>
                            <p class="text-xs text-gray-500 mt-1">Publish weekly duty rosters for Senior & Assistant duty teachers, supervision focus areas, and instructions.</p>
                        </div>
                        <button onclick="openModal('modal-add-duty-roster');" class="px-4 py-2.5 bg-brand-green text-white font-extrabold rounded-xl text-xs hover:bg-green-800 shadow flex items-center gap-1.5 transition-transform hover:-translate-y-0.5">
                            <i data-lucide="plus-circle" class="w-4 h-4"></i> + Add / Upload Duty Roster Entry
                        </button>
                    </div>

                    <div class="overflow-x-auto">
                        <table class="w-full text-left text-sm border-collapse">
                            <thead>
                                <tr class="bg-gray-100 text-gray-700 font-bold border-b border-gray-200">
                                    <th class="p-3.5">Week / Dates</th>
                                    <th class="p-3.5">Senior Duty Teacher</th>
                                    <th class="p-3.5">Assistant Duty Teacher</th>
                                    <th class="p-3.5">Primary Focus Area</th>
                                    <th class="p-3.5">Notes / Instructions</th>
                                    <th class="p-3.5 text-right">Actions</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100">
                                <?php if (!empty($allDutyRosters)): ?>
                                    <?php foreach ($allDutyRosters as $rItem): ?>
                                        <tr class="hover:bg-gray-50">
                                            <td class="p-3.5 font-bold text-brand-maroon whitespace-nowrap">
                                                <?= htmlspecialchars($rItem['week_title']) ?>
                                            </td>
                                            <td class="p-3.5 font-medium text-gray-900">
                                                <?= htmlspecialchars($rItem['senior_duty_teacher']) ?>
                                            </td>
                                            <td class="p-3.5 text-gray-700">
                                                <?= htmlspecialchars($rItem['assistant_duty_teacher'] ?: '—') ?>
                                            </td>
                                            <td class="p-3.5">
                                                <span class="px-2.5 py-1 rounded-md bg-amber-50 text-amber-900 font-bold text-xs border border-amber-200">
                                                    <?= htmlspecialchars($rItem['primary_focus_area']) ?>
                                                </span>
                                            </td>
                                            <td class="p-3.5 text-xs text-gray-600 max-w-xs">
                                                <?= htmlspecialchars($rItem['notes'] ?: '—') ?>
                                            </td>
                                            <td class="p-3.5 text-right whitespace-nowrap space-x-1">
                                                <button type="button" onclick="editDutyRoster(<?= htmlspecialchars(json_encode($rItem), ENT_QUOTES, 'UTF-8') ?>);" class="inline-flex items-center gap-1 px-3 py-1.5 bg-gray-900 text-amber-400 font-bold rounded-xl text-xs hover:bg-gray-800 transition-colors shadow-sm">
                                                    <i data-lucide="edit-3" class="w-3.5 h-3.5"></i> Edit
                                                </button>
                                                <form action="delete_item.php" method="post" class="inline" onsubmit="return confirm('Are you sure you want to delete this duty roster entry?');">
                                                    <input type="hidden" name="type" value="duty_roster">
                                                    <input type="hidden" name="id" value="<?= (int)$rItem['id'] ?>">
                                                    <input type="hidden" name="redirect_to" value="admin_dashboard.php?tab=tab-admin-roster#tab-admin-roster">
                                                    <button type="submit" class="inline-flex items-center gap-1 px-3 py-1.5 bg-red-600 text-white font-bold rounded-xl text-xs hover:bg-red-700 transition-colors shadow-sm">
                                                        <i data-lucide="trash-2" class="w-3.5 h-3.5"></i> Delete
                                                    </button>
                                                </form>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <tr>
                                        <td colspan="6" class="p-12 text-center text-gray-500 text-sm">
                                            No Teacher On Duty roster entries created yet. Click "+ Add / Upload Duty Roster Entry" to publish one.
                                        </td>
                                    </tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            <!-- TAB 9: ACADEMIC REPORTING CONTROL -->
            <div id="tab-admin-reporting" class="admin-tab-content <?= $activeAdminTab === 'tab-admin-reporting' ? '' : 'hidden' ?> space-y-6">

                <!-- Header Action Banner -->
                <div class="reporting-banner flex flex-col xl:flex-row xl:justify-between xl:items-center gap-6 bg-white p-6 sm:p-8 rounded-2xl shadow-sm border border-gray-200">
                    <div class="max-w-3xl">
                        <span class="bg-amber-50 text-amber-800 px-3 py-1 rounded-full text-xs font-bold uppercase tracking-wider inline-block mb-2">Academic Operations</span>
                        <h2 class="text-2xl sm:text-3xl font-bold text-gray-900">Academic Reporting & Marks Control</h2>
                        <p class="text-sm text-gray-600 mt-2">Manage marks entry windows, subject assignments, grading scales, and report publication.</p>
                    </div>
                </div>

                <!-- 1. Exam Reporting Windows Card -->
                <div class="bg-white p-5 sm:p-6 rounded-2xl shadow-sm border border-gray-200">
                    <div class="flex flex-col sm:flex-row sm:justify-between sm:items-end gap-4 mb-6 pb-4 border-b border-gray-100">
                        <div>
                            <h3 class="text-lg font-bold text-gray-900 flex items-center gap-2">
                                <i data-lucide="lock" class="w-5 h-5 text-amber-600"></i> Reporting Windows & Marks Locking
                            </h3>
                            <p class="text-sm text-gray-500 mt-1">Control whether teachers can enter or edit marks for specific exams & terms.</p>
                        </div>
                        <div class="flex flex-wrap items-center gap-3">
                            <a href="view_window_reports.php" class="px-4 py-2 bg-amber-500 text-gray-950 font-black rounded-xl text-xs hover:bg-amber-400 flex items-center gap-1.5 shadow-sm">
                                <i data-lucide="file-text" class="w-4 h-4"></i> View All Window Reports
                            </a>
                            <button onclick="openModal('modal-create-reporting-window');" class="px-4 py-3 bg-gray-900 text-white font-semibold rounded-xl text-sm hover:bg-gray-700 flex items-center gap-2 transition-colors">
                                <i data-lucide="plus" class="w-4 h-4"></i> Create Window
                            </button>
                        </div>
                    </div>

                    <div class="overflow-x-auto">
                        <table class="reporting-table reporting-table--windows w-full text-left text-xs border-collapse">
                            <thead>
                                <tr class="bg-gray-100 text-gray-700 font-extrabold uppercase tracking-wider text-[11px] border-b border-gray-200">
                                    <th class="p-3.5">Window Title</th>
                                    <th class="p-3.5">Academic Term & Year</th>
                                    <th class="p-3.5">Assessment Type</th>
                                    <th class="p-3.5">Teacher Entry Status</th>
                                    <th class="p-3.5">Student Publication</th>
                                    <th class="p-3.5">Stream Rank Status</th>
                                    <th class="p-3.5 text-right">Actions</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-200 font-medium">
                                <?php if (!empty($allReportingWindows)): ?>
                                    <?php foreach ($allReportingWindows as $rw): ?>
                                        <tr class="hover:bg-gray-50 transition-colors">
                                            <td class="p-3.5 font-bold text-gray-900 text-sm">
                                                <a href="view_window_reports.php?window_id=<?= (int)$rw['id'] ?>" class="text-gray-900 hover:text-amber-600 transition-colors flex items-center gap-1.5 font-black group">
                                                    <i data-lucide="folder-open" class="w-4 h-4 text-amber-500 group-hover:scale-110 transition-transform"></i>
                                                    <span><?= htmlspecialchars($rw['title']) ?></span>
                                                </a>
                                            </td>
                                            <td class="p-3.5 text-gray-700 font-semibold"><?= htmlspecialchars($rw['term']) ?> · <?= htmlspecialchars($rw['academic_year']) ?></td>
                                            <td class="p-3.5">
                                                <span class="px-2.5 py-1 rounded-lg bg-gray-200 font-bold text-gray-800 uppercase text-[10px]">
                                                    <?= htmlspecialchars($rw['assessment_type']) ?>
                                                </span>
                                            </td>
                                            <td class="p-3.5">
                                                <?php if (!empty($rw['is_open'])): ?>
                                                    <span class="inline-flex items-center gap-1 px-3 py-1 rounded-full text-xs font-black bg-green-100 text-green-800 border border-green-300">
                                                        <span class="w-2 h-2 rounded-full bg-green-600 animate-ping"></span> 🟢 OPEN for Entry
                                                    </span>
                                                <?php else: ?>
                                                    <span class="inline-flex items-center gap-1 px-3 py-1 rounded-full text-xs font-bold bg-red-100 text-red-800 border border-red-300">
                                                        🔒 CLOSED & Locked
                                                    </span>
                                                <?php endif; ?>
                                            </td>
                                            <td class="p-3.5">
                                                <?php if (!empty($rw['is_published'])): ?>
                                                    <span class="inline-flex items-center gap-1 px-3 py-1 rounded-full text-xs font-black bg-blue-100 text-blue-800 border border-blue-300">
                                                        📢 PUBLISHED to Students
                                                    </span>
                                                <?php else: ?>
                                                    <span class="inline-flex items-center gap-1 px-3 py-1 rounded-full text-xs font-bold bg-gray-100 text-gray-600 border border-gray-300">
                                                        Unpublished
                                                    </span>
                                                <?php endif; ?>
                                            </td>
                                            <td class="p-3.5">
                                                <?php if (!empty($rw['show_positions'])): ?>
                                                    <span class="block text-xs font-bold text-amber-700">📊 Ranks Visible</span>
                                                <?php else: ?>
                                                    <span class="block text-xs font-bold text-gray-400">Ranks Hidden</span>
                                                <?php endif; ?>
                                                <?php 
                                                $disabledStr = isset($rw['disabled_points_levels']) ? trim($rw['disabled_points_levels']) : '';
                                                $isAllDisabled = isset($rw['show_points']) && (int)$rw['show_points'] === 0;
                                                ?>
                                                <?php if ($isAllDisabled): ?>
                                                    <span class="block text-[10px] font-black text-red-600 uppercase">🚫 Points Disabled (All)</span>
                                                <?php elseif ($disabledStr !== ''): ?>
                                                    <span class="block text-[10px] font-black text-amber-700 uppercase" title="Disabled for: <?= htmlspecialchars($disabledStr) ?>">⚠️ Points Off: <?= htmlspecialchars($disabledStr) ?></span>
                                                <?php else: ?>
                                                    <span class="block text-[10px] font-bold text-green-700 uppercase">✓ Points Shown (All)</span>
                                                <?php endif; ?>
                                            </td>
                                            <td class="p-3.5">
                                                <div class="reporting-table-actions">
                                                    <!-- View Reports -->
                                                    <a href="view_window_reports.php?window_id=<?= (int)$rw['id'] ?>" class="px-3 py-1.5 bg-amber-500 text-gray-950 font-black rounded-lg text-xs hover:bg-amber-400 shadow-sm inline-flex items-center gap-1 transition-all">
                                                        <i data-lucide="file-text" class="w-3.5 h-3.5"></i> View Reports
                                                    </a>

                                                    <!-- Configure Points per Level Modal Trigger -->
                                                    <button type="button" 
                                                            onclick="openPointsConfigModal(<?= (int)$rw['id'] ?>, '<?= htmlspecialchars(addslashes($rw['title']), ENT_QUOTES) ?>', <?= (int)($rw['show_points'] ?? 1) ?>, '<?= htmlspecialchars(addslashes($rw['disabled_points_levels'] ?? ''), ENT_QUOTES) ?>')" 
                                                            class="px-2.5 py-1.5 rounded-lg text-xs font-bold bg-gray-900 text-amber-400 hover:bg-gray-800 shadow-sm inline-flex items-center gap-1 transition-all">
                                                        <i data-lucide="sliders" class="w-3.5 h-3.5"></i> Points per Level
                                                    </button>

                                                    <!-- Toggle Open/Close -->
                                                    <form action="admin_reporting_actions.php" method="post" class="inline">
                                                        <input type="hidden" name="action" value="toggle_window_open">
                                                        <input type="hidden" name="window_id" value="<?= (int)$rw['id'] ?>">
                                                        <input type="hidden" name="status" value="<?= !empty($rw['is_open']) ? 0 : 1 ?>">
                                                        <button type="submit" class="px-2.5 py-1.5 rounded-lg text-xs font-bold shadow-sm border <?= !empty($rw['is_open']) ? 'bg-red-50 text-red-700 border-red-200 hover:bg-red-100' : 'bg-green-50 text-green-700 border-green-200 hover:bg-green-100' ?>">
                                                            <?= !empty($rw['is_open']) ? '🔒 Close' : '🟢 Open' ?>
                                                        </button>
                                                    </form>

                                                    <!-- Toggle Publish -->
                                                    <form action="admin_reporting_actions.php" method="post" class="inline" onsubmit="return confirmReportSmsPublish(this, <?= (int)$reportSmsRecipientCounts[(int)$rw['id']] ?>);">
                                                        <input type="hidden" name="action" value="toggle_window_published">
                                                        <input type="hidden" name="window_id" value="<?= (int)$rw['id'] ?>">
                                                        <input type="hidden" name="status" value="<?= !empty($rw['is_published']) ? 0 : 1 ?>">
                                                        <?php if (empty($rw['is_published'])): ?>
                                                            <label class="inline-flex items-center gap-1.5 px-2.5 py-1.5 rounded-lg text-[11px] font-bold bg-emerald-50 text-emerald-800 border border-emerald-200">
                                                                <input type="checkbox" name="send_sms" value="1" checked>
                                                                SMS parents
                                                            </label>
                                                        <?php endif; ?>
                                                        <button type="submit" class="px-2.5 py-1.5 rounded-lg text-xs font-bold shadow-sm border <?= !empty($rw['is_published']) ? 'bg-gray-100 text-gray-700 border-gray-300' : 'bg-blue-600 text-white border-blue-600 hover:bg-blue-700' ?>">
                                                            <?= !empty($rw['is_published']) ? 'Unpublish' : '📢 Publish' ?>
                                                        </button>
                                                    </form>

                                                    <!-- Toggle Positions -->
                                                    <form action="admin_reporting_actions.php" method="post" class="inline">
                                                        <input type="hidden" name="action" value="toggle_show_positions">
                                                        <input type="hidden" name="window_id" value="<?= (int)$rw['id'] ?>">
                                                        <input type="hidden" name="status" value="<?= !empty($rw['show_positions']) ? 0 : 1 ?>">
                                                        <button type="submit" class="px-2.5 py-1.5 rounded-lg text-xs font-bold bg-amber-50 text-amber-800 border border-amber-200 hover:bg-amber-100">
                                                            <?= !empty($rw['show_positions']) ? 'Hide Ranks' : 'Show Ranks' ?>
                                                        </button>
                                                    </form>

                                                    <!-- Delete -->
                                                    <form action="admin_reporting_actions.php" method="post" class="inline" onsubmit="return confirm('Delete this reporting window?');">
                                                        <input type="hidden" name="action" value="delete_window">
                                                        <input type="hidden" name="window_id" value="<?= (int)$rw['id'] ?>">
                                                        <button type="submit" class="p-1.5 bg-red-600 text-white rounded-lg hover:bg-red-700">
                                                            <i data-lucide="trash-2" class="w-3.5 h-3.5"></i>
                                                        </button>
                                                    </form>
                                                </div>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <tr>
                                        <td colspan="7" class="p-10 text-center text-gray-500">
                                            No reporting windows created yet. Click "+ Create Reporting Window" above.
                                        </td>
                                    </tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

                <!-- 2. Subject Teacher Allocations Card -->
                <div class="bg-white p-5 sm:p-6 rounded-2xl shadow-sm border border-gray-200">
                    <div class="flex flex-col sm:flex-row sm:justify-between sm:items-end gap-4 mb-6 pb-4 border-b border-gray-100">
                        <div>
                            <h3 class="text-lg font-bold text-gray-900 flex items-center gap-2">
                                <i data-lucide="user-check" class="w-5 h-5 text-amber-600"></i> Subject Teacher Allocations (Per Class & Stream)
                            </h3>
                            <p class="text-sm text-gray-500 mt-1">Assign teachers to specific subjects for individual classes & streams (e.g. Mathematics in S1 Stream A).</p>
                        </div>
                        <button onclick="openModal('modal-assign-subject-teacher');" class="px-4 py-3 bg-gray-900 text-white font-semibold rounded-xl text-sm hover:bg-gray-700 flex items-center gap-2 transition-colors">
                            <i data-lucide="plus" class="w-4 h-4"></i> Assign Teacher
                        </button>
                    </div>

                    <div class="overflow-x-auto">
                        <table class="reporting-table reporting-table--assignments w-full text-left text-xs border-collapse">
                            <thead>
                                <tr class="bg-gray-100 text-gray-700 font-extrabold uppercase tracking-wider text-[11px] border-b border-gray-200">
                                    <th class="p-3.5">Class Level</th>
                                    <th class="p-3.5">Stream</th>
                                    <th class="p-3.5">Subject</th>
                                    <th class="p-3.5">Assigned Teacher</th>
                                    <th class="p-3.5">Staff ID</th>
                                    <th class="p-3.5 text-right">Actions</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-200 font-medium">
                                <?php if (!empty($allSubjectAssignments)): ?>
                                    <?php foreach ($allSubjectAssignments as $sa): ?>
                                        <tr class="hover:bg-gray-50 transition-colors">
                                            <td class="p-3.5 font-bold text-gray-900"><?= htmlspecialchars($sa['class_level']) ?></td>
                                            <td class="p-3.5 font-bold text-brand-green"><?= htmlspecialchars($sa['stream']) ?></td>
                                            <td class="p-3.5 font-black text-amber-700"><?= htmlspecialchars($sa['subject']) ?></td>
                                            <td class="p-3.5 font-bold text-gray-800"><?= htmlspecialchars($sa['teacher_name'] ?: 'Unassigned Staff') ?></td>
                                            <td class="p-3.5 font-mono text-gray-500"><?= htmlspecialchars($sa['staff_id'] ?: 'N/A') ?></td>
                                            <td class="p-3.5 text-right">
                                                <form action="admin_reporting_actions.php" method="post" class="inline" onsubmit="return confirm('Remove this subject assignment?');">
                                                    <input type="hidden" name="action" value="delete_subject_assignment">
                                                    <input type="hidden" name="assignment_id" value="<?= (int)$sa['id'] ?>">
                                                    <button type="submit" class="px-3 py-1 bg-red-50 text-red-700 hover:bg-red-100 font-bold rounded-lg text-xs border border-red-200">
                                                        Remove Assignment
                                                    </button>
                                                </form>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <tr>
                                        <td colspan="6" class="p-10 text-center text-gray-500">
                                            No subject teacher assignments created yet. Click "+ Assign Subject Teacher" to link teachers to subjects.
                                        </td>
                                    </tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

                <!-- 3. Customizable Grading Scales Card -->
                <div class="bg-white p-5 sm:p-6 rounded-2xl shadow-sm border border-gray-200">
                    <div class="flex flex-col sm:flex-row sm:justify-between sm:items-end gap-4 mb-6 pb-4 border-b border-gray-100">
                        <div>
                            <h3 class="text-lg font-bold text-gray-900 flex items-center gap-2">
                                <i data-lucide="sliders" class="w-5 h-5 text-amber-600"></i> Customizable Grading Scales Engine
                            </h3>
                            <p class="text-sm text-gray-500 mt-1">Configure mark percentage ranges, grades (e.g. D1–F9, A–F), points, and default remarks.</p>
                        </div>
                        <button onclick="openModal('modal-add-grading-scale');" class="px-4 py-3 bg-gray-900 text-white font-semibold rounded-xl text-sm hover:bg-gray-700 flex items-center gap-2 transition-colors">
                            <i data-lucide="plus" class="w-4 h-4"></i> Add Grade Rule
                        </button>
                    </div>

                    <div class="overflow-x-auto">
                        <table class="reporting-table reporting-table--grading w-full text-left text-xs border-collapse">
                            <thead>
                                <tr class="bg-gray-100 text-gray-700 font-extrabold uppercase tracking-wider text-[11px] border-b border-gray-200">
                                    <th class="p-3.5">Education Level</th>
                                    <th class="p-3.5">Scale Name</th>
                                    <th class="p-3.5 text-center">Score Range (%)</th>
                                    <th class="p-3.5 text-center">Grade</th>
                                    <th class="p-3.5 text-center">Points</th>
                                    <th class="p-3.5">Default Remark</th>
                                    <th class="p-3.5 text-right">Actions</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-200 font-medium">
                                <?php if (!empty($allGradingScales)): ?>
                                    <?php foreach ($allGradingScales as $gs): ?>
                                        <tr class="hover:bg-gray-50 transition-colors">
                                            <td class="p-3.5 font-bold text-gray-900"><?= htmlspecialchars($gs['education_level']) ?></td>
                                            <td class="p-3.5 font-semibold text-gray-700"><?= htmlspecialchars($gs['scale_name']) ?></td>
                                            <td class="p-3.5 text-center font-mono font-bold text-brand-green"><?= $gs['min_score'] ?>% - <?= $gs['max_score'] ?>%</td>
                                            <td class="p-3.5 text-center">
                                                <span class="px-2.5 py-1 rounded bg-amber-100 text-amber-900 font-black">
                                                    <?= htmlspecialchars($gs['grade']) ?>
                                                </span>
                                            </td>
                                            <td class="p-3.5 text-center font-bold text-gray-800"><?= $gs['points'] ?></td>
                                            <td class="p-3.5 text-gray-600 italic"><?= htmlspecialchars($gs['remark']) ?></td>
                                            <td class="p-3.5 text-right">
                                                <form action="admin_reporting_actions.php" method="post" class="inline" onsubmit="return confirm('Delete this grade boundary rule?');">
                                                    <input type="hidden" name="action" value="delete_grading_scale">
                                                    <input type="hidden" name="scale_id" value="<?= (int)$gs['id'] ?>">
                                                    <button type="submit" class="p-1.5 bg-red-600 text-white rounded-lg hover:bg-red-700">
                                                        <i data-lucide="trash-2" class="w-3.5 h-3.5"></i>
                                                    </button>
                                                </form>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <tr>
                                        <td colspan="7" class="p-10 text-center text-gray-500">
                                            No custom grade rules saved. System is using default UNEB D1–F9 (O-Level) & A–F (A-Level) scales.
                                        </td>
                                    </tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

                <!-- 4. System Streams & Class Divisions Card -->
                <div class="bg-white p-5 sm:p-6 rounded-2xl shadow-sm border border-gray-200">
                    <div class="flex flex-wrap justify-between items-center mb-6 pb-4 border-b border-gray-100 gap-3">
                        <div>
                            <h3 class="text-lg font-bold text-gray-900 flex items-center gap-2">
                                <i data-lucide="layers" class="w-5 h-5 text-amber-600"></i> System Streams & Class Divisions Management
                            </h3>
                            <p class="text-sm text-gray-500 mt-1">Add new custom streams, edit existing stream names/codes, or toggle active system status across all forms and report cards.</p>
                        </div>
                        <button onclick="openModal('modal-add-stream');" class="px-4 py-3 bg-gray-900 text-white font-semibold rounded-xl text-sm hover:bg-gray-700 flex items-center gap-2 transition-colors">
                            <i data-lucide="plus-circle" class="w-4 h-4"></i> + Add Custom Stream
                        </button>
                    </div>

                    <div class="overflow-x-auto">
                        <table class="reporting-table reporting-table--streams w-full text-left text-xs border-collapse">
                            <thead>
                                <tr class="bg-gray-100 text-gray-700 font-extrabold uppercase tracking-wider text-[11px] border-b border-gray-200">
                                    <th class="p-3.5">Stream Name</th>
                                    <th class="p-3.5">Stream Code</th>
                                    <th class="p-3.5">Description</th>
                                    <th class="p-3.5">System Status</th>
                                    <th class="p-3.5 text-right">Actions</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-200 font-medium">
                                <?php if (!empty($allSystemStreamsDetails)): ?>
                                    <?php foreach ($allSystemStreamsDetails as $strmDetail): ?>
                                        <tr class="hover:bg-gray-50 transition-colors">
                                            <td class="p-3.5 font-bold text-gray-900 text-sm flex items-center gap-2">
                                                <span class="w-2.5 h-2.5 rounded-full <?= !empty($strmDetail['is_active']) ? 'bg-green-500' : 'bg-gray-400' ?>"></span>
                                                <?= htmlspecialchars($strmDetail['stream_name']) ?>
                                            </td>
                                            <td class="p-3.5 font-mono font-bold text-amber-900"><?= htmlspecialchars($strmDetail['stream_code'] ?: '—') ?></td>
                                            <td class="p-3.5 text-gray-600"><?= htmlspecialchars($strmDetail['description'] ?: 'Standard class division stream') ?></td>
                                            <td class="p-3.5">
                                                <?php if (!empty($strmDetail['is_active'])): ?>
                                                    <span class="inline-flex items-center gap-1 px-2.5 py-1 rounded-full text-[10px] font-black bg-green-100 text-green-800 border border-green-300">
                                                        🟢 ACTIVE
                                                    </span>
                                                <?php else: ?>
                                                    <span class="inline-flex items-center gap-1 px-2.5 py-1 rounded-full text-[10px] font-bold bg-gray-100 text-gray-600 border border-gray-300">
                                                        🔒 INACTIVE
                                                    </span>
                                                <?php endif; ?>
                                            </td>
                                            <td class="p-3.5 text-right space-x-1 whitespace-nowrap">
                                                <button type="button" onclick="editCustomStream(<?= htmlspecialchars(json_encode($strmDetail), ENT_QUOTES, 'UTF-8') ?>);" class="px-2.5 py-1.5 rounded-lg text-xs font-bold bg-gray-900 text-amber-400 hover:bg-gray-800 shadow-sm border border-gray-800">
                                                    ✏️ Edit
                                                </button>
                                                <form action="admin_reporting_actions.php" method="post" class="inline">
                                                    <input type="hidden" name="action" value="toggle_stream_status">
                                                    <input type="hidden" name="stream_id" value="<?= (int)$strmDetail['id'] ?>">
                                                    <input type="hidden" name="status" value="<?= !empty($strmDetail['is_active']) ? 0 : 1 ?>">
                                                    <button type="submit" class="px-2.5 py-1.5 rounded-lg text-xs font-bold shadow-sm border <?= !empty($strmDetail['is_active']) ? 'bg-amber-50 text-amber-800 border-amber-200 hover:bg-amber-100' : 'bg-green-50 text-green-700 border-green-200 hover:bg-green-100' ?>">
                                                        <?= !empty($strmDetail['is_active']) ? 'Deactivate' : 'Activate' ?>
                                                    </button>
                                                </form>
                                                <form action="admin_reporting_actions.php" method="post" class="inline" onsubmit="return confirm('Delete stream \'<?= htmlspecialchars($strmDetail['stream_name'], ENT_QUOTES) ?>\'?');">
                                                    <input type="hidden" name="action" value="delete_stream">
                                                    <input type="hidden" name="stream_id" value="<?= (int)$strmDetail['id'] ?>">
                                                    <button type="submit" class="p-1.5 bg-red-600 text-white rounded-lg hover:bg-red-700">
                                                        <i data-lucide="trash-2" class="w-3.5 h-3.5"></i>
                                                    </button>
                                                </form>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <tr>
                                        <td colspan="5" class="p-10 text-center text-gray-500">
                                            No custom streams created yet. Click "+ Add Custom Stream" above.
                                        </td>
                                    </tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

            </div>

        </section>
    </main>

    <!-- MODAL 1: ADD TEACHER -->
    <div id="modal-add-teacher" class="fixed inset-0 bg-black/70 z-50 flex items-center justify-center p-3 sm:p-6 hidden overflow-hidden backdrop-blur-sm">
        <div class="bg-white rounded-2xl max-w-lg w-full shadow-2xl max-h-[90vh] flex flex-col border border-gray-100 overflow-hidden my-auto">
            <div class="px-6 py-4 border-b border-gray-100 flex justify-between items-center bg-white flex-shrink-0">
                <h3 class="text-base sm:text-lg font-bold text-gray-900 flex items-center gap-2">
                    <i data-lucide="user-plus" class="w-5 h-5 text-amber-600"></i> Register New Teacher
                </h3>
                <button onclick="closeModal('modal-add-teacher');" class="text-gray-400 hover:text-gray-600 p-1 rounded-lg hover:bg-gray-100"><i data-lucide="x" class="w-5 h-5"></i></button>
            </div>
            <form action="admin_add_teacher.php" method="post" class="flex flex-col flex-grow overflow-hidden min-h-0">
                <div class="p-6 space-y-4 overflow-y-auto flex-grow min-h-0">
                    <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                        <div>
                            <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Full Name <span class="text-amber-600">*</span></label>
                            <input type="text" name="full_name" required placeholder="e.g. Dr. Sarah Namubiru" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-amber-500 focus:outline-none">
                        </div>
                        <div>
                            <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Staff ID <span class="text-amber-600">*</span></label>
                            <input type="text" name="staff_id" required placeholder="e.g. TSC-2026-009" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-amber-500 focus:outline-none">
                        </div>
                    </div>
                    <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
                        <div>
                            <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Email Address <span class="text-amber-600">*</span></label>
                            <input type="email" name="email" required placeholder="teacher@thamani.ac.ug" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-amber-500 focus:outline-none">
                        </div>
                        <div>
                            <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Phone Number (SMS)</label>
                            <input type="tel" name="phone" placeholder="0772 123 456" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-amber-500 focus:outline-none">
                        </div>
                        <div>
                            <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Department</label>
                            <input type="text" name="department" placeholder="e.g. Science & Technology" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-amber-500 focus:outline-none">
                        </div>
                    </div>

                    <!-- ELEVATED ROLE: CLASS TEACHER ASSIGNMENT -->
                    <div class="p-4 bg-amber-50/70 border border-amber-200 rounded-xl space-y-3">
                        <label class="flex items-center gap-2 cursor-pointer">
                            <input type="checkbox" name="is_class_teacher" id="add_is_class_teacher" value="1" onchange="toggleAddClassTeacherSelect(this.checked);" class="w-4 h-4 text-amber-600 rounded focus:ring-amber-500">
                            <span class="text-xs font-black text-amber-950 uppercase flex items-center gap-1.5">
                                <i data-lucide="award" class="w-4 h-4 text-amber-600"></i> Assign Elevated Role: Class Teacher
                            </span>
                        </label>
                        <div id="add_class_teacher_wrapper" class="hidden pl-6 space-y-2">
                            <div class="grid grid-cols-2 gap-3">
                                <div>
                                    <label class="block text-[11px] font-bold text-amber-900 uppercase">Assigned Class / Form <span class="text-amber-600">*</span></label>
                                    <select name="class_teacher_of" class="w-full px-3 py-2 border border-amber-300 rounded-lg text-sm bg-white focus:ring-2 focus:ring-amber-500">
                                        <option value="Senior 1">Senior 1</option>
                                        <option value="Senior 2">Senior 2</option>
                                        <option value="Senior 3">Senior 3</option>
                                        <option value="Senior 4">Senior 4</option>
                                        <option value="Senior 5">Senior 5</option>
                                        <option value="Senior 6">Senior 6</option>
                                    </select>
                                </div>
                                <div>
                                    <label class="block text-[11px] font-bold text-amber-900 uppercase">Assigned Stream <span class="text-amber-600">*</span></label>
                                    <select name="class_teacher_stream" class="w-full px-3 py-2 border border-amber-300 rounded-lg text-sm bg-white focus:ring-2 focus:ring-amber-500">
                                        <?php foreach ($systemStreamsList as $strmOpt): ?>
                                            <option value="<?= htmlspecialchars($strmOpt) ?>"><?= htmlspecialchars($strmOpt) ?></option>
                                        <?php endforeach; ?>
                                        <option value="All Streams">All Streams</option>
                                    </select>
                                </div>
                            </div>
                            <p class="text-[11px] text-amber-800">Class Teachers are assigned to an individual stream in a class to take daily stream attendance registers and post class announcements.</p>
                        </div>
                    </div>

                    <!-- SPECIAL PERMISSION: ENROLLMENT ACCESS -->
                    <div class="p-3.5 bg-blue-50/70 border border-blue-200 rounded-xl">
                        <label class="flex items-center gap-2 cursor-pointer">
                            <input type="checkbox" name="can_view_enrollments" id="add_can_view_enrollments" value="1" class="w-4 h-4 text-blue-600 rounded focus:ring-blue-500">
                            <span class="text-xs font-bold text-blue-950 flex items-center gap-1.5">
                                <i data-lucide="shield-check" class="w-4 h-4 text-blue-600"></i> Admin Permission: Permit teacher to view enrolling/pending applicants
                            </span>
                        </label>
                    </div>

                    <!-- SPECIAL PERMISSION: TOD ROSTER ACCESS -->
                    <div class="p-3.5 bg-emerald-50/70 border border-emerald-200 rounded-xl">
                        <label class="flex items-center gap-2 cursor-pointer">
                            <input type="checkbox" name="can_manage_duty_roster" id="add_can_manage_duty_roster" value="1" class="w-4 h-4 text-emerald-600 rounded focus:ring-emerald-500">
                            <span class="text-xs font-bold text-emerald-950 flex items-center gap-1.5">
                                <i data-lucide="calendar-check" class="w-4 h-4 text-emerald-600"></i> Admin Permission: Permit teacher to upload & manage Teacher On Duty (TOD) Roster
                            </span>
                        </label>
                    </div>

                    <div class="p-3.5 bg-rose-50/70 border border-rose-200 rounded-xl">
                        <label class="flex items-center gap-2 cursor-pointer">
                            <input type="checkbox" name="can_send_sms" id="add_can_send_sms" value="1" class="w-4 h-4 text-rose-600 rounded focus:ring-rose-500">
                            <span class="text-xs font-bold text-rose-950 flex items-center gap-1.5">
                                <i data-lucide="message-square" class="w-4 h-4 text-rose-600"></i> Admin Permission: Permit teacher to send SMS
                            </span>
                        </label>
                    </div>

                    <!-- SUBJECTS TAUGHT FOR AUTOMATIC ALLOCATION -->
                    <div class="p-4 bg-amber-50/50 border border-amber-200 rounded-xl space-y-2">
                        <label class="block text-xs font-black text-amber-950 uppercase flex items-center gap-1.5">
                            <i data-lucide="book-open" class="w-4 h-4 text-amber-600"></i> Subjects Taught by this Teacher <span class="text-amber-600">*</span>
                        </label>
                        <p class="text-[11px] text-amber-800">Select up to 2 subjects. Allocations per class & stream will be generated automatically.</p>
                        <div class="grid grid-cols-2 sm:grid-cols-3 gap-2 pt-1">
                            <?php foreach ($ugSubjects as $subOpt): ?>
                                <label class="flex items-center gap-2 p-2 border border-amber-200/80 bg-white rounded-lg text-xs hover:bg-amber-100/50 cursor-pointer">
                                    <input type="checkbox" name="subjects_taught[]" value="<?= htmlspecialchars($subOpt, ENT_QUOTES, 'UTF-8') ?>" class="teacher-subject-cb text-amber-600 rounded focus:ring-amber-500">
                                    <span class="font-medium text-gray-800"><?= $subOpt ?></span>
                                </label>
                            <?php endforeach; ?>
                        </div>
                        <p class="text-[11px] font-semibold text-amber-900">Select a maximum of 2 subjects.</p>
                    </div>

                    <!-- CLASSES TAUGHT -->
                    <div>
                        <label class="block text-xs font-bold text-gray-700 uppercase mb-2">Classes Taught by this Teacher <span class="text-amber-600">*</span></label>
                        <div class="grid grid-cols-2 sm:grid-cols-3 gap-2">
                            <?php foreach (['Senior 1', 'Senior 2', 'Senior 3', 'Senior 4', 'Senior 5', 'Senior 6'] as $cOption): ?>
                                <label class="flex items-center gap-2 p-2 border border-gray-200 rounded-lg text-xs hover:bg-gray-50 cursor-pointer">
                                    <input type="checkbox" name="classes_taught[]" value="<?= $cOption ?>" class="teacher-class-cb text-amber-600 rounded focus:ring-amber-500">
                                    <span class="font-medium text-gray-800"><?= $cOption ?></span>
                                </label>
                            <?php endforeach; ?>
                        </div>
                        <p class="mt-1 text-[11px] font-semibold text-gray-600">Select a maximum of 3 classes.</p>
                    </div>

                    <!-- STREAMS TAUGHT -->
                    <div>
                        <label class="block text-xs font-bold text-gray-700 uppercase mb-2">Streams Taught by this Teacher</label>
                        <div class="grid grid-cols-2 sm:grid-cols-4 gap-2">
                            <?php foreach ($systemStreamsList as $strmOpt): ?>
                                <label class="flex items-center gap-2 p-2 border border-gray-200 rounded-lg text-xs hover:bg-gray-50 cursor-pointer">
                                    <input type="checkbox" name="streams_taught[]" value="<?= htmlspecialchars($strmOpt) ?>" checked class="text-amber-600 rounded focus:ring-amber-500">
                                    <span class="font-medium text-gray-800"><?= htmlspecialchars($strmOpt) ?></span>
                                </label>
                            <?php endforeach; ?>
                        </div>
                    </div>

                    <div class="bg-gradient-to-r from-amber-500/10 via-amber-400/5 to-amber-500/10 p-3.5 rounded-xl border border-amber-300 text-xs text-amber-950 font-medium space-y-1">
                        <div class="font-black text-amber-900 flex items-center gap-1.5">
                            <i data-lucide="sparkles" class="w-4 h-4 text-amber-600"></i> Automatic Allocation Engine:
                        </div>
                        <p class="text-[11px] text-amber-800">Saving this teacher will automatically create Subject Allocations per Class & Stream under <strong>Academic Reporting Control</strong>. Default login password: <strong class="font-mono bg-white px-1 py-0.5 rounded border border-amber-200">Admin@2026</strong>.</p>
                    </div>
                </div>
                <div class="px-6 py-4 border-t border-gray-100 bg-gray-50 flex-shrink-0 flex gap-3">
                    <button type="submit" class="flex-1 py-3 bg-gray-900 text-amber-400 font-extrabold rounded-xl hover:bg-gray-800 text-xs flex items-center justify-center gap-2 shadow">
                        <i data-lucide="user-check" class="w-4 h-4"></i> Save Teacher
                    </button>
                    <button type="button" onclick="closeModal('modal-add-teacher');" class="w-28 py-3 border-2 border-gray-200 text-gray-600 font-bold rounded-xl hover:bg-gray-50 text-xs">Cancel</button>
                </div>
            </form>
        </div>
    </div>

    <!-- MODAL 1B: EDIT TEACHER DETAILS & ELEVATED ROLES -->
    <div id="modal-edit-teacher" class="fixed inset-0 bg-black/70 z-50 flex items-center justify-center p-3 sm:p-6 hidden overflow-hidden backdrop-blur-sm">
        <div class="bg-white rounded-2xl max-w-lg w-full shadow-2xl max-h-[90vh] flex flex-col border border-gray-100 overflow-hidden my-auto">
            <div class="px-6 py-4 border-b border-gray-100 flex justify-between items-center bg-white flex-shrink-0">
                <h3 class="text-base sm:text-lg font-bold text-gray-900 flex items-center gap-2">
                    <i data-lucide="edit-3" class="w-5 h-5 text-amber-600"></i> Edit Teacher Profile & Roles
                </h3>
                <button onclick="closeModal('modal-edit-teacher');" class="text-gray-400 hover:text-gray-600 p-1 rounded-lg hover:bg-gray-100"><i data-lucide="x" class="w-5 h-5"></i></button>
            </div>
            <form action="admin_edit_teacher.php" method="post" class="flex flex-col flex-grow overflow-hidden min-h-0">
                <input type="hidden" name="id" id="edit_teacher_id">
                <div class="p-6 space-y-4 overflow-y-auto flex-grow min-h-0">
                    <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                        <div>
                            <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Full Name <span class="text-amber-600">*</span></label>
                            <input type="text" name="full_name" id="edit_full_name" required class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-amber-500 focus:outline-none">
                        </div>
                        <div>
                            <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Staff ID <span class="text-amber-600">*</span></label>
                            <input type="text" name="staff_id" id="edit_staff_id" required class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-amber-500 focus:outline-none">
                        </div>
                    </div>
                    <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
                        <div>
                            <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Email Address <span class="text-amber-600">*</span></label>
                            <input type="email" name="email" id="edit_email" required class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-amber-500 focus:outline-none">
                        </div>
                        <div>
                            <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Phone Number (SMS)</label>
                            <input type="tel" name="phone" id="edit_phone" placeholder="0772 123 456" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-amber-500 focus:outline-none">
                        </div>
                        <div>
                            <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Department</label>
                            <input type="text" name="department" id="edit_department" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-amber-500 focus:outline-none">
                        </div>
                    </div>

                    <!-- EDIT ELEVATED ROLE: CLASS TEACHER ASSIGNMENT -->
                    <div class="p-4 bg-amber-50/70 border border-amber-200 rounded-xl space-y-3">
                        <label class="flex items-center gap-2 cursor-pointer">
                            <input type="checkbox" name="is_class_teacher" id="edit_is_class_teacher" value="1" onchange="toggleEditClassTeacherSelect(this.checked);" class="w-4 h-4 text-amber-600 rounded focus:ring-amber-500">
                            <span class="text-xs font-black text-amber-950 uppercase flex items-center gap-1.5">
                                <i data-lucide="award" class="w-4 h-4 text-amber-600"></i> Elevated Role: Class Teacher
                            </span>
                        </label>
                        <div id="edit_class_teacher_wrapper" class="hidden pl-6 space-y-2">
                            <div class="grid grid-cols-2 gap-3">
                                <div>
                                    <label class="block text-[11px] font-bold text-amber-900 uppercase">Assigned Class / Form</label>
                                    <select name="class_teacher_of" id="edit_class_teacher_of" class="w-full px-3 py-2 border border-amber-300 rounded-lg text-sm bg-white focus:ring-2 focus:ring-amber-500">
                                        <option value="Senior 1">Senior 1</option>
                                        <option value="Senior 2">Senior 2</option>
                                        <option value="Senior 3">Senior 3</option>
                                        <option value="Senior 4">Senior 4</option>
                                        <option value="Senior 5">Senior 5</option>
                                        <option value="Senior 6">Senior 6</option>
                                    </select>
                                </div>
                                <div>
                                    <label class="block text-[11px] font-bold text-amber-900 uppercase">Assigned Stream</label>
                                    <select name="class_teacher_stream" id="edit_class_teacher_stream" class="w-full px-3 py-2 border border-amber-300 rounded-lg text-sm bg-white focus:ring-2 focus:ring-amber-500">
                                        <?php foreach ($systemStreamsList as $strmOpt): ?>
                                            <option value="<?= htmlspecialchars($strmOpt) ?>"><?= htmlspecialchars($strmOpt) ?></option>
                                        <?php endforeach; ?>
                                        <option value="All Streams">All Streams</option>
                                    </select>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- EDIT ENROLLMENT ACCESS PERMISSION -->
                    <div class="p-3.5 bg-blue-50/70 border border-blue-200 rounded-xl">
                        <label class="flex items-center gap-2 cursor-pointer">
                            <input type="checkbox" name="can_view_enrollments" id="edit_can_view_enrollments" value="1" class="w-4 h-4 text-blue-600 rounded focus:ring-blue-500">
                            <span class="text-xs font-bold text-blue-950 flex items-center gap-1.5">
                                <i data-lucide="shield-check" class="w-4 h-4 text-blue-600"></i> Admin Permission: Permit teacher to view enrolling/pending applicants
                            </span>
                        </label>
                    </div>

                    <!-- EDIT TOD ROSTER ACCESS PERMISSION -->
                    <div class="p-3.5 bg-emerald-50/70 border border-emerald-200 rounded-xl">
                        <label class="flex items-center gap-2 cursor-pointer">
                            <input type="checkbox" name="can_manage_duty_roster" id="edit_can_manage_duty_roster" value="1" class="w-4 h-4 text-emerald-600 rounded focus:ring-emerald-500">
                            <span class="text-xs font-bold text-emerald-950 flex items-center gap-1.5">
                                <i data-lucide="calendar-check" class="w-4 h-4 text-emerald-600"></i> Admin Permission: Permit teacher to upload & manage Teacher On Duty (TOD) Roster
                            </span>
                        </label>
                    </div>

                    <div class="p-3.5 bg-rose-50/70 border border-rose-200 rounded-xl">
                        <label class="flex items-center gap-2 cursor-pointer">
                            <input type="checkbox" name="can_send_sms" id="edit_can_send_sms" value="1" class="w-4 h-4 text-rose-600 rounded focus:ring-rose-500">
                            <span class="text-xs font-bold text-rose-950 flex items-center gap-1.5">
                                <i data-lucide="message-square" class="w-4 h-4 text-rose-600"></i> Admin Permission: Permit teacher to send SMS
                            </span>
                        </label>
                    </div>

                    <!-- EDIT SUBJECTS TAUGHT -->
                    <div class="p-4 bg-amber-50/50 border border-amber-200 rounded-xl space-y-2">
                        <label class="block text-xs font-black text-amber-950 uppercase">Subjects Taught</label>
                        <p class="text-[11px] text-amber-800">Select up to 2 subjects.</p>
                        <div class="grid grid-cols-2 sm:grid-cols-3 gap-2 pt-1">
                            <?php foreach ($ugSubjects as $subOpt): ?>
                                <label class="flex items-center gap-2 p-2 border border-amber-200/80 bg-white rounded-lg text-xs hover:bg-amber-100/50 cursor-pointer">
                                    <input type="checkbox" name="subjects_taught[]" value="<?= htmlspecialchars($subOpt, ENT_QUOTES, 'UTF-8') ?>" class="teacher-subject-cb text-amber-600 rounded focus:ring-amber-500">
                                    <span class="font-medium text-gray-800"><?= htmlspecialchars($subOpt, ENT_QUOTES, 'UTF-8') ?></span>
                                </label>
                            <?php endforeach; ?>
                        </div>
                    </div>

                    <!-- EDIT CLASSES TAUGHT -->
                    <div>
                        <label class="block text-xs font-bold text-gray-700 uppercase mb-2">Classes Taught (maximum 3)</label>
                        <div class="grid grid-cols-2 sm:grid-cols-3 gap-2">
                            <?php foreach (['Senior 1', 'Senior 2', 'Senior 3', 'Senior 4', 'Senior 5', 'Senior 6', 'Form 1', 'Form 2', 'Form 3', 'Form 4', 'Form 5', 'Form 6'] as $cOption): ?>
                                <label class="flex items-center gap-2 p-2 border border-gray-200 rounded-lg text-xs hover:bg-gray-50 cursor-pointer">
                                    <input type="checkbox" name="classes_taught[]" value="<?= $cOption ?>" class="edit-class-taught-cb teacher-class-cb text-amber-600 rounded focus:ring-amber-500">
                                    <span><?= $cOption ?></span>
                                </label>
                            <?php endforeach; ?>
                        </div>
                    </div>

                    <div class="grid grid-cols-1 md:grid-cols-2 gap-4 pt-1">
                        <div>
                            <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Account Status</label>
                            <select name="is_active" id="edit_is_active" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-amber-500 focus:outline-none">
                                <option value="1">Active</option>
                                <option value="0">Disabled (Suspended)</option>
                            </select>
                        </div>
                        <div class="flex items-end pb-1">
                            <label class="flex items-center gap-2 cursor-pointer">
                                <input type="checkbox" name="reset_password" value="1" class="w-4 h-4 text-amber-600 rounded focus:ring-amber-500">
                                <span class="text-xs font-bold text-gray-800">Reset password to <code class="bg-amber-100 text-amber-900 px-1 rounded font-mono">Admin@2026</code></span>
                            </label>
                        </div>
                    </div>
                </div>
                <div class="px-6 py-4 border-t border-gray-100 bg-gray-50 flex-shrink-0 flex gap-3">
                    <button type="submit" class="flex-1 py-3 bg-gray-900 text-amber-400 font-extrabold rounded-xl hover:bg-gray-800 text-xs flex items-center justify-center gap-2 shadow">
                        <i data-lucide="check-circle" class="w-4 h-4"></i> Update Teacher Profile
                    </button>
                    <button type="button" onclick="closeModal('modal-edit-teacher');" class="w-28 py-3 border-2 border-gray-200 text-gray-600 font-bold rounded-xl hover:bg-gray-50 text-xs">Cancel</button>
                </div>
            </form>
        </div>
    </div>

    <!-- MODAL 2: REGISTER ALUMNI -->
    <div id="modal-register-alumni" class="fixed inset-0 bg-black/70 z-50 flex items-center justify-center p-3 sm:p-6 hidden overflow-hidden backdrop-blur-sm">
        <div class="bg-white rounded-2xl max-w-md w-full shadow-2xl max-h-[90vh] flex flex-col border border-gray-100 overflow-hidden my-auto">
            <div class="px-6 py-4 border-b border-gray-100 flex justify-between items-center bg-white flex-shrink-0">
                <h3 class="text-base sm:text-lg font-bold text-gray-900 flex items-center gap-2">
                    <i data-lucide="graduation-cap" class="w-5 h-5 text-amber-600"></i> Add Alumni Record
                </h3>
                <button onclick="closeModal('modal-register-alumni');" class="text-gray-400 hover:text-gray-600 p-1 rounded-lg hover:bg-gray-100"><i data-lucide="x" class="w-5 h-5"></i></button>
            </div>
            <form action="register_alumni.php" method="post" onsubmit="handleAdminAddAlumni(event);" class="flex flex-col flex-grow overflow-hidden min-h-0">
                <div class="p-6 space-y-4 overflow-y-auto flex-grow min-h-0">
                    <div>
                        <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Full Name <span class="text-amber-600">*</span></label>
                        <input type="text" id="alumni_name" required placeholder="e.g. Grace Nabukenya" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-amber-500 focus:outline-none">
                    </div>
                    <div>
                        <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Graduation Year <span class="text-amber-600">*</span></label>
                        <input type="text" id="alumni_year" required placeholder="e.g. 2024" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-amber-500 focus:outline-none">
                    </div>
                    <div>
                        <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Profession / Field <span class="text-amber-600">*</span></label>
                        <input type="text" id="alumni_profession" required placeholder="e.g. Software Engineer" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-amber-500 focus:outline-none">
                    </div>
                    <div>
                        <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Phone Number <span class="text-amber-600">*</span></label>
                        <input type="text" id="alumni_phone" required placeholder="e.g. +256 700 123 456" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-amber-500 focus:outline-none">
                    </div>
                    <div>
                        <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Email Address</label>
                        <input type="email" id="alumni_email" placeholder="alumni@example.com" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-amber-500 focus:outline-none">
                    </div>
                </div>
                <div class="px-6 py-4 border-t border-gray-100 bg-gray-50 flex-shrink-0 flex gap-3">
                    <button type="submit" class="flex-1 py-3 bg-gray-900 text-amber-400 font-extrabold rounded-xl hover:bg-gray-800 text-xs flex items-center justify-center gap-2 shadow">
                        <i data-lucide="check" class="w-4 h-4"></i> Save Alumni
                    </button>
                    <button type="button" onclick="closeModal('modal-register-alumni');" class="w-28 py-3 border-2 border-gray-200 text-gray-600 font-bold rounded-xl hover:bg-gray-50 text-xs">Cancel</button>
                </div>
            </form>
        </div>
    </div>

    <!-- MODAL 3: UPLOAD CALENDAR / FEES -->
    <div id="modal-upload-calendar" class="fixed inset-0 bg-black/70 z-50 flex items-center justify-center p-3 sm:p-6 hidden overflow-hidden backdrop-blur-sm">
        <div class="bg-white rounded-2xl max-w-md w-full shadow-2xl max-h-[90vh] flex flex-col border border-gray-100 overflow-hidden my-auto">
            <div class="px-6 py-4 border-b border-gray-100 flex justify-between items-center bg-white flex-shrink-0">
                <h3 class="text-base sm:text-lg font-bold text-gray-900 flex items-center gap-2">
                    <i data-lucide="calendar-plus" class="w-5 h-5 text-amber-600"></i> Upload Calendar / Fees Document
                </h3>
                <button onclick="closeModal('modal-upload-calendar');" class="text-gray-400 hover:text-gray-600 p-1 rounded-lg hover:bg-gray-100"><i data-lucide="x" class="w-5 h-5"></i></button>
            </div>
            <form action="admin_upload_calendar.php" method="post" enctype="multipart/form-data" class="flex flex-col flex-grow overflow-hidden min-h-0">
                <input type="hidden" name="redirect_to" value="admin_dashboard.php?tab=tab-admin-calendar#tab-admin-calendar">
                <div class="p-6 space-y-4 overflow-y-auto flex-grow min-h-0">
                    <div>
                        <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Title <span class="text-amber-600">*</span></label>
                        <input type="text" name="title" required placeholder="e.g. Term III Fee Structure" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-amber-500 focus:outline-none">
                    </div>
                    <div>
                        <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Document Category</label>
                        <select name="doc_type" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-amber-500 focus:outline-none">
                            <option value="calendar">Academic Calendar</option>
                            <option value="fees">Fee Structure</option>
                            <option value="timetable">Timetable</option>
                            <option value="other">Other Circular</option>
                        </select>
                    </div>
                    <div>
                        <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Document File (PDF / Word / Excel) <span class="text-amber-600">*</span></label>
                        <input type="file" name="doc_file" required accept=".pdf,.doc,.docx,.xls,.xlsx" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-xs">
                    </div>
                    <label class="flex items-start gap-3 p-3 rounded-xl border border-gray-200 bg-gray-50 cursor-pointer">
                        <input type="checkbox" name="show_on_home" value="1" class="mt-0.5">
                        <span><span class="block text-sm font-bold text-gray-900">Show in Latest News</span><span class="block text-xs text-gray-500">Display this document on the public home page.</span></span>
                    </label>
                    <label class="flex items-start gap-3 p-3 rounded-xl border border-gray-200 bg-gray-50 cursor-pointer">
                        <input type="checkbox" name="pin_to_top" value="1" class="mt-0.5">
                        <span><span class="block text-sm font-bold text-gray-900">Pin to the top</span><span class="block text-xs text-gray-500">Keep this document first in Latest News.</span></span>
                    </label>
                </div>
                <div class="px-6 py-4 border-t border-gray-100 bg-gray-50 flex-shrink-0 flex gap-3">
                    <button type="submit" class="flex-1 py-3 bg-gray-900 text-amber-400 font-extrabold rounded-xl hover:bg-gray-800 text-xs flex items-center justify-center gap-2 shadow">
                        <i data-lucide="upload" class="w-4 h-4"></i> Upload Document
                    </button>
                    <button type="button" onclick="closeModal('modal-upload-calendar');" class="w-28 py-3 border-2 border-gray-200 text-gray-600 font-bold rounded-xl hover:bg-gray-50 text-xs">Cancel</button>
                </div>
            </form>
        </div>
    </div>

    <!-- MODAL: CREATE OR EDIT CALENDAR EVENT -->
    <div id="modal-calendar-event" class="fixed inset-0 bg-black/70 z-50 flex items-center justify-center p-3 sm:p-6 hidden overflow-hidden backdrop-blur-sm" role="dialog" aria-modal="true" aria-labelledby="calendar-event-modal-title">
        <div class="bg-white rounded-2xl max-w-xl w-full shadow-2xl max-h-[90vh] flex flex-col border border-gray-100 overflow-hidden my-auto">
            <div class="px-6 py-4 border-b border-gray-100 flex justify-between items-center bg-white flex-shrink-0">
                <h3 id="calendar-event-modal-title" class="text-base sm:text-lg font-bold text-gray-900 flex items-center gap-2">
                    <i data-lucide="calendar-plus" class="w-5 h-5 text-amber-600"></i> Create New Event
                </h3>
                <button type="button" onclick="closeModal('modal-calendar-event');" class="text-gray-400 hover:text-gray-600 p-1 rounded-lg hover:bg-gray-100" aria-label="Close event form">
                    <i data-lucide="x" class="w-5 h-5"></i>
                </button>
            </div>
            <form id="calendar-event-form" action="admin_calendar_actions.php" method="post" class="flex flex-col flex-grow overflow-hidden min-h-0">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($calendarEventsCsrfToken, ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="action" value="save_event">
                <input type="hidden" name="event_id" id="calendar-event-id" value="">
                <div class="p-6 space-y-4 overflow-y-auto flex-grow min-h-0">
                    <div>
                        <label for="calendar-event-title" class="block text-xs font-bold text-gray-700 uppercase mb-1">Event Title <span class="text-amber-600">*</span></label>
                        <input id="calendar-event-title" name="title" type="text" required maxlength="255" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-amber-500 focus:outline-none">
                    </div>
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                        <div>
                            <label for="calendar-event-date" class="block text-xs font-bold text-gray-700 uppercase mb-1">Event Date <span class="text-amber-600">*</span></label>
                            <input id="calendar-event-date" name="event_date" type="date" required class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-amber-500 focus:outline-none">
                        </div>
                        <div>
                            <label for="calendar-event-time" class="block text-xs font-bold text-gray-700 uppercase mb-1">Time <span class="text-gray-400 font-normal normal-case">(optional)</span></label>
                            <input id="calendar-event-time" name="event_time" type="time" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-amber-500 focus:outline-none">
                        </div>
                    </div>
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                        <div>
                            <label for="calendar-event-location" class="block text-xs font-bold text-gray-700 uppercase mb-1">Location</label>
                            <input id="calendar-event-location" name="location" type="text" maxlength="255" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-amber-500 focus:outline-none">
                        </div>
                        <div>
                            <label for="calendar-event-category" class="block text-xs font-bold text-gray-700 uppercase mb-1">Category</label>
                            <select id="calendar-event-category" name="category" required class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-amber-500 focus:outline-none">
                                <option value="Election">Election</option>
                                <option value="Assembly">Assembly</option>
                                <option value="Campaign">Campaign</option>
                                <option value="Meeting">Meeting</option>
                                <option value="Other">Other</option>
                            </select>
                        </div>
                    </div>
                    <div>
                        <label for="calendar-event-visibility" class="block text-xs font-bold text-gray-700 uppercase mb-1">Visibility</label>
                        <select id="calendar-event-visibility" name="visibility" required class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-amber-500 focus:outline-none">
                            <option value="public">Public - shown on the school calendar</option>
                            <option value="private">Private - admin only</option>
                        </select>
                    </div>
                    <div>
                        <label for="calendar-event-description" class="block text-xs font-bold text-gray-700 uppercase mb-1">Description</label>
                        <textarea id="calendar-event-description" name="description" rows="4" maxlength="5000" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-amber-500 focus:outline-none resize-y"></textarea>
                    </div>
                </div>
                <div class="px-6 py-4 border-t border-gray-100 bg-gray-50 flex-shrink-0 flex gap-3">
                    <button id="calendar-event-submit" type="submit" class="flex-1 py-3 bg-gray-900 text-amber-400 font-extrabold rounded-xl hover:bg-gray-800 text-xs flex items-center justify-center gap-2 shadow">
                        <i data-lucide="calendar-plus" class="w-4 h-4"></i> Create Event
                    </button>
                    <button type="button" onclick="closeModal('modal-calendar-event');" class="w-28 py-3 border-2 border-gray-200 text-gray-600 font-bold rounded-xl hover:bg-gray-50 text-xs">Cancel</button>
                </div>
            </form>
        </div>
    </div>

    <!-- MODAL 4: UPLOAD GALLERY PHOTO -->
    <div id="modal-upload-gallery" class="fixed inset-0 bg-black/70 z-50 flex items-center justify-center p-3 sm:p-6 hidden overflow-hidden backdrop-blur-sm">
        <div class="bg-white rounded-2xl max-w-md w-full shadow-2xl max-h-[90vh] flex flex-col border border-gray-100 overflow-hidden my-auto">
            <div class="px-6 py-4 border-b border-gray-100 flex justify-between items-center bg-white flex-shrink-0">
                <h3 class="text-base sm:text-lg font-bold text-gray-900 flex items-center gap-2">
                    <i data-lucide="image-plus" class="w-5 h-5 text-amber-600"></i> Upload Gallery Photo
                </h3>
                <button onclick="closeModal('modal-upload-gallery');" class="text-gray-400 hover:text-gray-600 p-1 rounded-lg hover:bg-gray-100"><i data-lucide="x" class="w-5 h-5"></i></button>
            </div>
            <form action="admin_upload_gallery.php" method="post" enctype="multipart/form-data" class="flex flex-col flex-grow overflow-hidden min-h-0">
                <input type="hidden" name="redirect_to" value="admin_dashboard.php?tab=tab-admin-gallery#tab-admin-gallery">
                <div class="p-6 space-y-4 overflow-y-auto flex-grow min-h-0">
                    <div>
                        <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Title <span class="text-amber-600">*</span></label>
                        <input type="text" name="title" required placeholder="e.g. Science Fair 2026" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-amber-500 focus:outline-none">
                    </div>
                    <div>
                        <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Category</label>
                        <select name="category" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-amber-500 focus:outline-none">
                            <option value="campus">Campus</option>
                            <option value="sports">Sports</option>
                            <option value="academic">Academic</option>
                            <option value="cultural">Cultural</option>
                        </select>
                    </div>
                    <div>
                        <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Photo Image <span class="text-amber-600">*</span></label>
                        <input type="file" name="photo_file" required accept="image/*" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-xs">
                    </div>
                </div>
                <div class="px-6 py-4 border-t border-gray-100 bg-gray-50 flex-shrink-0 flex gap-3">
                    <button type="submit" class="flex-1 py-3 bg-gray-900 text-amber-400 font-extrabold rounded-xl hover:bg-gray-800 text-xs flex items-center justify-center gap-2 shadow">
                        <i data-lucide="upload" class="w-4 h-4"></i> Upload Photo
                    </button>
                    <button type="button" onclick="closeModal('modal-upload-gallery');" class="w-28 py-3 border-2 border-gray-200 text-gray-600 font-bold rounded-xl hover:bg-gray-50 text-xs">Cancel</button>
                </div>
            </form>
        </div>
    </div>

    <!-- MODAL 5: ADMIN CHANGE PASSWORD -->
    <div id="modal-admin-change-password" class="fixed inset-0 bg-black/70 z-50 flex items-center justify-center p-3 sm:p-6 hidden overflow-hidden backdrop-blur-sm">
        <div class="bg-white rounded-2xl max-w-md w-full shadow-2xl max-h-[90vh] flex flex-col border border-gray-100 overflow-hidden my-auto">
            <div class="px-6 py-4 border-b border-gray-100 flex justify-between items-center bg-white flex-shrink-0">
                <h3 class="text-base sm:text-lg font-bold text-gray-900 flex items-center gap-2">
                    <i data-lucide="key-round" class="w-5 h-5 text-amber-600"></i> Change Admin Password
                </h3>
                <button onclick="closeModal('modal-admin-change-password');" class="text-gray-400 hover:text-gray-600 p-1 rounded-lg hover:bg-gray-100"><i data-lucide="x" class="w-5 h-5"></i></button>
            </div>
            <form action="admin_change_password.php" method="post" class="flex flex-col flex-grow overflow-hidden min-h-0">
                <div class="p-6 space-y-4 overflow-y-auto flex-grow min-h-0">
                    <div>
                        <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Current Password <span class="text-amber-600">*</span></label>
                        <input type="password" name="current_password" required placeholder="Enter current password" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-amber-500 focus:outline-none">
                    </div>
                    <div>
                        <label class="block text-xs font-bold text-gray-700 uppercase mb-1">New Password <span class="text-amber-600">*</span></label>
                        <input type="password" name="new_password" required minlength="6" placeholder="Enter new password (min 6 chars)" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-amber-500 focus:outline-none">
                    </div>
                    <div>
                        <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Confirm New Password <span class="text-amber-600">*</span></label>
                        <input type="password" name="confirm_password" required minlength="6" placeholder="Confirm new password" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-amber-500 focus:outline-none">
                    </div>
                </div>
                <div class="px-6 py-4 border-t border-gray-100 bg-gray-50 flex-shrink-0 flex gap-3">
                    <button type="submit" class="flex-1 py-3 bg-gray-900 text-amber-400 font-extrabold rounded-xl hover:bg-gray-800 text-xs flex items-center justify-center gap-2 shadow">
                        <i data-lucide="lock" class="w-4 h-4"></i> Update Password
                    </button>
                    <button type="button" onclick="closeModal('modal-admin-change-password');" class="w-28 py-3 border-2 border-gray-200 text-gray-600 font-bold rounded-xl hover:bg-gray-50 text-xs">Cancel</button>
                </div>
            </form>
        </div>
    </div>

    <!-- MODAL 7: BUILDER & IMPORT TIMETABLE (MON - SUN) -->
    <div id="modal-builder-timetable" class="fixed inset-0 bg-black/70 z-50 flex items-center justify-center p-3 sm:p-6 hidden overflow-hidden backdrop-blur-sm">
        <div class="bg-white rounded-2xl max-w-5xl w-full shadow-2xl max-h-[92vh] flex flex-col border border-gray-100 overflow-hidden my-auto">
            <div class="px-6 py-4 border-b border-gray-100 flex justify-between items-center bg-white flex-shrink-0">
                <div>
                    <h3 class="text-base sm:text-lg font-bold text-gray-900 flex items-center gap-2">
                        <i data-lucide="clock" class="w-5 h-5 text-amber-600"></i> Interactive Timetable Builder & Import Engine
                    </h3>
                    <p class="text-xs text-gray-500 mt-0.5">Build custom time slots for Monday through Sunday, toggle global school programs, or parse Excel/Word tables.</p>
                </div>
                <button onclick="closeModal('modal-builder-timetable');" class="text-gray-400 hover:text-gray-600 p-1 rounded-lg hover:bg-gray-100"><i data-lucide="x" class="w-5 h-5"></i></button>
            </div>

            <form action="admin_save_timetable.php" method="post" enctype="multipart/form-data" class="flex flex-col flex-grow overflow-hidden min-h-0">
                <div class="p-6 space-y-4 overflow-y-auto flex-grow min-h-0">
                    <!-- Import Bar -->
                    <div class="bg-amber-50 p-4 rounded-xl border border-amber-200 flex flex-wrap justify-between items-center gap-3">
                        <div class="flex items-center gap-2">
                            <i data-lucide="file-spread-sheet" class="w-5 h-5 text-amber-700"></i>
                            <div>
                                <div class="text-xs font-bold text-amber-950">Auto-Import Table from Excel (.xlsx, .csv) or Word (.docx)</div>
                                <div class="text-[11px] text-amber-800">Select a file containing timetable rows to pre-fill period time slots and subjects automatically.</div>
                            </div>
                        </div>
                        <div>
                            <input type="file" id="import-timetable-file" accept=".xlsx,.xls,.csv,.docx" onchange="handleImportTimetableFile(event);" class="hidden">
                            <button type="button" onclick="document.getElementById('import-timetable-file').click();" class="px-4 py-2 bg-amber-600 text-white font-extrabold rounded-lg text-xs hover:bg-amber-700 shadow flex items-center gap-1.5">
                                <i data-lucide="upload-cloud" class="w-4 h-4"></i> Select Spreadsheet / Word Document
                            </button>
                        </div>
                    </div>

                    <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
                        <div>
                            <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Timetable Title <span class="text-amber-600">*</span></label>
                            <input type="text" name="title" id="builder_title" required placeholder="e.g. Senior 4 North Master Schedule & Routine" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-amber-500">
                        </div>
                        <div>
                            <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Target Class / Form <span class="text-amber-600">*</span></label>
                            <select name="class_level" id="builder_class_level" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-amber-500">
                                <option value="Senior 1">Senior 1 / Form 1</option>
                                <option value="Senior 2">Senior 2 / Form 2</option>
                                <option value="Senior 3">Senior 3 / Form 3</option>
                                <option value="Senior 4">Senior 4 / Form 4</option>
                                <option value="Senior 5">Senior 5 / Form 5</option>
                                <option value="Senior 6">Senior 6 / Form 6</option>
                            </select>
                        </div>
                        <div>
                            <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Target Stream</label>
                            <select name="stream" id="builder_stream" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-amber-500">
                                <option value="All Streams">All Streams</option>
                                <?php foreach ($systemStreamsList as $strmOpt): ?>
                                    <option value="<?= htmlspecialchars($strmOpt) ?>"><?= htmlspecialchars($strmOpt) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>

                    <!-- Custom Time Slots Grid (Monday - Sunday) -->
                    <div>
                        <div class="flex justify-between items-center mb-2">
                            <label class="block text-xs font-bold text-gray-700 uppercase">Weekly Time Slots & Programs (Monday – Sunday)</label>
                            <button type="button" onclick="addTimetableRow();" class="text-xs font-bold text-amber-700 hover:text-amber-900 flex items-center gap-1 bg-amber-50 px-3 py-1 rounded-lg border border-amber-200">
                                <i data-lucide="plus" class="w-3.5 h-3.5"></i> Add Time Slot Row
                            </button>
                        </div>

                        <div class="overflow-x-auto border border-gray-200 rounded-xl">
                            <table class="w-full text-left text-xs border-collapse" id="table-builder-slots">
                                <thead>
                                    <tr class="bg-gray-900 text-amber-400 font-bold">
                                        <th class="p-2.5 min-w-[150px]">Time Slot</th>
                                        <th class="p-2.5 min-w-[120px]">Program Type</th>
                                        <th class="p-2.5 min-w-[110px]">Monday</th>
                                        <th class="p-2.5 min-w-[110px]">Tuesday</th>
                                        <th class="p-2.5 min-w-[110px]">Wednesday</th>
                                        <th class="p-2.5 min-w-[110px]">Thursday</th>
                                        <th class="p-2.5 min-w-[110px]">Friday</th>
                                        <th class="p-2.5 min-w-[110px]">Saturday</th>
                                        <th class="p-2.5 min-w-[110px]">Sunday</th>
                                        <th class="p-2.5 text-center w-12">Action</th>
                                    </tr>
                                </thead>
                                <tbody id="builder-rows-body" class="divide-y divide-gray-200">
                                    <!-- Dynamic Rows Inserted by JS -->
                                </tbody>
                            </table>
                        </div>
                    </div>

                    <!-- Optional File Attachment -->
                    <div class="pt-2">
                        <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Attach Downloadable Document (Optional PDF / Word / Excel)</label>
                        <input type="file" name="timetable_file" accept=".pdf,.docx,.doc,.xlsx,.xls,.csv" class="w-full text-xs text-gray-600 border border-gray-300 rounded-lg p-2">
                    </div>
                </div>

                <div class="px-6 py-4 border-t border-gray-100 bg-gray-50 flex-shrink-0 flex gap-3">
                    <button type="submit" class="flex-1 py-3 bg-gray-900 text-amber-400 font-extrabold rounded-xl hover:bg-gray-800 text-xs flex items-center justify-center gap-2 shadow">
                        <i data-lucide="check-circle" class="w-4 h-4"></i> Save & Publish Timetable
                    </button>
                    <button type="button" onclick="closeModal('modal-builder-timetable');" class="w-28 py-3 border-2 border-gray-200 text-gray-600 font-bold rounded-xl hover:bg-gray-50 text-xs">Cancel</button>
                </div>
            </form>
        </div>
    </div>

    <!-- MODAL 8: DIRECT DOCUMENT UPLOAD (PDF/DOC) -->
    <div id="modal-upload-timetable" class="fixed inset-0 bg-black/70 z-50 flex items-center justify-center p-3 sm:p-6 hidden overflow-hidden backdrop-blur-sm">
        <div class="bg-white rounded-2xl max-w-md w-full shadow-2xl max-h-[90vh] flex flex-col border border-gray-100 overflow-hidden my-auto">
            <div class="px-6 py-4 border-b border-gray-100 flex justify-between items-center bg-white flex-shrink-0">
                <h3 class="text-base sm:text-lg font-bold text-gray-900 flex items-center gap-2">
                    <i data-lucide="file-up" class="w-5 h-5 text-amber-600"></i> Upload Document Timetable
                </h3>
                <button onclick="closeModal('modal-upload-timetable');" class="text-gray-400 hover:text-gray-600 p-1 rounded-lg hover:bg-gray-100"><i data-lucide="x" class="w-5 h-5"></i></button>
            </div>
            <form action="admin_save_timetable.php" method="post" enctype="multipart/form-data" class="flex flex-col flex-grow overflow-hidden min-h-0">
                <div class="p-6 space-y-4 overflow-y-auto flex-grow min-h-0">
                    <div>
                        <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Timetable Title <span class="text-amber-600">*</span></label>
                        <input type="text" name="title" required placeholder="e.g. Senior 4 Term III Master Examination Timetable" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm">
                    </div>
                    <div class="grid grid-cols-2 gap-3">
                        <div>
                            <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Target Class</label>
                            <select name="class_level" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm">
                                <option value="Senior 1">Senior 1</option>
                                <option value="Senior 2">Senior 2</option>
                                <option value="Senior 3">Senior 3</option>
                                <option value="Senior 4">Senior 4</option>
                                <option value="Senior 5">Senior 5</option>
                                <option value="Senior 6">Senior 6</option>
                            </select>
                        </div>
                        <div>
                            <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Target Stream</label>
                            <select name="stream" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm">
                                <option value="All Streams">All Streams</option>
                                <?php foreach ($systemStreamsList as $strmOpt): ?>
                                    <option value="<?= htmlspecialchars($strmOpt) ?>"><?= htmlspecialchars($strmOpt) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                    <div>
                        <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Timetable File (.pdf, .docx, .xlsx) <span class="text-amber-600">*</span></label>
                        <input type="file" name="timetable_file" required accept=".pdf,.docx,.doc,.xlsx,.xls" class="w-full text-xs text-gray-600 border border-gray-300 rounded-lg p-2">
                    </div>
                </div>
                <div class="px-6 py-4 border-t border-gray-100 bg-gray-50 flex-shrink-0 flex gap-3">
                    <button type="submit" class="flex-1 py-3 bg-gray-900 text-amber-400 font-extrabold rounded-xl hover:bg-gray-800 text-xs flex items-center justify-center gap-2 shadow">
                        <i data-lucide="upload" class="w-4 h-4"></i> Upload Document
                    </button>
                    <button type="button" onclick="closeModal('modal-upload-timetable');" class="w-28 py-3 border-2 border-gray-200 text-gray-600 font-bold rounded-xl hover:bg-gray-50 text-xs">Cancel</button>
                </div>
            </form>
        </div>
    </div>

    <!-- MODAL 9: VIEW TIMETABLE MATRIX MODAL -->
    <div id="modal-view-timetable-matrix" class="fixed inset-0 bg-black/70 z-50 flex items-center justify-center p-3 sm:p-6 hidden overflow-hidden backdrop-blur-sm">
        <div class="bg-white rounded-2xl max-w-5xl w-full shadow-2xl max-h-[90vh] flex flex-col border border-gray-100 overflow-hidden my-auto">
            <div class="px-6 py-4 border-b border-gray-100 flex justify-between items-center bg-white flex-shrink-0">
                <div>
                    <h3 id="matrix-modal-title" class="text-lg sm:text-xl font-bold text-gray-900">Class Timetable Matrix</h3>
                    <div id="matrix-modal-sub" class="text-xs text-amber-700 font-bold"></div>
                </div>
                <button onclick="closeModal('modal-view-timetable-matrix');" class="text-gray-400 hover:text-gray-600 p-1 rounded-lg hover:bg-gray-100"><i data-lucide="x" class="w-5 h-5"></i></button>
            </div>
            <div id="matrix-modal-body" class="p-6 overflow-x-auto overflow-y-auto flex-grow min-h-0">
                <!-- Rendered Matrix -->
            </div>
        </div>
    </div>

    <!-- MODAL 6: FULL STUDENT DETAILS & STATUS MANAGEMENT -->
    <div id="modal-student" class="hidden fixed inset-0 bg-black/70 z-50 flex items-center justify-center p-3 sm:p-6 overflow-hidden backdrop-blur-sm">
        <div class="bg-white rounded-2xl max-w-3xl w-full shadow-2xl max-h-[90vh] flex flex-col border border-gray-100 overflow-hidden my-auto">
            <!-- Modal Header -->
            <div class="px-6 py-4 border-b border-gray-100 flex justify-between items-center bg-white flex-shrink-0">
                <div class="flex items-center gap-3">
                    <div class="w-10 h-10 rounded-xl bg-amber-500/10 text-amber-700 flex items-center justify-center font-bold">
                        <i data-lucide="user" class="w-5 h-5"></i>
                    </div>
                    <div>
                        <h3 id="modal-student-name" class="text-lg font-black text-gray-900">Student Profile</h3>
                        <p id="modal-student-sub" class="text-xs text-gray-500">Full admission record details</p>
                    </div>
                </div>
                <button onclick="closeModal('modal-student')" class="p-2 rounded-lg text-gray-400 hover:text-gray-700 hover:bg-gray-100">
                    <i data-lucide="x" class="w-5 h-5"></i>
                </button>
            </div>

            <!-- Modal Body -->
            <div id="modal-student-body" class="p-6 space-y-6 overflow-y-auto flex-grow min-h-0"></div>

            <!-- Modal Footer: Status Change Actions -->
            <div class="bg-gray-50 border-t border-gray-100 px-6 py-4 flex flex-wrap gap-2 justify-end flex-shrink-0">
                <form method="post" action="enrollment_status_update.php" class="inline">
                    <input type="hidden" name="redirect_to" value="admin_dashboard.php?tab=tab-admin-enrollment#tab-admin-enrollment">
                    <input type="hidden" name="student_id" id="status-student-id" value="">
                    <input type="hidden" name="new_status" value="Enrolled">
                    <select name="stream" required class="px-3 py-2 border border-gray-300 rounded-xl text-xs" aria-label="Assign student stream">
                        <option value="">Assign stream</option>
                        <?php foreach ($systemStreamsList as $streamOption): ?>
                            <option value="<?= htmlspecialchars($streamOption, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($streamOption, ENT_QUOTES, 'UTF-8') ?></option>
                        <?php endforeach; ?>
                    </select>
                    <button type="submit" class="px-4 py-2.5 bg-green-600 text-white font-extrabold rounded-xl text-xs hover:bg-green-700 transition-colors flex items-center gap-1.5 shadow-sm">
                        <i data-lucide="check-circle" class="w-4 h-4"></i> Mark Enrolled
                    </button>
                </form>

                <form method="post" action="enrollment_status_update.php" class="inline">
                    <input type="hidden" name="redirect_to" value="admin_dashboard.php?tab=tab-admin-enrollment#tab-admin-enrollment">
                    <input type="hidden" name="student_id" id="status-student-id-2" value="">
                    <input type="hidden" name="new_status" value="Pending">
                    <button type="submit" class="px-4 py-2.5 bg-amber-500 text-gray-950 font-extrabold rounded-xl text-xs hover:bg-amber-400 transition-colors flex items-center gap-1.5 shadow-sm">
                        <i data-lucide="clock" class="w-4 h-4"></i> Mark Pending
                    </button>
                </form>

                <form method="post" action="enrollment_status_update.php" class="inline">
                    <input type="hidden" name="redirect_to" value="admin_dashboard.php?tab=tab-admin-enrollment#tab-admin-enrollment">
                    <input type="hidden" name="student_id" id="status-student-id-3" value="">
                    <input type="hidden" name="new_status" value="Rejected">
                    <button type="submit" class="px-4 py-2.5 bg-orange-600 text-white font-extrabold rounded-xl text-xs hover:bg-orange-700 transition-colors flex items-center gap-1.5 shadow-sm"
                            onclick="return confirm('Are you sure you want to mark this application as Rejected?');">
                        <i data-lucide="x-circle" class="w-4 h-4"></i> Reject Application
                    </button>
                </form>

                <form method="post" action="delete_item.php" class="inline" onsubmit="return confirm('Are you sure you want to PERMANENTLY DELETE this student record?');">
                    <input type="hidden" name="type" value="student">
                    <input type="hidden" name="id" id="delete-student-id-modal" value="">
                    <input type="hidden" name="redirect_to" value="admin_dashboard.php?tab=tab-admin-enrollment#tab-admin-enrollment">
                    <button type="submit" class="px-4 py-2.5 bg-red-700 text-white font-extrabold rounded-xl text-xs hover:bg-red-800 transition-colors flex items-center gap-1.5 shadow-sm">
                        <i data-lucide="trash-2" class="w-4 h-4"></i> Delete Record
                    </button>
                </form>
            </div>
        </div>
    </div>

    <?php require __DIR__ . '/site_footer.php'; ?>

    <script>
        lucide.createIcons();
        const hideLoader = () => document.getElementById('page-loader')?.classList.add('hidden');
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', hideLoader);
        } else {
            hideLoader();
        }
        setTimeout(hideLoader, 100);

        function toggleMobileMenu() {
            document.getElementById('mobile-menu')?.classList.toggle('hidden');
        }

        function openModal(id)  { document.getElementById(id)?.classList.remove('hidden'); }
        function closeModal(id) { document.getElementById(id)?.classList.add('hidden'); }

        function openCalendarEventModal(button) {
            const form = document.getElementById('calendar-event-form');
            if (!form) return;
            form.reset();

            const eventId = document.getElementById('calendar-event-id');
            const title = document.getElementById('calendar-event-title');
            const description = document.getElementById('calendar-event-description');
            const eventDate = document.getElementById('calendar-event-date');
            const eventTime = document.getElementById('calendar-event-time');
            const location = document.getElementById('calendar-event-location');
            const category = document.getElementById('calendar-event-category');
            const visibility = document.getElementById('calendar-event-visibility');
            const modalTitle = document.getElementById('calendar-event-modal-title');
            const submitButton = document.getElementById('calendar-event-submit');
            const isEditing = Boolean(button && button.dataset.eventId);

            eventId.value = isEditing ? button.dataset.eventId : '';
            title.value = isEditing ? button.dataset.eventTitle : '';
            description.value = isEditing ? button.dataset.eventDescription : '';
            eventDate.value = isEditing ? button.dataset.eventDate : '';
            eventTime.value = isEditing ? button.dataset.eventTime : '';
            location.value = isEditing ? button.dataset.eventLocation : '';
            category.value = isEditing ? button.dataset.eventCategory : 'Other';
            visibility.value = isEditing ? button.dataset.eventVisibility : 'public';
            modalTitle.innerHTML = isEditing
                ? '<i data-lucide="calendar-days" class="w-5 h-5 text-amber-600"></i> Edit Calendar Event'
                : '<i data-lucide="calendar-plus" class="w-5 h-5 text-amber-600"></i> Create New Event';
            submitButton.innerHTML = isEditing
                ? '<i data-lucide="save" class="w-4 h-4"></i> Save Changes'
                : '<i data-lucide="calendar-plus" class="w-4 h-4"></i> Create Event';

            openModal('modal-calendar-event');
            lucide.createIcons();
        }

        document.querySelectorAll('[data-edit-calendar-event]').forEach(button => {
            button.addEventListener('click', () => openCalendarEventModal(button));
        });

        function showFeesUiNotice(event) {
            event.preventDefault();
            document.getElementById('fees-ui-notice')?.classList.remove('hidden');
        }

        function openStudentFeeModal(studentId, studentName) {
            document.getElementById('student-fees-modal-id').value = studentId;
            document.getElementById('student-fees-modal-name').textContent = studentName;
            openModal('modal-student-fees');
        }

        function editCustomStream(strm) {
            if (!strm) return;
            document.getElementById('edit-stream-id').value = strm.id || '';
            document.getElementById('edit-stream-name').value = strm.stream_name || '';
            document.getElementById('edit-stream-code').value = strm.stream_code || '';
            document.getElementById('edit-stream-desc').value = strm.description || '';
            document.getElementById('edit-stream-active').value = (strm.is_active == 1 || strm.is_active === true) ? '1' : '0';
            openModal('modal-edit-stream');
        }

        function switchAdminTab(tabId) {
            if (!document.getElementById(tabId)) return;

            document.querySelectorAll('.admin-tab-content').forEach(el => el.classList.add('hidden'));
            document.querySelectorAll('.tab-btn').forEach(btn => {
                btn.classList.remove('active', 'text-gray-900', 'bg-white', 'shadow-sm');
                btn.classList.add('text-gray-700');
            });

            document.getElementById(tabId)?.classList.remove('hidden');
            const btn = document.getElementById('btn-' + tabId);
            if (btn) {
                btn.classList.add('active', 'text-gray-900', 'bg-white', 'shadow-sm');
                btn.classList.remove('text-gray-700');
            }

            try {
                if (history.replaceState) {
                    history.replaceState(null, null, '#' + tabId);
                } else {
                    window.location.hash = tabId;
                }
                sessionStorage.setItem('activeAdminTab', tabId);
            } catch (e) {}

            lucide.createIcons();
            window.scrollTo({ top: 300, behavior: 'smooth' });
        }

        document.addEventListener('DOMContentLoaded', () => {
            const urlParams = new URLSearchParams(window.location.search);
            let targetTab = urlParams.get('tab') || urlParams.get('tab_id');

            if (!targetTab && window.location.hash) {
                targetTab = window.location.hash.replace('#', '');
            }

            if (!targetTab) {
                targetTab = sessionStorage.getItem('activeAdminTab');
            }

            const validTabs = [
                'tab-admin-overview',
                'tab-admin-teachers',
                'tab-admin-audit',
                'tab-admin-enrollment',
                'tab-admin-student-profiles',
                'tab-admin-fees',
                'tab-admin-alumni',
                'tab-admin-calendar',
                'tab-admin-gallery',
                'tab-admin-timetables',
                'tab-admin-roster',
                'tab-admin-reporting',
                'tab-admin-sms',
                'tab-admin-site-settings'
            ];

            if (targetTab && validTabs.includes(targetTab)) {
                switchAdminTab(targetTab);
            }
        });

        // ---------- Student Search & Status Filter ----------
        let currentStudentStatus = 'ALL';
        function setStudentStatusFilter(status) {
            currentStudentStatus = status;
            ['all', 'pending', 'enrolled', 'rejected'].forEach(s => {
                const btn = document.getElementById('status-btn-' + s);
                if (btn) {
                    if (s.toUpperCase() === status.toUpperCase()) {
                        btn.className = 'px-3 py-1.5 rounded-lg text-xs font-bold bg-white text-gray-900 shadow-sm';
                    } else {
                        btn.className = 'px-3 py-1.5 rounded-lg text-xs font-bold text-gray-600 hover:bg-white/50';
                    }
                }
            });
            filterStudents();
        }

        function filterStudents() {
            const query = (document.getElementById('search-students')?.value || '').toLowerCase();
            document.querySelectorAll('.student-row').forEach(row => {
                const rowStatus = row.getAttribute('data-status') || '';
                const matchStatus = (currentStudentStatus === 'ALL') || (rowStatus.toUpperCase() === currentStudentStatus.toUpperCase());
                
                let textContent = '';
                row.querySelectorAll('.search-target').forEach(el => textContent += ' ' + el.textContent.toLowerCase());
                const matchQuery = !query || textContent.includes(query);

                if (matchStatus && matchQuery) {
                    row.classList.remove('hidden');
                } else {
                    row.classList.add('hidden');
                }
            });
        }

        // ---------- Teacher Search Filter ----------
        function filterTeachers() {
            const query = (document.getElementById('search-teachers')?.value || '').toLowerCase();
            document.querySelectorAll('.teacher-row').forEach(row => {
                let textContent = '';
                row.querySelectorAll('.search-target').forEach(el => textContent += ' ' + el.textContent.toLowerCase());
                if (!query || textContent.includes(query)) {
                    row.classList.remove('hidden');
                } else {
                    row.classList.add('hidden');
                }
            });
        }

        // ---------- Alumni Search Filter ----------
        function filterAlumni() {
            const query = (document.getElementById('search-alumni')?.value || '').toLowerCase();
            document.querySelectorAll('.alumni-row').forEach(row => {
                let textContent = '';
                row.querySelectorAll('.search-target').forEach(el => textContent += ' ' + el.textContent.toLowerCase());
                if (!query || textContent.includes(query)) {
                    row.classList.remove('hidden');
                } else {
                    row.classList.add('hidden');
                }
            });
        }

        // ---------- Alumni POST Handler ----------
        function handleAdminAddAlumni(event) {
            event.preventDefault();
            const payload = {
                name: document.getElementById('alumni_name').value,
                year: document.getElementById('alumni_year').value,
                profession: document.getElementById('alumni_profession').value,
                phone: document.getElementById('alumni_phone').value,
                email: document.getElementById('alumni_email').value
            };

            fetch('register_alumni.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(payload)
            })
            .then(res => res.json())
            .then(data => {
                if (data.success) {
                    alert('Alumni registered successfully!');
                    window.location.href = 'admin_dashboard.php?tab=tab-admin-alumni#tab-admin-alumni';
                } else {
                    alert(data.error || 'Failed to register alumni');
                }
            })
            .catch(err => alert('Error connecting to server'));
        }

        // ---------- Student Profile Modal ----------
        function esc(v) {
            return (v === null || v === undefined || v === '') ? '—' : String(v);
        }

        function openStudentProfileEditor(button) {
            const profile = JSON.parse(button.getAttribute('data-student'));
            const form = document.getElementById('student-profile-edit-form');
            form.elements.namedItem('student_id').value = profile.id;
            [
                'full_name', 'date_of_birth', 'gender', 'nationality', 'lin_number',
                'previous_school', 'class_level', 'stream', 'optional_subject', 'desired_combination',
                'guardian_name', 'guardian_relationship', 'guardian_phone', 'guardian_email',
                'guardian_address', 'guardian_occupation', 'emergency_name', 'emergency_phone',
                'medical_notes'
            ].forEach(fieldName => {
                form.elements.namedItem(fieldName).value = profile[fieldName] || '';
            });
            openModal('modal-edit-student-profile');
            lucide.createIcons();
        }

        function showStudentModal(s) {
            document.getElementById('modal-student-name').textContent = s.full_name || 'Student Detail';
            document.getElementById('modal-student-sub').textContent  = (s.class_level || '') + ' · ' + (s.stream || '');

            document.getElementById('status-student-id').value   = s.id;
            document.getElementById('status-student-id-2').value = s.id;
            document.getElementById('status-student-id-3').value = s.id;
            const delEl = document.getElementById('delete-student-id-modal');
            if (delEl) delEl.value = s.id;

            const statusClass =
                s.status === 'Enrolled' ? 'bg-green-100 text-green-800' :
                s.status === 'Rejected' ? 'bg-red-100 text-red-800' :
                                          'bg-yellow-100 text-yellow-800';

            const row = (label, value) => `
                <div class="flex justify-between gap-4 py-2 border-b border-gray-100 text-sm">
                    <span class="text-gray-500 font-medium">${label}</span>
                    <span class="text-gray-900 font-semibold text-right">${esc(value)}</span>
                </div>`;

            document.getElementById('modal-student-body').innerHTML = `
                <div class="flex items-center justify-between gap-4 flex-wrap">
                    <div class="text-xs text-gray-500 font-medium">
                        Student Record ID: <strong class="text-amber-700 font-mono">#${esc(s.id)}</strong>
                    </div>
                    <span class="text-xs font-bold px-3 py-1 rounded-full uppercase ${statusClass}">${esc(s.status || 'Pending')}</span>
                </div>

                <div>
                    <h4 class="text-xs font-extrabold text-amber-700 uppercase tracking-wider mb-2 flex items-center gap-1.5">
                        <i data-lucide="user" class="w-4 h-4"></i> Personal Information
                    </h4>
                    <div class="bg-gray-50 rounded-2xl p-4 border border-gray-100">
                        ${row('Full Name', s.full_name)}
                        ${row('Date of Birth', s.date_of_birth)}
                        ${row('Gender', s.gender)}
                        ${row('Nationality', s.nationality)}
                        ${row('LIN / UNEB Index', s.lin_number)}
                        ${row('Previous School', s.previous_school)}
                    </div>
                </div>

                <div>
                    <h4 class="text-xs font-extrabold text-amber-700 uppercase tracking-wider mb-2 flex items-center gap-1.5">
                        <i data-lucide="graduation-cap" class="w-4 h-4"></i> Placement Info
                    </h4>
                    <div class="bg-gray-50 rounded-2xl p-4 border border-gray-100">
                        ${row('Class Level', s.class_level)}
                        ${row('Assigned Stream', s.stream)}
                    </div>
                </div>

                <div>
                    <h4 class="text-xs font-extrabold text-amber-700 uppercase tracking-wider mb-2 flex items-center gap-1.5">
                        <i data-lucide="users" class="w-4 h-4"></i> Parent / Guardian Details
                    </h4>
                    <div class="bg-gray-50 rounded-2xl p-4 border border-gray-100">
                        ${row('Guardian Name', s.guardian_name)}
                        ${row('Relationship', s.guardian_relationship)}
                        ${row('Phone Number', s.guardian_phone)}
                        ${row('Email Address', s.guardian_email)}
                        ${row('Physical Address', s.guardian_address)}
                        ${row('Occupation', s.guardian_occupation)}
                    </div>
                </div>

                <div>
                    <h4 class="text-xs font-extrabold text-amber-700 uppercase tracking-wider mb-2 flex items-center gap-1.5">
                        <i data-lucide="activity" class="w-4 h-4"></i> Emergency & Medical
                    </h4>
                    <div class="bg-gray-50 rounded-2xl p-4 border border-gray-100">
                        ${row('Emergency Contact', s.emergency_name)}
                        ${row('Emergency Phone', s.emergency_phone)}
                        <div class="pt-2">
                            <div class="text-gray-500 font-medium text-xs mb-1">Medical Notes</div>
                            <div class="text-gray-900 text-sm whitespace-pre-wrap">${esc(s.medical_notes)}</div>
                        </div>
                    </div>
                </div>

                <div>
                    <h4 class="text-xs font-extrabold text-amber-700 uppercase tracking-wider mb-2 flex items-center gap-1.5">
                        <i data-lucide="paperclip" class="w-4 h-4"></i> Attached Academic Documents & Certificates
                    </h4>
                    <div class="bg-gray-50 rounded-2xl p-4 border border-gray-100 space-y-3">
                        ${s.academic_doc_path ? `
                            <div class="flex items-center justify-between p-3 bg-white border border-gray-200 rounded-xl shadow-sm">
                                <div class="flex items-center gap-3">
                                    <div class="w-9 h-9 rounded-lg bg-amber-500/10 text-amber-700 flex items-center justify-center font-bold">
                                        <i data-lucide="file-badge" class="w-5 h-5"></i>
                                    </div>
                                    <div>
                                        <div class="text-xs font-bold text-gray-900">Academic Certificates / Results</div>
                                        <div class="text-[11px] text-gray-500">PLE / UCE Results, UNEB Index / Transcripts</div>
                                    </div>
                                </div>
                                <a href="${esc(s.academic_doc_path)}" target="_blank" class="px-3.5 py-2 bg-gray-900 text-amber-400 font-extrabold rounded-xl text-xs hover:bg-gray-800 transition-colors flex items-center gap-1.5 shadow-sm">
                                    <i data-lucide="external-link" class="w-3.5 h-3.5"></i> Open File
                                </a>
                            </div>
                        ` : `
                            <div class="flex items-center justify-between p-3 bg-white border border-gray-100 rounded-xl text-gray-400 text-xs italic">
                                <span class="flex items-center gap-2"><i data-lucide="file-badge" class="w-4 h-4 text-gray-300"></i> Academic Certificates / Transcripts</span>
                                <span class="bg-gray-100 text-gray-500 px-2 py-0.5 rounded text-[10px] font-semibold">Not Uploaded</span>
                            </div>
                        `}

                        ${s.recommendation_doc_path ? `
                            <div class="flex items-center justify-between p-3 bg-white border border-gray-200 rounded-xl shadow-sm">
                                <div class="flex items-center gap-3">
                                    <div class="w-9 h-9 rounded-lg bg-blue-500/10 text-blue-700 flex items-center justify-center font-bold">
                                        <i data-lucide="award" class="w-5 h-5"></i>
                                    </div>
                                    <div>
                                        <div class="text-xs font-bold text-gray-900">Recommendation / Conduct Letter</div>
                                        <div class="text-[11px] text-gray-500">Character reference & former school letter</div>
                                    </div>
                                </div>
                                <a href="${esc(s.recommendation_doc_path)}" target="_blank" class="px-3.5 py-2 bg-blue-600 text-white font-bold rounded-xl text-xs hover:bg-blue-700 transition-colors flex items-center gap-1.5 shadow-sm">
                                    <i data-lucide="external-link" class="w-3.5 h-3.5"></i> Open File
                                </a>
                            </div>
                        ` : `
                            <div class="flex items-center justify-between p-3 bg-white border border-gray-100 rounded-xl text-gray-400 text-xs italic">
                                <span class="flex items-center gap-2"><i data-lucide="award" class="w-4 h-4 text-gray-300"></i> Recommendation Letter</span>
                                <span class="bg-gray-100 text-gray-500 px-2 py-0.5 rounded text-[10px] font-semibold">Not Uploaded</span>
                            </div>
                        `}

                        ${s.medical_doc_path ? `
                            <div class="flex items-center justify-between p-3 bg-white border border-gray-200 rounded-xl shadow-sm">
                                <div class="flex items-center gap-3">
                                    <div class="w-9 h-9 rounded-lg bg-emerald-500/10 text-emerald-700 flex items-center justify-center font-bold">
                                        <i data-lucide="stethoscope" class="w-5 h-5"></i>
                                    </div>
                                    <div>
                                        <div class="text-xs font-bold text-gray-900">Medical Record / Doctor Certificate</div>
                                        <div class="text-[11px] text-gray-500">Health report & doctor certificates</div>
                                    </div>
                                </div>
                                <a href="${esc(s.medical_doc_path)}" target="_blank" class="px-3.5 py-2 bg-emerald-600 text-white font-bold rounded-xl text-xs hover:bg-emerald-700 transition-colors flex items-center gap-1.5 shadow-sm">
                                    <i data-lucide="external-link" class="w-3.5 h-3.5"></i> Open File
                                </a>
                            </div>
                        ` : `
                            <div class="flex items-center justify-between p-3 bg-white border border-gray-100 rounded-xl text-gray-400 text-xs italic">
                                <span class="flex items-center gap-2"><i data-lucide="stethoscope" class="w-4 h-4 text-gray-300"></i> Medical Record Document</span>
                                <span class="bg-gray-100 text-gray-500 px-2 py-0.5 rounded text-[10px] font-semibold">Not Uploaded</span>
                            </div>
                        `}

                        ${s.proof_of_payment_path ? `
                            <div class="flex items-center justify-between p-3 bg-white border border-gray-200 rounded-xl shadow-sm">
                                <div class="flex items-center gap-3">
                                    <div class="w-9 h-9 rounded-lg bg-amber-500/10 text-amber-700 flex items-center justify-center font-bold">
                                        <i data-lucide="receipt-text" class="w-5 h-5"></i>
                                    </div>
                                    <div>
                                        <div class="text-xs font-bold text-gray-900">Application Fee Payment Proof</div>
                                        <div class="text-[11px] text-gray-500">Submitted receipt image</div>
                                    </div>
                                </div>
                                <a href="view_enrollment_payment_proof.php?id=${encodeURIComponent(s.id)}" target="_blank" rel="noopener noreferrer" class="px-3.5 py-2 bg-brand-green text-white font-bold rounded-xl text-xs hover:bg-brand-darkGreen transition-colors flex items-center gap-1.5 shadow-sm">
                                    <i data-lucide="external-link" class="w-3.5 h-3.5"></i> View Proof
                                </a>
                            </div>
                        ` : `
                            <div class="flex items-center justify-between p-3 bg-white border border-gray-100 rounded-xl text-gray-400 text-xs italic">
                                <span class="flex items-center gap-2"><i data-lucide="receipt-text" class="w-4 h-4 text-gray-300"></i> Application Fee Payment Proof</span>
                                <span class="bg-gray-100 text-gray-500 px-2 py-0.5 rounded text-[10px] font-semibold">Not Uploaded</span>
                            </div>
                        `}
                    </div>
                </div>
            `;
            openModal('modal-student');
            lucide.createIcons();
        }

        // ---------- Class Teacher & Edit Teacher JS Helpers ----------
        function toggleAddClassTeacherSelect(isCheck) {
            const w = document.getElementById('add_class_teacher_wrapper');
            if (w) w.style.display = isCheck ? 'block' : 'none';
        }

        function toggleEditClassTeacherSelect(isCheck) {
            const w = document.getElementById('edit_class_teacher_wrapper');
            if (w) w.style.display = isCheck ? 'block' : 'none';
        }

        function openEditTeacherModal(t) {
            document.getElementById('edit_teacher_id').value = t.id || '';
            document.getElementById('edit_full_name').value = t.full_name || '';
            document.getElementById('edit_staff_id').value = t.staff_id || '';
            document.getElementById('edit_email').value = t.email || '';
            if (document.getElementById('edit_phone')) document.getElementById('edit_phone').value = t.phone || '';
            document.getElementById('edit_department').value = t.department || '';
            document.getElementById('edit_is_active').value = t.is_active !== undefined ? t.is_active : 1;

            const isCT = parseInt(t.is_class_teacher || 0) === 1;
            const ctCb = document.getElementById('edit_is_class_teacher');
            if (ctCb) {
                ctCb.checked = isCT;
                toggleEditClassTeacherSelect(isCT);
            }

            const canEnrCb = document.getElementById('edit_can_view_enrollments');
            if (canEnrCb) {
                canEnrCb.checked = parseInt(t.can_view_enrollments || 0) === 1;
            }

            const canDutyCb = document.getElementById('edit_can_manage_duty_roster');
            if (canDutyCb) {
                canDutyCb.checked = parseInt(t.can_manage_duty_roster || 0) === 1;
            }

            const canSmsCb = document.getElementById('edit_can_send_sms');
            if (canSmsCb) {
                canSmsCb.checked = parseInt(t.can_send_sms || 0) === 1;
            }

            const ctSel = document.getElementById('edit_class_teacher_of');
            if (ctSel && t.class_teacher_of) {
                ctSel.value = t.class_teacher_of;
            }

            const ctStrSel = document.getElementById('edit_class_teacher_stream');
            if (ctStrSel && t.class_teacher_stream) {
                ctStrSel.value = t.class_teacher_stream;
            }

            const taughtArr = (t.classes_taught || '').split(',').map(s => s.trim());
            document.querySelectorAll('.edit-class-taught-cb').forEach(cb => {
                cb.checked = taughtArr.includes(cb.value);
            });
            const subjectArr = Array.isArray(t.subjects_taught) ? t.subjects_taught : [];
            document.querySelectorAll('#modal-edit-teacher .teacher-subject-cb').forEach(cb => {
                cb.checked = subjectArr.includes(cb.value);
            });

            openModal('modal-edit-teacher');
            if (window.lucide) lucide.createIcons();
        }

        document.addEventListener('change', event => {
            const checkbox = event.target;
            if (!(checkbox instanceof HTMLInputElement) || !checkbox.checked) return;

            const className = checkbox.classList.contains('teacher-subject-cb')
                ? 'teacher-subject-cb'
                : (checkbox.classList.contains('teacher-class-cb') ? 'teacher-class-cb' : '');
            if (!className) return;

            const limit = className === 'teacher-subject-cb' ? 2 : 3;
            const selectedCount = checkbox.closest('form').querySelectorAll(`.${className}:checked`).length;
            if (selectedCount > limit) {
                checkbox.checked = false;
                window.alert(`A teacher can be assigned a maximum of ${limit} ${className === 'teacher-subject-cb' ? 'subjects' : 'classes'}.`);
            }
        });

        // ---------- Interactive Timetable Builder & Import Helpers ----------
        let timetableRowIndex = 0;

        function addTimetableRow(data = {}) {
            timetableRowIndex++;
            const idx = timetableRowIndex;
            const tbody = document.getElementById('builder-rows-body');
            if (!tbody) return;

            const time = data.time || '08:00 AM - 09:20 AM';
            const isGlobal = data.is_global_program ? 'checked' : '';
            const program = data.program_title || '';
            const mon = data.mon || '';
            const tue = data.tue || '';
            const wed = data.wed || '';
            const thu = data.thu || '';
            const fri = data.fri || '';
            const sat = data.sat || '';
            const sun = data.sun || '';

            const tr = document.createElement('tr');
            tr.id = `builder-row-${idx}`;
            tr.className = 'hover:bg-gray-50';
            tr.innerHTML = `
                <td class="p-2">
                    <input type="text" name="slot_time[]" value="${escVal(time)}" required placeholder="e.g. 08:00 - 09:20 AM" class="w-full px-2 py-1 border border-gray-300 rounded font-mono text-xs">
                </td>
                <td class="p-2">
                    <label class="flex items-center gap-1 cursor-pointer text-[11px] font-bold text-gray-700 mb-1">
                        <input type="checkbox" name="slot_is_global[]" value="1" ${isGlobal} onchange="toggleSlotRowType(${idx}, this.checked);" class="text-amber-600 rounded">
                        <span>Global Program</span>
                    </label>
                    <input type="text" name="slot_program[]" id="slot_program_${idx}" value="${escVal(program)}" placeholder="e.g. Morning Assembly / Lunch" class="${isGlobal ? '' : 'hidden'} w-full px-2 py-1 border border-amber-300 rounded font-bold text-amber-900 bg-amber-50 text-xs">
                </td>
                <td class="p-1.5"><input type="text" name="slot_mon[]" value="${escVal(mon)}" placeholder="Subject / Event" class="slot-day-input-${idx} w-full px-2 py-1 border border-gray-200 rounded text-xs"></td>
                <td class="p-1.5"><input type="text" name="slot_tue[]" value="${escVal(tue)}" placeholder="Subject / Event" class="slot-day-input-${idx} w-full px-2 py-1 border border-gray-200 rounded text-xs"></td>
                <td class="p-1.5"><input type="text" name="slot_wed[]" value="${escVal(wed)}" placeholder="Subject / Event" class="slot-day-input-${idx} w-full px-2 py-1 border border-gray-200 rounded text-xs"></td>
                <td class="p-1.5"><input type="text" name="slot_thu[]" value="${escVal(thu)}" placeholder="Subject / Event" class="slot-day-input-${idx} w-full px-2 py-1 border border-gray-200 rounded text-xs"></td>
                <td class="p-1.5"><input type="text" name="slot_fri[]" value="${escVal(fri)}" placeholder="Subject / Event" class="slot-day-input-${idx} w-full px-2 py-1 border border-gray-200 rounded text-xs"></td>
                <td class="p-1.5"><input type="text" name="slot_sat[]" value="${escVal(sat)}" placeholder="Subject / Event" class="slot-day-input-${idx} w-full px-2 py-1 border border-gray-200 rounded text-xs"></td>
                <td class="p-1.5"><input type="text" name="slot_sun[]" value="${escVal(sun)}" placeholder="Subject / Event" class="slot-day-input-${idx} w-full px-2 py-1 border border-gray-200 rounded text-xs"></td>
                <td class="p-2 text-center">
                    <button type="button" onclick="removeTimetableRow(${idx});" class="p-1 text-red-600 hover:text-red-800"><i data-lucide="trash" class="w-4 h-4"></i></button>
                </td>
            `;
            tbody.appendChild(tr);
            if (window.lucide) lucide.createIcons();
        }

        function escVal(v) {
            return (v || '').replace(/"/g, '&quot;');
        }

        function toggleSlotRowType(idx, isCheck) {
            const progInput = document.getElementById(`slot_program_${idx}`);
            if (progInput) progInput.classList.toggle('hidden', !isCheck);
        }

        function removeTimetableRow(idx) {
            const tr = document.getElementById(`builder-row-${idx}`);
            if (tr) tr.remove();
        }

        function openBuilderTimetableModal() {
            document.getElementById('builder-rows-body').innerHTML = '';
            timetableRowIndex = 0;
            // Pre-fill standard Ugandan school routine slots
            const defaultSlots = [
                { time: '07:00 AM - 08:00 AM', is_global_program: 1, program_title: 'Morning Roll Call & Assembly' },
                { time: '08:00 AM - 09:20 AM', mon: 'Physics', tue: 'Mathematics', wed: 'Chemistry', thu: 'Biology', fri: 'English', sat: 'Revision', sun: 'Chapel' },
                { time: '09:20 AM - 10:40 AM', mon: 'Mathematics', tue: 'Physics', wed: 'Biology', thu: 'Chemistry', fri: 'History', sat: 'Prep', sun: 'Free' },
                { time: '10:40 AM - 11:10 AM', is_global_program: 1, program_title: 'Morning Tea Break' },
                { time: '11:10 AM - 12:30 PM', mon: 'Chemistry', tue: 'Biology', wed: 'Physics', thu: 'Mathematics', fri: 'Geography', sat: 'Clubs', sun: 'Free' },
                { time: '01:00 PM - 02:00 PM', is_global_program: 1, program_title: 'Lunch Break & Fellowship' },
                { time: '02:00 PM - 03:30 PM', mon: 'English', tue: 'History', wed: 'Geography', thu: 'Agriculture', fri: 'Physical Ed', sat: 'Sports', sun: 'Evening Prep' }
            ];
            defaultSlots.forEach(s => addTimetableRow(s));
            openModal('modal-builder-timetable');
        }

        // ---------- Excel / Word Table Parser Engine (SheetJS & Mammoth) ----------
        function handleImportTimetableFile(event) {
            const file = event.target.files[0];
            if (!file) return;

            const name = file.name.toLowerCase();
            if (name.endsWith('.xlsx') || name.endsWith('.xls') || name.endsWith('.csv')) {
                parseExcelTimetable(file);
            } else if (name.endsWith('.docx')) {
                parseWordTimetable(file);
            } else {
                alert('Unsupported file format. Please upload an Excel (.xlsx, .csv) or Word (.docx) file.');
            }
        }

        function parseExcelTimetable(file) {
            const reader = new FileReader();
            reader.onload = function(e) {
                try {
                    const data = new Uint8Array(e.target.result);
                    const workbook = XLSX.read(data, { type: 'array' });
                    const firstSheetName = workbook.SheetNames[0];
                    const worksheet = workbook.Sheets[firstSheetName];
                    const rows = XLSX.utils.sheet_to_json(worksheet, { header: 1 });

                    if (!rows || rows.length < 2) {
                        alert('Could not find table rows in the spreadsheet.');
                        return;
                    }

                    document.getElementById('builder-rows-body').innerHTML = '';
                    timetableRowIndex = 0;

                    const startIdx = (String(rows[0][0] || '').toLowerCase().includes('time') || String(rows[0][0] || '').toLowerCase().includes('period')) ? 1 : 0;

                    for (let i = startIdx; i < rows.length; i++) {
                        const r = rows[i];
                        if (!r || r.length === 0) continue;

                        const time = String(r[0] || `Slot ${i}`);
                        const mon = String(r[1] || '');
                        const tue = String(r[2] || '');
                        const wed = String(r[3] || '');
                        const thu = String(r[4] || '');
                        const fri = String(r[5] || '');
                        const sat = String(r[6] || '');
                        const sun = String(r[7] || '');

                        const isGlobal = (mon === tue && tue === wed && wed === thu && mon !== '') ? 1 : 0;
                        addTimetableRow({
                            time: time,
                            is_global_program: isGlobal,
                            program_title: isGlobal ? mon : '',
                            mon: isGlobal ? '' : mon,
                            tue: isGlobal ? '' : tue,
                            wed: isGlobal ? '' : wed,
                            thu: isGlobal ? '' : thu,
                            fri: isGlobal ? '' : fri,
                            sat: isGlobal ? '' : sat,
                            sun: isGlobal ? '' : sun
                        });
                    }
                    alert(`Successfully imported ${rows.length - startIdx} timetable rows from Excel! You can now review and publish.`);
                } catch (err) {
                    console.error(err);
                    alert('Error parsing Excel spreadsheet: ' + err.message);
                }
            };
            reader.readAsArrayBuffer(file);
        }

        function parseWordTimetable(file) {
            const reader = new FileReader();
            reader.onload = function(e) {
                if (!window.mammoth) {
                    alert('Mammoth.js parser not loaded.');
                    return;
                }
                mammoth.convertToHtml({ arrayBuffer: e.target.result })
                    .then(function(result) {
                        const wrapper = document.createElement('div');
                        wrapper.innerHTML = result.value;
                        const tables = wrapper.querySelectorAll('table');
                        if (tables.length === 0) {
                            alert('No table element found in the Word document.');
                            return;
                        }

                        document.getElementById('builder-rows-body').innerHTML = '';
                        timetableRowIndex = 0;

                        const trs = tables[0].querySelectorAll('tr');
                        const startIdx = trs.length > 1 ? 1 : 0;
                        for (let i = startIdx; i < trs.length; i++) {
                            const tds = trs[i].querySelectorAll('td, th');
                            if (tds.length === 0) continue;

                            const time = tds[0] ? tds[0].textContent.trim() : `Period ${i}`;
                            const mon  = tds[1] ? tds[1].textContent.trim() : '';
                            const tue  = tds[2] ? tds[2].textContent.trim() : '';
                            const wed  = tds[3] ? tds[3].textContent.trim() : '';
                            const thu  = tds[4] ? tds[4].textContent.trim() : '';
                            const fri  = tds[5] ? tds[5].textContent.trim() : '';
                            const sat  = tds[6] ? tds[6].textContent.trim() : '';
                            const sun  = tds[7] ? tds[7].textContent.trim() : '';

                            const isGlobal = (mon === tue && tue === wed && wed === thu && mon !== '') ? 1 : 0;
                            addTimetableRow({
                                time: time,
                                is_global_program: isGlobal,
                                program_title: isGlobal ? mon : '',
                                mon: isGlobal ? '' : mon,
                                tue: isGlobal ? '' : tue,
                                wed: isGlobal ? '' : wed,
                                thu: isGlobal ? '' : thu,
                                fri: isGlobal ? '' : fri,
                                sat: isGlobal ? '' : sat,
                                sun: isGlobal ? '' : sun
                            });
                        }
                        alert(`Successfully imported ${trs.length - startIdx} timetable rows from Word document table!`);
                    })
                    .catch(function(err) {
                        alert('Error parsing Word document table: ' + err.message);
                    });
            };
            reader.readAsArrayBuffer(file);
        }

        // ---------- Matrix View Modal Helper ----------
        function viewTimetableDetails(tt) {
            document.getElementById('matrix-modal-title').textContent = tt.title || 'Class Timetable';
            document.getElementById('matrix-modal-sub').textContent = (tt.class_level || '') + ' · Stream: ' + (tt.stream || 'All');

            const slots = JSON.parse(tt.schedule_json || '[]');
            if (slots.length === 0) {
                document.getElementById('matrix-modal-body').innerHTML = '<div class="p-8 text-center text-gray-500">No time slot matrix defined. Document download available.</div>';
            } else {
                let html = `
                    <table class="w-full text-left text-xs border-collapse">
                        <thead>
                            <tr class="bg-gray-900 text-amber-400 font-bold">
                                <th class="p-3">Time Slot</th>
                                <th class="p-3">Monday</th>
                                <th class="p-3">Tuesday</th>
                                <th class="p-3">Wednesday</th>
                                <th class="p-3">Thursday</th>
                                <th class="p-3">Friday</th>
                                <th class="p-3">Saturday</th>
                                <th class="p-3">Sunday</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-200">
                `;
                slots.forEach(s => {
                    if (s.is_global_program) {
                        html += `
                            <tr class="bg-amber-100/80 font-bold text-amber-950">
                                <td class="p-3 font-mono text-xs">${esc(s.time)}</td>
                                <td colspan="7" class="p-3 text-center uppercase tracking-wider text-amber-900 bg-amber-200/60">
                                    ⭐ ${esc(s.program_title || 'Global School Program')} (All Classes)
                                </td>
                            </tr>
                        `;
                    } else {
                        html += `
                            <tr class="hover:bg-gray-50">
                                <td class="p-3 font-bold text-gray-700 bg-gray-50 font-mono">${esc(s.time)}</td>
                                <td class="p-3 ${s.mon ? 'font-semibold text-gray-900' : 'text-gray-400'}">${esc(s.mon)}</td>
                                <td class="p-3 ${s.tue ? 'font-semibold text-gray-900' : 'text-gray-400'}">${esc(s.tue)}</td>
                                <td class="p-3 ${s.wed ? 'font-semibold text-gray-900' : 'text-gray-400'}">${esc(s.wed)}</td>
                                <td class="p-3 ${s.thu ? 'font-semibold text-gray-900' : 'text-gray-400'}">${esc(s.thu)}</td>
                                <td class="p-3 ${s.fri ? 'font-semibold text-gray-900' : 'text-gray-400'}">${esc(s.fri)}</td>
                                <td class="p-3 ${s.sat ? 'font-semibold text-gray-900' : 'text-gray-400'}">${esc(s.sat)}</td>
                                <td class="p-3 ${s.sun ? 'font-semibold text-gray-900' : 'text-gray-400'}">${esc(s.sun)}</td>
                            </tr>
                        `;
                    }
                });
                html += `</tbody></table>`;
                document.getElementById('matrix-modal-body').innerHTML = html;
            }
            openModal('modal-view-timetable-matrix');
        }

        document.addEventListener('DOMContentLoaded', () => {
            document.querySelectorAll('.student-profile-picture-form').forEach((form) => {
                const input = form.querySelector('input[name="profile_picture"]');
                const submitButton = form.querySelector('button[type="submit"]');

                form.addEventListener('submit', async (event) => {
                    if (form.dataset.picturePrepared === 'true') return;

                    event.preventDefault();
                    const file = input.files[0];
                    if (!file) return;

                    submitButton.disabled = true;
                    let bitmap;
                    try {
                        if (!['image/jpeg', 'image/png', 'image/webp'].includes(file.type)) {
                            throw new Error('Choose a JPEG, PNG, or WebP picture.');
                        }
                        if (file.size > 5 * 1024 * 1024) {
                            throw new Error('The picture must be 5 MB or smaller.');
                        }
                        if (typeof createImageBitmap !== 'function' || typeof DataTransfer !== 'function') {
                            throw new Error('Your browser does not support picture resizing. Please use an updated browser.');
                        }

                        bitmap = await createImageBitmap(file);
                        const scale = Math.min(360 / bitmap.width, 450 / bitmap.height, 1);
                        const width = Math.max(1, Math.round(bitmap.width * scale));
                        const height = Math.max(1, Math.round(bitmap.height * scale));
                        const canvas = document.createElement('canvas');
                        canvas.width = width;
                        canvas.height = height;
                        const context = canvas.getContext('2d');
                        if (!context) throw new Error('Your browser could not prepare this picture.');

                        context.fillStyle = '#fff';
                        context.fillRect(0, 0, width, height);
                        context.drawImage(bitmap, 0, 0, width, height);

                        let compressedPicture;
                        for (const quality of [0.82, 0.72, 0.62, 0.52]) {
                            compressedPicture = await new Promise((resolve) => {
                                canvas.toBlob(resolve, 'image/jpeg', quality);
                            });
                            if (!compressedPicture) throw new Error('Your browser could not compress this picture.');
                            if (compressedPicture.size <= 200 * 1024) break;
                        }
                        if (compressedPicture.size > 200 * 1024) {
                            throw new Error('This picture could not be compressed enough. Please choose another picture.');
                        }

                        const compressedFile = new File(
                            [compressedPicture],
                            file.name.replace(/\.[^.]+$/, '') + '.jpg',
                            { type: 'image/jpeg', lastModified: Date.now() }
                        );
                        const transfer = new DataTransfer();
                        transfer.items.add(compressedFile);
                        input.files = transfer.files;
                        form.dataset.picturePrepared = 'true';
                        form.submit();
                    } catch (error) {
                        console.error('Student profile picture preparation failed:', error);
                        alert(error.message || 'The picture could not be prepared. Please try again.');
                        submitButton.disabled = false;
                    } finally {
                        if (bitmap && typeof bitmap.close === 'function') bitmap.close();
                    }
                });
            });
        });
    </script>

    <!-- MODAL: CREATE REPORTING WINDOW -->
    <div id="modal-create-reporting-window" class="fixed inset-0 bg-black/70 z-50 flex items-center justify-center p-3 sm:p-6 hidden overflow-hidden backdrop-blur-sm">
        <div class="bg-white rounded-3xl max-w-md w-full shadow-2xl flex flex-col border border-gray-100 overflow-hidden my-auto">
            <div class="px-6 py-4 border-b border-gray-100 flex justify-between items-center bg-gray-950 text-white">
                <h3 class="text-base sm:text-lg font-bold flex items-center gap-2">
                    <i data-lucide="calendar-plus" class="w-5 h-5 text-amber-400"></i> Create Reporting Window
                </h3>
                <button type="button" onclick="closeModal('modal-create-reporting-window');" class="text-gray-400 hover:text-white p-1 rounded-lg">
                    <i data-lucide="x" class="w-5 h-5"></i>
                </button>
            </div>
            <form action="admin_reporting_actions.php" method="post" class="p-6 space-y-4">
                <input type="hidden" name="action" value="create_window">
                
                <div>
                    <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Window Title (Optional)</label>
                    <input type="text" name="title" placeholder="e.g. Term III 2026 - End of Term Examinations" class="w-full px-3.5 py-2.5 border border-gray-300 rounded-xl text-sm focus:ring-2 focus:ring-amber-500">
                </div>

                <div class="grid grid-cols-2 gap-3">
                    <div>
                        <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Academic Year</label>
                        <input type="text" name="academic_year" value="2026" required class="w-full px-3.5 py-2.5 border border-gray-300 rounded-xl text-sm focus:ring-2 focus:ring-amber-500">
                    </div>
                    <div>
                        <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Term</label>
                        <select name="term" required class="w-full px-3.5 py-2.5 border border-gray-300 rounded-xl text-sm focus:ring-2 focus:ring-amber-500">
                            <option value="Term I">Term I</option>
                            <option value="Term II">Term II</option>
                            <option value="Term III" selected>Term III</option>
                        </select>
                    </div>
                </div>

                <div>
                    <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Assessment Type</label>
                    <select name="assessment_type" required class="w-full px-3.5 py-2.5 border border-gray-300 rounded-xl text-sm focus:ring-2 focus:ring-amber-500">
                        <option value="EOT">EOT (End of Term Exam)</option>
                        <option value="MOT">MOT (Mid-Term Exam)</option>
                        <option value="BOT">BOT (Beginning of Term Exam)</option>
                        <option value="CBC_CONTINUOUS">CBC (Continuous Assessment 20%)</option>
                        <option value="CBC_EXAM">CBC (End of Assessment 80%)</option>
                        <option value="CUSTOM">Custom Assessment</option>
                    </select>
                </div>

                <div class="space-y-2 pt-2 border-t border-gray-100">
                    <label class="flex items-center gap-2 cursor-pointer text-xs font-bold text-gray-800">
                        <input type="checkbox" name="is_open" value="1" checked class="w-4 h-4 text-amber-500 rounded border-gray-300">
                        <span>Open Window immediately for Teacher Marks Entry</span>
                    </label>
                    <label class="flex items-center gap-2 cursor-pointer text-xs font-bold text-gray-800">
                        <input type="checkbox" name="is_published" value="1" class="w-4 h-4 text-amber-500 rounded border-gray-300">
                        <span>Publish Results immediately to Student & Parent Portals</span>
                    </label>
                    <label class="flex items-center gap-2 cursor-pointer text-xs font-bold text-gray-800">
                        <input type="checkbox" name="show_positions" value="1" checked class="w-4 h-4 text-amber-500 rounded border-gray-300">
                        <span>Show Student Stream Ranking Positions on Report Cards</span>
                    </label>
                </div>

                <div class="pt-4 flex gap-3">
                    <button type="submit" class="flex-1 py-3 bg-brand-gold text-gray-950 font-black rounded-xl text-xs hover:bg-yellow-400 shadow">Save & Initialize Window</button>
                    <button type="button" onclick="closeModal('modal-create-reporting-window');" class="px-5 py-3 border-2 border-gray-200 text-gray-600 font-bold rounded-xl text-xs">Cancel</button>
                </div>
            </form>
        </div>
    </div>

    <!-- MODAL: ASSIGN SUBJECT TEACHER -->
    <div id="modal-assign-subject-teacher" class="fixed inset-0 bg-black/70 z-50 flex items-center justify-center p-3 sm:p-6 hidden overflow-hidden backdrop-blur-sm">
        <div class="bg-white rounded-3xl max-w-md w-full shadow-2xl flex flex-col border border-gray-100 overflow-hidden my-auto">
            <div class="px-6 py-4 border-b border-gray-100 flex justify-between items-center bg-gray-950 text-white">
                <h3 class="text-base sm:text-lg font-bold flex items-center gap-2">
                    <i data-lucide="user-plus" class="w-5 h-5 text-amber-400"></i> Assign Subject Teacher
                </h3>
                <button type="button" onclick="closeModal('modal-assign-subject-teacher');" class="text-gray-400 hover:text-white p-1 rounded-lg">
                    <i data-lucide="x" class="w-5 h-5"></i>
                </button>
            </div>
            <form action="admin_reporting_actions.php" method="post" class="p-6 space-y-4">
                <input type="hidden" name="action" value="assign_subject_teacher">
                <p class="rounded-lg border border-amber-200 bg-amber-50 p-3 text-xs font-medium text-amber-900">Assignment limits apply across all classes and streams: a teacher may have up to 2 distinct subjects and 3 distinct classes.</p>

                <div>
                    <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Select Teacher <span class="text-red-500">*</span></label>
                    <select name="teacher_id" required class="w-full px-3.5 py-2.5 border border-gray-300 rounded-xl text-sm focus:ring-2 focus:ring-amber-500">
                        <option value="">-- Choose Teacher --</option>
                        <?php foreach ($allTeachers as $t): ?>
                            <option value="<?= $t['id'] ?>"><?= htmlspecialchars($t['full_name']) ?> (<?= htmlspecialchars($t['staff_id']) ?> · <?= htmlspecialchars($t['department'] ?: 'General') ?>)</option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div>
                    <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Subject Name <span class="text-red-500">*</span></label>
                    <select name="subject" required class="w-full px-3.5 py-2.5 border border-gray-300 rounded-xl text-sm focus:ring-2 focus:ring-amber-500">
                        <option value="Mathematics">Mathematics</option>
                        <option value="Physics">Physics</option>
                        <option value="Chemistry">Chemistry</option>
                        <option value="Biology">Biology</option>
                        <option value="English Language">English Language</option>
                        <option value="Literature in English">Literature in English</option>
                        <option value="History">History</option>
                        <option value="Geography">Geography</option>
                        <option value="Christian Religious Education (CRE)">Christian Religious Education (CRE)</option>
                        <option value="Islamic Religious Education (IRE)">Islamic Religious Education (IRE)</option>
                        <option value="Agriculture">Agriculture</option>
                        <option value="Computer Studies / ICT">Computer Studies / ICT</option>
                        <option value="Luganda">Luganda</option>
                        <option value="Fine Art">Fine Art</option>
                        <option value="Commerce / Entrepreneurship">Commerce / Entrepreneurship</option>
                        <option value="Sub-Mathematics">Sub-Mathematics (A-Level)</option>
                        <option value="General Paper (GP)">General Paper (A-Level)</option>
                    </select>
                </div>

                <div class="grid grid-cols-2 gap-3">
                    <div>
                        <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Class Level <span class="text-red-500">*</span></label>
                        <select name="class_level" required class="w-full px-3.5 py-2.5 border border-gray-300 rounded-xl text-sm focus:ring-2 focus:ring-amber-500">
                            <option value="Senior 1">Senior 1</option>
                            <option value="Senior 2">Senior 2</option>
                            <option value="Senior 3">Senior 3</option>
                            <option value="Senior 4">Senior 4</option>
                            <option value="Senior 5">Senior 5</option>
                            <option value="Senior 6">Senior 6</option>
                        </select>
                    </div>
                    <div>
                        <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Stream <span class="text-red-500">*</span></label>
                        <select name="stream" required class="w-full px-3.5 py-2.5 border border-gray-300 rounded-xl text-sm focus:ring-2 focus:ring-amber-500">
                            <?php foreach ($systemStreamsList as $strmOpt): ?>
                                <option value="<?= htmlspecialchars($strmOpt) ?>"><?= htmlspecialchars($strmOpt) ?></option>
                            <?php endforeach; ?>
                            <option value="All Streams">All Streams</option>
                        </select>
                    </div>
                </div>

                <div class="pt-4 flex gap-3">
                    <button type="submit" class="flex-1 py-3 bg-brand-gold text-gray-950 font-black rounded-xl text-xs hover:bg-yellow-400 shadow">Save Subject Assignment</button>
                    <button type="button" onclick="closeModal('modal-assign-subject-teacher');" class="px-5 py-3 border-2 border-gray-200 text-gray-600 font-bold rounded-xl text-xs">Cancel</button>
                </div>
            </form>
        </div>
    </div>

    <!-- MODAL: CONFIGURE GRADE RULE -->
    <div id="modal-add-grading-scale" class="fixed inset-0 bg-black/70 z-50 flex items-center justify-center p-3 sm:p-6 hidden overflow-hidden backdrop-blur-sm">
        <div class="bg-white rounded-3xl max-w-md w-full shadow-2xl flex flex-col border border-gray-100 overflow-hidden my-auto">
            <div class="px-6 py-4 border-b border-gray-100 flex justify-between items-center bg-gray-950 text-white">
                <h3 class="text-base sm:text-lg font-bold flex items-center gap-2">
                    <i data-lucide="sliders" class="w-5 h-5 text-amber-400"></i> Configure Grade Rule
                </h3>
                <button type="button" onclick="closeModal('modal-add-grading-scale');" class="text-gray-400 hover:text-white p-1 rounded-lg">
                    <i data-lucide="x" class="w-5 h-5"></i>
                </button>
            </div>
            <form action="admin_reporting_actions.php" method="post" class="p-6 space-y-4">
                <input type="hidden" name="action" value="save_grading_scale">

                <div class="grid grid-cols-2 gap-3">
                    <div>
                        <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Education Level</label>
                        <select name="education_level" required class="w-full px-3.5 py-2.5 border border-gray-300 rounded-xl text-sm focus:ring-2 focus:ring-amber-500">
                            <option value="O-Level">O-Level (S1–S4)</option>
                            <option value="A-Level">A-Level (S5–S6)</option>
                        </select>
                    </div>
                    <div>
                        <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Grade Code</label>
                        <input type="text" name="grade" required placeholder="e.g. D1 or A" class="w-full px-3.5 py-2.5 border border-gray-300 rounded-xl text-sm focus:ring-2 focus:ring-amber-500">
                    </div>
                </div>

                <div class="grid grid-cols-2 gap-3">
                    <div>
                        <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Min Score (%)</label>
                        <input type="number" step="0.1" name="min_score" required placeholder="e.g. 80" class="w-full px-3.5 py-2.5 border border-gray-300 rounded-xl text-sm focus:ring-2 focus:ring-amber-500">
                    </div>
                    <div>
                        <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Max Score (%)</label>
                        <input type="number" step="0.1" name="max_score" required placeholder="e.g. 100" class="w-full px-3.5 py-2.5 border border-gray-300 rounded-xl text-sm focus:ring-2 focus:ring-amber-500">
                    </div>
                </div>

                <div class="grid grid-cols-2 gap-3">
                    <div>
                        <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Points Value</label>
                        <input type="number" name="points" value="1" required class="w-full px-3.5 py-2.5 border border-gray-300 rounded-xl text-sm focus:ring-2 focus:ring-amber-500">
                    </div>
                    <div>
                        <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Scale Name</label>
                        <input type="text" name="scale_name" value="UNEB Standard" required class="w-full px-3.5 py-2.5 border border-gray-300 rounded-xl text-sm focus:ring-2 focus:ring-amber-500">
                    </div>
                </div>

                <div>
                    <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Default Remark</label>
                    <input type="text" name="remark" placeholder="e.g. Distinction 1 / Excellent" class="w-full px-3.5 py-2.5 border border-gray-300 rounded-xl text-sm focus:ring-2 focus:ring-amber-500">
                </div>

                <div class="pt-4 flex gap-3">
                    <button type="submit" class="flex-1 py-3 bg-brand-gold text-gray-950 font-black rounded-xl text-xs hover:bg-yellow-400 shadow">Add Grade Rule</button>
                    <button type="button" onclick="closeModal('modal-add-grading-scale');" class="px-5 py-3 border-2 border-gray-200 text-gray-600 font-bold rounded-xl text-xs">Cancel</button>
                </div>
            </form>
        </div>
    </div>

    <!-- MODAL: ADD CUSTOM STREAM -->
    <div id="modal-add-stream" class="fixed inset-0 bg-black/70 z-50 flex items-center justify-center p-3 sm:p-6 hidden overflow-hidden backdrop-blur-sm">
        <div class="bg-white rounded-3xl max-w-md w-full shadow-2xl flex flex-col border border-gray-100 overflow-hidden my-auto">
            <div class="px-6 py-4 border-b border-gray-100 flex justify-between items-center bg-gray-950 text-white">
                <h3 class="text-base sm:text-lg font-bold flex items-center gap-2">
                    <i data-lucide="layers" class="w-5 h-5 text-amber-400"></i> Add New Custom Stream
                </h3>
                <button type="button" onclick="closeModal('modal-add-stream');" class="text-gray-400 hover:text-white p-1 rounded-lg">
                    <i data-lucide="x" class="w-5 h-5"></i>
                </button>
            </div>
            <form action="admin_reporting_actions.php" method="post" class="p-6 space-y-4">
                <input type="hidden" name="action" value="add_stream">

                <div>
                    <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Stream Name <span class="text-red-500">*</span></label>
                    <input type="text" name="stream_name" required placeholder="e.g. Stream E, Falcon, North-East" class="w-full px-3.5 py-2.5 border border-gray-300 rounded-xl text-sm focus:ring-2 focus:ring-amber-500">
                </div>

                <div>
                    <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Stream Code / Abbreviation</label>
                    <input type="text" name="stream_code" placeholder="e.g. STR-E or FLC" class="w-full px-3.5 py-2.5 border border-gray-300 rounded-xl text-sm focus:ring-2 focus:ring-amber-500">
                </div>

                <div>
                    <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Description</label>
                    <textarea name="description" rows="2" placeholder="e.g. Science Focus Stream for O-Level" class="w-full px-3.5 py-2.5 border border-gray-300 rounded-xl text-sm focus:ring-2 focus:ring-amber-500"></textarea>
                </div>

                <div class="pt-4 flex gap-3">
                    <button type="submit" class="flex-1 py-3 bg-brand-gold text-gray-950 font-black rounded-xl text-xs hover:bg-yellow-400 shadow">Save Stream</button>
                    <button type="button" onclick="closeModal('modal-add-stream');" class="px-5 py-3 border-2 border-gray-200 text-gray-600 font-bold rounded-xl text-xs">Cancel</button>
                </div>
            </form>
        </div>
    </div>

    <!-- MODAL: EDIT CUSTOM STREAM -->
    <div id="modal-edit-stream" class="fixed inset-0 bg-black/70 z-50 flex items-center justify-center p-3 sm:p-6 hidden overflow-hidden backdrop-blur-sm">
        <div class="bg-white rounded-3xl max-w-md w-full shadow-2xl flex flex-col border border-gray-100 overflow-hidden my-auto">
            <div class="px-6 py-4 border-b border-gray-100 flex justify-between items-center bg-gray-950 text-white">
                <h3 class="text-base sm:text-lg font-bold flex items-center gap-2">
                    <i data-lucide="edit-3" class="w-5 h-5 text-amber-400"></i> Edit Stream Details
                </h3>
                <button type="button" onclick="closeModal('modal-edit-stream');" class="text-gray-400 hover:text-white p-1 rounded-lg">
                    <i data-lucide="x" class="w-5 h-5"></i>
                </button>
            </div>
            <form action="admin_reporting_actions.php" method="post" class="p-6 space-y-4">
                <input type="hidden" name="action" value="edit_stream">
                <input type="hidden" name="stream_id" id="edit-stream-id">

                <div>
                    <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Stream Name <span class="text-red-500">*</span></label>
                    <input type="text" name="stream_name" id="edit-stream-name" required class="w-full px-3.5 py-2.5 border border-gray-300 rounded-xl text-sm focus:ring-2 focus:ring-amber-500">
                </div>

                <div>
                    <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Stream Code / Abbreviation</label>
                    <input type="text" name="stream_code" id="edit-stream-code" class="w-full px-3.5 py-2.5 border border-gray-300 rounded-xl text-sm focus:ring-2 focus:ring-amber-500">
                </div>

                <div>
                    <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Description</label>
                    <textarea name="description" id="edit-stream-desc" rows="2" class="w-full px-3.5 py-2.5 border border-gray-300 rounded-xl text-sm focus:ring-2 focus:ring-amber-500"></textarea>
                </div>

                <div>
                    <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Status</label>
                    <select name="is_active" id="edit-stream-active" class="w-full px-3.5 py-2.5 border border-gray-300 rounded-xl text-sm focus:ring-2 focus:ring-amber-500">
                        <option value="1">Active (Available across system)</option>
                        <option value="0">Inactive (Hidden from dropdowns)</option>
                    </select>
                </div>

                <div class="pt-4 flex gap-3">
                    <button type="submit" class="flex-1 py-3 bg-brand-gold text-gray-950 font-black rounded-xl text-xs hover:bg-yellow-400 shadow">Update Stream</button>
                    <button type="button" onclick="closeModal('modal-edit-stream');" class="px-5 py-3 border-2 border-gray-200 text-gray-600 font-bold rounded-xl text-xs">Cancel</button>
                </div>
            </form>
        </div>
    </div>

    <!-- MODAL: CONFIGURE POINTS COLUMN BY LEVEL -->
    <div id="modal-configure-points" class="fixed inset-0 bg-black/70 z-50 flex items-center justify-center p-3 sm:p-6 hidden overflow-hidden backdrop-blur-sm">
        <div class="bg-white rounded-3xl max-w-lg w-full shadow-2xl flex flex-col border border-gray-100 overflow-hidden my-auto">
            <div class="px-6 py-4 border-b border-gray-100 flex justify-between items-center bg-gray-950 text-white">
                <div>
                    <h3 class="text-base sm:text-lg font-bold flex items-center gap-2">
                        <i data-lucide="sliders" class="w-5 h-5 text-amber-400"></i> Configure Points Column by Level
                    </h3>
                    <p class="text-xs text-amber-400 font-medium" id="points-modal-window-title">Window Details</p>
                </div>
                <button type="button" onclick="closeModal('modal-configure-points');" class="text-gray-400 hover:text-white p-1 rounded-lg">
                    <i data-lucide="x" class="w-5 h-5"></i>
                </button>
            </div>
            <form action="admin_reporting_actions.php" method="post" class="p-6 space-y-5">
                <input type="hidden" name="action" value="update_level_points_config">
                <input type="hidden" name="window_id" id="points-modal-window-id" value="0">
                <input type="hidden" name="preset" id="points-modal-preset" value="custom">

                <div>
                    <label class="block text-xs font-black text-gray-700 uppercase tracking-wider mb-2">Quick Presets</label>
                    <div class="grid grid-cols-2 gap-2 text-xs">
                        <button type="button" onclick="setPointsPreset('all_enabled')" class="px-3 py-2.5 bg-emerald-50 text-emerald-900 border border-emerald-300 rounded-xl font-bold hover:bg-emerald-100 text-left flex items-center gap-1.5 transition-colors">
                            <i data-lucide="check-circle" class="w-4 h-4 text-emerald-600"></i> Enable All Levels
                        </button>
                        <button type="button" onclick="setPointsPreset('all_disabled')" class="px-3 py-2.5 bg-rose-50 text-rose-900 border border-rose-300 rounded-xl font-bold hover:bg-rose-100 text-left flex items-center gap-1.5 transition-colors">
                            <i data-lucide="slash" class="w-4 h-4 text-rose-600"></i> Disable All Levels
                        </button>
                        <button type="button" onclick="setPointsPreset('o_level_disabled')" class="px-3 py-2.5 bg-amber-50 text-amber-900 border border-amber-300 rounded-xl font-bold hover:bg-amber-100 text-left flex items-center gap-1.5 transition-colors">
                            <i data-lucide="ban" class="w-4 h-4 text-amber-600"></i> Disable O-Level (S1-S4)
                        </button>
                        <button type="button" onclick="setPointsPreset('a_level_disabled')" class="px-3 py-2.5 bg-amber-50 text-amber-900 border border-amber-300 rounded-xl font-bold hover:bg-amber-100 text-left flex items-center gap-1.5 transition-colors">
                            <i data-lucide="ban" class="w-4 h-4 text-amber-600"></i> Disable A-Level (S5-S6)
                        </button>
                    </div>
                </div>

                <div class="border-t border-gray-100 pt-4">
                    <label class="block text-xs font-black text-gray-700 uppercase tracking-wider mb-1">Custom Per-Class Points Control</label>
                    <p class="text-[11px] text-gray-500 mb-3">Check the box for classes where the <strong>Points / Aggregates column should be DISABLED</strong> on report cards:</p>

                    <div class="grid grid-cols-2 gap-2 text-xs">
                        <label class="flex items-center gap-2 p-3 bg-gray-50 rounded-xl border border-gray-200 hover:bg-gray-100 cursor-pointer font-extrabold text-gray-800">
                            <input type="checkbox" name="disabled_levels[]" value="Senior 1" class="points-level-checkbox w-4 h-4 rounded text-amber-600 focus:ring-amber-500">
                            <span>Disable S.1 Points</span>
                        </label>
                        <label class="flex items-center gap-2 p-3 bg-gray-50 rounded-xl border border-gray-200 hover:bg-gray-100 cursor-pointer font-extrabold text-gray-800">
                            <input type="checkbox" name="disabled_levels[]" value="Senior 2" class="points-level-checkbox w-4 h-4 rounded text-amber-600 focus:ring-amber-500">
                            <span>Disable S.2 Points</span>
                        </label>
                        <label class="flex items-center gap-2 p-3 bg-gray-50 rounded-xl border border-gray-200 hover:bg-gray-100 cursor-pointer font-extrabold text-gray-800">
                            <input type="checkbox" name="disabled_levels[]" value="Senior 3" class="points-level-checkbox w-4 h-4 rounded text-amber-600 focus:ring-amber-500">
                            <span>Disable S.3 Points</span>
                        </label>
                        <label class="flex items-center gap-2 p-3 bg-gray-50 rounded-xl border border-gray-200 hover:bg-gray-100 cursor-pointer font-extrabold text-gray-800">
                            <input type="checkbox" name="disabled_levels[]" value="Senior 4" class="points-level-checkbox w-4 h-4 rounded text-amber-600 focus:ring-amber-500">
                            <span>Disable S.4 Points</span>
                        </label>
                        <label class="flex items-center gap-2 p-3 bg-gray-50 rounded-xl border border-gray-200 hover:bg-gray-100 cursor-pointer font-extrabold text-gray-800">
                            <input type="checkbox" name="disabled_levels[]" value="Senior 5" class="points-level-checkbox w-4 h-4 rounded text-amber-600 focus:ring-amber-500">
                            <span>Disable S.5 Points</span>
                        </label>
                        <label class="flex items-center gap-2 p-3 bg-gray-50 rounded-xl border border-gray-200 hover:bg-gray-100 cursor-pointer font-extrabold text-gray-800">
                            <input type="checkbox" name="disabled_levels[]" value="Senior 6" class="points-level-checkbox w-4 h-4 rounded text-amber-600 focus:ring-amber-500">
                            <span>Disable S.6 Points</span>
                        </label>
                    </div>
                </div>

                <div class="flex justify-end gap-3 pt-3 border-t border-gray-100">
                    <button type="button" onclick="closeModal('modal-configure-points');" class="px-5 py-2.5 bg-gray-100 text-gray-700 font-bold rounded-xl text-xs hover:bg-gray-200">
                        Cancel
                    </button>
                    <button type="submit" class="px-6 py-2.5 bg-amber-500 text-gray-950 font-black rounded-xl text-xs hover:bg-amber-400 shadow-md">
                        Save Level Rules
                    </button>
                </div>
            </form>
        </div>
    </div>

    <!-- Modal: Execute Annual Class Transition & Promotion -->
    <div id="modal-annual-class-transition" class="fixed inset-0 bg-black/70 z-50 flex items-center justify-center p-4 hidden overflow-y-auto backdrop-blur-sm">
        <div class="bg-white rounded-3xl max-w-lg w-full p-6 shadow-2xl space-y-5 border border-gray-100">
            <div class="flex justify-between items-center pb-3 border-b border-gray-100">
                <h3 class="text-xl font-black text-gray-900 flex items-center gap-2">
                    <i data-lucide="graduation-cap" class="w-6 h-6 text-purple-700"></i> End-of-Year Class Transition
                </h3>
                <button type="button" onclick="closeModal('modal-annual-class-transition');" class="text-gray-400 hover:text-gray-600 p-1.5 rounded-xl hover:bg-gray-100">
                    <i data-lucide="x" class="w-5 h-5"></i>
                </button>
            </div>

            <form action="admin_fees_actions.php" method="post" class="space-y-4" onsubmit="return confirm('CRITICAL CONFIRMATION: Are you sure you want to execute the End of Year Class Transition? All S1–S5 students will be promoted to the next class level and S6 candidates will graduate to Alumni.');">
                <input type="hidden" name="action" value="execute_annual_class_transition">

                <div class="bg-amber-50 border border-amber-200 p-4 rounded-2xl text-xs text-amber-950 space-y-2">
                    <div class="font-bold flex items-center gap-1.5 text-amber-800">
                        <i data-lucide="alert-triangle" class="w-4 h-4 text-amber-600"></i> Annual Promotion Rules:
                    </div>
                    <ul class="list-disc list-inside space-y-1 text-[11px] text-amber-900">
                        <li><strong>Senior 1 &rarr; Senior 2</strong></li>
                        <li><strong>Senior 2 &rarr; Senior 3</strong></li>
                        <li><strong>Senior 3 &rarr; Senior 4</strong></li>
                        <li><strong>Senior 4 &rarr; Senior 5</strong></li>
                        <li><strong>Senior 5 &rarr; Senior 6</strong></li>
                        <li><strong>Senior 6 candidates</strong> transition to <span class="font-extrabold text-emerald-800">Graduated Alumni Registry</span>.</li>
                        <li>Unpaid balances from previous terms roll over into the new academic year fee account.</li>
                    </ul>
                </div>

                <div>
                    <label class="block text-xs font-bold text-gray-700 mb-1">Target Academic Term for New Year</label>
                    <input type="text" name="target_term" value="Term I 2027" required class="w-full px-3.5 py-2.5 bg-gray-50 border border-gray-300 rounded-xl text-xs font-bold text-gray-900 focus:ring-2 focus:ring-purple-600">
                </div>

                <div>
                    <label class="block text-xs font-bold text-gray-700 mb-1">Graduation Year for S6 Alumni</label>
                    <input type="number" name="graduation_year" value="<?= date('Y') ?>" min="2020" max="2035" required class="w-full px-3.5 py-2.5 bg-gray-50 border border-gray-300 rounded-xl text-xs font-bold text-gray-900 focus:ring-2 focus:ring-purple-600">
                </div>

                <div class="flex items-center gap-2 pt-2">
                    <input type="checkbox" id="confirm_transition" required class="w-4 h-4 text-purple-600 rounded border-gray-300 focus:ring-purple-500">
                    <label for="confirm_transition" class="text-xs font-bold text-gray-800">I confirm that end-of-year examinations and marks entry are complete.</label>
                </div>

                <div class="flex items-center justify-end gap-3 pt-4 border-t border-gray-100">
                    <button type="button" onclick="closeModal('modal-annual-class-transition');" class="px-4 py-2.5 bg-gray-100 hover:bg-gray-200 text-gray-700 font-bold rounded-xl text-xs">
                        Cancel
                    </button>
                    <button type="submit" class="px-5 py-2.5 bg-purple-700 hover:bg-purple-800 text-white font-extrabold rounded-xl text-xs shadow-md flex items-center gap-1.5">
                        <i data-lucide="check-circle" class="w-4 h-4"></i> Execute Transition
                    </button>
                </div>
            </form>
        </div>
    </div>

    <script>
        function openPointsConfigModal(windowId, windowTitle, showPoints, disabledLevelsStr) {
            document.getElementById('points-modal-window-id').value = windowId;
            document.getElementById('points-modal-window-title').innerText = 'Target: ' + windowTitle;
            document.getElementById('points-modal-preset').value = 'custom';
            
            var disabledArr = (disabledLevelsStr || '').split(',').map(function(s){ return s.trim(); });
            var checkboxes = document.querySelectorAll('.points-level-checkbox');
            checkboxes.forEach(function(cb) {
                if (showPoints === 0) {
                    cb.checked = true;
                } else {
                    cb.checked = disabledArr.indexOf(cb.value) !== -1 || 
                                  (disabledArr.indexOf('O-Level') !== -1 && ['Senior 1','Senior 2','Senior 3','Senior 4'].indexOf(cb.value) !== -1) ||
                                  (disabledArr.indexOf('A-Level') !== -1 && ['Senior 5','Senior 6'].indexOf(cb.value) !== -1);
                }
            });
            
            openModal('modal-configure-points');
        }

        function setPointsPreset(preset) {
            document.getElementById('points-modal-preset').value = preset;
            var checkboxes = document.querySelectorAll('.points-level-checkbox');
            checkboxes.forEach(function(cb) {
                if (preset === 'all_enabled') {
                    cb.checked = false;
                } else if (preset === 'all_disabled') {
                    cb.checked = true;
                } else if (preset === 'o_level_disabled') {
                    cb.checked = ['Senior 1','Senior 2','Senior 3','Senior 4'].indexOf(cb.value) !== -1;
                } else if (preset === 'a_level_disabled') {
                    cb.checked = ['Senior 5','Senior 6'].indexOf(cb.value) !== -1;
                }
            });
        }

        // Bank API & Fees Management Helpers
        function openConfigureBankModal(bankObj) {
            if (!bankObj) return openAddBankModal();
            document.getElementById('bank-cfg-action').value = 'save_bank_config';
            document.getElementById('bank-modal-title').innerText = '⚙️ Edit Integration: ' + (bankObj.bank_name || bankObj.bank_code);
            document.getElementById('bank-modal-submit-text').innerText = 'Save Changes';

            var codeInput = document.getElementById('bank-cfg-code');
            codeInput.value = bankObj.bank_code || '';
            codeInput.readOnly = true;
            codeInput.classList.add('bg-gray-100');

            document.getElementById('bank-cfg-name').value = bankObj.bank_name || '';
            document.getElementById('bank-cfg-account').value = bankObj.account_number || '';
            document.getElementById('bank-cfg-env').value = bankObj.environment || 'sandbox';
            document.getElementById('bank-cfg-endpoint').value = bankObj.api_endpoint || '';
            document.getElementById('bank-cfg-key').value = bankObj.api_key || '';
            document.getElementById('bank-cfg-secret').value = '';
            document.getElementById('bank-cfg-secret').placeholder = bankObj.has_secret ? 'Saved (leave blank to keep)' : 'Secret Key';
            document.getElementById('bank-cfg-webhook').value = bankObj.webhook_url || bankObj.default_webhook_url || (window.location.origin + '/admin_fees_actions.php?webhook=1&bank=' + encodeURIComponent(bankObj.bank_code || ''));
            document.getElementById('bank-cfg-whsecret').value = '';
            document.getElementById('bank-cfg-whsecret').placeholder = bankObj.has_webhook_secret ? 'Saved (leave blank to keep)' : 'e.g. whsec_99182377';

            openModal('modal-configure-bank-api');
        }

        function openAddBankModal() {
            document.getElementById('bank-cfg-action').value = 'add_bank_integration';
            document.getElementById('bank-modal-title').innerText = '➕ Add New Bank / Webhook Integration';
            document.getElementById('bank-modal-submit-text').innerText = 'Add Integration';

            var codeInput = document.getElementById('bank-cfg-code');
            codeInput.value = '';
            codeInput.readOnly = false;
            codeInput.classList.remove('bg-gray-100');

            document.getElementById('bank-cfg-name').value = '';
            document.getElementById('bank-cfg-account').value = '';
            document.getElementById('bank-cfg-env').value = 'sandbox';
            document.getElementById('bank-cfg-endpoint').value = '';
            document.getElementById('bank-cfg-key').value = '';
            document.getElementById('bank-cfg-secret').value = '';
            document.getElementById('bank-cfg-webhook').value = '';
            document.getElementById('bank-cfg-whsecret').value = '';

            openModal('modal-configure-bank-api');
        }

        function filterFeeLedgerTable() {
            var searchInput = (document.getElementById('search-fee-ledger').value || '').toLowerCase().trim();
            var statusFilter = document.getElementById('fee-status-filter').value || 'ALL';
            var classFilter = document.getElementById('fee-class-filter').value || 'ALL';
            var streamFilter = (document.getElementById('fee-stream-filter') ? document.getElementById('fee-stream-filter').value : 'ALL');

            var rows = document.querySelectorAll('#table-fee-ledger tbody tr.fee-ledger-row');
            rows.forEach(function(row) {
                var nameText = (row.querySelector('.search-target') ? row.querySelector('.search-target').innerText : '').toLowerCase();
                var linText = (row.querySelectorAll('.search-target')[1] ? row.querySelectorAll('.search-target')[1].innerText : '').toLowerCase();
                var rowStatus = row.getAttribute('data-status') || '';
                var rowClass = row.getAttribute('data-class') || '';
                var rowStream = row.getAttribute('data-stream') || '';

                var matchesSearch = !searchInput || nameText.includes(searchInput) || linText.includes(searchInput) || row.innerText.toLowerCase().includes(searchInput);
                var matchesStatus = (statusFilter === 'ALL') || (rowStatus === statusFilter);
                var matchesClass = (classFilter === 'ALL') || (rowClass === classFilter);
                var matchesStream = (streamFilter === 'ALL') || (rowStream === streamFilter);

                if (matchesSearch && matchesStatus && matchesClass && matchesStream) {
                    row.style.display = '';
                } else {
                    row.style.display = 'none';
                }
            });
        }

        function showBankFeedback(message, ok = false) {
            const box = document.getElementById('bank-live-feedback');
            if (!box) return alert(message);
            box.textContent = message;
            box.className = 'w-full rounded-2xl border px-4 py-3 text-xs font-semibold ' +
                (ok ? 'border-emerald-200 bg-emerald-50 text-emerald-900' : 'border-amber-200 bg-amber-50 text-amber-900');
            box.classList.remove('hidden');
            box.scrollIntoView({behavior: 'smooth', block: 'nearest'});
        }

        async function testBankApiConnection(bankCode, btn) {
            const orig = btn ? btn.textContent : 'Ping';
            if (btn) { btn.disabled = true; btn.textContent = '...'; }
            try {
                const body = new URLSearchParams({action: 'test_bank_connection', bank_code: bankCode, response_format: 'json'});
                const r = await fetch('admin_fees_actions.php', {method: 'POST', body, credentials: 'same-origin'});
                const d = await r.json();
                showBankFeedback((d.success ? '✅ ' : '⚠️ ') + (d.message || d.error || 'Connection check finished.'), !!d.success);
            } catch (e) {
                showBankFeedback('❌ Bank API test failed: ' + (e.message || 'Network error'), false);
            } finally {
                if (btn) { btn.disabled = false; btn.textContent = orig; }
            }
        }

        async function checkSingleStudentBankFees(studentId, btn) {
            const orig = btn ? btn.innerHTML : '';
            if (btn) { btn.disabled = true; btn.textContent = 'Checking...'; }
            try {
                const body = new URLSearchParams({action: 'check_student_fees_api', student_id: String(studentId), poll_banks: '1', response_format: 'json'});
                const r = await fetch('admin_fees_actions.php', {method: 'POST', body, credentials: 'same-origin'});
                const d = await r.json();
                if (!r.ok || !d.success) throw new Error(d.error || 'Check failed.');
                const s = d.fee_summary || {};
                const stName = (d.student && d.student.full_name) ? d.student.full_name : ('Student #' + studentId);
                const newCnt = Number(d.new_payments_found || 0);
                const msg = `${stName}: Paid UGX ${Math.round(Number(s.paid_amount || 0)).toLocaleString()} · Balance UGX ${Math.round(Number(s.balance || 0)).toLocaleString()} (${s.status || 'UNPAID'}). ` +
                    (newCnt > 0 ? `Imported ${newCnt} new payment(s) — reloading ledger...` : `Checked ${(d.banks_checked || []).length} bank API(s); ledger is up to date.`);
                showBankFeedback((newCnt > 0 ? '✅ ' : 'ℹ️ ') + msg, newCnt > 0);
                if (newCnt > 0) setTimeout(() => window.location.reload(), 1200);
            } catch (e) {
                showBankFeedback('❌ ' + (e.message || 'Bank check failed.'), false);
            } finally {
                if (btn) { btn.disabled = false; btn.innerHTML = orig; if (window.lucide) lucide.createIcons(); }
            }
        }

        async function sendBulkFeeReminderSms(studentId, btn) {
            const label = studentId > 0 ? 'Send a fee balance SMS reminder to this student\'s guardian via Ego SMS?' : 'Send fee balance SMS reminders to ALL enrolled students with unpaid/partial balances via Ego SMS?';
            if (!window.confirm(label)) return;
            const orig = btn ? btn.innerHTML : '';
            if (btn) { btn.disabled = true; btn.textContent = 'Sending...'; }
            try {
                const body = new URLSearchParams({
                    action: 'send_fee_reminder_sms',
                    student_id: String(studentId),
                    csrf_token: <?= json_encode($smsCsrfToken) ?>
                });
                const r = await fetch('admin_sms_actions.php', {method: 'POST', body, credentials: 'same-origin'});
                const d = await r.json();
                showBankFeedback(d.message || d.error || (d.success ? 'Reminder SMS sent.' : 'Failed to send SMS.'), !!d.success);
            } catch (e) {
                showBankFeedback('❌ SMS reminder failed: ' + (e.message || 'Network error'), false);
            } finally {
                if (btn) { btn.disabled = false; btn.innerHTML = orig; if (window.lucide) lucide.createIcons(); }
            }
        }

        // ════════════════════════════════════════════════════════════════════════
        // SMS CENTRE — Dashboard Tab JavaScript
        // ════════════════════════════════════════════════════════════════════════
        (function () {
            const SMS_CSRF = <?= json_encode($smsCsrfToken) ?>;
            const smsEsc = v => String(v ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
            let smsAllContacts = [];

            function showSmsMsg(msg, ok = false, el = 'sms-notice') {
                const n = document.getElementById(el);
                if (!n) return;
                n.textContent = msg;
                n.className = `rounded-lg border px-4 py-2 text-sm ${ok ? 'border-green-200 bg-green-50 text-green-900' : 'border-red-200 bg-red-50 text-red-900'}`;
                n.classList.remove('hidden');
                clearTimeout(n._t);
                n._t = setTimeout(() => n.classList.add('hidden'), 7000);
            }

            async function smsDashPost(action, vals = {}) {
                const body = new URLSearchParams({action, ...vals, csrf_token: SMS_CSRF});
                const r = await fetch('admin_sms_actions.php', {method: 'POST', body, credentials: 'same-origin'});
                const d = await r.json();
                if (!r.ok || !d.success) throw new Error(d.error || 'Request failed.');
                return d;
            }

            async function smsDashGet(action, vals = {}) {
                const q = new URLSearchParams({action, ...vals});
                const r = await fetch(`admin_sms_actions.php?${q}`, {credentials: 'same-origin'});
                const d = await r.json();
                if (!r.ok || !d.success) throw new Error(d.error || 'Request failed.');
                return d;
            }

            // ── Contacts ─────────────────────────────────────────────────────────
            async function dashLoadContacts() {
                const category = document.getElementById('sms-dash-contact-filter').value;
                const data = await smsDashGet('get_contacts', {category});
                smsAllContacts = data.contacts || [];

                // Populate individual picker
                const ind = document.getElementById('sms-dash-individual');
                ind.innerHTML = '<option value="0">No individual selected (use category above)</option>' +
                    smsAllContacts.filter(c => Number(c.is_active) === 1)
                        .map(c => `<option value="${Number(c.id)}">${smsEsc(c.full_name)} · ${smsEsc(c.phone)} [${smsEsc(c.category)}]</option>`).join('');

                // Render table
                const tbody = document.getElementById('sms-dash-contact-rows');
                tbody.innerHTML = smsAllContacts.length
                    ? smsAllContacts.map(c => {
                        const active = Number(c.is_active) === 1;
                        return `<tr class="border-b border-gray-100 hover:bg-gray-50">
                            <td class="p-2.5 font-semibold">${smsEsc(c.full_name)}</td>
                            <td class="p-2.5 font-mono text-xs">${smsEsc(c.phone)}</td>
                            <td class="p-2.5">
                                <span class="rounded-full px-2 py-0.5 text-xs font-bold ${
                                    c.category==='Parents'?'bg-blue-50 text-blue-700':
                                    c.category==='Teachers'?'bg-green-50 text-green-700':
                                    c.category==='Staff'?'bg-purple-50 text-purple-700':
                                    c.category==='Alumni'?'bg-amber-50 text-amber-700':
                                    'bg-gray-100 text-gray-600'
                                }">${smsEsc(c.category)}</span>
                            </td>
                            <td class="p-2.5 text-xs text-gray-500">${smsEsc((c.class_level||'') + (c.stream ? ' · '+c.stream : ''))}</td>
                            <td class="p-2.5">
                                <span class="rounded-full px-2 py-0.5 text-xs font-bold ${active ? 'bg-green-50 text-green-700' : 'bg-red-50 text-red-600'}">
                                    ${active ? 'Active' : 'Inactive'}
                                </span>
                            </td>
                            <td class="p-2.5 text-right whitespace-nowrap">
                                <button type="button" data-edit-contact="${Number(c.id)}" class="px-2 py-1 text-xs font-bold text-amber-700 hover:underline">Edit</button>
                                <button type="button" data-toggle-contact="${Number(c.id)}" class="px-2 py-1 text-xs font-bold ${active ? 'text-gray-600' : 'text-green-700'} hover:underline">${active ? 'Disable' : 'Enable'}</button>
                                <button type="button" data-delete-contact="${Number(c.id)}" class="px-2 py-1 text-xs font-bold text-red-700 hover:underline">Delete</button>
                            </td>
                        </tr>`;
                    }).join('')
                    : '<tr><td colspan="6" class="p-6 text-center text-gray-400">No contacts found.</td></tr>';

                if (window.lucide) lucide.createIcons();
            }

            // ── SMS Logs ──────────────────────────────────────────────────────
            async function dashLoadLogs() {
                try {
                    const d = await smsDashGet('get_sms_logs', {limit: '50'});
                    const rows = document.getElementById('sms-dash-log-rows');
                    const statusBadge = s => {
                        const m = {SUCCESS:'bg-green-50 text-green-700', PARTIAL:'bg-amber-50 text-amber-700', FAILED:'bg-red-50 text-red-700'};
                        return `<span class="rounded-full px-2 py-0.5 text-xs font-bold ${m[s]||'bg-gray-100 text-gray-600'}">${smsEsc(s)}</span>`;
                    };
                    rows.innerHTML = d.logs.length
                        ? d.logs.map(l => `<tr class="border-b border-gray-100 hover:bg-gray-50">
                            <td class="p-2.5 text-xs tabular-nums text-gray-500">${smsEsc(l.sent_at)}</td>
                            <td class="p-2.5 font-bold tabular-nums">${Number(l.recipient_count)}</td>
                            <td class="p-2.5 text-xs">${smsEsc(l.category_filter)}</td>
                            <td class="p-2.5 text-xs text-gray-500 capitalize">${smsEsc(l.sender_role)}</td>
                            <td class="p-2.5 max-w-xs truncate text-xs">${smsEsc(l.message_preview)}</td>
                            <td class="p-2.5">${statusBadge(l.status)}</td>
                          </tr>`).join('')
                        : '<tr><td colspan="6" class="p-6 text-center text-gray-400">No SMS batches sent yet.</td></tr>';
                } catch (e) { showSmsMsg(e.message); }
            }

            // ── Character counter ─────────────────────────────────────────────
            function updateSmsCharCount() {
                const txt = (document.getElementById('sms-dash-message').value || '');
                const len = [...txt].length;
                const smsLen = len <= 160 ? 160 : Math.ceil(len / 153) * 153;
                const parts = len === 0 ? 0 : Math.ceil(len / (len <= 160 ? 160 : 153));
                document.getElementById('sms-dash-char-count').textContent =
                    `${len} / 1600 chars · ${parts} SMS part${parts !== 1 ? 's' : ''}`;
            }

            // ── Preview recipients ────────────────────────────────────────────
            async function dashPreviewRecipients() {
                const indId = document.getElementById('sms-dash-individual').value;
                const cat   = document.getElementById('sms-dash-category').value;
                const d = await smsDashPost('preview_recipients', {category: cat, individual_id: indId});
                document.getElementById('sms-dash-recipient-count').textContent = `(${d.total})`;
                const ul = document.getElementById('sms-dash-recipient-preview');
                ul.innerHTML = d.recipients.length
                    ? d.recipients.slice(0, 100).map(c =>
                        `<li class="py-2"><span class="font-semibold text-gray-800">${smsEsc(c.full_name)}</span>
                         <span class="block font-mono text-gray-400">${smsEsc(c.phone)}</span></li>`).join('')
                    : '<li class="py-3 text-gray-400">No active recipients for this selection.</li>';
                if (d.total > 100) ul.insertAdjacentHTML('beforeend',
                    `<li class="py-2 text-gray-400 text-xs">…and ${d.total - 100} more.</li>`);
                return d.total;
            }

            // ── Contact table actions (edit / toggle / delete) ────────────────
            document.getElementById('sms-dash-contact-rows').addEventListener('click', async ev => {
                const editId   = ev.target.dataset.editContact;
                const togId    = ev.target.dataset.toggleContact;
                const delId    = ev.target.dataset.deleteContact;
                try {
                    if (editId) {
                        const c = smsAllContacts.find(x => Number(x.id) === Number(editId));
                        if (!c) return;
                        const f = document.getElementById('sms-dash-contact-form');
                        ['contact_id','full_name','phone','category','class_level','stream','notes']
                            .forEach(k => { if (f.elements[k]) f.elements[k].value = c[k] || ''; });
                        document.getElementById('sms-dash-contact-id').value = c.id;
                        document.getElementById('sms-dash-contact-save').textContent = 'Save changes';
                        document.getElementById('sms-dash-contact-cancel').classList.remove('hidden');
                        f.scrollIntoView({behavior:'smooth', block:'center'});
                    } else if (togId) {
                        await smsDashPost('toggle_contact', {contact_id: togId});
                        await dashLoadContacts();
                    } else if (delId && window.confirm('Delete this contact permanently?')) {
                        await smsDashPost('delete_contact', {contact_id: delId});
                        await dashLoadContacts();
                    }
                } catch (e) { showSmsMsg(e.message); }
            });

            // ── Contact form submit ───────────────────────────────────────────
            document.getElementById('sms-dash-contact-form').addEventListener('submit', async ev => {
                ev.preventDefault();
                try {
                    await smsDashPost('save_contact', Object.fromEntries(new FormData(ev.currentTarget)));
                    ev.currentTarget.reset();
                    document.getElementById('sms-dash-contact-id').value = '';
                    document.getElementById('sms-dash-contact-save').textContent = 'Add contact';
                    document.getElementById('sms-dash-contact-cancel').classList.add('hidden');
                    showSmsMsg('Contact saved.', true);
                    await dashLoadContacts();
                } catch (e) { showSmsMsg(e.message); }
            });

            document.getElementById('sms-dash-contact-cancel').addEventListener('click', () => {
                document.getElementById('sms-dash-contact-form').reset();
                document.getElementById('sms-dash-contact-id').value = '';
                document.getElementById('sms-dash-contact-save').textContent = 'Add contact';
                document.getElementById('sms-dash-contact-cancel').classList.add('hidden');
            });

            // ── Filters / refresh ─────────────────────────────────────────────
            document.getElementById('sms-dash-contact-filter').addEventListener('change', () =>
                dashLoadContacts().catch(e => showSmsMsg(e.message)));
            document.getElementById('sms-dash-refresh-contacts').addEventListener('click', () =>
                dashLoadContacts().catch(e => showSmsMsg(e.message)));
            document.getElementById('sms-dash-refresh-logs').addEventListener('click', () =>
                dashLoadLogs().catch(e => showSmsMsg(e.message)));

            // ── Import buttons ────────────────────────────────────────────────
            document.querySelectorAll('.sms-dash-import').forEach(btn =>
                btn.addEventListener('click', async () => {
                    try {
                        const d = await smsDashPost('import_contacts', {source: btn.dataset.import});
                        showSmsMsg(`✅ Imported ${d.imported} new contact(s), skipped ${d.skipped} duplicate(s).`, true);
                        await dashLoadContacts();
                    } catch (e) { showSmsMsg(e.message); }
                })
            );

            // ── Category ↔ individual sync ────────────────────────────────────
            document.getElementById('sms-dash-category').addEventListener('change', () =>
                { document.getElementById('sms-dash-individual').value = '0'; });
            document.getElementById('sms-dash-individual').addEventListener('change', () => {
                if (document.getElementById('sms-dash-individual').value !== '0')
                    document.getElementById('sms-dash-category').value = 'All';
            });

            // ── Char counter ──────────────────────────────────────────────────
            document.getElementById('sms-dash-message').addEventListener('input', updateSmsCharCount);

            // ── Preview button ────────────────────────────────────────────────
            document.getElementById('sms-dash-preview').addEventListener('click', async () => {
                try { await dashPreviewRecipients(); }
                catch (e) { showSmsMsg(e.message); }
            });

            // ── Send button ───────────────────────────────────────────────────
            document.getElementById('sms-dash-send').addEventListener('click', async () => {
                const msg = (document.getElementById('sms-dash-message').value || '').trim();
                if (!msg) return showSmsMsg('Please type a message before sending.');
                try {
                    const total = await dashPreviewRecipients();
                    if (!total) return showSmsMsg('No active recipients for this selection.');
                    if (!window.confirm(`Send this SMS to ${total} recipient(s)?\n\nMessage:\n${msg.slice(0, 200)}${msg.length > 200 ? '…' : ''}`)) return;
                    const btn = document.getElementById('sms-dash-send');
                    btn.disabled = true;
                    btn.innerHTML = '<i data-lucide="loader-2" class="w-3.5 h-3.5 animate-spin"></i> Sending…';
                    if (window.lucide) lucide.createIcons();
                    const d = await smsDashPost('send_bulk_sms', {
                        message: msg,
                        category: document.getElementById('sms-dash-category').value,
                        individual_id: document.getElementById('sms-dash-individual').value
                    });
                    showSmsMsg(d.message || (d.success ? 'SMS sent!' : 'Failed.'), d.success);
                    if (d.success) document.getElementById('sms-dash-message').value = '';
                    await dashLoadLogs();
                } catch (e) { showSmsMsg(e.message); }
                finally {
                    const btn = document.getElementById('sms-dash-send');
                    btn.disabled = false;
                    btn.innerHTML = '<i data-lucide="send" class="w-3.5 h-3.5"></i> Send SMS';
                    if (window.lucide) lucide.createIcons();
                }
            });

            // ── Portal Credentials Dispatcher ─────────────────────────────────
            let credTargets = {students: [], teachers: [], alumni: []};
            async function dashLoadCredentialTargets() {
                try {
                    const d = await smsDashGet('get_credential_targets');
                    credTargets = {
                        students: d.students || [],
                        teachers: d.teachers || [],
                        alumni:   d.alumni || []
                    };
                    populateCredentialPickers();
                } catch (e) {}
            }

            function populateCredentialPickers() {
                const cls = document.getElementById('cred-class-level')?.value || 'ALL';
                const stSel = document.getElementById('cred-student-id');
                if (stSel) {
                    const filtered = credTargets.students.filter(s => cls === 'ALL' || s.class_level === cls);
                    const withPhone = filtered.filter(s => s.normalized_phone).length;
                    stSel.innerHTML = `<option value="0">All in selection (${withPhone} with valid phone)</option>` +
                        filtered.map(s => `<option value="${Number(s.id)}">${smsEsc(s.full_name)} (${smsEsc(s.class_level)}) · LIN: ${smsEsc(s.lin_number || 'N/A')} · ${smsEsc(s.guardian_phone || 'No phone')}</option>`).join('');
                }

                const tSel = document.getElementById('cred-teacher-id');
                if (tSel) {
                    const withPhone = credTargets.teachers.filter(t => t.normalized_phone).length;
                    tSel.innerHTML = `<option value="0">All Active Teachers (${withPhone} of ${credTargets.teachers.length} with valid phone)</option>` +
                        credTargets.teachers.map(t => `<option value="${Number(t.id)}">${smsEsc(t.full_name)} · ${smsEsc(t.staff_id)} · ${smsEsc(t.phone || 'No phone')}</option>`).join('');
                }

                const oSel = document.getElementById('cred-other-preset');
                if (oSel) {
                    const alOpts = credTargets.alumni.map(a =>
                        `<option value="alumni:${Number(a.id)}" data-name="${smsEsc(a.name)}" data-phone="${smsEsc(a.phone || '')}" data-login="${smsEsc(a.email || '')}" data-role="Alumni Page Editor" data-alumnus="${Number(a.id)}">[Alumni] ${smsEsc(a.name)} · ${smsEsc(a.email || 'No email')} · ${smsEsc(a.phone || 'No phone')}</option>`
                    ).join('');
                    const ctOpts = smsAllContacts.map(c =>
                        `<option value="contact:${Number(c.id)}" data-name="${smsEsc(c.full_name)}" data-phone="${smsEsc(c.phone || '')}" data-login="" data-role="Portal Access" data-alumnus="0">[${smsEsc(c.category)}] ${smsEsc(c.full_name)} · ${smsEsc(c.phone)}</option>`
                    ).join('');
                    oSel.innerHTML = '<option value="">-- Type manually below or pick a saved person --</option>' + alOpts + ctOpts;
                }
            }

            document.getElementById('cred-target-group')?.addEventListener('change', ev => {
                const g = ev.target.value;
                document.getElementById('cred-parent-class-wrap')?.classList.toggle('hidden', g !== 'parents');
                document.getElementById('cred-parent-student-wrap')?.classList.toggle('hidden', g !== 'parents');
                document.getElementById('cred-teacher-wrap')?.classList.toggle('hidden', g !== 'teachers');
                document.getElementById('cred-other-picker-wrap')?.classList.toggle('hidden', g !== 'other');
                document.getElementById('cred-other-fields')?.classList.toggle('hidden', g !== 'other');
                document.getElementById('cred-sync-pwd-wrap')?.classList.toggle('hidden', g === 'other');
            });

            document.getElementById('cred-class-level')?.addEventListener('change', populateCredentialPickers);

            document.getElementById('cred-other-preset')?.addEventListener('change', ev => {
                const opt = ev.target.selectedOptions[0];
                if (!opt || !opt.value) return;
                document.getElementById('cred-recipient-name').value = opt.dataset.name || '';
                document.getElementById('cred-recipient-phone').value = opt.dataset.phone || '';
                if (opt.dataset.login) document.getElementById('cred-login-identifier').value = opt.dataset.login;
                if (opt.dataset.role) document.getElementById('cred-role-label').value = opt.dataset.role;
                document.getElementById('cred-alumnus-id').value = opt.dataset.alumnus || '0';
                document.getElementById('cred-grant-alumni-editor').checked = Number(opt.dataset.alumnus || 0) > 0;
            });

            document.getElementById('cred-gen-pwd')?.addEventListener('click', () => {
                const chars = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789';
                let out = 'Thm@';
                for (let i = 0; i < 6; i++) out += chars[Math.floor(Math.random() * chars.length)];
                document.getElementById('cred-temp-password').value = out;
            });

            document.getElementById('sms-dash-credentials-dispatch-form')?.addEventListener('submit', async ev => {
                ev.preventDefault();
                const f = ev.currentTarget;
                const vals = Object.fromEntries(new FormData(f));
                vals.sync_password = document.getElementById('cred-sync-password')?.checked ? '1' : '0';
                vals.grant_alumni_editor = document.getElementById('cred-grant-alumni-editor')?.checked ? '1' : '0';
                if (!window.confirm('Send portal login credentials via Ego SMS to the selected recipient(s)?')) return;

                const btn = document.getElementById('cred-send-btn');
                const orig = btn ? btn.innerHTML : '';
                if (btn) { btn.disabled = true; btn.textContent = 'Sending Credentials…'; }
                try {
                    const d = await smsDashPost('send_portal_credentials', vals);
                    showSmsMsg(d.message || 'Credentials sent.', !!d.success);
                    await dashLoadLogs();
                } catch (e) {
                    showSmsMsg(e.message || 'Failed to send credentials.');
                } finally {
                    if (btn) { btn.disabled = false; btn.innerHTML = orig; if (window.lucide) lucide.createIcons(); }
                }
            });

            // ── Initial load: trigger when SMS tab is active ───────────────────
            let bitlinkWalletCfg = {unit_price_ugx: 40, collection_fee_percent: 0, thamani_receipt_email: 'info@thamani.ac.ug'};
            let bitlinkPollTimer = null;

            async function dashLoadSmsWallet() {
                try {
                    const d = await smsDashGet('get_sms_wallet');
                    const balEl = document.getElementById('sms-dash-wallet-balance');
                    if (balEl) balEl.textContent = Number(d.wallet_balance || 0).toLocaleString();
                    if (d.config) {
                        bitlinkWalletCfg = d.config;
                        const em = document.getElementById('bitlink-receipt-email');
                        if (em && !em.dataset.touched) em.value = d.config.thamani_receipt_email || 'info@thamani.ac.ug';
                    }
                    recalcBitlinkTopup();
                } catch (e) {}
            }

            function recalcBitlinkTopup() {
                const units = Math.max(20, parseInt(document.getElementById('bitlink-sms-units')?.value || '600', 10) || 600);
                const unitPrice = Number(bitlinkWalletCfg.unit_price_ugx || 40);
                const subtotal = units * unitPrice;
                const procFees = 0;
                const total = subtotal;

                const uEl = document.getElementById('bitlink-calc-units');
                const sEl = document.getElementById('bitlink-calc-subtotal');
                const fEl = document.getElementById('bitlink-calc-fees');
                const tEl = document.getElementById('bitlink-calc-total');
                if (uEl) uEl.textContent = units.toLocaleString();
                if (sEl) sEl.textContent = 'UGX ' + subtotal.toLocaleString();
                if (fEl) fEl.textContent = 'UGX ' + procFees.toLocaleString();
                if (tEl) tEl.textContent = 'UGX ' + total.toLocaleString();
            }

            window.openBitlinkSmsTopupModal = function() {
                recalcBitlinkTopup();
                document.getElementById('modal-bitlink-sms-topup')?.classList.remove('hidden');
            };
            window.closeBitlinkSmsTopupModal = function() {
                clearInterval(bitlinkPollTimer);
                document.getElementById('modal-bitlink-sms-topup')?.classList.add('hidden');
            };

            document.querySelectorAll('.bitlink-pack-btn').forEach(btn => {
                btn.addEventListener('click', () => {
                    document.querySelectorAll('.bitlink-pack-btn').forEach(b => {
                        b.className = 'bitlink-pack-btn rounded-xl border border-gray-200 p-3 text-left hover:border-orange-500 transition';
                    });
                    btn.className = 'bitlink-pack-btn rounded-xl border-2 border-orange-500 bg-orange-50/40 p-3 text-left transition';
                    const u = document.getElementById('bitlink-sms-units');
                    if (u) { u.value = btn.dataset.smsPack; recalcBitlinkTopup(); }
                });
            });
            document.getElementById('bitlink-sms-units')?.addEventListener('input', recalcBitlinkTopup);
            document.getElementById('bitlink-receipt-email')?.addEventListener('input', ev => { ev.target.dataset.touched = '1'; });

            function showBitlinkTopupStatus(msg, style = 'info') {
                const box = document.getElementById('bitlink-topup-status');
                if (!box) return;
                box.textContent = msg;
                box.className = 'rounded-xl border px-4 py-3 text-xs font-semibold ' +
                    (style === 'success' ? 'border-emerald-200 bg-emerald-50 text-emerald-900' :
                     style === 'error' ? 'border-rose-200 bg-rose-50 text-rose-900' :
                     'border-orange-200 bg-orange-50 text-orange-950');
                box.classList.remove('hidden');
            }

            document.getElementById('bitlink-sms-topup-form')?.addEventListener('submit', async ev => {
                ev.preventDefault();
                clearInterval(bitlinkPollTimer);
                const btn = document.getElementById('bitlink-pay-submit-btn');
                const orig = btn ? btn.innerHTML : '';
                if (btn) { btn.disabled = true; btn.textContent = 'Sending Mobile Money Prompt…'; }
                try {
                    const vals = Object.fromEntries(new FormData(ev.currentTarget));
                    const d = await smsDashPost('initiate_sms_topup', vals);
                    if (d.wallet_balance !== undefined) {
                        const balEl = document.getElementById('sms-dash-wallet-balance');
                        if (balEl) balEl.textContent = Number(d.wallet_balance).toLocaleString();
                    }
                    if (d.payment_status === 'PAID') {
                        showBitlinkTopupStatus(d.message, 'success');
                        showSmsMsg(d.message, true);
                        if (btn) { btn.disabled = false; btn.innerHTML = orig; }
                        return;
                    }
                    showBitlinkTopupStatus(d.message, 'info');
                    let attempts = 0;
                    bitlinkPollTimer = setInterval(async () => {
                        attempts++;
                        try {
                            const p = await smsDashPost('poll_sms_topup', {order_number: d.order_number});
                            if (p.wallet_balance !== undefined) {
                                const balEl = document.getElementById('sms-dash-wallet-balance');
                                if (balEl) balEl.textContent = Number(p.wallet_balance).toLocaleString();
                            }
                            if (p.payment_status === 'PAID') {
                                clearInterval(bitlinkPollTimer);
                                showBitlinkTopupStatus(p.message, 'success');
                                showSmsMsg(p.message, true);
                                if (btn) { btn.disabled = false; btn.innerHTML = orig; }
                            } else if (p.payment_status === 'FAILED' || attempts >= 40) {
                                clearInterval(bitlinkPollTimer);
                                showBitlinkTopupStatus(p.message || 'Payment timed out.', 'error');
                                if (btn) { btn.disabled = false; btn.innerHTML = orig; }
                            }
                        } catch (err) {}
                    }, 3500);
                } catch (e) {
                    showBitlinkTopupStatus(e.message || 'Could not start bitlink pay payment.', 'error');
                    if (btn) { btn.disabled = false; btn.innerHTML = orig; }
                }
            });

            function smsDashInit() {
                dashLoadSmsWallet().catch(() => {});
                dashLoadContacts().then(() => dashLoadCredentialTargets()).catch(e => showSmsMsg(e.message));
                dashLoadLogs().catch(() => {});
            }

            // Load immediately if SMS tab is already active (deep-link), otherwise
            // load on first click of the SMS tab button.
            const smsBtnEl = document.getElementById('btn-tab-admin-sms');
            let smsDashLoaded = false;
            function triggerSmsLoad() {
                if (!smsDashLoaded) { smsDashLoaded = true; smsDashInit(); }
            }
            if (smsBtnEl) smsBtnEl.addEventListener('click', triggerSmsLoad);

            // If the page loaded directly on the SMS tab, init right away.
            if (document.getElementById('tab-admin-sms') &&
                !document.getElementById('tab-admin-sms').classList.contains('hidden')) {
                triggerSmsLoad();
            }
        })();
        // ════════════════════════════════════════════════════════════════════════
    </script>
    <script src="js/session-timeout.js" data-logout-url="admin_logout.php" defer></script>
<script>
function confirmReportSmsPublish(form, recipientCount) {
    const statusInput = form.querySelector('[name="status"]');
    const sendSms = form.querySelector('[name="send_sms"]');
    if (!statusInput || statusInput.value !== '1' || !sendSms || !sendSms.checked) return true;
    return confirm('Publish this report and send SMS to ' + recipientCount.toLocaleString() + ' parent/guardian recipient(s)?');
}
</script>
</body>
</html>