<?php
/**
 * Step 2 Test Suite: Webhook HTTPS/Signature Verification, Doorbell API Fetch,
 * Missed Webhook Recovery via Overlap Sync, and Sync Error Tracking.
 */

$tmpDb = sys_get_temp_dir() . '/thamani_fees_step2_' . getmypid() . '.sqlite';
@unlink($tmpDb);
putenv('POSTGRES_HOST=');
putenv('POSTGRES_DB=');
putenv('DB_CONNECTION=sqlite');
putenv('SCHOOLPAY_SCHOOL_CODE=999001');
putenv('SCHOOLPAY_API_PASSWORD=test_secret_pw');

require_once __DIR__ . '/../fees_lib.php';

$pdo = new PDO('sqlite:' . $tmpDb, null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$pdo->exec("CREATE TABLE admins (id INTEGER PRIMARY KEY AUTOINCREMENT, admin_id TEXT UNIQUE, full_name TEXT, email TEXT UNIQUE, password_hash TEXT, must_change_password INTEGER DEFAULT 0, is_active INTEGER DEFAULT 1, last_login DATETIME, created_at DATETIME DEFAULT CURRENT_TIMESTAMP)");
$pdo->exec("CREATE TABLE students (id INTEGER PRIMARY KEY AUTOINCREMENT, full_name TEXT NOT NULL, lin_number TEXT UNIQUE, class_level TEXT, stream TEXT, pay_code TEXT)");

$GLOBALS['conn']->pdo = $pdo;
$GLOBALS['conn']->driver = 'sqlite';

function assert_true(bool $cond, string $msg): void {
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$msg}\n");
        exit(1);
    }
    echo "PASS: {$msg}\n";
}

fees_ensure_schema($GLOBALS['conn']);
$pdo->exec("INSERT INTO students (full_name, lin_number, class_level, stream, pay_code) VALUES ('Sarah Kato', 'LIN010', 'Senior 2', 'Stream A', 'SP-2001')");
fees_set_class_term_fee($GLOBALS['conn'], 'Senior 2', '2027-T1', 850000, 'Admin');

// 1. Non-HTTPS webhook rejected
$payload = json_encode([
    'payment' => [
        'schoolpayReceiptNumber' => 'WH-100',
        'paymentDateAndTime' => '2027-02-15 08:30:00',
        'amount' => 9999999, // tampered in webhook body
    ],
    'signature' => hash('sha256', 'test_secret_pwWH-100'),
]);
$resHttp = fees_handle_webhook($GLOBALS['conn'], $payload, false);
assert_true($resHttp['http_code'] === 403, 'Non-HTTPS webhook rejected with 403');

// 2. Bad signature rejected
$badSigPayload = json_encode([
    'payment' => ['schoolpayReceiptNumber' => 'WH-100', 'paymentDateAndTime' => '2027-02-15 08:30:00'],
    'signature' => 'deadbeef',
]);
$resBadSig = fees_handle_webhook($GLOBALS['conn'], $badSigPayload, true);
assert_true($resBadSig['http_code'] === 401, 'Invalid webhook signature rejected with 401');

// 3. Valid webhook acts as doorbell and stores authoritative API amount (400,000, NOT tampered 9,999,999)
$mockFetcher = function (string $url): string {
    return json_encode([
        'returnCode' => 0,
        'transactions' => [[
            'schoolpayReceiptNumber' => 'WH-100',
            'studentPaymentCode' => 'SP-2001',
            'amount' => 400000,
            'transactionCompletionStatus' => 'Completed',
            'settlementBankCode' => 'CENTENARY',
            'sourcePaymentChannel' => 'MTN_MOMO',
            'paymentDateAndTime' => '2027-02-15 08:30:00',
        ]],
        'supplementaryFeePayments' => [],
    ]);
};
$resOk = fees_handle_webhook($GLOBALS['conn'], $payload, true, $mockFetcher);
assert_true($resOk['http_code'] === 200, 'Valid HTTPS webhook accepted with 200');
$savedAmt = (float)$pdo->query("SELECT amount FROM fee_payments WHERE receipt_no = 'WH-100'")->fetchColumn();
assert_true($savedAmt === 400000.0, 'Authoritative API amount (400,000) saved instead of tampered webhook amount');

// 4. Missed webhook recovery via 3-day overlap sync
$pdo->exec("UPDATE fee_sync_state SET synced_to = '2027-02-16' WHERE id = 1");
$syncFetcher = function (string $url): string {
    // Includes WH-100 (duplicate, must not double count) + MISSED-101 from 2027-02-14 (2 days before synced_to)
    return json_encode([
        'returnCode' => 0,
        'transactions' => [
            [
                'schoolpayReceiptNumber' => 'WH-100',
                'studentPaymentCode' => 'SP-2001',
                'amount' => 400000,
                'transactionCompletionStatus' => 'Completed',
                'paymentDateAndTime' => '2027-02-15 08:30:00',
            ],
            [
                'schoolpayReceiptNumber' => 'MISSED-101',
                'studentPaymentCode' => 'SP-2001',
                'amount' => 450000,
                'transactionCompletionStatus' => 'Completed',
                'paymentDateAndTime' => '2027-02-14 12:00:00',
            ],
        ],
    ]);
};
$syncRes = fees_run_scheduled_sync($GLOBALS['conn'], $syncFetcher, new DateTimeImmutable('2027-02-18'));
assert_true($syncRes['inserted'] === 1 && $syncRes['updated'] === 1, 'Overlap sync recovered 1 missed payment and updated 1 existing without duplicating');
assert_true($syncRes['synced_to'] === '2027-02-18', 'Sync watermark advanced to 2027-02-18');

$balances = fees_student_balances($GLOBALS['conn'], 'Senior 2', '2027-T1');
assert_true($balances[0]['paid'] == 850000 && $balances[0]['status'] === 'CLEARED', 'Sarah Kato is CLEARED (400k + 450k = 850k)');

// 5. Failed sync records error and does not advance synced_to
$failingFetcher = fn(string $url) => '{"returnCode":99,"returnMessage":"Temporary outage"}';
$threw = false;
try {
    fees_run_scheduled_sync($GLOBALS['conn'], $failingFetcher, new DateTimeImmutable('2027-02-20'));
} catch (RuntimeException $e) {
    $threw = true;
}
assert_true($threw, 'Failed sync throws RuntimeException');
$state = $pdo->query("SELECT synced_to, last_status, last_error FROM fee_sync_state WHERE id = 1")->fetch(PDO::FETCH_ASSOC);
assert_true($state['synced_to'] === '2027-02-18' && $state['last_status'] === 'ERROR' && $state['last_error'] !== '', 'Failed sync preserves watermark and logs error');

@unlink($tmpDb);
echo "\nALL STEP 2 TESTS PASSED.\n";
