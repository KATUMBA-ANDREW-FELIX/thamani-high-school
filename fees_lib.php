<?php
/**
 * Thamani High School - Core Fees Module Library
 * ----------------------------------------------
 * Driver-agnostic (PostgreSQL & SQLite via conn.php) helpers for:
 *  - Secrets loading (outside webroot first, then env/.env)
 *  - Schema initialization
 *  - Unified payment ingestion with UNIQUE(provider, receipt_no) & SchoolPay dedupe
 *  - SchoolPay range sync
 *  - Term-per-class fees, arrears, discounts/bursaries, and student clearance balances
 *  - Unmatched payment resolution with audit logging
 */

date_default_timezone_set('Africa/Kampala');

require_once __DIR__ . '/conn.php';

function fees_pdo($connection = null): PDO
{
    $c = $connection ?: ($GLOBALS['conn'] ?? null);
    if ($c instanceof ThamaniPolyfillConn && $c->pdo instanceof PDO) {
        return $c->pdo;
    }
    throw new RuntimeException('Database PDO connection is not available.');
}

function fees_driver($connection = null): string
{
    $c = $connection ?: ($GLOBALS['conn'] ?? null);
    return ($c instanceof ThamaniPolyfillConn) ? $c->driver : 'sqlite';
}

function fees_parse_env_file(string $path): array
{
    static $cache = [];
    if (isset($cache[$path])) {
        return $cache[$path];
    }
    $vars = [];
    if (!is_file($path) || !is_readable($path)) {
        return $cache[$path] = [];
    }
    $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#')) {
            continue;
        }
        $eqPos = strpos($line, '=');
        if ($eqPos === false) {
            continue;
        }
        $k = trim(substr($line, 0, $eqPos));
        $v = trim(substr($line, $eqPos + 1));
        if (strlen($v) >= 2 && (($v[0] === '"' && $v[strlen($v) - 1] === '"') || ($v[0] === "'" && $v[strlen($v) - 1] === "'"))) {
            $v = substr($v, 1, -1);
        }
        $vars[$k] = $v;
    }
    return $cache[$path] = $vars;
}

/**
 * Load a secret from:
 *  1. External secrets file outside webroot (FEES_SECRETS_FILE or ../thamani_fees_secrets.env)
 *  2. Environment variable (getenv / $_ENV)
 *  3. Local .env fallback
 */
function fees_get_secret(string $key, string $default = ''): string
{
    $externalPath = getenv('FEES_SECRETS_FILE') ?: (dirname(__DIR__) . '/thamani_fees_secrets.env');
    if ($externalPath !== '') {
        $extVars = fees_parse_env_file($externalPath);
        if (isset($extVars[$key]) && $extVars[$key] !== '') {
            return $extVars[$key];
        }
    }

    $envVal = getenv($key);
    if ($envVal !== false && $envVal !== '') {
        return (string)$envVal;
    }
    if (isset($_ENV[$key]) && $_ENV[$key] !== '') {
        return (string)$_ENV[$key];
    }

    $localEnv = fees_parse_env_file(__DIR__ . '/.env');
    if (isset($localEnv[$key]) && $localEnv[$key] !== '') {
        return $localEnv[$key];
    }

    return $default;
}

