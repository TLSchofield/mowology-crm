<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../app/Modules/Auth/Services/ResetForwardThrottle.php';
require_once __DIR__ . '/../../../app/Modules/Auth/Services/ResetForwarder.php';

final class ResetForwardThrottleTest extends TestCase
{
    private string $file;
    protected function setUp(): void { $this->file = tempnam(sys_get_temp_dir(), 'rft'); }
    protected function tearDown(): void { @unlink($this->file); }

    public function testSameEmailStopsAtThree(): void
    {
        for ($i = 0; $i < 3; $i++) $this->assertTrue(ResetForwardThrottle::take($this->file, '1.1.1.1', 'a@b.ca', 1000 + $i));
        $this->assertFalse(ResetForwardThrottle::take($this->file, '1.1.1.1', 'A@b.ca ', 1010));
    }

    public function testEachAddressStopsAtThirtyWithDifferentEmails(): void
    {
        for ($i = 0; $i < 30; $i++) $this->assertTrue(ResetForwardThrottle::take($this->file, '2.2.2.2', "u$i@b.ca", 1000 + $i));
        $this->assertFalse(ResetForwardThrottle::take($this->file, '2.2.2.2', 'new@b.ca', 1100));
        $this->assertTrue(ResetForwardThrottle::take($this->file, '3.3.3.3', 'new@b.ca', 1100), 'another phone is not held up');
    }

    public function testWindowExpires(): void
    {
        for ($i = 0; $i < 3; $i++) ResetForwardThrottle::take($this->file, '1.1.1.1', 'a@b.ca', 1000);
        $this->assertFalse(ResetForwardThrottle::take($this->file, '1.1.1.1', 'a@b.ca', 1500));
        $this->assertTrue(ResetForwardThrottle::take($this->file, '1.1.1.1', 'a@b.ca', 1000 + ResetForwardThrottle::WINDOW + 1));
    }

    public function testStoresNoPlainEmailOrAddress(): void
    {
        ResetForwardThrottle::take($this->file, '9.9.9.9', 'secret@person.ca', 1000);
        $raw = (string)file_get_contents($this->file);
        $this->assertStringNotContainsString('secret@person.ca', $raw);
        $this->assertStringNotContainsString('9.9.9.9', $raw);
    }

    public function testUnwritableFileFailsOpen(): void
    {
        $this->assertTrue(ResetForwardThrottle::take('/nonexistent-dir/x.json', '1.1.1.1', 'a@b.ca', 1000));
    }

    public function testRetryRule(): void
    {
        $this->assertTrue(ResetForwarder::shouldRetry(28, 0), 'timeout with no answer');
        $this->assertFalse(ResetForwarder::shouldRetry(28, 200), 'answered, then the connection dragged on: never send it again');
        $this->assertFalse(ResetForwarder::shouldRetry(18, 200));
        $this->assertTrue(ResetForwarder::shouldRetry(0, 503));
        $this->assertFalse(ResetForwarder::shouldRetry(0, 200));
        $this->assertTrue(ResetForwarder::shouldRetry(0, 0), 'never finished');
        $this->assertFalse(ResetForwarder::shouldRetry(0, 400), 'a 4xx is an answer, not a fault');
    }

    public function testNoJobsDeliversNothing(): void
    {
        $this->assertSame(0, ResetForwarder::run([]));
    }

    public function testRetryableStatuses(): void
    {
        foreach ([408, 425, 429] as $c) $this->assertTrue(ResetForwarder::shouldRetry(0, $c), (string)$c);
    }

    public function testFullFileEvictsOldestAndKeepsServing(): void
    {
        $data = [];
        for ($i = 0; $i < ResetForwardThrottle::MAX_KEYS + 50; $i++) $data["x$i"] = [1000 + $i];
        file_put_contents($this->file, json_encode($data));
        $this->assertTrue(ResetForwardThrottle::take($this->file, '7.7.7.7', 'n@b.ca', 2000));
        $after = json_decode((string)file_get_contents($this->file), true);
        $this->assertLessThanOrEqual(ResetForwardThrottle::MAX_KEYS, count($after));
        $this->assertArrayNotHasKey('x0', $after, 'oldest forgotten');
        $this->assertArrayHasKey('x' . (ResetForwardThrottle::MAX_KEYS + 49), $after);
    }

    public function testSaltChangesTheStoredKeys(): void
    {
        ResetForwardThrottle::take($this->file, '9.9.9.9', 'a@b.ca', 1000, 30, 3, 'salt1');
        $this->assertStringNotContainsString(hash('sha256', '9.9.9.9'), (string)file_get_contents($this->file));
    }

    public function testPrivateFolderIsPrivateAndNeedsASecret(): void
    {
        $this->assertNull(ResetForwardThrottle::privateFile('short'));
        $f = ResetForwardThrottle::privateFile(str_repeat('k', 40));
        $this->assertNotNull($f);
        $this->assertSame('0700', substr(sprintf('%o', fileperms(dirname($f))), -4));
        $this->assertSame($f, ResetForwardThrottle::privateFile(str_repeat('k', 40)));
        $this->assertNotSame($f, ResetForwardThrottle::privateFile(str_repeat('j', 40)));
    }

    public function testFileIsMode0600(): void
    {
        $f = sys_get_temp_dir() . '/rft-' . bin2hex(random_bytes(4));
        ResetForwardThrottle::take($f, '1.1.1.1', 'a@b.ca', 1000);
        $this->assertSame('0600', substr(sprintf('%o', fileperms($f)), -4));
        unlink($f);
    }
}
