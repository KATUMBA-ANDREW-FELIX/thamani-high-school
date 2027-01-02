<?php
require_once 'auth_admin.php';
require_admin_permission('calendar');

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

$expectedToken = (string)($_SESSION['home_articles_csrf_token'] ?? '');
$postedToken = $_POST['csrf_token'] ?? '';
if ($expectedToken === '' || !is_string($postedToken) || !hash_equals($expectedToken, $postedToken)) {
    $flashAndRedirect('error', 'Your session expired. Please try again.');
}

$action = $_POST['action'] ?? '';
if (!is_string($action)) {
    $flashAndRedirect('error', 'Invalid article action.');
}

if ($action === 'delete') {
    $articleId = filter_var($_POST['article_id'] ?? null, FILTER_VALIDATE_INT);
    if (!$articleId || $articleId < 1) {
        $flashAndRedirect('error', 'Please select a valid article to delete.');
    }

    $lookup = thamani_db_prepare($conn, 'SELECT image_path FROM home_articles WHERE id = ? LIMIT 1');
    if (!$lookup) {
        error_log('[Home Article Delete Prepare] ' . thamani_db_error($conn));
        $flashAndRedirect('error', 'Could not delete the article right now.');
    }
    thamani_db_stmt_bind_param($lookup, 'i', $articleId);
    $lookupExecuted = thamani_db_stmt_execute($lookup);
    $lookupResult = $lookupExecuted ? thamani_db_stmt_get_result($lookup) : false;
    $article = $lookupResult ? thamani_db_fetch_assoc($lookupResult) : null;
    thamani_db_stmt_close($lookup);

    if (!$lookupExecuted || !$article) {
        if (!$lookupExecuted) error_log('[Home Article Delete Lookup] ' . thamani_db_error($conn));
        $flashAndRedirect('error', $lookupExecuted ? 'That article no longer exists.' : 'Could not delete the article right now.');
    }

    $delete = thamani_db_prepare($conn, 'DELETE FROM home_articles WHERE id = ?');
    if (!$delete) {
        error_log('[Home Article Delete Prepare] ' . thamani_db_error($conn));
        $flashAndRedirect('error', 'Could not delete the article right now.');
    }
    thamani_db_stmt_bind_param($delete, 'i', $articleId);
    $deleted = thamani_db_stmt_execute($delete);
    if (!$deleted) error_log('[Home Article Delete Execute] ' . thamani_db_stmt_error($delete));
    thamani_db_stmt_close($delete);

    if (!$deleted) {
        $flashAndRedirect('error', 'Could not delete the article right now.');
    }

    $imagePath = $article['image_path'] ?? '';
    if (is_string($imagePath) && str_starts_with($imagePath, 'uploads/home_articles/')) {
        $imageFile = __DIR__ . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR
            . 'home_articles' . DIRECTORY_SEPARATOR . basename($imagePath);
        if (is_file($imageFile) && !unlink($imageFile)) {
            error_log('[Home Article Image Cleanup] Could not remove ' . $imageFile);
        }
    }
    $flashAndRedirect('success', 'Home page article deleted.');
}

if ($action !== 'create') {
    $flashAndRedirect('error', 'Invalid article action.');
}

$title = isset($_POST['title']) && is_string($_POST['title']) ? trim($_POST['title']) : '';
$content = isset($_POST['content']) && is_string($_POST['content']) ? trim($_POST['content']) : '';
$errors = [];
if ($title === '') {
    $errors[] = 'Article title is required.';
} elseif (mb_strlen($title) > 255) {
    $errors[] = 'Article title must be 255 characters or fewer.';
}
if ($content === '') {
    $errors[] = 'Article text is required.';
} elseif (mb_strlen($content) > 20000) {
    $errors[] = 'Article text must be 20,000 characters or fewer.';
}

$imagePath = null;
$storedImagePath = null;
$image = $_FILES['cover_image'] ?? null;
if (is_array($image) && isset($image['error']) && !is_array($image['error']) && $image['error'] !== UPLOAD_ERR_NO_FILE) {
    if ($image['error'] !== UPLOAD_ERR_OK) {
        $errors[] = 'The cover image could not be uploaded. Please try again.';
    } elseif (!isset($image['size']) || !is_numeric($image['size']) || (int)$image['size'] > 5 * 1024 * 1024) {
        $errors[] = 'The cover image must be no larger than 5 MB.';
    } else {
        $imageInfo = is_string($image['tmp_name'] ?? null) && is_uploaded_file($image['tmp_name'])
            ? @getimagesize($image['tmp_name'])
            : false;
        $imageTypes = [
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
        ];
        $mime = is_array($imageInfo) ? ($imageInfo['mime'] ?? '') : '';
        if (!isset($imageTypes[$mime])) {
            $errors[] = 'Cover image must be a valid JPG, PNG, or WebP image.';
        } else {
            $uploadDir = __DIR__ . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'home_articles' . DIRECTORY_SEPARATOR;
            if (!is_dir($uploadDir) && !mkdir($uploadDir, 0755, true) && !is_dir($uploadDir)) {
                $errors[] = 'The cover image could not be saved. Please contact ICT.';
            } else {
                $filename = 'article_' . bin2hex(random_bytes(16)) . '.' . $imageTypes[$mime];
                $storedImagePath = $uploadDir . $filename;
                if (!move_uploaded_file($image['tmp_name'], $storedImagePath)) {
                    $storedImagePath = null;
                    $errors[] = 'The cover image could not be saved. Please try again.';
                } else {
                    $imagePath = 'uploads/home_articles/' . $filename;
                }
            }
        }
    }
} elseif ($image !== null && (!is_array($image) || !isset($image['error']) || is_array($image['error']))) {
    $errors[] = 'Invalid cover image upload.';
}

if (!empty($errors)) {
    if ($storedImagePath !== null && is_file($storedImagePath) && !unlink($storedImagePath)) {
        error_log('[Home Article Upload Cleanup] Could not remove ' . $storedImagePath);
    }
    $flashAndRedirect('error', implode(' ', $errors));
}

$stmt = thamani_db_prepare(
    $conn,
    'INSERT INTO home_articles (title, content, image_path, created_by, is_published) VALUES (?, ?, ?, ?, 1)'
);
if (!$stmt) {
    error_log('[Home Article Insert Prepare] ' . thamani_db_error($conn));
    if ($storedImagePath !== null && is_file($storedImagePath) && !unlink($storedImagePath)) {
        error_log('[Home Article Upload Cleanup] Could not remove ' . $storedImagePath);
    }
    $flashAndRedirect('error', 'Could not save the article right now.');
}

$adminId = (int)$_SESSION['admin_id'];
thamani_db_stmt_bind_param($stmt, 'sssi', $title, $content, $imagePath, $adminId);
$saved = thamani_db_stmt_execute($stmt);
if (!$saved) error_log('[Home Article Insert Execute] ' . thamani_db_stmt_error($stmt));
thamani_db_stmt_close($stmt);

if (!$saved) {
    if ($storedImagePath !== null && is_file($storedImagePath) && !unlink($storedImagePath)) {
        error_log('[Home Article Upload Cleanup] Could not remove ' . $storedImagePath);
    }
    $flashAndRedirect('error', 'Could not save the article right now.');
}

$flashAndRedirect('success', 'Article published on the home page.');
