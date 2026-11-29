<?php
/**
 * scripts/lib/reader-score.php — score ONE reader's output for ONE approved receipt (receipt-reader bake-off, 2026-11-28).
 *
 * A reader's output is normalised to:
 *   ['vendor'=>?string, 'vendor_gst_number'=>?string, 'vendor_phone'=>?string, 'date'=>?'Y-m-d', 'subtotal'=>?num, 'gst'=>?num,
 *    'pst'=>?num, 'total'=>?num, 'payment_method'=>?string, 'card_last4'=>?string, 'items'=>[['name'=>..,'line_total'=>..]],
 *    'ms'=>?int, 'cost_usd'=>?float, 'error'=>?string]
 * Truth is the owner-approved expenses row (corpus v2). Header money/date scoring reuses ReceiptParserScoreService::truthOf/sameValue.
 * Corpus rows are business data: this file holds none.
 */
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/app/Modules/Expenses/Services/ReceiptParserScoreService.php';
require_once dirname(__DIR__, 2) . '/app/Modules/Knowledge/Services/VendorIdentity.php';

const RS_FIELDS = ['vendor', 'vendor_resolved', 'date', 'subtotal', 'gst', 'pst', 'total', 'payment_method', 'payment_stated', 'items_total', 'vendor_gst'];

/** Is the read vendor name the approved vendor (by name key, containment, alias or close spelling)? */
function rs_vendor_ok(?string $got, array $row): bool
{
    if ($got === null || trim($got) === '') return false;
    $truthNames = array_filter(array_merge([(string)($row['vendor_name'] ?? ''), (string)($row['vendor_name_raw'] ?? '')], array_map('trim', explode(',', (string)($row['vendor_aliases'] ?? '')))));
    $g = VendorIdentity::nameKey($got);
    if ($g === null) return false;
    foreach ($truthNames as $t) {
        $k = VendorIdentity::nameKey($t);
        if ($k === null) continue;
        if ($k === $g) return true;
        if (mb_strlen($k) >= 4 && mb_strlen($g) >= 4 && (mb_strpos($g, $k) !== false || mb_strpos($k, $g) !== false)) return true;
        similar_text($k, $g, $pct);
        if ($pct >= 82) return true;
    }
    return false;
}

function rs_digits(?string $s): string { return preg_replace('/\D+/', '', (string)$s); }

/** Which parts of the approved receipt count as printable, and what the reader got. Returns field => ['ok'=>bool,'scored'=>bool,'truth'=>..,'got'=>..]. */
function rs_score_row(array $row, array $cand, string $ocrText = ''): array
{
    $f = [];
    // Vendor
    $f['vendor'] = ['scored' => true, 'ok' => rs_vendor_ok($cand['vendor'] ?? null, $row), 'got' => $cand['vendor'] ?? null];
    // Vendor RESOLVED: name matches, OR the printed GST number / phone is the approved vendor's — what a pipeline that also looks the
    // vendor up (by GST number or phone, as ReceiptSmartMatch does) would get. A slip that prints a station name ("16&Macdonald") fails
    // the name test but is resolved by its GST number.
    $vgst9 = substr(rs_digits((string)($row['vendor_gst'] ?? '')), 0, 9);
    $cgst9 = substr(rs_digits((string)($cand['vendor_gst_number'] ?? '')), 0, 9);
    $vph = substr(rs_digits((string)($row['vendor_phone'] ?? '')), -10);
    $cph = substr(rs_digits((string)($cand['vendor_phone'] ?? '')), -10);
    $f['vendor_resolved'] = ['scored' => true, 'ok' => $f['vendor']['ok'] || (strlen($vgst9) === 9 && $vgst9 === $cgst9) || (strlen($vph) === 10 && $vph === $cph)];
    // Header money + date (same rules as the nightly scorecard)
    foreach (['date', 'subtotal', 'gst', 'pst', 'total'] as $field) {
        $truth = ReceiptParserScoreService::truthOf($row, $field);
        if ($truth === null && $field !== 'gst' && $field !== 'pst') { $f[$field] = ['scored' => false, 'ok' => false]; continue; }
        $got = $cand[$field] ?? null;
        if ($field === 'date' && $got !== null) $got = substr((string)$got, 0, 10);
        $f[$field] = ['scored' => true, 'truth' => $truth, 'got' => $got, 'ok' => ReceiptParserScoreService::sameValue($field, $truth, $got)];
    }
    // Payment method: only where the approved value is something a slip can print.
    $pm = (string)($row['payment_method'] ?? '');
    if (in_array($pm, ['debit', 'credit_card', 'cash', 'etransfer'], true)) {
        $got = (string)($cand['payment_method'] ?? '');
        $got = ['credit' => 'credit_card', 'credit card' => 'credit_card', 'visa' => 'credit_card', 'mastercard' => 'credit_card', 'interac' => 'debit'][strtolower($got)] ?? strtolower($got);
        $f['payment_method'] = ['scored' => true, 'truth' => $pm, 'got' => $got, 'ok' => $got === $pm];
        // Same, counted only where the reader committed to an answer (a slip that does not print the tender leaves it null).
        $f['payment_stated'] = $got === '' ? ['scored' => false, 'ok' => false] : ['scored' => true, 'ok' => $got === $pm];
    } else { $f['payment_method'] = ['scored' => false, 'ok' => false]; $f['payment_stated'] = ['scored' => false, 'ok' => false]; }
    // Line items add up to the approved subtotal (items present and within 2 cents)
    $sub = ReceiptParserScoreService::truthOf($row, 'subtotal');
    if ($sub !== null) {
        $items = (array)($cand['items'] ?? []);
        $sum = 0.0; foreach ($items as $it) $sum += (float)($it['line_total'] ?? 0);
        $f['items_total'] = ['scored' => true, 'ok' => count($items) > 0 && abs($sum - (float)$sub) < 0.021, 'n' => count($items)];
    } else $f['items_total'] = ['scored' => false, 'ok' => false];
    // Vendor GST number: only where the vendor has one on file AND its 9 digits are printed in the stored OCR text.
    $vg = rs_digits(substr(rs_digits((string)($row['vendor_gst'] ?? '')), 0, 9));
    if (strlen($vg) === 9 && $ocrText !== '' && strpos(rs_digits($ocrText), $vg) !== false) {
        $got = substr(rs_digits((string)($cand['vendor_gst_number'] ?? '')), 0, 9);
        $f['vendor_gst'] = ['scored' => true, 'ok' => $got === $vg];
    } else $f['vendor_gst'] = ['scored' => false, 'ok' => false];
    return $f;
}

