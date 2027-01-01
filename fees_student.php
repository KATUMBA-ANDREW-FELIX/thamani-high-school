<?php
/**
 * Student Payment History & Adjustments (Admin & Bursar only).
 */

require_once __DIR__ . '/auth_admin.php';
require_once __DIR__ . '/fees_lib.php';
require_once __DIR__ . '/fees_nav.php';

require_fees_access();
fees_ensure_schema($GLOBALS['conn']);

$pdo = fees_pdo($GLOBALS['conn']);
$studentId = (int)($_GET['student_id'] ?? 0);

$stStmt = $pdo->prepare("SELECT id, full_name, lin_number, class_level, stream, pay_code FROM students WHERE id = ? LIMIT 1");
$stStmt->execute([$studentId]);
$student = $stStmt->fetch(PDO::FETCH_ASSOC);

if (!$student) {
    fees_render_header('Student Not Found', 'status');
    echo '<div class="alert alert-err">Student not found. <a href="fees_status.php">Return to Clearance List</a></div>';
    fees_render_footer();
    exit;
}

$payStmt = $pdo->prepare("SELECT * FROM fee_payments WHERE student_id = ? ORDER BY paid_at DESC, id DESC");
$payStmt->execute([$studentId]);
$payments = $payStmt->fetchAll(PDO::FETCH_ASSOC);

$adjStmt = $pdo->prepare("SELECT * FROM student_fee_adjustments WHERE student_id = ? ORDER BY created_at DESC, id DESC");
$adjStmt->execute([$studentId]);
$adjustments = $adjStmt->fetchAll(PDO::FETCH_ASSOC);

$allBalances = fees_student_balances($GLOBALS['conn'], $student['class_level']);
$summary = null;
foreach ($allBalances as $b) {
    if ((int)$b['student_id'] === $studentId) {
        $summary = $b;
        break;
    }
}

fees_render_header('Payment History: ' . $student['full_name'], 'status');
?>

<div class="card">
  <h2 style="margin-top:0;"><?= fees_e($student['full_name']) ?></h2>
  <p>
    <strong>Class:</strong> <?= fees_e($student['class_level']) ?> <?= fees_e($student['stream']) ?> |
    <strong>Pay Code:</strong> <?= fees_e($student['pay_code']) ?> |
    <strong>LIN:</strong> <?= fees_e($student['lin_number']) ?>
  </p>
  <?php if ($summary): ?>
    <p>
      <strong>Term Fee:</strong> UGX <?= number_format($summary['term_fee']) ?> |
      <strong>Arrears:</strong> UGX <?= number_format($summary['arrears']) ?> |
      <strong>Bursary/Discount:</strong> UGX <?= number_format($summary['discounts']) ?> |
      <strong>Paid (School Fees):</strong> UGX <?= number_format($summary['paid']) ?> |
      <strong>Balance:</strong> UGX <?= number_format($summary['balance']) ?>
      <span class="badge <?= $summary['status'] === 'CLEARED' ? 'badge-cleared' : ($summary['status'] === 'NOT CLEARED' ? 'badge-not-cleared' : 'badge-muted') ?>">
        <?= fees_e($summary['status']) ?>
      </span>
    </p>
  <?php endif; ?>
  <a href="fees_status.php" class="btn btn-secondary">Back to Clearance List</a>
</div>

<div class="card" style="overflow-x:auto;">
  <h3 style="margin-top:0;">Payments</h3>
  <table>
    <thead>
      <tr>
        <th>Date</th>
        <th>Provider</th>
        <th>Receipt / Txn ID</th>
        <th>Fee Type</th>
        <th>Bank / Channel</th>
        <th>Amount (UGX)</th>
        <th>Status</th>
      </tr>
    </thead>
    <tbody>
      <?php if (empty($payments)): ?>
        <tr><td colspan="7">No payments recorded for this student.</td></tr>
      <?php else: ?>
        <?php foreach ($payments as $p): ?>
        <tr>
          <td><?= fees_e($p['paid_at']) ?></td>
          <td><?= fees_e(strtoupper($p['provider'])) ?></td>
          <td><?= fees_e($p['receipt_no']) ?></td>
          <td><span class="badge <?= $p['fee_type'] === 'SCHOOL_FEES' ? 'badge-cleared' : 'badge-muted' ?>"><?= fees_e($p['fee_type']) ?></span></td>
          <td><?= fees_e(trim(($p['bank'] ?? '') . ' ' . ($p['channel'] ?? ''))) ?></td>
          <td><?= number_format((float)$p['amount']) ?></td>
          <td><?= fees_e($p['status']) ?></td>
        </tr>
        <?php endforeach; ?>
      <?php endif; ?>
    </tbody>
  </table>
</div>

<div class="card" style="overflow-x:auto;">
  <h3 style="margin-top:0;">Arrears, Discounts & Bursaries</h3>
  <table>
    <thead>
      <tr><th>Date</th><th>Term</th><th>Type</th><th>Amount (UGX)</th><th>Note</th><th>Added By</th></tr>
    </thead>
    <tbody>
      <?php if (empty($adjustments)): ?>
        <tr><td colspan="6">No adjustments recorded.</td></tr>
      <?php else: ?>
        <?php foreach ($adjustments as $a): ?>
        <tr>
          <td><?= fees_e($a['created_at']) ?></td>
          <td><?= fees_e($a['term']) ?></td>
          <td><?= fees_e($a['adjustment_type']) ?></td>
          <td><?= number_format((float)$a['amount']) ?></td>
          <td><?= fees_e($a['note']) ?></td>
          <td><?= fees_e($a['created_by_name']) ?></td>
        </tr>
        <?php endforeach; ?>
      <?php endif; ?>
    </tbody>
  </table>
</div>

<?php fees_render_footer(); ?>
