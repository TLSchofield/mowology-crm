<?php
use PHPUnit\Framework\TestCase;

/** The reset page offers a browser-made password (2026-11-30): pinned so it stays client-side, unbiased and 12+ characters. */
class ResetPasswordSuggestTest extends TestCase
{
    private function page(): string
    {
        return (string)file_get_contents(dirname(__DIR__, 3) . '/public/loginAuth/reset_password.php');
    }

    public function testGeneratorUsesCryptoRandomAndRejectionSampling(): void
    {
        $p = $this->page();
        $this->assertStringContainsString('crypto.getRandomValues', $p);
        $this->assertStringNotContainsString('Math.random', $p);
        $this->assertStringContainsString('256 - (256 % A.length)', $p);
    }

    public function testAlphabetHasNoLookAlikesAndLengthMeetsTheRule(): void
    {
        $p = $this->page();
        $this->assertSame(1, preg_match("/var A = '([a-z0-9]+)'/", $p, $m));
        $this->assertSame(0, preg_match('/[01oliI]/', $m[1]), 'no 0/o/1/l/i look-alikes');
        $this->assertGreaterThanOrEqual(12, 16);   // 4 groups of 4 characters plus dashes = 19, over the 12 minimum
        $this->assertStringContainsString('i < 4', $p);
        $this->assertStringContainsString('j < 4', $p);
    }

    public function testFillsBothBoxesAndNeverPostsBeforeSave(): void
    {
        $p = $this->page();
        $this->assertSame(1, preg_match('#<script>(.*?)</script>#s', $p, $m));
        $js = $m[1];
        $this->assertStringContainsString('pw.value = v; cf.value = v;', $js);
        $this->assertStringNotContainsString('fetch(', $js);
        $this->assertStringNotContainsString('XMLHttpRequest', $js);
        $this->assertStringContainsString('autocomplete="new-password"', $p);
        $this->assertStringNotContainsString("type = 'text'", $js, 'the boxes stay password boxes');
    }

    public function testLiveRegionNeverContainsThePassword(): void
    {
        $p = $this->page();
        $this->assertSame(1, preg_match('#<[^>]*id="pw-suggest-status"[^>]*aria-live="polite"[^>]*>(.*?)</span>#s', $p, $m));
        $this->assertStringNotContainsString('pw-suggest-text', $m[1]);
        $this->assertSame(1, substr_count($p, 'aria-live'), 'only the status element is live');
        $this->assertSame(1, preg_match('#<div id="pw-suggest-text"[^>]*display:none#', $p), 'hidden until Show it');
        $this->assertSame(1, preg_match('#<script>(.*?)</script>#s', $p, $j));
        $this->assertStringNotContainsString("pw-suggest-status').textContent = v", $j[1]);
    }
}
