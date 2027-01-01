<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$isStudent = !empty($_SESSION['student_id']);
$isTeacher = !empty($_SESSION['teacher_id']);
$isAdmin = !empty($_SESSION['admin_id']);
$isLoggedIn = $isStudent || $isTeacher || $isAdmin;
$dashboardLink = $isStudent ? 'student-dashboard.php' : ($isTeacher ? 'teacher_dashboard.php' : ($isAdmin ? 'admin_dashboard.php' : ''));
$logoutLink = $isStudent ? 'student_logout.php' : ($isTeacher ? 'teacher_logout.php' : ($isAdmin ? 'admin_logout.php' : ''));
$viewerName = $isStudent
    ? ($_SESSION['student_name'] ?? 'Student')
    : ($isTeacher ? ($_SESSION['teacher_name'] ?? 'Teacher') : ($isAdmin ? ($_SESSION['admin_name'] ?? 'Admin') : ''));
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>About Us - Thamani High School, Kakiri</title>
    <link rel="icon" type="image/ico" href="favicon.ico">
    <link rel="stylesheet" href="css/tailwind.min.css">
    <link rel="stylesheet" href="css/public-nav.css">
    <script defer src="js/public-nav.js"></script>
    <script src="https://unpkg.com/lucide@latest"></script>
