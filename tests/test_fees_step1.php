<?php
/**
 * Step 1 Test Suite: Schema, Duplicate Payments, Part Payments, Arrears, Bursaries, Unmatched Resolution.
 * Uses an isolated temporary SQLite database.
 */

$tmpDb = sys_get_temp_dir() . '/thamani_fees_test_' . getmypid() . '.sqlite';
@unlink($tmpDb);
putenv("DB_SQLITE_PATH={$tmpDb}");

// Force SQLite connection in conn.php by ensuring pgsql env vars are empty
putenv('POSTGRES_HOST=');
putenv('POSTGRES_DB=');
putenv('DB_CONNECTION=sqlite');

require_once __DIR__ . '/../fees_lib.php';

// Point $conn->pdo to isolated temp SQLite DB with minimal students & admins tables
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

// Seed 2 students
$pdo->exec("INSERT INTO students (full_name, lin_number, class_level, stream, pay_code) VALUES ('Amina Nabirye', 'LIN001', 'Senior 1', 'Stream A', 'SP-1001')");
$pdo->exec("INSERT INTO students (full_name, lin_number, class_level, stream, pay_code) VALUES ('Brian Okello', 'LIN002', 'Senior 1', 'Stream A', 'SP-1002')");

// Set Senior 1 Term 2027-T1 fee = 850,000
fees_set_class_term_fee($GLOBALS['conn'], 'Senior 1', '2027-T1', 850000, 'Bursar Jane');

// Amina: 100,000 arrears, 50,000 bursary => net charged = 900,000
fees_add_student_adjustment($GLOBALS['conn'], 1, '2027-T1', 'ARREARS', 100000, 'Brought forward from 2026-T3', 1, 'Bursar Jane');
fees_add_student_adjustment($GLOBALS['conn'], 1, '2027-T1', 'BURSARY', 50000, 'Merit bursary', 1, 'Bursar Jane');

// 1. Part payment 500,000 + duplicate of same SchoolPay receipt
$r1 = fees_save_payment($GLOBALS['conn'], [
    'schoolpayReceiptNumber' => 'RCP-001',
    'studentPaymentCode' => 'SP-1001',
    'amount' => 500000,
    'transactionCompletionStatus' => 'Completed',
    'paymentDateAndTime' => '2027-02-01 10:00:00',
], 'SCHOOL_FEES', 'schoolpay');
assert_true($r1['action'] === 'inserted', 'First SchoolPay part payment inserted');

$r1Dup = fees_save_payment($GLOBALS['conn'], [
    'schoolpayReceiptNumber' => 'RCP-001',
    'studentPaymentCode' => 'SP-1001',
    'amount' => 500000,
    'transactionCompletionStatus' => 'Completed',
    'paymentDateAndTime' => '2027-02-01 10:00:00',
], 'SCHOOL_FEES', 'schoolpay');
assert_true($r1Dup['action'] === 'updated', 'Duplicate SchoolPay receipt upserted without creating a second row');

// 2. Cross-provider duplicate from Centenary/FlexiPay referencing RCP-001 must be skipped
$rCross = fees_save_payment($GLOBALS['conn'], [
    'receipt_no' => 'CENT-999',
    'schoolpay_ref' => 'RCP-001',
    'payment_code' => 'SP-1001',
    'amount' => 500000,
    'status' => 'Completed',
    'paid_at' => '2027-02-01 10:00:00',
], 'SCHOOL_FEES', 'centenary');
assert_true($rCross['action'] === 'skipped_schoolpay_duplicate', 'Centenary row referencing SchoolPay receipt skipped');

// 3. OTHER_FEES (uniform) must NOT reduce school fees balance
fees_save_payment($GLOBALS['conn'], [
    'schoolpayReceiptNumber' => 'RCP-UNIFORM-1',
    'studentPaymentCode' => 'SP-1001',
    'amount' => 150000,
    'transactionCompletionStatus' => 'Completed',
    'paymentDateAndTime' => '2027-02-02 09:00:00',
], 'OTHER_FEES', 'schoolpay');

$balances = fees_student_balances($GLOBALS['conn'], 'Senior 1', '2027-T1');
assert_true($balances[0]['charged'] == 900000 && $balances[0]['paid'] == 500000 && $balances[0]['balance'] == 400000, 'Amina balance = 900,000 - 500,000 = 400,000 (OTHER_FEES excluded)');
assert_true($balances[0]['status'] === 'NOT CLEARED', 'Amina is NOT CLEARED after part payment');

// 4. Second part payment clears Amina
fees_save_payment($GLOBALS['conn'], [
    'schoolpayReceiptNumber' => 'RCP-002',
    'studentPaymentCode' => 'SP-1001',
    'amount' => 400000,
    'transactionCompletionStatus' => 'Completed',
    'paymentDateAndTime' => '2027-02-10 14:00:00',
], 'SCHOOL_FEES', 'schoolpay');

$balancesAfter = fees_student_balances($GLOBALS['conn'], 'Senior 1', '2027-T1');
assert_true($balancesAfter[0]['balance'] == 0 && $balancesAfter[0]['status'] === 'CLEARED', 'Amina is CLEARED after completing balance');

// 5. Unmatched payment & resolution audit log
$rUnmatched = fees_save_payment($GLOBALS['conn'], [
    'schoolpayReceiptNumber' => 'RCP-UNK-1',
    'studentPaymentCode' => 'SP-TYPO',
    'amount' => 850000,
    'transactionCompletionStatus' => 'Completed',
    'paymentDateAndTime' => '2027-02-11 11:00:00',
], 'SCHOOL_FEES', 'schoolpay');
assert_true($rUnmatched['resolution_status'] === 'UNMATCHED', 'Unknown payment_code stored as UNMATCHED');

$resResolve = fees_resolve_unmatched_payment($GLOBALS['conn'], (int)$rUnmatched['id'], 2, 'ASSIGNED_STUDENT', 'Matched to Brian Okello', 1, 'Bursar Jane');
assert_true($resResolve['ok'] === true, 'Unmatched payment resolved to Brian Okello');

$balancesBrian = fees_student_balances($GLOBALS['conn'], 'Senior 1', '2027-T1');
assert_true($balancesBrian[1]['status'] === 'CLEARED', 'Brian Okello is CLEARED after resolving unmatched payment');

$logCount = (int)$pdo->query("SELECT COUNT(*) FROM payment_resolution_log WHERE payment_id = " . (int)$rUnmatched['id'])->fetchColumn();
assert_true($logCount === 2, 'Audit log recorded both UNMATCHED_DETECTED and ASSIGNED_STUDENT');

@unlink($tmpDb);
echo "\nALL STEP 1 TESTS PASSED.\n";
