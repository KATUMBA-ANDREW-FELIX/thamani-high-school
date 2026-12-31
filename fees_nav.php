<?php
/**
 * Shared Navigation & Layout Header for Thamani Fees Module (Admin & Bursar).
 */
function fees_render_header(string $title, string $activePage): void
{
    $admin = current_admin();
    $unmatchedCount = 0;
    try {
        $unmatchedCount = (int)fees_pdo($GLOBALS['conn'])->query("SELECT COUNT(*) FROM fee_payments WHERE resolution_status = 'UNMATCHED'")->fetchColumn();
    } catch (Throwable $e) {
        $unmatchedCount = 0;
    }
    $nav = [
        'status' => ['href' => 'fees_status.php', 'label' => 'Clearance List'],
        'settings' => ['href' => 'fees_settings.php', 'label' => 'Term Fees & Bursaries'],
        'import' => ['href' => 'fees_import.php', 'label' => 'CSV Import'],
        'unmatched' => ['href' => 'fees_unmatched.php', 'label' => 'Unmatched & Sync' . ($unmatchedCount > 0 ? " ({$unmatchedCount})" : '')],
    ];
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title><?= fees_e($title) ?> — Thamani Fees</title>
  <style>
    body { font-family: system-ui, -apple-system, sans-serif; background: #f5f7fa; color: #1f2937; margin: 0; }
    header { background: #143627; color: #fff; padding: 14px 24px; display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 12px; }
    header h1 { margin: 0; font-size: 18px; }
    nav a { color: #d1fae5; text-decoration: none; margin-right: 14px; font-size: 14px; padding: 6px 10px; border-radius: 6px; }
    nav a.active, nav a:hover { background: rgba(255,255,255,0.16); color: #fff; }
    .user-meta { font-size: 13px; color: #d1fae5; }
    .user-meta a { color: #fde68a; margin-left: 10px; text-decoration: none; }
    main { max-width: 1200px; margin: 22px auto; padding: 0 18px 40px; }
    .card { background: #fff; border: 1px solid #e5e7eb; border-radius: 8px; padding: 18px; margin-bottom: 18px; }
    .grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: 12px; margin-bottom: 18px; }
    .stat { background: #fff; border: 1px solid #e5e7eb; border-radius: 8px; padding: 14px; }
    .stat .label { font-size: 12px; color: #6b7280; text-transform: uppercase; }
    .stat .val { font-size: 22px; font-weight: 700; margin-top: 4px; }
    table { width: 100%; border-collapse: collapse; font-size: 14px; }
    th, td { text-align: left; padding: 9px 10px; border-bottom: 1px solid #e5e7eb; vertical-align: top; }
    th { background: #f9fafb; font-weight: 600; color: #374151; }
    .badge { display: inline-block; padding: 2px 8px; border-radius: 999px; font-size: 12px; font-weight: 600; }
    .badge-cleared { background: #dcfce7; color: #166534; }
    .badge-not-cleared { background: #fee2e2; color: #991b1b; }
    .badge-muted { background: #e5e7eb; color: #374151; }
    .badge-warn { background: #fef3c7; color: #92400e; }
    .btn { display: inline-block; background: #143627; color: #fff; border: none; padding: 8px 14px; border-radius: 6px; cursor: pointer; text-decoration: none; font-size: 14px; }
    .btn-secondary { background: #4b5563; }
    .btn-danger { background: #991b1b; }
    input, select, textarea { padding: 7px 10px; border: 1px solid #d1d5db; border-radius: 6px; font-size: 14px; }
    .alert { padding: 10px 14px; border-radius: 6px; margin-bottom: 14px; font-size: 14px; }
    .alert-ok { background: #dcfce7; color: #166534; border: 1px solid #bbf7d0; }
    .alert-err { background: #fee2e2; color: #991b1b; border: 1px solid #fecaca; }
    .row-flex { display: flex; flex-wrap: wrap; gap: 10px; align-items: flex-end; }
    .print-only { display: none; }
    @media print {
      body { background: #fff; color: #000; }
      header, .no-print { display: none !important; }
      .print-only { display: block; margin-bottom: 14px; }
      main { max-width: 100%; margin: 0; padding: 0; }
      .card, .stat { border: none; padding: 0; margin-bottom: 12px; }
      .grid { grid-template-columns: repeat(4, 1fr); gap: 8px; margin-bottom: 12px; }
      .stat { border: 1px solid #ccc; padding: 8px; }
      table { font-size: 12px; }
      th, td { padding: 6px 8px; border: 1px solid #d1d5db; }
      .badge { border: 1px solid #999; background: transparent !important; color: #000 !important; }
    }
  </style>
</head>
<body>
<header>
  <div>
    <h1>Thamani Fees Module</h1>
  </div>
  <nav>
    <?php foreach ($nav as $key => $item): ?>
      <a href="<?= fees_e($item['href']) ?>" class="<?= $activePage === $key ? 'active' : '' ?>"><?= fees_e($item['label']) ?></a>
    <?php endforeach; ?>
  </nav>
  <div class="user-meta">
    <?= fees_e($admin['name']) ?> (<?= fees_e(strtoupper($admin['role'])) ?>)
    <?php if ($admin['role'] !== 'bursar'): ?>
      <a href="admin_dashboard.php">Dashboard</a>
    <?php endif; ?>
    <a href="admin_logout.php">Logout</a>
  </div>
</header>
<main>
<?php
}

function fees_render_footer(): void
{
    echo "</main></body></html>";
}
