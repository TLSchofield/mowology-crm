<?php
/**
 * scripts/receipt-reader-candidates.php — run one Claude reader over approved receipts and store its reads (bake-off, 2026-11-28).
 *
 * Sends batches through scripts/prod-run.sh (the API key stays on the server; receipt photos go from the server straight to the
 * model provider — Tim approved this one-off comparison on 2026-11-28). Resumable: ids already in the output file are skipped.
 * Hard caps: --cap-usd / --cap-calls for THIS run, and a shared ledger ~/.mowology-corpus/bakeoff-spend.json that stops every run
 * once the total reaches BAKEOFF_TOTAL_CAP_USD (default 10). Output is business data: keep it in ~/.mowology-corpus, never in git.
 *
 * Usage: php scripts/receipt-reader-candidates.php <corpus-v2.json> --label sonnet-photo --mode photo|ocr_text|device_text
 *          --model claude-sonnet-5-5 [--effort low] [--ids 1,2 | --pilot N | --all] [--batch 10] [--cap-usd 3] [--cap-calls 400]
 * Prices (USD per million tokens, list, from the claude-api skill's cached table 2026-11-03 — UNVERIFIED against the live bill):
 *   haiku-5-5 0.10/0.50 (up to 100K-token prompts) · sonnet-5-5 2/10 · opus-5-5 4/20 · fable-5-2 8/40
 * --mode live runs the PRODUCTION reader (Haiku 5.5 photo + sums check + Opus re-read) — the proof run for the live reader:
 *   php scripts/receipt-reader-candidates.php <corpus-v2.json> --label live-proof --mode live --model claude-haiku-5-5 --all --cap-usd 2
 * Score the output with: php scripts/receipt-reader-scoreboard.php <corpus> --candidate <out.json>
 */
declare(strict_types=1);

const PRICES = ['claude-haiku-5-5' => [0.10, 0.50], 'claude-sonnet-5-5' => [2.0, 10.0], 'claude-opus-5-5' => [4.0, 20.0], 'claude-fable-5-2' => [8.0, 40.0]];
$a = $argv; array_shift($a);
$o = ['corpus' => null, 'label' => null, 'mode' => 'photo', 'model' => 'claude-haiku-5-5', 'effort' => 'low', 'ids' => null, 'pilot' => null, 'all' => false, 'batch' => 8, 'cap-usd' => 3.0, 'cap-calls' => 400];
for ($i = 0; $i < count($a); $i++) {
    if ($a[$i] === '--all') { $o['all'] = true; continue; }
    if (strncmp($a[$i], '--', 2) === 0) { $o[substr($a[$i], 2)] = $a[++$i] ?? null; continue; }
    if ($o['corpus'] === null) $o['corpus'] = $a[$i];
}
if (!$o['corpus'] || !$o['label'] || !isset(PRICES[$o['model']]) || !in_array($o['mode'], ['photo', 'ocr_text', 'device_text', 'live'], true)) { fwrite(STDERR, "usage: see header\n"); exit(1); }
$home = getenv('HOME'); $dir = "$home/.mowology-corpus"; $outFile = "$dir/cand-{$o['label']}.json"; $ledger = "$dir/bakeoff-spend.json";
$totalCap = (float)(getenv('BAKEOFF_TOTAL_CAP_USD') ?: 10);
$corpus = json_decode((string)file_get_contents($o['corpus']), true)['rows'];
$byId = []; foreach ($corpus as $r) $byId[(int)$r['id']] = $r;

