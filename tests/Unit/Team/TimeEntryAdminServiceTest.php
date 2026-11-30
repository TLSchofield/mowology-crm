<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** SQLite stand-in for the two MySQL date expressions TimeEntryGuard::overlapping() uses. */
final class TimeEntryAdminSqlitePdo extends PDO
{
    #[\ReturnTypeWillChange]
    public function prepare(string $query, array $options = [])
    {
        $query = str_replace(['DATE_ADD(?, INTERVAL 2 DAY)', 'DATE_SUB(?, INTERVAL 2 DAY)'], ["datetime(?, '+2 days')", "datetime(?, '-2 days')"], $query);
        return parent::prepare($query, $options);
    }
}

final class TimeEntryAdminServiceTest extends TestCase
{
    private TimeEntryAdminSqlitePdo $db;
    private ?string $closed = null;
    private array $recalced = [];
    private array $logs = [];

    protected function setUp(): void
    {
        $this->db = new TimeEntryAdminSqlitePdo('sqlite::memory:');
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->db->exec("CREATE TABLE users (id INTEGER PRIMARY KEY);
            CREATE TABLE timesheets (id INTEGER PRIMARY KEY, user_id INT, week_start TEXT, status TEXT, total_shift_minutes INT DEFAULT 0, total_job_minutes INT DEFAULT 0);
            CREATE TABLE time_clock_entries (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INT, clock_in TEXT, clock_out TEXT, total_minutes INT,
                notes TEXT, status TEXT, edited_by INT, edited_at TEXT);");
        $this->db->exec("INSERT INTO users VALUES (7), (9)");
        $this->db->exec("INSERT INTO timesheets (id, user_id, week_start, status) VALUES (1, 7, '2026-11-16', 'submitted'), (2, 7, '2026-11-09', 'approved')");
        $this->db->exec("INSERT INTO time_clock_entries (id, user_id, clock_in, clock_out, total_minutes, status) VALUES
            (1, 7, '2026-11-17 08:00:00', '2026-11-17 12:00:00', 240, 'completed'),
            (2, 7, '2026-11-10 08:00:00', '2026-11-10 12:00:00', 240, 'completed'),
            (3, 7, '2026-11-18 07:00:00', NULL, NULL, 'active')");
        $this->recalced = [];
        $this->logs = [];
    }

    private function svc(): TimeEntryAdminService
    {
        return new TimeEntryAdminService($this->db, [
            'recalc' => function ($u, $w) { $this->recalced[] = [$u, $w]; },
            'closedBefore' => fn() => $this->closed,
            'log' => function ($a, $action, $d) { $this->logs[] = [$a, $action, $d]; },
        ]);
    }

    private const ADMIN = ['id' => 9, 'role' => 'admin'];
    private const MGR = ['id' => 9, 'role' => 'manager'];

    public function testAddInsertsAShiftRecalculatesAndLogsWhoDidIt(): void
    {
        $r = $this->svc()->add(self::MGR, ['user_id' => 7, 'clock_in' => '2026-11-17T13:00', 'clock_out' => '2026-11-17 16:30', 'notes' => ' forgot to clock ']);
        self::assertTrue($r['success']);
        self::assertSame('2026-11-16', $r['week_start']);
        $row = $this->db->query("SELECT * FROM time_clock_entries WHERE id = " . $r['entry_id'])->fetch(PDO::FETCH_ASSOC);
        self::assertSame(210, (int)$row['total_minutes']);
        self::assertSame('completed', $row['status']);
        self::assertSame(9, (int)$row['edited_by']);
        self::assertSame('forgot to clock', $row['notes']);
        self::assertSame([[7, ['2026-11-17 13:00:00']]], $this->recalced);
        self::assertCount(1, $this->logs);
        self::assertStringContainsString('phone', $this->logs[0][1]);
    }

    public function testAddRefusals(): void
    {
        $base = ['user_id' => 7, 'clock_in' => '2026-11-19 08:00', 'clock_out' => '2026-11-19 16:00'];
        self::assertSame('bad_time', $this->svc()->add(self::MGR, ['clock_out' => ''] + $base)['code']);
        self::assertSame('bad_time', $this->svc()->add(self::MGR, ['clock_in' => 'tomorrow'] + $base)['code']);
        self::assertSame('bad_time', $this->svc()->add(self::MGR, ['clock_out' => '2026-11-19 07:00'] + $base)['code']);
        self::assertSame('bad_time', $this->svc()->add(self::MGR, ['clock_in' => '2026-02-30 08:00'] + $base)['code']);
        self::assertSame('too_long', $this->svc()->add(self::MGR, ['clock_out' => '2026-11-20 09:00'] + $base)['code']);
        self::assertSame('not_found', $this->svc()->add(self::MGR, ['user_id' => 404] + $base)['code']);
        self::assertSame('overlap', $this->svc()->add(self::MGR, ['clock_in' => '2026-11-17 10:00', 'clock_out' => '2026-11-17 14:00'] + $base)['code']);
        self::assertSame(3, (int)$this->db->query("SELECT COUNT(*) FROM time_clock_entries")->fetchColumn());
        self::assertSame([], $this->recalced);
    }

    public function testAnApprovedWeekIsRefusedUntilReopened(): void
    {
        $r = $this->svc()->add(self::MGR, ['user_id' => 7, 'clock_in' => '2026-11-11 08:00', 'clock_out' => '2026-11-11 12:00']);
        self::assertSame('week_approved', $r['code']);
        self::assertSame(409, $r['status']);
        self::assertSame('week_approved', $this->svc()->edit(self::MGR, ['entry_id' => 2, 'clock_in' => '2026-11-10 09:00', 'clock_out' => '2026-11-10 12:00'])['code']);
        self::assertSame('week_approved', $this->svc()->void(self::MGR, ['entry_id' => 2])['code']);
        self::assertSame('completed', $this->db->query("SELECT status FROM time_clock_entries WHERE id=2")->fetchColumn());
        // moving a shift INTO an approved week is refused too
        self::assertSame('week_approved', $this->svc()->edit(self::MGR, ['entry_id' => 1, 'clock_in' => '2026-11-10 14:00', 'clock_out' => '2026-11-10 16:00'])['code']);
    }

    public function testAClosedPeriodIsRefused(): void
    {
        $this->closed = '2026-11-23';
        $r = $this->svc()->add(self::MGR, ['user_id' => 7, 'clock_in' => '2026-11-17 13:00', 'clock_out' => '2026-11-17 16:00']);
        self::assertSame('closed_period', $r['code']);
        $this->closed = '2026-11-17';   // the 17th itself is the first open day
        self::assertTrue($this->svc()->add(self::MGR, ['user_id' => 7, 'clock_in' => '2026-11-17 13:00', 'clock_out' => '2026-11-17 16:00'])['success']);
    }

    public function testAClosedDayInsideAnOpenWeekIsRefusedAndSoIsMovingAShiftIntoIt(): void
    {
        $this->closed = '2026-11-18';   // Mon 16th and Tue 17th are closed, the rest of the week is open
        self::assertSame('closed_period', $this->svc()->edit(self::MGR, ['entry_id' => 1, 'clock_in' => '2026-11-17 09:00', 'clock_out' => '2026-11-17 11:00'])['code']);
        self::assertSame('closed_period', $this->svc()->void(self::MGR, ['entry_id' => 1])['code']);
        self::assertSame('closed_period', $this->svc()->edit(self::MGR, ['entry_id' => 3, 'clock_in' => '2026-11-16 09:00'])['code'], 'moving into a closed day');
        self::assertSame('completed', $this->db->query("SELECT status FROM time_clock_entries WHERE id=1")->fetchColumn());
    }

    public function testAZeroLengthEditIsRefused(): void
    {
        self::assertSame('bad_time', $this->svc()->edit(self::MGR, ['entry_id' => 1, 'clock_in' => '2026-11-17 08:00', 'clock_out' => '2026-11-17 08:00'])['code']);
    }

    public function testAFailedRecalculationNeverTurnsASavedShiftIntoAnError(): void
    {
        $svc = new TimeEntryAdminService($this->db, ['recalc' => function () { throw new RuntimeException('totals broke'); }, 'closedBefore' => fn() => null, 'log' => function () {}]);
        $r = $svc->add(self::MGR, ['user_id' => 7, 'clock_in' => '2026-11-17 13:00', 'clock_out' => '2026-11-17 16:00']);
        self::assertTrue($r['success']);
        self::assertTrue($r['totals_stale']);
        self::assertSame(4, (int)$this->db->query("SELECT COUNT(*) FROM time_clock_entries")->fetchColumn());
    }

    public function testTheWorkRunsInsideThePersonsClockLock(): void
    {
        $locked = [];
        $svc = new TimeEntryAdminService($this->db, ['recalc' => function () {}, 'closedBefore' => fn() => null, 'log' => function () {},
            'lock' => function ($uid, $fn) use (&$locked) { $locked[] = $uid; return $fn(); }]);
        $svc->add(self::MGR, ['user_id' => 7, 'clock_in' => '2026-11-17 13:00', 'clock_out' => '2026-11-17 16:00']);
        $svc->edit(self::MGR, ['entry_id' => 1, 'clock_in' => '2026-11-17 08:00', 'clock_out' => '2026-11-17 11:00']);
        $svc->void(self::MGR, ['entry_id' => 1]);
        self::assertSame([7, 7, 7], $locked);
    }

    public function testEditChangesTimesAndMarksItEdited(): void
    {
        $r = $this->svc()->edit(self::MGR, ['entry_id' => 1, 'clock_in' => '2026-11-17 08:30', 'clock_out' => '2026-11-17 12:30']);
        self::assertTrue($r['success']);
        $row = $this->db->query("SELECT * FROM time_clock_entries WHERE id=1")->fetch(PDO::FETCH_ASSOC);
        self::assertSame('edited', $row['status']);
        self::assertSame(240, (int)$row['total_minutes']);
        self::assertSame('2026-11-17 08:30:00', $row['clock_in']);
        self::assertStringContainsString('was 2026-11-17 08:00:00', $this->logs[0][2]);
    }

    public function testEditARunningShiftNeedsNoEndButAFinishedOneDoes(): void
    {
        self::assertTrue($this->svc()->edit(self::MGR, ['entry_id' => 3, 'clock_in' => '2026-11-18 07:15'])['success']);
        self::assertSame('active', $this->db->query("SELECT status FROM time_clock_entries WHERE id=3")->fetchColumn());
        self::assertSame('bad_time', $this->svc()->edit(self::MGR, ['entry_id' => 1, 'clock_in' => '2026-11-17 08:00'])['code']);
        self::assertSame('bad_time', $this->svc()->edit(self::MGR, ['entry_id' => 1, 'clock_in' => '2026-11-17 08:00', 'clock_out' => 'soon'])['code']);
        self::assertSame('not_found', $this->svc()->edit(self::MGR, ['entry_id' => 404, 'clock_in' => '2026-11-17 08:00', 'clock_out' => '2026-11-17 09:00'])['code']);
    }

    public function testEditCannotOverlapAnotherShiftButMayOverlapItself(): void
    {
        $this->db->exec("INSERT INTO time_clock_entries (user_id, clock_in, clock_out, total_minutes, status) VALUES (7, '2026-11-17 13:00:00', '2026-11-17 17:00:00', 240, 'completed')");
        self::assertSame('overlap', $this->svc()->edit(self::MGR, ['entry_id' => 1, 'clock_in' => '2026-11-17 08:00', 'clock_out' => '2026-11-17 14:00'])['code']);
        self::assertTrue($this->svc()->edit(self::MGR, ['entry_id' => 1, 'clock_in' => '2026-11-17 07:00', 'clock_out' => '2026-11-17 12:00'])['success']);
    }

    public function testVoidRemovesTheShiftOnceAndAManagerCannotEditTheirOwnTime(): void
    {
        $r = $this->svc()->void(self::MGR, ['entry_id' => 1]);
        self::assertTrue($r['success']);
        self::assertSame('void', $this->db->query("SELECT status FROM time_clock_entries WHERE id=1")->fetchColumn());
        self::assertSame('not_found', $this->svc()->void(self::MGR, ['entry_id' => 1])['code'], 'a second void finds nothing');

        $this->db->exec("INSERT INTO time_clock_entries (id, user_id, clock_in, clock_out, total_minutes, status) VALUES (9, 9, '2026-11-17 08:00:00', '2026-11-17 09:00:00', 60, 'completed')");
        $own = $this->svc()->void(self::MGR, ['entry_id' => 9]);
        self::assertSame('own_time', $own['code']);
        self::assertSame(403, $own['status']);
        self::assertTrue($this->svc()->void(self::ADMIN, ['entry_id' => 9])['success'], 'an admin may');
    }

    public function testParseWhen(): void
    {
        self::assertSame('2026-11-19 08:00:00', TimeEntryAdminService::parseWhen('2026-11-19T08:00'));
        self::assertSame('2026-11-19 08:00:09', TimeEntryAdminService::parseWhen('2026-11-19 08:00:09'));
        self::assertNull(TimeEntryAdminService::parseWhen('2026-11-19 24:00'));
        self::assertNull(TimeEntryAdminService::parseWhen('19/11/2026 08:00'));
        self::assertNull(TimeEntryAdminService::parseWhen(''));
    }
}
