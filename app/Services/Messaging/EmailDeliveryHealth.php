<?php
/**
 * EmailDeliveryHealth — one read-only line for the readiness board: how long the last sign-up codes took to reach
 * the mail server (2026-11-30). The numbers come from EmailLog's `handoff=` field (seconds from the start of the
 * request to the mail server accepting the message). Never reads recipients or email text.
 *
 * Pure: summarize() takes log lines; recentLines() reads this business's daily files.
 */
require_once __DIR__ . '/EmailLog.php';

final class EmailDeliveryHealth
{
    private const CODE_SUBJECT = '/ is your Ittai code$/';

    /** @param string[] $lines raw log lines, oldest first. @return array{count:int,median:?float,slowest:?float,failed:int,line:string} */
    public static function summarize(array $lines, int $last = 10): array
    {
        $times = [];
        $failed = 0;
        foreach ($lines as $l) {
            $p = explode("\t", rtrim($l, "\r\n"));
            if (count($p) < 5 || !preg_match(self::CODE_SUBJECT, $p[3])) continue;
            if ($p[1] !== 'sent') { $failed++; continue; }
            foreach ($p as $f) {
                if (preg_match('/^handoff=([\d.]+)s$/', $f, $m)) { $times[] = (float)$m[1]; break; }
            }
        }
        $times = array_slice($times, -$last);
        if (!$times) {
            return ['count' => 0, 'median' => null, 'slowest' => null, 'failed' => $failed,
                'line' => 'Sign-up codes: no timed sends yet' . ($failed ? " ($failed failed)" : '')];
        }
        sort($times);
        $n = count($times);
        $median = $n % 2 ? $times[intdiv($n, 2)] : ($times[$n / 2 - 1] + $times[$n / 2]) / 2;
        $slowest = $times[$n - 1];
        $line = sprintf('Sign-up codes: last %d reached the mail server in a median %.1f s (slowest %.1f s, %.2f min)%s',
            $n, $median, $slowest, $slowest / 60, $failed ? ", $failed failed" : '');
        return ['count' => $n, 'median' => $median, 'slowest' => $slowest, 'failed' => $failed, 'line' => $line];
    }

    /** Lines from the last $days daily files of this business, oldest first. @return string[] */
    public static function recentLines(string $root, int $days = 3, ?int $now = null): array
    {
        $dir = EmailLog::dir($root);
        if ($dir === null || !is_dir($dir)) return [];
        $now = $now ?? time();
        $out = [];
        for ($i = $days - 1; $i >= 0; $i--) {
            $f = $dir . '/email-' . date('Y-m-d', $now - $i * 86400) . '.log';
            if (is_file($f)) $out = array_merge($out, file($f, FILE_IGNORE_NEW_LINES) ?: []);
        }
        return $out;
    }
}
