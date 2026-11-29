<?php
/**
 * scripts/receipt-reader-scoreboard.php — the receipt-reader scoreboard (2026-11-28).
 *
 * Scores a reader against the owner-approved values of every approved receipt, field by field: vendor, date, subtotal, GST, PST,
 * total, payment method, line items adding up to the subtotal, and the vendor's GST number where it is printed.
 *   - no --candidate: replays the CURRENT reader (parseReceiptText over each receipt's stored Vision OCR text), timing each receipt.
 *   - --candidate file.json: scores a candidate run made by scripts/receipt-reader-candidates.php (same output shape).
 * Corpus: scripts/receipt-corpus-export-v2.php output, kept in ~/.mowology-corpus (business data, never in git, never to Codex).
 *
 * Usage: php scripts/receipt-reader-scoreboard.php <corpus-v2.json> [--candidate cand.json] [--label name] [--out results.json] [--ids 1,2,3] [--misses field]
 * Reuses ReceiptParserScoreService::truthOf/sameValue (the nightly scorecard's rules) and VendorIdentity (matcher helpers).
 */
declare(strict_types=1);

$args = $argv; array_shift($args);
$corpus = null; $cand = null; $label = null; $out = null; $ids = null; $misses = null;
for ($i = 0; $i < count($args); $i++) {
    switch ($args[$i]) {
        case '--candidate': $cand = $args[++$i] ?? null; break;
        case '--label':     $label = $args[++$i] ?? null; break;
        case '--out':       $out = $args[++$i] ?? null; break;
        case '--ids':       $ids = array_map('intval', explode(',', (string)($args[++$i] ?? ''))); break;
        case '--misses':    $misses = $args[++$i] ?? null; break;
        default: if ($corpus === null) $corpus = $args[$i];
    }
}
if (!$corpus || !is_file($corpus)) { fwrite(STDERR, "usage: php scripts/receipt-reader-scoreboard.php <corpus-v2.json> [--candidate cand.json] [--label x] [--out r.json] [--ids 1,2] [--misses field]\n"); exit(1); }

$root = dirname(__DIR__);
if (!defined('APP_ROOT')) define('APP_ROOT', $root . '/app');
require_once APP_ROOT . '/Services/Receipts/ReceiptParser.php';
require_once __DIR__ . '/lib/reader-score.php';

$data = json_decode((string)file_get_contents($corpus), true);
$rows = $data['rows'] ?? [];
if ($ids) $rows = array_values(array_filter($rows, fn($r) => in_array((int)$r['id'], $ids, true)));
if (!$rows) { fwrite(STDERR, "no rows\n"); exit(1); }
$candRuns = $cand ? (json_decode((string)file_get_contents($cand), true)['runs'] ?? []) : null;

$results = [];
foreach ($rows as $row) {
    $id = (int)$row['id'];
    [$text, $raw] = ReceiptParserScoreService::replayInput((string)$row['raw_ocr_json']);
    if ($candRuns === null) {
        $t0 = microtime(true);
        try {
            $p = parseReceiptText($text, $raw, null); $err = null;
            $phones = function_exists('extractPhoneNumbers') ? extractPhoneNumbers($text) : [];
        } catch (Throwable $e) { $p = []; $err = get_class($e); $phones = []; }
        $c = ['vendor' => $p['vendor_hint'] ?? null, 'vendor_gst_number' => VendorIdentity::gstNumber($text), 'vendor_phone' => (function () use ($phones, $row) { $t = substr(preg_replace('/\D+/', '', (string)($row['vendor_phone'] ?? '')), -10); return in_array($t, $phones, true) ? $t : ($phones[0] ?? null); })(),   // the matcher compares every printed number to the vendor list, so any hit counts
              'date' => $p['date'] ?? null, 'subtotal' => $p['subtotal'] ?? null, 'gst' => $p['gst'] ?? null, 'pst' => $p['pst'] ?? null,
              'total' => $p['total'] ?? null, 'payment_method' => $p['payment_method'] ?? null, 'card_last4' => $p['card_last4'] ?? null,
              'items' => array_map(fn($it) => ['name' => $it['name'] ?? '', 'line_total' => $it['line_total'] ?? $it['amount'] ?? 0], (array)($p['line_items'] ?? [])),
              'ms' => (int)round((microtime(true) - $t0) * 1000), 'cost_usd' => 0.0, 'error' => $err];
    } else {
        if (!isset($candRuns[$id])) continue;
        $c = $candRuns[$id];
    }
    $results[$id] = ['id' => $id, 'fields' => rs_score_row($row, $c, $text), 'ms' => $c['ms'] ?? null, 'cost_usd' => $c['cost_usd'] ?? 0, 'error' => $c['error'] ?? null,
                     'got' => ['vendor' => $c['vendor'] ?? null, 'total' => $c['total'] ?? null]];
}
$label = $label ?: ($cand ? basename($cand, '.json') : 'current reader (Vision OCR text → parseReceiptText)');
$agg = rs_aggregate($results);
rs_print($label, $agg);

// Miss kinds on total (same wording as the nightly scorecard), and on vendor.
$kinds = [];
foreach ($results as $id => $r) {
    $c = $r['fields']['total'] ?? null;
    if ($c && !empty($c['scored']) && !$c['ok']) { $k = ReceiptParserScoreService::totalMissKind($c['truth'], $c['got']); $kinds[$k] = ($kinds[$k] ?? 0) + 1; }
}
arsort($kinds);
echo "\nTotal miss kinds:\n"; foreach ($kinds as $k => $n) printf("  %3d  %s\n", $n, $k);
$vm = 0; foreach ($results as $r) if (!empty($r['fields']['vendor']['scored']) && !$r['fields']['vendor']['ok']) $vm++;
printf("\nVendor wrong or empty: %d\n", $vm);
if ($misses !== null) {
    echo "\nMisses on $misses (ids; look up in the corpus):\n";
    foreach ($results as $id => $r) { $c = $r['fields'][$misses] ?? null; if ($c && !empty($c['scored']) && !$c['ok']) printf("  #%d truth %s got %s\n", $id, var_export($c['truth'] ?? '-', true), var_export($c['got'] ?? null, true)); }
}
if ($out) { file_put_contents($out, json_encode(['label' => $label, 'aggregate' => $agg, 'total_miss_kinds' => $kinds, 'results' => $results], JSON_PRETTY_PRINT)); @chmod($out, 0600); }
