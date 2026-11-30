<?php
/**
 * StartLocationRule — GPS-off rule A (Tim, 2026-11-30).
 *
 * A start location is required only when THAT user's own tracking is on
 * (users.location_tracking_enabled) AND the business setting says require. When the
 * user's tracking is off the apps send no coordinate and the server stores none:
 * any coordinate that does arrive is dropped before it reaches a time-entry row or
 * the crew_location_history audit log. Geofence auto-starts and offline replays
 * (gpsOptional) keep their existing exemption.
 */
class StartLocationRule
{
    /** True when this person is currently trackable: active, tracking flag on, consent not withdrawn/missing (TrackingIngestService::trackingOnFor). */
    public static function trackingOn(PDO $db, int $userId): bool
    {
        require_once __DIR__ . '/TrackingIngestService.php';
        return (new TrackingIngestService($db))->trackingOnFor($userId);
    }

    /** Must a manual job start without a coordinate be refused? */
    public static function refusesMissingLocation(bool $trackingOn, bool $autoStarted, bool $gpsOptional, string $requireSetting, $lat, $lng): bool
    {
        if (!$trackingOn || $autoStarted || $gpsOptional || $requireSetting !== '1') {
            return false;
        }
        return $lat === null || $lng === null;
    }

    /** Coordinates that may be stored: none at all when the user's tracking is off. @return array{0:?float,1:?float} */
    public static function storable(bool $trackingOn, $lat, $lng): array
    {
        return $trackingOn ? [$lat, $lng] : [null, null];
    }
}
