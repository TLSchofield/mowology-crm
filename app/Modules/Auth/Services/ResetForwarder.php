<?php
declare(strict_types=1);

/**
 * app/Modules/Auth/Services/ResetForwarder.php — sends the signed reset request to every business at once (2026-11-29).
 *
 * Parallel (curl_multi) with short timeouts, so one request holds a worker for seconds, not businesses x 8 s.
 * One bounded retry for a connect failure or a 5xx; the answer body is never read or kept.
 * $jobs: list of ['url' => base address, 'headers' => [...], 'body' => json]. Returns how many got a non-5xx answer.
 */
final class ResetForwarder
{
    public const CONNECT_TIMEOUT = 3;
    public const TIMEOUT = 5;

    /** True when the attempt is worth repeating: it never connected, or the business had a server error. */
    public static function shouldRetry(int $curlErrno, int $httpCode): bool
    {
        // An answer arrived (even if the connection then dragged on and timed out): the business HAS the request and is working
        // on it. Sending it again sent a second email for one tap (2026-12-01). 408, 425 and 429 mean "not taken, try again".
        if ($httpCode >= 200 && $httpCode < 500 && !in_array($httpCode, [408, 425, 429], true)) return false;
        return $curlErrno !== 0 || $httpCode < 100 || $httpCode >= 500 || in_array($httpCode, [408, 425, 429], true);
    }

    public static function run(array $jobs): int
    {
        if (!function_exists('curl_multi_init') || !$jobs) return 0;
        $pending = array_keys($jobs);
        $delivered = 0;
        for ($round = 0; $round < 2 && $pending; $round++) {
            $failed = [];
            $mh = curl_multi_init();
            $handles = [];
            foreach ($pending as $i) {
                $ch = curl_init($jobs[$i]['url'] . '/api/auth/forgot.php');
                curl_setopt_array($ch, [
                    CURLOPT_POST => true, CURLOPT_POSTFIELDS => $jobs[$i]['body'], CURLOPT_HTTPHEADER => $jobs[$i]['headers'],
                    CURLOPT_RETURNTRANSFER => false, CURLOPT_WRITEFUNCTION => static fn($c, $d) => strlen($d) > 2048 ? 0 : strlen($d), CURLOPT_TIMEOUT => self::TIMEOUT, CURLOPT_CONNECTTIMEOUT => self::CONNECT_TIMEOUT,
                    CURLOPT_FOLLOWLOCATION => false,
                ]);
                curl_multi_add_handle($mh, $ch);
                $handles[$i] = $ch;
            }
            do {
                $status = curl_multi_exec($mh, $running);
                if ($running && curl_multi_select($mh, 1.0) === -1) usleep(20000);
            } while ($running && $status === CURLM_OK);
            foreach ($handles as $i => $ch) {
                $errno = curl_errno($ch);
                $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
                if (self::shouldRetry($errno, $code)) $failed[] = $i; else $delivered++;
                curl_multi_remove_handle($mh, $ch);
                curl_close($ch);
            }
            curl_multi_close($mh);
            $pending = $failed;
        }
        return $delivered;
    }
}
