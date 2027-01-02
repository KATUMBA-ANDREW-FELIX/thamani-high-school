<?php
require_once __DIR__ . '/auth_admin.php';
require_admin_permission('site_settings');

$redirectUrl = 'admin_dashboard.php?tab=tab-admin-site-settings#tab-admin-site-settings';
$flashAndRedirect = static function (string $type, string $message) use ($redirectUrl): void {
    $_SESSION['admin_flash'] = ['type' => $type, 'message' => $message];
    header('Location: ' . $redirectUrl);
    exit;
};

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . $redirectUrl);
    exit;
}

$expectedToken = (string)($_SESSION['site_announcement_csrf_token'] ?? '');
$postedToken = $_POST['csrf_token'] ?? '';
if ($expectedToken === '' || !is_string($postedToken) || !hash_equals($expectedToken, $postedToken)) {
    $flashAndRedirect('error', 'Your session expired. Please try again.');
}

$announcement = $_POST['announcement'] ?? null;
if (!is_string($announcement)) {
    $flashAndRedirect('error', 'Please enter a valid banner message.');
}

$announcement = trim($announcement);
if (mb_strlen($announcement) > 500) {
    $flashAndRedirect('error', 'The banner message must be 500 characters or fewer.');
}

if (!thamani_set_setting($conn, 'site_announcement_bar', $announcement)) {
    error_log('[Site Announcement Save] ' . thamani_db_error($conn));
    $flashAndRedirect('error', 'Could not save the banner message right now.');
}

$flashAndRedirect('success', 'The site banner message has been updated.');
