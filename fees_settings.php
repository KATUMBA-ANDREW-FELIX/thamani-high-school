<?php
/**
 * Term Fees per Class & Per-Student Discounts / Bursaries / Arrears (Admin & Bursar only).
 */

require_once __DIR__ . '/auth_admin.php';
require_once __DIR__ . '/fees_lib.php';
require_once __DIR__ . '/fees_nav.php';

require_fees_access();
fees_ensure_schema($GLOBALS['conn']);

$pdo = fees_pdo($GLOBALS['conn']);
$admin = current_admin();
$flashOk = '';
$flashErr = '';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (!fees_verify_csrf($_POST['csrf_token'] ?? '')) {
        $flashErr = 'Invalid or expired security token. Please reload and try again.';
    } else {
        $action = trim((string)($_POST['action'] ?? ''));
        try {
            if ($action === 'set_class_fee') {
                $classLevel = trim((string)($_POST['class_level'] ?? ''));
                $term = trim((string)($_POST['term'] ?? ''));
                $amount = (float)($_POST['amount'] ?? -1);
                if ($classLevel === '' || $term === '' || $amount < 0) {
                    throw new InvalidArgumentException('Please provide a valid class, term, and non-negative amount.');
                }
                fees_set_class_term_fee($GLOBALS['conn'], $classLevel, $term, $amount, $admin['name']);
                thamani_audit_admin_action($GLOBALS['conn'], "Set term fee for {$classLevel} ({$term}) to UGX " . number_format($amount));
                $flashOk = "Saved term fee for {$classLevel} ({$term}).";
            } elseif ($action === 'add_adjustment') {
                $studentId = (int)($_POST['student_id'] ?? 0);
                $term = trim((string)($_POST['term'] ?? ''));
                $adjType = trim((string)($_POST['adjustment_type'] ?? ''));
                $amount = (float)($_POST['amount'] ?? -1);
                $note = trim((string)($_POST['note'] ?? ''));
                if ($studentId <= 0 || $term === '' || $amount <= 0) {
                    throw new InvalidArgumentException('Please select a student, term, and positive amount.');
                }
                fees_add_student_adjustment($GLOBALS['conn'], $studentId, $term, $adjType, $amount, $note, (int)$admin['id'], $admin['name']);
                thamani_audit_admin_action($GLOBALS['conn'], "Added {$adjType} of UGX " . number_format($amount) . " for student #{$studentId} ({$term})");
                $flashOk = "Recorded {$adjType} for student #{$studentId}.";
            }
        } catch (Throwable $e) {
            $flashErr = $e->getMessage();
        }
    }
}

$classes = ['Senior 1', 'Senior 2', 'Senior 3', 'Senior 4', 'Senior 5', 'Senior 6'];
$students = $pdo->query("SELECT id, full_name, class_level, pay_code FROM students ORDER BY class_level, full_name")->fetchAll(PDO::FETCH_ASSOC);
$termFees = $pdo->query("SELECT * FROM class_term_fees ORDER BY term DESC, class_level ASC")->fetchAll(PDO::FETCH_ASSOC);
$recentAdjs = $pdo->query(
    "SELECT a.*, s.full_name, s.class_level
     FROM student_fee_adjustments a
     LEFT JOIN students s ON s.id = a.student_id
     ORDER BY a.created_at DESC, a.id DESC LIMIT 50"
)->fetchAll(PDO::FETCH_ASSOC);

$csrf = fees_csrf_token();
fees_render_header('Term Fees & Bursaries', 'settings');
?>

<?php if ($flashOk !== ''): ?><div class="alert alert-ok"><?= fees_e($flashOk) ?></div><?php endif; ?>
<?php if ($flashErr !== ''): ?><div class="alert alert-err"><?= fees_e($flashErr) ?></div><?php endif; ?>

