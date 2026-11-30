<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** Fable review 2026-10-12: the phone belongs to the last user who registered it; sign-out retires it. */
class DeviceTokenServiceTest extends TestCase
{
    public function test_clean_by_platform(): void
    {
        $this->assertSame(str_repeat('ab', 32), DeviceTokenService::clean(' <' . str_repeat('AB', 32) . '> ', 'ios'));
        $this->assertSame('', DeviceTokenService::clean('abc', 'ios'));
        $fcm = str_repeat('aZ9_-:', 20);
        $this->assertSame($fcm, DeviceTokenService::clean($fcm, 'android'));
        $this->assertSame('', DeviceTokenService::clean('short', 'android'));
    }

    public function test_register_switches_off_other_users_and_forget_switches_off_all(): void
    {
        $sql = [];
        $db = $this->createMock(PDO::class);
        $db->method('prepare')->willReturnCallback(function (string $q) use (&$sql) {
            $sql[] = preg_replace('/\s+/', ' ', trim($q));
            $st = $this->createMock(PDOStatement::class);
            $st->method('execute')->willReturn(true);
            $st->method('rowCount')->willReturn(2);
            return $st;
        });
        DeviceTokenService::register($db, 7, 'tok', 'ios');
        $this->assertStringContainsString('WHERE device_token = ? AND user_id <> ?', $sql[1]);
        $this->assertSame(2, DeviceTokenService::forget($db, 'tok'));
        $this->assertSame(0, DeviceTokenService::forget($db, ''));
        DeviceTokenService::forget($db, 'tok', 7);
        $this->assertStringContainsString('WHERE device_token = ? AND user_id = ? AND is_active = 1', end($sql));
    }

    /** @return array{0: PDO, 1: ArrayObject} each prepared statement as ['sql' =>, 'args' =>] in order */
    private function recordingDb(): array
    {
        $log = new ArrayObject();
        $db = $this->createMock(PDO::class);
        $db->method('prepare')->willReturnCallback(function (string $q) use ($log) {
            $idx = count($log);
            $log[] = ['sql' => preg_replace('/\s+/', ' ', trim($q)), 'args' => []];
            $st = $this->createMock(PDOStatement::class);
            $st->method('execute')->willReturnCallback(function (array $a) use ($log, $idx) {
                $e = $log[$idx]; $e['args'] = $a; $log[$idx] = $e;
                return true;
            });
            return $st;
        });
        return [$db, $log];
    }

    public function test_two_devices_for_one_person_each_keep_their_token(): void
    {
        [$db, $log] = $this->recordingDb();
        DeviceTokenService::register($db, 7, 'tok-tablet', 'android', 'tablet-0001', 'ca.ittai.crew');
        $insert = $log[0];
        $this->assertStringContainsString('device_id', $insert['sql']);
        $this->assertSame([7, 'tok-tablet', 'android', 'tablet-0001', 'ca.ittai.crew'], $insert['args']);
        // The stale-token sweep is scoped to THIS device, so the phone's token (another device_id) is untouched.
        $sweep = $log[count($log) - 1];
        $this->assertStringContainsString('AND device_id = ? AND device_token <> ?', $sweep['sql']);
        $this->assertSame([7, 'android', 'tablet-0001', 'tok-tablet'], $sweep['args']);
    }

    public function test_an_old_app_without_device_id_keeps_the_old_one_per_platform_rule(): void
    {
        [$db, $log] = $this->recordingDb();
        DeviceTokenService::register($db, 7, 'tok-old', 'android');
        $this->assertSame([7, 'tok-old', 'android', null, null], $log[0]['args']);
        $sweep = $log[count($log) - 1];
        $this->assertStringContainsString('device_id IS NULL AND device_token <> ?', $sweep['sql']);   // never touches a device-id row
        $this->assertSame([7, 'android', 'tok-old'], $sweep['args']);
    }

    public function test_device_and_app_ids_are_cleaned_and_unknown_apps_are_ignored(): void
    {
        $this->assertSame('abcd-1234', DeviceTokenService::cleanDeviceId(' abcd-1234 '));
        $this->assertNull(DeviceTokenService::cleanDeviceId('short'));
        $this->assertNull(DeviceTokenService::cleanDeviceId("evil'; DROP TABLE x;--"));
        $this->assertNull(DeviceTokenService::cleanDeviceId(null));
        $this->assertSame('ca.ittai.crew', DeviceTokenService::cleanAppId('ca.ittai.crew'));
        $this->assertNull(DeviceTokenService::cleanAppId('com.evil.app'));
    }

    public function test_before_the_migration_runs_registration_falls_back_to_the_old_columns(): void
    {
        $sql = [];
        $n = 0;
        $db = $this->createMock(PDO::class);
        $db->method('prepare')->willReturnCallback(function (string $q) use (&$sql, &$n) {
            $sql[] = preg_replace('/\s+/', ' ', trim($q));
            $st = $this->createMock(PDOStatement::class);
            $st->method('execute')->willReturnCallback(function () use (&$n) {
                if (++$n === 1) { $e = new PDOException('Unknown column'); $e->errorInfo = ['42S22']; (new ReflectionProperty(Exception::class, 'code'))->setValue($e, '42S22'); throw $e; }
                return true;
            });
            return $st;
        });
        DeviceTokenService::register($db, 7, 'tok', 'android', 'tablet-0001', 'ca.ittai.crew');
        $this->assertStringNotContainsString('device_id', $sql[1]);                       // the old insert
        $this->assertStringContainsString('user_id = ? AND platform = ? AND device_token <> ?', end($sql));
    }

    public function test_unregister_only_touches_the_callers_own_row(): void
    {
        [$db, $log] = $this->recordingDb();
        DeviceTokenService::forget($db, 'tok-tablet', 7);
        $this->assertStringContainsString('WHERE device_token = ? AND user_id = ? AND is_active = 1', $log[0]['sql']);
        $this->assertSame(['tok-tablet', 7], $log[0]['args']);
    }

    public function test_a_lookup_error_is_never_read_as_not_the_ittai_app(): void
    {
        $db = $this->createMock(PDO::class);
        $db->method('prepare')->willThrowException(new PDOException('server has gone away'));
        $this->expectException(PDOException::class);
        DeviceTokenService::appIdFor($db, 'tok');
    }

    public function test_ownership_check_asks_for_this_user_and_an_active_row(): void
    {
        [$db, $log] = $this->recordingDb();
        DeviceTokenService::ownedBy($db, 'tok', 7);
        $this->assertStringContainsString('device_token = ? AND user_id = ? AND is_active = 1', $log[0]['sql']);
        $this->assertSame(['tok', 7], $log[0]['args']);
    }
}
