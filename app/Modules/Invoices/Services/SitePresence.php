<?php
declare(strict_types=1);

/**
 * SitePresence — when people's phones were at a visit's property, read from GPS pings that were
 * already recorded (crew_location_history). Office-only evidence for costing, shown beside the
 * timer on the invoice "Crew time on site" panel (Tim, 2026-12-04: visit 5330's timer ran 13
 * seconds while two phones sat inside the lot border for ~1 h 52 min; auto-start was off).
 *
 * It NEVER writes: not job_time_entries, not pay, not the visit. It is a failsafe record, so a
 * wrong reading can never cost anyone money. The truck is deliberately not used: that day the
 * Trackimo truck sat 2.6 km away while the crew was on site.
 *
 * Inside = the property's latest arrival_border polygon; with no border, within 150 m of the pin
 * (the same fallback the auto-start uses) and the result says so.
 *
 * No namespace / no autoloader in production: require_once and `new`.
 */
class SitePresence
{
    /** Pings further apart than this mean the person left and came back. */
    public const GAP_SECONDS = 600;
    /** A visit to the lot shorter than this is a drive-past, not presence. */
    public const MIN_DWELL_MINUTES = 5;
    /** A fix with a bigger error circle than this proves nothing about being inside. */
    public const MAX_ACCURACY_M = 100;
    public const FALLBACK_RADIUS_M = 150;
    /** ~390 m of latitude: the SQL pre-filter only, the exact test happens in PHP. */
    private const BBOX_PAD_DEG = 0.0035;

    private PDO $db;

    public function __construct(PDO $db)
    {
        $this->db = $db;
    }

    /**
     * @return array{has_presence: bool, method: string, radius_m: ?int, arrived: ?string, left: ?string,
     *               span_minutes: int, people: array, photos: array}
     */
    public function forVisit(int $visitId): array
    {
        try {
            return $this->load($visitId);
        } catch (Throwable $e) {
            error_log('[site-presence] visit ' . $visitId . ': ' . $e->getMessage());
            return self::summarise([], 'none', null, []);
        }
    }

