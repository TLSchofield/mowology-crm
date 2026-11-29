<?php
/**
 * scripts/receipt-vendor-signals.php — what each signal adds to FINDING THE VENDOR (receipt-reader bake-off, 2026-11-28).
 *
 * Truth is the vendor the owner confirmed (expenses.vendor_id). Each signal returns a vendor id or null:
 *   name      the read vendor name matches exactly one known vendor (name key / alias / close spelling)
 *   identity  the printed GST number, else phone, belongs to exactly one known vendor
 *   gps       the photo's GPS is within 150 m of a known vendor location — ONLY when the photo was taken at the purchase:
 *             same day as the printed date and within 30 min of the printed time (photo time = upload time; EXIF capture time is empty on
 *             every approved receipt). Otherwise GPS is ignored.
 *   items     the read item names / SKUs were seen before at a vendor; leave-one-out (a receipt's own approved items are not in the index)
 * Reported: each signal alone (fires / right), the cascade name → +identity → +GPS → +items → +vision model (lift per step), and the
 * same on the receipts where the header name failed. Optional model input: --cand cand-file.json (vision reader output).
 * Data: corpus-v2 + signals export (both in ~/.mowology-corpus, business data). Raw GPS is never sent anywhere.
 *
 * Usage: php scripts/receipt-vendor-signals.php <corpus-v2.json> <signals.json> [--cand cand.json] [--radius 150] [--minutes 30]
 */
declare(strict_types=1);
$a = $argv; array_shift($a);
$corpusF = array_shift($a); $sigF = array_shift($a); $candF = null; $radius = 150.0; $minutes = 30;
for ($i = 0; $i < count($a); $i++) { if ($a[$i] === '--cand') $candF = $a[++$i]; elseif ($a[$i] === '--radius') $radius = (float)$a[++$i]; elseif ($a[$i] === '--minutes') $minutes = (int)$a[++$i]; }
if (!$corpusF || !$sigF) { fwrite(STDERR, "usage: see header\n"); exit(1); }
$root = dirname(__DIR__);
if (!defined('APP_ROOT')) define('APP_ROOT', $root . '/app');
require_once APP_ROOT . '/Services/Receipts/ReceiptParser.php';
require_once __DIR__ . '/lib/reader-score.php';

$rows = json_decode((string)file_get_contents($corpusF), true)['rows'];
$sig = json_decode((string)file_get_contents($sigF), true);
$cand = $candF ? (json_decode((string)file_get_contents($candF), true)['runs'] ?? []) : null;
$sigBy = []; foreach ($sig['receipts'] as $r) $sigBy[(int)$r['id']] = $r;

