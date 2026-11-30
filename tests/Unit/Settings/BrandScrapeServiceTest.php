<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

class BrandScrapeServiceTest extends TestCase
{
    private BrandScrapeService $svc;

    protected function setUp(): void
    {
        $this->svc = new BrandScrapeService();
    }

    private const HTML = <<<'HTML'
<html><head><title>Claudia's Gardens | Home</title>
<meta property="og:site_name" content="Claudia's Gardens">
<meta name="theme-color" content="#1F6F54">
<link rel="stylesheet" href="/css/site.css">
<link rel="icon" href="/favicon.png">
<script type="application/ld+json">{"@type":"LocalBusiness","telephone":"604-555-0100","address":{"streetAddress":"1 Rose St","addressLocality":"Burnaby","addressRegion":"BC","postalCode":"V5A 1A1"}}</script>
</head><body><img class="site-logo" src="img/logo.png" alt="Claudia logo">
<a href="mailto:hello@claudias.ca?subject=x">mail</a></body></html>
HTML;

    public function testAnalyzeFindsNameLogoContact(): void
    {
        $r = $this->svc->analyzeHtml(self::HTML, 'https://claudias.ca/about/');
        $this->assertSame("Claudia's Gardens", $r['name']);
        $this->assertSame('https://claudias.ca/about/img/logo.png', $r['logo_urls'][0]);
        $this->assertSame('#1F6F54', $r['theme_color']);
        $this->assertSame('hello@claudias.ca', $r['email']);
        $this->assertSame('604-555-0100', $r['phone']);
        $this->assertSame('1 Rose St, Burnaby, BC, V5A 1A1', $r['address']);
        $this->assertContains('https://claudias.ca/css/site.css', $r['_css_urls']);
    }

    public function testColoursIgnoreWhiteBlackGreyAndRankVariables(): void
    {
        $css = ':root{--brand-primary:#c0392b} a{color:#fff} p{color:#222} .x{background:#cccccc} .y{color:#2ECC71} .z{color:#2ecc71}';
        $c = $this->svc->extractColours($css, '');
        $hexes = array_column($c, 'hex');
        $this->assertSame('#C0392B', $hexes[0]);
        $this->assertContains('#2ECC71', $hexes);
        $this->assertNotContains('#FFFFFF', $hexes);
        $this->assertNotContains('#222222', $hexes);
        $this->assertNotContains('#CCCCCC', $hexes);
    }

    public function testPrivateAddressesAreRefused(): void
    {
        $this->assertNotTrue($this->svc->hostIsPublic('http://127.0.0.1/'));
        $this->assertNotTrue($this->svc->hostIsPublic('http://192.168.1.5/'));
        $this->assertNotTrue($this->svc->hostIsPublic('http://169.254.169.254/latest'));
        $r = $this->svc->scrape('http://localhost/');
        $this->assertFalse($r['ok']);
    }

    public function testNormaliseUrl(): void
    {
        $this->assertSame('https://claudias.ca', $this->svc->normaliseUrl('claudias.ca'));
        $this->assertNull($this->svc->normaliseUrl('nonsense'));
        $this->assertNull($this->svc->normaliseUrl(''));
    }

    public function testPhoneAndEmailFromPlainTextAndContactLink(): void
    {
        $html = '<html><body><a href="/contact/">CONTACT</a><p>Claudia Bialostozky</p><p>778 316 6065</p><p>claudia@example.com</p></body></html>';
        $r = $this->svc->analyzeHtml($html, 'https://example.com/');
        $this->assertSame('778 316 6065', $r['phone']);
        $this->assertSame('claudia@example.com', $r['email']);
        $this->assertSame(['https://example.com/contact/'], $r['contact_urls']);
    }

    public function testPhoneNotTakenFromScriptsOrLongNumbers(): void
    {
        $html = '<html><body><script>var x="604-555-0100";</script><p>Order 12345678901234</p></body></html>';
        $r = $this->svc->analyzeHtml($html, 'https://example.com/');
        $this->assertSame('', $r['phone']);
    }

    public function testCertificationBadgesNeverBeatTheBusinessOwnLogo(): void
    {
        $html = '<html><head><title>Heritage Tree Service</title><link rel="apple-touch-icon" href="/own-icon.png"></head><body>'
              . '<img class="logo-image" src="/uploads/ISAlogo1.jpg" alt="ISA certified arborist">'
              . '<header><a href="/"><img src="/uploads/heritage-mark.png" alt="Heritage Tree Service"></a></header>'
              . '<footer><img src="/uploads/bbb-logo.png" alt="BBB accredited"></footer></body></html>';
        $r = $this->svc->analyzeHtml($html, 'https://heritagetreeservice.ca/');
        $this->assertSame('https://heritagetreeservice.ca/uploads/heritage-mark.png', $r['logo_urls'][0]);
        $this->assertSame('https://heritagetreeservice.ca/own-icon.png', $r['logo_urls'][1]);
        $this->assertGreaterThan(array_search('https://heritagetreeservice.ca/own-icon.png', $r['logo_urls']),
            array_search('https://heritagetreeservice.ca/uploads/ISAlogo1.jpg', $r['logo_urls']));
    }

    public function testLogoQualityGrades(): void
    {
        $this->assertSame('good', $this->svc->assessLogo(500, 470)['quality']);   // crisp
        $this->assertSame('ok', $this->svc->assessLogo(150, 118)['quality']);     // fine on screen, soft in print
        $low = $this->svc->assessLogo(16, 16);                                    // favicon
        $this->assertSame('low', $low['quality']);
        $this->assertStringContainsString('Upload', $low['advice']);
        $this->assertSame('good', $this->svc->assessLogo(1200, 300)['quality']);  // wide wordmark
    }
}
