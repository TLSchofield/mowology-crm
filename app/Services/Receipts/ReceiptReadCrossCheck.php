<?php
declare(strict_types=1);

require_once __DIR__ . '/ReceiptPhotoReader.php';

/**
 * ReceiptReadCrossCheck — the free checks on a model read, and when a second, stronger read is worth paying for.
 *
 * Checks (all cost nothing): subtotal + GST + PST = total; the printed GST number has nine digits; the rules parser
 * (the old reader) agrees on the total. Escalation to Opus 5.5 (about $0.02) happens only when the sums fail, or when
 * the sums cannot be tested (no subtotal or no total) and the rules reader contradicts the model. Opus' read replaces
 * Haiku's only if it passes the sums where Haiku's did not, or Haiku had none. Evidence for Opus is a 20-receipt pilot
 * (docs/plans/receipt-reader-bakeoff-2026-11-28.md): the escalation rate and its gain are measured in the scorecard.
 */
final class ReceiptReadCrossCheck
{
    public const TOLERANCE = 0.03;   // three rounded amounts

    /** @return array{arith:string, rules_total:string, gst_number_ok:?bool, flags:list<string>} arith: ok|fail|untestable */
    public static function check(array $fields, array $rulesParsed): array
    {
        $flags = [];
        $t = $fields['total'] ?? null;
        $s = $fields['subtotal'] ?? null;
        $arith = 'untestable';
        if ($t !== null && $s !== null) {
            $sum = (float)$s + (float)($fields['gst'] ?? 0) + (float)($fields['pst'] ?? 0);
            $arith = abs($sum - (float)$t) <= self::TOLERANCE ? 'ok' : 'fail';
        }
        if ($arith === 'fail') $flags[] = 'sums_do_not_add_up';
        if ($t === null) $flags[] = 'no_total';

        $rt = $rulesParsed['total'] ?? null;
        $rulesTotal = 'none';
        if ($rt !== null && $rt !== '' && $t !== null) {
            $rulesTotal = abs((float)$rt - (float)$t) <= 0.011 ? 'agree' : 'differ';
        }
        if ($rulesTotal === 'differ') $flags[] = 'rules_total_differs';

        $gstOk = null;
        $g = $fields['vendor_gst_number'] ?? null;
        if ($g !== null) {
            $gstOk = strlen((string)preg_replace('/\D+/', '', $g)) >= 9;
            if (!$gstOk) $flags[] = 'gst_number_short';
        }
        return ['arith' => $arith, 'rules_total' => $rulesTotal, 'gst_number_ok' => $gstOk, 'flags' => $flags];
    }

    public static function shouldEscalate(array $fields, array $check): bool
    {
        if (($fields['total'] ?? null) === null) return true;
        if ($check['arith'] === 'fail') return true;
        return $check['arith'] === 'untestable' && $check['rules_total'] === 'differ';
    }

    /**
     * Read the photo with Haiku, check it, and escalate once if warranted.
     *
     * @return array{ok:bool, error:?string, fields:array, model:string, cost_usd:float, ms:int,
     *               check:array, escalated:bool, first:?array}  'first' is Haiku's read when Opus replaced it.
     */
    public static function readChecked(string $absPath, ?PDO $db, array $rulesParsed, array $opts = []): array
    {
        $r = ReceiptPhotoReader::read($absPath, $db, $opts);
        $r['escalated'] = false;
        $r['first'] = null;
        if (!$r['ok']) {
            $r['check'] = ['arith' => 'untestable', 'rules_total' => 'none', 'gst_number_ok' => null, 'flags' => ['read_failed:' . $r['error']]];
            return $r;
        }
        $check = self::check($r['fields'], $rulesParsed);
        $r['check'] = $check;
        if (!self::shouldEscalate($r['fields'], $check) || ($opts['no_escalate'] ?? false)) return $r;
        // The upload is waiting (iPhone gives up at 45 s): a first read that already took long gets no second one.
        if ($r['ms'] > (int)($opts['escalate_max_ms'] ?? 15000)) {
            $r['flags_extra'] = ['escalation_skipped_slow'];
            return $r;
        }

        $o = $opts;
        $o['timeout'] = (int)($opts['escalate_timeout'] ?? 20);
        $o['model'] = ReceiptPhotoReader::ESCALATE_MODEL;
        $second = ReceiptPhotoReader::read($absPath, $db, $o);
        $r['escalated'] = true;
        $r['cost_usd'] += $second['cost_usd'];
        $r['ms'] += $second['ms'];
        $r['flags_extra'] = $second['ok'] ? [] : ['escalation_failed:' . $second['error']];
        if (!$second['ok']) return $r;

        $check2 = self::check($second['fields'], $rulesParsed);
        $firstBad = $check['arith'] === 'fail' || ($r['fields']['total'] ?? null) === null;
        $useSecond = ($check2['arith'] === 'ok' && $firstBad) || (($r['fields']['total'] ?? null) === null && ($second['fields']['total'] ?? null) !== null);
        if ($useSecond) {
            $r['first'] = $r['fields'];
            $r['fields'] = $second['fields'];
            $r['model'] = $second['model'];
            $r['check'] = $check2;
        }
        return $r;
    }
}
