<?php
/**
 * Cleared / Not Cleared Student List (Admin & Bursar only).
 * Supports filtering by class and term, plus CSV export.
 */

require_once __DIR__ . '/auth_admin.php';
require_once __DIR__ . '/fees_lib.php';
require_once __DIR__ . '/fees_nav.php';

require_fees_access();
fees_ensure_schema($GLOBALS['conn']);

$pdo = fees_pdo($GLOBALS['conn']);
$classFilter = trim((string)($_GET['class_level'] ?? ''));
$termFilter = trim((string)($_GET['term'] ?? ''));
$statusFilter = trim((string)($_GET['status'] ?? ''));

$classes = $pdo->query("SELECT DISTINCT class_level FROM students WHERE COALESCE(class_level, '') <> '' ORDER BY class_level")->fetchAll(PDO::FETCH_COLUMN);
$terms = $pdo->query("SELECT DISTINCT term FROM class_term_fees ORDER BY term DESC")->fetchAll(PDO::FETCH_COLUMN);

$rows = fees_student_balances($GLOBALS['conn'], $classFilter !== '' ? $classFilter : null, $termFilter !== '' ? $termFilter : null);
if ($statusFilter !== '') {
    $rows = array_values(array_filter($rows, fn($r) => $r['status'] === $statusFilter));
}

