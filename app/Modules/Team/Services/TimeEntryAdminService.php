<?php
declare(strict_types=1);

require_once __DIR__ . '/TimeEntryGuard.php';
require_once __DIR__ . '/TimeclockRules.php';
require_once __DIR__ . '/../../Expenses/Services/ClosedBooks.php';

/**
 * TimeEntryAdminService — an owner or manager adds, edits or voids one crew shift (clock punch) from the phone (2026-11-29).
 *
 * The same rules as the desktop's Team/Api/time-entry-edit.php (which stays as it is; pointing it here is a follow-up):
 * an approved week is refused (reopen it first, TimeEntryGuard::refusal), a shift may not overlap another of the same person,
 * only an admin changes their own time (TimeclockRules::canEditTimeOf), a manual shift needs a clock-out after the clock-in,
 * and every week the change touches is recalculated. Added for the phone: a week that ends before the books-closed date is
 * refused, a shift over 24 hours is refused as a slip of the finger, and an audit line names who changed what.
 * Job-timer entries are not edited from here.
 *
 * Never returns raw exception text. No namespace / no autoloader.
 */
class TimeEntryAdminService
{
    public const MAX_SHIFT_MINUTES = 1440;

    private PDO $db;
    /** @var array<string,callable> */
    private array $deps;

    /** @param array $deps seams: recalc(int,array):void, closedBefore():?string, log(int,string,string):void */
    public function __construct(PDO $db, array $deps = [])
    {
        $this->db = $db;
        $this->deps = $deps;
    }

