<?php
declare(strict_types=1);

/**
 * app/Modules/Money/Api/overview.php — the phone's Money tab (read-only).
 *
 * GET /api/money/overview[?mode=all|sales|owed|invoices|expenses|gst|export]
 *
 * JWT (phone) or signed-in web session. Owner/manager only, by permission keys (ledger.view AND billing.edit),
 * never by role name. Crew and the confined accountant login get 403.
 * Logic: app/Modules/Money/Services/MoneyOverviewService.php. Response shape: docs/money-overview-api.md.
 */

if (!defined('APP_ROOT')) {
    $__dir = __DIR__;
    for ($__i = 0; $__i < 6; $__i++) {
        $__dir = dirname($__dir);
        if (is_file($__dir . '/app/Core/paths.php')) {
            require_once $__dir . '/app/Core/paths.php';
            break;
        }
    }
    unset($__dir, $__i);
}

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');
ini_set('serialize_precision', '-1');   // 30838.21, not 30838.209999999999

require_once PUBLIC_ROOT . '/loginAuth/auth.php';
require_once APP_ROOT . '/Core/Auth/JwtAuth.php';
require_once APP_ROOT . '/Modules/Money/Services/MoneyOverviewService.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Method not allowed']);
    exit;
}

$user = requireLoginOrJwt();
if (session_status() === PHP_SESSION_ACTIVE) session_write_close();

$perms = [];
if (($user['role'] ?? '') === 'admin') {
    $perms = ['*'];
} else {
    $perms = function_exists('getUserPermissions') ? getUserPermissions((int)($user['id'] ?? 0)) : [];
}

if (!MoneyOverviewService::mayView($perms)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Not allowed']);
    exit;
}

try {
    $svc = new MoneyOverviewService(getDB());
    $data = $svc->overview($perms, (string)($_GET['mode'] ?? 'all'));
    echo json_encode(['success' => true] + $data);
} catch (Throwable $e) {
    error_log('money/overview: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Could not load the Money overview']);
}