// Known vendors: every vendor that appears on an approved receipt (what the matcher could pick from in this corpus).
$vendors = [];
foreach ($rows as $r) {
    $vid = (int)($r['vendor_id'] ?? 0); if (!$vid || isset($vendors[$vid])) continue;
    $vendors[$vid] = ['name' => (string)$r['vendor_name'], 'aliases' => (string)($r['vendor_aliases'] ?? ''), 'gst9' => substr(rs_digits((string)($r['vendor_gst'] ?? '')), 0, 9), 'phone10' => substr(rs_digits((string)($r['vendor_phone'] ?? '')), -10)];
}
function sig_name_vendor(?string $got, array $vendors): ?int
{
    if ($got === null || trim($got) === '') return null;
    $hits = [];
    foreach ($vendors as $vid => $v) if (rs_vendor_ok($got, ['vendor_name' => $v['name'], 'vendor_aliases' => $v['aliases'], 'vendor_name_raw' => ''])) $hits[] = $vid;
    return count($hits) === 1 ? $hits[0] : null;
}
function sig_identity_vendor(?string $gst, ?string $phone, array $vendors): ?int
{
    $g = substr(rs_digits((string)$gst), 0, 9);
    if (strlen($g) === 9) { $h = array_keys(array_filter($vendors, fn($v) => $v['gst9'] === $g)); if (count($h) === 1) return $h[0]; }
    $p = substr(rs_digits((string)$phone), -10);
    if (strlen($p) === 10) { $h = array_keys(array_filter($vendors, fn($v) => $v['phone10'] === $p)); if (count($h) === 1) return $h[0]; }
    return null;
}
function sig_metres(float $la1, float $ln1, float $la2, float $ln2): float
{
    $r = 6371000.0; $dLa = deg2rad($la2 - $la1); $dLn = deg2rad($ln2 - $ln1);
    $x = sin($dLa / 2) ** 2 + cos(deg2rad($la1)) * cos(deg2rad($la2)) * sin($dLn / 2) ** 2;
    return 2 * $r * asin(min(1, sqrt($x)));
}
function sig_itemkey(?string $n): ?string
{
    $s = preg_replace('/[^a-z ]+/', ' ', mb_strtolower((string)$n));
    $w = array_values(array_filter(preg_split('/\s+/', $s), fn($x) => strlen($x) >= 3));
    return count($w) ? implode(' ', $w) : null;
}
// Leave-one-out item index from APPROVED line items (names, OCR names, SKUs) + the vendor product catalogue (aliases) — catalogue is not receipt-derived.
$itemVendors = []; // key => [vendor_id => [expense ids]]
$expVendor = []; foreach ($rows as $r) $expVendor[(int)$r['id']] = (int)($r['vendor_id'] ?? 0);
foreach ($sig['approved_items'] as $it) {
    $vid = $expVendor[(int)$it['expense_id']] ?? 0; if (!$vid) continue;
    foreach ([$it['name'], $it['ocr_name']] as $n) { $k = sig_itemkey($n); if ($k) $itemVendors['n:' . $k][$vid][(int)$it['expense_id']] = true; }
    $sk = preg_replace('/\W+/', '', strtolower((string)$it['sku_raw'])); if (strlen($sk) >= 4) $itemVendors['s:' . $sk][$vid][(int)$it['expense_id']] = true;
}
$catalogue = [];
foreach ($sig['vendor_products'] as $p) { foreach (array_merge([$p['name']], explode(',', (string)$p['ocr_aliases'])) as $n) { $k = sig_itemkey($n); if ($k) $catalogue['n:' . $k][(int)$p['vendor_id']] = true; } }
function sig_items_vendor(array $items, int $selfId, array $itemVendors, array $catalogue): ?int
{
    $score = [];
    foreach ($items as $it) {
        $keys = [];
        $k = sig_itemkey($it['name'] ?? ''); if ($k) $keys[] = 'n:' . $k;
        $sk = preg_replace('/\W+/', '', strtolower((string)($it['sku'] ?? ''))); if (strlen($sk) >= 4) $keys[] = 's:' . $sk;
        foreach ($keys as $key) {
            $vs = [];
            foreach ($itemVendors[$key] ?? [] as $vid => $exps) { unset($exps[$selfId]); if ($exps) $vs[$vid] = true; }   // leave one out
            foreach ($catalogue[$key] ?? [] as $vid => $_) $vs[$vid] = true;
            foreach ($vs as $vid => $_) $score[$vid] = ($score[$vid] ?? 0) + 1.0 / count($vs);
        }
    }
    if (!$score) return null;
    arsort($score); $top = array_keys($score); $best = $top[0];
    return (count($score) === 1 || $score[$best] > ($score[$top[1]] ?? 0) + 0.01) ? $best : null;
}

$stats = ['n' => 0, 'gps_usable' => 0, 'at_purchase' => 0, 'time_known' => 0];
$gpsRight = ['all_nearest' => [0, 0], 'at_purchase_nearest' => [0, 0], 'at_purchase_seeded_only' => [0, 0], 'all_seeded_only' => [0, 0]];
$sigs = ['name', 'identity', 'gps', 'items', 'model_name', 'model_identity'];
$alone = array_fill_keys($sigs, ['fires' => 0, 'right' => 0, 'fires_on_header_fail' => 0, 'right_on_header_fail' => 0]);
$cascade = ['name' => 0, '+identity' => 0, '+gps' => 0, '+items' => 0, '+vision model' => 0,
            'B: name' => 0, 'B: +gps' => 0, 'B: +items' => 0, 'B: +vision model' => 0];   // B = without the GST/phone identity signal (what a vendor not yet on file would face)