function fees_e($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function fees_csrf_token(): string
{
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }
    if (empty($_SESSION['fees_csrf_token'])) {
        $_SESSION['fees_csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['fees_csrf_token'];
}

function fees_verify_csrf(?string $submitted): bool
{
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }
    $expected = (string)($_SESSION['fees_csrf_token'] ?? '');
    return $expected !== '' && is_string($submitted) && hash_equals($expected, $submitted);
}

/**
 * Idempotently ensure all fees module tables exist on both SQLite and PostgreSQL.
 */
function fees_ensure_schema($connection = null): void
{
    static $initialized = [];
    $pdo = fees_pdo($connection);
    $oid = spl_object_id($pdo);
    if (!empty($initialized[$oid])) {
        return;
    }

    $driver = fees_driver($connection);
    $pk = ($driver === 'pgsql') ? 'SERIAL PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
    $ts = ($driver === 'pgsql') ? 'TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP' : 'DATETIME DEFAULT CURRENT_TIMESTAMP';
    $num = ($driver === 'pgsql') ? 'NUMERIC(14,2)' : 'REAL';

    // Ensure admins.role exists
    if ($driver === 'pgsql') {
        $pdo->exec("ALTER TABLE admins ADD COLUMN IF NOT EXISTS role VARCHAR(30) DEFAULT 'admin'");
    } else {
        $cols = $pdo->query("PRAGMA table_info(admins)")->fetchAll(PDO::FETCH_ASSOC);
        $hasRole = false;
        foreach ($cols as $col) {
            if (($col['name'] ?? '') === 'role') {
                $hasRole = true;
                break;
            }
        }
        if (!$hasRole) {
            $pdo->exec("ALTER TABLE admins ADD COLUMN role TEXT DEFAULT 'admin'");
        }
    }

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS class_term_fees (
            id {$pk},
            class_level VARCHAR(50) NOT NULL,
            term VARCHAR(30) NOT NULL,
            amount {$num} NOT NULL DEFAULT 0,
            updated_by VARCHAR(255),
            updated_at {$ts},
            UNIQUE (class_level, term)
        )
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS student_fee_adjustments (
            id {$pk},
            student_id INT NOT NULL,
            term VARCHAR(30) NOT NULL,
            adjustment_type VARCHAR(20) NOT NULL CHECK (adjustment_type IN ('ARREARS', 'DISCOUNT', 'BURSARY', 'EXTRA_CHARGE')),
            amount {$num} NOT NULL,
            note TEXT,
            created_by_admin_id INT,
            created_by_name VARCHAR(255),
            created_at {$ts}
        )
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS fee_payments (
            id {$pk},
            provider VARCHAR(20) NOT NULL DEFAULT 'schoolpay',
            receipt_no VARCHAR(64) NOT NULL,
            payment_code VARCHAR(100) NOT NULL,
            student_id INT,
            amount {$num} NOT NULL,
            fee_type VARCHAR(20) NOT NULL DEFAULT 'SCHOOL_FEES' CHECK (fee_type IN ('SCHOOL_FEES', 'OTHER_FEES')),
            status VARCHAR(30) NOT NULL,
            bank VARCHAR(50),
            channel VARCHAR(80),
            schoolpay_ref VARCHAR(64),
            paid_at {$ts} NOT NULL,
            raw_json TEXT NOT NULL,
            resolution_status VARCHAR(20) NOT NULL DEFAULT 'MATCHED' CHECK (resolution_status IN ('MATCHED', 'UNMATCHED', 'IGNORED')),
            created_at {$ts},
            updated_at {$ts},
            UNIQUE (provider, receipt_no)
        )
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS payment_resolution_log (
            id {$pk},
            payment_id INT NOT NULL,
            action VARCHAR(40) NOT NULL,
            old_student_id INT,
            new_student_id INT,
            old_payment_code VARCHAR(100),
            new_payment_code VARCHAR(100),
            note TEXT,
            admin_id INT,
            admin_name VARCHAR(255),
            created_at {$ts}
        )
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS fee_sync_state (
            id INT PRIMARY KEY,
            synced_to DATE NOT NULL,
            last_sync_at {$ts},
            last_success_at {$ts},
            last_error TEXT,
            last_status VARCHAR(20) DEFAULT 'NEVER'
        )
    ");

    $pdo->exec("INSERT INTO fee_sync_state (id, synced_to, last_status) VALUES (1, '2026-01-01', 'NEVER') ON CONFLICT (id) DO NOTHING");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_fee_payments_student ON fee_payments(student_id)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_fee_payments_code ON fee_payments(payment_code)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_fee_payments_resolution ON fee_payments(resolution_status)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_student_adj_student_term ON student_fee_adjustments(student_id, term)");

    $initialized[$oid] = true;
}

function fees_find_student($connection, string $identifier): ?array
{
    $code = trim($identifier);
    if ($code === '') {
        return null;
    }
    $pdo = fees_pdo($connection);
    $stmt = $pdo->prepare(
        "SELECT id, full_name, lin_number, class_level, stream, pay_code
         FROM students
         WHERE LOWER(TRIM(COALESCE(pay_code, ''))) = LOWER(?)
            OR LOWER(TRIM(COALESCE(lin_number, ''))) = LOWER(?)
         LIMIT 1"
    );
    $stmt->execute([$code, $code]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

/**
 * Prevent a payment already recorded via SchoolPay from being re-imported
 * from a FlexiPay or Centenary Bank CSV statement.
 */
function fees_is_schoolpay_duplicate(PDO $pdo, string $provider, string $receiptNo, string $schoolpayRef = ''): bool
{
    if ($provider === 'schoolpay') {
        return false;
    }
    $refs = array_values(array_unique(array_filter([trim($receiptNo), trim($schoolpayRef)], fn($v) => $v !== '')));
    if (empty($refs)) {
        return false;
    }
    $placeholders = implode(',', array_fill(0, count($refs), '?'));
    $stmt = $pdo->prepare("SELECT id FROM fee_payments WHERE provider = 'schoolpay' AND receipt_no IN ({$placeholders}) LIMIT 1");
    $stmt->execute($refs);
    return (bool)$stmt->fetchColumn();
}

/**
 * The ONLY place payments are saved.
 * Enforces UNIQUE(provider, receipt_no), SchoolPay cross-provider dedupe,
 * and student matching without ever rejecting unmatched money.
 */
function fees_save_payment($connection, array $p, string $feeType = 'SCHOOL_FEES', string $provider = 'schoolpay'): array
{
    fees_ensure_schema($connection);
    $pdo = fees_pdo($connection);

    $provider = strtolower(trim($provider)) ?: 'schoolpay';
    $feeType = strtoupper(trim($feeType)) === 'OTHER_FEES' ? 'OTHER_FEES' : 'SCHOOL_FEES';

    $receiptNo = trim((string)($p['schoolpayReceiptNumber'] ?? $p['receipt_no'] ?? ''));
    $paymentCode = trim((string)($p['studentPaymentCode'] ?? $p['payment_code'] ?? ''));
    $amount = (float)($p['amount'] ?? 0);
    $status = trim((string)($p['transactionCompletionStatus'] ?? $p['status'] ?? 'Completed'));
    $bank = isset($p['settlementBankCode']) ? trim((string)$p['settlementBankCode']) : ($p['bank'] ?? null);
    $channel = isset($p['sourcePaymentChannel']) ? trim((string)$p['sourcePaymentChannel']) : ($p['channel'] ?? null);
    $schoolpayRef = trim((string)($p['schoolpay_ref'] ?? ''));
    $paidAt = trim((string)($p['paymentDateAndTime'] ?? $p['paid_at'] ?? ''));

    if ($receiptNo === '' || $amount <= 0 || $paidAt === '') {
        return ['ok' => false, 'action' => 'invalid', 'error' => 'Missing receipt_no, positive amount, or paid_at.'];
    }

    if (fees_is_schoolpay_duplicate($pdo, $provider, $receiptNo, $schoolpayRef)) {
        return ['ok' => true, 'action' => 'skipped_schoolpay_duplicate', 'receipt_no' => $receiptNo];
    }

    // Check if this (provider, receipt_no) already exists
    $existingStmt = $pdo->prepare("SELECT id, student_id, resolution_status FROM fee_payments WHERE provider = ? AND receipt_no = ? LIMIT 1");
    $existingStmt->execute([$provider, $receiptNo]);
    $existing = $existingStmt->fetch(PDO::FETCH_ASSOC);

    $student = fees_find_student($connection, $paymentCode);
    $studentId = $existing && !empty($existing['student_id'])
        ? (int)$existing['student_id']
        : ($student ? (int)$student['id'] : null);

    $resolutionStatus = ($existing && $existing['resolution_status'] === 'IGNORED')
        ? 'IGNORED'
        : ($studentId ? 'MATCHED' : 'UNMATCHED');

    $rawJson = json_encode($p, JSON_UNESCAPED_UNICODE);

    $sql = "INSERT INTO fee_payments
              (provider, receipt_no, payment_code, student_id, amount, fee_type, status, bank, channel, schoolpay_ref, paid_at, raw_json, resolution_status)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ON CONFLICT (provider, receipt_no) DO UPDATE SET
              status = excluded.status,
              amount = excluded.amount,
              student_id = COALESCE(fee_payments.student_id, excluded.student_id),
              resolution_status = CASE
                WHEN fee_payments.resolution_status = 'IGNORED' THEN 'IGNORED'
                WHEN COALESCE(fee_payments.student_id, excluded.student_id) IS NOT NULL THEN 'MATCHED'
                ELSE 'UNMATCHED'
              END,
              raw_json = excluded.raw_json,
              updated_at = CURRENT_TIMESTAMP";

    $stmt = $pdo->prepare($sql);
    $stmt->execute([
        $provider,
        $receiptNo,
        $paymentCode,
        $studentId,
        $amount,
        $feeType,
        $status,
        $bank !== '' ? $bank : null,
        $channel !== '' ? $channel : null,
        $schoolpayRef !== '' ? $schoolpayRef : null,
        $paidAt,
        $rawJson,
        $resolutionStatus,
    ]);

    if (!$existing) {
        $newId = (int)$pdo->lastInsertId();
        if ($resolutionStatus === 'UNMATCHED' && $newId > 0) {
            $logStmt = $pdo->prepare(
                "INSERT INTO payment_resolution_log (payment_id, action, old_payment_code, note, admin_name)
                 VALUES (?, 'UNMATCHED_DETECTED', ?, 'No student matched payment_code on import/sync', 'SYSTEM')"
            );
            $logStmt->execute([$newId, $paymentCode]);
        }
        return ['ok' => true, 'action' => 'inserted', 'id' => $newId, 'resolution_status' => $resolutionStatus];
    }

    return ['ok' => true, 'action' => 'updated', 'id' => (int)$existing['id'], 'resolution_status' => $resolutionStatus];
}

/**
 * Ask SchoolPay for every payment between two dates (max 31 days).
 * Optional $httpFetcher($url) enables deterministic offline testing.
 */
function fees_sync_range($connection, string $from, string $to, ?callable $httpFetcher = null): array
{
    fees_ensure_schema($connection);
    $schoolCode = fees_get_secret('SCHOOLPAY_SCHOOL_CODE');
    $apiPass = fees_get_secret('SCHOOLPAY_API_PASSWORD');

    if ($schoolCode === '' || $apiPass === '') {
        throw new RuntimeException('SchoolPay credentials (SCHOOLPAY_SCHOOL_CODE / SCHOOLPAY_API_PASSWORD) are not configured.');
    }

    $hash = strtoupper(md5($schoolCode . $from . $apiPass));
    $url = 'https://schoolpay.co.ug/paymentapi/AndroidRS/SchoolRangeTransactions/'
        . rawurlencode($schoolCode) . '/' . rawurlencode($from) . '/' . rawurlencode($to) . '/' . $hash;

    if ($httpFetcher !== null) {
        $body = (string)$httpFetcher($url);
    } else {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 60,
            CURLOPT_SSL_VERIFYPEER => true,
        ]);
        $body = curl_exec($ch);
        $curlErr = curl_error($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($body === false || $curlErr !== '') {
            throw new RuntimeException("SchoolPay HTTP error ($from to $to): $curlErr");
        }
        if ($httpCode >= 400) {
            throw new RuntimeException("SchoolPay HTTP $httpCode ($from to $to): " . substr((string)$body, 0, 300));
        }
    }

    $data = json_decode((string)$body, true);
    if (!is_array($data) || ($data['returnCode'] ?? null) !== 0) {
        throw new RuntimeException("Sync failed $from to $to: " . substr((string)$body, 0, 300));
    }

    $counts = ['inserted' => 0, 'updated' => 0, 'unmatched' => 0];
    foreach ($data['transactions'] ?? [] as $p) {
        $res = fees_save_payment($connection, $p, 'SCHOOL_FEES', 'schoolpay');
        if (!empty($res['ok'])) {
            $counts[$res['action'] === 'inserted' ? 'inserted' : 'updated']++;
            if (($res['resolution_status'] ?? '') === 'UNMATCHED') {
                $counts['unmatched']++;
            }
        }
    }
    foreach ($data['supplementaryFeePayments'] ?? [] as $p) {
        $res = fees_save_payment($connection, $p, 'OTHER_FEES', 'schoolpay');
        if (!empty($res['ok'])) {
            $counts[$res['action'] === 'inserted' ? 'inserted' : 'updated']++;
        }
    }

    return $counts;
}

function fees_set_class_term_fee($connection, string $classLevel, string $term, float $amount, string $adminName = 'System'): void
{
    fees_ensure_schema($connection);
    $pdo = fees_pdo($connection);
    $stmt = $pdo->prepare(
        "INSERT INTO class_term_fees (class_level, term, amount, updated_by, updated_at)
         VALUES (?, ?, ?, ?, CURRENT_TIMESTAMP)
         ON CONFLICT (class_level, term) DO UPDATE SET
           amount = excluded.amount,
           updated_by = excluded.updated_by,
           updated_at = CURRENT_TIMESTAMP"
    );
    $stmt->execute([trim($classLevel), trim($term), $amount, $adminName]);
}

function fees_add_student_adjustment($connection, int $studentId, string $term, string $type, float $amount, string $note, int $adminId, string $adminName): void
{
    fees_ensure_schema($connection);
    $type = strtoupper(trim($type));
    if (!in_array($type, ['ARREARS', 'DISCOUNT', 'BURSARY', 'EXTRA_CHARGE'], true)) {
        throw new InvalidArgumentException('Invalid adjustment type.');
    }
    if ($amount < 0) {
        throw new InvalidArgumentException('Adjustment amount must be non-negative.');
    }
    $pdo = fees_pdo($connection);
    $stmt = $pdo->prepare(
        "INSERT INTO student_fee_adjustments (student_id, term, adjustment_type, amount, note, created_by_admin_id, created_by_name)
         VALUES (?, ?, ?, ?, ?, ?, ?)"
    );
    $stmt->execute([$studentId, trim($term), $type, $amount, trim($note), $adminId, $adminName]);
}

/**
 * Compute student fee balances & clearance status.
 * Balance = (term fees + arrears + extra charges - discounts - bursaries) - completed SCHOOL_FEES payments.
 */
function fees_student_balances($connection, ?string $classFilter = null, ?string $termFilter = null): array
{
    fees_ensure_schema($connection);
    $pdo = fees_pdo($connection);

    $where = [];
    $params = [];
    if ($classFilter !== null && trim($classFilter) !== '') {
        $where[] = "s.class_level = ?";
        $params[] = trim($classFilter);
    }
    $whereSql = $where ? ('WHERE ' . implode(' AND ', $where)) : '';

    $students = $pdo->prepare("SELECT s.id, s.full_name, s.lin_number, s.class_level, s.stream, s.pay_code FROM students s {$whereSql} ORDER BY s.class_level, s.full_name");
    $students->execute($params);
    $studentRows = $students->fetchAll(PDO::FETCH_ASSOC);

    // Term fees per class
    $termParams = [];
    $termSql = "SELECT class_level, SUM(amount) AS total_fee FROM class_term_fees";
    if ($termFilter !== null && trim($termFilter) !== '') {
        $termSql .= " WHERE term = ?";
        $termParams[] = trim($termFilter);
    }
    $termSql .= " GROUP BY class_level";
    $tfStmt = $pdo->prepare($termSql);
    $tfStmt->execute($termParams);
    $classFees = [];
    foreach ($tfStmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $classFees[$r['class_level']] = (float)$r['total_fee'];
    }

    // Per-student adjustments (arrears always carry across; when filtering by term, include that term's discounts/bursaries + all ARREARS)
    $adjStmt = $pdo->query("SELECT student_id, term, adjustment_type, amount FROM student_fee_adjustments");
    $adjByStudent = [];
    foreach ($adjStmt->fetchAll(PDO::FETCH_ASSOC) as $a) {
        $sid = (int)$a['student_id'];
        $t = $a['adjustment_type'];
        if ($termFilter !== null && trim($termFilter) !== '' && $a['term'] !== trim($termFilter) && $t !== 'ARREARS') {
            continue;
        }
        if (!isset($adjByStudent[$sid])) {
            $adjByStudent[$sid] = ['arrears' => 0.0, 'discounts' => 0.0];
        }
        if ($t === 'ARREARS' || $t === 'EXTRA_CHARGE') {
            $adjByStudent[$sid]['arrears'] += (float)$a['amount'];
        } else {
            $adjByStudent[$sid]['discounts'] += (float)$a['amount'];
        }
    }

    // Completed SCHOOL_FEES payments only
    $payStmt = $pdo->query(
        "SELECT student_id, SUM(amount) AS total_paid
         FROM fee_payments
         WHERE student_id IS NOT NULL
           AND status = 'Completed'
           AND fee_type = 'SCHOOL_FEES'
           AND resolution_status = 'MATCHED'
         GROUP BY student_id"
    );
    $paidByStudent = [];
    foreach ($payStmt->fetchAll(PDO::FETCH_ASSOC) as $pr) {
        $paidByStudent[(int)$pr['student_id']] = (float)$pr['total_paid'];
    }

    $results = [];
    foreach ($studentRows as $s) {
        $sid = (int)$s['id'];
        $termFee = $classFees[$s['class_level']] ?? 0.0;
        $arrears = $adjByStudent[$sid]['arrears'] ?? 0.0;
        $discounts = $adjByStudent[$sid]['discounts'] ?? 0.0;
        $charged = max(0.0, ($termFee + $arrears) - $discounts);
        $paid = $paidByStudent[$sid] ?? 0.0;
        $balance = $charged - $paid;

        if ($termFee == 0.0 && $arrears == 0.0 && $discounts == 0.0) {
            $status = 'NO FEES SET';
        } elseif ($balance <= 0.0) {
            $status = 'CLEARED';
        } else {
            $status = 'NOT CLEARED';
        }

        $results[] = [
            'student_id' => $sid,
            'full_name' => $s['full_name'],
            'lin_number' => $s['lin_number'],
            'class_level' => $s['class_level'],
            'stream' => $s['stream'],
            'pay_code' => $s['pay_code'],
            'term_fee' => $termFee,
            'arrears' => $arrears,
            'discounts' => $discounts,
            'charged' => $charged,
            'paid' => $paid,
            'balance' => $balance,
            'status' => $status,
        ];
    }

    return $results;
}

function fees_resolve_unmatched_payment($connection, int $paymentId, ?int $studentId, string $action, string $note, int $adminId, string $adminName): array
{
    fees_ensure_schema($connection);
    $pdo = fees_pdo($connection);

    $stmt = $pdo->prepare("SELECT id, student_id, payment_code, resolution_status FROM fee_payments WHERE id = ? LIMIT 1");
    $stmt->execute([$paymentId]);
    $pay = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$pay) {
        return ['ok' => false, 'error' => 'Payment not found.'];
    }

    if ($action === 'MARKED_IGNORED') {
        $upd = $pdo->prepare("UPDATE fee_payments SET resolution_status = 'IGNORED', updated_at = CURRENT_TIMESTAMP WHERE id = ?");
        $upd->execute([$paymentId]);
        $log = $pdo->prepare(
            "INSERT INTO payment_resolution_log (payment_id, action, old_student_id, new_student_id, old_payment_code, new_payment_code, note, admin_id, admin_name)
             VALUES (?, 'MARKED_IGNORED', ?, NULL, ?, ?, ?, ?, ?)"
        );
        $log->execute([$paymentId, $pay['student_id'], $pay['payment_code'], $pay['payment_code'], $note, $adminId, $adminName]);
        return ['ok' => true];
    }

    if ($studentId === null || $studentId <= 0) {
        return ['ok' => false, 'error' => 'A valid student must be selected.'];
    }
    $stStmt = $pdo->prepare("SELECT id, pay_code FROM students WHERE id = ? LIMIT 1");
    $stStmt->execute([$studentId]);
    $st = $stStmt->fetch(PDO::FETCH_ASSOC);
    if (!$st) {
        return ['ok' => false, 'error' => 'Selected student does not exist.'];
    }

    $upd = $pdo->prepare("UPDATE fee_payments SET student_id = ?, resolution_status = 'MATCHED', updated_at = CURRENT_TIMESTAMP WHERE id = ?");
    $upd->execute([$studentId, $paymentId]);

    $log = $pdo->prepare(
        "INSERT INTO payment_resolution_log (payment_id, action, old_student_id, new_student_id, old_payment_code, new_payment_code, note, admin_id, admin_name)
         VALUES (?, 'ASSIGNED_STUDENT', ?, ?, ?, ?, ?, ?, ?)"
    );
    $log->execute([$paymentId, $pay['student_id'], $studentId, $pay['payment_code'], $st['pay_code'], $note, $adminId, $adminName]);

    return ['ok' => true];
}

function fees_is_https_request(): bool
{
    if (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off') {
        return true;
    }
    if (strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https') {
        return true;
    }
    if ((int)($_SERVER['SERVER_PORT'] ?? 0) === 443) {
        return true;
    }
    return false;
}

/**
 * Process a SchoolPay webhook request.
 * Verifies HTTPS, SHA-256 signature (API_PASSWORD + schoolpayReceiptNumber),
 * and fetches authoritative records from SchoolPay API for that date.
 */
function fees_handle_webhook($connection, string $rawBody, bool $isHttps, ?callable $httpFetcher = null): array
{
    fees_ensure_schema($connection);

    if (!$isHttps && fees_get_secret('FEES_ALLOW_INSECURE_WEBHOOK') !== '1') {
        return ['http_code' => 403, 'body' => ['status' => 'ERROR', 'message' => 'HTTPS is required for webhook.']];
    }

    $in = json_decode($rawBody, true);
    if (!is_array($in)) {
        return ['http_code' => 400, 'body' => ['status' => 'ERROR', 'message' => 'Invalid JSON payload.']];
    }

    $receipt = trim((string)($in['payment']['schoolpayReceiptNumber'] ?? ''));
    $sig = strtolower(trim((string)($in['signature'] ?? '')));
    $apiPass = fees_get_secret('SCHOOLPAY_API_PASSWORD');

    if ($apiPass === '' || $receipt === '' || !hash_equals(hash('sha256', $apiPass . $receipt), $sig)) {
        return ['http_code' => 401, 'body' => ['status' => 'ERROR', 'message' => 'Invalid webhook signature.']];
    }

    $date = substr((string)($in['payment']['paymentDateAndTime'] ?? ''), 0, 10);
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        return ['http_code' => 400, 'body' => ['status' => 'ERROR', 'message' => 'Invalid paymentDateAndTime.']];
    }

    $pdo = fees_pdo($connection);
    try {
        $counts = fees_sync_range($connection, $date, $date, $httpFetcher);
        $pdo->prepare(
            "UPDATE fee_sync_state SET last_sync_at = CURRENT_TIMESTAMP, last_success_at = CURRENT_TIMESTAMP, last_error = NULL, last_status = 'OK' WHERE id = 1"
        )->execute();
        return ['http_code' => 200, 'body' => ['status' => 'OK', 'date' => $date, 'counts' => $counts]];
    } catch (Throwable $e) {
        $errStmt = $pdo->prepare(
            "UPDATE fee_sync_state SET last_sync_at = CURRENT_TIMESTAMP, last_error = ?, last_status = 'ERROR' WHERE id = 1"
        );
        $errStmt->execute([substr($e->getMessage(), 0, 1000)]);
        return ['http_code' => 502, 'body' => ['status' => 'ERROR', 'message' => 'Failed to verify transaction with SchoolPay API.']];
    }
}

