<?php
/**
 * Thamani High School - Campus Map & Directions Page
 */
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$isStudent = !empty($_SESSION['student_id']);
$isTeacher = !empty($_SESSION['teacher_id']);
$isAdmin = !empty($_SESSION['admin_id']);
$isLoggedIn = $isStudent || $isTeacher || $isAdmin;
$dashboardLink = $isStudent ? 'student-dashboard.php' : ($isTeacher ? 'teacher_dashboard.php' : 'admin_dashboard.php');
$logoutLink = $isStudent ? 'student_logout.php' : ($isTeacher ? 'teacher_logout.php' : 'admin_logout.php');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Campus Map & Directions - THAMANI HIGH SCHOOL - Kakiri</title>
    <link rel="icon" type="image/ico" href="favicon.ico" />
    <link rel="stylesheet" href="css/tailwind.min.css">
    <link rel="stylesheet" href="css/public-nav.css">
    <script defer src="js/public-nav.js"></script>
    <script src="https://unpkg.com/lucide@latest"></script>
</head>
<body class="bg-gray-50 text-gray-900 font-sans flex flex-col min-h-screen">

    <!-- Top Announcement Bar -->
    <div class="bg-brand-green text-white text-xs py-2.5 px-6 border-b border-brand-gold/30">
        <div class="max-w-7xl mx-auto w-full flex justify-between items-center">
            <span class="flex items-center gap-2">📍 THAMANI HIGH SCHOOL - Kakiri Main Campus, Wakiso District, Uganda</span>
            <span class="hidden sm:inline text-gray-300">📞 Enquiries: 0782 690 261 | ✉️ support@thamanihighschool.org</span>
            <span class="bg-brand-gold text-gray-950 px-3 py-0.5 rounded-full font-extrabold uppercase tracking-wider text-[10px] shadow-sm">Visitor Guide</span>
        </div>
    </div>

    <!-- Main Navigation Bar -->
    <nav class="sticky top-0 z-50 bg-white/95 backdrop-blur-md border-b border-gray-200/80 shadow-sm">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <div class="flex justify-between h-20 items-center">
                <div class="flex items-center min-w-0 flex-1 mr-2">
                    <a href="home.php" class="-ml-3 flex-shrink-0 flex items-center gap-2 sm:gap-3 min-w-0 group">
                        <img class="h-9 sm:h-12 w-auto shrink-0 transition-transform group-hover:scale-105" src="thamani-logo.png" alt="Thamani High School Logo" onerror="this.src='favicon.svg'">
                        <div class="flex flex-col min-w-0">
                            <span class="text-base sm:text-xl lg:text-2xl font-black tracking-tight text-gray-900 truncate leading-tight">Thamani High School</span>
                            <span class="text-[9px] sm:text-[11px] font-bold text-brand-gold tracking-widest uppercase flex items-center gap-1 truncate">
                                Kakiri Main Campus
                            </span>
                        </div>
                    </a>
                </div>
                <div class="hidden lg:flex items-center gap-3 ml-auto">
                    <a href="home.php" class="nav-link whitespace-nowrap px-3.5 py-2.5 rounded-xl text-xs font-bold transition-all text-gray-700 hover:bg-gray-100 hover:text-brand-green">Home</a>
                    <a href="enrollment.php" class="nav-link whitespace-nowrap px-3.5 py-2.5 rounded-xl text-xs font-bold transition-all text-gray-700 hover:bg-gray-100 hover:text-brand-green">Enrollment</a>
                    <a href="library.php" class="nav-link whitespace-nowrap px-3.5 py-2.5 rounded-xl text-xs font-bold transition-all text-gray-700 hover:bg-gray-100 hover:text-brand-green">Library</a>
                    <a href="gallery.php" class="nav-link whitespace-nowrap px-3.5 py-2.5 rounded-xl text-xs font-bold transition-all text-gray-700 hover:bg-gray-100 hover:text-brand-green">Gallery</a>
                    <a href="calendar.php" class="nav-link whitespace-nowrap px-3.5 py-2.5 rounded-xl text-xs font-bold transition-all text-gray-700 hover:bg-gray-100 hover:text-brand-green">Calendar & Fees</a>
                    <a href="alumni.php" class="nav-link whitespace-nowrap px-3.5 py-2.5 rounded-xl text-xs font-bold transition-all text-gray-700 hover:bg-gray-100 hover:text-brand-green">Achievements &amp; Alumni</a>
                    <a href="map.php" class="nav-link whitespace-nowrap px-3.5 py-2.5 rounded-xl text-xs font-extrabold transition-all text-gray-900 bg-white border border-gray-300 shadow-sm hover:bg-brand-green hover:text-white hover:border-brand-green">Campus Map</a>
                    <a href="about.php" class="nav-link whitespace-nowrap px-3.5 py-2.5 rounded-xl text-xs font-bold transition-all text-gray-700 hover:bg-gray-100 hover:text-brand-green">About Us</a>
                    <?php if ($isLoggedIn): ?>
                        <a href="<?= htmlspecialchars($dashboardLink, ENT_QUOTES, 'UTF-8') ?>" class="inline-flex items-center gap-1.5 whitespace-nowrap px-3.5 py-2.5 rounded-xl text-xs font-bold text-white bg-brand-green hover:bg-brand-darkGreen transition-colors shadow">
                            <i data-lucide="layout-dashboard" class="w-4 h-4 text-brand-gold"></i> Back to Dashboard
                        </a>
                        <a href="<?= htmlspecialchars($logoutLink, ENT_QUOTES, 'UTF-8') ?>" class="inline-flex items-center gap-1.5 whitespace-nowrap px-3.5 py-2.5 rounded-xl text-xs font-bold text-white bg-brand-green hover:bg-brand-darkGreen transition-colors shadow">
                            <i data-lucide="log-out" class="w-4 h-4"></i> Logout
                        </a>
                    <?php else: ?>
                        <a href="login.php" class="inline-flex items-center gap-1.5 whitespace-nowrap px-3.5 py-2.5 rounded-xl text-xs font-bold text-white bg-brand-green hover:bg-brand-darkGreen transition-colors shadow">
                            <i data-lucide="log-in" class="w-4 h-4 text-brand-gold"></i> Portal Login
                        </a>
                    <?php endif; ?>
                </div>
                <?php if ($isLoggedIn): ?>
                    <a href="<?= htmlspecialchars($dashboardLink, ENT_QUOTES, 'UTF-8') ?>" class="inline-flex lg:hidden items-center gap-1.5 px-3 py-2 rounded-lg text-xs font-bold text-white bg-brand-green hover:bg-brand-darkGreen transition-colors shadow shrink-0">
                        <i data-lucide="layout-dashboard" class="w-4 h-4 text-brand-gold"></i><span>Dashboard</span>
                    </a>
                <?php else: ?>
                    <a href="login.php" class="inline-flex lg:hidden items-center gap-1.5 px-3 py-2 rounded-lg text-xs font-bold text-white bg-brand-green hover:bg-brand-darkGreen transition-colors shadow shrink-0">
                        <i data-lucide="log-in" class="w-4 h-4 text-brand-gold"></i><span>Portal Login</span>
                    </a>
                <?php endif; ?>
                <button type="button" onclick="var menu = document.getElementById('mobile-menu'); menu.classList.toggle('hidden'); this.setAttribute('aria-expanded', String(!menu.classList.contains('hidden')));"
                        aria-label="Toggle navigation menu" aria-controls="mobile-menu" aria-expanded="false"
                        class="inline-flex lg:hidden items-center justify-center p-2 rounded-lg text-gray-700 hover:text-brand-green hover:bg-gray-100 focus:outline-none">
                    <i data-lucide="menu" class="w-6 h-6"></i>
                </button>
            </div>
        </div>
        <div id="mobile-menu" class="hidden lg:hidden bg-white border-t border-gray-200 px-4 pt-2 pb-4 space-y-1">
            <a href="home.php" class="block px-3 py-2 rounded-md text-base font-medium text-gray-800 hover:bg-gray-100">Home</a>
            <a href="enrollment.php" class="block px-3 py-2 rounded-md text-base font-medium text-gray-800 hover:bg-gray-100">Enrollment</a>
            <a href="library.php" class="block px-3 py-2 rounded-md text-base font-medium text-gray-800 hover:bg-gray-100">Library</a>
            <a href="gallery.php" class="block px-3 py-2 rounded-md text-base font-medium text-gray-800 hover:bg-gray-100">Gallery</a>
            <a href="calendar.php" class="block px-3 py-2 rounded-md text-base font-medium text-gray-800 hover:bg-gray-100">Calendar &amp; Fees</a>
            <a href="alumni.php" class="block px-3 py-2 rounded-md text-base font-medium text-gray-800 hover:bg-gray-100">Achievements &amp; Alumni</a>
            <a href="map.php" class="block px-3 py-2 rounded-md text-base font-bold text-brand-green bg-gray-100">Campus Map</a>
            <a href="about.php" class="block px-3 py-2 rounded-md text-base font-medium text-gray-800 hover:bg-gray-100">About Us</a>
            <?php if ($isLoggedIn): ?>
                <a href="<?= htmlspecialchars($dashboardLink, ENT_QUOTES, 'UTF-8') ?>" class="block px-3 py-2 rounded-md text-base font-semibold text-gray-800 hover:bg-gray-100">Back to Dashboard</a>
                <a href="<?= htmlspecialchars($logoutLink, ENT_QUOTES, 'UTF-8') ?>" class="block px-3 py-2 rounded-md text-base font-bold text-brand-green hover:bg-gray-100">Logout</a>
            <?php else: ?>
                <a href="login.php" class="block px-3 py-2 rounded-md text-base font-bold text-white bg-brand-green">Portal Login</a>
            <?php endif; ?>
        </div>
    </nav>

    <main class="flex-grow">
        <!-- Hero Header -->
        <section class="bg-brand-green text-white py-14 border-b-4 border-brand-gold relative overflow-hidden">
            <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 relative z-10">
                <div class="max-w-3xl">
                    <span class="bg-brand-gold text-gray-950 px-3.5 py-1 rounded-full text-xs font-extrabold uppercase tracking-wider inline-block mb-3">Kakiri, Wakiso District</span>
                    <h1 class="text-3xl md:text-5xl font-black text-white tracking-tight">Campus Map & Visitor Guide</h1>
                    <p class="text-base text-gray-300 mt-3 leading-relaxed">Find your way around Thamani High School. Located along Kampala-Hoima Highway in Kakiri, Wakiso District.</p>
                </div>
            </div>
        </section>

        <!-- Map & Directions Section -->
        <section class="py-12 max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <div class="grid grid-cols-1 lg:grid-cols-3 gap-8">
                <!-- Map View Container -->
                <div class="lg:col-span-2 bg-white rounded-3xl p-4 shadow-md border border-gray-200 flex flex-col">
                    <div class="flex justify-between items-center px-4 py-3 border-b border-gray-100 mb-4 flex-wrap gap-2">
                        <div class="flex items-center gap-2">
                            <i data-lucide="map-pin" class="w-5 h-5 text-amber-600"></i>
                            <h2 class="text-lg font-bold text-gray-900">Interactive Location Map</h2>
                        </div>
                        <div class="flex items-center gap-2">
                            <span class="text-xs bg-amber-100 text-amber-900 font-bold px-3 py-1 rounded-full">Thamani High School</span>
                            <span class="text-xs bg-blue-100 text-blue-900 font-bold px-3 py-1 rounded-full inline-flex items-center gap-1">
                                <i data-lucide="satellite" class="w-3 h-3"></i> Satellite View
                            </span>
                        </div>
                    </div>
                    <div class="w-full h-[450px] rounded-2xl overflow-hidden shadow-inner border border-gray-200">
                        <!-- ✅ SATELLITE MAP PINPOINTING THAMANI HIGH SCHOOL -->
                        <iframe
                            title="Thamani High School Location - Satellite View"
                            class="w-full h-full border-0"
                            loading="lazy"
                            allowfullscreen
                            referrerpolicy="no-referrer-when-downgrade"
                            src="https://maps.google.com/maps?q=0.4815,32.3892+(Thamani+High+School)&t=k&z=17&ie=UTF8&iwloc=&output=embed">
                        </iframe>
                    </div>
                    <div class="flex flex-wrap items-center justify-between gap-4 mt-4 px-2 pt-2">
                        <div class="text-xs text-gray-500 font-medium">GPS Coordinates: <strong class="text-gray-800 font-mono">0.4815° N, 32.3892° E</strong></div>
                        <a href="https://maps.google.com/?q=0.4815,32.3892&t=k&z=17" target="_blank" rel="noopener noreferrer" class="px-4 py-2 bg-brand-green text-amber-400 font-bold rounded-xl text-xs flex items-center gap-2 shadow hover:bg-brand-darkGreen transition-all">
                            <i data-lucide="external-link" class="w-3.5 h-3.5"></i> Open in Google Maps (Satellite)
                        </a>
                    </div>
                </div>

                <!-- Getting Here Sidebar -->
                <div class="space-y-6">
                    <div class="bg-white p-6 rounded-3xl shadow-md border border-gray-200 space-y-4">
                        <h3 class="text-lg font-bold text-gray-900 flex items-center gap-2 border-b border-gray-100 pb-3">
                            <i data-lucide="navigation" class="w-5 h-5 text-amber-600"></i> Driving Directions
                        </h3>
                        
                        <div class="space-y-4 text-sm text-gray-600">
                            <div>
                                <strong class="text-gray-900 block text-xs uppercase font-extrabold tracking-wider text-amber-700">From Kampala City Center:</strong>
                                <p class="mt-1">Take the Kampala-Hoima Highway towards Nansana, Wakiso, and Kakiri. The campus main entrance is located 2km after Kakiri Town Council on your left.</p>
                            </div>
                            
                            <hr class="border-gray-100">

                            <div>
                                <strong class="text-gray-900 block text-xs uppercase font-extrabold tracking-wider text-amber-700">Public Transport (Taxi / Matatu):</strong>
                                <p class="mt-1">Board a Hoima/Busunju matatu from the New Taxi Park or Nansana stage. Alight at Thamani High School Junction in Kakiri.</p>
                            </div>
                        </div>
                    </div>

                    <!-- Campus Visitor Hours -->
                    <div class="bg-brand-green text-white p-6 rounded-3xl shadow-md border-t-4 border-brand-gold space-y-3">
                        <h3 class="text-base font-bold text-amber-400 flex items-center gap-2">
                            <i data-lucide="clock" class="w-4 h-4"></i> Visiting & Office Hours
                        </h3>
                        <ul class="text-xs text-gray-300 space-y-2 font-medium">
                            <li class="flex justify-between border-b border-gray-800 pb-1.5"><span>Monday - Friday:</span> <strong class="text-white">8:00 AM - 5:00 PM</strong></li>
                            <li class="flex justify-between border-b border-gray-800 pb-1.5"><span>Saturday:</span> <strong class="text-white">9:00 AM - 1:00 PM</strong></li>
                            <li class="flex justify-between"><span>Sunday / Holidays:</span> <strong class="text-amber-400">Closed for Visitors</strong></li>
                        </ul>
                    </div>
                </div>
            </div>

            <!-- Campus Facilities Grid -->
            <div class="mt-12">
                <h2 class="text-2xl font-black text-gray-900 mb-6 flex items-center gap-2">
                    <i data-lucide="building" class="w-6 h-6 text-amber-600"></i> Key Campus Facilities
                </h2>
                <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-4 gap-6">
                    <div class="bg-white p-5 rounded-2xl shadow-sm border border-gray-200 hover:shadow-md transition-shadow">
                        <div class="w-10 h-10 rounded-xl bg-amber-100 text-amber-800 flex items-center justify-center font-bold mb-3">
                            <i data-lucide="landmark" class="w-5 h-5"></i>
                        </div>
                        <h3 class="font-bold text-gray-900 text-sm">Administrative Block</h3>
                        <p class="text-xs text-gray-500 mt-1">Headteacher's Office, Bursar, Admissions Desk, and Registry.</p>
                    </div>

                    <div class="bg-white p-5 rounded-2xl shadow-sm border border-gray-200 hover:shadow-md transition-shadow">
                        <div class="w-10 h-10 rounded-xl bg-amber-100 text-amber-800 flex items-center justify-center font-bold mb-3">
                            <i data-lucide="flask-conical" class="w-5 h-5"></i>
                        </div>
                        <h3 class="font-bold text-gray-900 text-sm">Science & Tech Labs</h3>
                        <p class="text-xs text-gray-500 mt-1">Modern Physics, Chemistry, Biology, and ICT Computer Laboratories.</p>
                    </div>

                    <div class="bg-white p-5 rounded-2xl shadow-sm border border-gray-200 hover:shadow-md transition-shadow">
                        <div class="w-10 h-10 rounded-xl bg-amber-100 text-amber-800 flex items-center justify-center font-bold mb-3">
                            <i data-lucide="trophy" class="w-5 h-5"></i>
                        </div>
                        <h3 class="font-bold text-gray-900 text-sm">Sports Complex</h3>
                        <p class="text-xs text-gray-500 mt-1">Standard football pitch, netball courts, lawn tennis court, and track.</p>
                    </div>

                    <div class="bg-white p-5 rounded-2xl shadow-sm border border-gray-200 hover:shadow-md transition-shadow">
                        <div class="w-10 h-10 rounded-xl bg-amber-100 text-amber-800 flex items-center justify-center font-bold mb-3">
                            <i data-lucide="home" class="w-5 h-5"></i>
                        </div>
                        <h3 class="font-bold text-gray-900 text-sm">Boarding Hostels</h3>
                        <p class="text-xs text-gray-500 mt-1">Secure, self-contained residential dormitories for O-Level & A-Level students.</p>
                    </div>
                </div>
            </div>
        </section>
    </main>

    <!-- FOOTER -->
    <footer class="bg-brand-green text-white pt-12 pb-8 border-t-4 border-brand-gold mt-auto">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <div class="grid grid-cols-1 md:grid-cols-3 gap-8 mb-8">
                <div>
                    <h3 class="text-xl font-bold mb-3 flex items-center gap-2">
                        <img src="thamani-logo.png" class="h-8 w-auto" alt="Logo" onerror="this.src='favicon.svg'">
                        <span>Thamani High School</span>
                    </h3>
                    <p class="text-gray-300 text-xs leading-relaxed">Empowering the next generation of Ugandan leaders through excellence in education, culture, and character building.</p>
                </div>
                <div>
                    <h3 class="text-base font-bold mb-3 text-amber-400">Quick Links</h3>
                    <ul class="space-y-2 text-gray-300 text-xs font-medium">
                        <li><a href="home.php" class="hover:text-amber-400 transition-colors">Home</a></li>
                        <li><a href="enrollment.php" class="hover:text-amber-400 transition-colors">Enrollment Portal</a></li>
                        <li><a href="library.php" class="hover:text-amber-400 transition-colors">Digital Library</a></li>
                        <li><a href="calendar.php" class="hover:text-amber-400 transition-colors">Academic Calendar</a></li>
                        <li><a href="alumni.php" class="hover:text-amber-400 transition-colors">Alumni Directory</a></li>
                        <li><a href="about.php" class="hover:text-amber-400 transition-colors">About Us</a></li>
                    </ul>
                </div>
                <div>
                    <h3 class="text-base font-bold mb-3 text-amber-400">Contact Us</h3>
                    <ul class="space-y-2 text-gray-300 text-xs">
                        <li class="flex items-start gap-2"><i data-lucide="map-pin" class="w-4 h-4 text-amber-400 shrink-0"></i><span>P.O. Box 212718, GPO Kampala, Uganda. Block 191, Plot 19/1083 Kiterede, Kakiri Town Council, Busiro North, Wakiso District, Uganda.</span></li>
                        <li class="flex items-center gap-2"><i data-lucide="phone" class="w-4 h-4 text-amber-400"></i><a href="tel:+256782690261">0782 690 261</a></li>
                        <li class="flex items-center gap-2"><i data-lucide="mail" class="w-4 h-4 text-amber-400"></i><a href="mailto:support@thamanihighschool.org">support@thamanihighschool.org</a></li>
                    </ul>
                </div>
            </div>
            <div class="pt-6 border-t border-gray-800 text-center text-gray-400 text-xs flex justify-between items-center">
                <span>© 2026 Thamani High School. All rights reserved.</span>
                <span>Kakiri, Wakiso District</span>
            </div>
        </div>
    </footer>

    <script>
        lucide.createIcons();
    </script>
</body>
</html>