<?php
/**
 * Unmatched Payments Resolution, Audit Log & Sync Status (Admin & Bursar only).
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
        $paymentId = (int)($_POST['payment_id'] ?? 0);
        $action = trim((string)($_POST['action'] ?? 'ASSIGNED_STUDENT'));
        $studentId = isset($_POST['student_id']) && $_POST['student_id'] !== '' ? (int)$_POST['student_id'] : null;
        $note = trim((string)($_POST['note'] ?? ''));

        $res = fees_resolve_unmatched_payment($GLOBALS['conn'], $paymentId, $studentId, $action, $note, (int)$admin['id'], $admin['name']);
        if (!empty($res['ok'])) {
            thamani_audit_admin_action($GLOBALS['conn'], "Resolved unmatched payment #{$paymentId} ({$action})");
            $flashOk = "Payment #{$paymentId} updated ({$action}).";
        } else {
            $flashErr = $res['error'] ?? 'Failed to update payment.';
        }
    }
}

$syncState = $pdo->query("SELECT * FROM fee_sync_state WHERE id = 1")->fetch(PDO::FETCH_ASSOC);
$unmatched = $pdo->query("SELECT * FROM fee_payments WHERE resolution_status = 'UNMATCHED' ORDER BY paid_at DESC, id DESC")->fetchAll(PDO::FETCH_ASSOC);
$students = $pdo->query("SELECT id, full_name, class_level, pay_code FROM students ORDER BY full_name ASC")->fetchAll(PDO::FETCH_ASSOC);
$logs = $pdo->query(
    "SELECT l.*, p.receipt_no, p.provider, p.amount
     FROM payment_resolution_log l
     LEFT JOIN fee_payments p ON p.id = l.payment_id
     ORDER BY l.created_at DESC, l.id DESC LIMIT 50"
)->fetchAll(PDO::FETCH_ASSOC);

$csrf = fees_csrf_token();
fees_render_header('Unmatched Payments & Sync Status', 'unmatched');
?>

<?php if ($flashOk !== ''): ?><div class="alert alert-ok"><?= fees_e($flashOk) ?></div><?php endif; ?>
<?php if ($flashErr !== ''): ?><div class="alert alert-err"><?= fees_e($flashErr) ?></div><?php endif; ?>

<div class="card">
  <h2 style="margin-top:0;">SchoolPay Sync Status</h2>
  <?php if ($syncState): ?>
    <p>
      <strong>Status:</strong>
      <span class="badge <?= ($syncState['last_status'] ?? '') === 'OK' ? 'badge-cleared' : (($syncState['last_status'] ?? '') === 'ERROR' ? 'badge-not-cleared' : 'badge-muted') ?>">
        <?= fees_e($syncState['last_status'] ?? 'NEVER') ?>
      </span> |
      <strong>Synced To Date:</strong> <?= fees_e($syncState['synced_to'] ?? '-') ?> |
      <strong>Last Successful Sync:</strong> <?= fees_e($syncState['last_success_at'] ?? 'Never') ?> |
      <strong>Last Attempt:</strong> <?= fees_e($syncState['last_sync_at'] ?? 'Never') ?>
    </p>
    <?php if (!empty($syncState['last_error'])): ?>
      <div class="alert alert-err"><strong>Last Sync Error:</strong> <?= fees_e($syncState['last_error']) ?></div>
    <?php endif; ?>
  <?php endif; ?>
</div>

<div class="card" style="overflow-x:auto;">
  <h2 style="margin-top:0;">Unmatched Payments (<?= count($unmatched) ?>)</h2>
  <table>
    <thead><tr><th>Date</th><th>Provider</th><th>Receipt ID</th><th>Code Entered</th><th>Amount (UGX)</th><th>Resolve</th></tr></thead>
    <tbody>
      <?php if (empty($unmatched)): ?>
        <tr><td colspan="6">No unmatched payments.</td></tr>
      <?php else: ?>
        <?php foreach ($unmatched as $u): ?>
        <tr>
          <td><?= fees_e($u['paid_at']) ?></td>
          <td><?= fees_e(strtoupper($u['provider'])) ?></td>
          <td><?= fees_e($u['receipt_no']) ?></td>
          <td><?= fees_e($u['payment_code']) ?></td>
          <td><?= number_format((float)$u['amount']) ?></td>
          <td>
            <form method="post" class="row-flex">
              <input type="hidden" name="csrf_token" value="<?= fees_e($csrf) ?>">
              <input type="hidden" name="payment_id" value="<?= (int)$u['id'] ?>">
              <select name="student_id">
                <option value="">-- Select Student --</option>
                <?php foreach ($students as $st): ?>
                  <option value="<?= (int)$st['id'] ?>"><?= fees_e($st['full_name']) ?> (<?= fees_e($st['class_level']) ?> | <?= fees_e($st['pay_code']) ?>)</option>
                <?php endforeach; ?>
              </select>
              <input type="text" name="note" placeholder="Audit note" required>
              <button type="submit" name="action" value="ASSIGNED_STUDENT" class="btn">Assign</button>
              <button type="submit" name="action" value="MARKED_IGNORED" class="btn btn-danger">Ignore</button>
            </form>
          </td>
        </tr>
        <?php endforeach; ?>
      <?php endif; ?>
    </tbody>
  </table>
</div>

<div class="card" style="overflow-x:auto;">
  <h3 style="margin-top:0;">Resolution Audit Log (Who Changed What)</h3>
  <table>
    <thead><tr><th>When</th><th>Who</th><th>Action</th><th>Receipt</th><th>Old Code</th><th>New Student / Code</th><th>Note</th></tr></thead>
    <tbody>
      <?php if (empty($logs)): ?>
        <tr><td colspan="7">No resolution events logged yet.</td></tr>
      <?php else: ?>
        <?php foreach ($logs as $l): ?>
        <tr>
          <td><?= fees_e($l['created_at']) ?></td>
          <td><?= fees_e($l['admin_name']) ?></td>
          <td><?= fees_e($l['action']) ?></td>
          <td><?= fees_e(($l['provider'] ?? '') . ' ' . ($l['receipt_no'] ?? '')) ?></td>
          <td><?= fees_e($l['old_payment_code']) ?></td>
          <td><?= $l['new_student_id'] ? ('#' . (int)$l['new_student_id'] . ' (' . fees_e($l['new_payment_code']) . ')') : '-' ?></td>
          <td><?= fees_e($l['note']) ?></td>
        </tr>
        <?php endforeach; ?>
      <?php endif; ?>
    </tbody>
  </table>
</div>

<?php fees_render_footer(); ?>
