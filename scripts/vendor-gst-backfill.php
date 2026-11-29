// scripts/vendor-gst-backfill.php — one-off: give vendors that have no GST number the one their approved receipts print.
// Preview (read-only, rolled back):  scripts/prod-run.sh scripts/vendor-gst-backfill.php
// Write:                             scripts/prod-run.sh scripts/vendor-gst-backfill.php --commit
// A number is set only when it is the ONLY number printed on 2+ of the vendor's approved receipts and no other vendor
// holds or qualifies for it (VendorDetailsService::planGstBackfill, unit-tested). Receipts printing two numbers count for none.
// The list below names vendors and numbers: it is business data, keep the output out of git and away from Codex.
require_once APP_ROOT . '/Modules/Expenses/Services/VendorDetailsService.php';
$saved = []; $texts = [];
foreach ($db->query("SELECT id, name, gst_number FROM vendors WHERE is_active = 1")->fetchAll(PDO::FETCH_ASSOC) as $v) {
    $saved[(int)$v['id']] = (string)($v['gst_number'] ?? ''); $names[(int)$v['id']] = $v['name'];
}
foreach ($db->query("SELECT vendor_id, raw_ocr_json FROM expenses WHERE status IN ('approved','forwarded') AND vendor_id IS NOT NULL
                     AND raw_ocr_json IS NOT NULL AND raw_ocr_json <> ''")->fetchAll(PDO::FETCH_ASSOC) as $r) {
    if (!isset($saved[(int)$r['vendor_id']])) continue;
    $texts[(int)$r['vendor_id']][] = ReceiptFactsService::ocrText($r['raw_ocr_json']);
}
$plan = VendorDetailsService::planGstBackfill($texts, $saved);
$out['mode'] = $commit ? 'COMMIT' : 'preview (nothing written)';
$out['vendors_checked'] = count($texts);
$out['would_set'] = [];
foreach ($plan as $vid => $p) {
    $out['would_set'][] = ['vendor_id' => $vid, 'vendor' => $names[$vid] ?? '', 'gst_number' => $p['printed'], 'on_receipts' => $p['receipts']];
    if ($commit) $db->prepare("UPDATE vendors SET gst_number = ? WHERE id = ? AND (gst_number IS NULL OR gst_number = '')")->execute([$p['printed'], $vid]);
}
$out['count'] = count($plan);
