<?php
declare(strict_types=1);

require_once __DIR__ . '/TimesheetWeekService.php';
require_once __DIR__ . '/TimesheetApprovalService.php';
require_once __DIR__ . '/TimesheetReopenService.php';
require_once __DIR__ . '/TimeEntryGuard.php';
require_once __DIR__ . '/../../Expenses/Services/ClosedBooks.php';

/**
 * TimesheetOwnerMobileService — the owner's weekly timesheet review on the phone (2026-11-29).
 *
 * Reads: the week as people x days (TimesheetWeekService::forWeek, the desktop's grid) shaped for a phone; HOURS ONLY, never a
 * pay rate or gross pay. Writes go through the desktop's own services so the rules cannot drift:
 *   approve / approveMany -> TimesheetApprovalService (not your own week, no shift or job timer still running, totals recalculated,
 *                            a guarded UPDATE so a second tap changes nothing);
 *   reopen                -> TimesheetReopenService (admin/manager, not your own week, a reason; back to "waiting for approval";
 *                            reason kept in the review notes and the activity log), plus, for the phone, a refusal when the week
 *                            ends before the books-closed date.
 * A week is "locked" when its timesheet is approved: that is what is paid. There is no separate payroll lock.
 *
 * Never returns raw exception text. No namespace / no autoloader.
 */
class TimesheetOwnerMobileService
{
    private PDO $db;
    /** @var array<string,callable> */
    private array $deps;

    /** @param array $deps seams: approval(PDO):TimesheetApprovalService, closedBefore():?string, week(PDO,string):array */
    public function __construct(PDO $db, array $deps = [])
    {
        $this->db = $db;
        $this->deps = $deps;
    }

    /** A plain refusal message to a machine code. Pure. */
    public static function refusalCode(string $message): string
    {
        $m = strtolower($message);
        if (strpos($m, 'your own') !== false) return 'own_timesheet';
        if (strpos($m, 'not found') !== false) return 'not_found';
        if (strpos($m, 'still clocked in') !== false || strpos($m, 'still running') !== false) return 'open_timer';
        if (strpos($m, 'already') !== false) return 'already_status';
        if (strpos($m, 'changed while') !== false) return 'changed';
        if (strpos($m, 'say why') !== false) return 'reason_required';
        if (strpos($m, 'only an admin or manager') !== false) return 'forbidden';
        return 'refused';
    }

    /** HTTP status for a refusal code. Pure. */
    public static function statusFor(string $code): int
    {
        return ['not_found' => 404, 'forbidden' => 403, 'reason_required' => 422][$code] ?? 409;
    }

    // ── Reads ───────────────────────────────────────────────────────────────────

    /**
     * @return array{week_start:string,week_end:string,people:array,totals:array}
     */
    public function week(string $weekStart, int $actorId): array
    {
        $grid = isset($this->deps['week']) ? ($this->deps['week'])($this->db, $weekStart) : TimesheetWeekService::forWeek($this->db, $weekStart);
        $raw = $this->rawStatuses(array_map(static function ($p) { return (int)($p['timesheet_id'] ?? 0); }, $grid['people']));
        $closed = $this->closedBefore();
        $weekClosed = $closed !== null && $grid['week_start'] < $closed;
        $people = [];
        foreach ($grid['people'] as $p) {
            $people[] = $this->person($p, $raw[(int)($p['timesheet_id'] ?? 0)] ?? null, $actorId, $weekClosed, false);
        }
        return ['week_start' => $grid['week_start'], 'week_end' => $grid['week_end'], 'people' => $people,
                'totals' => $grid['totals'], 'books_closed' => $weekClosed];
    }

