<?php
/**
 * FlexiPay & Centenary CSV Upload with Column Mapping & Preview (Admin & Bursar only).
 */

require_once __DIR__ . '/auth_admin.php';
require_once __DIR__ . '/fees_lib.php';
require_once __DIR__ . '/fees_nav.php';

require_fees_access();
fees_ensure_schema($GLOBALS['conn']);

$flashOk = '';
$flashErr = '';
$previewData = null;
$parsedCsv = null;
$provider = trim((string)($_POST['provider'] ?? 'flexipay'));
$mapping = [];

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (!fees_verify_csrf($_POST['csrf_token'] ?? '')) {
        $flashErr = 'Invalid or expired security token. Please reload and try again.';
    } else {
        $step = trim((string)($_POST['step'] ?? 'upload'));

        if ($step === 'upload') {
            if (!isset($_FILES['csv_file']) || ($_FILES['csv_file']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                $flashErr = 'Please choose a valid CSV file to upload.';
            } else {
                $parsed = fees_parse_csv_file((string)$_FILES['csv_file']['tmp_name']);
                if (empty($parsed['ok'])) {
                    $flashErr = $parsed['error'];
                } else {
                    $token = bin2hex(random_bytes(16));
                    $tmpCopy = sys_get_temp_dir() . '/thamani_csv_' . $token . '.csv';
                    if (!move_uploaded_file((string)$_FILES['csv_file']['tmp_name'], $tmpCopy)) {
                        copy((string)$_FILES['csv_file']['tmp_name'], $tmpCopy);
                    }
                    $_SESSION['fees_csv_import'] = ['path' => $tmpCopy, 'provider' => $provider];
                    $parsedCsv = $parsed;
                    $mapping = fees_guess_csv_mapping($parsed['headers']);
                    if ($mapping['receipt_no'] >= 0 && $mapping['amount'] >= 0 && $mapping['paid_at'] >= 0) {
                        $previewData = fees_preview_csv($GLOBALS['conn'], $parsedCsv, $provider, $mapping);
                    }
                }
            }
        } elseif ($step === 'remap' || $step === 'commit') {
            $sess = $_SESSION['fees_csv_import'] ?? null;
            if (!$sess || !is_file($sess['path'])) {
                $flashErr = 'Upload session expired. Please upload the CSV file again.';
            } else {
                $provider = (string)$sess['provider'];
                $parsedCsv = fees_parse_csv_file((string)$sess['path']);
                $mapping = [
                    'receipt_no' => (int)($_POST['col_receipt_no'] ?? -1),
                    'payment_code' => (int)($_POST['col_payment_code'] ?? -1),
                    'amount' => (int)($_POST['col_amount'] ?? -1),
                    'paid_at' => (int)($_POST['col_paid_at'] ?? -1),
                    'channel' => (int)($_POST['col_channel'] ?? -1),
                    'schoolpay_ref' => (int)($_POST['col_schoolpay_ref'] ?? -1),
                ];

                if (!empty($parsedCsv['ok'])) {
                    $previewData = fees_preview_csv($GLOBALS['conn'], $parsedCsv, $provider, $mapping);
                    if (empty($previewData['ok'])) {
                        $flashErr = $previewData['error'];
                    } elseif ($step === 'commit') {
                        $res = fees_commit_csv_rows($GLOBALS['conn'], $provider, $previewData['rows']);
                        @unlink((string)$sess['path']);
                        unset($_SESSION['fees_csv_import']);
                        thamani_audit_admin_action(
                            $GLOBALS['conn'],
                            "Imported {$provider} CSV: {$res['saved']} saved ({$res['unmatched']} unmatched), {$res['skipped']} skipped"
                        );
                        $flashOk = "Import complete: {$res['saved']} payment(s) saved ({$res['unmatched']} unmatched), {$res['skipped']} skipped.";
                        $previewData = null;
                        $parsedCsv = null;
                    }
                } else {
                    $flashErr = $parsedCsv['error'] ?? 'Unable to read CSV.';
                }
            }
        }
    }
}

$csrf = fees_csrf_token();
fees_render_header('CSV Import (FlexiPay & Centenary)', 'import');
?>

<?php if ($flashOk !== ''): ?><div class="alert alert-ok"><?= fees_e($flashOk) ?></div><?php endif; ?>
<?php if ($flashErr !== ''): ?><div class="alert alert-err"><?= fees_e($flashErr) ?></div><?php endif; ?>

<div class="card">
  <h2 style="margin-top:0;">Upload FlexiPay or Centenary Bank CSV</h2>
  <p style="color:#4b5563;font-size:14px;">Step 1: Upload your CSV to preview matched, unmatched, duplicate, and invalid rows before anything is saved.</p>
  <form method="post" enctype="multipart/form-data" class="row-flex">
    <input type="hidden" name="csrf_token" value="<?= fees_e($csrf) ?>">
    <input type="hidden" name="step" value="upload">
    <div>
      <label>Provider</label><br>
      <select name="provider">
        <option value="flexipay" <?= $provider === 'flexipay' ? 'selected' : '' ?>>FlexiPay Direct Merchant CSV</option>
        <option value="centenary" <?= $provider === 'centenary' ? 'selected' : '' ?>>Centenary Bank Statement CSV</option>
      </select>
    </div>
    <div>
      <label>CSV File</label><br>
      <input type="file" name="csv_file" accept=".csv,text/csv" required>
    </div>
    <button type="submit" class="btn">Upload & Preview</button>
  </form>
