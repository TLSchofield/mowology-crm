<?php
declare(strict_types=1);
use PHPUnit\Framework\TestCase;

final class DesktopLoginEmailTest extends TestCase
{
    public function testNamesTheOwnerAndLinksTheBusinessOwnHost(): void
    {
        $m = DesktopLoginEmail::build('Sam Chapman', 'heritage.ittai.ca');
        $this->assertNotNull($m);
        $this->assertSame('Ittai on your computer', $m['subject']);
        $this->assertStringContainsString('Hi Sam,', $m['html']);
        $this->assertStringContainsString('href="https://heritage.ittai.ca"', $m['html']);
        $this->assertStringContainsString('Bookmark it: <b>heritage.ittai.ca</b>', $m['html']);
        $this->assertStringContainsString('(778) 846-9273', $m['html']);
    }
    public function testAnotherBusinessGetsItsOwnHostAndNeverTheFirstOnes(): void
    {
        $m = DesktopLoginEmail::build('Claudia Lee', 'ferntree.ittai.ca');
        $this->assertStringContainsString('ferntree.ittai.ca', $m['html']);
        $this->assertStringNotContainsString('heritage', $m['html']);
    }
    public function testNameIsEscapedAndFallsBackToThere(): void
    {
        $this->assertStringContainsString('Hi &lt;b&gt;x&lt;/b&gt;,', DesktopLoginEmail::build('<b>x</b> Lee', 'a.ittai.ca')['html']);
        $this->assertSame('there', DesktopLoginEmail::firstName('   '));
        $this->assertSame('there', DesktopLoginEmail::firstName(str_repeat('a', 60)));
    }
    public function testOnlyAPlainHostIsEverLinked(): void
    {
        foreach (['', 'javascript:alert(1)', 'a.ittai.ca/evil', 'a.ittai.ca"onclick="x', 'localhost', 'HTTPS://a.ittai.ca', "a.ittai.ca\n"] as $bad) {
            $this->assertNull(DesktopLoginEmail::build('Sam', $bad), $bad);
        }
        $this->assertSame('a.ittai.ca', DesktopLoginEmail::safeHost('A.ITTAI.CA'));
    }
    public function testNoTradeWordsAndNoStalePhoneInstallLine(): void
    {
        $t = strtolower(strip_tags(DesktopLoginEmail::build('Sam', 'a.ittai.ca')['html']));
        foreach (['landscap', 'lawn', 'garden', 'mow', 'open this email on your phone'] as $w) $this->assertStringNotContainsString($w, $t, $w);
    }

    public function testTheClaimEndpointSendsItAfterTheAnswerAndNeverLetsAFailureBreakTheClaim(): void
    {
        $src = file_get_contents(dirname(__DIR__, 3) . '/public/api/auth/signup-confirm.php');
        $answer = strpos($src, "echo json_encode(['ok' => true, 'token'");
        $send = strpos($src, 'DesktopLoginEmail::build');
        $this->assertNotFalse($answer);
        $this->assertGreaterThan($answer, $send, 'the email must come after the answer is written');
        $this->assertGreaterThan($answer, strpos($src, 'fastcgi_finish_request'));
        $try = strrpos(substr($src, 0, $send), 'try {');
        $this->assertNotFalse($try, 'the send must sit inside try/catch');
        $this->assertStringContainsString("catch (Throwable \$e) { error_log('[signup] Desktop email failed", $src);
    }
}
