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

    <?php require __DIR__ . '/site_announcement_bar.php'; ?>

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

    <?php require __DIR__ . '/site_footer.php'; ?>

    <script>
        lucide.createIcons();
        window.addEventListener('load', () => {
            setTimeout(() => document.getElementById('page-loader')?.classList.add('hidden'), 400);
        });
    </script>
</body>
</html>