<?php
declare(strict_types=1);

/**
 * The crew-app version feed, per business (2026-11-03).
 *
 * One shared `app-version.json` names the release every business gets. A business may carry an
 * override file beside it — `app-version.<tenant key>.json` — holding only the keys that differ for
 * that business (usually the `native_*` switches while a build is on trial there). The override is
 * merged key by key under each platform; the original business never reads one, so its feed is the
 * shared file exactly as written.
 *
 * A business with no override file of its own gets the new-business feed (2026-11-28): every boolean
 * `native_*` switch on, except the ones in NEW_BUSINESS_ANDROID (GPS tracking and the quiz stay off
 * until the owner opts in). Version, build and the other keys stay as the shared file has them.
 *
 * New-business defaults (Tim, 2026-12-03): the quiz and the driver functions (the trip report) start OFF for a new client;
 * and, when `app-version.ittai.json` exists beside the shared file, a new business is told ITTAI's release (version, build,
 * minimum, download, hash, notes), never Mowology's: the two apps have separate build numbers and different packages.
 */
final class AppVersionFeed
{
    /** Android switches a new business starts with off; every other boolean native_* switch is on. */
    public const NEW_BUSINESS_ANDROID = [
        'native_tracking_setup' => false,
        'native_tracking_v3' => false,
        'native_quiz' => false,
        'native_trip_report' => false,   // the driver functions (declaration, pre/post trip): a new client turns them on
    ];

    /** The release keys a new business takes from `app-version.ittai.json` when that file exists. */
    public const RELEASE_KEYS = ['version', 'build', 'min_version', 'min_build', 'apk_url', 'apk_sha256', 'released', 'release_notes', 'force_update'];

    /** The override file for a business, or null for the original business or an unsafe key. */
    public static function overrideFile(string $dir, string $tenantKey, bool $isDefault): ?string
    {
        if ($isDefault || !preg_match('/^[a-z0-9][a-z0-9_-]{0,63}$/', $tenantKey)) return null;
        return rtrim($dir, '/') . '/app-version.' . $tenantKey . '.json';
    }

    /** Each platform's keys from the override replace the base's; unknown platforms in the override are ignored. */
    public static function merge(array $base, array $override): array
    {
        foreach ($base as $platform => $keys) {
            if (!is_array($keys) || !isset($override[$platform]) || !is_array($override[$platform])) continue;
            $base[$platform] = array_replace($keys, $override[$platform]);
        }
        return $base;
    }

    /** A release block worth pushing: a positive whole build, a download address and a 64-character sha256. A broken block is ignored, never half applied. */
    public static function validRelease(array $r): bool
    {
        return isset($r['build']) && is_int($r['build']) && $r['build'] > 0
            && isset($r['apk_url']) && is_string($r['apk_url']) && $r['apk_url'] !== ''
            && isset($r['apk_sha256']) && is_string($r['apk_sha256']) && (bool)preg_match('/^[a-f0-9]{64}$/i', $r['apk_sha256']);
    }

    /** The base with every boolean native_* switch on, bar those NEW_BUSINESS_ANDROID holds off. */
    public static function newBusiness(array $base, ?array $ittai = null): array
    {
        if (!isset($base['android']) || !is_array($base['android'])) return $base;
        if (is_array($ittai) && isset($ittai['android']) && is_array($ittai['android']) && self::validRelease($ittai['android'])) {
            foreach (self::RELEASE_KEYS as $k) {
                if (array_key_exists($k, $ittai['android'])) $base['android'][$k] = $ittai['android'][$k];
            }
        }
        foreach ($base['android'] as $key => $value) {
            if (is_bool($value) && strpos((string)$key, 'native_') === 0) $base['android'][$key] = true;
        }
        // Crash and health reports are on for a new business unless the shared file says otherwise (2026-12-05: with the key
        // missing the phone stored "off" and 2.2.41 on the QA business never uploaded a single event).
        if (!array_key_exists('vitals_upload', $base['android'])) $base['android']['vitals_upload'] = true;
        return array_replace($base, ['android' => array_replace($base['android'], self::NEW_BUSINESS_ANDROID)]);
    }

    /**
     * The feed a business sees: the original business gets the base as written; a business with a
     * parsable override file gets the base with it merged in; any other business gets the new-business feed.
     */
    public static function forTenant(array $base, string $dir, string $tenantKey, bool $isDefault): array
    {
        $file = self::overrideFile($dir, $tenantKey, $isDefault);
        if ($file === null) return $base;
        $override = is_file($file) ? json_decode((string)file_get_contents($file), true) : null;
        if (is_array($override)) return self::merge($base, $override);
        $ittaiFile = rtrim($dir, '/') . '/app-version.ittai.json';
        $ittai = is_file($ittaiFile) ? json_decode((string)file_get_contents($ittaiFile), true) : null;
        return self::newBusiness($base, is_array($ittai) ? $ittai : null);
    }
}
