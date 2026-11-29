<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 3) . '/app/Modules/Agents/Services/ReceiptReaderTrend.php';

final class ReceiptReaderTrendTest extends TestCase
{
    public function testSeriesPercentagesCostAndEscalation(): void
    {
        $runs = [
            ['run_date' => '2026-11-30', 'total_right' => 236, 'total_of' => 317, 'vendor_right' => 180, 'vendor_of' => 317,
             'live_receipts' => 20, 'live_total_right' => 19, 'live_total_of' => 20, 'live_vendor_right' => 18, 'live_vendor_of' => 20,
             'live_escalated' => 3, 'live_failed' => 1, 'live_cost_usd' => '0.0400', 'live_disagreements' => '{"rules read a tax line as total":2,"rules read no total":5}'],
            ['run_date' => '2026-11-29', 'total_right' => 235, 'total_of' => 317, 'vendor_right' => 179, 'vendor_of' => 317,
             'live_receipts' => 0, 'live_total_right' => 0, 'live_total_of' => 0, 'live_vendor_right' => 0, 'live_vendor_of' => 0],
        ];
        $s = ReceiptReaderTrend::series($runs);
        $this->assertSame(['2026-11-29', '2026-11-30'], $s['dates']);
        $this->assertSame([74.1, 74.4], $s['rules_total']);
        $this->assertSame([null, 95.0], $s['photo_total']);
        $this->assertSame([56.5, 56.8], $s['rules_vendor']);
        $this->assertSame([null, 90.0], $s['photo_vendor']);
        $this->assertSame(20, $s['photo_receipts']);
        $this->assertSame(0.002, $s['cost_per_receipt']);
        $this->assertSame(15.0, $s['escalated_pct']);
        $this->assertSame(1, $s['failed']);
        $this->assertSame('rules read no total', array_key_first($s['disagreements']));
    }

    public function testSegmentsBreakAtMissingNightsAndStayInBox(): void
    {
        $seg = ReceiptReaderTrend::segments([50.0, null, 100.0, 0.0], 300, 100);
        $this->assertSame(['0,50', '200,0 300,100'], $seg);
        $this->assertSame(['150,20'], ReceiptReaderTrend::segments([80.0], 300, 100), 'one point is centred');
        $this->assertSame([], ReceiptReaderTrend::segments([null, null]));
        $this->assertSame(26.0, ReceiptReaderTrend::y(74.1 - 0.1, 100));
    }

    public function testNoRunsGivesAnEmptyShape(): void
    {
        $s = ReceiptReaderTrend::series([]);
        $this->assertSame([], $s['dates']);
        $this->assertNull($s['cost_per_receipt']);
        $this->assertSame(0, $s['photo_receipts']);
    }
}
