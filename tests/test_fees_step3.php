<?php
/**
 * Step 3 Test Suite: FlexiPay & Centenary CSV Preview, SchoolPay Dedupe,
 * Unmatched Queueing, and Bad CSV Rejection.
 */

$tmpDb = sys_get_temp_dir() . '/thamani_fees_step3_' . getmypid() . '.sqlite';
@unlink($tmpDb);
putenv('POSTGRES_HOST=');
putenv('POSTGRES_DB=');
putenv('DB_CONNECTION=sqlite');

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
$pdo->exec("INSERT INTO students (full_name, lin_number, class_level, stream, pay_code) VALUES ('David Mugisha', 'LIN020', 'Senior 3', 'Stream A', 'SP-3001')");
fees_set_class_term_fee($GLOBALS['conn'], 'Senior 3', '2027-T1', 850000, 'Admin');

// Seed an existing SchoolPay payment
fees_save_payment($GLOBALS['conn'], [
    'schoolpayReceiptNumber' => 'SP-RCP-777',
    'studentPaymentCode' => 'SP-3001',
    'amount' => 300000,
    'transactionCompletionStatus' => 'Completed',
    'paymentDateAndTime' => '2027-02-10 09:00:00',
], 'SCHOOL_FEES', 'schoolpay');

// 1. Bad CSV: empty file
$emptyCsv = sys_get_temp_dir() . '/empty_' . getmypid() . '.csv';
file_put_contents($emptyCsv, '');
$pEmpty = fees_parse_csv_file($emptyCsv);
assert_true($pEmpty['ok'] === false, 'Empty CSV rejected');
@unlink($emptyCsv);

// 2. Bad CSV: headers only
$headerOnlyCsv = sys_get_temp_dir() . '/header_only_' . getmypid() . '.csv';
file_put_contents($headerOnlyCsv, "receipt_no,payment_code,amount,paid_at\n");
$pHeaderOnly = fees_parse_csv_file($headerOnlyCsv);
assert_true($pHeaderOnly['ok'] === false, 'Header-only CSV rejected');
@unlink($headerOnlyCsv);

// 3. Mixed CSV (valid matched, SchoolPay duplicate, unmatched, duplicate in CSV, bad amount, bad date, short row)
$mixedCsv = sys_get_temp_dir() . '/centenary_' . getmypid() . '.csv';
file_put_contents($mixedCsv, implode("\n", [
    'Txn Ref,Student Code,Amount,Date,Channel,SchoolPay Ref',
    'CENT-001,SP-3001,"550,000",2027-02-12 10:15:00,BRANCH_DEPOSIT,',
    'CENT-002,SP-3001,300000,2027-02-10 09:00:00,SCHOOLPAY_SETTLEMENT,SP-RCP-777',
    'CENT-003,UNKNOWN-REF,200000,2027-02-13 11:00:00,BRANCH_DEPOSIT,',
    'CENT-001,SP-3001,100000,2027-02-12 10:15:00,BRANCH_DEPOSIT,',
    'CENT-004,SP-3001,-5000,2027-02-14,BRANCH_DEPOSIT,',
    'CENT-005,SP-3001,100000,not-a-date,BRANCH_DEPOSIT,',
    'CENT-006,SP-3001',
]));

$parsed = fees_parse_csv_file($mixedCsv);
assert_true($parsed['ok'] === true, 'Mixed CSV parsed');
$mapping = fees_guess_csv_mapping($parsed['headers']);
$preview = fees_preview_csv($GLOBALS['conn'], $parsed, 'centenary', $mapping);
assert_true($preview['ok'] === true, 'CSV preview succeeded');
assert_true($preview['summary']['matched'] === 1, 'Preview found 1 matched row');
assert_true($preview['summary']['skip_schoolpay'] === 1, 'Preview flagged 1 SchoolPay duplicate to skip');
assert_true($preview['summary']['unmatched'] === 1, 'Preview flagged 1 unmatched row');
assert_true($preview['summary']['duplicate_in_csv'] === 1, 'Preview flagged 1 in-CSV duplicate');
assert_true($preview['summary']['invalid'] === 3, 'Preview flagged 3 invalid rows (negative amount, bad date, short row)');

$commit = fees_commit_csv_rows($GLOBALS['conn'], 'centenary', $preview['rows']);
assert_true($commit['saved'] === 2 && $commit['unmatched'] === 1, 'Commit saved 2 rows (1 matched, 1 unmatched) and skipped the rest');

$balances = fees_student_balances($GLOBALS['conn'], 'Senior 3', '2027-T1');
assert_true($balances[0]['paid'] == 850000 && $balances[0]['status'] === 'CLEARED', 'David Mugisha is CLEARED (300k SchoolPay + 550k Centenary = 850k)');

@unlink($mixedCsv);
@unlink($tmpDb);
echo "\nALL STEP 3 TESTS PASSED.\n";