/**
 * Scheduled overlap sync from fee_sync_state.synced_to - 3 days up to today,
 * chunked into <= 30-day windows (SchoolRangeTransactions limit is 31 days).
 */
function fees_run_scheduled_sync($connection, ?callable $httpFetcher = null, ?DateTimeInterface $todayOverride = null): array
{
    fees_ensure_schema($connection);
    $pdo = fees_pdo($connection);

    $last = $pdo->query("SELECT synced_to FROM fee_sync_state WHERE id = 1")->fetchColumn();
    $lastDate = $last ? (string)$last : '2026-01-01';

    $from = (new DateTimeImmutable($lastDate))->modify('-3 days');
    $today = $todayOverride ? DateTimeImmutable::createFromInterface($todayOverride) : new DateTimeImmutable('today');

    $totals = ['chunks' => 0, 'inserted' => 0, 'updated' => 0, 'unmatched' => 0, 'synced_to' => $lastDate];

    try {
        while ($from <= $today) {
            $chunkEnd = $from->modify('+30 days');
            $to = $chunkEnd < $today ? $chunkEnd : $today;

            $counts = fees_sync_range($connection, $from->format('Y-m-d'), $to->format('Y-m-d'), $httpFetcher);
            $totals['chunks']++;
            $totals['inserted'] += $counts['inserted'];
            $totals['updated'] += $counts['updated'];
            $totals['unmatched'] += $counts['unmatched'];
            $totals['synced_to'] = $to->format('Y-m-d');

            $upd = $pdo->prepare(
                "UPDATE fee_sync_state
                 SET synced_to = ?, last_sync_at = CURRENT_TIMESTAMP, last_success_at = CURRENT_TIMESTAMP, last_error = NULL, last_status = 'OK'
                 WHERE id = 1"
            );
            $upd->execute([$totals['synced_to']]);

            $from = $to->modify('+1 day');
        }
        return $totals;
    } catch (Throwable $e) {
        $errStmt = $pdo->prepare(
            "UPDATE fee_sync_state SET last_sync_at = CURRENT_TIMESTAMP, last_error = ?, last_status = 'ERROR' WHERE id = 1"
        );
        $errStmt->execute([substr($e->getMessage(), 0, 1000)]);
        throw $e;
    }
}

