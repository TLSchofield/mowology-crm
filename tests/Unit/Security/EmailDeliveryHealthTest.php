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

    public function testLogMasksRecipientAndSixDigitCodes(): void
    {
        $l = EmailLog::line('jane.doe@example.com', '123456 is your Ittai code', 'PHPMailer SMTP (h)', true, 5, 0, 1.5);
        $this->assertStringContainsString("\tj***@example.com\t****** is your Ittai code\t", $l);
        $this->assertStringNotContainsString('123456', $l);
        $this->assertStringNotContainsString('jane', $l);
        $this->assertSame('Order 1234567 and 12345', EmailLog::maskCodes('Order 1234567 and 12345'));
        $this->assertSame('***', EmailLog::maskRecipient('nonsense'));
        // the health line still recognises a masked code subject
        $this->assertSame(1, EmailDeliveryHealth::summarize([$l])['count']);
    }

    public function testFallbackToMailOnlyWhenServerCertainlyDidNotAccept(): void
    {
        $this->assertTrue(_mayFallBackToMail(false, 'anything'));                       // sending never began
        $this->assertTrue(_mayFallBackToMail(true, 'SMTP Error: Could not authenticate.'));
        $this->assertFalse(_mayFallBackToMail(true, 'SMTP Error: The following recipients failed: x'));   // one refused Cc after DATA: the rest were queued
        $this->assertTrue(_mayFallBackToMail(true, 'SMTP connect() failed. https://x'));
        $this->assertFalse(_mayFallBackToMail(true, 'Connection timed out'));            // may already be queued
    }

    public function testDataNotAcceptedAndTimeoutsAreNeverResent(): void
    {
        $this->assertFalse(_smtpNotAccepted('SMTP Error: data not accepted.'));   // PHPMailer also says this when the line drops after DATA
        $this->assertFalse(_smtpNotAccepted('Called Data() without being connected'));
        $this->assertFalse(_smtpNotAccepted('SMTP server error: timed out waiting for server response'));
    }

    public function testBudgetIsUnderThirtySeconds(): void
    {
        $this->assertLessThanOrEqual(20, MW_SMTP_BUDGET_SECONDS);
    }

    public function testPlainTextDropsHiddenElementsButKeepsTheLeadingPreheader(): void
    {
        $html = '<html><body><div style="display:none;max-height:0">Your code is 123456.</div><p>Hello</p>'
            . '<span style="display: none">SECRET1</span><div aria-hidden="true">SECRET2</div><div hidden>SECRET3</div>'
            . '<p style="opacity:0">SECRET4</p><p>Bye</p></body></html>';
        $t = _plainTextOf($html);
        $this->assertStringStartsWith('Your code is 123456.', $t);
        $this->assertStringContainsString('Hello', $t);
        $this->assertStringContainsString('Bye', $t);
        foreach (['SECRET1', 'SECRET2', 'SECRET3', 'SECRET4'] as $x) $this->assertStringNotContainsString($x, $t);
    }

    public function testEmptyHiddenSpacerDoesNotUseUpThePreheader(): void
    {
        $t = _plainTextOf('<body><div style="display:none"> </div><div style="display:none">Preview line</div><p>Body</p></body>');
        $this->assertStringStartsWith('Preview line', $t);
    }

    public function testHiddenTextAfterVisibleTextIsNeverAPreheader(): void
    {
        $t = _plainTextOf('<body><p>Hi</p><div style="display:none">tracking junk</div></body>');
        $this->assertSame('Hi', $t);
    }

    /** @dataProvider smsTexts */
    public function testSmsStripsAnythingLinkLike(string $in, string $expected): void
    {
        $this->assertSame($expected, _smsStripLinkLike($in));
    }

    public static function smsTexts(): array
    {
        return [
            'mixed case tld' => ['Visit Acme.Ca or shop.Example.Com', 'Visit Acme Ca or shop Example Com'],
            'known tld'      => ['Visit Acme.ca today', 'Visit Acme ca today'],
            'rare tld'       => ['See shop.example.co.uk now', 'See shop example co uk now'],
            'capital tld'    => ['Acme.CA calling', 'Acme CA calling'],
            'scheme'         => ['Pay at https://pay.example.net/x?a=1 now', 'Pay at now'],
            'www'            => ['Go www.acme.ca/q please', 'Go please'],
            'ipv4'           => ['Open 192.168.0.1 now', 'Open 192 168 0 1 now'],
            'price kept'     => ['Total $1,240.50 due', 'Total $1,240.50 due'],
            'initial kept'   => ['Ask J.Smith for it', 'Ask J.Smith for it'],
            'sentence end'   => ['We will call. Thanks.', 'We will call. Thanks.'],
        ];
    }
}
