<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class AppVersionFeedTest extends TestCase
{
    private array $base = [
        'android' => ['version' => '1.8.0', 'native_signup' => false, 'native_receipts' => true],
        'ios' => ['version' => '1.0.0'],
    ];

    public function testOriginalBusinessNeverReadsAnOverride(): void
    {
        $this->assertNull(AppVersionFeed::overrideFile('/x', 'mowology', true));
    }

    public function testOverrideFileIsNamedAfterTheBusinessAndRejectsUnsafeKeys(): void
    {
        $this->assertSame('/x/app-version.testcompany.json', AppVersionFeed::overrideFile('/x/', 'testcompany', false));
        $this->assertNull(AppVersionFeed::overrideFile('/x', '../etc', false));
        $this->assertNull(AppVersionFeed::overrideFile('/x', 'Up', false));
    }

    public function testMergeReplacesOnlyTheKeysTheOverrideNames(): void
    {
        $out = AppVersionFeed::merge($this->base, ['android' => ['native_signup' => true, 'native_auth' => true], 'web' => ['x' => 1]]);
        $this->assertTrue($out['android']['native_signup']);
        $this->assertTrue($out['android']['native_auth']);
        $this->assertTrue($out['android']['native_receipts']);
        $this->assertSame('1.8.0', $out['android']['version']);
        $this->assertSame(['version' => '1.0.0'], $out['ios']);
        $this->assertArrayNotHasKey('web', $out);
    }

    public function testNewBusinessReportsCrashesUnlessTheSharedFileSaysOtherwise(): void
    {
        $this->assertTrue(AppVersionFeed::newBusiness($this->base)['android']['vitals_upload']);
        $held = $this->base; $held['android']['vitals_upload'] = false;
        $this->assertFalse(AppVersionFeed::newBusiness($held)['android']['vitals_upload']);
    }

    private function withDir(callable $fn): void
    {
        $dir = sys_get_temp_dir() . '/avf-' . bin2hex(random_bytes(4));
        mkdir($dir);
        try {
            $fn($dir);
        } finally {
            foreach (glob($dir . '/*') ?: [] as $f) @unlink($f);
            @rmdir($dir);
        }
    }

    private function feed(): array
    {
        return [
            'android' => [
                'version' => '2.2.23', 'build' => 55, 'min_version' => '2.2.23', 'min_build' => 55,
                'force_update' => false, 'apk_url' => '/x.apk', 'welcome_title' => 'Hi',
                'native_receipts' => true, 'native_visit' => false, 'native_invoice' => false,
                'native_tracking_setup' => true, 'native_tracking_v3' => true, 'native_quiz' => true,
            ],
            'ios' => ['version' => '1.0.0'],
        ];
    }

    public function testNewBusinessWithNoFileGetsEverythingOnExceptTrackingAndQuiz(): void
    {
        $this->withDir(function (string $dir) {
            $base = $this->feed();
            $a = AppVersionFeed::forTenant($base, $dir, 'newco', false)['android'];
            $this->assertTrue($a['native_receipts']);
            $this->assertTrue($a['native_visit']);
            $this->assertTrue($a['native_invoice']);
            $this->assertFalse($a['native_tracking_setup']);
            $this->assertFalse($a['native_tracking_v3']);
            $this->assertFalse($a['native_quiz']);
            foreach (['version', 'build', 'min_version', 'min_build', 'force_update', 'apk_url', 'welcome_title'] as $k) {
                $this->assertSame($base['android'][$k], $a[$k]);
            }
            $this->assertSame($base['ios'], AppVersionFeed::forTenant($base, $dir, 'newco', false)['ios']);
        });
    }

    public function testTenantWithAnOverrideFileGetsBasePlusOverrideOnly(): void
    {
        $this->withDir(function (string $dir) {
            file_put_contents($dir . '/app-version.testcompany.json', '{"android":{"native_signup":true}}');
            $base = $this->feed();
            $out = AppVersionFeed::forTenant($base, $dir, 'testcompany', false);
            $this->assertSame(AppVersionFeed::merge($base, ['android' => ['native_signup' => true]]), $out);
            $this->assertFalse($out['android']['native_visit']);
            $this->assertTrue($out['android']['native_quiz']);
        });
    }

    public function testDefaultBusinessAndUnsafeKeyGetTheBaseExactly(): void
    {
        $this->withDir(function (string $dir) {
            file_put_contents($dir . '/app-version.mowology.json', '{"android":{"native_visit":true}}');
            $this->assertSame($this->feed(), AppVersionFeed::forTenant($this->feed(), $dir, 'mowology', true));
            $this->assertSame($this->feed(), AppVersionFeed::forTenant($this->feed(), $dir, '../etc', false));
        });
    }

    public function testUnparsableOverrideFallsToTheNewBusinessFeed(): void
    {
        $this->withDir(function (string $dir) {
            file_put_contents($dir . '/app-version.newco.json', '{not json');
            $a = AppVersionFeed::forTenant($this->feed(), $dir, 'newco', false)['android'];
            $this->assertTrue($a['native_visit']);
            $this->assertFalse($a['native_quiz']);
        });
    }

    public function testNewBusinessStartsWithTheQuizAndTheDriverFunctionsOff(): void
    {
        $this->withDir(function (string $dir) {
            $a = AppVersionFeed::forTenant($this->feed(), $dir, 'newco', false)['android'];
            $this->assertFalse($a['native_quiz']);
            $this->assertFalse($a['native_trip_report']);
            $this->assertTrue($a['native_receipts']);   // the rest of the app stays on
        });
    }

    public function testNewBusinessIsToldIttaisReleaseNotMowologysWhenTheIttaiFileExists(): void
    {
        $this->withDir(function (string $dir) {
            file_put_contents($dir . '/app-version.ittai.json', json_encode(['android' => [
                'version' => '2.2.37', 'build' => 69, 'min_version' => '2.2.37', 'min_build' => 69,
                'apk_url' => '/crm/downloads/ittai-crew-2.2.37.apk', 'apk_sha256' => str_repeat('c', 64), 'released' => '2026-12-03',
                'release_notes' => 'n', 'force_update' => false, 'native_quiz' => true]]));
            $base = $this->feed();
            $a = AppVersionFeed::forTenant($base, $dir, 'newco', false)['android'];
            $this->assertSame('2.2.37', $a['version']);
            $this->assertSame(69, $a['build']);
            $this->assertSame('/crm/downloads/ittai-crew-2.2.37.apk', $a['apk_url']);
            $this->assertNotSame($base['android']['apk_url'], $a['apk_url']);
            $this->assertFalse($a['native_quiz'], 'a switch in the Ittai release file must not turn the quiz on for a new business');
            $this->assertTrue($a['native_receipts']);
        });
    }

    public function testATenantWithItsOwnFileIsNotTouchedByTheIttaiFile(): void
    {
        $this->withDir(function (string $dir) {
            file_put_contents($dir . '/app-version.ittai.json', json_encode(['android' => ['version' => '9.9.9', 'build' => 999]]));
            file_put_contents($dir . '/app-version.heritage.json', json_encode(['android' => ['version' => '2.2.35', 'build' => 67]]));
            $a = AppVersionFeed::forTenant($this->feed(), $dir, 'heritage', false)['android'];
            $this->assertSame('2.2.35', $a['version']);
            $this->assertSame(67, $a['build']);
        });
    }

    public function testAnUnreadableIttaiFileFallsBackToTheSharedRelease(): void
    {
        $this->withDir(function (string $dir) {
            file_put_contents($dir . '/app-version.ittai.json', '{nope');
            $base = $this->feed();
            $a = AppVersionFeed::forTenant($base, $dir, 'newco', false)['android'];
            $this->assertSame($base['android']['version'], $a['version']);
            $this->assertFalse($a['native_quiz']);
        });
    }

    public function test_a_broken_ittai_release_block_is_ignored_not_pushed_as_a_required_update(): void
    {
        $base = ['android' => ['version' => '2.2.24', 'build' => 130, 'min_build' => 130, 'apk_url' => '/m.apk', 'apk_sha256' => str_repeat('a', 64)]];
        $good = str_repeat('b', 64);
        // no hash, lower build than a positive integer, no url, a build that is not a number: all ignored
        foreach ([
            ['build' => 120, 'force_update' => true, 'apk_sha256' => ''],
            ['build' => 'x', 'apk_url' => '/i.apk', 'apk_sha256' => $good],
            ['build' => 70, 'apk_url' => '', 'apk_sha256' => $good],
            ['build' => 70, 'apk_url' => '/i.apk', 'apk_sha256' => 'not-a-hash'],
        ] as $bad) {
            $out = AppVersionFeed::newBusiness($base, ['android' => $bad]);
            $this->assertSame('2.2.24', $out['android']['version'], 'a broken block must not replace the release');
            $this->assertSame('/m.apk', $out['android']['apk_url']);
        }
        $ok = AppVersionFeed::newBusiness($base, ['android' => ['version' => '2.2.37', 'build' => 69, 'min_build' => 69, 'apk_url' => '/i.apk', 'apk_sha256' => $good]]);
        $this->assertSame('2.2.37', $ok['android']['version']);
        $this->assertSame(69, $ok['android']['build']);
    }
}