    private function load(int $visitId): array
    {
        $stmt = $this->db->prepare("
            SELECT jv.scheduled_date, jv.started_at, jp.property_id
            FROM job_visits jv
            JOIN job_plans jp ON jp.id = jv.plan_id
            WHERE jv.id = ?
        ");
        $stmt->execute([$visitId]);
        $visit = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$visit) {
            return self::summarise([], 'none', null, []);
        }

        $photos = $this->photoTimes($visitId);

        $day = (string)($visit['scheduled_date'] ?? '');
        if ($day === '' && !empty($visit['started_at'])) {
            $day = substr((string)$visit['started_at'], 0, 10);
        }
        $propertyId = (int)($visit['property_id'] ?? 0);
        $dayStart = strtotime($day . ' 00:00:00');
        if ($propertyId <= 0 || $dayStart === false) {
            return self::summarise([], 'none', null, $photos);
        }

        $area = $this->areaFor($propertyId);
        if ($area === null) {
            return self::summarise([], 'none', null, $photos);
        }

        $users = $this->db->query(
            "SELECT id, full_name, device_type FROM users WHERE is_active = 1 AND location_tracking_enabled = 1"
        )->fetchAll(PDO::FETCH_ASSOC);

        $pingStmt = $this->db->prepare("
            SELECT latitude, longitude, accuracy_meters, `timestamp` AS ts
            FROM crew_location_history
            WHERE crew_id = ?
              AND `timestamp` >= ? AND `timestamp` < ?
              AND latitude BETWEEN ? AND ?
              AND longitude BETWEEN ? AND ?
            ORDER BY `timestamp`
        ");
        $from = date('Y-m-d H:i:s', $dayStart);
        // A calendar day, not 86400 s: the two daylight-saving days are 23 and 25 hours long.
        $dayEnd = strtotime($day . ' 00:00:00 +1 day');
        $to = date('Y-m-d H:i:s', $dayEnd !== false ? $dayEnd : $dayStart + 86400);

        $people = [];
        foreach ($users as $u) {
            $pingStmt->execute([
                (int)$u['id'], $from, $to,
                $area['bbox'][0], $area['bbox'][1], $area['bbox'][2], $area['bbox'][3],
            ]);
            $times = [];
            foreach ($pingStmt->fetchAll(PDO::FETCH_ASSOC) as $p) {
                $acc = $p['accuracy_meters'];
                if ($acc !== null && (int)$acc > self::MAX_ACCURACY_M) {
                    continue;
                }
                if (!self::contains($area, (float)$p['latitude'], (float)$p['longitude'])) {
                    continue;
                }
                $t = strtotime((string)$p['ts']);
                if ($t !== false) {
                    $times[] = $t;
                }
            }
            if ($times) {
                $name = trim((string)($u['full_name'] ?? ''));
                // A truck tablet's pings say the truck was there, not that anyone was working: name it so.
                $isTablet = (string)($u['device_type'] ?? '') === 'truck';
                $label = $name !== '' ? $name : 'Crew member';
                $people[] = ['name' => $isTablet ? $label . ' (truck tablet)' : $label, 'times' => $times];
            }
        }

        return self::summarise($people, $area['method'], $area['radius'] ?? null, $photos);
    }

    /** The place to test pings against: the drawn border, else a circle round the pin, else null. */
    private function areaFor(int $propertyId): ?array
    {
        $stmt = $this->db->prepare("
            SELECT polygon_json, bbox_lat_min, bbox_lat_max, bbox_lng_min, bbox_lng_max
            FROM job_geofences
            WHERE property_id = ? AND zone_type = 'arrival_border'
            ORDER BY drawn_at DESC LIMIT 1
        ");
        $stmt->execute([$propertyId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            $polygon = json_decode((string)$row['polygon_json'], true);
            if (is_array($polygon) && count($polygon) >= 3) {
                $bbox = [
                    (float)$row['bbox_lat_min'] - 0.0002, (float)$row['bbox_lat_max'] + 0.0002,
                    (float)$row['bbox_lng_min'] - 0.0002, (float)$row['bbox_lng_max'] + 0.0002,
                ];
                return ['method' => 'border', 'polygon' => $polygon, 'bbox' => $bbox];
            }
        }

        $stmt = $this->db->prepare("SELECT latitude, longitude FROM properties WHERE id = ?");
        $stmt->execute([$propertyId]);
        $p = $stmt->fetch(PDO::FETCH_ASSOC);
        $lat = (float)($p['latitude'] ?? 0);
        $lng = (float)($p['longitude'] ?? 0);
        if (!$p || ($lat == 0.0 && $lng == 0.0)) {
            return null;
        }
        return [
            'method' => 'radius', 'lat' => $lat, 'lng' => $lng, 'radius' => self::FALLBACK_RADIUS_M,
            'bbox' => [$lat - self::BBOX_PAD_DEG, $lat + self::BBOX_PAD_DEG,
                       $lng - self::BBOX_PAD_DEG * 1.6, $lng + self::BBOX_PAD_DEG * 1.6],
        ];
    }

    /** Save times of the visit's before/after photos (unix seconds, oldest first). */
    private function photoTimes(int $visitId): array
    {
        $stmt = $this->db->prepare("
            SELECT ma.created_at
            FROM media_links ml
            JOIN media_assets ma ON ma.id = ml.media_id
            WHERE ml.context_type = 'job_visit' AND ml.context_id = ?
              AND ml.category IN ('before', 'after')
            ORDER BY ma.created_at
        ");
        $stmt->execute([$visitId]);
        $times = [];
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $createdAt) {
            $t = strtotime((string)$createdAt);
            if ($t !== false) {
                $times[] = $t;
            }
        }
        return $times;
    }

    /**
     * Pure. Merge sorted-or-not ping times into [start, end] windows; a gap over GAP_SECONDS starts a new one.
     * @param int[] $times unix seconds
     * @return array<int, array{0:int,1:int}>
     */
    public static function windows(array $times): array
    {
        $times = array_values(array_map('intval', $times));
        sort($times);
        $out = [];
        foreach ($times as $t) {
            $last = count($out) - 1;
            if ($last >= 0 && $t - $out[$last][1] <= self::GAP_SECONDS) {
                $out[$last][1] = $t;
            } else {
                $out[] = [$t, $t];
            }
        }
        return $out;
    }

    /**
     * Pure. Turn each person's in-lot ping times into the office summary.
     * @param array<int, array{name: string, times: int[]}> $people
     * @param int[] $photoTimes unix seconds
     */
    public static function summarise(array $people, string $method, ?int $radius, array $photoTimes): array
    {
        $kept = [];
        $arrived = null;
        $left = null;
        foreach ($people as $person) {
            $minutes = 0;
            $pStart = null;
            $pEnd = null;
            foreach (self::windows($person['times'] ?? []) as [$start, $end]) {
                if ($end - $start < self::MIN_DWELL_MINUTES * 60) {
                    continue;   // on raw seconds: 4 min 31 s must not round up into presence
                }
                $m = (int)round(($end - $start) / 60);
                $minutes += $m;
                $pStart = $pStart === null ? $start : min($pStart, $start);
                $pEnd = $pEnd === null ? $end : max($pEnd, $end);
            }
            if ($minutes > 0) {
                $kept[] = [
                    'name' => (string)$person['name'],
                    'minutes' => $minutes,
                    'arrived' => date('Y-m-d H:i:s', $pStart),
                    'left' => date('Y-m-d H:i:s', $pEnd),
                ];
                $arrived = $arrived === null ? $pStart : min($arrived, $pStart);
                $left = $left === null ? $pEnd : max($left, $pEnd);
            }
        }
        usort($kept, static fn(array $a, array $b): int => $b['minutes'] <=> $a['minutes']);

        $photoTimes = array_values(array_map('intval', $photoTimes));
        sort($photoTimes);

        return [
            'has_presence' => $kept !== [],
            'method' => $method,
            'radius_m' => $method === 'radius' ? ($radius ?? self::FALLBACK_RADIUS_M) : null,
            'arrived' => $arrived !== null ? date('Y-m-d H:i:s', $arrived) : null,
            'left' => $left !== null ? date('Y-m-d H:i:s', $left) : null,
            'span_minutes' => ($arrived !== null && $left !== null) ? (int)round(($left - $arrived) / 60) : 0,
            'people' => $kept,
            'photos' => [
                'count' => count($photoTimes),
                'first' => $photoTimes ? date('Y-m-d H:i:s', $photoTimes[0]) : null,
                'last' => $photoTimes ? date('Y-m-d H:i:s', $photoTimes[count($photoTimes) - 1]) : null,
            ],
        ];
    }

    /**
     * Pure. True when the phones were at the property for much longer than the timer shows, so the office
     * should not price from the timer: at least 15 minutes longer AND more than double.
     */
    public static function timerFallsShort(int $presenceMinutes, ?int $timerMinutes): bool
    {
        $timer = max(0, (int)$timerMinutes);
        return $presenceMinutes - $timer >= 15 && $presenceMinutes > 2 * $timer;
    }

    /** Pure. Is the point inside the area (polygon ray-cast, or circle round the pin)? */
    public static function contains(array $area, float $lat, float $lng): bool
    {
        if (($area['method'] ?? '') === 'radius') {
            return self::metres($lat, $lng, (float)$area['lat'], (float)$area['lng']) <= (float)$area['radius'];
        }
        $polygon = $area['polygon'] ?? [];
        $n = count($polygon);
        if ($n < 3) {
            return false;
        }
        // Same convention as geofencePointInPolygon(): each vertex is [lat, lng].
        $inside = false;
        $j = $n - 1;
        for ($i = 0; $i < $n; $i++) {
            $xi = (float)$polygon[$i][0];
            $yi = (float)$polygon[$i][1];
            $xj = (float)$polygon[$j][0];
            $yj = (float)$polygon[$j][1];
            if ((($yi > $lng) !== ($yj > $lng)) && ($lat < ($xj - $xi) * ($lng - $yi) / ($yj - $yi) + $xi)) {
                $inside = !$inside;
            }
            $j = $i;
        }
        return $inside;
    }

    private static function metres(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $r = 6371000.0;
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;
        return $r * 2 * atan2(sqrt($a), sqrt(1 - $a));
    }
}
