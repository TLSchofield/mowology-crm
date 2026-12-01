<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../app/Modules/Auth/Services/PasswordResetRequest.php';
require_once __DIR__ . '/../../../app/Core/LegalDoc.php';

final class PasswordResetRequestTest extends TestCase
{
    public function testEmailShape(): void
    {
        $this->assertTrue(PasswordResetRequest::validEmail('a@b.ca'));
        $this->assertFalse(PasswordResetRequest::validEmail('a@b'));
        $this->assertFalse(PasswordResetRequest::validEmail(''));
        $this->assertFalse(PasswordResetRequest::validEmail(str_repeat('a', 250) . '@b.ca'));
    }

    public function testASecondRequestInsideTheWindowIsADuplicate(): void
    {
        $this->assertFalse(PasswordResetRequest::isDuplicate(null), 'no link yet');
        $this->assertTrue(PasswordResetRequest::isDuplicate(0));
        $this->assertTrue(PasswordResetRequest::isDuplicate(8), 'the forwarder retry came about 8 seconds later');
        $this->assertTrue(PasswordResetRequest::isDuplicate(PasswordResetRequest::DUPLICATE_WINDOW - 1));
        $this->assertFalse(PasswordResetRequest::isDuplicate(PasswordResetRequest::DUPLICATE_WINDOW), 'a real second wish gets its own email');
    }

    public function testRequestChecksForADuplicateBeforeMakingATokenOrSending(): void
    {
        $src = (string)file_get_contents(__DIR__ . '/../../../app/Modules/Auth/Services/PasswordResetRequest.php');
        $dup = strpos($src, 'self::reserveToken(');
        $this->assertNotFalse($dup);
        $this->assertLessThan(strpos($src, 'sendCrmEmail('), $dup, 'reserved before anything is sent');
        $this->assertStringContainsString('FOR UPDATE', $src, 'one request at a time per user');
        $this->assertStringNotContainsString('token <> ?', $src, 'no after-send sweep that could delete a concurrent request\'s link');
        $this->assertStringContainsString('AND token = ?', $src, 'a failed send gives its own reservation back');
    }

    public function testTheWebResetMailUsesTheBusinessIdentityNotMowologysFooter(): void
    {
        $src = (string)file_get_contents(__DIR__ . '/../../../public/forgot-password.php');
        $this->assertStringContainsString('BusinessIdentity::get()', $src);
        $this->assertStringContainsString('Tenant::appUrl()', $src, 'a business other than Mowology links to its own reset page');
        $this->assertStringContainsString('PasswordResetRequest::reserveToken(', $src, 'the web form takes the same row-locked reservation as the phone');
        $this->assertStringNotContainsString("INSERT INTO password_reset_tokens", $src, 'no inline insert beside the reservation');
        $this->assertStringNotContainsString("DELETE FROM password_reset_tokens WHERE user_id = ?\")", $src, 'no inline sweep that could kill a concurrent request\'s link');
        $this->assertStringContainsString('Tenant::ownAddress()', $src, 'no relative link when appUrl is empty');
        $this->assertStringContainsString("no registered address", $src, 'with no address nothing is sent');
        $this->assertStringContainsString('AND token = ?', $src, 'a failed send gives the reservation back');
        $this->assertLessThan(strpos($src, 'sendCrmEmail($email'), strpos($src, 'reserveToken('));
        $this->assertGreaterThan(strpos($src, 'try {', (int)strpos($src, '$tokenHash')), strpos($src, 'PasswordResetRequest::reserveToken('), 'the reservation and the send sit inside a try, so an error shows the same page and gives the link back');
        $this->assertStringContainsString('Web password reset error', $src);
        $this->assertStringContainsString("/[\\r\\n\\x00-\\x1F]+/", $src, 'line breaks are stripped from the business name used in the Subject');
        // The phone number and tagline may appear only as Mowology's own footer, never inside the HTML body literal.
        $body = substr($src, (int)strpos($src, '<<<HTML'), (int)strpos($src, "\nHTML;") - (int)strpos($src, '<<<HTML'));
        $this->assertStringNotContainsString('(778) 846-9273', $body);
        $this->assertStringNotContainsString('Mowology Landscaping', $body);
    }

    public function testForwardSignatureAcceptedOnlyWhenFreshAndForTheSameClient(): void
    {
        $secret = str_repeat('s', 40);
        $now = 1_800_000_000;
        $h = ($now - 10) . '.' . PasswordResetRequest::forwardSignature($secret, $now - 10, '203.0.113.9', 'A@B.ca');
        $this->assertTrue(PasswordResetRequest::forwardIsValid($secret, $h, '203.0.113.9', 'a@b.ca', $now));
        $this->assertFalse(PasswordResetRequest::forwardIsValid($secret, $h, '203.0.113.10', 'a@b.ca', $now), 'other ip');
        $this->assertFalse(PasswordResetRequest::forwardIsValid($secret, $h, '203.0.113.9', 'x@b.ca', $now), 'other email');
        $this->assertFalse(PasswordResetRequest::forwardIsValid($secret, $h, '203.0.113.9', 'a@b.ca', $now + 500), 'stale');
        $this->assertFalse(PasswordResetRequest::forwardIsValid('other' . $secret, $h, '203.0.113.9', 'a@b.ca', $now), 'other secret');
        $this->assertFalse(PasswordResetRequest::forwardIsValid($secret, 'junk', '203.0.113.9', 'a@b.ca', $now));
        $this->assertFalse(PasswordResetRequest::forwardIsValid('', $h, '203.0.113.9', 'a@b.ca', $now));
    }

    public function testLegalDocBecomesHeadingsParagraphsAndBullets(): void
    {
        $d = LegalDoc::fromHtml('<nav><a>1</a></nav><main><section id="a"><h2>1. The agreement</h2><p>These <strong>terms</strong>  apply.</p><ul><li>One</li></ul></section></main>',
            'Terms of Service', '2026-11-14', 'November 14, 2026');
        $this->assertCount(1, $d['sections']);
        $this->assertSame('1. The agreement', $d['sections'][0]['heading']);
        $this->assertSame([['type' => 'p', 'text' => 'These terms apply.'], ['type' => 'li', 'text' => 'One']], $d['sections'][0]['blocks']);
    }

    public function testRealTermsFileParses(): void
    {
        require_once __DIR__ . '/../../../public/includes/legal/ittai-legal.php';
        ob_start();
        require __DIR__ . '/../../../public/includes/legal/ittai-terms-body.php';
        $d = LegalDoc::fromHtml((string)ob_get_clean(), 'Terms', TERMS_VERSION, TERMS_EFFECTIVE);
        $this->assertGreaterThanOrEqual(15, count($d['sections']));
        $this->assertNotSame('', $d['sections'][0]['heading']);
    }
}
