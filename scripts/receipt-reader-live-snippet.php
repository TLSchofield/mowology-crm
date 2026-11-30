// scripts/receipt-reader-live-snippet.php — prod-run snippet (no <?php), driven by scripts/receipt-reader-candidates.php --mode live.
// Runs the PRODUCTION reader (ReceiptReadCrossCheck::readChecked: Haiku 5.5 on the photo, sums check, one Opus 5.5 re-read when they fail)
// over a batch of approved receipts and returns each read in the candidates' output shape, so scripts/receipt-reader-scoreboard.php can
// score it against the owner's approvals on the same 317-receipt corpus as the baseline. Nothing is stored (no receipt_model_reads rows);
// db is not passed to the gateway, so the daily cap and cost log are bypassed — the driver's own spend caps apply instead.
// __CFG__: {ids, ...} as base64 JSON.
$cfg = json_decode(base64_decode('__CFG__'), true);
require_once APP_ROOT . '/Services/Receipts/ReceiptParser.php';
require_once APP_ROOT . '/Services/Receipts/ReceiptReadCrossCheck.php';
require_once APP_ROOT . '/Modules/Expenses/Services/ReceiptParserScoreService.php';
$out['results'] = []; $out['not_run'] = [];
$deadline = microtime(true) + 200;
foreach (array_map('intval', $cfg['ids']) as $id) {
    if (microtime(true) > $deadline) { $out['not_run'][] = $id; continue; }
    $s = $db->prepare("SELECT e.raw_ocr_json, ma.file_path FROM expenses e LEFT JOIN media_assets ma ON ma.id = e.receipt_media_id WHERE e.id = ?");
    $s->execute([$id]); $row = $s->fetch(PDO::FETCH_ASSOC);
    if (!$row) { $out['results'][$id] = ['error' => 'not found']; continue; }
    $path = null;
    foreach ([(defined('PUBLIC_ROOT') ? PUBLIC_ROOT : '') . '/' . ltrim((string)$row['file_path'], '/'), (string)$row['file_path']] as $c) if (is_file($c)) { $path = $c; break; }
    if (!$path) { $out['results'][$id] = ['error' => 'no_image_block']; continue; }
    [$text, $raw] = ReceiptParserScoreService::replayInput((string)$row['raw_ocr_json']);
    try { $rules = parseReceiptText($text, $raw, null); } catch (Throwable $e) { $rules = []; }
    $r = ReceiptReadCrossCheck::readChecked($path, null, $rules);
    $f = $r['fields'];
    $out['results'][$id] = $r['ok']
        ? $f + ['ms' => $r['ms'], 'cost_usd' => $r['cost_usd'], 'error' => null, 'escalated' => $r['escalated'], 'arith' => $r['check']['arith'], 'in_tokens' => 0, 'out_tokens' => 1]
        : ['error' => $r['error'], 'ms' => $r['ms'], 'cost_usd' => 0.0, 'in_tokens' => 0, 'out_tokens' => 0];
}