    /** One person's week with every shift and job timer, or null when the timesheet is not found. */
    public function detail(int $timesheetId, int $actorId): ?array
    {
        $s = $this->db->prepare("SELECT id, user_id, week_start, status, reviewer_notes FROM timesheets WHERE id = ?");
        $s->execute([$timesheetId]);
        $ts = $s->fetch(PDO::FETCH_ASSOC);
        if (!$ts) return null;
        $grid = isset($this->deps['week']) ? ($this->deps['week'])($this->db, (string)$ts['week_start']) : TimesheetWeekService::forWeek($this->db, (string)$ts['week_start']);
        foreach ($grid['people'] as $p) {
            if ((int)($p['timesheet_id'] ?? 0) === $timesheetId) {
                $closed = $this->closedBefore();
                $out = $this->person($p, $ts, $actorId, $closed !== null && $grid['week_start'] < $closed, true);
                $out['reviewer_notes'] = (string)($ts['reviewer_notes'] ?? '');
                $out['week_start'] = $grid['week_start'];
                $out['week_end'] = $grid['week_end'];
                return $out;
            }
        }
        return null;
    }

    // ── Writes ──────────────────────────────────────────────────────────────────

    public function approve(int $timesheetId, array $actor, ?string $notes): array
    {
        try {
            $why = $this->approval()->approve($timesheetId, (int)$actor['id'], $notes !== null && trim($notes) !== '' ? mb_substr(trim($notes), 0, 500) : null);
            if ($why !== null) return $this->refuse($why);
            return ['success' => true, 'status' => 200, 'timesheet' => ['id' => $timesheetId, 'status' => $this->statusOf($timesheetId)]];
        } catch (Throwable $e) {
            error_log('[TimesheetOwnerMobile] approve ' . $timesheetId . ': ' . $e->getMessage());
            return ['success' => false, 'status' => 500, 'code' => 'server_error', 'error' => 'Something went wrong. Check the week before trying again.'];
        }
    }

