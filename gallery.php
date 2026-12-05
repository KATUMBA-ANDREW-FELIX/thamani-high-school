<?php
/**
 * Thamani High School - Gallery (Public View)
 * ----------------------------------------
 * - Displays all uploaded photos
 * - Admin can upload new photos from this page
 * - Category filter + lightbox preview
 */

session_start();
if (!function_exists('format_thamani_date')) {
    function format_thamani_date($value, string $format = 'd M Y'): string {
        if ($value === null || $value === '') {
            return 'N/A';
        }

        $timestamp = strtotime((string)$value);
        return $timestamp !== false ? date($format, $timestamp) : 'N/A';
    }
}
require_once 'conn.php';

$isAdmin   = !empty($_SESSION['admin_id']);
$isTeacher = !empty($_SESSION['teacher_id']);
$isStudent = !empty($_SESSION['student_id']);

if ($isAdmin) {
    $backLink   = 'admin_dashboard.php';
    $logoutLink = 'admin_logout.php';
    $viewerName = $_SESSION['admin_name'] ?? 'Admin';
} elseif ($isTeacher) {
    $backLink   = 'teacher_dashboard.php';
    $logoutLink = 'teacher_logout.php';
    $viewerName = $_SESSION['teacher_name'] ?? 'Teacher';
} elseif ($isStudent) {
    $backLink   = 'student-dashboard.php';
    $logoutLink = 'student_logout.php';
    $viewerName = $_SESSION['student_name'] ?? 'Student';
} else {
    $backLink   = 'home.php';
    $logoutLink = null;
    $viewerName = null;
}

// Fetch photos
$photos = [];
$dbError = '';

$sql = "SELECT id, title, caption, category, file_path, uploaded_at, uploaded_by
        FROM gallery_photos
        WHERE is_active = 1
        ORDER BY uploaded_at DESC";

$res = thamani_db_query($conn, $sql);
if ($res === false) {
    error_log('[Gallery Fetch] ' . thamani_db_error($conn));
    $dbError = 'Could not load gallery photos.';
} else {
    while ($row = thamani_db_fetch_assoc($res)) $photos[] = $row;
}

$flashHtml = '';
if (!empty($_SESSION['gallery_flash'])) {
    $flash = $_SESSION['gallery_flash'];
    unset($_SESSION['gallery_flash']);
    $colorMap = [
        'success' => ['bg-green-50', 'border-green-200', 'text-green-800'],
        'error'   => ['bg-red-50',   'border-red-200',   'text-red-800'],
        'info'    => ['bg-blue-50',  'border-blue-200',  'text-blue-800'],
    ];
    [$bg, $border, $text] = $colorMap[$flash['type']] ?? $colorMap['info'];
    $safeMsg = htmlspecialchars($flash['message'], ENT_QUOTES, 'UTF-8');
    $flashHtml = <<<HTML
        <div class="mb-6 {$bg} border {$border} {$text} px-5 py-4 rounded-xl text-sm font-semibold flex items-start gap-3">
            <svg xmlns="http://www.w3.org/2000/svg" class="w-5 h-5 flex-shrink-0 mt-0.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="12" y1="16" x2="12" y2="12"/><line x1="12" y1="8" x2="12.01" y2="8"/></svg>
            <span>{$safeMsg}</span>
        </div>
    HTML;
}