<div class="card">
  <h2 style="margin-top:0;">Set Term Fee per Class</h2>
  <form method="post" class="row-flex">
    <input type="hidden" name="csrf_token" value="<?= fees_e($csrf) ?>">
    <input type="hidden" name="action" value="set_class_fee">
    <div>
      <label>Class</label><br>
      <select name="class_level" required>
        <?php foreach ($classes as $c): ?>
          <option value="<?= fees_e($c) ?>"><?= fees_e($c) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div>
      <label>Term (e.g. 2027-T1)</label><br>
      <input type="text" name="term" placeholder="2027-T1" required>
    </div>
    <div>
      <label>Amount (UGX)</label><br>
      <input type="number" name="amount" min="0" step="100" required>
    </div>
    <button type="submit" class="btn">Save Class Term Fee</button>
  </form>
</div>

<div class="card">
  <h2 style="margin-top:0;">Add Per-Student Discount, Bursary, or Arrears</h2>
  <form method="post" class="row-flex">
    <input type="hidden" name="csrf_token" value="<?= fees_e($csrf) ?>">
    <input type="hidden" name="action" value="add_adjustment">
    <div>
      <label>Student</label><br>
      <select name="student_id" required>
        <option value="">-- Select Student --</option>
        <?php foreach ($students as $st): ?>
          <option value="<?= (int)$st['id'] ?>">
            <?= fees_e($st['full_name']) ?> (<?= fees_e($st['class_level']) ?> | <?= fees_e($st['pay_code']) ?>)
          </option>
        <?php endforeach; ?>
      </select>
    </div>
    <div>
      <label>Term</label><br>
      <input type="text" name="term" placeholder="2027-T1" required>
    </div>
    <div>
      <label>Type</label><br>
      <select name="adjustment_type" required>
        <option value="BURSARY">BURSARY (reduces fee)</option>
        <option value="DISCOUNT">DISCOUNT (reduces fee)</option>
        <option value="ARREARS">ARREARS (increases fee)</option>
        <option value="EXTRA_CHARGE">EXTRA_CHARGE (increases fee)</option>
      </select>
    </div>
    <div>
      <label>Amount (UGX)</label><br>
      <input type="number" name="amount" min="1" step="100" required>
    </div>
    <div>
      <label>Note / Reason</label><br>
      <input type="text" name="note" placeholder="e.g. Merit bursary 50%">
    </div>
    <button type="submit" class="btn">Save Adjustment</button>
  </form>
</div>

<div class="card" style="overflow-x:auto;">
  <h3 style="margin-top:0;">Configured Class Term Fees</h3>
  <table>
    <thead><tr><th>Term</th><th>Class</th><th>Amount (UGX)</th><th>Updated By</th><th>Updated At</th></tr></thead>
    <tbody>
      <?php if (empty($termFees)): ?>
        <tr><td colspan="5">No term fees configured yet.</td></tr>
      <?php else: ?>
        <?php foreach ($termFees as $tf): ?>
        <tr>
          <td><?= fees_e($tf['term']) ?></td>
          <td><?= fees_e($tf['class_level']) ?></td>
          <td><?= number_format((float)$tf['amount']) ?></td>
          <td><?= fees_e($tf['updated_by']) ?></td>
          <td><?= fees_e($tf['updated_at']) ?></td>
        </tr>
        <?php endforeach; ?>
      <?php endif; ?>
    </tbody>
  </table>
</div>

<div class="card" style="overflow-x:auto;">
  <h3 style="margin-top:0;">Recent Student Adjustments</h3>
  <table>
    <thead><tr><th>Student</th><th>Class</th><th>Term</th><th>Type</th><th>Amount (UGX)</th><th>Note</th><th>By</th></tr></thead>
    <tbody>
      <?php if (empty($recentAdjs)): ?>
        <tr><td colspan="7">No adjustments yet.</td></tr>
      <?php else: ?>
        <?php foreach ($recentAdjs as $a): ?>
        <tr>
          <td><?= fees_e($a['full_name'] ?: ('Student #' . $a['student_id'])) ?></td>
          <td><?= fees_e($a['class_level']) ?></td>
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
