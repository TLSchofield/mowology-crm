<?php
/**
 * Time Clock API — Clock In / Clock Out / Status
 * POST: {action: 'clock_in', lat?, lng?, user_id?}
 * POST: {action: 'clock_out', lat?, lng?, notes?, user_id?}
 * POST: {action: 'break_start' | 'break_end', client_time?}  — the person's own break (BreakService);
 *       client_time = when it was tapped (ISO 8601), so an offline-queued tap files at the right time
 * GET:  ?action=status
 *
 * Admin/Manager can pass user_id to clock in/out another user.
 * If user_id is omitted, defaults to the logged-in user (existing behavior).
 */
declare(strict_types=1);
header('Content-Type: application/json');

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

try {
    require_once PUBLIC_ROOT . '/loginAuth/auth.php';
    require_once APP_ROOT . '/Core/ApiResponse.php'; // generic errors to the user, details to the log
    require_once CRM_INCLUDES . '/functions.php';
    require_once CRM_INCLUDES . '/timeclock-functions.php';

    $user = requireLoginOrJwt();
    requirePermission('timer.start');
    session_write_close(); // release session lock before DB work

    // Determine action from GET or POST
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        $action = $_GET['action'] ?? '';
    } else {
        $input = json_decode(file_get_contents('php://input'), true);
        $action = $input['action'] ?? '';

        // Must run before session_write_close() below — verifyCSRFToken() reads
        // $_SESSION, which session_write_close() clears from memory.
        $csrfToken = $input['csrf_token'] ?? $_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
        if (!verifyCSRFToken($csrfToken)) {
            http_response_code(400);
            echo json_encode(['error' => 'Invalid CSRF token']);
            exit;
        }
    }

    // Release the PHP session lock immediately — this API only reads session data
    // (user identity) and does not write to $_SESSION. Holding the lock blocks
    // concurrent page navigations on Android WebView, causing ERR_FAILED (~5s timeout).
    session_write_close();

    // Check if time clock is enabled for this user's role
    if (!isTimeClockEnabledForRole($user['role'])) {
        http_response_code(403);
        echo json_encode(['error' => 'Time clock not enabled for your role']);
        exit;
    }

    $db = getDB();

    // Admin/Manager override: allow clocking in/out a different user
    $targetUserId = $user['id'];
    if (!empty($input['user_id']) && (int)$input['user_id'] !== $user['id']) {
        if (!in_array($user['role'], ['admin', 'manager'])) {
            http_response_code(403);
            echo json_encode(['error' => 'Only admin/manager can clock in other users']);
            exit;
        }
        $targetUserId = (int)$input['user_id'];

        // Verify target user exists and is active
        $targetStmt = $db->prepare("SELECT id, full_name, role, is_active FROM users WHERE id = ? LIMIT 1");
        $targetStmt->execute([$targetUserId]);
        $targetUser = $targetStmt->fetch(PDO::FETCH_ASSOC);
        if (!$targetUser || !$targetUser['is_active']) {
            http_response_code(404);
            echo json_encode(['error' => 'User not found or inactive']);
            exit;
        }
        if (!isTimeClockEnabledForRole($targetUser['role'])) {
            http_response_code(403);
            echo json_encode(['error' => 'Time clock not enabled for that user\'s role']);
            exit;
        }
    }

    // Get tracking flag and device type from database
    $trackStmt = $db->prepare("SELECT location_tracking_enabled, IFNULL(device_type, 'personal') AS device_type FROM users WHERE id = ?");
    $trackStmt->execute([$user['id']]);
    $trackRow = $trackStmt->fetch(PDO::FETCH_ASSOC);
    $locationTrackingEnabled = $trackRow ? (bool)$trackRow['location_tracking_enabled'] : false;
    $deviceType = $trackRow ? $trackRow['device_type'] : 'personal';

    // Per-user ping rate — column added in migration 1016; fall back to 'high' if missing.
    $pingRateMap = ['low' => 600000, 'medium' => 120000, 'high' => 30000];
    $userPingRate = 'high';
    try {
        $rateStmt = $db->prepare("SELECT location_ping_rate FROM users WHERE id = ?");
        $rateStmt->execute([$user['id']]);
        $rateRow = $rateStmt->fetch(PDO::FETCH_ASSOC);
        $userPingRate = $rateRow['location_ping_rate'] ?? 'high';
    } catch (PDOException $e) {
        // Column does not exist yet (migration 1016 not run) — use default 'high' (30 s)
    }
    $gpsIntervalStandard = $pingRateMap[$userPingRate] ?? 30000;

    // Heightened interval from global settings (used during high-risk jobs)
    $gpsIntervalHeightened = (int)getTimeClockSetting('gps_interval_heightened_ms', '10000');

    // Idempotency-Key (sent by offline-queue.js replays and the apps): a clock in/out that already
    // succeeded under this key answers with the same response instead of running again — a replay
    // after a lost response must not clock out twice (Fable review 2026-10-12; same helper as job-timer).
    $idempKey = '';
    if ($_SERVER['REQUEST_METHOD'] !== 'GET' && in_array($action, ['clock_in', 'clock_out', 'break_start', 'break_end'], true)) {
        $idempKey = trim((string)($_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? ''));
        if ($idempKey !== '') {
            require_once APP_ROOT . '/Core/IdempotencyHelper.php';
            $cached = null;
            try {
                $cached = idempotencyCheck($db, $idempKey, (int)$user['id']);
            } catch (Throwable $e) {
                error_log('[time-clock] idempotency check failed: ' . $e->getMessage());
            }
            if ($cached !== null) {
                echo $cached;
                exit;
            }
            ob_start();
        }
    }

    switch ($action) {
        case 'status':
            $entry = getActiveClockEntry($user['id']);
            $activeJob = getActiveVisitTimer($user['id']);

            $statusBase = [
                'success' => true,
                'location_tracking_enabled' => $locationTrackingEnabled,
                'device_type' => $deviceType,
                // The widget used `is_driver` to mean "track this person even when NOT clocked in".
                // Nobody is tracked off the clock now (consent covers work hours only), and who is
                // driving is a per-shift fact — so this is always false for older cached JS, and
                // the real answer travels as driving_shift.
                'is_driver' => false,
                'driving_shift' => (static function () use ($db, $user) {
                    try {
                        require_once APP_ROOT . '/Modules/Driver/Services/TripReportService.php';
                        return (new TripReportService($db))->shiftState((int)$user['id']);
                    } catch (Throwable $e) { return 'unasked'; }
                })(),
                'gps_interval_standard_ms' => $gpsIntervalStandard,
                'gps_interval_heightened_ms' => $gpsIntervalHeightened,
                'auto_arrival_enabled' => getTimeClockSetting('auto_arrival_enabled', '1') === '1',
            ];

            // The break button: allowed for people (not the truck login), paid or not, and the
            // running break if there is one (BreakService). Additive — never fails the status read.
            try {
                require_once APP_ROOT . '/Modules/Operations/Services/BreakService.php';
                $statusBase += (new BreakService($db))->clientConfig((int)$user['id']);
            } catch (Throwable $e) {
                error_log('[time-clock] break status: ' . $e->getMessage());
            }

            if ($entry) {
                echo json_encode(array_merge($statusBase, [
                    'clocked_in' => true,
                    'entry_id' => (int)$entry['id'],
                    'clock_in' => $entry['clock_in'],
                    'elapsed_seconds' => max(0, (int)$entry['elapsed_seconds']),
                    'active_job' => $activeJob ? [
                        'id' => (int)$activeJob['id'],
                        'visit_id' => (int)$activeJob['visit_id'],
                        'job_title' => $activeJob['job_title'],
                        'job_number' => $activeJob['job_number'],
                        'start_time' => $activeJob['start_time'],
                        'elapsed_seconds' => max(0, (int)$activeJob['elapsed_seconds']),
                    ] : null,
                ]));
            } else {
                echo json_encode(array_merge($statusBase, [
                    'clocked_in' => false,
                    'active_job' => null,
                ]));
            }
            break;

        case 'clock_in':
            $lat = isset($input['lat']) ? (float)$input['lat'] : null;
            $lng = isset($input['lng']) ? (float)$input['lng'] : null;

            // Clear any stale entry from a prior day before attempting clock-in.
            resolveStaleClockEntry($targetUserId);

            // Idempotent: if already clocked in today, return the existing entry
            // rather than throwing. This handles the case where the Capacitor bridge
            // threw after a successful clock-in, leaving the driver in a stuck state
            // where every retry gets "already clocked in" and the pre-trip never opens.
            $existingEntry = getActiveClockEntry($targetUserId);
            if ($existingEntry) {
                $entryId = (int)$existingEntry['id'];
                $alreadyClockedIn = true;
            } else {
                // Named users must prove the phone can track before a self clock-in
                // (TrackingSetupGate). An admin clocking someone in is never gated.
                if ($targetUserId === $user['id']) {
                    require_once APP_ROOT . '/Modules/Team/Services/TrackingSetupGate.php';
                    $refusal = TrackingSetupGate::refusal(
                        getTimeClockSetting(TrackingSetupGate::SETTING, ''),
                        (int)$targetUserId,
                        isset($input['tracking_perms']) && is_array($input['tracking_perms']) ? $input['tracking_perms'] : null
                    );
                    if ($refusal !== null) {
                        http_response_code(403);
                        echo json_encode(['success' => false, 'error' => $refusal, 'tracking_setup_required' => true]);
                        break;
                    }
                }
                // Only enforce require_gps_for_clock_in for self clock-ins — an
                // admin clocking in a different user has no reason to supply
                // that user's location.
                $entryId = clockIn($targetUserId, $lat, $lng, $targetUserId === $user['id']);
                $alreadyClockedIn = false;
            }

            // Log if admin clocked in someone else (skip if idempotent re-request)
            if (!$alreadyClockedIn && $targetUserId !== $user['id']) {
                logActivity($user['id'], null, 'Admin clock-in for user #' . $targetUserId, 'Clocked in by ' . ($user['name'] ?? 'admin'));
            }

            // Trip-report gate: drivers must start a fresh pre-trip for
            // every clock-in cycle (multi-trip-per-day support). We
            // require pre-trip when there's no "open" trip row for
            // today — meaning either no rows at all, or the latest row
            // is already closed (previous shift's post-trip filed).
            // WHO owes a vehicle inspection is decided per SHIFT, not by users.is_driver:
            //   unasked → the app asks "are you driving this shift?"
            //   driving with no open trip → pre-trip needed before the vehicle moves
            $preTripRequired        = false;
            $driverQuestionRequired = false;
            try {
                require_once APP_ROOT . '/Modules/Driver/Services/TripReportService.php';
                $tripSvc    = new TripReportService($db);
                $shiftState = $tripSvc->shiftState((int)$targetUserId);
                $driverQuestionRequired = ($shiftState === 'unasked');
                $preTripRequired        = ($shiftState === 'driving' && !$tripSvc->hasOpenTrip((int)$targetUserId));
            } catch (Throwable $e) {
                error_log('[time-clock] pre-trip gate check failed: ' . $e->getMessage());
            }

            echo json_encode([
                'success'            => true,
                'message'            => $alreadyClockedIn ? 'Already clocked in' : 'Clocked in successfully',
                'entry_id'           => $entryId,
                'clock_in'           => date('Y-m-d H:i:s'),
                'pre_trip_required'  => $preTripRequired,
                'driver_question_required' => $driverQuestionRequired,
                'already_clocked_in' => $alreadyClockedIn,
            ]);
            break;

        case 'clock_out':
            $lat = isset($input['lat']) ? (float)$input['lat'] : null;
            $lng = isset($input['lng']) ? (float)$input['lng'] : null;
            $notes = $input['notes'] ?? null;
            $override = !empty($input['override_trip_report']);

            // Trip-report gate: block clock-out if this driver has an
            // OPEN trip for today (pre_trip_at set, post_trip_at null).
            // Admin can force through with override_trip_report=1.
            // Multi-trip-aware: each shift's trip must be closed before
            // the matching clock-out.
            if (!$override) {
                // Whoever opened a trip closes it — decided by the open trip itself, not
                // by users.is_driver (the owner drives some days and is not "a driver").
                // Fails open inside clockOutRefusal: never trap a person on a DB error.
                require_once APP_ROOT . '/Modules/Driver/Services/TripReportService.php';
                $refusal = (new TripReportService($db))->clockOutRefusal((int)$targetUserId);
                if ($refusal !== null) {
                    // Report the real state: a retry after a queued clock-out went through
                    // must not tell the client the person is still on the clock.
                    $refusal['clocked_in'] = (bool)getActiveClockEntry((int)$targetUserId);
                    http_response_code(409);
                    echo json_encode($refusal);
                    exit;
                }
            }

            // If admin is clocking out someone else, add note
            if ($targetUserId !== $user['id']) {
                $adminNote = 'Clocked out by ' . ($user['name'] ?? 'admin');
                $notes = $notes ? $notes . ' — ' . $adminNote : $adminNote;
            }

            // Stop any active visit timers first. Wrapped in try/catch so a stale/orphaned
            // job_time_entry row (e.g. visit deleted, FK mismatch) cannot block clock-out.
            // The clock_out itself must always run — a stuck user is worse than a stale timer.
            $activeJob = getActiveVisitTimer($targetUserId);
            if ($activeJob) {
                try {
                    stopVisitTimer((int)$activeJob['visit_id'], $targetUserId, $lat, $lng, 'Auto-stopped on clock out');
                } catch (Exception $e) {
                    error_log('[time-clock] stopVisitTimer failed for user #' . $targetUserId . ' visit #' . (int)$activeJob['visit_id'] . ': ' . $e->getMessage());
                }
            }

            $totalMinutes = clockOut($targetUserId, $lat, $lng, $notes);

            // Log if admin clocked out someone else
            if ($targetUserId !== $user['id']) {
                logActivity($user['id'], null, 'Admin clock-out for user #' . $targetUserId, formatMinutesAsHours($totalMinutes) . ' total');
            }

            // Truck cascade — if this driver has an assigned truck device, clock it out too.
            // Wrapped entirely in try/catch so any DB error (e.g. migration not yet run)
            // can never prevent the clock-out success response from reaching the client.
            $truckCascaded = false;
            try {
                $truckStmt = $db->prepare("SELECT assigned_truck_user_id FROM users WHERE id = ? LIMIT 1");
                $truckStmt->execute([$targetUserId]);
                $truckRow = $truckStmt->fetch(PDO::FETCH_ASSOC);
                if ($truckRow && !empty($truckRow['assigned_truck_user_id'])) {
                    $truckUserId = (int)$truckRow['assigned_truck_user_id'];
                    $truckActive = getActiveClockEntry($truckUserId);
                    if ($truckActive) {
                        $truckJob = getActiveVisitTimer($truckUserId);
                        if ($truckJob) {
                            stopVisitTimer((int)$truckJob['visit_id'], $truckUserId, $lat, $lng, 'Auto-stopped on driver clock out');
                        }
                        clockOut($truckUserId, $lat, $lng, 'Auto-clocked out — driver clocked out');
                        $truckCascaded = true;
                    }
                }
            } catch (Exception $e) {
                // Cascade failure is non-fatal — column may not exist yet (run migration 1004)
            }

            echo json_encode([
                'success' => true,
                'message' => 'Clocked out successfully',
                'total_minutes' => $totalMinutes,
                'total_formatted' => formatMinutesAsHours($totalMinutes),
                'truck_cascaded' => $truckCascaded,
            ]);
            break;

        case 'break_start':
        case 'break_end':
            // Always the caller's own break. The tap time travels as client_time (the widget sets it
            // at the tap, so an offline-queued replay keeps it); OfflineTime decides whether to trust it.
            require_once APP_ROOT . '/Modules/Operations/Services/BreakService.php';
            $breaks = new BreakService($db);
            $clientTime = isset($input['client_time']) && is_string($input['client_time']) ? $input['client_time'] : null;
            if ($clientTime === null && !empty($_SERVER['HTTP_X_QUEUED_AT']) && ctype_digit((string)$_SERVER['HTTP_X_QUEUED_AT'])) {
                $clientTime = date('c', intdiv((int)$_SERVER['HTTP_X_QUEUED_AT'], 1000));
            }
            if ($action === 'break_start' && !$breaks->buttonEnabled()) {
                http_response_code(403);
                echo json_encode(['success' => false, 'error' => 'Breaks are not turned on.']);
                break;
            }
            $r = $action === 'break_start'
                ? $breaks->start((int)$user['id'], $clientTime)
                : $breaks->end((int)$user['id'], $clientTime);
            if (!$r['ok']) {
                http_response_code($r['status'] ?: 409);
                echo json_encode(['success' => false, 'error' => $r['error']]);
                break;
            }
            if (!$r['recorded'] && function_exists('logActivity')) {
                logActivity((int)$user['id'], null, $action . '_not_recorded', (string)$r['note']);
            }
            $open = $breaks->openBreak((int)$user['id']);
            echo json_encode([
                'success'   => true,
                'recorded'  => $r['recorded'],
                'already'   => $r['already'],
                'on_break'  => $open ? BreakService::publicBreak($open) : null,
                'minutes'   => $r['minutes'] ?? null,
                'time_flag' => $r['time_flag'],
                'message'   => $r['recorded'] ? ($action === 'break_start' ? 'On break' : 'Break ended') : $r['note'],
            ]);
            break;

        case 'admin_void':
            // Admin/manager only: force-complete an active clock entry for any user.
            if (!in_array($user['role'], ['admin', 'manager'])) {
                http_response_code(403);
                echo json_encode(['error' => 'Admin or manager role required']);
                exit;
            }
            if (empty($input['user_id'])) {
                http_response_code(400);
                echo json_encode(['error' => 'user_id required']);
                exit;
            }
            $voidUserId = (int)$input['user_id'];
            require_once APP_ROOT . '/Modules/Team/Services/TimeEntryGuard.php';
            require_once APP_ROOT . '/Modules/Team/Services/TimeEntryHistoryService.php';
            if (!TimeclockRules::canEditTimeOf((string)$user['role'], (int)$user['id'], $voidUserId)) {
                http_response_code(403);
                echo json_encode(['error' => 'Only an admin can close their own shift this way.']);
                exit;
            }
            $voidReason = trim($input['reason'] ?? 'admin override');
            $voidEntry  = getActiveClockEntry($voidUserId);
            if (!$voidEntry) {
                http_response_code(404);
                echo json_encode(['error' => 'No active clock entry for this user']);
                exit;
            }
            if ($why = TimeEntryGuard::refusal($db, $voidUserId, [(string)$voidEntry['clock_in']])) {
                http_response_code(409);
                echo json_encode(['error' => $why]);
                exit;
            }
            $autoHours = max(1, (int)getTimeClockSetting('auto_clock_out_hours', 10));
            $db->prepare("
                UPDATE time_clock_entries
                SET clock_out     = NOW(),
                    total_minutes = TIMESTAMPDIFF(MINUTE, clock_in, NOW()),
                    status        = 'completed',
                    notes         = CONCAT(COALESCE(notes,''), ' [admin voided by #', ?, ': ', ?, ']'),
                    edited_at     = NOW()
                WHERE id = ?
            ")->execute([$user['id'], $voidReason, $voidEntry['id']]);
            TimeEntryGuard::fixDst($db, 'time_clock_entries', (int)$voidEntry['id']);
            $historyStmt = $db->prepare('SELECT * FROM time_clock_entries WHERE id = ?');
            $historyStmt->execute([(int)$voidEntry['id']]);
            $historyNew = $historyStmt->fetch(PDO::FETCH_ASSOC) ?: $voidEntry;
            TimeEntryHistoryService::record($db, (int)$voidEntry['id'], $voidUserId, $voidEntry, $historyNew,
                (int)$user['id'], 'void', $voidReason);
            try {   // a break still running ends at the forced clock-out
                require_once APP_ROOT . '/Modules/Operations/Services/BreakService.php';
                (new BreakService($db))->afterClockOut($voidUserId, (int)$voidEntry['id']);
            } catch (Throwable $e) { /* additive (migration 1358) */ }
            ensureTimesheetExists($voidUserId, date('Y-m-d', strtotime($voidEntry['clock_in'])));
            logActivity($user['id'], null, 'Admin void clock entry #' . $voidEntry['id'] . ' for user #' . $voidUserId, $voidReason);
            echo json_encode(['success' => true, 'message' => 'Clock entry voided']);
            break;

        case 'admin_add_entry':
            // Admin/manager: manually add a completed clock entry for a past date.
            // Useful when crew worked but forgot to clock in, or admin is backfilling.
            if (!in_array($user['role'], ['admin', 'manager'])) {
                http_response_code(403);
                echo json_encode(['error' => 'Admin or manager role required']);
                exit;
            }
            $targetUserId  = (int)($input['user_id'] ?? 0);
            $entryDate     = trim($input['date'] ?? '');          // YYYY-MM-DD
            $clockInTime   = trim($input['clock_in_time'] ?? ''); // HH:MM
            $clockOutTime  = trim($input['clock_out_time'] ?? '');// HH:MM
            $entryNotes    = trim($input['notes'] ?? '');

            if (!$targetUserId || !$entryDate || !$clockInTime || !$clockOutTime) {
                http_response_code(400);
                echo json_encode(['error' => 'user_id, date, clock_in_time and clock_out_time are required']);
                exit;
            }
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $entryDate)) {
                http_response_code(400);
                echo json_encode(['error' => 'date must be YYYY-MM-DD']);
                exit;
            }
            if (!preg_match('/^\d{2}:\d{2}$/', $clockInTime) || !preg_match('/^\d{2}:\d{2}$/', $clockOutTime)) {
                http_response_code(400);
                echo json_encode(['error' => 'clock_in_time and clock_out_time must be HH:MM']);
                exit;
            }

            $clockInDt  = $entryDate . ' ' . $clockInTime . ':00';
            $clockOutDt = $entryDate . ' ' . $clockOutTime . ':00';

            if ($clockOutDt <= $clockInDt) {
                http_response_code(400);
                echo json_encode(['error' => 'clock_out_time must be after clock_in_time']);
                exit;
            }

            // Same guards as /crm/api/time-entry-edit.php (TimeEntryGuard, 2026-10-12): only an
            // admin adds their own time, never into an approved week, never over another shift.
            require_once APP_ROOT . '/Modules/Team/Services/TimeEntryGuard.php';
            if (!TimeclockRules::canEditTimeOf((string)$user['role'], (int)$user['id'], $targetUserId)) {
                http_response_code(403);
                echo json_encode(['error' => 'Only an admin can add their own time.']);
                exit;
            }
            if ($why = TimeEntryGuard::refusal($db, $targetUserId, [$clockInDt])) {
                http_response_code(409);
                echo json_encode(['error' => $why]);
                exit;
            }
            if ($clash = TimeEntryGuard::overlapping($db, $targetUserId, $clockInDt, $clockOutDt)) {
                http_response_code(409);
                echo json_encode(['error' => 'That overlaps another shift (' . date('M j g:i a', strtotime($clash['clock_in']))
                    . ($clash['clock_out'] ? ' – ' . date('g:i a', strtotime($clash['clock_out'])) : ', still running') . ').']);
                exit;
            }

            $noteText = 'Manual entry by admin #' . $user['id'];
            if ($entryNotes) $noteText .= ': ' . $entryNotes;

            $db->prepare("
                INSERT INTO time_clock_entries
                    (user_id, clock_in, clock_out, total_minutes, status, notes)
                VALUES (?, ?, ?, ?, 'completed', ?)
            ")->execute([
                $targetUserId, $clockInDt, $clockOutDt,
                TimeclockRules::minutesBetween($clockInDt, $clockOutDt),   // real minutes (DST-safe)
                $noteText,
            ]);

            ensureTimesheetExists($targetUserId, $entryDate);
            logActivity($user['id'], null, 'Admin added manual clock entry for user #' . $targetUserId . ' on ' . $entryDate, $noteText);

            $minutes = TimeclockRules::minutesBetween($clockInDt, $clockOutDt);
            echo json_encode([
                'success'       => true,
                'message'       => 'Clock entry added',
                'total_minutes' => $minutes,
            ]);
            break;

        default:
            http_response_code(400);
            echo json_encode(['error' => 'Invalid action. Use: status, clock_in, clock_out, break_start, break_end, admin_void, admin_add_entry']);
    }

    if ($idempKey !== '') {
        $idempBody = (string)ob_get_clean();
        $idempCode = http_response_code();
        $idempData = json_decode($idempBody, true);
        if (($idempCode === 200 || $idempCode === false) && is_array($idempData) && !empty($idempData['success'])) {
            try {
                idempotencyStore($db, $idempKey, (int)$user['id'], 'time-clock', $action, $idempBody);
            } catch (Throwable $e) {
                error_log('[time-clock] idempotency store failed: ' . $e->getMessage());
            }
        }
        echo $idempBody;
    }

} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['error' => ApiResponse::message($e, 'time-clock')]);
}
