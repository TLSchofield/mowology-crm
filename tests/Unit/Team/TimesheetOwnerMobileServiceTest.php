<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class TimesheetOwnerMobileServiceTest extends TestCase
{
    private PDO $db;
    private ?string $closed = null;

    protected function setUp(): void
    {
        $this->db = new PDO('sqlite::memory:');
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->db->sqliteCreateFunction('NOW', fn() => '2026-11-29 12:00:00');
        $this->db->exec("CREATE TABLE timesheets (id INTEGER PRIMARY KEY, user_id INT, week_start TEXT, status TEXT,
                         reviewed_by INT, reviewed_at TEXT, reviewer_notes TEXT);
            CREATE TABLE time_clock_entries (id INTEGER PRIMARY KEY, user_id INT, status TEXT, clock_in TEXT, clock_out TEXT);
            CREATE TABLE job_time_entries (id INTEGER PRIMARY KEY, user_id INT, status TEXT, start_time TEXT, end_time TEXT);");
        $this->db->exec("INSERT INTO timesheets (id, user_id, week_start, status) VALUES
            (1, 7, '2026-11-16', 'submitted'),
            (2, 9, '2026-11-16', 'submitted'),   -- the reviewer's own week
            (3, 8, '2026-11-16', 'submitted'),   -- a shift still running
            (4, 6, '2026-11-16', 'approved'),
            (5, 5, '2026-11-16', 'pending')");
        $this->db->exec("INSERT INTO time_clock_entries VALUES (1, 8, 'active', '2026-11-18 07:00:00', NULL)");
    }

    private function grid(): array
    {
        $mk = function (int $uid, string $name, ?array $ts) {
            $clock = [['id' => $uid, 'clock_in' => '2026-11-17 08:00:00', 'clock_out' => '2026-11-17 16:00:00', 'total_minutes' => 480, 'status' => 'completed', 'notes' => '']];
            return TimesheetWeekService::buildPerson('2026-11-16', ['id' => $uid, 'name' => $name, 'rate' => 41.5], $clock, [], [], $ts);
        };
        $people = [$mk(7, 'Sam Crew', ['id' => 1, 'status' => 'submitted']), $mk(9, 'Owner Self', ['id' => 2, 'status' => 'submitted']),
                   $mk(8, 'Open Timer', ['id' => 3, 'status' => 'submitted']), $mk(6, 'Done Person', ['id' => 4, 'status' => 'approved']),
                   $mk(5, 'Pending Person', ['id' => 5, 'status' => 'pending']), $mk(4, 'No Sheet', null)];
        return ['week_start' => '2026-11-16', 'week_end' => '2026-11-22', 'dates' => TimesheetWeekService::weekDates('2026-11-16'),
                'people' => $people, 'totals' => ['minutes' => 2880, 'ot_minutes' => 0, 'flags' => 0, 'waiting' => 3]];
    }

    private function svc(): TimesheetOwnerMobileService
    {
        return new TimesheetOwnerMobileService($this->db, [
            'week' => fn() => $this->grid(),
            'closedBefore' => fn() => $this->closed,
            'approval' => fn($db) => new TimesheetApprovalService($db, function () {}),
        ]);
    }

    private function byName(array $people, string $name): array
    {
        foreach ($people as $p) if ($p['name'] === $name) return $p;
        self::fail("no $name");
    }

    public function testWeekListSaysWhoCanBeApprovedAndWhyNot(): void
    {
        $w = $this->svc()->week('2026-11-16', 9);
        self::assertSame('2026-11-22', $w['week_end']);
        self::assertTrue($this->byName($w['people'], 'Sam Crew')['can_approve']);
        $self = $this->byName($w['people'], 'Owner Self');
        self::assertFalse($self['can_approve']);
        self::assertTrue($self['is_self']);
        self::assertStringContainsString('your own', $self['approve_blocked_reason']);
        self::assertStringContainsString('clocked in', $this->byName($w['people'], 'Open Timer')['approve_blocked_reason']);
        $done = $this->byName($w['people'], 'Done Person');
        self::assertFalse($done['can_approve']);
        self::assertTrue($done['can_reopen']);
        self::assertTrue($this->byName($w['people'], 'Pending Person')['can_approve'], 'pending is approvable, as the desktop allows');
        $none = $this->byName($w['people'], 'No Sheet');
        self::assertNull($none['timesheet_id']);
        self::assertFalse($none['can_approve']);
    }

    public function testNoPayRateOrGrossPayLeavesTheServer(): void
    {
        $json = json_encode($this->svc()->week('2026-11-16', 9));
        self::assertStringNotContainsString('gross', $json);
        self::assertStringNotContainsString('rate', $json);
        self::assertStringNotContainsString('41.5', $json);
        $detail = json_encode($this->svc()->detail(1, 9));
        self::assertStringNotContainsString('gross', $detail);
        self::assertStringNotContainsString('41.5', $detail);
    }

    public function testApproveWorksOnceAndTheSecondTapSaysAlready(): void
    {
        $r = $this->svc()->approve(1, ['id' => 9, 'role' => 'admin'], 'ok');
        self::assertTrue($r['success']);
        self::assertSame('approved', $r['timesheet']['status']);
        $again = $this->svc()->approve(1, ['id' => 9, 'role' => 'admin'], null);
        self::assertFalse($again['success']);
        self::assertSame('already_status', $again['code']);
        self::assertSame(409, $again['status']);
    }

    public function testApproveRefusals(): void
    {
        self::assertSame('own_timesheet', $this->svc()->approve(2, ['id' => 9, 'role' => 'admin'], null)['code']);
        self::assertSame('open_timer', $this->svc()->approve(3, ['id' => 9, 'role' => 'admin'], null)['code']);
        $nf = $this->svc()->approve(99, ['id' => 9, 'role' => 'admin'], null);
        self::assertSame('not_found', $nf['code']);
        self::assertSame(404, $nf['status']);
        self::assertSame('submitted', $this->db->query("SELECT status FROM timesheets WHERE id=3")->fetchColumn());
    }

    public function testApproveManyReportsEachRefusalWithACode(): void
    {
        $r = $this->svc()->approveMany([1, 2, 3, 4, 1, 0], ['id' => 9, 'role' => 'admin']);
        self::assertSame([1], $r['approved']);
        $refused = (array)$r['refused'];
        self::assertSame('own_timesheet', $refused[2]['code']);
        self::assertSame('open_timer', $refused[3]['code']);
        self::assertSame('already_status', $refused[4]['code']);
        self::assertSame('nothing_chosen', $this->svc()->approveMany([0, -1], ['id' => 9, 'role' => 'admin'])['code']);
        self::assertSame('too_many', $this->svc()->approveMany(range(1, 51), ['id' => 9, 'role' => 'admin'])['code']);
    }

    public function testReopenNeedsAReasonAndNeverYourOwnWeek(): void
    {
        $actor = ['id' => 9, 'role' => 'manager', 'full_name' => 'Owner'];
        $r = $this->svc()->reopen(4, $actor, 'ab');
        self::assertSame('reason_required', $r['code']);
        self::assertSame(422, $r['status']);
        $this->db->exec("UPDATE timesheets SET status='approved' WHERE id=2");
        self::assertSame('own_timesheet', $this->svc()->reopen(2, $actor, 'a real reason')['code']);
        $ok = $this->svc()->reopen(4, $actor, 'Hours were wrong on Tuesday');
        self::assertTrue($ok['success']);
        self::assertSame('submitted', $ok['timesheet']['status']);
        self::assertStringContainsString('Hours were wrong', (string)$this->db->query("SELECT reviewer_notes FROM timesheets WHERE id=4")->fetchColumn());
        self::assertTrue($this->svc()->reopen(4, $actor, 'again please')['success'], 'reopening an open week is a harmless success');
        self::assertSame('not_found', $this->svc()->reopen(99, $actor, 'whatever')['code']);
    }

    public function testReopenRefusesAWeekInAClosedPeriod(): void
    {
        $this->closed = '2026-11-18';   // only Monday and Tuesday of that week are closed: still refused
        $r = $this->svc()->reopen(4, ['id' => 9, 'role' => 'admin', 'full_name' => 'O'], 'fix the hours');
        self::assertSame('closed_period', $r['code']);
        self::assertSame('approved', $this->db->query("SELECT status FROM timesheets WHERE id=4")->fetchColumn());
        self::assertTrue($this->byName($this->svc()->week('2026-11-16', 9)['people'], 'Done Person')['can_reopen'] === false);
    }

    public function testDayDetailNamesItsFieldsSoNothingElseRidesAlong(): void
    {
        $day = ['date' => '2026-11-17', 'shift_min' => 480, 'job_min' => 0, 'anomaly_min' => 0, 'open' => false, 'gross_pay' => 332.0, 'rate' => 41.5,
                'entries' => [['id' => 1, 'in' => 'a', 'out' => 'b', 'minutes' => 480, 'status' => 'completed', 'notes' => '', 'next_day' => false, 'pay' => 9]], 'jobs' => []];
        $json = json_encode(TimesheetOwnerMobileService::dayView($day));
        self::assertStringNotContainsString('gross', $json);
        self::assertStringNotContainsString('rate', $json);
        self::assertStringNotContainsString('"pay"', $json);
        self::assertStringContainsString('"minutes":480', $json);
    }

    public function testDetailIs404ForAnUnknownSheet(): void
    {
        self::assertNull($this->svc()->detail(99, 9));
        $d = $this->svc()->detail(1, 9);
        self::assertSame('Sam Crew', $d['name']);
        self::assertArrayHasKey('day_detail', $d);
    }

    public function testRefusalCodesMapPlainMessages(): void
    {
        self::assertSame('own_timesheet', TimesheetOwnerMobileService::refusalCode('You cannot reopen your own timesheet.'));
        self::assertSame('forbidden', TimesheetOwnerMobileService::refusalCode('Only an admin or manager can reopen a timesheet.'));
        self::assertSame('refused', TimesheetOwnerMobileService::refusalCode('something new'));
        self::assertSame(409, TimesheetOwnerMobileService::statusFor('refused'));
    }
}
