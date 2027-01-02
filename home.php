<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$isStudent = !empty($_SESSION['student_id']);
$isTeacher = !empty($_SESSION['teacher_id']);
$isAdmin   = !empty($_SESSION['admin_id']);
$isLoggedIn = $isStudent || $isTeacher || $isAdmin;

if (!function_exists('format_thamani_date')) {
    function format_thamani_date($value, string $format = 'd M Y'): string {
        if ($value === null || $value === '') return 'N/A';
        $timestamp = strtotime((string)$value);
        return $timestamp !== false ? date($format, $timestamp) : 'N/A';
    }
}

require_once __DIR__ . '/conn.php';
$homeNews = [];
$homeArticles = [];
$homeArticlesResult = thamani_db_query(
    $conn,
    "SELECT id, title, content, image_path, created_at
     FROM home_articles
     WHERE is_published = 1
     ORDER BY created_at DESC, id DESC
     LIMIT 3"
);
if ($homeArticlesResult) {
    while ($row = thamani_db_fetch_assoc($homeArticlesResult)) $homeArticles[] = $row;
} else {
    error_log('[Home Page Articles Fetch] ' . thamani_db_error($conn));
}

$homeNewsResult = thamani_db_query(
    $conn,
    "SELECT id, title, description, file_name, file_path, uploaded_at
     FROM calendar_documents
     WHERE is_active = 1 AND show_on_home = 1
     ORDER BY pin_to_top DESC, uploaded_at DESC, id DESC
     LIMIT 3"
);
if ($homeNewsResult) {
    while ($row = thamani_db_fetch_assoc($homeNewsResult)) $homeNews[] = $row;
}

$dashboardLink = 'home.php';
$logoutLink    = '#';
$viewerName    = '';

