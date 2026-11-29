<?php
/**
 * scripts/receipt-reader-report-tables.php — turn scoreboard runs into the aggregate-only markdown tables for the bake-off report.
 * Usage: php scripts/receipt-reader-report-tables.php <corpus-v2.json> label=cand-file.json [label=cand-file.json ...] [--ids pilot|all]
 * "current" is the label for the current reader. --ids pilot restricts every reader to the 20 pilot receipts (~/.mowology-corpus/pilot-ids.json).
 * Prints percentages and costs only — no names, no amounts per receipt.
 */
declare(strict_types=1);
$root = dirname(__DIR__);
if (!defined('APP_ROOT')) define('APP_ROOT', $root . '/app');
require_once APP_ROOT . '/Services/Receipts/ReceiptParser.php';
require_once __DIR__ . '/lib/reader-score.php';
$a = $argv; array_shift($a);
$corpus = array_shift($a); $subset = null; $specs = [];
foreach ($a as $i => $x) { if ($x === '--ids') { $subset = $a[$i + 1] ?? null; } elseif ($x !== $subset && strpos($x, '=') !== false) $specs[] = explode('=', $x, 2); }
$rows = json_decode((string)file_get_contents($corpus), true)['rows'];
$only = $subset === 'pilot' ? json_decode((string)file_get_contents(getenv('HOME') . '/.mowology-corpus/pilot-ids.json'), true) : null;
$cols = ['vendor', 'vendor_resolved', 'date', 'subtotal', 'gst', 'pst', 'total', 'payment_stated', 'items_total', 'vendor_gst'];
$aggs = [];
foreach ($specs as [$label, $file]) {
    $cr = $file === 'current' ? null : (json_decode((string)file_get_contents($file), true)['runs'] ?? []);
    $res = [];
    foreach ($rows as $row) {
        $id = (int)$row['id'];
        if ($only && !in_array($id, $only, true)) continue;
        [$text, $raw] = ReceiptParserScoreService::replayInput((string)$row['raw_ocr_json']);
        if ($cr === null) {
            $t0 = microtime(true); $p = parseReceiptText($text, $raw, null); $ph = extractPhoneNumbers($text);
            $tp = substr(preg_replace('/\D+/', '', (string)($row['vendor_phone'] ?? '')), -10);
            $c = ['vendor' => $p['vendor_hint'] ?? null, 'vendor_gst_number' => VendorIdentity::gstNumber($text), 'vendor_phone' => in_array($tp, $ph, true) ? $tp : ($ph[0] ?? null),
                  'date' => $p['date'] ?? null, 'subtotal' => $p['subtotal'] ?? null, 'gst' => $p['gst'] ?? null, 'pst' => $p['pst'] ?? null, 'total' => $p['total'] ?? null,
                  'payment_method' => $p['payment_method'] ?? null, 'items' => array_map(fn($it) => ['line_total' => $it['line_total'] ?? $it['amount'] ?? 0], (array)($p['line_items'] ?? [])),
                  'ms' => (int)round((microtime(true) - $t0) * 1000), 'cost_usd' => 0];
        } else { if (!isset($cr[$id])) continue; $c = $cr[$id]; }
        $res[$id] = ['fields' => rs_score_row($row, $c, $text), 'ms' => $c['ms'] ?? null, 'cost_usd' => $c['cost_usd'] ?? 0, 'error' => $c['error'] ?? null];
    }
    $aggs[$label] = rs_aggregate($res);
}
echo "| reader | n | " . implode(' | ', $cols) . " | all 5 header right | s/receipt (median) | USD/receipt | errors |\n|---|---|" . str_repeat('---|', count($cols) + 4) . "\n";
foreach ($aggs as $label => $g) {
    $cells = [];
    foreach ($cols as $k) { $f = $g['fields'][$k]; $cells[] = $f['of'] ? sprintf('%.0f%%', 100 * $f['right'] / $f['of']) : '-'; }
    printf("| %s | %d | %s | %.0f%% | %s | %s | %d |\n", $label, $g['receipts'], implode(' | ', $cells), $g['receipts'] ? 100 * $g['header_all_right'] / $g['receipts'] : 0,
        $g['ms_median'] === null ? '-' : sprintf('%.1f', $g['ms_median'] / 1000), $g['cost_usd_per_receipt'] ? '$' . sprintf('%.4f', $g['cost_usd_per_receipt']) : '$0', $g['errors']);
}
