<?php
declare(strict_types=1);

/**
 * app/Modules/Auth/Services/ResetForwardThrottle.php — the ittai.ca directory's own hourly limit on reset requests (2026-11-29).
 *
 * The directory has no database, so counts live in one small JSON file under a lock. Per phone address and per
 * email (the email is stored only as a hash). Over the limit the directory still answers "ok" to the phone but skips
 * the fan-out, so a flood of random emails never ties up workers or the businesses. Fails OPEN only when the file cannot be opened at all
 * (the businesses keep their own 3-per-email / 10-per-IP limits); a busy lock or a failed write skips the forward, and logs nothing about who asked.
 */
final class ResetForwardThrottle
{
    public const PER_IP = 30;
    public const PER_EMAIL = 3;
    public const WINDOW = 3600;

    /** True when this request may be forwarded (and counts it). */
    public static function take(string $file, string $ip, string $email, int $now, int $perIp = self::PER_IP, int $perEmail = self::PER_EMAIL): bool
    {
        $fh = @fopen($file, 'c+');
        if ($fh === false) return true;
        try {
            if (!flock($fh, LOCK_EX | LOCK_NB)) return false;   // busy: skip this forward rather than queue a worker on the lock
            $raw = stream_get_contents($fh);
            $data = is_string($raw) && $raw !== '' ? json_decode($raw, true) : [];
            $data = is_array($data) ? $data : [];
            $cut = $now - self::WINDOW;
            foreach ($data as $k => $stamps) {
                $kept = is_array($stamps) ? array_values(array_filter($stamps, static fn($t) => is_int($t) && $t > $cut)) : [];
                if ($kept) $data[$k] = $kept; else unset($data[$k]);
            }
            $ipKey = 'ip:' . hash('sha256', $ip);
            $emKey = 'em:' . hash('sha256', strtolower(trim($email)));
            $ok = count($data[$ipKey] ?? []) < $perIp && count($data[$emKey] ?? []) < $perEmail;
            if ($ok) { $data[$ipKey][] = $now; $data[$emKey][] = $now; }
            if (count($data) > 5000) $ok = false;   // a flood of unique emails: stop counting, stop forwarding
            elseif ($ok) {
                $json = (string)json_encode($data);
                ftruncate($fh, 0); rewind($fh);
                if (fwrite($fh, $json) !== strlen($json)) { ftruncate($fh, 0); return false; }   // cannot count: do not forward
            }
            return $ok;
        } finally {
            @flock($fh, LOCK_UN);
            fclose($fh);
        }
    }
}