if ($isStudent) {
    $dashboardLink = 'student-dashboard.php';
    $logoutLink    = 'student_logout.php';
    $viewerName    = $_SESSION['student_name'] ?? 'Student';
} elseif ($isTeacher) {
    $dashboardLink = 'teacher_dashboard.php';
    $logoutLink    = 'teacher_logout.php';
    $viewerName    = $_SESSION['teacher_name'] ?? 'Teacher';
} elseif ($isAdmin) {
    $dashboardLink = 'admin_dashboard.php';
    $logoutLink    = 'admin_logout.php';
    $viewerName    = $_SESSION['admin_name'] ?? 'Admin';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>THAMANI HIGH SCHOOL - Kakiri | Excellence in Every Endeavor</title>
    <link rel="icon" type="image/ico" href="favicon.ico" />
    <link rel="stylesheet" href="css/tailwind.min.css">
    <link rel="stylesheet" href="css/public-nav.css">
    <script defer src="js/public-nav.js"></script>
    <script src="https://unpkg.com/lucide@latest"></script>
</head>
<body class="bg-gray-50 text-gray-900 font-sans flex flex-col min-h-screen">

    <!-- Page Loader -->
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
    <div class="bg-brand-maroon text-white text-xs py-2 px-3 sm:px-4 text-center font-medium">
        <div class="max-w-7xl mx-auto w-full flex justify-between items-center gap-2">
            <span class="truncate max-w-[210px] sm:max-w-none text-[11px] sm:text-xs">📍 Kakiri Main Campus, Wakiso</span>
            <span class="hidden md:inline text-xs">📞 Enquiries: 0782 690 261 | ✉️ support@thamanihighschool.org</span>
            <span class="bg-brand-gold text-brand-green px-2 py-0.5 rounded font-extrabold uppercase tracking-wider text-[10px] shrink-0 whitespace-nowrap">Term III Active</span>
        </div>
    </div>

    <!-- Main Navigation Bar -->
    <nav class="sticky top-0 z-50 bg-white shadow-md">
        <div class="max-w-7xl mx-auto px-3 sm:px-6 lg:px-8">
            <div class="flex justify-between h-16 sm:h-20 items-center">
                <div class="flex items-center min-w-0 flex-1 mr-2">
                    <a href="home.php" class="flex items-center gap-2 sm:gap-3 min-w-0">
                        <img class="h-9 sm:h-12 w-auto shrink-0" src="thamani-logo.png" alt="Thamani High School Logo" onerror="this.src='favicon.svg'">
                        <div class="flex flex-col min-w-0">
                            <span class="text-base sm:text-xl lg:text-2xl font-black tracking-tight text-brand-green truncate leading-tight">Thamani High School</span>
                            <span class="text-[9px] sm:text-[10px] font-semibold text-brand-maroon tracking-widest uppercase truncate">Kakiri - Uganda</span>
                        </div>
                    </a>
                </div>

                <!-- Public Navigation Links -->
                <div class="hidden lg:flex items-center space-x-1 font-medium text-sm">
                    <a href="home.php" class="nav-link px-3 py-2 rounded-md transition-colors text-white bg-brand-green font-bold">Home</a>
                    <a href="enrollment.php" class="nav-link px-3 py-2 rounded-md transition-colors text-gray-700 hover:text-brand-green">Enrollment</a>
                    <a href="library.php" class="nav-link px-3 py-2 rounded-md transition-colors text-gray-700 hover:text-brand-green">Library</a>
                    <a href="gallery.php" class="nav-link px-3 py-2 rounded-md transition-colors text-gray-700 hover:text-brand-green">Gallery</a>
                    <a href="calendar.php" class="nav-link px-3 py-2 rounded-md transition-colors text-gray-700 hover:text-brand-green">Calendar & Fees</a>
                    <a href="alumni.php" class="nav-link px-3 py-2 rounded-md transition-colors text-gray-700 hover:text-brand-green">Achievements & Alumni</a>
                    <a href="map.php" class="nav-link px-3 py-2 rounded-md transition-colors text-gray-700 hover:text-brand-green">Campus Map</a>
                    <a href="about.php" class="nav-link px-3 py-2 rounded-md transition-colors text-gray-700 hover:text-brand-green">About Us</a>
                </div>

                <!-- Right-side Actions: Smart Dashboard & Logout Controls or Unified Login Button -->
                <?php if ($isLoggedIn): ?>
                    <div class="hidden md:flex items-center space-x-2">
                        <span class="text-xs text-gray-600 hidden xl:inline font-medium">
                            Signed in as <strong class="text-brand-green"><?= htmlspecialchars($viewerName) ?></strong>
                        </span>
                        <a href="<?= $dashboardLink ?>"
                           class="px-3.5 py-2 rounded-md text-xs font-bold text-white bg-brand-green hover:bg-brand-darkGreen transition-colors shadow flex items-center gap-1.5">
                            <i data-lucide="layout-dashboard" class="w-4 h-4 text-brand-gold"></i> Back to Dashboard
                        </a>
                        <a href="<?= $logoutLink ?>"
                           class="px-3.5 py-2 rounded-md text-xs font-bold text-white bg-brand-maroon hover:bg-red-900 transition-colors shadow flex items-center gap-1.5">
                            <i data-lucide="log-out" class="w-4 h-4"></i> Logout
                        </a>
                    </div>
                <?php else: ?>
                    <div class="hidden md:flex items-center space-x-2">
                        <a href="login.php"
                           class="px-4 py-2 rounded-md text-xs font-bold text-white bg-brand-green hover:bg-brand-darkGreen transition-colors shadow flex items-center gap-1.5">
                            <i data-lucide="log-in" class="w-4 h-4 text-brand-gold"></i> Portal Login
                        </a>
                    </div>
                <?php endif; ?>

                <div class="lg:hidden flex items-center">
                    <button onclick="toggleMobileMenu();" class="inline-flex items-center justify-center p-2 rounded-md text-gray-700 hover:text-brand-green hover:bg-gray-100 focus:outline-none">
                        <i data-lucide="menu" class="w-6 h-6"></i>
                    </button>
                </div>
            </div>
        </div>

        <!-- Mobile Menu -->
        <div id="mobile-menu" class="hidden lg:hidden bg-white border-t border-gray-200 px-4 pt-2 pb-4 space-y-2">
            <a href="home.php" class="block px-3 py-2 rounded-md text-base font-medium text-gray-800 hover:bg-brand-lightGreen">Home</a>
            <a href="enrollment.php" class="block px-3 py-2 rounded-md text-base font-medium text-gray-800 hover:bg-brand-lightGreen">Enrollment</a>
            <a href="library.php" class="block px-3 py-2 rounded-md text-base font-medium text-gray-800 hover:bg-brand-lightGreen">Digital Library</a>
            <a href="gallery.php" class="block px-3 py-2 rounded-md text-base font-medium text-gray-800 hover:bg-brand-lightGreen">Gallery</a>
            <a href="calendar.php" class="block px-3 py-2 rounded-md text-base font-medium text-gray-800 hover:bg-brand-lightGreen">Calendar & Fees</a>
            <a href="alumni.php" class="block px-3 py-2 rounded-md text-base font-medium text-gray-800 hover:bg-brand-lightGreen">Achievements & Alumni</a>
            <a href="map.php" class="block px-3 py-2 rounded-md text-base font-medium text-gray-800 hover:bg-brand-lightGreen">Campus Map</a>
            <a href="about.php" class="block px-3 py-2 rounded-md text-base font-medium text-gray-800 hover:bg-brand-lightGreen">About Us</a>
            <?php if ($isLoggedIn): ?>
                <div class="pt-2 border-t border-gray-100 flex flex-col gap-2">
                    <a href="<?= $dashboardLink ?>" class="w-full py-2.5 rounded-md font-bold text-white bg-brand-green text-center flex items-center justify-center gap-2">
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
        <section id="page-home">
            <!-- Hero Banner -->
            <div class="relative h-[600px] flex items-center justify-center text-white overflow-hidden bg-brand-darkGreen">
                <div class="absolute inset-0 z-0 bg-cover bg-center transition-transform duration-1000 hover:scale-105 opacity-50" style="background-image: url('E90A3185.JPG');"></div>
                <div class="absolute inset-0 bg-gradient-to-t from-brand-darkGreen via-brand-green/70 to-transparent"></div>
                <div class="relative z-10 max-w-4xl mx-auto text-center px-4">
                    <span class="inline-block px-4 py-1.5 rounded-full bg-brand-gold text-brand-green font-bold text-sm mb-4 uppercase tracking-wider shadow-lg">Thamani High School - Kakiri</span>
                    <h1 class="text-4xl md:text-6xl font-extrabold mb-6 tracking-tight leading-tight">Excellence in Every Endeavor</h1>
                    <p class="text-lg md:text-2xl mb-8 text-gray-200 max-w-3xl mx-auto font-light">Welcome to Thamani High School, where we nurture the leaders of tomorrow with Ugandan values and global standards.</p>
                    <div class="flex flex-wrap justify-center gap-4">
                        <a href="enrollment.php" class="px-8 py-3.5 rounded-full font-bold text-lg bg-brand-gold text-brand-green transition-all hover:shadow-xl hover:-translate-y-1 hover:bg-yellow-400">Enroll Now</a>
                        <a href="gallery.php" class="px-8 py-3.5 rounded-full font-bold text-lg border-2 border-white hover:bg-white hover:text-brand-green transition-all">Explore Campus</a>
                    </div>
                </div>
            </div>

            <!-- 4 Quick Access Feature Cards -->
            <div class="py-20 bg-white border-b border-gray-100">
                <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
                    <div class="grid grid-cols-1 md:grid-cols-4 gap-8">
                        <a href="library.php" class="block p-8 rounded-2xl bg-gray-50 text-center shadow-sm hover:shadow-xl transition-all group border border-gray-100 hover:border-brand-green/30">
                            <div class="w-16 h-16 mx-auto rounded-full flex items-center justify-center mb-6 bg-brand-green/10 text-brand-green group-hover:bg-brand-green group-hover:text-white transition-colors"><i data-lucide="book-open" class="w-8 h-8"></i></div>
                            <h3 class="text-xl font-bold mb-3 text-brand-green">Digital Library</h3>
                            <p class="text-gray-600 mb-6 text-sm">Access local curriculum materials anytime.</p>
                            <span class="inline-flex items-center font-bold text-brand-maroon text-sm group-hover:translate-x-1 transition-transform">Learn More <i data-lucide="arrow-right" class="ml-2 w-4 h-4"></i></span>
                        </a>
                        <a href="enrollment.php" class="block p-8 rounded-2xl bg-gray-50 text-center shadow-sm hover:shadow-xl transition-all group border border-gray-100 hover:border-brand-green/30">
                            <div class="w-16 h-16 mx-auto rounded-full flex items-center justify-center mb-6 bg-brand-green/10 text-brand-green group-hover:bg-brand-green group-hover:text-white transition-colors"><i data-lucide="users" class="w-8 h-8"></i></div>
                            <h3 class="text-xl font-bold mb-3 text-brand-green">Enrollment Portal</h3>
                            <p class="text-gray-600 mb-6 text-sm">Register your child for the upcoming academic year.</p>
                            <span class="inline-flex items-center font-bold text-brand-maroon text-sm group-hover:translate-x-1 transition-transform">Learn More <i data-lucide="arrow-right" class="ml-2 w-4 h-4"></i></span>
                        </a>
                        <a href="gallery.php" class="block p-8 rounded-2xl bg-gray-50 text-center shadow-sm hover:shadow-xl transition-all group border border-gray-100 hover:border-brand-green/30">
                            <div class="w-16 h-16 mx-auto rounded-full flex items-center justify-center mb-6 bg-brand-green/10 text-brand-green group-hover:bg-brand-green group-hover:text-white transition-colors"><i data-lucide="trophy" class="w-8 h-8"></i></div>
                            <h3 class="text-xl font-bold mb-3 text-brand-green">Sports & Culture</h3>
                            <p class="text-gray-600 mb-6 text-sm">Vibrant gallery of our achievements.</p>
                            <span class="inline-flex items-center font-bold text-brand-maroon text-sm group-hover:translate-x-1 transition-transform">Learn More <i data-lucide="arrow-right" class="ml-2 w-4 h-4"></i></span>
                        </a>
                        <a href="calendar.php" class="block p-8 rounded-2xl bg-gray-50 text-center shadow-sm hover:shadow-xl transition-all group border border-gray-100 hover:border-brand-green/30">
                            <div class="w-16 h-16 mx-auto rounded-full flex items-center justify-center mb-6 bg-brand-green/10 text-brand-green group-hover:bg-brand-green group-hover:text-white transition-colors"><i data-lucide="calendar" class="w-8 h-8"></i></div>
                            <h3 class="text-xl font-bold mb-3 text-brand-green">Academic Calendar</h3>
                            <p class="text-gray-600 mb-6 text-sm">Stay updated with termly schedules.</p>
                            <span class="inline-flex items-center font-bold text-brand-maroon text-sm group-hover:translate-x-1 transition-transform">Learn More <i data-lucide="arrow-right" class="ml-2 w-4 h-4"></i></span>
                        </a>
                    </div>
                </div>
            </div>

            <!-- Latest News Section -->
            <div class="py-20 bg-gray-50">
                <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
                    <div class="flex justify-between items-end mb-12">
                        <div>
                            <h2 class="text-4xl font-bold text-brand-green mb-2">Latest News</h2>
                            <p class="text-gray-600">Stay updated with the latest happenings at Thamani High School.</p>
                        </div>
                        <a href="calendar.php" class="px-6 py-2.5 rounded-lg font-bold border-2 border-brand-green text-brand-green hover:bg-brand-green hover:text-white transition-colors text-sm">View Calendar &amp; Documents</a>
                    </div>
                    <?php if (!empty($homeArticles)): ?>
                        <div class="grid grid-cols-1 md:grid-cols-3 gap-8 mb-8">
                            <?php foreach ($homeArticles as $article): ?>
                                <article class="bg-white rounded-2xl shadow-sm border border-gray-100 hover:shadow-md transition-shadow overflow-hidden">
                                    <?php if (!empty($article['image_path'])): ?>
                                        <img src="<?= htmlspecialchars((string)$article['image_path'], ENT_QUOTES, 'UTF-8') ?>" alt="" class="w-full h-48 object-cover">
                                    <?php endif; ?>
                                    <div class="p-6">
                                        <span class="inline-block px-3 py-1 rounded-full bg-brand-lightMaroon text-brand-maroon font-bold text-xs mb-3">
                                            Article • <?= htmlspecialchars(format_thamani_date($article['created_at'] ?? null, 'Y-m-d'), ENT_QUOTES, 'UTF-8') ?>
                                        </span>
                                        <h3 class="text-xl font-bold text-brand-green mb-3"><?= htmlspecialchars((string)$article['title'], ENT_QUOTES, 'UTF-8') ?></h3>
                                        <p class="text-gray-600 text-sm"><?= nl2br(htmlspecialchars((string)$article['content'], ENT_QUOTES, 'UTF-8')) ?></p>
                                    </div>
                                </article>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                    <div id="home-circulars-container" class="grid grid-cols-1 md:grid-cols-3 gap-8">
                        <?php if (!empty($homeNews)): ?>
                            <?php foreach ($homeNews as $news): ?>
                                <article class="bg-white rounded-2xl p-6 shadow-sm border border-gray-100 hover:shadow-md transition-shadow flex flex-col justify-between">
                                    <div>
                                        <span class="inline-block px-3 py-1 rounded-full bg-brand-lightMaroon text-brand-maroon font-bold text-xs mb-3">
                                            Circular • <?= htmlspecialchars(format_thamani_date($news['uploaded_at'] ?? null, 'Y-m-d'), ENT_QUOTES, 'UTF-8') ?>
                                        </span>
                                        <h3 class="text-xl font-bold text-brand-green mb-2"><?= htmlspecialchars($news['title'], ENT_QUOTES, 'UTF-8') ?></h3>
                                        <?php if (!empty($news['description'])): ?>
                                            <p class="text-gray-600 text-sm line-clamp-3 mb-4"><?= htmlspecialchars($news['description'], ENT_QUOTES, 'UTF-8') ?></p>
                                        <?php endif; ?>
                                    </div>
                                    <div class="pt-4 border-t border-gray-100 flex justify-between items-center gap-3">
                                        <span class="text-xs text-gray-500 font-semibold truncate"><?= htmlspecialchars($news['file_name'], ENT_QUOTES, 'UTF-8') ?></span>
                                        <a href="<?= htmlspecialchars($news['file_path'], ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener" class="text-brand-maroon font-bold text-xs hover:underline whitespace-nowrap">Download ↓</a>
                                    </div>
                                </article>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <p class="text-gray-500 text-sm"><?= empty($homeArticles) ? 'No news documents are currently published.' : 'No circular documents are currently published.' ?></p>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <!-- Alumni CTA Section -->
            <div class="py-20 bg-brand-maroon text-white text-center">
                <div class="max-w-4xl mx-auto px-4">
                    <h2 class="text-4xl font-bold mb-6">Join Our Alumni Network</h2>
                    <p class="text-xl mb-8 opacity-90 font-light">Are you a former student? Register now for upcoming networking events and stay connected with your alma mater.</p>
                    <a href="alumni.php" class="inline-block px-10 py-4 rounded-full font-bold text-lg text-brand-maroon bg-white hover:bg-brand-gold transition-all hover:scale-105 shadow-xl">Register for Alumni Events</a>
                </div>
            </div>
        </section>
    </main>

    <!-- FOOTER -->
    <footer class="bg-brand-green text-white pt-16 pb-10 mt-auto border-t-4 border-brand-gold">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <div class="grid grid-cols-1 md:grid-cols-3 gap-10 mb-12">
                <div>
                    <h3 class="text-2xl font-bold mb-4 flex items-center gap-2">
                        <img src="thamani-logo.png" class="h-10 w-auto" alt="Logo" onerror="this.src='favicon.svg'">
                        <span>Thamani High School</span>
                    </h3>
                    <p class="text-gray-300 text-sm leading-relaxed mb-6">We nurture confident, curious and compassionate learners who excel academically and make a positive impact in their world.</p>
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
                        <li><a href="alumni.php" class="hover:text-brand-gold transition-colors">Achievements & Alumni Association</a></li>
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
            <div class="pt-8 border-t border-brand-darkGreen text-center text-gray-400 text-sm flex justify-between items-center">
                <span>© 2026 Thamani High School. All rights reserved.</span>
                <span>Standalone Web App</span>
            </div>
        </div>
    </footer>

    <script>
        lucide.createIcons();
        window.addEventListener('load', () => {
            setTimeout(() => document.getElementById('page-loader')?.classList.add('hidden'), 400);
        });
    </script>
</body>
</html>