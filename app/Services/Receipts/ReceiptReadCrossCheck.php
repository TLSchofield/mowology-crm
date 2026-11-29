<?php
declare(strict_types=1);

require_once __DIR__ . '/ReceiptPhotoReader.php';

/**
 * ReceiptReadCrossCheck — the free checks on a model read, and when a second, stronger read is worth paying for.
 *
 * Checks (all cost nothing): subtotal + GST + PST = total; the total is not below a line or the taxes and is not a tax line;
 * the printed GST number has nine digits; the rules parser (the old reader) agrees on the total and the date. Escalation to Opus 5.5 (about $0.02) happens only when the sums fail, or when
 * the sums cannot be tested (no subtotal or no total) and the rules reader contradicts the model. Opus' read replaces
 * Haiku's only if it passes the sums where Haiku's did not, or Haiku had none. Evidence for Opus is a 20-receipt pilot
 * (docs/plans/receipt-reader-bakeoff-2026-11-28.md): the escalation rate and its gain are measured in the scorecard.
 */
final class ReceiptReadCrossCheck
{
    public const TOLERANCE = 0.03;   // three rounded amounts

    /** Guard flags that mean the model's total cannot be right as read: they trigger the stronger second read. */
    public const TOTAL_GUARDS = ['sums_do_not_add_up', 'total_below_line', 'total_below_tax', 'total_is_tax_line', 'no_total'];

    /**
     * The free checks. arith: ok|fail|untestable. rules_kind: what the old reader did wrong when it disagrees (or null).
     * Guards (Tim's tablet test, 2026-11-28: the rules reader took a GST line of 3.40 as the total of a 76.16 slip):
     * the total is never below any single line or the GST+PST sum, and never equal to a tax line.
     *
     * @return array{arith:string, rules_total:string, rules_kind:?string, gst_number_ok:?bool, flags:list<string>}
     */
    public static function check(array $fields, array $rulesParsed): array
    {
        $flags = [];
        $t = $fields['total'] ?? null;
        $s = $fields['subtotal'] ?? null;
        $gst = (float)($fields['gst'] ?? 0);
        $pst = (float)($fields['pst'] ?? 0);
        $arith = 'untestable';
        // An unread tax is not zero: with either tax unread the sums cannot be tested.
        if ($t !== null && $s !== null && ($fields['gst'] ?? null) !== null && ($fields['pst'] ?? null) !== null) {
            $arith = abs((float)$s + $gst + $pst - (float)$t) <= self::TOLERANCE ? 'ok' : 'fail';
        }
        if ($arith === 'fail') $flags[] = 'sums_do_not_add_up';
        if ($t === null) $flags[] = 'no_total';
        // Unread, not zero: the sums cannot be checked without them.
        if ($t !== null && $s === null) $flags[] = 'subtotal_not_read';
        if ($t !== null && ($fields['gst'] ?? null) === null) $flags[] = 'gst_not_read';
        if ($t !== null && ($fields['pst'] ?? null) === null) $flags[] = 'pst_not_read';
        if ($t !== null && (($fields['gst'] ?? null) === null || ($fields['pst'] ?? null) === null)) $flags[] = 'taxes_not_read';
        // The receipt is a small part of the photo (a thin slip lying in a wide shot): the header digits are few pixels.
        if (($fields['receipt_width_share'] ?? null) !== null && (float)$fields['receipt_width_share'] < 0.4) $flags[] = 'receipt_small_in_photo';

        $itemSum = 0.0; $itemMax = 0.0;
        foreach ((array)($fields['items'] ?? []) as $it) {
            $lt = (float)($it['line_total'] ?? 0);
            $itemSum += $lt;
            if ($lt > $itemMax) $itemMax = $lt;
        }
        if ($t !== null) {
            if ($itemMax > 0 && (float)$t < $itemMax - 0.02) $flags[] = 'total_below_line';
            if ((float)$t < $gst + $pst - 0.02) $flags[] = 'total_below_tax';
            if ((float)$t > 0 && (($gst > 0 && abs((float)$t - $gst) <= 0.01) || ($pst > 0 && abs((float)$t - $pst) <= 0.01))) $flags[] = 'total_is_tax_line';
        }
        if ($s !== null && $itemSum > 0 && abs($itemSum - (float)$s) > max(0.05, 0.01 * (float)$s)) $flags[] = 'items_do_not_match_subtotal';

        $rt = $rulesParsed['total'] ?? null;
        $rulesTotal = 'none';
        $kind = null;
        if ($t !== null) {
            if ($rt === null || $rt === '') {
                $kind = 'rules read no total';
            } elseif (abs((float)$rt - (float)$t) <= 0.011) {
                $rulesTotal = 'agree';
            } else {
                $rulesTotal = 'differ';
                $r = (float)$rt;
                $kind = (($gst > 0 && abs($r - $gst) <= 0.011) || ($pst > 0 && abs($r - $pst) <= 0.011)) ? 'rules read a tax line as total'
                    : ($r < (float)$t ? 'rules read a smaller number' : 'rules read a larger number');
            }
        }
        if ($rulesTotal === 'differ') $flags[] = 'rules_total_differs';

        $rd = $rulesParsed['date'] ?? null;
        if (($fields['date'] ?? null) === null) $flags[] = 'no_date';
        elseif ($rd !== null && $rd !== '' && (string)$rd !== (string)$fields['date']) $flags[] = 'date_differs';

        $gstOk = null;
        $g = $fields['vendor_gst_number'] ?? null;
        if ($g !== null) {
            $gstOk = strlen((string)preg_replace('/\D+/', '', $g)) >= 9;
            if (!$gstOk) $flags[] = 'gst_number_short';
        }
        return ['arith' => $arith, 'rules_total' => $rulesTotal, 'rules_kind' => $kind, 'gst_number_ok' => $gstOk, 'flags' => $flags];
    }

