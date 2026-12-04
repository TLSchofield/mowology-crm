<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../app/Core/TenantMailPolicy.php';

final class TenantMailPolicyTest extends TestCase
{
    public function testDefaultBusinessIsAlwaysAllowedEvenWhenReaderFails(): void
    {
        $policy = new TenantMailPolicy(true, static function (string $key) {
            throw new RuntimeException('database unavailable');
        });

        self::assertTrue($policy->smsAllowed(), 'the original business always sends its own texts');
        self::assertFalse($policy->ownerAutomationMailAllowed(), 'owner automation email is off for it too until switched on');
    }

    public function testTenantIsDeniedByDefault(): void
    {
        $policy = new TenantMailPolicy(false, static fn(string $key) => false);

        self::assertFalse($policy->smsAllowed());
        self::assertFalse($policy->ownerAutomationMailAllowed());
    }

    public function testTenantIsAllowedOnlyByExactFlag(): void
    {
        $policy = new TenantMailPolicy(false, static fn(string $key) => '1');

        self::assertTrue($policy->smsAllowed());
        self::assertTrue($policy->ownerAutomationMailAllowed());
    }

    public function testReaderErrorsDenyTenant(): void
    {
        $policy = new TenantMailPolicy(false, static function (string $key) {
            throw new RuntimeException('database unavailable');
        });

        self::assertFalse($policy->smsAllowed());
        self::assertFalse($policy->ownerAutomationMailAllowed());
    }

    public function testSmsAndFiveOwnerSendersCallPolicy(): void
    {
        $root = dirname(__DIR__, 3);
        $sources = [
            'sms' => [$root . '/app/Services/Messaging/MessagingService.php', '->smsAllowed()'],
            'urgent' => [$root . '/app/Modules/ChiefOfStaff/Services/CharlieForemanService.php', '->ownerAutomationMailAllowed()'],
            'morning and month close' => [$root . '/app/Modules/ChiefOfStaff/Cron/charlie_morning_brief.php', '->ownerAutomationMailAllowed()'],
            'receipt archive' => [$root . '/app/Modules/Expenses/Services/ReceiptArchiveService.php', '->ownerAutomationMailAllowed()'],
            'trip report' => [$root . '/app/Modules/Driver/Services/TripReportService.php', '->ownerAutomationMailAllowed()'],
        ];

        foreach ($sources as $name => [$file, $call]) {
            self::assertStringContainsString($call, (string)file_get_contents($file), $name);
        }
        $cron = (string)file_get_contents($sources['morning and month close'][0]);
        self::assertGreaterThanOrEqual(2, substr_count($cron, '->ownerAutomationMailAllowed()'));
    }

    public function testDailyBriefEmailIsOffForEveryoneUntilSwitchedOn(): void
    {
        foreach ([true, false] as $default) {
            $off = new TenantMailPolicy($default, static fn(string $key) => false);
            self::assertFalse($off->dailyBriefEmailEnabled(), 'unset is off, even for the original business');
            $other = new TenantMailPolicy($default, static fn(string $key) => '0');
            self::assertFalse($other->dailyBriefEmailEnabled());
            $broken = new TenantMailPolicy($default, static function (string $key) { throw new RuntimeException('db'); });
            self::assertFalse($broken->dailyBriefEmailEnabled(), 'fails closed');
            $on = new TenantMailPolicy($default, static fn(string $key) => $key === 'owner_daily_brief_email' ? '1' : false);
            self::assertTrue($on->dailyBriefEmailEnabled());
        }
    }
}
