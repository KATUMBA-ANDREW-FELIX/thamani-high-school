<?php
require_once __DIR__ . '/conn.php';

$siteAnnouncement = thamani_get_setting(
    $conn,
    'site_announcement_bar',
    '📍 Thamani High School, Kakiri | 📞 Enquiries: 0782 690 261 | ✉️ support@thamanihighschool.org | Term III Active'
);
if (trim($siteAnnouncement) !== ''):
?>
<div class="bg-brand-maroon text-white text-xs py-2 px-3 sm:px-4 text-center font-medium">
    <div class="max-w-7xl mx-auto w-full">
        <p class="break-words"><?= htmlspecialchars($siteAnnouncement, ENT_QUOTES, 'UTF-8') ?></p>
    </div>
</div>
<?php endif; ?>