    /**
     * Per-field marks for the review screens (parsed.flags): true = that field needs the owner's eye. Pure.
     * @param array $parsed final parsed amounts (null = unread)
     * @param list<string> $flags check() flags, plus any added after (pst_derived, derived_total_gap, vendor_tax_check)
     * @return array{total:bool,subtotal:bool,gst:bool,pst:bool,date:bool,pst_derived:bool}
     */
    public static function fieldFlags(array $parsed, array $flags): array
    {
        $total = (bool)array_intersect(array_merge(self::TOTAL_GUARDS, ['derived_total_gap']), $flags);
        $derived = in_array('pst_derived', $flags, true);
        return [
            'total'       => $total,
            'subtotal'    => ($parsed['subtotal'] ?? null) === null && ($parsed['total'] ?? null) !== null,
            'gst'         => ($parsed['total'] ?? null) !== null && (($parsed['gst'] ?? null) === null || in_array('vendor_tax_check', $flags, true)),
            'pst'         => ($parsed['total'] ?? null) !== null && (($parsed['pst'] ?? null) === null || $derived || in_array('vendor_tax_check', $flags, true)),
            'date'        => in_array('no_date', $flags, true),
            'pst_derived' => $derived,
        ];
    }

    /**
     * A PST worked out from the subtotal, only when the photo read subtotal and GST, GST is the business's GST rate on the subtotal
     * (within 2 cents) and PST was not read. Rates come from the business's own tax_rates, never a hard-coded province. Pure.
     *
     * @return array{pst:string, total_gap:bool}|null total_gap: the read total differs from subtotal + GST + this PST by more than 1 cent
     */
    public static function derivePst(array $parsed, float $gstRate, float $pstRate): ?array
    {
        if (($parsed['pst'] ?? null) !== null || ($parsed['gst'] ?? null) === null || ($parsed['subtotal'] ?? null) === null) return null;
        $sub = (float)$parsed['subtotal']; $gst = (float)$parsed['gst'];
        if ($sub <= 0 || $gst <= 0 || $gstRate <= 0 || $pstRate <= 0) return null;
        if (abs($gst - round($sub * $gstRate, 2)) > 0.02) return null;
        $pst = round($sub * $pstRate, 2);
        $gap = ($parsed['total'] ?? null) !== null && abs($sub + $gst + $pst - (float)$parsed['total']) > 0.01;
        return ['pst' => number_format($pst, 2, '.', ''), 'total_gap' => $gap];
    }

    public static function shouldEscalate(array $fields, array $check, bool $thin = false): bool
    {
        if ($thin) return true;   // a long, narrow slip always gets the strongest read (accuracy over cost, Tim 2026-11-28)
        // Anything the sums cannot vouch for gets a second, stronger read: untestable sums, unread subtotal or taxes, a small receipt.
        if (($check['arith'] ?? '') !== 'ok' || array_intersect(['subtotal_not_read', 'taxes_not_read', 'receipt_small_in_photo'], $check['flags'] ?? [])) return true;
        if (($fields['total'] ?? null) === null) return true;
        if (array_intersect(self::TOTAL_GUARDS, $check['flags'] ?? [])) return true;
        if ($check['arith'] === 'fail') return true;
        return $check['arith'] === 'untestable' && $check['rules_total'] === 'differ';
    }

