<?php
declare(strict_types=1);
use PHPUnit\Framework\TestCase;

final class HelperInviteEmailTest extends TestCase
{
    public function testNamesTheOwnerAndTheBusinessAndLinksOnce(): void
    {
        $m = HelperInviteEmail::build('Sara Lee', 'Sam', 'Heritage Tree Service', 'https://heritage.ittai.ca/loginAuth/reset_password.php?token=abc123', 72);
        $this->assertNotNull($m);
        $this->assertSame('Sam asked you to help with Heritage Tree Service on Ittai', $m['subject']);
        $this->assertStringContainsString('Hi Sara,', $m['html']);
        $this->assertStringContainsString('72 hours', $m['html']);
        $this->assertSame(1, substr_count($m['html'], 'reset_password.php?token=abc123'));
    }
    public function testEscapesNamesAndRefusesAnythingButAnHttpsLink(): void
    {
        $m = HelperInviteEmail::build('<b>x</b>', '<i>Sam</i>', 'A&B', 'https://a.ittai.ca/x?t=1', 72);
        $this->assertStringContainsString('&lt;i&gt;Sam&lt;/i&gt;', $m['html']);
        $this->assertStringNotContainsString('<i>Sam</i>', $m['html']);
        foreach (['javascript:alert(1)', 'http://a.ittai.ca/x', 'https://a.ittai.ca"onclick="x', ''] as $bad) {
            $this->assertNull(HelperInviteEmail::build('A', 'B', 'C', $bad, 72), $bad);
        }
    }

    public function testNamesCanNeverBreakTheSubjectLine(): void
    {
        $m = HelperInviteEmail::build('A', "Sam\r\nBcc: x@evil.test", "Biz\nInc", 'https://a.ittai.ca/x', 72);
        $this->assertDoesNotMatchRegularExpression('/[\r\n]/', $m['subject']);
    }
}

