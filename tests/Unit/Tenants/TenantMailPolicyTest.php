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

        self::assertTrue($policy->smsAllowed());
        self::assertTrue($policy->ownerAutomationMailAllowed());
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
}
