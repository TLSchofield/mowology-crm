<?php
declare(strict_types=1);
use PHPUnit\Framework\TestCase;

/** GPS-off rule A: a start location is required only when THAT user's tracking is on. */
final class StartLocationRuleTest extends TestCase
{
    private function db(int $tracking): PDO
    {
        if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            $this->markTestSkipped('pdo_sqlite not available');
        }
        $db = new PDO('sqlite::memory:');
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $db->exec("CREATE TABLE users (id INTEGER PRIMARY KEY, is_active INT, location_tracking_enabled INT)");
        $db->exec("CREATE TABLE tracking_consents (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INT, disclosure_version TEXT,
            consented_at TEXT, withdrawn_at TEXT, platform TEXT, device_id TEXT, app_version TEXT, ip_address TEXT)");
        $db->exec("INSERT INTO users VALUES (1, 1, $tracking)");
        return $db;
    }

    public function test_tracking_off_no_coordinates_start_succeeds(): void
    {
        $on = StartLocationRule::trackingOn($this->db(0), 1);
        $this->assertFalse($on);
        $this->assertFalse(StartLocationRule::refusesMissingLocation($on, false, false, '1', null, null));
    }

    public function test_tracking_on_no_coordinates_is_refused(): void
    {
        $on = StartLocationRule::trackingOn($this->db(1), 1);
        $this->assertTrue($on);
        $this->assertTrue(StartLocationRule::refusesMissingLocation($on, false, false, '1', null, null));
        $this->assertTrue(StartLocationRule::refusesMissingLocation($on, false, false, '1', 49.2, null));
    }

    public function test_tracking_on_with_coordinates_is_ok(): void
    {
        $this->assertFalse(StartLocationRule::refusesMissingLocation(true, false, false, '1', 49.2, -123.1));
    }

    public function test_business_setting_off_is_ok_even_with_tracking_on(): void
    {
        $this->assertFalse(StartLocationRule::refusesMissingLocation(true, false, false, '0', null, null));
    }

    public function test_geofence_autostart_and_offline_replay_keep_their_exemption(): void
    {
        $this->assertFalse(StartLocationRule::refusesMissingLocation(true, true, false, '1', null, null));
        $this->assertFalse(StartLocationRule::refusesMissingLocation(true, false, true, '1', null, null));
    }

    public function test_withdrawn_consent_counts_as_tracking_off(): void
    {
        $db = $this->db(1);
        $db->exec("INSERT INTO tracking_consents (user_id, disclosure_version, consented_at, withdrawn_at) VALUES (1, 'x', '2026-11-01 00:00:00', '2026-11-02 00:00:00')");
        $this->assertFalse(StartLocationRule::trackingOn($db, 1));
    }

    public function test_unknown_user_counts_as_tracking_off(): void
    {
        $this->assertFalse(StartLocationRule::trackingOn($this->db(1), 99));
    }

    public function test_no_coordinate_is_stored_when_tracking_is_off(): void
    {
        $this->assertSame([null, null], StartLocationRule::storable(false, 49.2, -123.1));
        $this->assertSame([49.2, -123.1], StartLocationRule::storable(true, 49.2, -123.1));
    }

    /** The service paths must route every stored coordinate through the rule. */
    public function test_timeclock_paths_use_the_rule(): void
    {
        $src = file_get_contents(dirname(__DIR__, 3) . '/app/Modules/Team/Services/TimeclockFunctions.php');
        $this->assertSame(5, substr_count($src, 'StartLocationRule::storable('), 'clockIn, clockOut, start, stop, other owners on stop');
        $this->assertStringContainsString('StartLocationRule::refusesMissingLocation(', $src);
        $this->assertStringNotContainsString("require_gps_for_job_start', '1') === '1'", $src);
        $timer = file_get_contents(dirname(__DIR__, 3) . '/app/Modules/Schedule/Api/timer.php');
        $this->assertStringContainsString('StartLocationRule::storable(', $timer);
    }
}