/** Aggregate per-receipt field results into right/of per field, plus time and cost. $results: id => ['fields'=>.., 'ms'=>?, 'cost_usd'=>?, 'error'=>?] */
function rs_aggregate(array $results): array
{
    $agg = array_fill_keys(RS_FIELDS, ['right' => 0, 'of' => 0]);
    $ms = []; $cost = 0.0; $errors = 0; $header = 0;
    foreach ($results as $r) {
        if (!empty($r['error'])) $errors++;
        if (isset($r['ms'])) $ms[] = (int)$r['ms'];
        $cost += (float)($r['cost_usd'] ?? 0);
        $allOk = true; $any = false;
        foreach ($r['fields'] as $k => $c) {
            if (empty($c['scored'])) continue;
            $agg[$k]['of']++; if ($c['ok']) $agg[$k]['right']++;
            if (in_array($k, ['date', 'subtotal', 'gst', 'pst', 'total'], true)) { $any = true; if (!$c['ok']) $allOk = false; }
        }
        if ($any && $allOk) $header++;
    }
    sort($ms);
    $n = count($results);
    return ['receipts' => $n, 'fields' => $agg, 'header_all_right' => $header, 'errors' => $errors,
            'ms_median' => $ms ? $ms[(int)floor((count($ms) - 1) / 2)] : null, 'ms_p90' => $ms ? $ms[(int)floor((count($ms) - 1) * 0.9)] : null,
            'cost_usd_total' => round($cost, 4), 'cost_usd_per_receipt' => $n ? round($cost / $n, 5) : null];
}

/** Console table for an aggregate. */
function rs_print(string $label, array $agg): void
{
    printf("\n== %s — %d receipts%s ==\n", $label, $agg['receipts'], $agg['errors'] ? ", {$agg['errors']} errors" : '');
    printf("%-15s %6s %6s %7s\n", 'field', 'right', 'of', 'share');
    foreach ($agg['fields'] as $k => $s) printf("%-15s %6d %6d %6.1f%%\n", $k, $s['right'], $s['of'], $s['of'] ? 100 * $s['right'] / $s['of'] : 0);
    printf("all five header fields right: %d (%.1f%%)\n", $agg['header_all_right'], $agg['receipts'] ? 100 * $agg['header_all_right'] / $agg['receipts'] : 0);
    printf("time/receipt median %s ms, p90 %s ms; cost/receipt %s USD (total %s)\n", $agg['ms_median'] ?? '-', $agg['ms_p90'] ?? '-', $agg['cost_usd_per_receipt'] ?? '-', $agg['cost_usd_total']);
}
