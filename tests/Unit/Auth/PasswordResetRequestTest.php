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