// CSV Export
if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    $safeCell = static function ($v): string {
        $s = (string)$v;
        if ($s !== '' && in_array($s[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'" . $s;
        }
        return $s;
    };
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="thamani_fees_clearance_' . date('Ymd_His') . '.csv"');
    $out = fopen('php://output', 'wb');
    fputcsv($out, ['Pay Code', 'LIN', 'Student Name', 'Class', 'Stream', 'Term Fee', 'Arrears', 'Discounts/Bursary', 'Net Charged', 'Paid (School Fees)', 'Balance', 'Status']);
    foreach ($rows as $r) {
        fputcsv($out, [
            $safeCell($r['pay_code']),
            $safeCell($r['lin_number']),
            $safeCell($r['full_name']),
            $safeCell($r['class_level']),
            $safeCell($r['stream']),
            $r['term_fee'],
            $r['arrears'],
            $r['discounts'],
            $r['charged'],
            $r['paid'],
            $r['balance'],
            $r['status'],
        ]);
    }
    fclose($out);
    exit;
}

$counts = ['CLEARED' => 0, 'NOT CLEARED' => 0, 'NO FEES SET' => 0];
$totalOutstanding = 0.0;
foreach ($rows as $r) {
    $counts[$r['status']] = ($counts[$r['status']] ?? 0) + 1;
    if ($r['balance'] > 0) {
        $totalOutstanding += $r['balance'];
    }
}

$admin = current_admin();
$reportTitle = ($statusFilter === 'NOT CLEARED') ? 'Fee Defaulters & Balances List' : 'Student Fee Clearance List';

fees_render_header('Student Fee Clearance', 'status');
?>

<div class="print-only">
  <h2 style="margin:0 0 4px;">Thamani High School — <?= fees_e($reportTitle) ?></h2>
  <p style="margin:0;font-size:12px;color:#374151;">
    Class: <strong><?= fees_e($classFilter !== '' ? $classFilter : 'All') ?></strong> |
    Term: <strong><?= fees_e($termFilter !== '' ? $termFilter : 'All') ?></strong> |
    Status: <strong><?= fees_e($statusFilter !== '' ? $statusFilter : 'All') ?></strong> |
    Printed: <?= fees_e(date('Y-m-d H:i')) ?> by <?= fees_e($admin['name']) ?>
  </p>
</div>

<div class="grid">
  <div class="stat"><div class="label">Students Shown</div><div class="val"><?= count($rows) ?></div></div>
  <div class="stat"><div class="label">Cleared</div><div class="val" style="color:#166534;"><?= (int)$counts['CLEARED'] ?></div></div>
  <div class="stat"><div class="label">Not Cleared</div><div class="val" style="color:#991b1b;"><?= (int)$counts['NOT CLEARED'] ?></div></div>
  <div class="stat"><div class="label">Total Outstanding (UGX)</div><div class="val"><?= number_format($totalOutstanding) ?></div></div>
</div>

<div class="card no-print">
  <form method="get" class="row-flex">
    <div>
      <label for="class_level">Class</label><br>
      <select name="class_level" id="class_level">
        <option value="">All Classes</option>
        <?php foreach ($classes as $c): ?>
          <option value="<?= fees_e($c) ?>" <?= $classFilter === $c ? 'selected' : '' ?>><?= fees_e($c) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div>
      <label for="term">Term</label><br>
      <select name="term" id="term">
        <option value="">All Configured Terms</option>
        <?php foreach ($terms as $t): ?>
          <option value="<?= fees_e($t) ?>" <?= $termFilter === $t ? 'selected' : '' ?>><?= fees_e($t) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div>
      <label for="status">Status</label><br>
      <select name="status" id="status">
        <option value="">All Statuses</option>
        <option value="CLEARED" <?= $statusFilter === 'CLEARED' ? 'selected' : '' ?>>CLEARED</option>
        <option value="NOT CLEARED" <?= $statusFilter === 'NOT CLEARED' ? 'selected' : '' ?>>NOT CLEARED (Defaulters)</option>
        <option value="NO FEES SET" <?= $statusFilter === 'NO FEES SET' ? 'selected' : '' ?>>NO FEES SET</option>
      </select>
    </div>
    <button type="submit" class="btn">Filter</button>
    <a class="btn btn-danger" href="?<?= fees_e(http_build_query(['class_level' => $classFilter, 'term' => $termFilter, 'status' => 'NOT CLEARED'])) ?>">Defaulters Only</a>
    <button type="button" class="btn btn-secondary" onclick="window.print()">Print List</button>
    <a class="btn btn-secondary" href="?<?= fees_e(http_build_query(['class_level' => $classFilter, 'term' => $termFilter, 'status' => $statusFilter, 'export' => 'csv'])) ?>">Export CSV</a>
  </form>
</div>

<div class="card" style="overflow-x:auto;">
  <table>
    <thead>
      <tr>
        <th>Pay Code</th>
        <th>Student</th>
        <th>Class</th>
        <th>Term Fee</th>
        <th>Arrears</th>
        <th>Bursary / Discount</th>
        <th>Net Charged</th>
        <th>Paid</th>
        <th>Balance</th>
        <th>Status</th>
        <th class="no-print">History</th>
      </tr>
    </thead>
    <tbody>
      <?php if (empty($rows)): ?>
        <tr><td colspan="11">No students match the selected filters.</td></tr>
      <?php else: ?>
        <?php foreach ($rows as $r):
          $badge = $r['status'] === 'CLEARED' ? 'badge-cleared' : ($r['status'] === 'NOT CLEARED' ? 'badge-not-cleared' : 'badge-muted');
        ?>
        <tr>
          <td><?= fees_e($r['pay_code'] ?: $r['lin_number']) ?></td>
          <td><?= fees_e($r['full_name']) ?></td>
          <td><?= fees_e($r['class_level']) ?> <?= fees_e($r['stream']) ?></td>
          <td><?= number_format($r['term_fee']) ?></td>
          <td><?= number_format($r['arrears']) ?></td>
          <td><?= number_format($r['discounts']) ?></td>
          <td><strong><?= number_format($r['charged']) ?></strong></td>
          <td><?= number_format($r['paid']) ?></td>
          <td><strong><?= number_format($r['balance']) ?></strong></td>
          <td><span class="badge <?= $badge ?>"><?= fees_e($r['status']) ?></span></td>
          <td class="no-print"><a href="fees_student.php?student_id=<?= (int)$r['student_id'] ?>">View</a></td>
        </tr>
        <?php endforeach; ?>
      <?php endif; ?>
    </tbody>
  </table>
</div>

<?php fees_render_footer(); ?>