    /** 'Y-m-d H:i:s' from "Y-m-d H:i", "Y-m-dTH:i" or with seconds, else null. Pure. */
    public static function parseWhen($raw): ?string
    {
        $v = trim((string)$raw);
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})[T ](\d{2}):(\d{2})(?::(\d{2}))?$/', $v, $m)) return null;
        if (!checkdate((int)$m[2], (int)$m[3], (int)$m[1]) || (int)$m[4] > 23 || (int)$m[5] > 59 || (int)($m[6] ?? 0) > 59) return null;
        return sprintf('%04d-%02d-%02d %02d:%02d:%02d', $m[1], $m[2], $m[3], $m[4], $m[5], (int)($m[6] ?? 0));
    }

    /** @param array{id:int|string,role?:string} $actor */
    public function add(array $actor, array $in): array
    {
        return $this->guarded(function () use ($actor, $in) {
            $userId = (int)($in['user_id'] ?? 0);
            $clockIn = self::parseWhen($in['clock_in'] ?? '');
            $clockOut = self::parseWhen($in['clock_out'] ?? '');
            if ($userId <= 0 || $clockIn === null) return self::refuse(422, 'bad_time', 'Choose a person and a start time.');
            if ($clockOut === null) return self::refuse(422, 'bad_time', 'A manual shift needs an end time.');
            if (!$this->userExists($userId)) return self::refuse(404, 'not_found', 'That person was not found.');
            if (!TimeclockRules::canEditTimeOf((string)($actor['role'] ?? ''), (int)$actor['id'], $userId)) {
                return self::refuse(403, 'own_time', 'Only an admin can change their own time.');
            }
            $minutes = TimeclockRules::minutesBetween($clockIn, $clockOut);
            if ($minutes <= 0) return self::refuse(422, 'bad_time', 'The end time must be after the start time.');
            if ($minutes > self::MAX_SHIFT_MINUTES) return self::refuse(422, 'too_long', 'A shift cannot be longer than 24 hours.');
            if ($why = $this->weekRefusal($userId, [$clockIn, $clockOut])) return $why;
            if ($clash = TimeEntryGuard::overlapping($this->db, $userId, $clockIn, $clockOut)) return $this->overlap($clash);

            $this->db->prepare("INSERT INTO time_clock_entries (user_id, clock_in, clock_out, total_minutes, notes, status, edited_by, edited_at)
                                VALUES (?, ?, ?, ?, ?, 'completed', ?, ?)")
                ->execute([$userId, $clockIn, $clockOut, $minutes, self::notes($in), (int)$actor['id'], $this->now()]);
            $entryId = (int)$this->db->lastInsertId();
            $this->recalc($userId, [$clockIn]);
            $this->log((int)$actor['id'], 'Added time entry #' . $entryId . ' from the phone', "User #{$userId}: {$clockIn} to {$clockOut}");
            return $this->ok($userId, $clockIn, $entryId);
        });
    }

    public function edit(array $actor, array $in): array
    {
        return $this->guarded(function () use ($actor, $in) {
            $entryId = (int)($in['entry_id'] ?? 0);
            $clockIn = self::parseWhen($in['clock_in'] ?? '');
            if ($entryId <= 0 || $clockIn === null) return self::refuse(422, 'bad_time', 'Choose the shift and a start time.');
            $entry = $this->entry($entryId);
            if (!$entry) return self::refuse(404, 'not_found', 'That shift was not found or was already removed.');
            $userId = (int)$entry['user_id'];
            if (!TimeclockRules::canEditTimeOf((string)($actor['role'] ?? ''), (int)$actor['id'], $userId)) {
                return self::refuse(403, 'own_time', 'Only an admin can change their own time.');
            }
            $rawOut = trim((string)($in['clock_out'] ?? ''));
            $clockOut = $rawOut === '' ? null : self::parseWhen($rawOut);
            if ($rawOut !== '' && $clockOut === null) return self::refuse(422, 'bad_time', 'That end time is not a real time.');
            if ($clockOut === null && $entry['status'] !== 'active') return self::refuse(422, 'bad_time', 'A finished shift needs an end time.');
            $minutes = null;
            if ($clockOut !== null) {
                $minutes = TimeclockRules::minutesBetween($clockIn, $clockOut);
                if ($minutes < 0) return self::refuse(422, 'bad_time', 'The end time must be after the start time.');
                if ($minutes > self::MAX_SHIFT_MINUTES) return self::refuse(422, 'too_long', 'A shift cannot be longer than 24 hours.');
            }
            if ($why = $this->weekRefusal($userId, [(string)$entry['clock_in'], $clockIn, $clockOut])) return $why;
            if ($clash = TimeEntryGuard::overlapping($this->db, $userId, $clockIn, $clockOut, $entryId)) return $this->overlap($clash);

            $this->db->prepare("UPDATE time_clock_entries SET clock_in = ?, clock_out = ?, total_minutes = ?, notes = ?, status = ?, edited_by = ?, edited_at = ? WHERE id = ?")
                ->execute([$clockIn, $clockOut, $minutes, self::notes($in), $clockOut !== null ? 'edited' : 'active', (int)$actor['id'], $this->now(), $entryId]);
            $this->recalc($userId, [(string)$entry['clock_in'], $clockIn]);
            $this->log((int)$actor['id'], 'Edited time entry #' . $entryId . ' from the phone',
                "User #{$userId}: was {$entry['clock_in']} to " . ($entry['clock_out'] ?: 'running') . ", now {$clockIn} to " . ($clockOut ?: 'running'));
            return $this->ok($userId, $clockIn, $entryId);
        });
    }

    public function void(array $actor, array $in): array
    {
        return $this->guarded(function () use ($actor, $in) {
            $entryId = (int)($in['entry_id'] ?? 0);
            $entry = $entryId > 0 ? $this->entry($entryId) : null;
            if (!$entry) return self::refuse(404, 'not_found', 'That shift was not found or was already removed.');
            $userId = (int)$entry['user_id'];
            if (!TimeclockRules::canEditTimeOf((string)($actor['role'] ?? ''), (int)$actor['id'], $userId)) {
                return self::refuse(403, 'own_time', 'Only an admin can change their own time.');
            }
            if ($why = $this->weekRefusal($userId, [(string)$entry['clock_in']])) return $why;
            $this->db->prepare("UPDATE time_clock_entries SET status = 'void', edited_by = ?, edited_at = ? WHERE id = ? AND status <> 'void'")
                ->execute([(int)$actor['id'], $this->now(), $entryId]);
            $this->recalc($userId, [(string)$entry['clock_in']]);
            $this->log((int)$actor['id'], 'Removed time entry #' . $entryId . ' from the phone', "User #{$userId}: {$entry['clock_in']} to " . ($entry['clock_out'] ?: 'running'));
            return $this->ok($userId, (string)$entry['clock_in'], $entryId);
        });
    }

    // ── Internals ───────────────────────────────────────────────────────────────

    private function guarded(callable $fn): array
    {
        try {
            return $fn();
        } catch (Throwable $e) {
            error_log('[TimeEntryAdmin] ' . $e->getMessage());
            return self::refuse(500, 'server_error', 'The change could not be saved. Check the week before trying again.');
        }
    }

    /** An approved week or a closed period refuses the change; null when it may go ahead. */
    private function weekRefusal(int $userId, array $whens): ?array
    {
        $whens = array_values(array_filter($whens, static function ($w) { return $w !== null && $w !== ''; }));
        if ($why = TimeEntryGuard::refusal($this->db, $userId, $whens)) return self::refuse(409, 'week_approved', $why);
        $closed = $this->closedBefore();
        if ($closed !== null) {
            foreach (TimeclockRules::weekStarts($whens) as $monday) {
                if (date('Y-m-d', strtotime($monday . ' +6 days')) < $closed) {
                    return self::refuse(409, 'closed_period', 'That week is in a period whose books are closed. Ask your accountant before changing it.');
                }
            }
        }
        return null;
    }

    private function overlap(array $clash): array
    {
        return self::refuse(409, 'overlap', 'That overlaps another shift (' . date('M j g:i a', strtotime((string)$clash['clock_in']))
            . ($clash['clock_out'] ? ' to ' . date('g:i a', strtotime((string)$clash['clock_out'])) : ', still running') . '). Change that one instead.');
    }

    private function ok(int $userId, string $when, int $entryId): array
    {
        $week = TimeclockRules::weekStart($when);
        $s = $this->db->prepare("SELECT id, status, total_shift_minutes, total_job_minutes FROM timesheets WHERE user_id = ? AND week_start = ?");
        $s->execute([$userId, $week]);
        $t = $s->fetch(PDO::FETCH_ASSOC) ?: null;
        return ['success' => true, 'status' => 200, 'entry_id' => $entryId, 'week_start' => $week,
                'timesheet' => $t ? ['id' => (int)$t['id'], 'status' => (string)$t['status'],
                                     'shift_minutes' => (int)$t['total_shift_minutes'], 'job_minutes' => (int)$t['total_job_minutes']] : null];
    }

    private function entry(int $id): ?array
    {
        $s = $this->db->prepare("SELECT id, user_id, clock_in, clock_out, status FROM time_clock_entries WHERE id = ?");
        $s->execute([$id]);
        $r = $s->fetch(PDO::FETCH_ASSOC);
        return ($r && $r['status'] !== 'void') ? $r : null;
    }

    private function userExists(int $id): bool
    {
        $s = $this->db->prepare("SELECT 1 FROM users WHERE id = ?");
        $s->execute([$id]);
        return (bool)$s->fetchColumn();
    }

    private static function notes(array $in): ?string
    {
        $n = trim((string)($in['notes'] ?? ''));
        return $n === '' ? null : mb_substr($n, 0, 500);
    }

    private static function refuse(int $status, string $code, string $message): array
    {
        return ['success' => false, 'status' => $status, 'code' => $code, 'error' => $message];
    }

    private function now(): string { return date('Y-m-d H:i:s'); }

    private function recalc(int $userId, array $whens): void
    {
        if (isset($this->deps['recalc'])) { ($this->deps['recalc'])($userId, $whens); return; }
        if (!function_exists('ensureTimesheetExists')) require_once __DIR__ . '/TimeclockFunctions.php';
        TimeEntryGuard::recalcWeeks($userId, $whens);
    }

    private function closedBefore(): ?string
    {
        if (isset($this->deps['closedBefore'])) return ($this->deps['closedBefore'])();
        return ClosedBooks::before($this->db);
    }

    private function log(int $actorId, string $action, string $detail): void
    {
        if (isset($this->deps['log'])) { ($this->deps['log'])($actorId, $action, $detail); return; }
        try {
            if (function_exists('logActivity')) logActivity($actorId, null, $action, $detail);
        } catch (Throwable $e) {
            error_log('[TimeEntryAdmin] audit: ' . $e->getMessage());   // the change happened: never look failed
        }
    }
}
