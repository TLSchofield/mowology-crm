<?php
declare(strict_types=1);
// CLI for the release gate: php tools/walk-record-check.php <record.json> <platform> <version> <artifact file> <commit> <tests_passed yes|no> <sensitive yes|no> [codex_file] [make_up_overdue yes|no]
// Exit 0 = the record allows the release (Tim's typed yes is still separate); exit 1 = refused, reasons on stderr.
require_once dirname(__DIR__) . '/app/Modules/Release/Services/WalkRecordValidator.php';
$a = $argv; array_shift($a);
if (count($a) < 7) { fwrite(STDERR, "usage: walk-record-check.php record.json platform version artifact commit tests_passed(yes|no) sensitive(yes|no) [codex_file] [make_up_overdue(yes|no)]\n"); exit(2); }
[$file, $platform, $version, $artifact, $commit, $tests, $sens] = $a;
$codex = $a[7] ?? ''; $overdue = ($a[8] ?? 'no') === 'yes';
$raw = is_file($file) ? file_get_contents($file) : false;
if ($raw === false) { fwrite(STDERR, "REFUSED: no walk record at $file\n"); exit(1); }
$rec = json_decode($raw, true);
if (!is_array($rec)) { fwrite(STDERR, "REFUSED: walk record is not valid JSON\n"); exit(1); }
if (!is_file($artifact)) { fwrite(STDERR, "REFUSED: no file to release at $artifact\n"); exit(1); }
$why = WalkRecordValidator::refusals($rec, [
    'platform' => $platform, 'version' => $version, 'commit' => $commit,
    'artifact_sha256' => hash_file('sha256', $artifact),
    'tests_passed' => $tests === 'yes', 'touches_sensitive' => $sens === 'yes',
    'codex_file_exists' => $codex !== '' && is_file($codex), 'make_up_overdue' => $overdue,
]);
if ($why) { foreach ($why as $w) fwrite(STDERR, "REFUSED: $w\n"); exit(1); }
echo "walk record ok for $platform $version (" . $rec['lane'] . " lane)\n";