    /** @param int[] $ids */
    public function approveMany(array $ids, array $actor): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static function ($i) { return $i > 0; })));
        if (!$ids) return ['success' => false, 'status' => 422, 'code' => 'nothing_chosen', 'error' => 'Choose at least one timesheet.'];
        if (count($ids) > 50) return ['success' => false, 'status' => 422, 'code' => 'too_many', 'error' => 'Choose fewer timesheets at once.'];
        $approved = []; $refused = [];
        foreach ($ids as $id) {
            $r = $this->approve($id, $actor, null);
            if ($r['success']) $approved[] = $id;
            else $refused[$id] = ['code' => $r['code'], 'message' => $r['error']];
        }
        return ['success' => true, 'status' => 200, 'approved' => $approved, 'refused' => (object)$refused];
    }

    public function reopen(int $timesheetId, array $actor, string $reason): array
    {
        try {
            $s = $this->db->prepare("SELECT week_start FROM timesheets WHERE id = ?");
            $s->execute([$timesheetId]);
            $week = $s->fetchColumn();
            if ($week === false) return $this->refuse('That timesheet was not found.');
            $closed = $this->closedBefore();
            if ($closed !== null && (string)$week < $closed) {   // any day of the week before the closed date is filed
                return ['success' => false, 'status' => 409, 'code' => 'closed_period',
                        'error' => 'That week is in a period whose books are closed. Ask your accountant before reopening it.'];
            }
            $why = TimesheetReopenService::reopen($this->db, $timesheetId, $actor, $reason);
            if ($why !== null) return $this->refuse($why);
            return ['success' => true, 'status' => 200, 'timesheet' => ['id' => $timesheetId, 'status' => $this->statusOf($timesheetId)]];
        } catch (Throwable $e) {
            error_log('[TimesheetOwnerMobile] reopen ' . $timesheetId . ': ' . $e->getMessage());
            return ['success' => false, 'status' => 500, 'code' => 'server_error', 'error' => 'Something went wrong. Nothing was changed.'];
        }
    }

    // ── Internals ───────────────────────────────────────────────────────────────

    private function person(array $p, ?array $raw, int $actorId, bool $weekClosed, bool $withDays): array
    {
        $status = (string)($raw['status'] ?? '');
        $isSelf = (int)$p['user_id'] === $actorId;
        $reason = null;
        $can = false;
        if (!$raw) {
            $reason = 'Not submitted yet.';
        } elseif ($status === 'approved') {
            $reason = 'Already approved.';
        } elseif ($isSelf) {
            $reason = TimesheetApprovalService::selfRefusal((int)$p['user_id'], $actorId);
        } elseif ($why = TimeEntryGuard::approveRefusal($this->db, (int)$p['user_id'], (string)($raw['week_start'] ?? ''))) {
            $reason = $why;
        } else {
            $can = in_array($status, TimesheetApprovalService::APPROVABLE, true);
            if (!$can) $reason = 'This week cannot be approved yet.';
        }
        $out = [
            'timesheet_id' => $p['timesheet_id'], 'user_id' => (int)$p['user_id'], 'name' => (string)$p['name'], 'initials' => (string)$p['initials'],
            'status' => (string)$p['status'], 'status_word' => (string)$p['status_word'],
            'total_min' => (int)$p['total_min'], 'regular_min' => (int)$p['regular_min'], 'ot_min' => (int)$p['ot_min'],
            'flags' => $p['flags'], 'is_self' => $isSelf, 'locked' => !empty($p['locked']),
            'can_approve' => $can, 'approve_blocked_reason' => $can ? null : $reason,
            'can_reopen' => $status === 'approved' && !$isSelf && !$weekClosed,
            'days' => array_map(static function ($d) {
                return ['date' => $d['date'], 'minutes' => (int)$d['shift_min'], 'job_minutes' => (int)$d['job_min']];
            }, array_values($p['days'])),
        ];
        if ($withDays) {
            $out['day_detail'] = array_map([self::class, 'dayView'], array_values($p['days']));
        }
        return $out;   // rate and gross pay are never sent
    }

    /** One day with its shifts and job timers: named fields only, so nothing pay-related can ride along from the desktop grid. Pure. */
    public static function dayView(array $d): array
    {
        $entries = []; $jobs = [];
        foreach ((array)($d['entries'] ?? []) as $e) {
            $entries[] = ['id' => (int)$e['id'], 'in' => (string)$e['in'], 'out' => $e['out'] ?? null, 'minutes' => (int)$e['minutes'],
                          'status' => (string)$e['status'], 'notes' => (string)$e['notes'], 'next_day' => !empty($e['next_day'])];
        }
        foreach ((array)($d['jobs'] ?? []) as $j) {
            $jobs[] = ['id' => (int)$j['id'], 'start' => (string)$j['start'], 'end' => $j['end'] ?? null, 'minutes' => (int)$j['minutes'],
                       'title' => (string)$j['title'], 'number' => (string)$j['number'], 'address' => (string)$j['address'], 'next_day' => !empty($j['next_day'])];
        }
        return ['date' => (string)$d['date'], 'shift_min' => (int)$d['shift_min'], 'job_min' => (int)$d['job_min'],
                'anomaly_min' => (int)$d['anomaly_min'], 'open' => !empty($d['open']), 'entries' => $entries, 'jobs' => $jobs];
    }

    /** @return array<int,array> timesheet id => row */
    private function rawStatuses(array $ids): array
    {
        $ids = array_values(array_filter($ids, static function ($i) { return $i > 0; }));
        if (!$ids) return [];
        $in = implode(',', array_fill(0, count($ids), '?'));
        $s = $this->db->prepare("SELECT id, user_id, week_start, status FROM timesheets WHERE id IN ($in)");
        $s->execute($ids);
        $out = [];
        foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $r) $out[(int)$r['id']] = $r;
        return $out;
    }

    private function statusOf(int $id): string
    {
        $s = $this->db->prepare("SELECT status FROM timesheets WHERE id = ?");
        $s->execute([$id]);
        return (string)$s->fetchColumn();
    }

    private function refuse(string $message): array
    {
        $code = self::refusalCode($message);
        return ['success' => false, 'status' => self::statusFor($code), 'code' => $code, 'error' => $message];
    }

    private function approval(): TimesheetApprovalService
    {
        return isset($this->deps['approval']) ? ($this->deps['approval'])($this->db) : new TimesheetApprovalService($this->db);
    }

    private function closedBefore(): ?string
    {
        if (isset($this->deps['closedBefore'])) return ($this->deps['closedBefore'])();
        return ClosedBooks::before($this->db);
    }
}
