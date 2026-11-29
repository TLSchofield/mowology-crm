<?php
declare(strict_types=1);

/**
 * ReceiptReaderTrend — the receipt reader's accuracy over time, for the Agent Studio Progress page (Penny's section).
 *
 * Reads the nightly scorecard rows (receipt_parser_runs): the old rules reader's totals and vendor names on every approved
 * receipt, and the live photo reader's on the receipts it read. Aggregate percentages only — no vendor names or amounts
 * leave this class. The old reader's starting point (317 receipts, 2026-11-28) is drawn as a dashed line.
 * Same chart idiom as HeadProgressService::sparkline (an SVG polyline); no second chart system.
 */
final class ReceiptReaderTrend
{
    /** The old reader on the 317 approved receipts, 2026-11-28 (~/.mowology-corpus/baseline-current-reader-2026-11-28.json). */
    public const BASELINE_TOTAL_PCT  = 74.1;
    public const BASELINE_VENDOR_PCT = 56.5;
    public const BASELINE_DATE       = '2026-11-28';
    public const BASELINE_RECEIPTS   = 317;

    /** Percent right (one decimal), or null when nothing was scored. */
    public static function pct($right, $of): ?float
    {
        $of = (int)$of;
        return $of > 0 ? round(100 * (int)$right / $of, 1) : null;
    }

    /**
     * @param list<array<string,mixed>> $runs receipt_parser_runs rows, any order
     * @return array{dates:list<string>, rules_total:list<?float>, photo_total:list<?float>, rules_vendor:list<?float>,
     *               photo_vendor:list<?float>, photo_receipts:int, cost_per_receipt:?float, escalated_pct:?float,
     *               failed:int, disagreements:array<string,int>}
     */
    public static function series(array $runs): array
    {
        usort($runs, static fn($a, $b) => strcmp((string)$a['run_date'], (string)$b['run_date']));
        $s = ['dates' => [], 'rules_total' => [], 'photo_total' => [], 'rules_vendor' => [], 'photo_vendor' => [],
              'photo_receipts' => 0, 'cost_per_receipt' => null, 'escalated_pct' => null, 'failed' => 0, 'disagreements' => []];
        foreach ($runs as $r) {
            $s['dates'][] = (string)$r['run_date'];
            $s['rules_total'][]  = self::pct($r['total_right'] ?? 0, $r['total_of'] ?? 0);
            $s['photo_total'][]  = self::pct($r['live_total_right'] ?? 0, $r['live_total_of'] ?? 0);
            $s['rules_vendor'][] = self::pct($r['vendor_right'] ?? 0, $r['vendor_of'] ?? 0);
            $s['photo_vendor'][] = self::pct($r['live_vendor_right'] ?? 0, $r['live_vendor_of'] ?? 0);
        }
        $last = $runs ? $runs[count($runs) - 1] : null;
        if ($last) {
            $n = (int)($last['live_receipts'] ?? 0);
            $s['photo_receipts'] = $n;
            if ($n > 0) {
                $s['cost_per_receipt'] = round((float)($last['live_cost_usd'] ?? 0) / $n, 5);
                $s['escalated_pct'] = round(100 * (int)($last['live_escalated'] ?? 0) / $n, 1);
            }
            $s['failed'] = (int)($last['live_failed'] ?? 0);
            $d = json_decode((string)($last['live_disagreements'] ?? ''), true);
            if (is_array($d)) {
                foreach ($d as $k => $v) $s['disagreements'][(string)$k] = (int)$v;
                arsort($s['disagreements']);
            }
        }
        return $s;
    }

    /**
     * Polyline segments for a 0–100% axis in a $w × $h box: one "x,y x,y" string per unbroken run of values (a night with no
     * score breaks the line rather than being drawn as zero). A single point is returned as a one-point segment (drawn as a dot).
     *
     * @param list<?float> $values
     * @return list<string>
     */
    public static function segments(array $values, int $w = 320, int $h = 120): array
    {
        $n = count($values);
        $last = max(1, $n - 1);
        $fmt = static fn(float $v): string => rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.');
        $out = []; $cur = [];
        foreach ($values as $i => $v) {
            if ($v === null) {
                if ($cur) { $out[] = implode(' ', $cur); $cur = []; }
                continue;
            }
            $x = $n === 1 ? $w / 2 : $i / $last * $w;
            $y = $h - max(0.0, min(100.0, (float)$v)) / 100 * $h;
            $cur[] = $fmt($x) . ',' . $fmt($y);
        }
        if ($cur) $out[] = implode(' ', $cur);
        return $out;
    }

    /** y position (in the same box) of a percentage, for the dashed baseline. */
    public static function y(float $pct, int $h = 120): float
    {
        return round($h - max(0.0, min(100.0, $pct)) / 100 * $h, 2);
    }

    /** The last $days nightly rows; [] when the table or the live columns are not there yet (migrations 1434 / 1463). */
    public static function load(PDO $db, int $days = 90): array
    {
        try {
            $st = $db->prepare('SELECT * FROM receipt_parser_runs WHERE run_date >= ? ORDER BY run_date');
            $st->execute([date('Y-m-d', strtotime('-' . max(1, $days) . ' days'))]);
            return $st->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            return [];
        }
    }
}