    /**
     * The sentences for the review screen. Owners are never told there are two readers, a second check, or what any
     * engine is called (Tim, 2026-11-28: "tenants don't need to know"): each line says only what to check and what Penny read.
     * Which two numbers disagreed stays in the stored read (receipt_model_reads) and the nightly scorecard.
     *
     * @return list<string>
     */
    public static function notes(array $fields, array $rulesParsed, array $check): array
    {
        $money = static fn($v) => '$' . number_format((float)$v, 2);
        $day = static fn($d) => ($t = strtotime((string)$d)) ? date('j M Y', $t) : (string)$d;
        $n = [];
        $flags = $check['flags'] ?? [];
        // A photo read whose own amounts add up is trusted silently even when the other reader differs (Tim's tablet, 2026-11-28:
        // 44.00 + 2.20 + 3.08 = 49.28 vs 49.25 was a false alarm). The disagreement lives in the stored read and the scorecard only.
        if (array_intersect(self::TOTAL_GUARDS, $flags)) {
            if (($fields['total'] ?? null) === null) {
                $n[] = "Check the total. Penny couldn't read it from the photo.";
            } else {
                $n[] = 'Check the total. Penny read ' . $money($fields['total']) . ', but it does not fit the other amounts on the receipt.';
            }
        }
        // Only what is unread is flagged: GST read means no mark on GST.
        $g = in_array('gst_not_read', $flags, true); $ps = in_array('pst_not_read', $flags, true);
        if ($g && $ps) $n[] = "Check the taxes. Penny couldn't read them from the photo.";
        elseif ($g) $n[] = "Check the GST. Penny couldn't read it from the photo.";
        elseif ($ps) $n[] = "Check the PST. Penny couldn't read it from the photo.";
        if (in_array('no_date', $flags, true)) {
            $n[] = "Check the date. Penny couldn't read the date.";
        }
        return $n;
    }

    /**
     * Read the photo with Haiku, check it, and escalate once if warranted.
     *
     * @return array{ok:bool, error:?string, fields:array, model:string, cost_usd:float, ms:int,
     *               check:array, escalated:bool, first:?array}  'first' is Haiku's read when Opus replaced it.
     */
    public static function readChecked(string $absPath, ?PDO $db, array $rulesParsed, array $opts = []): array
    {
        $thin = ReceiptPhotoReader::isThin($absPath);
        if ($thin && !isset($opts['tiles']) && ReceiptPhotoReader::tilesEnabled($db)) $opts['tiles'] = true;
        $r = ReceiptPhotoReader::read($absPath, $db, $opts);
        $r['thin'] = $thin;
        $r['escalated'] = false;
        $r['first'] = null;
        if (!$r['ok']) {
            $r['check'] = ['arith' => 'untestable', 'rules_total' => 'none', 'gst_number_ok' => null, 'flags' => ['read_failed:' . $r['error']]];
            return $r;
        }
        $check = self::check($r['fields'], $rulesParsed);
        $r['check'] = $check;
        if (!self::shouldEscalate($r['fields'], $check, $thin) || ($opts['no_escalate'] ?? false)) return $r;
        // The upload is waiting (iPhone gives up at 45 s): a first read that already took long gets no second one.
        if ($r['ms'] > (int)($opts['escalate_max_ms'] ?? 15000)) {
            $r['flags_extra'] = ['escalation_skipped_slow'];
            return $r;
        }

        $o = $opts;
        $o['timeout'] = (int)($opts['escalate_timeout'] ?? 20);
        $o['model'] = ReceiptPhotoReader::ESCALATE_MODEL;
        if ($thin) $o['tiles'] = $opts['tiles'] ?? false;
        $second = ReceiptPhotoReader::read($absPath, $db, $o);
        $r['escalated'] = true;
        $r['cost_usd'] += $second['cost_usd'];
        $r['ms'] += $second['ms'];
        $r['flags_extra'] = $second['ok'] ? [] : ['escalation_failed:' . $second['error']];
        if (!$second['ok']) return $r;

        $check2 = self::check($second['fields'], $rulesParsed);
        $guards2 = (bool)array_intersect(self::TOTAL_GUARDS, $check2['flags']);
        $firstClean = $check['arith'] === 'ok' && !array_intersect(self::TOTAL_GUARDS, $check['flags']) && !in_array('receipt_small_in_photo', $check['flags'], true);
        $filled = static fn(array $f): int => (int)(($f['subtotal'] ?? null) !== null) + (int)(($f['gst'] ?? null) !== null) + (int)(($f['pst'] ?? null) !== null);
        $totalsAgree = ($r['fields']['total'] ?? null) !== null && ($second['fields']['total'] ?? null) !== null
            && abs((float)$r['fields']['total'] - (float)$second['fields']['total']) <= 0.011;
        // The second (stronger) read replaces the first when: its own sums add up and the first's did not (or the slip is thin and the old reader did not back the first read);
        // or the first had no total; or the totals agree and it read more of the subtotal / taxes. A worse or untestable
        // second read never displaces a first read whose sums passed.
        $useSecond = (!$guards2 && $check2['arith'] === 'ok' && (!$firstClean || ($thin && ($check['rules_total'] ?? '') !== 'agree')))
            || (($r['fields']['total'] ?? null) === null && ($second['fields']['total'] ?? null) !== null && !$guards2)
            || (!$guards2 && !$firstClean && $totalsAgree && $filled($second['fields']) > $filled($r['fields']));
        if ($useSecond) {
            $r['first'] = $r['fields'];
            $r['fields'] = $second['fields'];
            $r['model'] = $second['model'];
            $r['check'] = $check2;
        }
        return $r;
    }
}