/**
 * Parse a CSV file safely into headers + rows.
 * Rejects empty files, binary content, or files with no data rows.
 */
function fees_parse_csv_file(string $filePath): array
{
    if (!is_file($filePath) || !is_readable($filePath)) {
        return ['ok' => false, 'error' => 'CSV file could not be read.'];
    }
    $size = filesize($filePath);
    if ($size === false || $size === 0) {
        return ['ok' => false, 'error' => 'CSV file is empty.'];
    }
    if ($size > 10 * 1024 * 1024) {
        return ['ok' => false, 'error' => 'CSV file exceeds 10 MB limit.'];
    }

    $sample = file_get_contents($filePath, false, null, 0, 4096);
    if ($sample === false || str_contains($sample, "\0")) {
        return ['ok' => false, 'error' => 'Invalid CSV file (binary content detected).'];
    }

    // Strip UTF-8 BOM if present
    $firstLine = preg_replace('/^\xEF\xBB\xBF/', '', strtok($sample, "\r\n") ?: '');
    $commaCount = substr_count($firstLine, ',');
    $semiCount = substr_count($firstLine, ';');
    $delimiter = ($semiCount > $commaCount) ? ';' : ',';

    $fh = fopen($filePath, 'rb');
    if (!$fh) {
        return ['ok' => false, 'error' => 'Unable to open CSV file.'];
    }

    $headers = fgetcsv($fh, 0, $delimiter, '"', '\\');
    if (!is_array($headers) || count($headers) < 2) {
        fclose($fh);
        return ['ok' => false, 'error' => 'CSV header row is missing or has fewer than 2 columns.'];
    }

    $headers[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string)$headers[0]);
    $headers = array_map(fn($h) => trim((string)$h), $headers);

    $rows = [];
    $lineNo = 1;
    while (($row = fgetcsv($fh, 0, $delimiter, '"', '\\')) !== false) {
        $lineNo++;
        // Skip completely blank lines
        if (count($row) === 1 && trim((string)$row[0]) === '') {
            continue;
        }
        $rows[] = ['line' => $lineNo, 'cells' => $row];
    }
    fclose($fh);

    if (empty($rows)) {
        return ['ok' => false, 'error' => 'CSV contains headers only and no data rows.'];
    }

    return ['ok' => true, 'headers' => $headers, 'rows' => $rows];
}