// Which receipts: explicit ids, a pilot set (hardest first), or all with a photo / text for the mode.
$ok = fn($r) => in_array($o['mode'], ['photo', 'live'], true) ? !empty($r['photo_exists']) : true;
if ($o['ids']) $ids = array_map('intval', explode(',', (string)$o['ids']));
elseif (is_file("$dir/pilot-ids.json") && $o['pilot']) $ids = array_slice(json_decode((string)file_get_contents("$dir/pilot-ids.json"), true), 0, (int)$o['pilot']);
else $ids = array_keys(array_filter($byId, $ok));
$have = is_file($outFile) ? (json_decode((string)file_get_contents($outFile), true)['runs'] ?? []) : [];
$runs = $have; $ids = array_values(array_filter($ids, fn($id) => !isset($runs[$id]) || (!empty($runs[$id]['error']) && (int)($runs[$id]['out_tokens'] ?? 0) === 0 && ($runs[$id]['error'] ?? '') !== 'no_image_block' && ($runs[$id]['error'] ?? '') !== 'no_text')));
$spent = 0.0; $calls = 0; $price = PRICES[$o['model']];
$led = is_file($ledger) ? (json_decode((string)file_get_contents($ledger), true) ?: ['total_usd' => 0.0, 'by_label' => []]) : ['total_usd' => 0.0, 'by_label' => []];
$snippet = (string)file_get_contents(__DIR__ . ($o['mode'] === 'live' ? '/receipt-reader-live-snippet.php' : '/receipt-reader-candidates-snippet.php'));   // live = the production reader (photo + sums check + Opus re-read)
printf("%s: %d receipts to run (%d already done), model %s, mode %s, run cap \$%.2f, shared ledger \$%.4f of \$%.2f\n", $o['label'], count($ids), count($have), $o['model'], $o['mode'], $o['cap-usd'], $led['total_usd'], $totalCap);

$perCallGuess = in_array($o['mode'], ['photo', 'live'], true) ? 0.03 : 0.02;   // worst-case guard per call before the first real numbers; replaced by the running max
$maxSeen = 0.0;
while ($ids) {
    $led = is_file($ledger) ? (json_decode((string)file_get_contents($ledger), true) ?: $led) : $led;   // parallel runs share the ledger
    $guard = max($perCallGuess * 0.2, $maxSeen) * (int)$o['batch'] * 2;
    if ($spent + $guard > (float)$o['cap-usd'] || $led['total_usd'] + $guard > $totalCap || $calls + (int)$o['batch'] > (int)$o['cap-calls']) { echo "STOP: cap reached (run \$" . round($spent, 4) . ", ledger \$" . round($led['total_usd'], 4) . ", calls $calls)\n"; break; }
    $batch = array_splice($ids, 0, (int)$o['batch']);
    $cfg = ['mode' => $o['mode'], 'model' => $o['model'], 'effort' => $o['effort'], 'ids' => $batch, 'price' => $price, 'max_tokens' => 4000, 'concurrency' => 10];
    $tmp = tempnam(sys_get_temp_dir(), 'rrc') . '.php';
    file_put_contents($tmp, str_replace('__CFG__', base64_encode(json_encode($cfg)), $snippet));
    $resp = shell_exec('cd ' . escapeshellarg(dirname(__DIR__)) . ' && scripts/prod-run.sh ' . escapeshellarg($tmp) . ' 2>/dev/null');
    @unlink($tmp);
    $j = json_decode((string)$resp, true);
    if (!is_array($j) || isset($j['_error'])) { echo "batch failed: " . ($j['_error'] ?? 'no/invalid response') . "\n"; break; }
    foreach ($j['results'] as $id => $r) {
        $bc = (float)($r['cost_usd'] ?? 0); $spent += $bc; $calls++; $maxSeen = max($maxSeen, $bc);
        $runs[(int)$id] = $r;
    }
    $led = is_file($ledger) ? (json_decode((string)file_get_contents($ledger), true) ?: $led) : $led;
    $bsum = array_sum(array_map(fn($r) => (float)($r['cost_usd'] ?? 0), $j['results']));
    $led['total_usd'] += $bsum; $led['by_label'][$o['label']] = ($led['by_label'][$o['label']] ?? 0) + $bsum;
    foreach ((array)($j['not_run'] ?? []) as $nid) array_unshift($ids, (int)$nid);
    file_put_contents($outFile, json_encode(['label' => $o['label'], 'model' => $o['model'], 'mode' => $o['mode'], 'effort' => $o['effort'], 'prices_per_mtok' => $price, 'runs' => $runs], JSON_PRETTY_PRINT)); @chmod($outFile, 0600);
    file_put_contents($ledger, json_encode($led, JSON_PRETTY_PRINT)); @chmod($ledger, 0600);
    $errs = count(array_filter($j['results'], fn($r) => !empty($r['error'])));
    printf("  batch of %d done: %d errors, run cost so far \$%.4f (ledger \$%.4f)\n", count($batch), $errs, $spent, $led['total_usd']);
}
printf("done: %d calls, \$%.4f this run; ledger total \$%.4f\n", $calls, $spent, $led['total_usd']);
