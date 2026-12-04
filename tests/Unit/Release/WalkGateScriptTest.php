<?php
declare(strict_types=1);
use PHPUnit\Framework\TestCase;

/** The gate must actually sit in front of every Android release upload, and must refuse without a green record. */
final class WalkGateScriptTest extends TestCase
{
    private string $root;
    private array $made = [];

    protected function setUp(): void { $this->root = dirname(__DIR__, 3); }
    protected function tearDown(): void { foreach ($this->made as $f) @unlink($f); }

    private function gate(string $platform, string $file, string $version): array
    {
        $cmd = 'cd ' . escapeshellarg($this->root) . ' && . scripts/lib/walk-gate.sh && walk_gate ' . escapeshellarg($platform) . ' ' . escapeshellarg($file) . ' ' . escapeshellarg($version) . ' 2>&1';
        exec('bash -c ' . escapeshellarg($cmd), $out, $code);
        return [$code, implode("\n", $out)];
    }

    public function testBothAndroidReleaseScriptsCallTheGateBeforeUploading(): void
    {
        foreach (['scripts/ittai-tenant-release.sh', 'scripts/android-field-release.sh'] as $s) {
            $src = file_get_contents($this->root . '/' . $s);
            $gate = strpos($src, 'walk_gate android');
            $deploy = strpos($src, 'scripts/deploy-safe.sh', (int)strpos($src, 'cmd_publish()'));
            $this->assertNotFalse($gate, "$s does not call the walk gate");
            $this->assertLessThan($deploy, $gate, "$s uploads before the gate");
        }
    }

    public function testRefusesWithoutARecord(): void
    {
        $f = tempnam(sys_get_temp_dir(), 'app'); $this->made[] = $f;
        [$code, $out] = $this->gate('ios', $f, '0.0.0-gate-none');
        $this->assertSame(1, $code);
        $this->assertStringContainsString('no walk record', $out);
    }

    public function testAllowsAGreenRecordAndRefusesASkippedStage(): void
    {
        $f = tempnam(sys_get_temp_dir(), 'app'); file_put_contents($f, 'binary'); $this->made[] = $f;
        $rev = $this->root . '/docs/reviews/gate-test-review.md'; file_put_contents($rev, 'review'); $this->made[] = $rev;
        $stages = []; for ($i = 0; $i <= 12; $i++) $stages[(string)$i] = 'ok';
        $rec = ['platform' => 'ios', 'version' => '0.0.0-gate-test', 'commit' => 'abc1234', 'artifact_sha256' => hash_file('sha256', $f),
            'device' => 'x', 'business' => 'qatest', 'date' => '2026-12-04', 'lane' => 'standard', 'stages' => $stages,
            'tests_passed' => true, 'codex' => ['required' => true, 'review_file' => $rev]];
        $path = $this->root . '/docs/reviews/walk-record-ios-0.0.0-gate-test.json'; $this->made[] = $path;
        file_put_contents($path, json_encode($rec));
        [$code, $out] = $this->gate('ios', $f, '0.0.0-gate-test');
        $this->assertSame(0, $code, $out);
        $rec['stages']['4'] = 'skip:offline not run'; file_put_contents($path, json_encode($rec));
        [$code, $out] = $this->gate('ios', $f, '0.0.0-gate-test');
        $this->assertSame(1, $code);
        $this->assertStringContainsString('stage 4 skipped', $out);
    }
}