/**
 * Suggest column indices from CSV header names without hardcoding a single bank format.
 */
function fees_guess_csv_mapping(array $headers): array
{
    $map = [
        'receipt_no' => -1,
        'payment_code' => -1,
        'amount' => -1,
        'paid_at' => -1,
        'channel' => -1,
        'schoolpay_ref' => -1,
    ];

    foreach ($headers as $idx => $h) {
        $norm = preg_replace('/[^a-z0-9]+/', '_', strtolower(trim((string)$h)));
        if ($map['receipt_no'] === -1 && preg_match('/(receipt|txn|trans|transaction_id|reference|ref_no|bank_ref)/', $norm)) {
            $map['receipt_no'] = $idx;
        } elseif ($map['schoolpay_ref'] === -1 && preg_match('/(schoolpay|sp_ref)/', $norm)) {
            $map['schoolpay_ref'] = $idx;
        } elseif ($map['payment_code'] === -1 && preg_match('/(payment_code|pay_code|student_code|lin|student_ref|account|narration)/', $norm)) {
            $map['payment_code'] = $idx;
        } elseif ($map['amount'] === -1 && preg_match('/(amount|credit|paid|deposit|value)/', $norm)) {
            $map['amount'] = $idx;
        } elseif ($map['paid_at'] === -1 && preg_match('/(date|paid_at|time|timestamp|value_date)/', $norm)) {
            $map['paid_at'] = $idx;
        } elseif ($map['channel'] === -1 && preg_match('/(channel|narration|description|details|remarks)/', $norm)) {
            $map['channel'] = $idx;
        }
    }
    return $map;
}

