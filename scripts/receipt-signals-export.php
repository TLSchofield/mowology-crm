// scripts/receipt-signals-export.php — prod-run snippet (no <?php). Read-only. The vendor-finding signals beyond the printed text, for the
// reader bake-off: where and when each approved receipt's photo was taken, the vendor locations on file, the approved line items, and the
// vendor SKU/product tables. Business data: write it OUTSIDE git:
//   scripts/prod-run.sh scripts/receipt-signals-export.php > ~/.mowology-corpus/signals-$(date +%F).json
// Raw GPS stays in that file; nothing in it is ever sent to a model provider.
$out['receipts'] = $db->query("SELECT e.id, e.vendor_id, e.expense_date, e.created_at AS expense_created, e.receipt_lat, e.receipt_lng,
        ma.captured_at, ma.created_at AS media_created, ma.gps_lat, ma.gps_lng, ma.gps_accuracy_m, ma.gps_source, ma.context_type
    FROM expenses e LEFT JOIN media_assets ma ON ma.id = e.receipt_media_id
    WHERE e.status IN ('approved','forwarded') AND e.raw_ocr_json IS NOT NULL AND e.raw_ocr_json <> '' ORDER BY e.id")->fetchAll(PDO::FETCH_ASSOC);
$out['vendor_locations'] = $db->query("SELECT id, vendor_id, lat, lng, source, geo_source, geo_exact, receipts_seen FROM vendor_locations WHERE lat IS NOT NULL")->fetchAll(PDO::FETCH_ASSOC);
$out['approved_items'] = $db->query("SELECT li.expense_id, li.name, li.ocr_name, li.sku_raw FROM expense_line_items li JOIN expenses e ON e.id = li.expense_id
    WHERE e.status IN ('approved','forwarded') AND li.is_adjustment = 0")->fetchAll(PDO::FETCH_ASSOC);
$out['vendor_product_skus'] = $db->query("SELECT vendor_id, sku_raw, item_name, times_seen, times_confirmed FROM vendor_product_skus")->fetchAll(PDO::FETCH_ASSOC);
$out['vendor_products'] = $db->query("SELECT vendor_id, name, ocr_aliases FROM vendor_products WHERE is_active = 1")->fetchAll(PDO::FETCH_ASSOC);
$out['server_tz'] = date_default_timezone_get();
$out['counts'] = ['receipts' => count($out['receipts']), 'locations' => count($out['vendor_locations']), 'items' => count($out['approved_items'])];
