<?php
/**
 * Money actions on one invoice, for the phone: /api/invoices/invoice-money-mobile (2026-11-29).
 *
 * Plan and rules: docs/plans/money-actions-server-2026-11-29.md. ONLINE ONLY: nothing here is queued offline, and the phone must
 * not show an invoice as paid or chased until this answers success.
 *
 * GET  ?mode=invoice&invoice_id=N
 *      → { success, invoice:{id,number,status,total,amount_paid,balance_due,due_date},
 *          reminder:{can_send, hold:{code,message,soft}|null, recipients:[{name,email,will_get_pdf}], last_sent_at, last_sent_kind,
 *                    next_allowed_at, rate_limited},
 *          payment:{can_record, hold:{code,message}|null, deposit_hint:{date,amount}|null, methods:['cash','cheque','e_transfer']},
 *          payments:[{id,date,amount,method,reference}] }
 * POST {mode:'reminder_send', invoice_id, client_request_id, confirm_hold?:bool, include_sms?:bool}
 *      → { success, sent:{emails:[{to,name,pdf}], sms}, last_sent_at, next_allowed_at }
 *      refusals: not_found 404 · already_paid / not_payable / payment_on_the_way / only_ap_inbox 409 · no_recipient 422 ·
 *                held 409 (a timing hold: repeat with confirm_hold:true to send anyway) · too_soon / rate_limited 429 ·
 *                delivery_failed / pdf_unavailable 502 (nothing went out) · unconfirmed 409 (a lost answer: check last_sent_at)
 * POST {mode:'payment_record', invoice_id, amount, method:'cash'|'cheque'|'e_transfer', payment_date?:'YYYY-MM-DD', reference?, notes?,
 *       client_request_id}
 *      → { success, payment:{allocation_id,amount,method,date,reference}, invoice:{..., fully_paid} }
 *      refusals: bad_amount / bad_method / bad_date / bad_reference / bad_notes / over_balance / closed_period 422 · not_found 404 ·
 *                already_paid / not_payable / deposit_may_match / duplicate_recent 409 · request_id_required 400
 *
 * Authorization: Bearer <jwt>; admin or manager role AND the billing.edit permission (the key the desktop recorder needs); the
 * server enforces it. client_request_id → IdempotencyGuard (the same Idempotency-Key replay the other phone write endpoints use):
 * a retry after a lost answer replays the stored success, or answers unconfirmed; it never sends or records a second time.
 * ?mode=, never ?action= (the /api/ router appends its own).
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
header('X-Content-Type-Options: nosniff');

/** Send a service answer: its status becomes the HTTP status, and the body carries no internal fields. */
function imm_answer(array $r): void
{
    $status = (int)($r['status'] ?? 200);
    unset($r['status']);
    http_response_code($status > 0 ? $status : 200);
    echo json_encode($r);
    exit;
}

function imm_error(int $status, string $code, string $message): void
{
    imm_answer(['success' => false, 'status' => $status, 'code' => $code, 'error' => $message]);
}

try {
    require_once APP_ROOT . '/Core/Auth/JwtAuth.php';
    require_once PUBLIC_ROOT . '/loginAuth/auth.php';
    require_once APP_ROOT . '/Core/IdempotencyGuard.php';
    require_once CRM_INCLUDES . '/functions.php';
    require_once CRM_INCLUDES . '/messaging.php';
    require_once APP_ROOT . '/Modules/Invoices/Services/InvoiceRouting.php';
    require_once APP_ROOT . '/Modules/Invoices/Services/InvoiceReminderNowService.php';
    require_once APP_ROOT . '/Modules/Invoices/Services/InvoicePaymentRecordService.php';

    $jwtUser = requireJwt();
    $userId  = (int)$jwtUser['id'];
    if (!jwtIsAdmin((string)$jwtUser['role']) || !jwtUserHasPermission($jwtUser, 'billing.edit')) {
        imm_error(403, 'forbidden', 'Only the office can do this from the app.');
    }

    $db = getDB();
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

    if ($method === 'GET') {
        if ((string)($_GET['mode'] ?? '') !== 'invoice') imm_error(400, 'unknown_mode', 'Unknown request.');
        $invoiceId = (int)($_GET['invoice_id'] ?? 0);
        $pay = (new InvoicePaymentRecordService($db))->summary($invoiceId);
        if ($pay['invoice'] === null) imm_error(404, 'not_found', 'That invoice was not found.');
        $rem = (new InvoiceReminderNowService($db))->preview($invoiceId, $userId);
        echo json_encode([
            'success'  => true,
            'invoice'  => $pay['invoice'],
            'reminder' => $rem,
            'payment'  => ['can_record' => $pay['can_record'], 'hold' => $pay['hold'], 'deposit_hint' => $pay['deposit_hint'], 'methods' => $pay['methods']],
            'payments' => $pay['payments'],
        ]);
        exit;
    }
    if ($method !== 'POST') imm_error(405, 'method_not_allowed', 'Method not allowed.');

    $input = json_decode((string)file_get_contents('php://input'), true);
    if (!is_array($input)) $input = [];
    $mode = (string)($input['mode'] ?? '');
    if (!in_array($mode, ['reminder_send', 'payment_record'], true)) imm_error(400, 'unknown_mode', 'Unknown request.');

    // The body's client_request_id is this request's idempotency key (the header wins when the app sends one).
    $requestId = trim((string)($input['client_request_id'] ?? ''));
    if (IdempotencyGuard::normaliseKey($requestId) === null && IdempotencyGuard::normaliseKey($_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? null) === null) {
        imm_error(400, 'request_id_required', 'This needs a request id so a retry can never send or record twice.');
    }
    if (empty($_SERVER['HTTP_IDEMPOTENCY_KEY']) && $requestId !== '') $_SERVER['HTTP_IDEMPOTENCY_KEY'] = $requestId;
    IdempotencyGuard::begin($db, $userId, 'invoice-money-mobile', $mode, ['reminder_send', 'payment_record']);

    if ($mode === 'reminder_send') {
        imm_answer((new InvoiceReminderNowService($db))->send(
            (int)($input['invoice_id'] ?? 0), $userId,
            filter_var($input['confirm_hold'] ?? false, FILTER_VALIDATE_BOOLEAN),
            filter_var($input['include_sms'] ?? false, FILTER_VALIDATE_BOOLEAN)
        ));
    }
    imm_answer((new InvoicePaymentRecordService($db))->record($input, $userId));
} catch (Throwable $e) {
    error_log('invoices/invoice-money-mobile API error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'code' => 'server_error', 'error' => 'Server error. Please try again.']);
}
