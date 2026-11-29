<?php
/**
 * DeviceTokenService — one place that registers and retires push device tokens.
 *
 * Fable review 2026-10-12: a phone's token stayed active for every user who had ever signed in on
 * it, so a crew phone handed to someone else (or signed out) kept getting the previous user's
 * pushes — quotes, payments, client names. Now:
 *   - register(): the token belongs to the user who registered it last; every other user's row
 *     for that token is switched off (and this user's other tokens on the platform, as before);
 *   - forget(): sign-out switches the token off for everyone (the next user re-registers).
 *
 * Global-namespace service: require_once the file.
 */
declare(strict_types=1);

final class DeviceTokenService
{
    /** Clean a token for its platform, or '' when it cannot be a real token. */
    public static function clean(string $token, string $platform): string
    {
        $token = trim($token);
        if ($platform === 'ios') {
            $token = (string)preg_replace('/[^a-f0-9]/i', '', $token);
            return strlen($token) >= 32 ? strtolower($token) : '';
        }
        $token = (string)preg_replace('/[^A-Za-z0-9_.:-]/', '', $token);
        return strlen($token) >= 100 ? $token : '';
    }

    /** A device id is what the app made for itself: letters, digits and dashes. Anything else is treated as "none sent". */
    public static function cleanDeviceId(?string $id): ?string
    {
        $id = trim((string)$id);
        return preg_match('/^[A-Za-z0-9-]{8,64}$/', $id) ? $id : null;
    }

    /** Only the app packages this server knows how to shape pushes for. */
    public static function cleanAppId(?string $id): ?string
    {
        $id = trim((string)$id);
        return in_array($id, [self::APP_ITTAI], true) ? $id : null;
    }

    public const APP_ITTAI = 'ca.ittai.crew';

    /**
     * $deviceId (new apps): one active token per user per DEVICE, so a phone and a truck tablet signed in as
     * the same person both get pushes. Without it (iOS, the Mowology crew app): the old rule, one active
     * token per user per platform among the rows that have no device id.
     */
    public static function register(PDO $db, int $userId, string $token, string $platform, ?string $deviceId = null, ?string $appId = null): void
    {
        $deviceId = self::cleanDeviceId($deviceId);
        $appId    = self::cleanAppId($appId);
        try {
            $db->prepare("
                INSERT INTO device_tokens (user_id, device_token, platform, device_id, app_id, created_at, last_seen_at)
                VALUES (?, ?, ?, ?, ?, NOW(), NOW())
                ON DUPLICATE KEY UPDATE platform = VALUES(platform), device_id = VALUES(device_id), app_id = VALUES(app_id),
                                        last_seen_at = NOW(), is_active = 1
            ")->execute([$userId, $token, $platform, $deviceId, $appId]);
            $hasDeviceColumns = true;
        } catch (PDOException $e) {
            // Migration 1467 has not run yet: register the old way (unknown column = SQLSTATE 42S22).
            if ($e->getCode() !== '42S22') throw $e;
            $db->prepare("
                INSERT INTO device_tokens (user_id, device_token, platform, created_at, last_seen_at)
                VALUES (?, ?, ?, NOW(), NOW())
                ON DUPLICATE KEY UPDATE platform = VALUES(platform), last_seen_at = NOW(), is_active = 1
            ")->execute([$userId, $token, $platform]);
            $hasDeviceColumns = false;
        }

        // The phone now belongs to this user: nobody else's pushes go to it.
        $db->prepare("UPDATE device_tokens SET is_active = 0 WHERE device_token = ? AND user_id <> ?")
           ->execute([$token, $userId]);

        if (!$hasDeviceColumns) {
            $db->prepare("UPDATE device_tokens SET is_active = 0 WHERE user_id = ? AND platform = ? AND device_token <> ?")
               ->execute([$userId, $platform, $token]);
        } elseif ($deviceId !== null) {
            // A rotated token replaces only THIS device's old one; the person's other devices keep theirs.
            $db->prepare("UPDATE device_tokens SET is_active = 0 WHERE user_id = ? AND platform = ? AND device_id = ? AND device_token <> ?")
               ->execute([$userId, $platform, $deviceId, $token]);
        } else {
            // An app with no device id: one active token per user per platform among the id-less rows.
            $db->prepare("UPDATE device_tokens SET is_active = 0 WHERE user_id = ? AND platform = ? AND device_id IS NULL AND device_token <> ?")
               ->execute([$userId, $platform, $token]);
        }
    }

    /** Which app a token belongs to (null for the older apps, and before migration 1467). */
    public static function appIdFor(PDO $db, string $token): ?string
    {
        try {
            $st = $db->prepare("SELECT app_id FROM device_tokens WHERE device_token = ? AND is_active = 1 ORDER BY last_seen_at DESC LIMIT 1");
            $st->execute([$token]);
            $v = $st->fetchColumn();
            return is_string($v) && $v !== '' ? $v : null;
        } catch (PDOException $e) {
            if ($e->getCode() === '42S22') return null;   // migration 1467 has not run: no app ids exist yet
            throw $e;                                     // anything else must not silently become "not the Ittai app"
        }
    }

    /** Does this token still belong to this user? A push queued for the last owner must not reach the next one. */
    public static function ownedBy(PDO $db, string $token, int $userId): bool
    {
        $st = $db->prepare("SELECT 1 FROM device_tokens WHERE device_token = ? AND user_id = ? AND is_active = 1 LIMIT 1");
        $st->execute([$token, $userId]);
        return (bool)$st->fetchColumn();
    }

    /** Sign-out on this phone: no pushes to it for anyone until someone signs in again. */
    /**
     * Switch a token off. With $userId (the API's "remove" — a caller signing out) only that user's
     * row is touched: any login could otherwise silence pushes to someone else's phone by posting
     * its token (2026-10-12 review). Without it (server-side logout of the session's own token) all rows.
     */
    public static function forget(PDO $db, string $token, ?int $userId = null): int
    {
        if ($token === '') return 0;
        if ($userId !== null) {
            $st = $db->prepare("UPDATE device_tokens SET is_active = 0 WHERE device_token = ? AND user_id = ? AND is_active = 1");
            $st->execute([$token, $userId]);
            return $st->rowCount();
        }
        $st = $db->prepare("UPDATE device_tokens SET is_active = 0 WHERE device_token = ? AND is_active = 1");
        $st->execute([$token]);
        return $st->rowCount();
    }
}