$cascadeFired = $cascade; $headerFail = 0; $total = 0; $modelOnlyRight = 0; $modelFirstRight = 0; $modelRuns = 0;
$wrongNames = 0;
foreach ($rows as $row) {
    $id = (int)$row['id']; $truth = (int)($row['vendor_id'] ?? 0);
    if (!$truth) continue;
    $total++;
    [$text, $raw] = ReceiptParserScoreService::replayInput((string)$row['raw_ocr_json']);
    $p = parseReceiptText($text, $raw, null);
    $items = array_map(fn($it) => ['name' => $it['name'] ?? '', 'sku' => $it['sku'] ?? ($it['sku_raw'] ?? '')], (array)($p['line_items'] ?? []));
    $res = [];
    $res['name'] = sig_name_vendor($p['vendor_hint'] ?? null, $vendors);
    $phones = extractPhoneNumbers($text);
    $res['identity'] = sig_identity_vendor(VendorIdentity::gstNumber($text), $phones[0] ?? null, $vendors);
    if ($res['identity'] === null) foreach ($phones as $ph) { $v = sig_identity_vendor(null, $ph, $vendors); if ($v) { $res['identity'] = $v; break; } }
    // GPS
    $s = $sigBy[$id] ?? null; $lat = $lng = null;
    if ($s) {
        if ($s['receipt_lat'] && (float)$s['receipt_lat'] != 0.0) { $lat = (float)$s['receipt_lat']; $lng = (float)$s['receipt_lng']; }
        elseif ($s['gps_lat'] && (float)$s['gps_lat'] != 0.0) { $lat = (float)$s['gps_lat']; $lng = (float)$s['gps_lng']; }
    }
    $atPurchase = false;
    if ($lat !== null) {
        $stats['gps_usable']++;
        $pd = $p['date'] ?? null; $pt = $p['time'] ?? null;
        if ($pd && $pt && preg_match('/^(\d{1,2}):(\d{2})/', (string)$pt, $m) && !empty($s['media_created'])) {
            $stats['time_known']++;
            $printed = strtotime($pd . ' ' . sprintf('%02d:%02d', (int)$m[1], (int)$m[2]) . ':00');
            $photo = strtotime((string)$s['media_created']);   // naive local time (server tz America/Vancouver), same as the printed time
            if ($printed && $photo && date('Y-m-d', $photo) === $pd && abs($photo - $printed) <= $minutes * 60) $atPurchase = true;
        }
        if ($atPurchase) $stats['at_purchase']++;
    }
    $nearest = null; $nearestSeeded = null;
    if ($lat !== null) foreach ($sig['vendor_locations'] as $loc) {
        $d = sig_metres($lat, $lng, (float)$loc['lat'], (float)$loc['lng']);
        if ($d <= $radius) {
            if ($nearest === null || $d < $nearest[0]) $nearest = [$d, (int)$loc['vendor_id']];
            if (($loc['source'] ?? '') !== 'learned' && ($nearestSeeded === null || $d < $nearestSeeded[0])) $nearestSeeded = [$d, (int)$loc['vendor_id']];
        }
    }
    if ($nearest) { $gpsRight['all_nearest'][1]++; if ($nearest[1] === $truth) $gpsRight['all_nearest'][0]++; }
    if ($nearestSeeded) { $gpsRight['all_seeded_only'][1]++; if ($nearestSeeded[1] === $truth) $gpsRight['all_seeded_only'][0]++; }
    if ($atPurchase && $nearest) { $gpsRight['at_purchase_nearest'][1]++; if ($nearest[1] === $truth) $gpsRight['at_purchase_nearest'][0]++; }
    if ($atPurchase && $nearestSeeded) { $gpsRight['at_purchase_seeded_only'][1]++; if ($nearestSeeded[1] === $truth) $gpsRight['at_purchase_seeded_only'][0]++; }
    $res['gps'] = $atPurchase && $nearest ? $nearest[1] : null;
    $res['items'] = sig_items_vendor($items, $id, $itemVendors, $catalogue);
    $c = $cand[$id] ?? null;
    $res['model_name'] = $c ? sig_name_vendor($c['vendor'] ?? null, $vendors) : null;
    $res['model_identity'] = $c ? sig_identity_vendor($c['vendor_gst_number'] ?? null, $c['vendor_phone'] ?? null, $vendors) : null;
    if ($c) { $modelRuns++; $m1 = $res['model_name'] ?? $res['model_identity']; if ($m1 === $truth) $modelOnlyRight++; }
    $hdrFail = $res['name'] !== $truth; if ($hdrFail) $headerFail++;
    foreach ($sigs as $k) {
        if ($res[$k] !== null) { $alone[$k]['fires']++; if ($res[$k] === $truth) $alone[$k]['right']++; if ($hdrFail) { $alone[$k]['fires_on_header_fail']++; if ($res[$k] === $truth) $alone[$k]['right_on_header_fail']++; } }
    }
    // Cascade: first signal that fires decides.
    $order = ['name' => ['name'], '+identity' => ['name', 'identity'], '+gps' => ['name', 'identity', 'gps'], '+items' => ['name', 'identity', 'gps', 'items'],
              '+vision model' => ['name', 'identity', 'gps', 'items', 'model_identity', 'model_name'],
              'B: name' => ['name'], 'B: +gps' => ['name', 'gps'], 'B: +items' => ['name', 'gps', 'items'], 'B: +vision model' => ['name', 'gps', 'items', 'model_name']];
    foreach ($order as $stage => $keys) {
        $pick = null; foreach ($keys as $k) if ($res[$k] !== null) { $pick = $res[$k]; break; }
        if ($pick !== null) { $cascadeFired[$stage]++; if ($pick === $truth) $cascade[$stage]++; }
    }
}
$pct = fn($a, $b) => $b ? sprintf('%.1f%% (%d/%d)', 100 * $a / $b, $a, $b) : 'n/a';
echo "Receipts with a confirmed vendor: $total   (header name failed or empty on $headerFail)\n";
echo "Known vendors in corpus: " . count($vendors) . "; vendor locations on file: " . count($sig['vendor_locations']) . " (" . count(array_filter($sig['vendor_locations'], fn($l) => ($l['source'] ?? '') === 'learned')) . " learned from receipts)\n\n";
echo "GPS\n  usable GPS on the receipt: {$stats['gps_usable']} of $total\n  printed date+time readable and photo time known: {$stats['time_known']}\n  snapped AT the purchase (same day, within $minutes min): {$stats['at_purchase']}\n";
echo "  nearest known vendor within {$radius} m equals the confirmed vendor:\n";
foreach ($gpsRight as $k => [$r, $n]) echo "    " . str_pad($k, 26) . $pct($r, $n) . "\n";
echo "\nEach signal alone (fires = gave an answer; right = answer was the confirmed vendor)\n";
printf("  %-16s %-10s %-22s %s\n", 'signal', 'fires', 'precision when it fires', 'right when header name failed');
foreach ($alone as $k => $g) printf("  %-16s %-10d %-22s %s\n", $k, $g['fires'], $pct($g['right'], $g['fires']), $pct($g['right_on_header_fail'], $headerFail) . " of the $headerFail failures");
echo "\nCascade (first signal that answers decides)\n";
printf("  %-16s %-12s %-22s %s\n", 'stage', 'answers', 'right of answered', 'right of all');
foreach ($cascade as $st => $r) printf("  %-16s %-12d %-22s %s\n", $st, $cascadeFired[$st], $pct($r, $cascadeFired[$st]), $pct($r, $total));
if ($cand) echo "\nVision model alone (name or printed identity), over {$modelRuns} receipts it read: " . $pct($modelOnlyRight, $modelRuns) . "\n";
