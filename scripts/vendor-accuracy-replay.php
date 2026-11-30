// scripts/vendor-accuracy-replay.php — prod-run snippet (no <?php). Read-only. Replays every approved receipt's stored OCR text through the CURRENT
// parseReceiptText() + matchVendorFromOcr() and compares with the vendor the owner confirmed. Reports: hint accuracy (what the reader read
// from the paper), vendor-match accuracy (matcher vs the live vendor list: optimistic, it has learned from these receipts) and miss kinds.
// Run: scripts/prod-run.sh scripts/vendor-accuracy-replay.php   (baseline 2026-11-28: 269 receipts, hint 48.3%, matcher 253 right / 8 none / 8 wrong)
foreach (['Services/Receipts/ReceiptParser.php','Services/Receipts/ReceiptSmartMatch.php','Modules/Expenses/Services/ReceiptParserScoreService.php'] as $f) {
    $p = APP_ROOT . '/' . $f; if (is_file($p)) require_once $p;
}
$rows = $db->query("SELECT e.id, e.vendor_id, v.name AS vendor_name, e.raw_ocr_json FROM expenses e JOIN vendors v ON v.id = e.vendor_id
    WHERE e.status IN ('approved','forwarded') AND e.raw_ocr_json IS NOT NULL AND e.raw_ocr_json <> '' ORDER BY e.id")->fetchAll(PDO::FETCH_ASSOC);
$norm = function ($s) { return preg_replace('/[^a-z0-9]+/', '', strtolower((string)$s)); };
$n = 0; $hintOk = 0; $hintNone = 0; $matchOk = 0; $matchNone = 0; $matchWrong = 0; $junk = 0; $misses = []; $byKind = [];
foreach ($rows as $r) {
    [$text] = ReceiptParserScoreService::replayInput((string)$r['raw_ocr_json']);
    if (trim($text) === '') continue;
    $n++;
    $parsed = parseReceiptText($text, null, null);
    $hint = (string)($parsed['vendor_hint'] ?? '');
    $truth = (string)$r['vendor_name'];
    $a = $norm($hint); $b = $norm($truth);
    $sim = 0; if ($a !== '' && $b !== '') similar_text($a, $b, $sim);
    $ok = $a !== '' && $b !== '' && ($sim >= 70 || strpos($a, $b) !== false || strpos($b, $a) !== false);
    if ($a === '') $hintNone++; elseif ($ok) $hintOk++; 
    $m = matchVendorFromOcr(strtolower($text), $db);
    $mid = is_array($m) ? (int)($m['id'] ?? 0) : 0;
    if ($mid === 0) $matchNone++; elseif ($mid === (int)$r['vendor_id']) $matchOk++; else $matchWrong++;
    if (!$ok && count($misses) < 45) {
        $kind = $a === '' ? 'no hint' : (preg_match('/record|receipt|invoice|copy|welcome|thank|customer/i', $hint) ? 'header word' : (preg_match('/^\d/', $hint) ? 'starts with digit' : 'other name'));
        $byKind[$kind] = ($byKind[$kind] ?? 0) + 1;
        $misses[] = ['truth' => $truth, 'hint' => mb_substr($hint, 0, 40), 'matched_id_ok' => $mid === (int)$r['vendor_id'], 'kind' => $kind];
    } elseif (!$ok) { $byKind['(more)'] = ($byKind['(more)'] ?? 0) + 1; }
}
$out['receipts_scored'] = $n;
$out['hint_matches_confirmed_vendor'] = $hintOk;
$out['hint_empty'] = $hintNone;
$out['hint_wrong'] = $n - $hintOk - $hintNone;
$out['hint_accuracy_pct'] = $n ? round(100 * $hintOk / $n, 1) : null;
$out['vendor_match_right'] = $matchOk; $out['vendor_match_none'] = $matchNone; $out['vendor_match_wrong'] = $matchWrong;
$out['miss_kinds_first45'] = $byKind;
$out['miss_examples'] = array_slice($misses, 0, 30);