</head>
<body class="bg-gray-50 text-gray-900 font-sans flex flex-col min-h-screen">
    <div class="bg-brand-green text-white text-xs py-2 px-4 text-center font-medium">
        <div class="max-w-7xl mx-auto w-full flex justify-between items-center gap-2">
            <span class="truncate">Thamani School Kakiri, Wakiso District</span>
            <span class="hidden sm:inline">Enquiries: <a href="tel:+256782690261" class="underline">0782 690 261</a> | <a href="mailto:support@thamanihighschool.org" class="underline">support@thamanihighschool.org</a></span>
            <span class="bg-brand-gold text-brand-green px-2.5 py-0.5 rounded font-bold uppercase tracking-wider text-[10px]">Crown with Excellence</span>
        </div>
    </div>

    <nav class="sticky top-0 z-50 bg-white shadow-md">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <div class="flex justify-between h-20 items-center">
                <a href="home.php" class="flex items-center gap-2 sm:gap-3 min-w-0">
                    <img class="h-10 sm:h-12 w-auto" src="thamani-logo.png" alt="Thamani High School Logo" onerror="this.src='favicon.svg'">
                    <span class="text-lg sm:text-2xl font-black text-brand-green truncate">Thamani High School</span>
                </a>
                <div class="hidden lg:flex items-center gap-1">
                    <a href="home.php" class="nav-link px-3 py-2 rounded-md text-sm font-medium text-gray-700 hover:text-brand-green">Home</a>
                    <a href="enrollment.php" class="nav-link px-3 py-2 rounded-md text-sm font-medium text-gray-700 hover:text-brand-green">Enrollment</a>
                    <a href="library.php" class="nav-link px-3 py-2 rounded-md text-sm font-medium text-gray-700 hover:text-brand-green">Library</a>
                    <a href="gallery.php" class="nav-link px-3 py-2 rounded-md text-sm font-medium text-gray-700 hover:text-brand-green">Gallery</a>
                    <a href="calendar.php" class="nav-link px-3 py-2 rounded-md text-sm font-medium text-gray-700 hover:text-brand-green">Calendar &amp; Fees</a>
                    <a href="alumni.php" class="nav-link px-3 py-2 rounded-md text-sm font-medium text-gray-700 hover:text-brand-green">Achievements &amp; Alumni</a>
                    <a href="map.php" class="nav-link px-3 py-2 rounded-md text-sm font-medium text-gray-700 hover:text-brand-green">Campus Map</a>
                    <a href="about.php" aria-current="page" class="nav-link px-3 py-2 rounded-md text-sm font-semibold text-brand-green bg-gray-100">About Us</a>
                    <?php if ($isLoggedIn): ?>
                        <a href="<?= htmlspecialchars($dashboardLink, ENT_QUOTES, 'UTF-8') ?>" class="px-3 py-2 rounded-md text-xs font-bold text-white bg-brand-green">Dashboard</a>
                        <a href="<?= htmlspecialchars($logoutLink, ENT_QUOTES, 'UTF-8') ?>" class="px-3 py-2 rounded-md text-xs font-bold text-white bg-brand-green">Logout</a>
                    <?php else: ?>
                        <a href="login.php" class="px-3 py-2 rounded-md text-xs font-bold text-white bg-brand-green">Portal Login</a>
                    <?php endif; ?>
                </div>
                <button type="button" onclick="toggleMobileMenu();" aria-label="Toggle navigation menu" aria-controls="mobile-menu" class="lg:hidden p-2 rounded-md text-gray-700 hover:bg-gray-100">
                    <i data-lucide="menu" class="w-6 h-6"></i>
                </button>
            </div>
        </div>
        <div id="mobile-menu" class="hidden lg:hidden bg-white border-t border-gray-200 px-4 pt-2 pb-4 space-y-2">
            <a href="home.php" class="block px-3 py-2 text-gray-800 hover:bg-brand-lightGreen rounded-md">Home</a>
            <a href="enrollment.php" class="block px-3 py-2 text-gray-800 hover:bg-brand-lightGreen rounded-md">Enrollment</a>
            <a href="library.php" class="block px-3 py-2 text-gray-800 hover:bg-brand-lightGreen rounded-md">Library</a>
            <a href="gallery.php" class="block px-3 py-2 text-gray-800 hover:bg-brand-lightGreen rounded-md">Gallery</a>
            <a href="calendar.php" class="block px-3 py-2 text-gray-800 hover:bg-brand-lightGreen rounded-md">Calendar &amp; Fees</a>
            <a href="alumni.php" class="block px-3 py-2 text-gray-800 hover:bg-brand-lightGreen rounded-md">Achievements &amp; Alumni</a>
            <a href="map.php" class="block px-3 py-2 text-gray-800 hover:bg-brand-lightGreen rounded-md">Campus Map</a>
            <a href="about.php" class="block px-3 py-2 text-brand-green font-bold bg-brand-lightGreen rounded-md" aria-current="page">About Us</a>
            <?php if ($isLoggedIn): ?>
                <a href="<?= htmlspecialchars($dashboardLink, ENT_QUOTES, 'UTF-8') ?>" class="block px-3 py-2 text-white bg-brand-green rounded-md">Back to Dashboard</a>
                <a href="<?= htmlspecialchars($logoutLink, ENT_QUOTES, 'UTF-8') ?>" class="block px-3 py-2 text-white bg-brand-green rounded-md">Logout</a>
            <?php else: ?>
                <a href="login.php" class="block px-3 py-2 text-white bg-brand-green rounded-md">Portal Login</a>
            <?php endif; ?>
        </div>
    </nav>

    <main class="flex-grow">
        <section class="bg-brand-green text-white border-b-4 border-brand-gold">
            <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-16 sm:py-20">
                <span class="inline-flex items-center gap-2 px-3 py-1.5 rounded-full bg-white/10 text-brand-gold font-bold text-xs uppercase tracking-wider mb-5">
                    <i data-lucide="school" class="w-4 h-4"></i> About Thamani School Kakiri
                </span>
                <h1 class="text-4xl sm:text-5xl font-black mb-5">Crown with Excellence</h1>
                <p class="max-w-3xl text-lg sm:text-xl text-gray-100">We are a forward-thinking school committed to nurturing confident, curious and compassionate learners who excel academically and make a positive impact in their world.</p>
            </div>
        </section>

        <section class="py-14 sm:py-20">
            <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
                <div class="max-w-3xl mb-10 lg:mb-12">
                    <span class="text-amber-700 font-bold text-xs uppercase tracking-widest">What drives us</span>
                    <h2 class="text-3xl font-bold text-gray-900 mt-2">Vision &amp; Mission</h2>
                </div>
                <div class="grid lg:grid-cols-2 gap-6 lg:gap-10">
                    <article class="bg-white rounded-2xl border border-gray-200 border-t-4 border-t-brand-gold p-8 sm:p-10 shadow-sm flex flex-col">
                        <div class="flex items-start gap-4 sm:gap-5 mb-6 sm:mb-7">
                            <span class="w-12 h-12 sm:w-14 sm:h-14 shrink-0 rounded-xl bg-gray-100 text-amber-700 flex items-center justify-center">
                                <i data-lucide="eye" class="w-6 h-6 sm:w-7 sm:h-7"></i>
                            </span>
                            <div class="space-y-1">
                                <p class="text-[11px] font-bold uppercase tracking-[0.15em] text-gray-500">Our direction</p>
                                <h2 class="text-2xl sm:text-3xl font-bold text-gray-900 leading-tight">Our Vision</h2>
                            </div>
                        </div>
                        <p class="text-gray-700 text-base sm:text-lg leading-8">To be a premier centre of learning that nurtures Godliness, Excellence, Character, and Skills for a transformative future.</p>
                    </article>
                    <article class="bg-white rounded-2xl border border-gray-200 border-t-4 border-t-brand-gold p-8 sm:p-10 shadow-sm flex flex-col">
                        <div class="flex items-start gap-4 sm:gap-5 mb-6 sm:mb-7">
                            <span class="w-12 h-12 sm:w-14 sm:h-14 shrink-0 rounded-xl bg-amber-50 text-amber-700 flex items-center justify-center">
                                <i data-lucide="compass" class="w-6 h-6 sm:w-7 sm:h-7"></i>
                            </span>
                            <div class="space-y-1">
                                <p class="text-[11px] font-bold uppercase tracking-[0.15em] text-gray-500">Our purpose</p>
                                <h2 class="text-2xl sm:text-3xl font-bold text-gray-900 leading-tight">Our Mission</h2>
                            </div>
                        </div>
                        <p class="text-gray-700 text-base sm:text-lg leading-8">To raise Godly, excellent, and skilled learners of strong character.</p>
                    </article>
                </div>
            </div>
        </section>

        <section class="bg-gray-100 py-12 sm:py-16 border-y border-gray-200">
            <div class="max-w-5xl mx-auto px-4 sm:px-6 lg:px-8">
                <h2 class="text-2xl sm:text-3xl font-bold text-gray-900 mb-4">Our Strategic Aspiration</h2>
                <p class="text-gray-700 text-lg leading-relaxed">At Thamani School Kakiri, we cultivate learners of great worth (Thamani) who are grounded in Christ, distinguished by character, empowered with skills, and inspired to pursue excellence as they transform their communities, Uganda, and the world.</p>
            </div>
        </section>

        <section class="py-12 sm:py-16">
            <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
                <div class="max-w-3xl mb-8">
                    <span class="text-amber-700 font-bold text-xs uppercase tracking-widest">What guides us</span>
                    <h2 class="text-3xl font-bold text-gray-900 mt-2">Our Core Values</h2>
                </div>
                <div class="grid sm:grid-cols-2 xl:grid-cols-4 gap-5 sm:gap-6">
                    <article class="bg-white rounded-xl border border-gray-200 p-6 shadow-sm">
                        <h3 class="font-bold text-gray-900 text-lg mb-2">Godliness</h3>
                        <p class="text-gray-600 text-sm leading-relaxed">We nurture faith, integrity, worship, and Christ-centred living.</p>
                    </article>
                    <article class="bg-white rounded-xl border border-gray-200 p-6 shadow-sm">
                        <h3 class="font-bold text-gray-900 text-lg mb-2">Excellence</h3>
                        <p class="text-gray-600 text-sm leading-relaxed">We pursue the highest standards in learning, leadership, and service.</p>
                    </article>
                    <article class="bg-white rounded-xl border border-gray-200 p-6 shadow-sm">
                        <h3 class="font-bold text-gray-900 text-lg mb-2">Character</h3>
                        <p class="text-gray-600 text-sm leading-relaxed">We cultivate discipline, responsibility, honesty, respect, and servant leadership.</p>
                    </article>
                    <article class="bg-white rounded-xl border border-gray-200 p-6 shadow-sm">
                        <h3 class="font-bold text-gray-900 text-lg mb-2">Skills</h3>
                        <p class="text-gray-600 text-sm leading-relaxed">We develop practical, technological, entrepreneurial, leadership, and life skills.</p>
                    </article>
                </div>
            </div>
        </section>

        <section class="bg-gray-100 py-12 sm:py-16 border-y border-gray-200">
            <div class="max-w-5xl mx-auto px-4 sm:px-6 lg:px-8">
                <span class="text-amber-700 font-bold text-xs uppercase tracking-widest">Our Heritage</span>
                <h2 class="text-3xl font-bold text-gray-900 mt-2 mb-4">A foundation for a transformative future</h2>
                <p class="text-gray-700 leading-relaxed">Rooted in the rich legacy of Little Muheji School, established in 2006, Thamani School Kakiri continues the mission of providing quality, values-based education. Established to meet the growing need for secondary education within the same Christ-centred environment, we nurture learners academically, spiritually and morally while equipping them with skills and leadership for a transformative future.</p>
            </div>
        </section>

        <section class="bg-white py-14 sm:py-20 border-y border-gray-200">
            <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
                <div class="max-w-3xl mb-10">
                    <span class="text-amber-700 font-bold text-xs uppercase tracking-widest">The Thamani difference</span>
                    <h2 class="text-3xl font-bold text-gray-900 mt-2">Why Join Us</h2>
                    <p class="text-gray-600 mt-3">A supportive school community where every learner can grow, contribute and thrive.</p>
                </div>
                <div class="grid sm:grid-cols-2 lg:grid-cols-3 gap-5">
                    <article class="bg-gray-50 rounded-xl border border-gray-200 border-t-4 border-t-brand-gold p-6">
                        <i data-lucide="book-open-check" class="w-7 h-7 text-amber-700 mb-4"></i>
                        <h3 class="font-bold text-gray-900 text-lg mb-2">Academic Excellence</h3>
                        <p class="text-gray-600 text-sm leading-relaxed">Strong academic foundation with innovative teaching.</p>
                    </article>
                    <article class="bg-gray-50 rounded-xl border border-gray-200 border-t-4 border-t-brand-gold p-6">
                        <i data-lucide="sparkles" class="w-7 h-7 text-amber-700 mb-4"></i>
                        <h3 class="font-bold text-gray-900 text-lg mb-2">Holistic Development</h3>
                        <p class="text-gray-600 text-sm leading-relaxed">We nurture talent, leadership, creativity and character.</p>
                    </article>
                    <article class="bg-gray-50 rounded-xl border border-gray-200 border-t-4 border-t-brand-gold p-6">
                        <i data-lucide="shield-check" class="w-7 h-7 text-amber-700 mb-4"></i>
                        <h3 class="font-bold text-gray-900 text-lg mb-2">Safe &amp; Nurturing Environment</h3>
                        <p class="text-gray-600 text-sm leading-relaxed">A secure, inclusive and supportive learning community.</p>
                    </article>
                    <article class="bg-gray-50 rounded-xl border border-gray-200 border-t-4 border-t-brand-gold p-6">
                        <i data-lucide="flask-conical" class="w-7 h-7 text-amber-700 mb-4"></i>
                        <h3 class="font-bold text-gray-900 text-lg mb-2">Modern Facilities</h3>
                        <p class="text-gray-600 text-sm leading-relaxed">Smart classrooms, library, laboratories, sports and technology.</p>
                    </article>
                    <article class="bg-gray-50 rounded-xl border border-gray-200 border-t-4 border-t-brand-gold p-6">
                        <i data-lucide="handshake" class="w-7 h-7 text-amber-700 mb-4"></i>
                        <h3 class="font-bold text-gray-900 text-lg mb-2">Parent Partnership</h3>
                        <p class="text-gray-600 text-sm leading-relaxed">We work closely with parents to inspire every child to succeed.</p>
                    </article>
                </div>
            </div>
        </section>
    </main>

    <footer class="bg-brand-green text-white pt-12 pb-8 mt-auto border-t-4 border-brand-gold">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <div class="grid md:grid-cols-3 gap-8 pb-8">
                <div>
                    <h2 class="text-xl font-bold mb-3">Thamani School Kakiri</h2>
                    <p class="text-gray-200 text-sm leading-relaxed">Nurturing confident, curious and compassionate learners who excel academically and make a positive impact in their world.</p>
                </div>
                <div>
                    <h2 class="text-xl font-bold mb-3">Quick Links</h2>
                    <ul class="space-y-2 text-sm text-gray-200">
                        <li><a href="home.php" class="hover:text-brand-gold">Home</a></li>
                        <li><a href="calendar.php" class="hover:text-brand-gold">Calendar &amp; Fees</a></li>
                        <li><a href="enrollment.php" class="hover:text-brand-gold">Enrollment</a></li>
                        <li><a href="map.php" class="hover:text-brand-gold">Campus Map</a></li>
                        <li><a href="login.php" class="hover:text-brand-gold">Portal Login</a></li>
                    </ul>
                </div>
                <div>
                    <h2 class="text-xl font-bold mb-3">Contact Us</h2>
                    <ul class="space-y-3 text-sm text-gray-200">
                        <li class="flex gap-2"><i data-lucide="map-pin" class="w-5 h-5 text-brand-gold shrink-0"></i><span>P.O. Box 212718, GPO Kampala, Uganda<br>Block 191, Plot 19/1083 Kiterede, Kakiri Town Council, Busiro North, Wakiso District, Uganda</span></li>
                        <li class="flex gap-2"><i data-lucide="phone" class="w-5 h-5 text-brand-gold shrink-0"></i><a href="tel:+256782690261" class="hover:text-brand-gold">0782 690 261</a></li>
                        <li class="flex gap-2"><i data-lucide="mail" class="w-5 h-5 text-brand-gold shrink-0"></i><a href="mailto:support@thamanihighschool.org" class="hover:text-brand-gold">support@thamanihighschool.org</a></li>
                    </ul>
                </div>
            </div>
            <div class="border-t border-brand-darkGreen pt-5 text-center text-sm text-gray-300">
                © <?= date('Y') ?> Thamani School Kakiri. All rights reserved.
            </div>
        </div>
    </footer>
    <script>if (window.lucide) lucide.createIcons();</script>
</body>
</html>