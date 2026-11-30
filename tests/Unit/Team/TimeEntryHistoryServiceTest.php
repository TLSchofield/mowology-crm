<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 3) . '/app/Modules/Team/Services/TimeEntryHistoryService.php';

final class TimeEntryHistoryServiceTest extends TestCase
{
    public function testRowBuildsNullableSnapshotAndTrimsReason(): void
    {
        $old = ['clock_in' => '2026-11-23 08:00:00', 'clock_out' => null, 'total_minutes' => null, 'status' => 'active'];
        $new = ['clock_in' => '2026-11-23 08:00:00', 'clock_out' => '2026-11-23 16:00:00', 'total_minutes' => 480, 'status' => 'edited'];
        $row = TimeEntryHistoryService::row($old, $new, 7, 'otto', '  ' . str_repeat('x', 300) . '  ', '2026-11-30 12:00:00');

        $this->assertNull($row['old_clock_out']);
        $this->assertNull($row['old_total_minutes']);
        $this->assertSame(480, $row['new_total_minutes']);
        $this->assertSame('otto', $row['source']);
        $this->assertSame(255, strlen($row['reason']));
    }
}
