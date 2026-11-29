// scripts/receipt-corpus-export-v2.php — prod-run snippet (no <?php). Read-only. Like receipt-corpus-export.php plus what the
// reader bake-off needs: payment method, approved line-item sum/count, vendor GST number, and whether the photo file is still
// on disk (path, mime, bytes). Output is business data: write it OUTSIDE git:
//   scripts/prod-run.sh scripts/receipt-corpus-export-v2.php > ~/.mowology-corpus/receipts-v2-$(date +%F).json
$vcols = array_column($db->query("SHOW COLUMNS FROM vendors")->fetchAll(PDO::FETCH_ASSOC), 'Field');
$out['vendor_columns'] = $vcols;
$gstCol = null;
foreach (['gst_number','gst_registration','business_number','gst_no','tax_number'] as $c) if (in_array($c, $vcols, true)) { $gstCol = $c; break; }
$sql = "SELECT e.id, e.expense_date, e.vendor_id, e.vendor_name_raw, e.amount, e.gst_amount, e.pst_amount, e.total, e.payment_method,
               e.status, e.raw_ocr_json, e.line_items_source, e.receipt_media_id, v.name AS vendor_name, v.aliases AS vendor_aliases, v.phone AS vendor_phone"
     . ($gstCol ? ", v.$gstCol AS vendor_gst" : "")
     . ", ma.file_path AS original_path, ma.mime_type AS mime,
        (SELECT COUNT(*) FROM expense_line_items li WHERE li.expense_id = e.id AND li.is_adjustment = 0) AS item_count,
        (SELECT COALESCE(SUM(li.line_total),0) FROM expense_line_items li WHERE li.expense_id = e.id AND li.is_adjustment = 0) AS item_sum
        FROM expenses e LEFT JOIN vendors v ON v.id = e.vendor_id LEFT JOIN media_assets ma ON ma.id = e.receipt_media_id
        WHERE e.status IN ('approved','forwarded') AND e.raw_ocr_json IS NOT NULL AND e.raw_ocr_json <> '' ORDER BY e.id";
$rows = $db->query($sql)->fetchAll(PDO::FETCH_ASSOC);
$root = dirname(APP_ROOT) . '/public';
$withPhoto = 0; $paths = [];
foreach ($rows as &$r) {
    $p = (string)($r['original_path'] ?? '');
    $abs = null;
    if ($p !== '') foreach ([(defined('PUBLIC_ROOT') ? PUBLIC_ROOT : $root) . '/' . ltrim($p, '/'), $p] as $cand) { if (is_file($cand)) { $abs = $cand; break; } }
    $r['photo_exists'] = $abs !== null;
    $r['photo_abs'] = $abs;
    $r['photo_bytes'] = $abs ? filesize($abs) : null;
    if ($abs) $withPhoto++;
    unset($r['original_path']);
}
unset($r);
$out['gst_col'] = $gstCol; $out['count'] = count($rows); $out['with_photo'] = $withPhoto; $out['rows'] = $rows;
$out['sample_root'] = $root;
