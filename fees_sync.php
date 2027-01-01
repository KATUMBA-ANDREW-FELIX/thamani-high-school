<?php
/**
 * Scheduled SchoolPay Sync (CLI / Cron only).
 * Example cron (every 15 minutes):
 *   0,15,30,45 * * * * /path/to/php /path/to/fees_sync.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden: CLI only.');
}

require_once __DIR__ . '/fees_lib.php';

try {
    $res = fees_run_scheduled_sync($GLOBALS['conn']);
    echo "OK chunks={$res['chunks']} inserted={$res['inserted']} updated={$res['updated']} unmatched={$res['unmatched']} synced_to={$res['synced_to']}\n";
} catch (Throwable $e) {
    fwrite(STDERR, "SYNC ERROR: " . $e->getMessage() . "\n");
    exit(1);
}
