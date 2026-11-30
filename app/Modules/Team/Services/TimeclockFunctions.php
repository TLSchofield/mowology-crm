<?php
/**
 * Time Clock & Job Timer Helper Functions
 *
 * Migrated from: public/crm/includes/timeclock-functions.php
 */

/**
 * Return current Pacific time as a datetime string.
 * config.php sets PHP to America/Vancouver so date() is Pacific.
 * NOTE: DB writes use MySQL NOW() (EST) for consistency with all stored timestamps.
 * This helper is for non-DB Pacific time needs (e.g. API responses, logging).
 */
function nowPacific(): string {
    return date('Y-m-d H:i:s'); // Pacific — config.php sets timezone to America/Vancouver
}

/**
 * Get a time clock setting value
 */
function getTimeClockSetting($key, $default = null) {
    $db = getDB();
    $stmt = $db->prepare("SELECT setting_value FROM time_clock_settings WHERE setting_key = ?");
    $stmt->execute([$key]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ? $row['setting_value'] : $default;
}

/**
 * Check if time clock is enabled for a given role
 */
function isTimeClockEnabledForRole($role) {
    // Empty/null role defaults to 'user' so new employees can always clock in
    if (empty($role)) $role = 'user';
    $enabledRoles = getTimeClockSetting('enabled_roles', 'admin,manager,user');
    $roles = array_map('trim', explode(',', $enabledRoles));
    return in_array($role, $roles);
}

/**
 * Get the active (not clocked out) clock entry for a user
 * Returns the entry row or false
 */
function getActiveClockEntry($userId) {
    $db = getDB();
    $stmt = $db->prepare("
        SELECT id, user_id, clock_in, clock_in_lat, clock_in_lng, created_at,
               TIMESTAMPDIFF(SECOND, clock_in, NOW()) AS elapsed_seconds
        FROM time_clock_entries
        WHERE user_id = ? AND status = 'active' AND clock_out IS NULL
        ORDER BY clock_in DESC
        LIMIT 1
    ");
    $stmt->execute([$userId]);
    return $stmt->fetch(PDO::FETCH_ASSOC);
}

/**
 * Clock in a user. Returns the new entry ID or throws on error.
 *
 * @param bool $enforceGpsRequirement Whether the require_gps_for_clock_in admin
 *   setting applies to this call. Pass false for an admin clocking in a different
 *   user on their behalf — that override case has no reason to have the acting
 *   admin's location, and previously this setting silently did nothing at all for
 *   anyone. Self clock-ins (mobile and desktop) should always leave this true.
 */
/** @param ?string $at 'Y-m-d H:i:s' when it happened (OfflineTime::accept); null = now */
/**
 * Run $fn while holding a MySQL named lock for this user (Codex review 2026-10-14): a double tap or
 * an offline replay landing with a live request each passed the "already clocked in / timer
 * running" check and each inserted. Off MySQL (tests) it just runs. A lock that can't be had in
 * 10 s refuses rather than racing.
 */
function withTimeclockUserLock(string $what, int $userId, callable $fn) {
    $db = getDB();
    if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') return $fn();
    $name = 'mw_tc_' . $what . '_' . $userId;
    if ((int)$db->query("SELECT GET_LOCK(" . $db->quote($name) . ", 10)")->fetchColumn() !== 1) {
        throw new Exception('Another clock action is still being saved — try again in a moment.');
    }
    try {
        return $fn();
    } finally {
        try { $db->query("SELECT RELEASE_LOCK(" . $db->quote($name) . ")"); } catch (Throwable $e) { /* lock ends with the connection */ }
    }
}

function clockIn($userId, $lat = null, $lng = null, $enforceGpsRequirement = true, $at = null) {
    return withTimeclockUserLock('clock', (int)$userId, function () use ($userId, $lat, $lng, $enforceGpsRequirement, $at) {
        return clockInLocked($userId, $lat, $lng, $enforceGpsRequirement, $at);
    });
}

function clockInLocked($userId, $lat = null, $lng = null, $enforceGpsRequirement = true, $at = null) {
    // Check for existing active entry
    $existing = getActiveClockEntry($userId);
    if ($existing) {
        throw new Exception('Already clocked in since ' . $existing['clock_in']);
    }

    // GPS-off rule A: a user whose own tracking is off sends no coordinate and stores none.
    require_once __DIR__ . '/StartLocationRule.php';
    $trackingOn = StartLocationRule::trackingOn(getDB(), (int)$userId);
    list($lat, $lng) = StartLocationRule::storable($trackingOn, $lat, $lng);

    if ($enforceGpsRequirement
        && $trackingOn
        && getTimeClockSetting('require_gps_for_clock_in', '0') === '1'
        && ($lat === null || $lng === null)) {
        throw new Exception('Couldn\'t get a GPS fix for this clock-in. Move into the open and try again.');
    }

    $db = getDB();
    // Use MySQL NOW(); the MySQL session time_zone is aligned to PHP's Pacific offset in
    // Core/config.php, so stored timestamps match PHP date() without conversion.
    $stmt = $db->prepare("
        INSERT INTO time_clock_entries (user_id, clock_in, clock_in_lat, clock_in_lng)
        VALUES (?, COALESCE(?, NOW()), ?, ?)
    ");
    $stmt->execute([$userId, $at, $lat, $lng]);
    $entryId = (int)$db->lastInsertId();

    // Insert a GPS ping so the crew member appears on the map immediately.
    // Only if tracking is enabled and coordinates were provided.
    if ($lat && $lng) {
        $trackStmt = $db->prepare("SELECT location_tracking_enabled FROM users WHERE id = ?");
        $trackStmt->execute([$userId]);
        $trackRow = $trackStmt->fetch(PDO::FETCH_ASSOC);
        if ($trackRow && $trackRow['location_tracking_enabled']) {
            $db->prepare("
                INSERT INTO crew_location_history (crew_id, latitude, longitude, accuracy_meters, visit_id, timestamp)
                VALUES (?, ?, ?, NULL, NULL, NOW())
            ")->execute([$userId, $lat, $lng]);
        }
    }

    return $entryId;
}

/**
 * Resolve a stale active clock entry from a prior calendar day.
 *
 * If the user's active entry has run longer than auto_clock_out_hours (default 10h) — the same
 * threshold the auto_clockout cron uses — it is auto-completed at clock_in + auto_clock_out_hours.
 * Any matching open vehicle_trip_reports for that date are also closed (never in the future).
 *
 * 2026-10-12: this used to fire on "clock_in date ≠ today", so an overnight snow/salt shift
 * started at 22:00 was closed at the first app open after midnight with a clock_out in the
 * FUTURE (22:00 + 10 h). Elapsed time decides now; see TimeclockRules::isStaleEntry().
 *
 * Call this at login-time before getActiveClockEntry() so the user starts
 * fresh rather than being trapped by a days-old record.
 *
 * Returns true if a stale entry was resolved, false otherwise.
 */
function resolveStaleClockEntry(int $userId): bool {
    $entry = getActiveClockEntry($userId);
    if (!$entry) return false;

    $clockInDate = date('Y-m-d', strtotime($entry['clock_in']));
    $autoHours = max(1, (int) getTimeClockSetting('auto_clock_out_hours', 10));
    require_once __DIR__ . '/TimeclockRules.php';
    if (!TimeclockRules::isStaleEntry((int)($entry['elapsed_seconds'] ?? 0), $autoHours)) return false;
    $db = getDB();

    $db->prepare("
        UPDATE time_clock_entries
        SET clock_out     = DATE_ADD(clock_in, INTERVAL ? HOUR),
            total_minutes = ? * 60,
            status        = 'completed',
            notes         = CONCAT(COALESCE(notes, ''), ' [auto-completed: stale entry from prior day]'),
            edited_at     = NOW()
        WHERE id = ?
    ")->execute([$autoHours, $autoHours, $entry['id']]);

    // A break still running on the shift ends at its (auto) clock-out.
    try {
        require_once dirname(__DIR__, 2) . '/Operations/Services/BreakService.php';
        (new BreakService($db))->closeOrphans($userId);
    } catch (Throwable $e) { /* additive (migration 1358) */ }

    ensureTimesheetExists($userId, $clockInDate);

    // Close any open trip reports for that date so the driver is not gated
    try {
        $db->prepare("
            UPDATE vehicle_trip_reports
            SET post_trip_at = LEAST(DATE_ADD(pre_trip_at, INTERVAL 8 HOUR), NOW())
            WHERE driver_id    = ?
              AND report_date  = ?
              AND pre_trip_at  IS NOT NULL
              AND post_trip_at IS NULL
        ")->execute([$userId, $clockInDate]);
    } catch (Throwable $e) {
        error_log('[resolveStaleClockEntry] trip report cleanup failed: ' . $e->getMessage());
    }

    return true;
}

/**
 * Clock out a user. Returns total_minutes or throws on error.
 */
/** @param ?string $at 'Y-m-d H:i:s' when it happened (OfflineTime::accept); null = now */
function clockOut($userId, $lat = null, $lng = null, $notes = null, $at = null) {
    $entry = getActiveClockEntry($userId);
    if (!$entry) {
        throw new Exception('Not currently clocked in');
    }

    $db = getDB();
    require_once __DIR__ . '/StartLocationRule.php';
    list($lat, $lng) = StartLocationRule::storable(StartLocationRule::trackingOn($db, (int)$userId), $lat, $lng);
    // Compute clock_out + duration entirely DB-side. The PDO bootstrap (Core/config.php)
    // sets the MySQL session time_zone to PHP's Pacific offset, so NOW() and PHP date()
    // agree — do NOT reintroduce PHP-side arithmetic on stored timestamps.
    $stmt = $db->prepare("
        UPDATE time_clock_entries
        SET clock_out = COALESCE(?, NOW()),
            clock_out_lat = ?,
            clock_out_lng = ?,
            notes = ?,
            total_minutes = TIMESTAMPDIFF(MINUTE, clock_in, COALESCE(?, NOW())),
            status = 'completed'
        WHERE id = ? AND status = 'active' AND clock_out IS NULL
    ");
    $stmt->execute([$at, $lat, $lng, $notes, $at, $entry['id']]);
    if ($stmt->rowCount() !== 1) {
        throw new Exception('Clock entry is no longer active');
    }

    // Insert a final GPS ping on clock-out so the map shows the last known position.
    if ($lat && $lng) {
        $trackStmt = $db->prepare("SELECT location_tracking_enabled FROM users WHERE id = ?");
        $trackStmt->execute([$userId]);
        $trackRow = $trackStmt->fetch(PDO::FETCH_ASSOC);
        if ($trackRow && $trackRow['location_tracking_enabled']) {
            $db->prepare("
                INSERT INTO crew_location_history (crew_id, latitude, longitude, accuracy_meters, visit_id, timestamp)
                VALUES (?, ?, ?, NULL, NULL, COALESCE(?, NOW()))
            ")->execute([$userId, $lat, $lng, $at]);
        }
    }

    // TIMESTAMPDIFF counts wall-clock minutes; a shift across a DST change is corrected here.
    require_once __DIR__ . '/TimeEntryGuard.php';
    TimeEntryGuard::fixDst($db, 'time_clock_entries', (int)$entry['id']);

    // Clocking out during a break ends the break first (at the clock-out), then the shift's BC
    // meal-break flag is worked out (BreakService, 2026-10-13). Never blocks the clock-out.
    try {
        require_once dirname(__DIR__, 2) . '/Operations/Services/BreakService.php';
        (new BreakService($db))->afterClockOut((int)$userId, (int)$entry['id']);
    } catch (Throwable $e) {
        error_log('[clockOut] breaks: ' . $e->getMessage());
    }

    // Get the calculated total
    $result = $db->prepare("SELECT total_minutes FROM time_clock_entries WHERE id = ?");
    $result->execute([$entry['id']]);
    $row = $result->fetch(PDO::FETCH_ASSOC);

    // Recalculate the week the SHIFT belongs to (by clock-in), not today's: an overnight
    // shift clocked out on Monday morning belongs to the week before (2026-10-12).
    ensureTimesheetExists($userId, date('Y-m-d', strtotime($entry['clock_in'])));

    return (int)$row['total_minutes'];
}

/**
 * Get the active job time entry for a user (currently running timer)
 */
function getActiveJobTimer($userId) {
    $db = getDB();
    $stmt = $db->prepare("
        SELECT jte.*, jp.title as job_title, jv.visit_number as job_number,
               p.address as property_address, c.company_name,
               TIMESTAMPDIFF(SECOND, jte.start_time, NOW()) AS elapsed_seconds
        FROM job_time_entries jte
        JOIN job_visits jv ON jte.visit_id = jv.id
        JOIN job_plans jp ON jv.plan_id = jp.id
        LEFT JOIN properties p ON jp.property_id = p.id
        LEFT JOIN company_properties cprop ON jp.property_id = cprop.property_id AND cprop.is_primary = 1
        LEFT JOIN companies c ON cprop.company_id = c.id
        WHERE jte.user_id = ? AND jte.status = 'active' AND jte.end_time IS NULL
        ORDER BY jte.start_time DESC
        LIMIT 1
    ");
    $stmt->execute([$userId]);
    return $stmt->fetch(PDO::FETCH_ASSOC);
}

/**
 * Start a job timer. Returns the new job_time_entries ID.
 */
/**
 * Ensure plan/visit helpers (updateVisitStatus, etc.) are loaded.
 *
 * Several timer endpoints load timeclock-functions.php but NOT plan-functions.php:
 *   - app/Modules/Schedule/Api/timer.php   (JWT — iOS / field app)
 *   - app/Modules/Team/Api/time-clock.php  (auto-stop on clock out)
 * Without plan-functions, updateVisitStatus() is undefined, so a completed timer
 * never propagates to job_visits.status / calendar_stops. The visit silently stays
 * "scheduled" (reverting to Scheduled on reload, and getting rolled forward by
 * auto_rollover), and map pins stay green. Lazy-load it here so EVERY timer caller
 * persists visit status regardless of which endpoint invoked it.
 */
function ensurePlanFunctionsLoaded(): void {
    if (function_exists('updateVisitStatus')) {
        return;
    }
    if (defined('APP_ROOT') && is_file(APP_ROOT . '/Modules/Jobs/Services/PlanFunctions.php')) {
        require_once APP_ROOT . '/Modules/Jobs/Services/PlanFunctions.php';
    }
}

/**
 * calendar_stop_crew.stop_id values the user is crewed onto for a date.
 * Multi-crew stops record their secondary crew here, not on job_visits.assigned_crew_id.
 *
 * @return int[]
 */
function getStopIdsForCrewMember(int $userId, string $date): array {
    $stmt = getDB()->prepare("
        SELECT csc.stop_id
        FROM calendar_stop_crew csc
        JOIN calendar_stops cs ON cs.id = csc.stop_id
        WHERE csc.user_id = ? AND cs.stop_date = ?
    ");
    $stmt->execute([$userId, $date]);
    return array_map('intval', array_column($stmt->fetchAll(PDO::FETCH_ASSOC), 'stop_id'));
}

/**
 * Is this user crew on the visit — assigned directly, lead of its stop, or
 * crewed onto the stop? Secondary crew on a multi-crew stop previously could
 * never start a timer because only assigned_crew_id was checked.
 */
function userIsCrewOnVisit(int $visitId, int $userId): bool {
    $stmt = getDB()->prepare("
        SELECT 1
        FROM job_visits jv
        LEFT JOIN calendar_stops cs ON cs.id = jv.stop_id
        WHERE jv.id = ?
          AND (jv.assigned_crew_id = ?
               OR cs.crew_id = ?
               OR EXISTS (SELECT 1 FROM calendar_stop_crew csc
                          WHERE csc.stop_id = jv.stop_id AND csc.user_id = ?))
        LIMIT 1
    ");
    $stmt->execute([$visitId, $userId, $userId, $userId]);
    return (bool)$stmt->fetchColumn();
}

/**
 * May this user stop, complete or skip the visit? Admins/managers always; crew on the visit;
 * or anyone with their own timer running on it (an auto-start they then finish). startJobTimer()
 * always checked crew; stop and skip did not, so any crew login could complete — and bill —
 * any visit company-wide (2026-10-12 review).
 */
function userMayActOnVisit(int $visitId, int $userId): bool {
    $db = getDB();
    $r = $db->prepare("SELECT role FROM users WHERE id = ?");
    $r->execute([$userId]);
    if (in_array((string)($r->fetchColumn() ?: ''), ['admin', 'manager'], true)) return true;
    if (userIsCrewOnVisit($visitId, $userId)) return true;
    $t = $db->prepare("SELECT 1 FROM job_time_entries WHERE visit_id = ? AND user_id = ? AND status = 'active' AND end_time IS NULL LIMIT 1");
    $t->execute([$visitId, $userId]);
    return (bool)$t->fetchColumn();
}

/**
 * Start a job timer. $at ('Y-m-d H:i:s', server zone) is when the phone says the start was
 * tapped — an offline start replayed later (OfflineTime decides whether to trust it); null = now.
 * $gpsOptional: a start replayed from the phone's offline queue may have no fix — record it
 * (the endpoint notes "No location (offline)") rather than refuse it and lose the job's time.
 */
function startJobTimer($jobId, $userId, $lat = null, $lng = null, $autoStarted = false, $at = null, $gpsOptional = false) {
    // GPS auto-start racing a manual start opened two timers on one visit (Codex review 2026-10-14).
    return withTimeclockUserLock('job', (int)$userId, function () use ($jobId, $userId, $lat, $lng, $autoStarted, $at, $gpsOptional) {
        return startJobTimerLocked($jobId, $userId, $lat, $lng, $autoStarted, $at, $gpsOptional);
    });
}

/** A start refused because the phone sent no location: HTTP 422 + code 'location_required', so an app shows a prompt instead of retrying a 5xx forever. */
if (!class_exists('LocationRequiredException', false)) {
    class LocationRequiredException extends Exception
    {
        public function __construct(string $message = 'Location is required to start a job timer. Enable location services and try again.')
        {
            parent::__construct($message, 422);
        }
        public function errorCode(): string { return 'location_required'; }
    }
}

function startJobTimerLocked($jobId, $userId, $lat = null, $lng = null, $autoStarted = false, $at = null, $gpsOptional = false) {
    $db = getDB();

    // Geofence auto-starts already imply a real GPS fix (that's what triggered them) —
    // only enforce this on a manual start, where the setting previously did nothing.
    // GPS-off rule A: the start location is required only when THIS user's tracking is on.
    // With tracking off no coordinate is stored (start_lat/lng, crew_location_history).
    require_once __DIR__ . '/StartLocationRule.php';
    $trackingOn = StartLocationRule::trackingOn($db, (int)$userId);
    if (StartLocationRule::refusesMissingLocation($trackingOn, (bool)$autoStarted, (bool)$gpsOptional,
            (string)getTimeClockSetting('require_gps_for_job_start', '1'), $lat, $lng)) {
        throw new LocationRequiredException();
    }
    list($lat, $lng) = StartLocationRule::storable($trackingOn, $lat, $lng);

    // Check visit exists and is assigned to this user (or user is admin/manager)
    $stmt = $db->prepare("SELECT jv.id, jv.assigned_crew_id, jv.status FROM job_visits jv WHERE jv.id = ?");
    $stmt->execute([$jobId]);
    $job = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$job) {
        throw new Exception('Job not found');
    }

    // Enforce the ownership check promised above — this was previously only fetched,
    // never compared, letting any crew JWT start a timer on any visit company-wide.
    $callerRoleStmt = $db->prepare("SELECT role FROM users WHERE id = ?");
    $callerRoleStmt->execute([$userId]);
    $callerRole = (string)($callerRoleStmt->fetchColumn() ?: '');
    $callerIsAdmin = in_array($callerRole, ['admin', 'manager'], true);
    if (!$callerIsAdmin && !userIsCrewOnVisit((int)$jobId, (int)$userId)) {
        throw new Exception('You are not assigned to this visit');
    }

    // Check no active timer already running for this visit by this user
    $existingStmt = $db->prepare("
        SELECT id FROM job_time_entries
        WHERE visit_id = ? AND user_id = ? AND status = 'active' AND end_time IS NULL
    ");
    $existingStmt->execute([$jobId, $userId]);
    if ($existingStmt->fetch()) {
        throw new Exception('Timer already running for this job');
    }

    // Link to active clock entry if user is clocked in
    $clockEntry = getActiveClockEntry($userId);
    $clockEntryId = $clockEntry ? $clockEntry['id'] : null;

    // Create time entry — use MySQL NOW() so all stored timestamps are consistently in MySQL TZ (EST).
    // The plan_time_log API converts EST→Pacific for display using toPacific().
    $stmt = $db->prepare("
        INSERT INTO job_time_entries (visit_id, user_id, clock_entry_id, start_time, start_lat, start_lng, auto_started)
        VALUES (?, ?, ?, COALESCE(?, NOW()), ?, ?, ?)
    ");
    $stmt->execute([$jobId, $userId, $clockEntryId, $at, $lat, $lng, $autoStarted ? 1 : 0]);
    $entryId = (int)$db->lastInsertId();

    // Update visit status to in_progress if currently scheduled
    if ($job['status'] === 'scheduled') {
        ensurePlanFunctionsLoaded();
        if (function_exists('updateVisitStatus')) {
            updateVisitStatus($jobId, 'in_progress', $userId, $autoStarted ? 'Auto-started via GPS proximity' : 'Timer started manually');
        }
        // The status change stamps NOW(); an offline start keeps its tapped time.
        if ($at !== null) {
            $db->prepare("UPDATE job_visits SET started_at = ? WHERE id = ?")->execute([$at, $jobId]);
        }
    }

    // Log crew location if GPS available
    if ($lat && $lng) {
        $GLOBALS['user'] = ['id' => $userId];
        if (function_exists('logCrewLocation')) {
            logCrewLocation($lat, $lng, $jobId);
        }
    }

    return $entryId;
}

/**
 * Stop a job timer. Returns duration_minutes.
 *
 * Completing ends EVERY active timer on the visit, not just the caller's — a truck login's
 * GPS auto-start or another crew member's timer must not leave the visit stuck in_progress.
 * Pausing ($completeJob = false) stops only the caller's own timer. See VisitTimerStopPolicy.
 * $at = when the stop was tapped (offline replay, via OfflineTime); null = now. A timer is never
 * ended before it started (GREATEST), so a takeover of a later-started timer can't go negative.
 */
function stopJobTimer($jobId, $userId, $lat = null, $lng = null, $notes = null, $completeJob = true, $at = null) {
    require_once APP_ROOT . '/Modules/Team/Services/VisitTimerStopPolicy.php';
    require_once __DIR__ . '/StartLocationRule.php';
    $db = getDB();
    list($lat, $lng) = StartLocationRule::storable(StartLocationRule::trackingOn($db, (int)$userId), $lat, $lng);

    $stmt = $db->prepare("
        SELECT id, user_id FROM job_time_entries
        WHERE visit_id = ? AND status = 'active' AND end_time IS NULL
        ORDER BY start_time DESC
    ");
    $stmt->execute([$jobId]);
    $activeEntries = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $vsStmt = $db->prepare("SELECT status FROM job_visits WHERE id = ?");
    $vsStmt->execute([$jobId]);
    $visitStatus = (string)($vsStmt->fetchColumn() ?: '');

    $plan = VisitTimerStopPolicy::decide((int)$userId, $activeEntries, (bool)$completeJob, $visitStatus);
    if ($plan['error'] !== null) {
        throw new Exception($plan['error']);
    }
    if (!$plan['stop'] && !$plan['complete']) {
        return 0;   // visit already completed, nothing running
    }

    $takeoverNote = null;
    if (count($plan['stop']) > ($plan['own'] !== null ? 1 : 0)) {
        $nameStmt = $db->prepare("SELECT full_name FROM users WHERE id = ?");
        $nameStmt->execute([$userId]);
        $takeoverNote = 'Stopped when ' . ($nameStmt->fetchColumn() ?: "user #{$userId}") . ' completed the visit';
    }

    // Stop the timer(s) — use MySQL NOW() for consistency with start_time storage (both EST).
    $stopStmt = $db->prepare("
        UPDATE job_time_entries
        SET end_time = GREATEST(start_time, COALESCE(?, NOW())),
            duration_minutes = TIMESTAMPDIFF(MINUTE, start_time, GREATEST(start_time, COALESCE(?, NOW()))),
            end_lat = ?,
            end_lng = ?,
            notes = ?,
            status = 'completed'
        WHERE id = ? AND status = 'active' AND end_time IS NULL
    ");
    require_once __DIR__ . '/TimeEntryGuard.php';
    $durStmt = $db->prepare("SELECT duration_minutes, user_id, start_time FROM job_time_entries WHERE id = ?");
    $duration = 0;
    $touchedWeeks = [];   // [user_id => [start_time...]] — every stopped timer's own week
    foreach ($plan['stop'] as $entryId) {
        $isOwn = ($entryId === $plan['own']);
        $entryNotes = $isOwn ? $notes : trim(($notes ? $notes . ' — ' : '') . $takeoverNote);
        // Coordinates go only onto entries whose OWNER has tracking on (completing a shared visit
        // ends other crew members' timers too); the caller's own entry uses the caller's flag.
        $ownerId = $userId;
        foreach ($activeEntries as $ae) {
            if ((int)$ae['id'] === (int)$entryId) { $ownerId = (int)$ae['user_id']; break; }
        }
        list($eLat, $eLng) = ((int)$ownerId === (int)$userId)
            ? [$lat, $lng]
            : StartLocationRule::storable(StartLocationRule::trackingOn($db, (int)$ownerId), $lat, $lng);
        $stopStmt->execute([$at, $at, $eLat, $eLng, $entryNotes, $entryId]);
        if ($stopStmt->rowCount() !== 1) {
            continue;
        }
        TimeEntryGuard::fixDst($db, 'job_time_entries', (int)$entryId);

        $durStmt->execute([$entryId]);
        $durRow = $durStmt->fetch(PDO::FETCH_ASSOC) ?: [];
        $mins = (int)($durRow['duration_minutes'] ?? 0);
        if (!empty($durRow['user_id'])) $touchedWeeks[(int)$durRow['user_id']][] = (string)$durRow['start_time'];
        // Report the caller's own minutes; with no own timer, the longest one ended.
        if ($isOwn || ($plan['own'] === null && $mins > $duration)) {
            $duration = $mins;
        }
    }

    // Complete the visit if requested
    if ($plan['complete']) {
        ensurePlanFunctionsLoaded();
        if (function_exists('updateVisitStatus')) {
            updateVisitStatus($jobId, 'completed', $userId, $notes);
        }
        if ($at !== null) {
            $db->prepare("UPDATE job_visits SET completed_at = ? WHERE id = ?")->execute([$at, $jobId]);
        }

        // Capture labor cost + margin snapshot at completion time
        $vcService = APP_ROOT . '/Modules/Jobs/Services/VisitCompletionService.php';
        if (file_exists($vcService)) {
            require_once $vcService;
            VisitCompletionService::capture((int)$jobId, (int)$userId);
        }
    }

    // Update property visit pattern
    $jobStmt = $db->prepare("SELECT jp.property_id FROM job_visits jv JOIN job_plans jp ON jv.plan_id = jp.id WHERE jv.id = ?");
    $jobStmt->execute([$jobId]);
    $jobRow = $jobStmt->fetch(PDO::FETCH_ASSOC);
    if ($duration > 0 && $jobRow && $jobRow['property_id'] && function_exists('updatePropertyVisitPattern')) {
        updatePropertyVisitPattern($jobRow['property_id'], $userId, $duration);
    }

    // Log GPS departure
    if ($lat && $lng) {
        $GLOBALS['user'] = ['id' => $userId];
        if (function_exists('logCrewLocation')) {
            logCrewLocation($lat, $lng, $jobId);
        }
    }

    // Recalculate the week of every timer stopped here — its owner's, by its start (2026-10-12:
    // this used today's date for the caller only, so a timer stopped for another crew member, or
    // across Sunday midnight, left that week's totals stale).
    foreach ($touchedWeeks as $owner => $starts) {
        TimeEntryGuard::recalcWeeks((int)$owner, $starts);
    }
    if (!$touchedWeeks) ensureTimesheetExists($userId, date('Y-m-d'));

    return $duration;
}

/**
 * Pause a job timer (stop timer but keep job in_progress)
 */
function pauseJobTimer($jobId, $userId, $lat = null, $lng = null) {
    return stopJobTimer($jobId, $userId, $lat, $lng, 'Paused', false);
}

// --- Visit-based aliases (job_plans/job_visits migration) ---

/** @see getActiveJobTimer() — alias using visit terminology */
function getActiveVisitTimer($userId) {
    return getActiveJobTimer($userId);
}

/**
 * The user's running job timer — but only if it is plausibly LIVE.
 *
 * A timer nobody stopped stays 'active' for ever unless stop_orphaned_job_timers runs.
 * Found 2026-09-19: one left running overnight blocked every GPS auto-arrival for its
 * owner (Guard 3 saw "a timer is active"), and would have put their phone in the
 * on-site tracking tier and stamped the next day's fixes onto yesterday's visit.
 * No real job runs 16 hours; older than that is debris, not state.
 */
function getLiveJobTimer(int $userId, int $maxHours = 16): ?array {
    $timer = getActiveJobTimer($userId);
    if (!$timer) {
        return null;
    }
    return ((int)($timer['elapsed_seconds'] ?? 0) <= $maxHours * 3600) ? $timer : null;
}

/** @see startJobTimer() — alias using visit terminology */
function startVisitTimer($visitId, $userId, $lat = null, $lng = null, $autoStarted = false, $at = null, $gpsOptional = false) {
    return startJobTimer($visitId, $userId, $lat, $lng, $autoStarted, $at, $gpsOptional);
}

/** @see stopJobTimer() — alias using visit terminology */
function stopVisitTimer($visitId, $userId, $lat = null, $lng = null, $notes = null, $completeVisit = true, $at = null) {
    return stopJobTimer($visitId, $userId, $lat, $lng, $notes, $completeVisit, $at);
}

/** @see pauseJobTimer() — alias using visit terminology */
function pauseVisitTimer($visitId, $userId, $lat = null, $lng = null) {
    return pauseJobTimer($visitId, $userId, $lat, $lng);
}

/**
 * Ensure a timesheet record exists for the given user and date's week
 */
function ensureTimesheetExists($userId, $date) {
    $db = getDB();

    // Trucks (users.device_type = 'truck') are vehicles, not employees: their clock and
    // job-timer rows stay as the cost record, but they never get a timesheet or go to payroll.
    $typeStmt = $db->prepare("SELECT device_type FROM users WHERE id = ?");
    $typeStmt->execute([$userId]);
    if ($typeStmt->fetchColumn() === 'truck') {
        return;
    }

    // Calculate Monday of the week
    $weekStart = date('Y-m-d', strtotime('monday this week', strtotime($date)));
    $weekEnd = date('Y-m-d', strtotime($weekStart . ' +6 days'));

    // Check if exists
    $stmt = $db->prepare("SELECT id FROM timesheets WHERE user_id = ? AND week_start = ?");
    $stmt->execute([$userId, $weekStart]);
    if ($stmt->fetch()) {
        // Already exists — recalculate totals
        recalculateTimesheetTotals($userId, $weekStart);
        return;
    }

    // Create new timesheet
    $stmt = $db->prepare("
        INSERT INTO timesheets (user_id, week_start, week_end, status)
        VALUES (?, ?, ?, 'pending')
    ");
    $stmt->execute([$userId, $weekStart, $weekEnd]);

    recalculateTimesheetTotals($userId, $weekStart);
}

/**
 * Recalculate timesheet totals from raw clock + job entries
 */
function recalculateTimesheetTotals($userId, $weekStart) {
    $db = getDB();
    $weekEnd = date('Y-m-d', strtotime($weekStart . ' +6 days'));

    // An approved week keeps the totals that were approved — a cron or late stop closing an entry
    // in it must not rewrite them silently (2026-10-12 review). Skip, and leave a trail.
    require_once __DIR__ . '/TimeclockRules.php';
    $st = $db->prepare("SELECT status FROM timesheets WHERE user_id = ? AND week_start = ?");
    $st->execute([$userId, $weekStart]);
    $status = $st->fetchColumn();
    if (!TimeclockRules::mayRecalculateWeek($status === false ? null : (string)$status)) {
        $msg = "Approved timesheet not recalculated (user {$userId}, week {$weekStart}) — reopen it to change its hours";
        error_log('[timesheets] ' . $msg);
        if (function_exists('logActivity')) {
            try { logActivity((int)$userId, null, 'timesheet_recalc_skipped_approved', $msg); } catch (Throwable $e) { /* trail only */ }
        }
        return;
    }

    // Total shift minutes from clock entries
    $stmt = $db->prepare("
        SELECT COALESCE(SUM(total_minutes), 0) as total
        FROM time_clock_entries
        WHERE user_id = ?
          AND DATE(clock_in) BETWEEN ? AND ?
          AND status IN ('completed', 'edited')
    ");
    $stmt->execute([$userId, $weekStart, $weekEnd]);
    $shiftMinutes = (int)$stmt->fetch(PDO::FETCH_ASSOC)['total'];

    // Unpaid breaks (setting breaks_paid = 0) come off the week's paid shift time. Mowology pays
    // breaks, so nothing changes there (BreakService::unpaidMinutes()).
    try {
        require_once dirname(__DIR__, 2) . '/Operations/Services/BreakService.php';
        $brk = new BreakService($db);
        if (!$brk->breaksPaid()) {
            $shiftMinutes = BreakService::paidMinutes($shiftMinutes, $brk->periodForUser((int)$userId, $weekStart, $weekEnd)['unpaid_minutes']);
        }
    } catch (Throwable $e) {
        error_log('[timesheets] break deduction skipped: ' . $e->getMessage());
    }

    // Total job minutes from job time entries
    $stmt = $db->prepare("
        SELECT COALESCE(SUM(duration_minutes), 0) as total
        FROM job_time_entries
        WHERE user_id = ?
          AND DATE(start_time) BETWEEN ? AND ?
          AND status IN ('completed', 'edited')
    ");
    $stmt->execute([$userId, $weekStart, $weekEnd]);
    $jobMinutes = (int)$stmt->fetch(PDO::FETCH_ASSOC)['total'];

    // Travel = shift time minus job time (rough approximation)
    $travelMinutes = max(0, $shiftMinutes - $jobMinutes);

    $stmt = $db->prepare("
        UPDATE timesheets
        SET total_shift_minutes = ?,
            total_job_minutes = ?,
            total_travel_minutes = ?,
            updated_at = NOW()
        WHERE user_id = ? AND week_start = ?
    ");
    $stmt->execute([$shiftMinutes, $jobMinutes, $travelMinutes, $userId, $weekStart]);
}

/**
 * Get ALL jobs for a given date (all crews), for GPS proximity detection.
 * Returns every crew's visits; checkProximityAutoStart() narrows them to the
 * caller's own (assigned_crew_id / stop_crew_id / calendar_stop_crew) before acting.
 */
function getAllJobsForDate($date) {
    $db = getDB();
    $snowGate = snowRunVisitPredicate($db);
    $stmt = $db->prepare("
        SELECT jv.id, jv.visit_number as job_number, jv.status, jv.scheduled_date,
               jv.scheduled_time_start, jv.scheduled_time_end, jv.assigned_crew_id,
               jv.stop_id, cs.crew_id AS stop_crew_id,
               jp.title, jp.service_type, jp.estimated_duration_minutes,
               jp.property_id,
               p.address as property_address, p.city as property_city,
               p.latitude as property_lat, p.longitude as property_lng,
               c.company_name
        FROM job_visits jv
        JOIN job_plans jp ON jv.plan_id = jp.id
        LEFT JOIN calendar_stops cs ON jv.stop_id = cs.id
        LEFT JOIN properties p ON jp.property_id = p.id
        LEFT JOIN company_properties cprop ON jp.property_id = cprop.property_id AND cprop.is_primary = 1
        LEFT JOIN companies c ON cprop.company_id = c.id
        WHERE jv.scheduled_date = ?
          AND jv.status IN ('scheduled', 'in_progress')
          AND {$snowGate['sql']}
        ORDER BY jv.scheduled_time_start ASC
    ");
    $stmt->execute(array_merge([$date], $snowGate['params']));
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Salt & snow route visits are only listed while a run is open (SnowRunGate, 2026-11-03).
 * ['sql' => predicate on alias jv, 'params' => bound values]; '1=1' before migration 1432.
 */
function snowRunVisitPredicate(PDO $db): array {
    try {
        require_once dirname(__DIR__, 2) . '/Schedule/Services/SnowRunGate.php';
        return (new SnowRunGate($db))->visitVisibleSql('jv');
    } catch (Throwable $e) {
        error_log('[timeclock] snow run gate: ' . $e->getMessage());
        return ['sql' => '1=1', 'params' => []];
    }
}

/**
 * Get today's jobs for a specific user.
 * Includes assigned jobs + any non-assigned jobs where the user has an active timer
 * (e.g., they clocked in via GPS proximity at another crew's property).
 */
function getUserJobsForDate($userId, $date) {
    $db = getDB();
    $snowGate = snowRunVisitPredicate($db);
    $stmt = $db->prepare("
        SELECT jv.id, jv.visit_number as job_number, jv.status, jv.scheduled_date,
               jv.scheduled_time_start, jv.scheduled_time_end,
               jp.title, jp.service_type, jp.estimated_duration_minutes,
               p.address as property_address, p.city as property_city,
               p.latitude as property_lat, p.longitude as property_lng,
               c.company_name,
               jte.id as active_timer_id, jte.start_time as timer_start_time,
               TIMESTAMPDIFF(SECOND, jte.start_time, NOW()) AS timer_elapsed_seconds
        FROM job_visits jv
        JOIN job_plans jp ON jv.plan_id = jp.id
        LEFT JOIN properties p ON jp.property_id = p.id
        LEFT JOIN company_properties cprop ON jp.property_id = cprop.property_id AND cprop.is_primary = 1
        LEFT JOIN companies c ON cprop.company_id = c.id
        LEFT JOIN job_time_entries jte ON jte.visit_id = jv.id
            AND jte.user_id = ? AND jte.status = 'active' AND jte.end_time IS NULL
        WHERE jv.scheduled_date = ?
          AND jv.status IN ('scheduled', 'in_progress', 'completed')
          AND (
              jv.assigned_crew_id = ?
              OR jte.id IS NOT NULL
          )
          AND {$snowGate['sql']}
        ORDER BY jv.scheduled_time_start ASC
    ");
    $stmt->execute(array_merge([$userId, $date, $userId], $snowGate['params']));
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Get clock entries for a user within a date range
 */
function getClockEntriesForRange($userId, $startDate, $endDate) {
    $db = getDB();
    $stmt = $db->prepare("
        SELECT *
        FROM time_clock_entries
        WHERE user_id = ?
          AND DATE(clock_in) BETWEEN ? AND ?
          AND status IN ('active', 'completed', 'edited')
        ORDER BY clock_in ASC
    ");
    $stmt->execute([$userId, $startDate, $endDate]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Get job time entries for a user within a date range
 */
function getJobTimeEntriesForRange($userId, $startDate, $endDate) {
    $db = getDB();
    $stmt = $db->prepare("
        SELECT jte.*, jp.title as job_title, jv.visit_number as job_number,
               p.address as property_address, c.company_name
        FROM job_time_entries jte
        JOIN job_visits jv ON jte.visit_id = jv.id
        JOIN job_plans jp ON jv.plan_id = jp.id
        LEFT JOIN properties p ON jp.property_id = p.id
        LEFT JOIN company_properties cprop ON jp.property_id = cprop.property_id AND cprop.is_primary = 1
        LEFT JOIN companies c ON cprop.company_id = c.id
        WHERE jte.user_id = ?
          AND DATE(jte.start_time) BETWEEN ? AND ?
          AND jte.status IN ('completed', 'edited')
        ORDER BY jte.start_time ASC
    ");
    $stmt->execute([$userId, $startDate, $endDate]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Haversine distance between two lat/lng points, in meters.
 */
function haversineDistance(float $lat1, float $lng1, float $lat2, float $lng2): float {
    $R = 6371000; // Earth radius in meters
    $dLat = deg2rad($lat2 - $lat1);
    $dLng = deg2rad($lng2 - $lng1);
    $a = sin($dLat / 2) * sin($dLat / 2)
       + cos(deg2rad($lat1)) * cos(deg2rad($lat2))
       * sin($dLng / 2) * sin($dLng / 2);
    return $R * 2 * atan2(sqrt($a), sqrt(1 - $a));
}

/**
 * Is this visit part of a salt/snow route plan (snow_route_rates)? False when the table
 * does not exist yet, so the proximity check never fails on an older schema.
 */
function visitIsSnowRoute(PDO $db, int $visitId): bool {
    try {
        $stmt = $db->prepare("
            SELECT 1 FROM job_visits jv
            JOIN snow_route_rates r ON r.plan_id = jv.plan_id
            WHERE jv.id = ? LIMIT 1
        ");
        $stmt->execute([$visitId]);
        return $stmt->fetchColumn() !== false;
    } catch (Throwable $e) {
        return false;
    }
}

/**
 * Check if user is within proximity of a scheduled visit and auto-start the timer.
 * Called by crew-location.php on GPS pings and by the one-shot proximity check.
 *
 * @return array|null  Null if no auto-start; otherwise array with visit details
 */
function checkProximityAutoStart(int $userId, float $lat, float $lng, float $accuracy = 50.0, ?array $preloadedVisits = null, bool $requireDwell = true): ?array {
    require_once __DIR__ . '/ProximityAutoStartService.php';

    // Guard 1: master toggle
    $autoArrivalEnabled = getTimeClockSetting('auto_arrival_enabled', '1');
    if ($autoArrivalEnabled !== '1') {
        return null;
    }

    // Guard 1b: this can clock a person in and start recording their location, so it
    // must honour the same opt-in as ping storage. The one-shot proximity_check path
    // in crew-location.php reaches here WITHOUT passing the tracking-flag check.
    $trackStmt = getDB()->prepare("SELECT location_tracking_enabled FROM users WHERE id = ? AND is_active = 1");
    $trackStmt->execute([$userId]);
    if (!(int)$trackStmt->fetchColumn()) {
        return null;
    }

    $proximityMeters = (int)getTimeClockSetting('gps_proximity_meters', '150');

    // Guard 2: GPS accuracy — the fix's error circle must fit inside the fence
    if (!ProximityAutoStartService::accuracyAcceptable($accuracy, $proximityMeters)) {
        return null;
    }

    // Guard 3: no LIVE job timer (a stale one left running for days must not block arrivals)
    // Exception (2026-11-19): salt/snow route stops are worked back to back, so an arrival at
    // another ROUTE visit may still start while the last route timer runs — it is ended below,
    // once a candidate is chosen. Anything else is blocked exactly as before.
    $activeTimer     = getLiveJobTimer($userId);
    $handoverOnly    = false;
    $liveVisitId     = 0;
    $liveIsRoute     = false;
    if ($activeTimer) {
        $liveVisitId = (int)($activeTimer['visit_id'] ?? 0);
        $liveIsRoute = $liveVisitId > 0 && visitIsSnowRoute(getDB(), $liveVisitId);
        if (!$liveIsRoute) {
            return null;
        }
        $handoverOnly = true;
    }

    // Guard 4: cooldown — skip if auto-started in last 5 minutes
    $db = getDB();
    $cooldownStmt = $db->prepare("
        SELECT id FROM job_time_entries
        WHERE user_id = ? AND auto_started = 1
          AND start_time > DATE_SUB(NOW(), INTERVAL 5 MINUTE)
        LIMIT 1
    ");
    $cooldownStmt->execute([$userId]);
    if ($cooldownStmt->fetch()) {
        $handoverOnly = true;   // only a route arrival may start inside the cooldown
    }

    // Race guard for the route exception above: two pings a second apart must never start two
    // stops. Any timer this user started in the last 20 s (any kind) blocks the arrival.
    $raceStmt = $db->prepare("
        SELECT id FROM job_time_entries
        WHERE user_id = ? AND start_time > DATE_SUB(NOW(), INTERVAL 20 SECOND)
        LIMIT 1
    ");
    $raceStmt->execute([$userId]);
    if ($raceStmt->fetch()) {
        return null;
    }

    // Guard 5: get today's visits
    // $preloadedVisits: JWT/mobile callers pass this to skip the session cache entirely.
    // Session-based callers leave it null and get the existing 60s cache behaviour.
    $cacheKey = 'proximity_visits_cache';
    $cacheTsKey = 'proximity_visits_cache_ts';
    $today = date('Y-m-d');

    if ($preloadedVisits !== null) {
        $allVisits = $preloadedVisits;
    } elseif (isset($_SESSION[$cacheKey], $_SESSION[$cacheTsKey])
        && $_SESSION[$cacheTsKey] > time() - 60
        && ($_SESSION['proximity_visits_date'] ?? '') === $today) {
        $allVisits = $_SESSION[$cacheKey];
    } else {
        $allVisits = getAllJobsForDate($today);
        $_SESSION[$cacheKey] = $allVisits;
        $_SESSION[$cacheTsKey] = time();
        $_SESSION['proximity_visits_date'] = $today;
    }

    // Guard 6+7: find nearest scheduled visit within proximity
    // Enhanced: if the property has an arrival border polygon, use point-in-polygon
    // instead of the 150m haversine circle (more accurate for large multi-address sites).
    $allowedTypesStr = getTimeClockSetting('auto_arrival_service_types', '');
    $allowedTypes = array_filter(array_map('trim', explode(',', $allowedTypesStr)));

    $nearest     = null;
    $nearestDist = PHP_FLOAT_MAX;

    // Pre-load arrival borders per property to avoid per-visit queries in the loop
    $arrivalBorderCache = [];
    $geofenceModelPath  = null;
    foreach ([APP_ROOT . '/Modules/Geofence/Models/GeofenceModel.php',
              dirname(dirname(dirname(__DIR__))) . '/app/Modules/Geofence/Models/GeofenceModel.php'] as $p) {
        if (is_file($p)) { $geofenceModelPath = $p; break; }
    }
    if ($geofenceModelPath) {
        require_once $geofenceModelPath;
    }

    // Only the caller's OWN visits may auto-start. Evaluating every crew's visits
    // is what let a drive-by past someone else's job clock a person in.
    $today       = date('Y-m-d');
    $myStopIds   = getStopIdsForCrewMember($userId, $today);
    $leadMinutes = (int)getTimeClockSetting('auto_arrival_lead_minutes', '240');
    $nowTs       = time();
    $candidates  = [];

    // Visits this user was auto-stopped on today because they LEFT the site (fuel run, lunch,
    // parts). Coming back resumes the timer — the visit is still in_progress, never completed
    // by a GPS guess. Keyed by visit id; only when that departure is their latest entry.
    $resumable = [];
    try {
        $resStmt = $db->prepare("
            SELECT jte.visit_id
            FROM job_time_entries jte
            WHERE jte.user_id = ? AND jte.auto_stopped = 1 AND jte.end_time >= CURDATE()
              AND jte.notes LIKE '%left the job site%'
              AND jte.id = (SELECT MAX(j2.id) FROM job_time_entries j2 WHERE j2.visit_id = jte.visit_id AND j2.user_id = jte.user_id)
        ");
        $resStmt->execute([$userId]);
        $resumable = array_flip(array_map('intval', array_column($resStmt->fetchAll(PDO::FETCH_ASSOC), 'visit_id')));
    } catch (Throwable $e) { /* auto_stopped column absent on a very old schema — no resume */ }

    foreach ($allVisits as $visit) {
        $isResume = $visit['status'] === 'in_progress' && isset($resumable[(int)$visit['id']]);
        if ($visit['status'] !== 'scheduled' && !$isResume) continue;
        if (!ProximityAutoStartService::isOwnVisit($visit, $userId, $myStopIds)) continue;
        if (!ProximityAutoStartService::withinWindow(
                $visit['scheduled_date'] ?? $today, $visit['scheduled_time_start'] ?? null, $nowTs, $leadMinutes)) continue;

        $vLat       = $visit['property_lat'] ?? null;
        $vLng       = $visit['property_lng'] ?? null;
        $propertyId = isset($visit['property_id']) ? (int)$visit['property_id'] : 0;

        // Try arrival border polygon first — more accurate than haversine and works
        // even when the property has no geocoded centre point.
        // NOTE: $propertyId is only populated when getAllJobsForDate() includes jp.property_id
        // in its SELECT (which it now does — see fix below).
        $insideBorder = false;
        if ($propertyId && $geofenceModelPath && function_exists('geofenceGetArrivalBorder')) {
            if (!array_key_exists($propertyId, $arrivalBorderCache)) {
                $arrivalBorderCache[$propertyId] = geofenceGetArrivalBorder($propertyId);
            }
            $border = $arrivalBorderCache[$propertyId];
            if ($border && !empty($border['polygon'])) {
                $insideBorder = geofencePointInPolygon($lat, $lng, $border['polygon'], $border['bbox']);
            }
        }

        if ($insideBorder) {
            // Inside a drawn border is definitive — ranked ahead of any radius match.
            $candidates[] = ['visit' => $visit, 'distance' => 0.0, 'inside_border' => true, 'border' => $border];
            continue;
        }

        // Haversine fallback — only possible when the property has geocoded coordinates.
        // Guard sits after the polygon attempt so a drawn border can still match
        // even when lat/lng is missing/null.
        if (!$vLat || !$vLng) continue;

        $dist = haversineDistance($lat, $lng, (float)$vLat, (float)$vLng);
        if ($dist <= $proximityMeters) {
            $candidates[] = ['visit' => $visit, 'distance' => $dist, 'inside_border' => false, 'border' => null];
        }
    }

    if (!$candidates) {
        return null;
    }

    // Prior fixes for the dwell test — loaded once, only when something is in range.
    $priorFixes = [];
    if ($requireDwell) {
        $fixStmt = $db->prepare("
            SELECT latitude AS lat, longitude AS lng,
                   (UNIX_TIMESTAMP() - UNIX_TIMESTAMP(timestamp)) AS age_seconds
            FROM crew_location_history
            WHERE crew_id = ? AND timestamp >= (NOW() - INTERVAL ? SECOND)
              AND is_mock = 0   -- a mock fix never proves dwell (2026-10-12)
            ORDER BY timestamp DESC
            LIMIT 20
        ");
        $fixStmt->execute([$userId, ProximityAutoStartService::DWELL_MAX_AGE_SECONDS]);
        $priorFixes = $fixStmt->fetchAll(PDO::FETCH_ASSOC);
    }

    // Walk candidates best-first and take the first that clears every remaining
    // guard — an ineligible nearest visit no longer blocks the one next door.
    $nearest = null; $nearestDist = 0.0; $visitId = 0; $serviceType = '';
    foreach (ProximityAutoStartService::rank($candidates) as $cand) {
        $v   = $cand['visit'];
        $vid = (int)$v['id'];

        // Guard 8: service type — global allowlist OR per-product auto_clock_in flag
        $type         = $v['service_type'] ?? '';
        $inGlobalList = !empty($allowedTypes) && in_array($type, $allowedTypes);
        $hasPerVisitFlag = false;
        if (!$inGlobalList && function_exists('resolveTrackingRequirements')) {
            $trackReqs       = resolveTrackingRequirements($vid);
            $hasPerVisitFlag = !empty($trackReqs['auto_clock_in']);
        }
        if (!$inGlobalList && !$hasPerVisitFlag) continue;

        // A live timer or the cooldown only yields to a route-to-route arrival.
        if ($handoverOnly && !ProximityAutoStartService::routeHandoverAllowed(
                (bool)$activeTimer, $liveVisitId, $liveIsRoute, visitIsSnowRoute($db, $vid), $vid)) continue;

        // Guard 9: visit not already auto-started today — unless this is a RETURN after an
        // auto-detected departure, which resumes it.
        if (!isset($resumable[$vid])) {
            $alreadyStmt = $db->prepare("
                SELECT id FROM job_time_entries
                WHERE visit_id = ? AND auto_started = 1 AND start_time >= CURDATE()
                LIMIT 1
            ");
            $alreadyStmt->execute([$vid]);
            if ($alreadyStmt->fetch()) continue;
        }

        // Guard 10: dwell — an earlier fix inside the SAME fence. One ping is a drive-by.
        if ($requireDwell) {
            $border = $cand['border'];
            $pLat   = (float)($v['property_lat'] ?? 0);
            $pLng   = (float)($v['property_lng'] ?? 0);
            $inside = static function (float $fLat, float $fLng) use ($border, $pLat, $pLng, $proximityMeters): bool {
                if ($border && !empty($border['polygon'])) {
                    return geofencePointInPolygon($fLat, $fLng, $border['polygon'], $border['bbox']);
                }
                return $pLat && $pLng && haversineDistance($fLat, $fLng, $pLat, $pLng) <= $proximityMeters;
            };
            if (!ProximityAutoStartService::hasDwell($priorFixes, $inside)) continue;
        }

        $nearest = $v; $nearestDist = (float)$cand['distance']; $visitId = $vid; $serviceType = $type;
        break;
    }

    if (!$nearest) {
        return null;
    }

    // Special request gate (inert unless ops_settings.special_requests_enabled): never start the
    // timer silently past a client request this person hasn't read. The gate pushes the request
    // to the crew ("Before you start — …") instead; they read it, tap Got it, then Start.
    $__srGate = APP_ROOT . '/Modules/Operations/Services/SpecialRequestGate.php';
    if (is_file($__srGate)) {
        require_once $__srGate;
        if (SpecialRequestGate::blocksAutoStart(getDB(), (int)$visitId, $userId)) {
            return null;
        }
    }

    // All guards passed. Clock in only now that the timer is known to be startable
    // (own visit, not already running) — and undo the clock-in if the start still
    // fails, so a failed auto-start can never leave someone on the payroll clock.
    $clockInCreated = false;
    $newClockEntryId = null;
    if (!getActiveClockEntry($userId)) {
        try {
            $newClockEntryId = clockIn($userId, $lat, $lng);
            $clockInCreated  = true;
        } catch (Exception $e) {
            // Already clocked in (race condition) — proceed
        }
    }

    try {
        $entryId = startJobTimer($visitId, $userId, $lat, $lng, true);
    } catch (Exception $e) {
        if ($clockInCreated && $newClockEntryId) {
            $db->prepare("DELETE FROM time_clock_entries WHERE id = ? AND user_id = ? AND clock_out IS NULL")
               ->execute([$newClockEntryId, $userId]);
            error_log("checkProximityAutoStart: rolled back auto clock-in {$newClockEntryId} for user {$userId} — " . $e->getMessage());
        }
        return null;
    }

    // Route handover: the new stop is running, so the previous route timer ends now (at this
    // arrival). Started first, ended second — a failed start must never leave the crew with no
    // timer. The old visit stays in_progress for the crew to finish and invoice (pause mode).
    if ($activeTimer) {
        try {
            stopJobTimer($liveVisitId, $userId, $lat, $lng, 'Auto-ended: arrived at next route stop', false);
        } catch (Throwable $e) {
            error_log("checkProximityAutoStart: route handover could not end timer on visit {$liveVisitId} for user {$userId} — " . $e->getMessage());
        }
    }

    // Invalidate session cache so next check sees the updated visit status
    // (No-op for JWT callers who passed $preloadedVisits — they have no session.)
    if ($preloadedVisits === null) {
        unset($_SESSION[$cacheKey]);
    }

    return [
        'visit_id'        => $visitId,
        'job_title'       => $nearest['title'] ?? '',
        'job_number'      => $nearest['job_number'] ?? '',
        'property_address' => $nearest['property_address'] ?? '',
        'service_type'    => $serviceType,
        'distance_meters' => (int)round($nearestDist),
        'entry_id'        => $entryId,
        'clock_in_created' => $clockInCreated,
        'resumed'          => isset($resumable[$visitId]),
    ];
}

/**
 * Format minutes as hours:minutes string (e.g., "7h 30m")
 */
function formatMinutesAsHours($minutes) {
    if ($minutes === null || $minutes < 0) return '0h 0m';
    $h = floor($minutes / 60);
    $m = $minutes % 60;
    return $h . 'h ' . $m . 'm';
}
