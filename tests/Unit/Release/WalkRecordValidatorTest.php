<?php
declare(strict_types=1);
use PHPUnit\Framework\TestCase;

final class WalkRecordValidatorTest extends TestCase
{
    private const SHA = 'a1b2c3d4e5f60718293a4b5c6d7e8f90a1b2c3d4e5f60718293a4b5c6d7e8f90';

    private function build(array $o = []): array
    {
        return $o + ['platform' => 'android', 'version' => '2.2.41', 'commit' => 'abc1234def', 'artifact_sha256' => self::SHA,
            'tests_passed' => true, 'touches_sensitive' => false, 'codex_file_exists' => false, 'make_up_overdue' => false];
    }
    private function record(array $o = []): array
    {
        $stages = []; foreach (WalkRecordValidator::STAGES as $n) $stages[(string)$n] = 'ok';
        return $o + ['platform' => 'android', 'version' => '2.2.41', 'commit' => 'abc1234', 'artifact_sha256' => self::SHA,
            'device' => 'RFCT703BPCK', 'business' => 'qatest', 'date' => '2026-12-04', 'lane' => 'standard', 'stages' => $stages];
    }

    public function testAllStagesOkAllowsTheRelease(): void
    {
        $this->assertSame([], WalkRecordValidator::refusals($this->record(), $this->build()));
    }
    public function testASkippedStageIsNotReadyOnTheStandardLane(): void
    {
        $r = $this->record(); $r['stages']['4'] = 'skip:offline not run';
        $w = WalkRecordValidator::refusals($r, $this->build());
        $this->assertCount(1, $w);
        $this->assertStringContainsString('stage 4 skipped', $w[0]);
    }
    public function testAFailedOrMissingStageRefuses(): void
    {
        $r = $this->record(); $r['stages']['3'] = 'fail:gate loops'; unset($r['stages']['7']);
        $w = implode('|', WalkRecordValidator::refusals($r, $this->build()));
        $this->assertStringContainsString('stage 3 failed', $w);
        $this->assertStringContainsString('stage 7 has no result', $w);
    }
    public function testASkipWithNoReasonRefuses(): void
    {
        $r = $this->record(); $r['stages']['9'] = 'skip:';
        $this->assertStringContainsString('no reason', implode('|', WalkRecordValidator::refusals($r, $this->build())));
    }
    public function testTheFileMustBeTheFileThatWasWalked(): void
    {
        $w = implode('|', WalkRecordValidator::refusals($this->record(), $this->build(['artifact_sha256' => str_repeat('b', 64)])));
        $this->assertStringContainsString('checksum differs', $w);
    }
    public function testVersionPlatformAndCommitMustMatch(): void
    {
        $w = implode('|', WalkRecordValidator::refusals($this->record(), $this->build(['version' => '2.2.42', 'platform' => 'ios', 'commit' => 'ffff000'])));
        $this->assertStringContainsString('not 2.2.42', $w);
        $this->assertStringContainsString('not ios', $w);
        $this->assertStringContainsString('different commit', $w);
    }
    public function testUnitTestsMustHavePassed(): void
    {
        $this->assertStringContainsString('unit tests', implode('|', WalkRecordValidator::refusals($this->record(), $this->build(['tests_passed' => false]))));
    }
    public function testSensitiveChangesNeedAReviewFile(): void
    {
        $r = $this->record(['codex' => ['required' => true, 'review_file' => 'x.md']]);
        $this->assertStringContainsString('no Codex', implode('|', WalkRecordValidator::refusals($r, $this->build(['touches_sensitive' => true]))));
        $this->assertSame([], WalkRecordValidator::refusals($r, $this->build(['touches_sensitive' => true, 'codex_file_exists' => true])));
        $this->assertStringContainsString('must say a Codex review', implode('|', WalkRecordValidator::refusals($this->record(), $this->build(['touches_sensitive' => true, 'codex_file_exists' => true]))));
    }
    public function testCriticalLaneMaySkipOtherStagesButNotTheSmokeSetAndMustNameTheMakeUp(): void
    {
        $r = $this->record(['lane' => 'critical', 'critical' => ['stages_run' => [0, 1, 3, 4], 'make_up_by' => '2026-12-05']]);
        $r['stages']['5'] = 'skip:not on the fix path'; $r['stages']['9'] = 'skip:not on the fix path';
        $this->assertSame([], WalkRecordValidator::refusals($r, $this->build()));
        $r['stages']['3'] = 'skip:no time';
        $this->assertStringContainsString('smoke set', implode('|', WalkRecordValidator::refusals($r, $this->build())));
        $r2 = $this->record(['lane' => 'critical']); $r2['stages']['5'] = 'skip:x';
        $w = implode('|', WalkRecordValidator::refusals($r2, $this->build()));
        $this->assertStringContainsString('list the stages that were run', $w);
        $this->assertStringContainsString('full walk will be done', $w);
    }
    public function testAStandardReleaseWaitsForAnOverdueCriticalMakeUp(): void
    {
        $this->assertStringContainsString('waiting for its full walk', implode('|', WalkRecordValidator::refusals($this->record(), $this->build(['make_up_overdue' => true]))));
    }
}
