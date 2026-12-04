<?php
declare(strict_types=1);
/**
 * WalkRecordValidator: the check behind the release gate (Tim, 2026-12-04: "updates for iOS and Android are fully
 * tested before they are deployed"). Pure: takes the decoded walk record and the facts about the build being released
 * and answers with the reasons a release must be refused. No file, database or network access.
 *
 * Record shape (docs/plans/release-gate-and-critical-lane-2026-12-04.md):
 *   platform android|ios, version, build, commit, artifact_sha256 (64 hex), device, business, date (YYYY-MM-DD),
 *   lane standard|critical, stages {"0".."12": "ok" | "fail:<why>" | "skip:<why>"},
 *   critical: {stages_run: [..], make_up_by: YYYY-MM-DD}   (critical lane only)
 *   codex: {required: bool, review_file: string|null}
 * Global namespace (require_once + new), as the other service classes.
 */
class WalkRecordValidator
{
    public const STAGES = [0, 1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12];
    /** The smoke set a critical fix must still run on a real device (install over previous, cold start and sign-in, clock and trip gates). */
    public const CRITICAL_SMOKE = [0, 1, 3];

    /**
     * @param array<string,mixed> $record  the decoded walk record
     * @param array{platform:string,version:string,commit:string,artifact_sha256:string,tests_passed:bool,touches_sensitive:bool,codex_file_exists:bool,make_up_overdue:bool} $build
     * @return string[] reasons to refuse; empty means the record allows the release (Tim's typed yes is still separate)
     */
    public static function refusals(array $record, array $build): array
    {
        $why = [];
        foreach (['platform', 'version', 'commit', 'artifact_sha256', 'device', 'business', 'date', 'lane'] as $k) {
            if (!isset($record[$k]) || !is_string($record[$k]) || trim($record[$k]) === '') $why[] = "record has no $k";
        }
        if ($why) return $why;
        if ($record['platform'] !== $build['platform']) $why[] = 'record is for ' . $record['platform'] . ', not ' . $build['platform'];
        if ($record['version'] !== $build['version']) $why[] = 'record is for version ' . $record['version'] . ', not ' . $build['version'];
        if (!preg_match('/^[0-9a-f]{64}$/', $record['artifact_sha256'])) $why[] = 'artifact_sha256 is not 64 hex characters';
        elseif (!hash_equals($record['artifact_sha256'], strtolower($build['artifact_sha256']))) $why[] = 'the file being released is not the file that was walked (checksum differs)';
        if ($record['commit'] !== $build['commit'] && strpos($build['commit'], $record['commit']) !== 0) $why[] = 'built from a different commit than the one walked';
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $record['date'])) $why[] = 'date is not YYYY-MM-DD';
        if (!in_array($record['lane'], ['standard', 'critical'], true)) $why[] = 'lane must be standard or critical';
        if (!$build['tests_passed']) $why[] = 'unit tests have not passed since the last commit';
        if (!empty($build['make_up_overdue']) && $record['lane'] === 'standard') $why[] = 'a critical build is waiting for its full walk (due within 24 hours)';

        $stages = $record['stages'] ?? null;
        if (!is_array($stages)) { $why[] = 'record has no stages'; return $why; }
        $lane = $record['lane'];
        foreach (self::STAGES as $n) {
            $v = $stages[(string)$n] ?? null;
            if (!is_string($v)) { $why[] = "stage $n has no result"; continue; }
            if ($v === 'ok') continue;
            if (str_starts_with($v, 'fail')) { $why[] = "stage $n failed"; continue; }
            if (str_starts_with($v, 'skip')) {
                $reason = trim((string)substr($v, 5));
                if ($reason === '') { $why[] = "stage $n skipped with no reason"; continue; }
                if ($lane === 'standard') { $why[] = "stage $n skipped ($reason): a skipped stage means not ready"; continue; }
                if (in_array($n, self::CRITICAL_SMOKE, true)) { $why[] = "stage $n is part of the critical smoke set and cannot be skipped"; }
                continue;
            }
            $why[] = "stage $n result '$v' is not ok, fail or skip";
        }
        if ($lane === 'critical') {
            $c = $record['critical'] ?? null;
            if (!is_array($c) || empty($c['stages_run']) || !is_array($c['stages_run'])) $why[] = 'critical lane must list the stages that were run';
            if (!is_array($c) || !isset($c['make_up_by']) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$c['make_up_by'])) $why[] = 'critical lane must name the date the full walk will be done (within 24 hours)';
        }
        if (!empty($build['touches_sensitive'])) {
            $codex = $record['codex'] ?? null;
            if (!is_array($codex) || empty($codex['required'])) $why[] = 'the change touches money, crew apps, sign-in or client pages: record must say a Codex review was required';
            elseif (empty($build['codex_file_exists'])) $why[] = 'no Codex (or code-reviewer) review file for this commit';
        }
        return $why;
    }
}
