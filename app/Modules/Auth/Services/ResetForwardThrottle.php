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
    public const MAX_KEYS = 5000;

    /**
     * A private place for the counts: a folder under the temp directory whose name only this install can work out
     * (keyed by its secret), mode 0700 and owned by this user. Null when none can be made safely - the caller then
     * skips the forward, so a squatter who pre-creates the path cannot switch the limit off.
     */
    public static function privateFile(string $secret): ?string
    {
        if (strlen($secret) < 32) return null;
        $dir = sys_get_temp_dir() . '/ittai-' . substr(hash_hmac('sha256', 'reset-forward-dir', $secret), 0, 24);
        if (!is_dir($dir) && !@mkdir($dir, 0700) && !is_dir($dir)) return null;
        if (is_link($dir) || !is_dir($dir)) return null;
        if (function_exists('posix_geteuid') && @fileowner($dir) !== posix_geteuid()) return null;
        @chmod($dir, 0700);
        return is_writable($dir) ? $dir . '/counts.json' : null;
    }

    /** True when this request may be forwarded (and counts it). */
    public static function take(string $file, string $ip, string $email, int $now, int $perIp = self::PER_IP, int $perEmail = self::PER_EMAIL, string $salt = ''): bool
    {
        $existed = is_file($file);
        $fh = @fopen($file, 'c+');
        if ($fh === false) return true;
        if (!$existed) @chmod($file, 0600);
        try {
            $locked = false;
            for ($try = 0; $try < 10 && !$locked; $try++) {   // wait up to ~50 ms, never queue a worker on the lock
                $locked = flock($fh, LOCK_EX | LOCK_NB);
                if (!$locked) usleep(5000);
            }
            if (!$locked) return false;
            $raw = stream_get_contents($fh);
            $data = is_string($raw) && $raw !== '' ? json_decode($raw, true) : [];
            $data = is_array($data) ? $data : [];
            $cut = $now - self::WINDOW;
            foreach ($data as $k => $stamps) {
                $kept = is_array($stamps) ? array_values(array_filter($stamps, static fn($t) => is_int($t) && $t > $cut)) : [];
                if ($kept) $data[$k] = $kept; else unset($data[$k]);
            }
            $ipKey = 'ip:' . hash('sha256', $salt . $ip);
            $emKey = 'em:' . hash('sha256', $salt . strtolower(trim($email)));
            $ok = count($data[$ipKey] ?? []) < $perIp && count($data[$emKey] ?? []) < $perEmail;
            if ($ok) { $data[$ipKey][] = $now; $data[$emKey][] = $now; }
            if (count($data) > self::MAX_KEYS) {   // a flood: forget the oldest keys, keep serving everyone else
                uasort($data, static fn($a, $b) => (end($a) ?: 0) <=> (end($b) ?: 0));
                $data = array_slice($data, count($data) - self::MAX_KEYS, null, true);
            }
            if ($ok) {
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
