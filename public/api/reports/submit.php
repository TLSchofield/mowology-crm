<?php
declare(strict_types=1);

/**
 * POST /api/reports/submit — a problem or crash report sent from inside the app.
 *
 * Auth: Bearer JWT only (both apps use it); a session cookie is refused, so there is no CSRF surface here.
 * Body (JSON, max 64 KB): { report_id (app's uuid), platform: android|ios, kind: crash|problem, screen?, app_version?,
 *   build?, note? (2000), breadcrumbs? (last 40 lines, 8 KB), stack? (16 KB), device_model?, os_version? }
 * Response: 200 {success, duplicate}  400 {error}  401  405  413  429 {error:'rate_limited'} (+ Retry-After)  500.
 * The app queues offline: keep the report and resend the same report_id after a 429, 5xx or no answer; a 200 means stored once.
 * Report text is untrusted data: scrubbed and capped by AppReportService, never executed. Logic: app/Modules/AppReports.
 */

if (!defined('APP_ROOT')) {
    $__dir = __DIR__;
    for ($__i = 0; $__i < 6; $__i++) {
        $__dir = dirname($__dir);
        if (is_file($__dir . '/app/Core/paths.php')) { require_once $__dir . '/app/Core/paths.php'; break; }
    }
    unset($__dir, $__i);
}

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

try {
    require_once APP_ROOT . '/Core/config.php';
    require_once APP_ROOT . '/Core/Auth/JwtAuth.php';
    require_once APP_ROOT . '/Modules/AppReports/Services/AppReportService.php';

    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        http_response_code(405);
        header('Allow: POST');
        echo json_encode(['success' => false, 'error' => 'POST required']);
        exit;
    }
    $jwtUser = requireJwt();   // exits 401 (or 503 when the database cannot be asked) with JSON
    $userId = (int)($jwtUser['id'] ?? 0);

    $raw = (string)file_get_contents('php://input', false, null, 0, 65537);
    if (strlen($raw) > 65536) {
        http_response_code(413);
        echo json_encode(['success' => false, 'error' => 'Report over 64 KB']);
        exit;
    }
    $input = json_decode($raw, true);
    if (!is_array($input)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'JSON body required']);
        exit;
    }

    $result = (new AppReportService(getDB()))->submit((Tenant::isDefault() ? 'mowology' : Tenant::key()), $userId, $input, gmdate('Y-m-d H:i:s'));
    if (!$result['ok']) {
        http_response_code((int)$result['http']);
        if ((int)$result['http'] === 429) header('Retry-After: 3600');
        echo json_encode(['success' => false, 'error' => $result['error']]);
        exit;
    }
    echo json_encode(['success' => true, 'duplicate' => (bool)$result['duplicate']]);
} catch (Throwable $e) {
    error_log('reports/submit: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Could not store the report']);
}
