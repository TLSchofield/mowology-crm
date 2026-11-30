<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../app/Services/Messaging/EmailLog.php';
require_once __DIR__ . '/../../../app/Services/Messaging/EmailDeliveryHealth.php';
require_once __DIR__ . '/../../../app/Services/Messaging/MessagingService.php';

class EmailDeliveryHealthTest extends TestCase
{
    public function testLineCarriesHandoffAndQueueRef(): void
    {
        $l = EmailLog::line('a@b.ca', '123456 is your Ittai code', 'PHPMailer SMTP (h)', true, 100, 0, 1.234, "1vPxyz-0001AB-2C\n");
        $this->assertStringContainsString("\thandoff=1.23s\tqueue=1vPxyz-0001AB-2C", $l);
        $this->assertStringNotContainsString("\n\t", $l);
    }

    public function testOldLinesStillFormat(): void
    {
        $this->assertCount(6, explode("\t", rtrim(EmailLog::line('a@b.ca', 's', 'x', true, 1, 0))));
    }

    public function testSummaryUsesOnlyCodesAndLastN(): void
    {
        $lines = [
            EmailLog::line('a@b.ca', '111111 is your Ittai code', 'PHPMailer SMTP (h)', true, 1, 0, 2.0),
            EmailLog::line('a@b.ca', 'Reset your password', 'PHPMailer SMTP (h)', true, 1, 0, 90.0),
            EmailLog::line('a@b.ca', '222222 is your Ittai code', 'PHPMailer SMTP (h)', true, 1, 0, 4.0),
            EmailLog::line('a@b.ca', '333333 is your Ittai code', 'PHPMailer SMTP (h)', false, 1, 0, 15.0),
            EmailLog::line('a@b.ca', '444444 is your Ittai code', 'PHPMailer SMTP (h)', true, 1, 0),
        ];
        $s = EmailDeliveryHealth::summarize($lines);
        $this->assertSame(2, $s['count']);
        $this->assertSame(3.0, $s['median']);
        $this->assertSame(4.0, $s['slowest']);
        $this->assertSame(1, $s['failed']);
        $this->assertStringNotContainsString('@', $s['line']);
    }

    public function testEmptyIsPlain(): void
    {
        $this->assertSame(0, EmailDeliveryHealth::summarize([])['count']);
    }

    public function testConnectFailureDetection(): void
    {
        $this->assertTrue(_smtpConnectFailed('SMTP Error: Could not connect to SMTP host. Failed to connect to server'));
        $this->assertTrue(_smtpConnectFailed('SMTP connect() failed. https://x'));
        $this->assertFalse(_smtpConnectFailed('SMTP Error: data not accepted.'));
        $this->assertFalse(_smtpConnectFailed('Connection timed out'));
        $this->assertFalse(_smtpConnectFailed('SMTP Error: The following recipients failed: x'));
    }

    public function testPlainTextOfHtml(): void
    {
        $t = _plainTextOf('<style>a{}</style><p>Your code</p><div><b>123456</b></div>Valid &amp; short');
        $this->assertStringContainsString("Your code\n123456", $t);
        $this->assertStringContainsString('Valid & short', $t);
        $this->assertStringNotContainsString('<', $t);
    }

    public function testForgotLoadsBusinessIdentity(): void
    {
        $src = (string)file_get_contents(__DIR__ . '/../../../public/api/auth/forgot.php');
        $this->assertMatchesRegularExpression("#require_once APP_ROOT \\. '/Services/BusinessIdentity\\.php';#", $src);
    }
}
