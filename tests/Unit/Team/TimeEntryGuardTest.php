<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 3) . '/app/Modules/Team/Services/TimeEntryGuard.php';

final class TimeEntryGuardTest extends TestCase
{
    public function testSkipAutoCloseReturnsApprovedWeekMessage(): void
    {
        if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            $this->markTestSkipped('pdo_sqlite is not installed');
        }
        $db = new PDO('sqlite::memory:');
        $db->exec('CREATE TABLE timesheets (user_id INTEGER, status TEXT, week_start TEXT)');
        $db->exec("INSERT INTO timesheets VALUES (12, 'approved', '2026-11-23')");

        $message = TimeEntryGuard::skipAutoClose($db, 12, '2026-11-24 08:00:00');
        $this->assertStringContainsString('is approved', (string)$message);
        $this->assertNull(TimeEntryGuard::skipAutoClose($db, 13, '2026-11-24 08:00:00'));
    }
}
