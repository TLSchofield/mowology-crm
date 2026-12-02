<?php
declare(strict_types=1);

/**
 * POST /api/snaps/submit — a batch of snap-recorder records (numbers only) from the receipt camera.
 *
 * Auth: Bearer JWT only (both apps use it); a session cookie is refused, so there is no CSRF surface here.
 * Body (JSON, max 128 KB): { "records": [ {record}, ... up to 50 ] }. A record holds numbers, true/false and fixed words
 * only (see SnapCaseService::allowedKeys and its constants); an unknown key, a word not in the list, a string over 40
 * characters or a number out of range rejects THAT record. Required per record: record_id (the app's uuid, 8-40 of
 * A-Z a-z 0-9 -), platform (android|ios), shot_kind (auto|shutter|take_anyway|shadow_would), occurred_at_ms (the phone's
 * clock, epoch milliseconds). Everything else is optional.
 * Response: 200 {success:true, results:[{record_id, status, error?}...]} in input order, status:
 *   stored | duplicate        -> done: delete it from the queue (a resend of a stored record is duplicate = success)
 *   rejected (+error code)    -> can never be stored: drop it, resending repeats the refusal
 *   rate_limited              -> only in a 429 answer: keep it and send it again later
 *   400 {error} bad batch (not a list, empty, over 50)  401  405  413  429 (+ Retry-After, results as above)  500.
 * No answer, a 5xx or a 429: keep the records and resend with the same record ids.
 * Logic: app/Modules/SnapCases/Services/SnapCaseService.php.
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
    require_once APP_ROOT . '/Modules/SnapCases/Services/SnapCaseService.php';

    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        http_response_code(405);
        header('Allow: POST');
        echo json_encode(['success' => false, 'error' => 'POST required']);
        exit;
    }
    $jwtUser = requireJwt();   // exits 401 (or 503 when the database cannot be asked) with JSON
    $userId = (int)($jwtUser['id'] ?? 0);

    $limit = 128 * 1024;
    $raw = (string)file_get_contents('php://input', false, null, 0, $limit + 1);
    if (strlen($raw) > $limit) {
        http_response_code(413);
        echo json_encode(['success' => false, 'error' => 'Batch over 128 KB']);
        exit;
    }
    $input = json_decode($raw, true);
    if (!is_array($input) || !isset($input['records'])) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'JSON body with records required']);
        exit;
    }

    $result = (new SnapCaseService(getDB()))->submitBatch((Tenant::isDefault() ? 'mowology' : Tenant::key()), $userId, $input['records'], gmdate('Y-m-d H:i:s'));
    if (!$result['ok']) {
        http_response_code((int)$result['http']);
        if ((int)$result['http'] === 429) header('Retry-After: 60');
        echo json_encode(['success' => false, 'error' => $result['error']]);
        exit;
    }
    if ((int)$result['http'] === 429) {
        http_response_code(429);
        header('Retry-After: 3600');
    }
    echo json_encode(['success' => (int)$result['http'] === 200, 'results' => $result['results']]);
} catch (Throwable $e) {
    error_log('snaps/submit: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Could not store the records']);
}