</div>

<?php if ($parsedCsv && !empty($parsedCsv['ok'])): ?>
<div class="card">
  <h3 style="margin-top:0;">Column Mapping (<?= fees_e(strtoupper($provider)) ?>)</h3>
  <form method="post" class="row-flex">
    <input type="hidden" name="csrf_token" value="<?= fees_e($csrf) ?>">
    <input type="hidden" name="step" value="remap">
    <?php
    $fields = [
        'col_receipt_no' => ['Transaction / Receipt ID *', 'receipt_no'],
        'col_payment_code' => ['Student Pay Code / LIN', 'payment_code'],
        'col_amount' => ['Amount *', 'amount'],
        'col_paid_at' => ['Payment Date *', 'paid_at'],
        'col_channel' => ['Channel / Narration', 'channel'],
        'col_schoolpay_ref' => ['SchoolPay Ref (optional)', 'schoolpay_ref'],
    ];
    foreach ($fields as $inputName => [$label, $mapKey]): ?>
      <div>
        <label><?= fees_e($label) ?></label><br>
        <select name="<?= fees_e($inputName) ?>">
          <option value="-1">-- Not mapped --</option>
          <?php foreach ($parsedCsv['headers'] as $idx => $h): ?>
            <option value="<?= (int)$idx ?>" <?= ($mapping[$mapKey] ?? -1) === $idx ? 'selected' : '' ?>>
              <?= fees_e($h) ?> (col <?= (int)$idx + 1 ?>)
            </option>
          <?php endforeach; ?>
        </select>
      </div>
    <?php endforeach; ?>
    <button type="submit" class="btn btn-secondary">Refresh Preview</button>
  </form>
</div>
<?php endif; ?>

<?php if ($previewData && !empty($previewData['ok'])): $s = $previewData['summary']; ?>
<div class="card" style="overflow-x:auto;">
  <h3 style="margin-top:0;">Preview Before Saving</h3>
  <p>
    Total: <strong><?= (int)$s['total'] ?></strong> |
    Matched: <strong style="color:#166534;"><?= (int)$s['matched'] ?></strong> |
    Unmatched: <strong style="color:#92400e;"><?= (int)$s['unmatched'] ?></strong> |
    Skipped (SchoolPay): <strong><?= (int)$s['skip_schoolpay'] ?></strong> |
    Duplicates: <strong><?= (int)($s['duplicate_existing'] + $s['duplicate_in_csv']) ?></strong> |
    Invalid: <strong style="color:#991b1b;"><?= (int)$s['invalid'] ?></strong>
  </p>

  <?php if ($s['matched'] + $s['unmatched'] > 0): ?>
  <form method="post" style="margin-bottom:14px;">
    <input type="hidden" name="csrf_token" value="<?= fees_e($csrf) ?>">
    <input type="hidden" name="step" value="commit">
    <input type="hidden" name="col_receipt_no" value="<?= (int)$mapping['receipt_no'] ?>">
    <input type="hidden" name="col_payment_code" value="<?= (int)$mapping['payment_code'] ?>">
    <input type="hidden" name="col_amount" value="<?= (int)$mapping['amount'] ?>">
    <input type="hidden" name="col_paid_at" value="<?= (int)$mapping['paid_at'] ?>">
    <input type="hidden" name="col_channel" value="<?= (int)$mapping['channel'] ?>">
    <input type="hidden" name="col_schoolpay_ref" value="<?= (int)$mapping['schoolpay_ref'] ?>">
    <button type="submit" class="btn">Confirm & Save <?= (int)($s['matched'] + $s['unmatched']) ?> Payment(s)</button>
  </form>
  <?php endif; ?>

  <table>
    <thead><tr><th>Line</th><th>Action</th><th>Receipt ID</th><th>Pay Code</th><th>Amount</th><th>Paid At</th><th>Details</th></tr></thead>
    <tbody>
      <?php foreach ($previewData['rows'] as $r): ?>
      <tr>
        <td><?= (int)$r['line'] ?></td>
        <td><span class="badge <?= $r['action'] === 'MATCHED' ? 'badge-cleared' : ($r['action'] === 'INVALID' ? 'badge-not-cleared' : 'badge-warn') ?>"><?= fees_e($r['action']) ?></span></td>
        <td><?= fees_e($r['receipt_no'] ?? '') ?></td>
        <td><?= fees_e($r['payment_code'] ?? '') ?></td>
        <td><?= isset($r['amount']) ? number_format((float)$r['amount']) : '-' ?></td>
        <td><?= fees_e($r['paid_at'] ?? '') ?></td>
        <td><?= fees_e($r['reason'] ?? '') ?></td>
      </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php endif; ?>

<?php fees_render_footer(); ?>