/**
 * Preview a FlexiPay or Centenary CSV before saving.
 * Checks required mappings, amount/date validity, SchoolPay dedupe, and student matching.
 */
function fees_preview_csv($connection, array $parsedCsv, string $provider, array $mapping): array
{
    fees_ensure_schema($connection);
    $pdo = fees_pdo($connection);
    $provider = strtolower(trim($provider));
    if (!in_array($provider, ['flexipay', 'centenary'], true)) {
        return ['ok' => false, 'error' => 'Unsupported CSV provider. Choose flexipay or centenary.'];
    }

    $reqCols = ['receipt_no', 'amount', 'paid_at'];
    foreach ($reqCols as $req) {
        if (!isset($mapping[$req]) || (int)$mapping[$req] < 0) {
            return ['ok' => false, 'error' => "Column mapping is required for '{$req}'."];
        }
    }

    $headerCount = count($parsedCsv['headers'] ?? []);
    $seenReceipts = [];
    $previewRows = [];
    $summary = [
        'total' => 0,
        'matched' => 0,
        'unmatched' => 0,
        'skip_schoolpay' => 0,
        'duplicate_existing' => 0,
        'duplicate_in_csv' => 0,
        'invalid' => 0,
    ];

    $existStmt = $pdo->prepare("SELECT id FROM fee_payments WHERE provider = ? AND receipt_no = ? LIMIT 1");

    foreach ($parsedCsv['rows'] as $entry) {
        $summary['total']++;
        $line = (int)$entry['line'];
        $cells = $entry['cells'];

        if (count($cells) < $headerCount) {
            $summary['invalid']++;
            $previewRows[] = ['line' => $line, 'action' => 'INVALID', 'reason' => 'Row has fewer columns than header.', 'raw' => $cells];
            continue;
        }

        $getCell = fn(string $key): string => (isset($mapping[$key]) && (int)$mapping[$key] >= 0 && isset($cells[(int)$mapping[$key]]))
            ? trim((string)$cells[(int)$mapping[$key]])
            : '';

        $receiptNo = $getCell('receipt_no');
        $paymentCode = $getCell('payment_code');
        $rawAmount = str_replace([',', ' ', 'UGX', 'ugx'], '', $getCell('amount'));
        $rawDate = $getCell('paid_at');
        $channel = $getCell('channel');
        $schoolpayRef = $getCell('schoolpay_ref');

        if ($receiptNo === '') {
            $summary['invalid']++;
            $previewRows[] = ['line' => $line, 'action' => 'INVALID', 'reason' => 'Missing transaction/receipt ID.', 'raw' => $cells];
            continue;
        }
        if (!is_numeric($rawAmount) || (float)$rawAmount <= 0) {
            $summary['invalid']++;
            $previewRows[] = ['line' => $line, 'action' => 'INVALID', 'reason' => 'Amount must be a positive number.', 'receipt_no' => $receiptNo, 'raw' => $cells];
            continue;
        }
        $ts = strtotime($rawDate);
        if ($rawDate === '' || $ts === false) {
            $summary['invalid']++;
            $previewRows[] = ['line' => $line, 'action' => 'INVALID', 'reason' => 'Invalid payment date.', 'receipt_no' => $receiptNo, 'raw' => $cells];
            continue;
        }
        $paidAt = date('Y-m-d H:i:s', $ts);
        $amount = (float)$rawAmount;

        if (isset($seenReceipts[$receiptNo])) {
            $summary['duplicate_in_csv']++;
            $previewRows[] = ['line' => $line, 'action' => 'DUPLICATE_IN_CSV', 'reason' => 'Repeated transaction ID in CSV.', 'receipt_no' => $receiptNo, 'amount' => $amount, 'paid_at' => $paidAt];
            continue;
        }
        $seenReceipts[$receiptNo] = true;

        if (fees_is_schoolpay_duplicate($pdo, $provider, $receiptNo, $schoolpayRef)) {
            $summary['skip_schoolpay']++;
            $previewRows[] = ['line' => $line, 'action' => 'SKIP_SCHOOLPAY', 'reason' => 'Already recorded via SchoolPay.', 'receipt_no' => $receiptNo, 'payment_code' => $paymentCode, 'amount' => $amount, 'paid_at' => $paidAt];
            continue;
        }

        $existStmt->execute([$provider, $receiptNo]);
        if ($existStmt->fetchColumn()) {
            $summary['duplicate_existing']++;
            $previewRows[] = ['line' => $line, 'action' => 'DUPLICATE_EXISTING', 'reason' => 'Already imported for this provider.', 'receipt_no' => $receiptNo, 'payment_code' => $paymentCode, 'amount' => $amount, 'paid_at' => $paidAt];
            continue;
        }

        $student = fees_find_student($connection, $paymentCode);
        if ($student) {
            $summary['matched']++;
            $action = 'MATCHED';
            $reason = $student['full_name'] . ' (' . $student['class_level'] . ')';
        } else {
            $summary['unmatched']++;
            $action = 'UNMATCHED';
            $reason = 'No matching student; will be queued for admin resolution.';
        }

        $previewRows[] = [
            'line' => $line,
            'action' => $action,
            'reason' => $reason,
            'receipt_no' => $receiptNo,
            'payment_code' => $paymentCode !== '' ? $paymentCode : 'UNSPECIFIED',
            'amount' => $amount,
            'paid_at' => $paidAt,
            'channel' => $channel,
            'schoolpay_ref' => $schoolpayRef,
            'bank' => $provider === 'centenary' ? 'CENTENARY' : 'FLEXIPAY',
        ];
    }

    return ['ok' => true, 'provider' => $provider, 'summary' => $summary, 'rows' => $previewRows];
}