$photosPayload = json_encode(array_map(function($p) {
    return [
        'id'          => (int)$p['id'],
        'title'       => $p['title'],
        'caption'     => $p['caption'] ?? '',
        'category'    => $p['category'],
        'url'         => $p['file_path'],
        'uploaded'    => format_thamani_date($p['uploaded_at'] ?? null),
        'uploadedBy'  => (int)($p['uploaded_by'] ?? 0),
    ];
}, $photos), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Gallery - THAMANI HIGH SCHOOL - Kakiri</title>
    <link rel="preconnect" href="https://res.cloudinary.com" crossorigin>
    <link rel="dns-prefetch" href="https://res.cloudinary.com">
    <link rel="preconnect" href="https://unpkg.com" crossorigin>
    <link rel="icon" type="image/ico" href="favicon.ico" />
    <link rel="stylesheet" href="css/tailwind.min.css">
    <link rel="stylesheet" href="css/public-nav.css">
    <script defer src="js/public-nav.js"></script>
    <script src="https://unpkg.com/lucide@latest"></script>
    <style>
        .nav-link-active { background-color: #1F2937; color: #ffffff !important; }
        #page-loader {
            position: fixed; inset: 0; background: #1F2937;
            display: flex; align-items: center; justify-content: center;
            z-index: 9999; transition: opacity .5s ease, visibility .5s ease;
        }
        #page-loader.hidden { opacity: 0; visibility: hidden; pointer-events: none; display: none !important; }
        .filter-pill.active { background-color: #1F2937 !important; color: #D4AF37 !important; }
        .no-scrollbar::-webkit-scrollbar { display: none; }
        .no-scrollbar { -ms-overflow-style: none; scrollbar-width: none; }
    </style>
</head>
<body class="bg-gray-50 text-gray-900 font-sans flex flex-col min-h-screen">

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

    <div class="bg-brand-maroon text-white text-xs py-2 px-3 sm:px-4 text-center font-medium">
        <div class="max-w-7xl mx-auto w-full flex justify-between items-center gap-2">
            <span class="truncate max-w-[210px] sm:max-w-none text-[11px] sm:text-xs">📍 Kakiri Main Campus, Wakiso</span>
            <span class="hidden md:inline text-xs">📞 Enquiries: 0782 690 261 | ✉️ support@thamanihighschool.org</span>
            <span class="bg-brand-gold text-brand-green px-2 py-0.5 rounded font-extrabold uppercase tracking-wider text-[10px] shrink-0 whitespace-nowrap">Term III Active</span>
        </div>
    </div>

    <nav class="sticky top-0 z-50 bg-white shadow-md">
        <div class="max-w-7xl mx-auto px-3 sm:px-6 lg:px-8">
            <div class="flex justify-between h-16 sm:h-20 items-center">
                <a href="<?= $backLink ?>" class="flex items-center gap-2 sm:gap-3 min-w-0 flex-1 mr-2">
                    <img class="h-9 sm:h-12 w-auto shrink-0" src="thamani-logo.png" alt="Logo" onerror="this.src='favicon.svg'">
                    <div class="flex flex-col min-w-0">
                        <span class="text-base sm:text-xl lg:text-2xl font-bold tracking-tight text-brand-green truncate leading-tight">Thamani High School</span>
                        <span class="text-[9px] sm:text-[10px] font-semibold text-brand-maroon tracking-widest uppercase truncate"><?= $isAdmin ? 'Admin Control Panel' : ($isTeacher ? 'Teacher Portal' : 'Kakiri - Uganda') ?></span>
                    </div>
                </a>
                <div class="hidden lg:flex items-center space-x-2">
                    <a href="index.php" class="nav-link px-3 py-2 rounded-md text-sm font-medium transition-colors text-gray-700 hover:text-brand-green">Home</a>
                    <a href="enrollment.php" class="nav-link px-3 py-2 rounded-md text-sm font-medium transition-colors text-gray-700 hover:text-brand-green">Enrollment</a>
                    <a href="library.php" class="nav-link px-3 py-2 rounded-md text-sm font-medium transition-colors text-gray-700 hover:text-brand-green">Library</a>
                    <a href="gallery.php" class="nav-link px-3 py-2 rounded-md text-sm font-medium transition-colors text-white bg-brand-green">Gallery</a>
                    <a href="calendar.php" class="nav-link px-3 py-2 rounded-md text-sm font-medium transition-colors text-gray-700 hover:text-brand-green">Calendar & Fees</a>
                    <a href="alumni.php" class="nav-link px-3 py-2 rounded-md text-sm font-medium transition-colors text-gray-700 hover:text-brand-green">Achievements & Alumni</a>
                    <a href="map.php" class="nav-link px-3 py-2 rounded-md text-sm font-medium transition-colors text-gray-700 hover:text-brand-green">Campus Map</a>
                    <a href="about.php" class="nav-link px-3 py-2 rounded-md text-sm font-medium transition-colors text-gray-700 hover:text-brand-green">About Us</a>
                </div>
                <div class="hidden md:flex items-center space-x-2">
                    <?php if ($viewerName): ?>
                        <span class="text-xs text-gray-600 hidden xl:inline font-medium">
                            Signed in as <strong class="<?= $isAdmin ? 'text-brand-maroon' : 'text-brand-green' ?>"><?= htmlspecialchars($viewerName) ?></strong>
                        </span>
                        <a href="<?= $backLink ?>"
                           class="px-3.5 py-2 rounded-md text-xs font-bold text-white bg-brand-green hover:bg-brand-darkGreen transition-colors shadow flex items-center gap-1.5">
                            <i data-lucide="layout-dashboard" class="w-4 h-4 text-brand-gold"></i> Back to Dashboard
                        </a>
                        <a href="<?= $logoutLink ?>"
                           class="px-3.5 py-2 rounded-md text-xs font-bold text-white bg-brand-maroon hover:bg-red-900 transition-colors shadow flex items-center gap-1.5">
                            <i data-lucide="log-out" class="w-4 h-4"></i> Logout
                        </a>
                    <?php else: ?>
                        <a href="login.php"
                           class="px-3.5 py-2 rounded-md text-xs font-bold text-white bg-brand-green hover:bg-brand-darkGreen transition-colors shadow flex items-center gap-1.5">
                            <i data-lucide="log-in" class="w-4 h-4 text-brand-gold"></i> Portal Login
                        </a>
                    <?php endif; ?>
                </div>
                <div class="lg:hidden flex items-center">
                    <button onclick="document.getElementById('mobile-menu').classList.toggle('hidden')"
                            class="inline-flex items-center justify-center p-2 rounded-md text-gray-700 hover:text-brand-green hover:bg-gray-100">
                        <i data-lucide="menu" class="w-6 h-6"></i>
                    </button>
                </div>
            </div>
        </div>
        <div id="mobile-menu" class="hidden lg:hidden bg-white border-t border-gray-200 px-4 pt-2 pb-4 space-y-2">
            <a href="index.php" class="block px-3 py-2 rounded-md text-base font-medium text-gray-800 hover:bg-brand-lightGreen">Home</a>
            <a href="enrollment.php" class="block px-3 py-2 rounded-md text-base font-medium text-gray-800 hover:bg-brand-lightGreen">Enrollment</a>
            <a href="library.php" class="block px-3 py-2 rounded-md text-base font-medium text-gray-800 hover:bg-brand-lightGreen">Library</a>
            <a href="gallery.php" class="block px-3 py-2 rounded-md text-base font-medium text-white bg-brand-green">Gallery</a>
            <a href="calendar.php" class="block px-3 py-2 rounded-md text-base font-medium text-gray-800 hover:bg-brand-lightGreen">Calendar & Fees</a>
            <a href="alumni.php" class="block px-3 py-2 rounded-md text-base font-medium text-gray-800 hover:bg-brand-lightGreen">Achievements & Alumni</a>
            <a href="map.php" class="block px-3 py-2 rounded-md text-base font-medium text-gray-800 hover:bg-brand-lightGreen">Campus Map</a>
            <a href="about.php" class="block px-3 py-2 rounded-md text-base font-medium text-gray-800 hover:bg-brand-lightGreen">About Us</a>
            <?php if ($viewerName): ?>
                <div class="pt-2 border-t border-gray-100 flex flex-col gap-2">
                    <a href="<?= $backLink ?>" class="w-full py-2.5 rounded-md font-bold text-white bg-brand-green text-center flex items-center justify-center gap-2">
                        <i data-lucide="layout-dashboard" class="w-4 h-4 text-brand-gold"></i> Back to Dashboard
                    </a>
                    <a href="<?= $logoutLink ?>" class="w-full py-2.5 rounded-md font-bold text-white bg-brand-maroon text-center flex items-center justify-center gap-2">
                        <i data-lucide="log-out" class="w-4 h-4"></i> Logout
                    </a>
                </div>
            <?php else: ?>
                <div class="pt-2 border-t border-gray-100">
                    <a href="login.php" class="w-full py-2.5 rounded-md font-bold text-white bg-brand-green text-center flex items-center justify-center gap-2">
                        <i data-lucide="log-in" class="w-4 h-4 text-brand-gold"></i> Portal Login
                    </a>
                </div>
            <?php endif; ?>
        </div>
    </nav>

    <main class="flex-grow">
        <section class="py-12 bg-gray-50">
            <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">

                <?= $flashHtml ?>

                <div class="text-center mb-12">
                    <span class="inline-block px-4 py-1.5 rounded-full bg-brand-lightGreen text-brand-green font-bold text-xs uppercase tracking-wider mb-4">Vibrant Campus Life</span>
                    <h1 class="text-4xl font-bold text-brand-green mb-4">School Gallery</h1>
                    <p class="text-gray-600 max-w-2xl mx-auto">A visual journey through the cultural heritage, sporting excellence, and daily life at Thamani High School.</p>

                    <?php if ($isAdmin): ?>
                        <button onclick="openModal('modal-upload-gallery');" class="mt-6 inline-flex items-center gap-2 px-6 py-3 bg-brand-maroon text-white font-bold rounded-lg hover:bg-red-900 transition-all shadow-md hover:shadow-lg">
                            <i data-lucide="image-plus" class="w-5 h-5"></i> Upload Photo
                        </button>
                    <?php endif; ?>
                </div>

                <div id="category-filters" class="flex overflow-x-auto pb-3 gap-2 no-scrollbar mb-10 border-b border-gray-200 justify-center flex-wrap"></div>

                <div class="mb-6 flex items-center justify-between">
                    <p id="photo-count" class="text-sm text-gray-500 font-medium"></p>
                    <span class="bg-brand-lightGreen text-brand-green font-bold px-4 py-1.5 rounded-full text-xs">2026 Collection</span>
                </div>

                <div id="gallery-grid" class="grid grid-cols-2 md:grid-cols-3 lg:grid-cols-4 gap-4"></div>

                <div id="gallery-empty" class="hidden text-center py-20">
                    <i data-lucide="image-off" class="w-16 h-16 text-gray-300 mx-auto mb-4"></i>
                    <h3 class="text-xl font-bold text-gray-700 mb-2">No photos yet</h3>
                    <p class="text-gray-500 text-sm">Check back soon for updates from campus life.</p>
                </div>

            </div>
        </section>
    </main>

    <!-- ADMIN UPLOAD MODAL -->
    <?php if ($isAdmin): ?>
    <div id="modal-upload-gallery" class="hidden fixed inset-0 bg-black/70 z-50 flex items-center justify-center p-3 sm:p-6 overflow-hidden backdrop-blur-sm">
        <div class="bg-white rounded-2xl max-w-md w-full shadow-2xl max-h-[90vh] flex flex-col border border-gray-100 overflow-hidden my-auto">
            <div class="px-6 py-4 border-b border-gray-100 flex justify-between items-center bg-white flex-shrink-0">
                <h3 class="text-base sm:text-lg font-bold text-gray-900 flex items-center gap-2">
                    <i data-lucide="image-plus" class="w-5 h-5 text-amber-600"></i> Upload Gallery Photo
                </h3>
                <button onclick="closeModal('modal-upload-gallery');" class="text-gray-400 hover:text-gray-600 p-1 rounded-lg hover:bg-gray-100"><i data-lucide="x" class="w-5 h-5"></i></button>
            </div>
            <form action="admin_upload_gallery.php" method="post" enctype="multipart/form-data" class="flex flex-col flex-grow overflow-hidden min-h-0">
                <div class="p-6 space-y-4 overflow-y-auto flex-grow min-h-0">
                    <div>
                        <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Photo Title <span class="text-brand-maroon">*</span></label>
                        <input type="text" name="title" required maxlength="255" placeholder="e.g. Cultural Gala 2026" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-brand-maroon focus:outline-none">
                    </div>
                    <div>
                        <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Category <span class="text-brand-maroon">*</span></label>
                        <select name="category" required class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-brand-maroon focus:outline-none">
                            <option value="cultural">Cultural</option>
                            <option value="sports">Sports</option>
                            <option value="campus">Campus Life</option>
                            <option value="academic">Academic</option>
                            <option value="other">Other</option>
                        </select>
                    </div>
                    <div>
                        <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Caption <span class="text-gray-400 font-normal normal-case">(optional)</span></label>
                        <textarea name="caption" rows="2" maxlength="500" placeholder="Short caption..." class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-brand-maroon focus:outline-none resize-none"></textarea>
                    </div>
                    <div>
                        <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Image File <span class="text-brand-maroon">*</span></label>
                        <input type="file" name="photo_file" required accept="image/jpeg,image/png,image/webp,image/gif" class="w-full text-xs text-gray-600 border border-gray-300 rounded-lg p-2 focus:outline-none focus:ring-2 focus:ring-brand-maroon">
                        <p class="text-[11px] text-gray-500 mt-1">Allowed: JPG, PNG, WEBP, GIF. Max: 8 MB.</p>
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
    <?php endif; ?>

    <!-- LIGHTBOX -->
    <div id="lightbox" class="hidden fixed inset-0 bg-black/90 z-50 flex items-center justify-center p-4">
        <button onclick="closeLightbox()" class="absolute top-4 right-4 p-3 rounded-full bg-white/10 text-white hover:bg-white/20 transition-colors">
            <i data-lucide="x" class="w-6 h-6"></i>
        </button>
        <div class="max-w-5xl w-full max-h-full flex flex-col items-center gap-4">
            <img id="lightbox-img" src="" alt="Preview" class="max-h-[80vh] w-auto rounded-xl shadow-2xl object-contain">
            <div class="text-center">
                <h3 id="lightbox-title" class="text-white text-xl font-bold"></h3>
                <p id="lightbox-caption" class="text-gray-300 text-sm mt-1 max-w-xl mx-auto"></p>
            </div>
        </div>
    </div>

    <footer class="bg-brand-green text-white pt-16 pb-10 mt-auto border-t-4 border-brand-gold">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <div class="grid grid-cols-1 md:grid-cols-3 gap-10 mb-12">
                <div>
                    <h3 class="text-2xl font-bold mb-4 flex items-center gap-2">
                        <img src="thamani-logo.png" class="h-10 w-auto" alt="Logo" onerror="this.src='favicon.svg'">
                        <span>Thamani High School</span>
                    </h3>
                    <p class="text-gray-300 text-sm leading-relaxed mb-6">Empowering the next generation of Ugandan leaders through excellence in education, culture, and character building.</p>
                    <div class="flex space-x-5 text-brand-gold">
                        <svg class="w-6 h-6 cursor-pointer hover:text-white transition-colors fill-current" viewBox="0 0 24 24"><path d="M24 12.073c0-6.627-5.373-12-12-12s-12 5.373-12 12c0 5.99 4.388 10.954 10.125 11.854v-8.385H7.078v-3.47h3.047V9.43c0-3.007 1.792-4.669 4.533-4.669 1.312 0 2.686.235 2.686.235v2.953H15.83c-1.491 0-1.956.925-1.956 1.874v2.25h3.328l-.532 3.47h-2.796v8.385C19.612 23.027 24 18.062 24 12.073z"/></svg>
                        <svg class="w-6 h-6 cursor-pointer hover:text-white transition-colors fill-current" viewBox="0 0 24 24"><path d="M18.244 2.25h3.308l-7.227 8.26 8.502 11.24H16.17l-5.214-6.817L4.99 21.75H1.68l7.73-8.835L1.254 2.25H8.08l4.713 6.231zm-1.161 17.52h1.833L7.084 4.126H5.117z"/></svg>
                        <svg class="w-6 h-6 cursor-pointer hover:text-white transition-colors fill-current" viewBox="0 0 24 24"><path d="M12 2.163c3.204 0 3.584.012 4.85.07 3.252.148 4.771 1.691 4.919 4.919.058 1.265.069 1.645.069 4.849 0 3.205-.012 3.584-.069 4.849-.149 3.225-1.664 4.771-4.919 4.919-1.266.058-1.644.07-4.85.07-3.204 0-3.584-.012-4.849-.07-3.26-.149-4.771-1.699-4.919-4.92-.058-1.265-.07-1.644-.07-4.849 0-3.204.013-3.583.07-4.849.149-3.227 1.664-4.771 4.919-4.919 1.266-.057 1.645-.069 4.849-.069zm0-2.163c-3.259 0-3.667.014-4.947.072-4.358.2-6.78 2.618-6.98 6.98-.059 1.281-.073 1.689-.073 4.948 0 3.259.014 3.668.072 4.948.2 4.358 2.618 6.78 6.98 6.98 1.281.058 1.689.072 4.948.072 3.259 0 3.668-.014 4.948-.072 4.354-.2 6.782-2.618 6.979-6.98.059-1.28.073-1.689.073-4.948 0-3.259-.014-3.667-.072-4.947-.196-4.354-2.617-6.78-6.979-6.98-1.281-.059-1.69-.073-4.949-.073zm0 5.838c-3.403 0-6.162 2.759-6.162 6.162s2.759 6.163 6.162 6.163 6.162-2.759 6.162-6.163c0-3.403-2.759-6.162-6.162-6.162zm0 10.162c-2.209 0-4-1.79-4-4 0-2.209 1.791-4 4-4s4 1.791 4 4c0 2.21-1.791 4-4 4zm6.406-11.845c-.796 0-1.441.645-1.441 1.44s.645 1.44 1.441 1.44c.795 0 1.439-.645 1.439-1.44s-.644-1.44-1.439-1.44z"/></svg>
                    </div>
                </div>
                <div>
                    <h3 class="text-2xl font-bold mb-4">Quick Links</h3>
                    <ul class="space-y-3 text-gray-300 text-sm">
                        <li><a href="enrollment.php" class="hover:text-brand-gold transition-colors">Student Enrollment</a></li>
                        <li><a href="library.php" class="hover:text-brand-gold transition-colors">Digital Library</a></li>
                        <li><a href="calendar.php" class="hover:text-brand-gold transition-colors">Academic Calendar</a></li>
                        <li><a href="alumni.php" class="hover:text-brand-gold transition-colors">Alumni Network</a></li>
                        <li><a href="about.php" class="hover:text-brand-gold transition-colors">About Us</a></li>
                        <li><a href="login.php" class="hover:text-brand-gold transition-colors">Portal Login</a></li>
                    </ul>
                </div>
                <div>
                    <h3 class="text-2xl font-bold mb-4">Contact Us</h3>
                    <ul class="space-y-4 text-gray-300 text-sm">
                        <li class="flex items-center gap-3"><i data-lucide="map-pin" class="w-5 h-5 text-brand-gold shrink-0"></i><span>P.O. Box 212718, GPO Kampala, Uganda. Block 191, Plot 19/1083 Kiterede, Kakiri Town Council, Busiro North, Wakiso District, Uganda.</span></li>
                        <li class="flex items-center gap-3"><i data-lucide="phone" class="w-5 h-5 text-brand-gold"></i><a href="tel:+256782690261">0782 690 261</a></li>
                        <li class="flex items-center gap-3"><i data-lucide="mail" class="w-5 h-5 text-brand-gold"></i><a href="mailto:support@thamanihighschool.org">support@thamanihighschool.org</a></li>
                    </ul>
                </div>
            </div>
            <div class="pt-8 border-t border-brand-darkGreen text-center text-gray-400 text-sm flex justify-between items-center flex-wrap gap-2">
                <span>© 2026 Thamani High School. All rights reserved.</span>
                <span><?= $viewerName ? 'Signed in as ' . htmlspecialchars($viewerName) : 'Public View' ?></span>
            </div>
        </div>
    </footer>

    <script>
        const PHOTOS = <?= $photosPayload ?: '[]' ?>;
        const IS_ADMIN = <?= $isAdmin ? 'true' : 'false' ?>;
        const CURRENT_USER_ID = <?= (int)($_SESSION['teacher_id'] ?? $_SESSION['admin_id'] ?? 0) ?>;

        const CATEGORY_LABELS = {
            all:      { label: 'All Photos', icon: 'layout-grid' },
            cultural: { label: 'Cultural',   icon: 'music' },
            sports:   { label: 'Sports',     icon: 'trophy' },
            campus:   { label: 'Campus Life', icon: 'building' },
            academic: { label: 'Academic',   icon: 'book-open' },
            other:    { label: 'Other',      icon: 'image' }
        };

        let activeCategory = 'all';

        function renderFilters() {
            const wrap = document.getElementById('category-filters');
            if (!wrap) return;
            const present = new Set(PHOTOS.map(p => p.category));

            wrap.innerHTML = Object.entries(CATEGORY_LABELS)
                .filter(([k]) => k === 'all' || present.has(k))
                .map(([key, cfg]) => {
                    const isActive = activeCategory === key;
                    return `
                        <button onclick="setCategory('${key}')"
                                class="filter-pill px-5 py-2 rounded-full font-medium whitespace-nowrap transition-colors flex items-center gap-2 ${isActive ? 'active text-white' : 'bg-white text-gray-600 hover:bg-gray-100'}">
                            <i data-lucide="${cfg.icon}" class="w-4 h-4"></i> ${cfg.label}
                        </button>`;
                }).join('');
            lucide.createIcons();
        }

        function renderPhotos() {
            const grid  = document.getElementById('gallery-grid');
            const empty = document.getElementById('gallery-empty');
            const count = document.getElementById('photo-count');

            const list = PHOTOS.filter(p => activeCategory === 'all' || p.category === activeCategory);
            count.textContent = `Showing ${list.length} photo${list.length === 1 ? '' : 's'}`;

            if (list.length === 0) {
                grid.innerHTML = '';
                empty.classList.remove('hidden');
                return;
            }
            empty.classList.add('hidden');

            grid.innerHTML = list.map(p => {
                const canDelete = IS_ADMIN || (CURRENT_USER_ID > 0 && p.uploadedBy === CURRENT_USER_ID);

                return `
                <div onclick='openLightbox(${JSON.stringify(p).replace(/'/g, "&#39;")})'
                     class="group cursor-pointer bg-white rounded-xl overflow-hidden border border-gray-100 hover:shadow-lg transition-all relative">
                    ${canDelete ? `
                        <form action="delete_item.php" method="post" class="absolute top-2 right-2 z-20" onclick="event.stopPropagation();" onsubmit="return confirm('Are you sure you want to delete photo &quot;${p.title.replace(/'/g, "\\'")}&quot;?');">
                            <input type="hidden" name="type" value="gallery">
                            <input type="hidden" name="id" value="${p.id}">
                            <input type="hidden" name="redirect_to" value="gallery.php">
                            <button type="submit" class="p-2 bg-red-600/90 text-white rounded-full hover:bg-red-700 transition-colors shadow flex items-center justify-center" title="Delete photo">
                                <i data-lucide="trash-2" class="w-4 h-4"></i>
                            </button>
                        </form>
                    ` : ''}
                    <div class="relative aspect-square overflow-hidden bg-gray-100">
                        <img src="${p.url}" alt="${p.title.replace(/"/g, '&quot;')}"
                             class="w-full h-full object-cover group-hover:scale-110 transition-transform duration-500" loading="lazy">
                        <div class="absolute inset-0 bg-gradient-to-t from-black/70 via-transparent opacity-0 group-hover:opacity-100 transition-opacity flex items-end p-4">
                            <div class="text-white">
                                <div class="font-bold text-sm">${p.title}</div>
                                <div class="text-xs text-gray-200 uppercase">${p.category}</div>
                            </div>
                        </div>
                    </div>
                </div>
            `;
            }).join('');
            lucide.createIcons();
        }

        function setCategory(c) { activeCategory = c; renderFilters(); renderPhotos(); }

        function openModal(id)  { document.getElementById(id)?.classList.remove('hidden'); }
        function closeModal(id) { document.getElementById(id)?.classList.add('hidden'); }

        function openLightbox(photo) {
            document.getElementById('lightbox-img').src = photo.url;
            document.getElementById('lightbox-title').textContent = photo.title;
            document.getElementById('lightbox-caption').textContent = photo.caption || '';
            document.getElementById('lightbox').classList.remove('hidden');
            document.body.style.overflow = 'hidden';
        }

        function closeLightbox() {
            document.getElementById('lightbox').classList.add('hidden');
            document.body.style.overflow = '';
        }

        document.addEventListener('keydown', e => {
            if (e.key === 'Escape') closeLightbox();
        });
        document.getElementById('lightbox')?.addEventListener('click', e => {
            if (e.target.id === 'lightbox') closeLightbox();
        });

        lucide.createIcons();
        const hideLoader = () => document.getElementById('page-loader')?.classList.add('hidden');
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', hideLoader);
        } else {
            hideLoader();
        }
        setTimeout(hideLoader, 100);
        renderFilters();
        renderPhotos();
    </script>
</body>
</html>