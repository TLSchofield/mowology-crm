<?php
/**
 * Android/iPhone/web: "Snap an invoice" — Penny reads an invoice the owner already has and proposes what she learned. JWT.
 *
 * POST /api/expenses/invoice-learn   multipart: pages[] (1-6 JPEG/PNG/PDF), client_key (idempotency; the phone's own id for this invoice)
 *      -> {success, batch:{id,status,rows[],notes,...}}   (reads synchronously: 10-40 s; the phone times out at 90 s and retries with the same client_key)
 * GET  /api/expenses/invoice-learn?id=N  -> one batch;  GET (no id) -> {batches:[...]} still waiting for this user's review
 * POST /api/expenses/invoice-learn   action=confirm id=N keep=[{id,name?,price?,unit?}] (form or JSON body) -> writes only the kept services
 * POST /api/expenses/invoice-learn   action=discard id=N
 * Auth: Bearer JWT (phones) or the CRM web session + csrf_token on POST (web page); billing.edit (the same key as Add > Service) or admin. Reference data only: no invoice, payment or income is ever created.
 */
declare(strict_types=1);

if (!defined('APP_ROOT')) {
    $__dir = __DIR__;
    for ($__i = 0; $__i < 5; $__i++) {
        $__dir = dirname($__dir);
        if (is_file($__dir . '/app/Core/paths.php')) {
            require_once $__dir . '/app/Core/paths.php';
            break;
        }
    }
    unset($__dir, $__i);
}

header('Content-Type: application/json');
header('Cache-Control: no-store');

try {
    require_once APP_ROOT . '/Core/Auth/JwtAuth.php';
    require_once APP_ROOT . '/Core/ApiResponse.php';
    require_once PUBLIC_ROOT . '/loginAuth/auth.php';
    require_once CRM_INCLUDES . '/functions.php';
    require_once APP_ROOT . '/Modules/Expenses/Services/InvoiceLearnService.php';

    // Two ways in, same permission: Bearer JWT (the phones, no csrf) or the CRM web session (the "From your invoices" page, csrf on POST).
    $viaJwt = extractBearerToken() !== '';
    if ($viaJwt) {
        $jwtUser = requireJwt();
        $uid = (int)$jwtUser['id'];
        $allowed = InvoiceLearnService::mayUse((string)($jwtUser['role'] ?? ''), jwtUserHasPermission($jwtUser, 'billing.edit'));
    } else {
        $sessionUser = isLoggedIn() ? getCurrentUser() : null;
        if (!$sessionUser) {
            http_response_code(401);
            echo json_encode(['success' => false, 'error' => 'Please sign in again.', 'code' => 'signed_out']);
            exit;
        }
        $uid = (int)$sessionUser['id'];
        $allowed = InvoiceLearnService::mayUse((string)($sessionUser['role'] ?? ''), userHasPermission('billing.edit'));
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
            $token = (string)($_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
            if (!verifyCSRFToken($token)) {
                http_response_code(403);
                echo json_encode(['success' => false, 'error' => 'Your session expired. Reload the page and try again.']);
                exit;
            }
        }
        // A read takes up to 40 s: let go of the session lock so the owner's other tabs keep working.
        session_write_close();
    }
    if (!$allowed) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Office accounts only.']);
        exit;
    }
    $svc = new InvoiceLearnService(getDB());
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

    if ($method === 'GET') {
        if (!$svc->ready()) { echo json_encode(['success' => true, 'batches' => []]); exit; }
        if (isset($_GET['id'])) {
            $b = $svc->view($uid, (int)$_GET['id']);
            if (!$b) { http_response_code(404); echo json_encode(['success' => false, 'error' => 'Not found.']); exit; }
            echo json_encode(['success' => true, 'batch' => $b]);
        } else {
            echo json_encode(['success' => true, 'batches' => $svc->open($uid)]);
        }
        exit;
    }
    if ($method !== 'POST') { http_response_code(405); echo json_encode(['success' => false, 'error' => 'GET or POST']); exit; }

    // Form fields (the upload) or a JSON body (confirm / discard from the Android app).
    $in = $_POST;
    if (!$in && stripos((string)($_SERVER['CONTENT_TYPE'] ?? ''), 'json') !== false) {
        $j = json_decode((string)file_get_contents('php://input'), true);
        if (is_array($j)) $in = $j;
    }
    $action = (string)($in['action'] ?? 'upload');
    if ($action === 'confirm') {
        $keep = $in['keep'] ?? [];
        if (is_string($keep)) $keep = json_decode($keep, true);
        $r = $svc->confirm($uid, (int)($in['id'] ?? 0), is_array($keep) ? $keep : [], $uid);
        if (!empty($r['http_code'])) http_response_code((int)$r['http_code']);
        echo json_encode($r);
        exit;
    }
    if ($action === 'discard') {
        echo json_encode(['success' => $svc->discard($uid, (int)($in['id'] ?? 0))]);
        exit;
    }
    $files = [];
    $pages = $_FILES['pages'] ?? null;
    if ($pages && is_array($pages['name'] ?? null)) {
        foreach ($pages['name'] as $i => $n) {
            $files[] = ['name' => $n, 'tmp_name' => $pages['tmp_name'][$i], 'size' => $pages['size'][$i], 'error' => $pages['error'][$i]];
        }
    } elseif ($pages) {
        $files[] = $pages;
    }
    $r = $svc->submit($uid, (string)($in['client_key'] ?? ''), $files);
    if (!empty($r['http_code'])) http_response_code((int)$r['http_code']);
    echo json_encode($r);
} catch (Throwable $e) {
    error_log('invoice-learn: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Invoice reading failed: ' . ApiResponse::message($e, 'invoice-learn')]);
}