/**
 * Commit validated preview rows into fee_payments via fees_save_payment().
 */
function fees_commit_csv_rows($connection, string $provider, array $previewRows): array
{
    $saved = 0;
    $unmatched = 0;
    $skipped = 0;

    foreach ($previewRows as $r) {
        if (!in_array($r['action'] ?? '', ['MATCHED', 'UNMATCHED'], true)) {
            $skipped++;
            continue;
        }
        $res = fees_save_payment($connection, [
            'receipt_no' => $r['receipt_no'],
            'payment_code' => $r['payment_code'],
            'amount' => $r['amount'],
            'status' => 'Completed',
            'bank' => $r['bank'] ?? strtoupper($provider),
            'channel' => $r['channel'] ?? strtoupper($provider) . '_CSV',
            'schoolpay_ref' => $r['schoolpay_ref'] ?? '',
            'paid_at' => $r['paid_at'],
        ], 'SCHOOL_FEES', $provider);

        if (!empty($res['ok']) && ($res['action'] ?? '') === 'inserted') {
            $saved++;
            if (($res['resolution_status'] ?? '') === 'UNMATCHED') {
                $unmatched++;
            }
        } else {
            $skipped++;
        }
    }

    return ['saved' => $saved, 'unmatched' => $unmatched, 'skipped' => $skipped];
}


