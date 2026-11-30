<?php
/**
 * iOS Expense Save API — JWT-authenticated
 *
 * POST JSON: expense fields from the iOS review form.
 * No CSRF token required — JWT Bearer is the auth mechanism.
 *
 * Returns: { success: true, expense_id: N }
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

/**
 * The account owner's one-step filing, for a receipt that is already saved. Never throws.
 * Returns status (as the database holds it now), self_filed, reason (the ReceiptSelfFiling code, 'gate_refused', 'not_yours', 'error',
 * or null when the phone did not ask) and approver_name (the account owner's first name when someone else will check it).
 */
function selfFileReceipt(PDO $db, int $userId, array $jwtUser, array $input, int $expenseId): array
{
    $out   = ['status' => null, 'self_filed' => false, 'reason' => null, 'approver_name' => null];
    $asked = array_key_exists('file_own', $input);
    $lockName = null;
    try {
        require_once APP_ROOT . '/Modules/Expenses/Services/AccountOwner.php';
        require_once APP_ROOT . '/Modules/Expenses/Services/ReceiptSelfFiling.php';
        require_once APP_ROOT . '/Modules/Expenses/Services/ExpenseApprovalService.php';
        require_once APP_ROOT . '/Modules/Expenses/Services/ClosedBooks.php';

        $read = function () use ($db, $expenseId): array {
            $st = $db->prepare("SELECT status, payment_method, expense_date, created_by, approved_by FROM expenses WHERE id = ?");
            $st->execute([$expenseId]);
            return $st->fetch(PDO::FETCH_ASSOC) ?: [];
        };
        $row     = $read();
        $fileOwn = ($input['file_own'] ?? false) === true;   // a real JSON boolean only: not 1, not "true"

        if ($asked && $fileOwn && (int)($row['created_by'] ?? 0) === $userId) {
            // Two requests for the same photo at once (a double replay) must not both approve: one waits here, then sees "approved".
            $lockName = 'mw_self_file_' . $expenseId;
            $got = $db->prepare('SELECT GET_LOCK(?, 5)');
            $got->execute([$lockName]);
            if ((int)$got->fetchColumn() !== 1) {
                $lockName = null;
                $out['reason'] = 'busy';
                $row = [];
            } else {
                $row = $read();
            }
        }
        if ($asked && $fileOwn && $row !== [] && (int)($row['created_by'] ?? 0) === $userId) {
            if (($row['status'] ?? '') === 'approved' && (int)($row['approved_by'] ?? 0) === $userId) {
                // The first request got through and only its answer was lost: nothing to do, say so.
                $out['self_filed'] = true;
                $out['reason']     = 'ok';
            } else {
                $ownFlag = $db->prepare("SELECT can_approve_own_expenses FROM users WHERE id = ?");
                $ownFlag->execute([$userId]);
                $decision = ReceiptSelfFiling::decide([
                    'requested'              => true,
                    'saved_status'           => (string)($row['status'] ?? ''),
                    'has_approve_permission' => jwtUserHasPermission($jwtUser, 'expenses.approve'),
                    'is_account_owner'       => AccountOwner::userId($db) === $userId,
                    'approve_own_flag'       => (bool)$ownFlag->fetchColumn(),
                    // The gate's own check: a word it would refuse at approval counts as "no payment chosen" here, so the answer is honest.
                    'payment_method'         => ExpenseGate::paymentMethodProblem($row['payment_method'] ?? '') === null ? (string)($row['payment_method'] ?? '') : '',
                    'closed_period'          => ClosedBooks::isClosed(ClosedBooks::before($db), (string)($row['expense_date'] ?? '')),
                ]);
                $out['reason'] = $decision['reason'];
                if ($decision['file']) {
                    try {
                        // The audited approval path, not a second one: gate checks, audit row (source "self_file" = approved by the
                        // person who submitted it) and learning all run as for a desk approval. Posting stays with the nightly sync.
                        (new ExpenseApprovalService($db))->approve($expenseId, ['id' => $userId], ['source' => 'self_file', 'owner_self_file' => true]);
                        $out['self_filed'] = true;
                    } catch (Throwable $e) {
                        // The approval may have committed and a later hook (duplicates, learning...) thrown: the database is the truth.
                        $now = $read();
                        if (($now['status'] ?? '') === 'approved' && (int)($now['approved_by'] ?? 0) === $userId) {
                            $out['self_filed'] = true;
                            $out['reason']     = 'ok';
                        } else {
                            $out['reason'] = 'gate_refused';
                        }
                        error_log('expense-save self-file: approve threw for expense ' . $expenseId . ': ' . $e->getMessage());
                    }
                }
            }
        } elseif ($asked) {
            $out['reason'] = $fileOwn ? 'not_yours' : 'not_requested';
        }

        if (!$out['self_filed']) {
            // Who will check it, for the phone's words ("Sent to Sam to approve"): the account owner when that is someone else.
            $ownerId              = AccountOwner::userId($db);
            $out['approver_name'] = ($ownerId > 0 && $ownerId !== $userId) ? AccountOwner::firstName($db, $ownerId) : null;
        }
        $out['status'] = ($read()['status'] ?? null);
    } catch (Throwable $e) {
        $out['self_filed'] = false;
        $out['reason']     = $asked ? 'error' : null;
        error_log('expense-save self-file block failed for expense ' . $expenseId . ': ' . $e->getMessage());
    } finally {
        if ($lockName !== null) {
            try {
                $rel = $db->prepare('SELECT RELEASE_LOCK(?)');
                $rel->execute([$lockName]);
                $rel->fetchColumn();
            } catch (Throwable $e) { /* the lock goes with the connection anyway */ }
        }
    }
    return $out;
}

