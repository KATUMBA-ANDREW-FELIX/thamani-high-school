<?php
require_once 'auth_admin.php';
require_admin_login();
require_once 'conn.php';

$redirectTo = 'admin_dashboard.php?tab=tab-admin-calendar#tab-admin-calendar';
$flashAndRedirect = function (string $type, string $message) use ($redirectTo): void {
    $_SESSION['admin_flash'] = ['type' => $type, 'message' => $message];
    header('Location: ' . $redirectTo);
    exit;
};

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . $redirectTo);
    exit;
}

$id = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT);
$action = $_POST['action'] ?? '';
if (!$id || $id < 1 || !in_array($action, ['toggle_home', 'toggle_pin'], true)) {
    $flashAndRedirect('error', 'Invalid document action.');
}

$check = thamani_db_prepare($conn, 'SELECT id, show_on_home, pin_to_top FROM calendar_documents WHERE id = ? LIMIT 1');
if (!$check) {
    $flashAndRedirect('error', 'Could not load that document.');
}
thamani_db_stmt_bind_param($check, 'i', $id);
thamani_db_stmt_execute($check);
$result = thamani_db_stmt_get_result($check);
$document = $result ? thamani_db_fetch_assoc($result) : null;
thamani_db_stmt_close($check);

if (!$document) {
    $flashAndRedirect('error', 'That document no longer exists.');
}

$showOnHome = (int)($document['show_on_home'] ?? 0);
$pinToTop = (int)($document['pin_to_top'] ?? 0);
if ($action === 'toggle_home') {
    $showOnHome = $showOnHome ? 0 : 1;
    if (!$showOnHome) $pinToTop = 0;
} else {
    $pinToTop = $showOnHome ? ($pinToTop ? 0 : 1) : 0;
}

$update = thamani_db_prepare(
    $conn,
    'UPDATE calendar_documents SET show_on_home = ?, pin_to_top = ? WHERE id = ?'
);
if (!$update) {
    $flashAndRedirect('error', 'Could not update that document.');
}
thamani_db_stmt_bind_param($update, 'iii', $showOnHome, $pinToTop, $id);
$saved = thamani_db_stmt_execute($update);
thamani_db_stmt_close($update);

$flashAndRedirect(
    $saved ? 'success' : 'error',
    $saved ? 'Latest News settings updated.' : 'Could not update the Latest News settings.'
);
