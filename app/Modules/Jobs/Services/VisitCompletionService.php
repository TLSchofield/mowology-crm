<?php
declare(strict_types=1);

/**
 * VisitCompletionService
 * ──────────────────────
 * Called whenever a job_visit transitions to status='completed'.
 * Captures a point-in-time labor cost snapshot so profitability
 * remains accurate even after hourly rate changes later.
 *
 * Also upserts a visit_margin_snapshots row with full P&L breakdown.
 *
 * Usage (call after marking visit completed):
 *   require_once APP_ROOT . '/Modules/Jobs/Services/VisitCompletionService.php';
 *   VisitCompletionService::capture($visitId, $completedByUserId);
 */

class VisitCompletionService
{
    /**
     * Capture labor cost snapshot and compute visit margin.
     * Safe to call multiple times — uses INSERT ... ON DUPLICATE KEY UPDATE.
     *
     * @param int $visitId          The job_visits.id that just completed
     * @param int $completedByUserId The user who completed it (for rate lookup)
     */
    public static function capture(int $visitId, int $completedByUserId): void
    {
        try {
            $db = getDB();

            // ── 1. Load visit data ────────────────────────────────────────────
            // Note: jp.contact_id may not exist on all deployments — use
            // LEFT JOIN contacts via property's site_contact_id as fallback
            $stmt = $db->prepare("
                SELECT
                    jv.id,
                    jv.plan_id,
                    jv.assigned_crew_id,
                    jv.actual_duration_minutes,
                    jv.scheduled_date,
                    jv.drive_time_minutes,
                    jp.property_id,
                    jp.service_type,
                    jp.estimated_duration_minutes,
                    COALESCE(p.site_contact_id, NULL) AS contact_id
                FROM job_visits jv
                JOIN job_plans jp ON jp.id = jv.plan_id
                LEFT JOIN properties p ON p.id = jp.property_id
                WHERE jv.id = ?
            ");
            $stmt->execute([$visitId]);
            $visit = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$visit) return;

            // Fill the timer-derived actual before computing the labor snapshot, but never replace a recorded
            // actual or write 0 (Codex review 2026-11-22: a manual 90 minutes became 0 when no timers existed).
            self::fillActualFromTimers($db, $visitId);
            $actualStmt = $db->prepare("SELECT actual_duration_minutes FROM job_visits WHERE id = ?");
            $actualStmt->execute([$visitId]);
            $visit['actual_duration_minutes'] = $actualStmt->fetchColumn();

            // ── 2. Determine which user's rate to use ─────────────────────────
            // Prefer assigned crew; fall back to the completing user.
            $rateUserId = (int)($visit['assigned_crew_id'] ?? $completedByUserId);
            if ($rateUserId <= 0) $rateUserId = $completedByUserId;

            // ── 3. Fetch hourly rate at this moment ───────────────────────────
            $rateStmt = $db->prepare("SELECT hourly_rate FROM users WHERE id = ?");
            $rateStmt->execute([$rateUserId]);
            $rateRow = $rateStmt->fetch(PDO::FETCH_ASSOC);
            $hourlyRate = $rateRow ? (float)($rateRow['hourly_rate'] ?? 0) : 0.0;

            // ── 4. Compute labor cost ─────────────────────────────────────────
            // Real time first: the visit's own actual, then its timer entries (step 12 writes them to the visit
            // only AFTER this step, so the first capture used to miss them). An estimate is a last resort and is
            // ignored when absurd (2026-10-26: eight plans held 100+ hours, charging a $48 mow $9,859 of labor).
            $timerMinutes = 0;
            try {
                $tm = $db->prepare("SELECT COALESCE(SUM(duration_minutes), 0) FROM job_time_entries WHERE visit_id = ? AND status IN ('completed', 'edited')");
                $tm->execute([$visitId]);
                $timerMinutes = (int)$tm->fetchColumn();
            } catch (Throwable $te) {
                // no timer table on this deployment: fall through to the other sources
            }
            $labor = self::resolveLaborMinutes((int)($visit['actual_duration_minutes'] ?? 0), $timerMinutes, (int)($visit['estimated_duration_minutes'] ?? 0));
            $actualMinutes = (int)($labor['minutes'] ?? 0);
            $laborCost = $hourlyRate > 0 && $actualMinutes > 0
                ? round($hourlyRate * ($actualMinutes / 60), 2)
                : null;

            // A subcontracted visit costs what the subcontractor charges, not the rate of whoever accepted the work.
            $subcontractCost = self::subcontractCost($db, $visitId);
            if ($subcontractCost !== null) {
                $hourlyRate = 0.0;
                $laborCost = $subcontractCost > 0 ? $subcontractCost : null;
            }

            // ── 5. Compute drive cost ─────────────────────────────────────────
            $driveMinutes = (int)($visit['drive_time_minutes'] ?? 0);
            $driveCost    = null;
            if ($driveMinutes > 0) {
                $rateRow2 = $db->query("SELECT setting_value FROM ops_settings WHERE setting_key = 'drive_cost_per_minute'")->fetch(PDO::FETCH_ASSOC);
                $driveRate = $rateRow2 ? (float)$rateRow2['setting_value'] : 0.75;
                $driveCost = round($driveRate * $driveMinutes, 2);
            }

            // ── 6. Write snapshot columns onto job_visits ─────────────────────
            $updateStmt = $db->prepare("
                UPDATE job_visits
                SET labor_rate_snapshot = ?,
                    labor_cost_snapshot = ?,
                    drive_cost_snapshot = ?
                WHERE id = ?
                  AND labor_cost_snapshot IS NULL
            ");
            $updateStmt->execute([$hourlyRate ?: null, $laborCost, $driveCost, $visitId]);

            // ── 7. Get quoted revenue for this visit ──────────────────────────
            // Try invoice line items first, then fall back to plan's quote total / visit count.
            $quotedAmount = null;
            try {
                $quotedAmount = self::resolveQuotedAmount($db, $visitId, (int)$visit['plan_id']);
            } catch (Throwable $qaErr) {
                // Fallback: use plan's price_per_visit directly
                $ppvStmt = $db->prepare("SELECT price_per_visit FROM job_plans WHERE id = ?");
                $ppvStmt->execute([(int)$visit['plan_id']]);
                $ppv = $ppvStmt->fetchColumn();
                $quotedAmount = $ppv ? (float)$ppv : null;
            }

            // ── 8. Get actual material cost ───────────────────────────────────
            $materialCost = null;
            try {
                $materialCost = self::resolveMaterialCost($db, $visitId);
            } catch (Throwable $matErr) {
                // expenses.visit_id or total_amount may not exist — graceful skip
            }

            // ── 9. Compute gross margin ───────────────────────────────────────
            $grossMargin = null;
            $marginPct   = null;
            // Unknown labor means unknown margin: subtracting nothing would report a made-up 100%.
            if ($quotedAmount !== null && $laborCost !== null) {
                $totalCost   = ($laborCost ?? 0) + ($materialCost ?? 0) + ($driveCost ?? 0);
                $grossMargin = round($quotedAmount - $totalCost, 2);
                $marginPct   = $quotedAmount > 0
                    ? round($grossMargin / $quotedAmount * 100, 2)
                    : null;
            }

            // ── 10. Upsert margin snapshot ────────────────────────────────────
            $upsertStmt = $db->prepare("
                INSERT INTO visit_margin_snapshots
                    (visit_id, plan_id, contact_id, property_id, visit_date,
                     service_type, quoted_amount, labor_cost, material_cost,
                     drive_cost, gross_margin, margin_pct)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE
                    quoted_amount  = VALUES(quoted_amount),
                    labor_cost     = VALUES(labor_cost),
                    material_cost  = VALUES(material_cost),
                    drive_cost     = VALUES(drive_cost),
                    gross_margin   = VALUES(gross_margin),
                    margin_pct     = VALUES(margin_pct),
                    computed_at    = NOW()
            ");
            $upsertStmt->execute([
                $visitId,
                $visit['plan_id'],
                $visit['contact_id'],
                $visit['property_id'],
                $visit['scheduled_date'],
                $visit['service_type'],
                $quotedAmount,
                $laborCost,
                $materialCost,
                $driveCost,
                $grossMargin,
                $marginPct,
            ]);

            // ── 11. Log low-margin warning ────────────────────────────────────
            if ($marginPct !== null && $marginPct < 20) {
                error_log(sprintf(
                    '[VisitCompletion] LOW MARGIN — visit #%d: margin=%.1f%% (quoted=%.2f labor=%.2f material=%.2f drive=%.2f)',
                    $visitId,
                    $marginPct,
                    $quotedAmount ?? 0,
                    $laborCost ?? 0,
                    $materialCost ?? 0,
                    $driveCost ?? 0
                ));
            }

            // ── 12. Fill job_visits.actual_duration_minutes from timer entries ─
            // Only when the visit has no actual yet, and only with a real timer total. It used to overwrite a
            // measured actual with the timer sum, or with 0 when there were no entries, so a retry of capture
            // charged different labor than the first run (Codex review 2026-10-26).
            if ($timerMinutes > 0) {
                $db->prepare("
                    UPDATE job_visits
                    SET actual_duration_minutes = ?
                    WHERE id = ? AND (actual_duration_minutes IS NULL OR actual_duration_minutes <= 0)
                ")->execute([$timerMinutes, $visitId]);
            }

            // ── 12b. Compute work-zone time attribution from GPS pings ────────────
            // Derives per-zone in_seconds from classified job_location_samples.
            // Safe to call even if no zones are drawn — exits early.
            $geoModelPath = APP_ROOT . '/Modules/Geofence/Models/GeofenceModel.php';
            if (is_file($geoModelPath) && $visit['property_id']) {
                require_once $geoModelPath;
                if (function_exists('geofenceComputeZoneSessions')) {
                    try {
                        geofenceComputeZoneSessions($visitId, (int)$visit['property_id']);
                    } catch (Throwable $ze) {
                        error_log('[VisitCompletionService] Zone session compute failed for visit ' . $visitId . ': ' . $ze->getMessage());
                    }
                }
            }

            // Plan lengths are set only by Otto's review, on the owner's tap (2026-11-05).

        } catch (Throwable $e) {
            // Never let this block visit completion — just log
            error_log('[VisitCompletionService] Error capturing snapshot for visit ' . $visitId . ': ' . $e->getMessage());
        }
    }

    /** A plan estimate longer than this is a data error, not a plan (8 hours for one visit). */
    public const MAX_ESTIMATE_MINUTES = 480;
    /**
     * Measured time longer than this for one visit is a forgotten timer (40 hours). A crew's timers add up (five
     * people for eight hours is 2,400 minutes), so the cap is far above one person's day.
     */
    public const MAX_ACTUAL_MINUTES = 2400;

    /**
     * Which minutes may be charged as labor for one visit.
     *   1. the visit's own actual minutes, 2. the sum of its timer entries, 3. the plan's estimate;
     * a source is skipped when it is empty or implausible, and when none is usable the labor is UNKNOWN (null),
     * never a guess. Pure: no database.
     * @return array{minutes:?int, source:string} source: actual | timer | estimate | none
     */
    public static function resolveLaborMinutes(int $actual, int $timer, int $estimate): array
    {
        if ($actual > 0 && $actual <= self::MAX_ACTUAL_MINUTES) { return ['minutes' => $actual, 'source' => 'actual']; }
        if ($timer > 0 && $timer <= self::MAX_ACTUAL_MINUTES)   { return ['minutes' => $timer, 'source' => 'timer']; }
        if ($estimate > 0 && $estimate <= self::MAX_ESTIMATE_MINUTES) { return ['minutes' => $estimate, 'source' => 'estimate']; }
        return ['minutes' => null, 'source' => 'none'];
    }

    /** Measured time this long on a small job is a timer left running and closed at 12 hours (Tim, 2026-10-26). */
    public const SUSPECT_TIMER_MINUTES = 600;
    public const SUSPECT_TIMER_MAX_QUOTE = 200.0;

    /**
     * True when measured minutes are almost certainly a forgotten timer: 10+ hours on a job quoted under $200.
     * Used by the margin repair to leave such labor UNKNOWN rather than show a false loss. Pure: no database.
     */
    public static function isSuspectTimer(int $measuredMinutes, ?float $quoted): bool
    {
        return $measuredMinutes >= self::SUSPECT_TIMER_MINUTES && $quoted !== null && $quoted < self::SUSPECT_TIMER_MAX_QUOTE;
    }

    /**
     * Resolve quoted revenue for a visit.
     * Checks invoice_line_items first, falls back to plan-level quote total.
     */
    private static function resolveQuotedAmount(PDO $db, int $visitId, int $planId): ?float
    {
        // Try: invoice line items tied to this visit
        $stmt = $db->prepare("
            SELECT SUM(ili.total) as total
            FROM invoice_line_items ili
            JOIN invoices i ON i.id = ili.invoice_id
            WHERE ili.visit_id = ?
              AND i.status NOT IN ('cancelled', 'draft')
        ");
        $stmt->execute([$visitId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row && $row['total'] !== null) {
            return (float)$row['total'];
        }

        // Fallback: plan's price_per_visit or quote total ÷ completed visits
        $stmt = $db->prepare("
            SELECT
                jp.price_per_visit,
                q.total_amount,
                (SELECT COUNT(*) FROM job_visits jv2
                 WHERE jv2.plan_id = jp.id AND jv2.status = 'completed') AS completed_count
            FROM job_plans jp
            LEFT JOIN quotes q ON q.id = jp.quote_id
            WHERE jp.id = ?
        ");
        $stmt->execute([$planId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            if ($row['price_per_visit'] > 0) {
                return (float)$row['price_per_visit'];
            }
            if ($row['total_amount'] > 0 && $row['completed_count'] > 0) {
                return round((float)$row['total_amount'] / (int)$row['completed_count'], 2);
            }
        }

        return null;
    }

    /**
     * Resolve actual material cost for a visit from expenses.
     */
    private static function subcontractCost(PDO $db, int $visitId): ?float
    {
        try {
            $stmt = $db->prepare("
                SELECT COALESCE(bill_amount, agreed_amount, 0)
                FROM subcontract_jobs
                WHERE visit_id = ? AND revoked_at IS NULL AND work_status = 'finished'
                ORDER BY id DESC LIMIT 1
            ");
            $stmt->execute([$visitId]);
            $cost = $stmt->fetchColumn();
            return $cost === false ? null : (float)$cost;
        } catch (Throwable $e) {
            return null; // table not on this business yet
        }
    }

    private static function resolveMaterialCost(PDO $db, int $visitId): ?float
    {
        $stmt = $db->prepare("
            SELECT SUM(e.total_amount) as total
            FROM expenses e
            WHERE e.visit_id = ?
              AND e.accounting_category = 'Materials'
              AND e.status NOT IN ('rejected')
        ");
        $stmt->execute([$visitId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row && $row['total'] !== null ? (float)$row['total'] : null;
    }

    /** Sets job_visits.actual_duration_minutes from completed timers only when none is recorded and the timers total more than 0. */
    public static function fillActualFromTimers(PDO $db, int $visitId): void
    {
        $db->prepare("
            UPDATE job_visits
            SET actual_duration_minutes = (
                SELECT COALESCE(SUM(duration_minutes), 0)
                FROM job_time_entries
                WHERE visit_id = ? AND status IN ('completed', 'edited')
            )
            WHERE id = ?
              AND (actual_duration_minutes IS NULL OR actual_duration_minutes <= 0)
              AND (
                SELECT COALESCE(SUM(duration_minutes), 0)
                FROM job_time_entries
                WHERE visit_id = ? AND status IN ('completed', 'edited')
              ) > 0
        ")->execute([$visitId, $visitId, $visitId]);
    }
}
