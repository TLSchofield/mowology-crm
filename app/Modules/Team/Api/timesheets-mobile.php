<?php
/**
 * Owner's timesheet review on the phone: /api/team/timesheets-mobile (2026-11-29). Plan: docs/plans/money-actions-server-2026-11-29.md.
 *
 * ONLINE ONLY for every write. Reads may be cached by the app with an "as of" line. Hours only: no pay rate or pay amount is sent.
 *
 * GET  ?mode=week[&week_start=YYYY-MM-DD]   → { success, week_start, week_end, books_closed, totals:{minutes,ot_minutes,flags,waiting},
 *        people:[{timesheet_id|null, user_id, name, initials, status, status_word, total_min, regular_min, ot_min, flags[], is_self,
 *                 locked, can_approve, approve_blocked_reason|null, can_reopen, days:[{date,minutes,job_minutes}]}] }
 * GET  ?mode=detail&timesheet_id=N          → { success, timesheet:{..same person.., reviewer_notes, day_detail:[shifts + job timers]} }
 * POST {mode:'approve', timesheet_id, notes?, client_request_id?}        → { success, timesheet:{id,status} }
 * POST {mode:'approve_many', timesheet_ids:[..], client_request_id?}     → { success, approved:[ids], refused:{id:{code,message}} }
 * POST {mode:'reopen', timesheet_id, reason, client_request_id?}         → { success, timesheet:{id,status} }
 * POST {mode:'entry_add', user_id, clock_in, clock_out, notes?, client_request_id}   (client_request_id required: a replay would add a second shift)
 * POST {mode:'entry_edit', entry_id, clock_in, clock_out?, notes?, client_request_id?}
 * POST {mode:'entry_void', entry_id, client_request_id?}
 *      shifts return { success, entry_id, week_start, timesheet:{id,status,shift_minutes,job_minutes}|null }
 * refusal codes: own_timesheet · own_time · open_timer · already_status · changed · not_found 404 · reason_required 422 · forbidden 403 ·
 *   week_approved (reopen it first) · closed_period · overlap 409 · bad_time · too_long 422 · unconfirmed 409 (a lost answer: re-read the week)
 *
 * Authorization: Bearer <jwt>; admin or manager role, exactly the desktop's gate (the server enforces it). A week is locked when its
 * timesheet is approved: refuse edits until it is reopened with a reason. approve/reopen are naturally idempotent (a second one
 * answers already_status / success) and also go through IdempotencyGuard when a client_request_id is sent.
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

function tsm_answer(array $r): void
{
    $status = (int)($r['status'] ?? 200);
    unset($r['status']);
    http_response_code($status > 0 ? $status : 200);
    echo json_encode($r);
    exit;
}

function tsm_error(int $status, string $code, string $message): void
{
    tsm_answer(['success' => false, 'status' => $status, 'code' => $code, 'error' => $message]);
}

try {
    require_once APP_ROOT . '/Core/Auth/JwtAuth.php';
    require_once PUBLIC_ROOT . '/loginAuth/auth.php';
    require_once APP_ROOT . '/Core/IdempotencyGuard.php';
    require_once CRM_INCLUDES . '/functions.php';
    require_once CRM_INCLUDES . '/timeclock-functions.php';
    require_once APP_ROOT . '/Modules/Team/Services/TimesheetOwnerMobileService.php';
    require_once APP_ROOT . '/Modules/Team/Services/TimeEntryAdminService.php';

    $jwtUser = requireJwt();
    if (!jwtIsAdmin((string)$jwtUser['role'])) {
        tsm_error(403, 'forbidden', 'Only an owner or manager can review timesheets.');
    }
    $actorId = (int)$jwtUser['id'];
    // The services read id, role and name from the JWT user: nothing here touches $_SESSION.
    $actor = ['id' => $actorId, 'role' => (string)$jwtUser['role'], 'full_name' => (string)($jwtUser['name'] ?? '')];
    $db = getDB();
    $svc = new TimesheetOwnerMobileService($db);

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
        $mode = (string)($_GET['mode'] ?? '');
        if ($mode === 'week') {
            $raw = (string)($_GET['week_start'] ?? '');
            $day = preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw) && strtotime($raw) !== false ? $raw : date('Y-m-d');
            echo json_encode(['success' => true] + $svc->week($day, $actorId));
            exit;
        }
        if ($mode === 'detail') {
            $detail = $svc->detail((int)($_GET['timesheet_id'] ?? 0), $actorId);
            if ($detail === null) tsm_error(404, 'not_found', 'That timesheet was not found.');
            echo json_encode(['success' => true, 'timesheet' => $detail]);
            exit;
        }
        tsm_error(400, 'unknown_mode', 'Unknown request.');
    }
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') tsm_error(405, 'method_not_allowed', 'Method not allowed.');

    $input = json_decode((string)file_get_contents('php://input'), true);
    if (!is_array($input)) $input = [];
    $mode = (string)($input['mode'] ?? '');
    $writes = ['approve', 'approve_many', 'reopen', 'entry_add', 'entry_edit', 'entry_void'];
    if (!in_array($mode, $writes, true)) tsm_error(400, 'unknown_mode', 'Unknown request.');

    $requestId = trim((string)($input['client_request_id'] ?? ''));
    $hasKey = IdempotencyGuard::normaliseKey($requestId) !== null || IdempotencyGuard::normaliseKey($_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? null) !== null;
    if ($mode === 'entry_add' && !$hasKey) {
        tsm_error(400, 'request_id_required', 'This needs a request id so a retry can never add a second shift.');
    }
    if (empty($_SERVER['HTTP_IDEMPOTENCY_KEY']) && $requestId !== '') $_SERVER['HTTP_IDEMPOTENCY_KEY'] = $requestId;
    IdempotencyGuard::begin($db, $actorId, 'timesheets-mobile', $mode, $writes);

    $admin = new TimeEntryAdminService($db);
    switch ($mode) {
        case 'approve':      tsm_answer($svc->approve((int)($input['timesheet_id'] ?? 0), $actor, isset($input['notes']) ? (string)$input['notes'] : null));
        case 'approve_many': tsm_answer($svc->approveMany((array)($input['timesheet_ids'] ?? []), $actor));
        case 'reopen':       tsm_answer($svc->reopen((int)($input['timesheet_id'] ?? 0), $actor, (string)($input['reason'] ?? '')));
        case 'entry_add':    tsm_answer($admin->add($actor, $input));
        case 'entry_edit':   tsm_answer($admin->edit($actor, $input));
        default:             tsm_answer($admin->void($actor, $input));
    }
} catch (Throwable $e) {
    error_log('team/timesheets-mobile API error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'code' => 'server_error', 'error' => 'Server error. Please try again.']);
}
