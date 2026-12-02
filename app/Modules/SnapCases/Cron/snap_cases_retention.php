<?php
/**
 * Snap recorder retention — deletes snap_cases rows received more than 180 days ago, for the business this process runs as.
 * Daily at 3:30 AM, once per business (registered in BusinessCrons). CLI only: this deletes data, so there is no web mode.
 *
 * cPanel cron (original business): 30 3 * * * /usr/local/bin/php /home/mowology/public_html/app/Modules/SnapCases/Cron/snap_cases_retention.php
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "CLI only\n";
    exit;
}

$__dir = __DIR__;
for ($__i = 0; $__i < 7; $__i++) {
    if (is_file($__dir . '/app/Core/paths.php')) {
        require_once $__dir . '/app/Core/paths.php';
        break;
    }
    $__dir = dirname($__dir);
}
unset($__dir, $__i);

require_once APP_ROOT . '/Core/config.php';
require_once APP_ROOT . '/Modules/SnapCases/Services/SnapCaseService.php';
// recordCronRun() lives here; the CLI bootstrap (config.php only) doesn't load it.
require_once APP_ROOT . '/Services/CrmFunctions.php';

$cronStart = microtime(true);
$logRun = static function (string $status, string $summary, ?string $error = null) use ($cronStart): void {
    if (!function_exists('recordCronRun')) return;
    try {
        recordCronRun('snap_cases_retention', $status, $summary, (int)round((microtime(true) - $cronStart) * 1000), $error, false);
    } catch (\Throwable $e) {
        error_log('snap_cases_retention: could not record the run — ' . $e->getMessage());
    }
};

try {
    $deleted = (new SnapCaseService(getDB()))->purge(gmdate('Y-m-d H:i:s'));
    $logRun('success', sprintf('Deleted %d snap_cases rows older than %d days', $deleted, SnapCaseService::RETENTION_DAYS));
    echo "snap_cases_retention: deleted {$deleted} rows\n";
} catch (\Throwable $e) {
    // A business that has not received the table yet (the updater has not reached 1471) is not an error worth paging on.
    if (stripos($e->getMessage(), 'snap_cases') !== false && stripos($e->getMessage(), "doesn't exist") !== false) {
        $logRun('success', 'snap_cases table not there yet on this business: nothing to delete');
        echo "snap_cases_retention: table not there yet\n";
        exit(0);
    }
    $logRun('error', 'Snap case purge failed', $e->getMessage());
    fwrite(STDERR, 'snap_cases_retention error: ' . $e->getMessage() . "\n");
    exit(1);
}
