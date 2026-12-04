<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * SitePresence: GPS pings → "on the property" windows for the invoice crew-time panel (Tim, 2026-12-04).
 * Visit 5330's timer ran 13 s while two phones were inside the lot for ~1 h 52 min.
 */
class SitePresenceTest extends TestCase
{
    private function t(string $hm): int
    {
        return strtotime('2026-12-04 ' . $hm . ':00');
    }

    /** @return int[] one ping a minute, from => to inclusive */
    private function every_minute(string $from, string $to): array
    {
        $out = [];
        for ($t = $this->t($from); $t <= $this->t($to); $t += 60) {
            $out[] = $t;
        }
        return $out;
    }

    /** @test */
    public function a_gap_over_ten_minutes_starts_a_new_window(): void
    {
        $times = array_merge($this->every_minute('12:00', '12:20'), $this->every_minute('12:45', '13:00'));

        $windows = SitePresence::windows($times);

        $this->assertCount(2, $windows);
        $this->assertSame([$this->t('12:00'), $this->t('12:20')], $windows[0]);
        $this->assertSame([$this->t('12:45'), $this->t('13:00')], $windows[1]);
    }

    /** @test */
    public function unsorted_pings_give_the_same_windows(): void
    {
        $times = $this->every_minute('12:00', '12:30');
        $shuffled = array_reverse($times);

        $this->assertSame(SitePresence::windows($times), SitePresence::windows($shuffled));
    }

    /** @test */
    public function a_drive_past_is_not_presence(): void
    {
        $result = SitePresence::summarise(
            [['name' => 'Alex', 'times' => $this->every_minute('12:00', '12:03')]],
            'border', null, []
        );

        $this->assertFalse($result['has_presence']);
        $this->assertSame([], $result['people']);
        $this->assertSame(0, $result['span_minutes']);
    }

    /** @test */
    public function four_and_a_half_minutes_does_not_round_up_into_presence(): void
    {
        // Codex review 2026-12-04: the threshold was applied after rounding, so 4 min 31 s counted as 5.
        $times = [$this->t('12:00'), $this->t('12:00') + 271];

        $result = SitePresence::summarise([['name' => 'Alex', 'times' => $times]], 'border', null, []);

        $this->assertFalse($result['has_presence']);
    }

    /** @test */
    public function two_people_give_one_span_and_each_persons_minutes(): void
    {
        $result = SitePresence::summarise([
            ['name' => 'Tim', 'times' => $this->every_minute('12:07', '13:59')],
            ['name' => 'Alex', 'times' => $this->every_minute('12:08', '13:58')],
        ], 'border', null, []);

        $this->assertTrue($result['has_presence']);
        $this->assertSame('2026-12-04 12:07:00', $result['arrived']);
        $this->assertSame('2026-12-04 13:59:00', $result['left']);
        $this->assertSame(112, $result['span_minutes']);
        $this->assertSame('Tim', $result['people'][0]['name']);
        $this->assertSame(112, $result['people'][0]['minutes']);
        $this->assertSame(110, $result['people'][1]['minutes']);
        $this->assertNull($result['radius_m']);
    }

    /** @test */
    public function a_person_who_left_and_came_back_counts_only_the_time_inside(): void
    {
        $times = array_merge($this->every_minute('12:00', '12:30'), $this->every_minute('13:00', '13:20'));

        $result = SitePresence::summarise([['name' => 'Tim', 'times' => $times]], 'border', null, []);

        $this->assertSame(50, $result['people'][0]['minutes']);
        $this->assertSame(80, $result['span_minutes']);
    }

    /** @test */
    public function photo_times_are_reported_oldest_first(): void
    {
        $result = SitePresence::summarise([], 'border', null, [$this->t('13:53'), $this->t('12:55')]);

        $this->assertFalse($result['has_presence']);
        $this->assertSame(2, $result['photos']['count']);
        $this->assertSame('2026-12-04 12:55:00', $result['photos']['first']);
        $this->assertSame('2026-12-04 13:53:00', $result['photos']['last']);
    }

    /** @test */
    public function the_radius_fallback_says_so(): void
    {
        $result = SitePresence::summarise(
            [['name' => 'Tim', 'times' => $this->every_minute('12:00', '12:30')]],
            'radius', 150, []
        );

        $this->assertSame('radius', $result['method']);
        $this->assertSame(150, $result['radius_m']);
    }

    /** @test */
    public function the_timer_falls_short_only_when_far_below_the_gps_time(): void
    {
        $this->assertTrue(SitePresence::timerFallsShort(112, 0));
        $this->assertTrue(SitePresence::timerFallsShort(112, null));
        $this->assertTrue(SitePresence::timerFallsShort(60, 20));
        // Close enough: a timer within double the GPS time, or under 15 minutes apart, is not flagged.
        $this->assertFalse(SitePresence::timerFallsShort(60, 40));
        $this->assertFalse(SitePresence::timerFallsShort(14, 0));
        $this->assertTrue(SitePresence::timerFallsShort(15, 0));
        $this->assertFalse(SitePresence::timerFallsShort(112, 112));
    }

    /** @test */
    public function the_lot_border_is_a_lat_lng_polygon(): void
    {
        // A square about 100 m a side round 49.2655, -123.1578; vertices are [lat, lng].
        $area = ['method' => 'border', 'polygon' => [
            [49.26500, -123.15850], [49.26500, -123.15710], [49.26590, -123.15710], [49.26590, -123.15850],
        ]];

        $this->assertTrue(SitePresence::contains($area, 49.26552, -123.15788));
        $this->assertFalse(SitePresence::contains($area, 49.26700, -123.15788));
        $this->assertFalse(SitePresence::contains($area, 49.26552, -123.15500));
        $this->assertFalse(SitePresence::contains(['method' => 'border', 'polygon' => []], 49.2655, -123.1578));
    }

    /** @test */
    public function the_radius_area_is_a_circle_round_the_pin(): void
    {
        $area = ['method' => 'radius', 'lat' => 49.26552, 'lng' => -123.15788, 'radius' => 150];

        $this->assertTrue(SitePresence::contains($area, 49.26552, -123.15788));
        $this->assertTrue(SitePresence::contains($area, 49.26600, -123.15788));   // ~53 m
        $this->assertFalse(SitePresence::contains($area, 49.26900, -123.15788));  // ~390 m
    }

    /** @test */
    public function the_panel_draws_it_and_never_breaks_the_page(): void
    {
        $src = (string)file_get_contents(dirname(__DIR__, 3) . '/public/crm/includes/invoice-crew-time.php');
        $this->assertStringContainsString('(new SitePresence($db))->forVisit(', $src);
        $this->assertStringContainsString('SitePresence::timerFallsShort(', $src);
        $this->assertStringContainsString("catch (Throwable", $src);
        // Evidence only: it must never write to timers.
        $svc = (string)file_get_contents(dirname(__DIR__, 3) . '/app/Modules/Invoices/Services/SitePresence.php');
        $this->assertDoesNotMatchRegularExpression('/\b(INSERT|UPDATE|DELETE)\s/i', $svc);
    }
}