try {
    require_once APP_ROOT . '/Core/Auth/JwtAuth.php';
    require_once APP_ROOT . '/Core/ApiResponse.php'; // generic errors to the user, details to the log
    require_once PUBLIC_ROOT . '/loginAuth/auth.php';
    require_once CRM_INCLUDES . '/functions.php';
    require_once APP_ROOT . '/Modules/Expenses/Services/ExpenseService.php';

    $jwtUser = requireJwt();
    $userId  = (int)$jwtUser['id'];

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        echo json_encode(['success' => false, 'error' => 'POST required']);
        exit;
    }

    // Same gate as expense-update and receipt-capture (Codex nightly 2026-11-13).
    if (!jwtUserHasPermission($jwtUser, 'expenses.edit')) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Permission denied: expenses.edit required']);
        exit;
    }

    $input = json_decode(file_get_contents('php://input'), true);
    // A refusal is a 4xx, never a 200: the phone's queue reads a 200 with no expense_id as "try later" for ever.
    if (!is_array($input)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'JSON body required']);
        exit;
    }

    $expenseDate = $input['expense_date'] ?? date('Y-m-d');
    $total       = (float)($input['total'] ?? 0);

    // Mobile submits for desktop review: only draft / pending_approval are accepted here.
    // approved / rejected / forwarded require the audited ExpenseApprovalService paths.
    $requestedStatus = (string)($input['status'] ?? 'pending_approval');
    $status = in_array($requestedStatus, ['draft', 'pending_approval'], true) ? $requestedStatus : 'pending_approval';

    if ($total <= 0 && empty($input['description'])) {
        http_response_code(422);
        echo json_encode(['success' => false, 'error' => 'Total amount or description is required']);
        exit;
    }

    // One photo, one expense (see ExpenseCreateGuard): a repeat of this save answers with
    // the expense already made from the photo instead of inserting another.
    require_once APP_ROOT . '/Modules/Expenses/Services/ExpenseCreateGuard.php';
    $createGuard  = new ExpenseCreateGuard(getDB());
    $guardMediaId = !empty($input['receipt_media_id']) ? (int)$input['receipt_media_id'] : null;
    // Only a photo this user may see (Codex review 2026-10-14).
    if ($guardMediaId && !ExpenseService::userMayUseReceiptMedia(getDB(), $guardMediaId, $userId,
            ExpenseService::isOffice((string)($jwtUser['role'] ?? ''), jwtUserHasPermission($jwtUser, 'expenses.approve')))) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'That receipt photo isn\'t yours to attach']);
        exit;
    }
    $existingId   = $createGuard->claim($guardMediaId);
    if ($existingId !== null) {
        // A replay (the offline queue, a lost answer): the receipt exists. If the person asked for one-step filing, finish it or say
        // what the server really holds, so the phone never words "waiting" for a receipt that was approved (Codex review 2026-11-29).
        $replay = selfFileReceipt(getDB(), $userId, $jwtUser, $input, $existingId);
        echo json_encode(ExpenseCreateGuard::existingResponse($existingId) + [
            'status' => $replay['status'], 'self_filed' => $replay['self_filed'],
            'self_file_reason' => $replay['reason'], 'approver_name' => $replay['approver_name'],
        ]);
        exit;
    }

    $anomalyFlags = '';
    $anomalyScore = 0;
    try {
        require_once APP_ROOT . '/Services/Receipts/AnomalyDetector.php';
        $anomalyData   = array_merge($input, ['total' => $total, 'expense_date' => $expenseDate, 'created_by' => $userId]);
        $anomalyResult = detectAnomalies($anomalyData, getDB());
        $anomalyFlags  = $anomalyResult['flags'] ?? '';
        $anomalyScore  = $anomalyResult['score'] ?? 0;
    } catch (Throwable $e) {
        error_log('Anomaly detection error: ' . $e->getMessage());
    }

    $db = getDB();
    // Through the expense gate (migration 1233): the insert, its line items, the printed
    // facts, the duplicate check, the capture baseline + line-item lessons (when OCR'd),
    // line prices and the audit row — the same door as the desktop save.
    require_once APP_ROOT . '/Modules/Expenses/Services/ExpenseGate.php';
    try {
        $ocrd = !empty($input['raw_ocr_json']) && !empty($input['ocr_parsed']);
        $created = (new ExpenseGate($db))->apply(null, ExpenseGate::rowFromInput($input, [
            'expense_date'  => $expenseDate,
            'total'         => $total,
            'anomaly_flags' => $anomalyFlags ?: null,
            'anomaly_score' => $anomalyScore,
            'status'        => $status,
            'created_by'    => $userId,
        ]) + (!empty($input['line_items']) && is_array($input['line_items']) ? ['line_items' => $input['line_items']] : []),
            ['id' => $userId, 'kind' => 'user'], 'ios_save', [
            'ocr_parsed'  => $ocrd ? $input['ocr_parsed'] : null,
            'learn_lines' => $ocrd ? $input : null,
            'price_intel' => true,
            // Anyone's phone save teaches the reader now — crew included (Tim, 2026-11-04: "crew corrections yes
            // teach"). The lessons stay provisional: the desk's approval confirms them or overturns the fields it
            // changes (amendPhoneLessons), so a crew mistake is undone by the desk, not learned for good.
            'learn_now'   => $ocrd,
        ]);
        $expenseId = (int)$created['expense_id'];
    } finally {
        $createGuard->release($guardMediaId);   // the INSERT is in: the next request sees it
    }

    // One-step "File receipt" for the account owner (Tim, 2026-11-26 and 2026-11-29; plan docs/plans/2026-11-29-owner-files-own-receipts.md).
    // The client only ASKS (file_own, a real JSON boolean); the server decides. selfFileReceipt() never throws: the receipt is already
    // committed and a failure there must leave it exactly as it is, never fail the request (the phone would retry it).
    $selfFile       = selfFileReceipt($db, $userId, $jwtUser, $input, $expenseId);
    $selfFiled      = $selfFile['self_filed'];
    $selfFileReason = $selfFile['reason'];
    $approverName   = $selfFile['approver_name'];

    // "Save & Send" — same one-tap flow as the Android review card (mobileSaveExpense(true)
    // → receipt-send.php). The expense is already committed above; a send failure is
    // reported, never fatal, so the record is never lost.
    $sent      = false;
    $sendError = null;
    if (!empty($input['and_send'])) {
        $stStmt = getDB()->prepare("SELECT status FROM expenses WHERE id = ?");
        $stStmt->execute([$expenseId]);
        $savedStatus = (string)$stStmt->fetchColumn();
        if (!jwtUserHasPermission($jwtUser, 'expenses.send')) {
            $sendError = 'Permission denied: expenses.send required';
        } elseif (!in_array($savedStatus, ['approved'], true)) {
            // Phone receipts are capture-only: approved on the desk, then sent (owner rule
            // 2026-09-03). A draft went straight to the accountant with no approval (review 2026-10-12).
            $sendError = 'Saved. Receipts from the phone are sent to the accountant after approval in the office.';
        } elseif (empty($input['receipt_media_id'])) {
            $sendError = 'No receipt image attached to this expense';
        } else {
            try {
                require_once APP_ROOT . '/Services/Receipts/ReceiptService.php';
                $sendResult = sendReceiptToAccounting([
                    'expense_id'          => $expenseId,
                    'media_id'            => (int)$input['receipt_media_id'],
                    'vendor'              => $input['vendor_name_raw'] ?? 'Unknown',
                    'subtotal'            => (string)($input['amount'] ?? '0.00'),
                    'gst_amount'          => (string)($input['gst_amount'] ?? '0.00'),
                    'total'               => (string)$total,
                    'date'                => $expenseDate,
                    'job_id'              => $input['job_id'] ?? null,
                    'description'         => $input['description'] ?? '',
                    'accounting_category' => $input['accounting_category'] ?? '',
                ], $userId);
                $sent = !empty($sendResult['success']);
                if (!$sent) {
                    $sendError = $sendResult['error'] ?? 'Send failed';
                }
            } catch (Throwable $e) {
                $sendError = ApiResponse::message($e, 'expense-save');
            }
        }
    }

    // The status as it stands now: a receipt from a filed year may have been filed by the save itself.
    $stNow = getDB()->prepare("SELECT status, rejection_reason FROM expenses WHERE id = ?");
    $stNow->execute([$expenseId]);
    $saved = $stNow->fetch(PDO::FETCH_ASSOC) ?: [];

    echo json_encode([
        'success'    => true,
        'expense_id' => $expenseId,
        'status'     => $saved['status'] ?? $status,
        'filed'      => ($saved['status'] ?? '') === 'rejected' && strncmp((string)($saved['rejection_reason'] ?? ''), 'Filed:', 6) === 0,
        'sent'       => $sent,
        'send_error' => $sendError,
        'self_filed' => $selfFiled,
        'self_file_reason' => $selfFileReason,
        'approver_name' => $approverName,
    ]);

} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Save failed: ' . ApiResponse::message($e, 'expense-save')] + ApiResponse::codeField($e));
}
