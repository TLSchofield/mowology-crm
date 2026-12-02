<?php
declare(strict_types=1);

/**
 * SnapCaseService — the snap recorder, server side (numbers layer only).
 *
 * The receipt camera runs the auto-shoot gate silently next to the shutter and the app sends, per snap, what the gate
 * WOULD have done, what the person did, and how the reader's result was accepted. This class checks each record
 * (clean), stores it once per client record id with a per-user rate limit (submitBatch), reads it back as per-condition
 * rates WITH their sample size (summary), and deletes old rows (purge). The endpoint (public/api/snaps/submit.php),
 * the CRM page (public/crm/snap-cases_appstack.php) and the cron (Cron/snap_cases_retention.php) only call this.
 *
 * Rules:
 *   - NUMBERS AND SMALL FIXED WORDS ONLY. A record carries no picture, no text, no value, no vendor, name, amount or
 *     address. Every field is a number, a yes/no, one of a fixed list of words, or a version label of at most 40
 *     characters (letters, digits . _ + -). Anything else rejects the WHOLE record: an unknown key, a string that is not
 *     in the list, a string over 40 characters, a number out of range. Nothing is "scrubbed" and kept; it is refused.
 *     That is the reason rows may be compared across businesses.
 *   - Idempotent by the app's record id (the app queues offline and resends). A resend is success, never counted.
 *   - Rate limit: RATE_PER_HOUR new records per user per hour, counted from this table (no extra table).
 *   - No trade words anywhere: conditions are light, surface and device classes, never what the business does.
 *
 * No namespace / no autoloader in production: require_once and `new`. PHP 7.4-safe. Tests: tests/Unit/SnapCases/.
 */
class SnapCaseService
{
    public const PLATFORMS = ['android', 'ios'];
    public const DEVICE_CLASSES = ['phone', 'tablet', 'unknown'];
    public const SHOT_KINDS = ['auto', 'shutter', 'take_anyway', 'shadow_would'];
    public const HINTS = ['none', 'move_closer', 'fit_whole', 'dark_surface', 'snapped'];
    public const OUTCOMES = ['kept', 'deleted', 'retaken_10s', 'filed', 'unknown'];
    public const READ_RESULTS = ['read_accepted', 'edited', 'empty', 'added'];   // added = the reader found nothing and the person typed it
    public const TORCH = ['on', 'off'];
    public const TORCH_BY = ['default', 'person'];
    /** The keys an UPDATE item may carry besides update_of: late facts that fill a row's still-empty fields. */
    public const UPDATE_KEYS = ['outcome', 'rd_total', 'rd_date', 'rd_vendor', 'rd_tax', 'rd_line_count', 'read_ms', 'shutter_ms',
        'reader_engine', 'reader_version', 'hint_shown', 'snapped_within_5s'];
    public const LIGHT_CLASSES = ['dim', 'normal', 'bright', 'unknown'];
    public const SURFACE_CLASSES = ['dark', 'light', 'mid', 'busy', 'unknown'];
    /** The condition columns a summary may group by. */
    public const GROUPS = ['surface_class', 'light_class', 'device_class', 'shot_kind', 'outcome'];

    public const BATCH_MAX = 50;
    public const RATE_PER_HOUR = 300;
    public const UPDATE_RATE_PER_HOUR = 600;   // update items per user per hour (fixed hourly buckets in snap_case_update_log)
    public const RETENTION_DAYS = 180;
    public const LABEL_MAX = 40;
    public const MS_MAX = 3600000;          // an hour: nothing about one snap is longer
    public const SMALL_BUSINESS = 5;        // a business with fewer snaps than this is folded into 'other' in the pooled view
    public const BIN_MS = 100;              // times are counted to the nearest 0.1 s, so the counts of different businesses can be merged
    public const SMALL_SAMPLE = 30;         // below this a rate is shown but flagged as a small sample
    public const SUMMARY_ROW_CAP = 50000;
    public const PURGE_CHUNK = 5000;

    private const BLOCKERS = ['outline', 'big_edge', 'big_bar', 'small', 'move', 'wait', 'rearm', 'full'];
    private const READER_FIELDS = ['total', 'date', 'vendor', 'tax', 'line_count'];
    private const MS_FIELDS = ['find_ms_median', 'analysis_ms_median', 'first_outline_to_shot_ms', 'longest_no_outline_ms',
        'gate_would_shoot_ms', 'shutter_ms', 'read_ms'];

    /** @var PDO */
    private $db;

    public function __construct(PDO $db)
    {
        $this->db = $db;
    }

    // ── Pure rules ────────────────────────────────────────────────────────

    /** Every key a record may carry. Anything else refuses the record. */
    public static function allowedKeys(): array
    {
        $keys = ['record_id', 'app_build', 'platform', 'device_class', 'camera_w', 'camera_h', 'analysis_fps',
            'shot_kind', 'would_have_been_earlier_ms', 'false_fire', 'outline_area', 'outline_whole', 'outline_touch',
            'hint_shown', 'snapped_within_5s', 'outcome', 'reader_engine', 'reader_version', 'light_class',
            'surface_class', 'occurred_at_ms', 'torch', 'torch_by', 'device_model', 'press_found', 'press_big', 'since_prev_ms',
            'recorder_overhead_ms'];
        foreach (self::MS_FIELDS as $k) $keys[] = $k;
        foreach (self::BLOCKERS as $b) $keys[] = 'blk_' . $b;
        foreach (self::READER_FIELDS as $f) $keys[] = 'rd_' . $f;
        return $keys;
    }

    /** A whole number inside [$min, $max] (a JSON number only, never a string); null when not. */
    private static function int($v, int $min, int $max): ?int
    {
        if (is_float($v) && is_finite($v) && floor($v) === $v && abs($v) < 1e15) $v = (int)$v;
        if (!is_int($v) || $v < $min || $v > $max) return null;
        return $v;
    }

    /** true/false from a JSON boolean or 0/1; null when it is neither. */
    private static function bool($v): ?int
    {
        if ($v === true || $v === 1) return 1;
        if ($v === false || $v === 0) return 0;
        return null;
    }

    /** A version label: letters, digits and . _ + - only, at most LABEL_MAX characters, else null (never free text). */
    private static function label($v): ?string
    {
        if (!is_string($v) || $v === '' || strlen($v) > self::LABEL_MAX) return null;
        return preg_match('/^[A-Za-z0-9._+-]+$/', $v) ? $v : null;
    }

    /**
     * Checks one record. Returns ['ok' => true, 'row' => [...], 'occurred_at' => 'Y-m-d H:i:s'] or
     * ['ok' => false, 'error' => code]. $nowTs is the server time (unix seconds) used to bound the phone's clock.
     */
    public static function clean($in, int $nowTs): array
    {
        if (!is_array($in)) return ['ok' => false, 'error' => 'not_an_object'];
        $allowed = array_flip(self::allowedKeys());
        foreach ($in as $k => $_) {
            if (!is_string($k) || !isset($allowed[$k])) return ['ok' => false, 'error' => 'unknown_key'];
        }
        $has = static function (string $k) use ($in): bool { return array_key_exists($k, $in) && $in[$k] !== null; };

        $id = $in['record_id'] ?? null;
        if (!is_string($id) || !preg_match('/^[A-Za-z0-9-]{8,40}$/', $id)) return ['ok' => false, 'error' => 'bad_record_id'];

        $row = ['record_id' => $id];

        // Enums: a missing or null value takes the default; a value not in the list refuses the record.
        $enums = [
            'platform'      => [self::PLATFORMS, null],
            'shot_kind'     => [self::SHOT_KINDS, null],
            'device_class'  => [self::DEVICE_CLASSES, 'unknown'],
            'hint_shown'    => [self::HINTS, 'none'],
            'outcome'       => [self::OUTCOMES, 'unknown'],
            'light_class'   => [self::LIGHT_CLASSES, 'unknown'],
            'surface_class' => [self::SURFACE_CLASSES, 'unknown'],
            'torch'         => [self::TORCH, false],
            'torch_by'      => [self::TORCH_BY, false],
        ];
        foreach ($enums as $k => [$list, $default]) {
            if (!$has($k)) {
                if ($default === null) return ['ok' => false, 'error' => 'bad_' . $k];
                $row[$k] = $default === false ? null : $default;   // false = optional, stays NULL when absent
                continue;
            }
            if (!is_string($in[$k]) || !in_array($in[$k], $list, true)) return ['ok' => false, 'error' => 'bad_' . $k];
            $row[$k] = $in[$k];
        }
        foreach (self::READER_FIELDS as $f) {
            $k = 'rd_' . $f;
            if (!$has($k)) { $row[$k] = null; continue; }
            if (!is_string($in[$k]) || !in_array($in[$k], self::READ_RESULTS, true)) return ['ok' => false, 'error' => 'bad_' . $k];
            $row[$k] = $in[$k];
        }

        // Labels.
        foreach (['app_build', 'reader_engine', 'reader_version'] as $k) {
            if (!$has($k) || $in[$k] === '') { $row[$k] = ''; continue; }   // an empty label means not known
            $l = self::label($in[$k]);
            if ($l === null) return ['ok' => false, 'error' => 'bad_' . $k];
            $row[$k] = $l;
        }
        if (strlen($row['app_build']) > 24) return ['ok' => false, 'error' => 'bad_app_build'];
        // A model label such as SM-X110: letters, digits . _ - only, 1 to 24 characters. Not free text, never a name or a device nickname with a space.
        $row['device_model'] = '';
        if ($has('device_model')) {
            if (!is_string($in['device_model']) || !preg_match('/^[A-Za-z0-9._-]{1,24}$/D', $in['device_model'])) return ['ok' => false, 'error' => 'bad_device_model'];
            $row['device_model'] = $in['device_model'];
        }

        // Whole numbers.
        foreach (self::MS_FIELDS as $k) {
            if (!$has($k)) { $row[$k] = null; continue; }
            $n = self::int($in[$k], 0, self::MS_MAX);
            if ($n === null) return ['ok' => false, 'error' => 'bad_' . $k];
            $row[$k] = $n;
        }
        foreach (['since_prev_ms' => 600000, 'recorder_overhead_ms' => 5000] as $k => $max) {
            if (!$has($k)) { $row[$k] = null; continue; }
            $n = self::int($in[$k], 0, $max);
            if ($n === null) return ['ok' => false, 'error' => 'bad_' . $k];
            $row[$k] = $n;
        }
        foreach (['camera_w', 'camera_h'] as $k) {
            if (!$has($k)) { $row[$k] = null; continue; }
            $n = self::int($in[$k], 1, 20000);
            if ($n === null) return ['ok' => false, 'error' => 'bad_' . $k];
            $row[$k] = $n;
        }
        if ($has('would_have_been_earlier_ms')) {
            $n = self::int($in['would_have_been_earlier_ms'], -self::MS_MAX, self::MS_MAX);
            if ($n === null) return ['ok' => false, 'error' => 'bad_would_have_been_earlier_ms'];
            $row['would_have_been_earlier_ms'] = $n;
        } else {
            $row['would_have_been_earlier_ms'] = null;
        }
        foreach (self::BLOCKERS as $b) {
            $k = 'blk_' . $b;
            if (!$has($k)) { $row[$k] = 0; continue; }
            $n = self::int($in[$k], 0, 65535);
            if ($n === null) return ['ok' => false, 'error' => 'bad_' . $k];
            $row[$k] = $n;
        }

        // Decimals: fps to one place, outline area to three.
        foreach (['analysis_fps' => [0.0, 240.0, 1], 'outline_area' => [0.0, 1.0, 3]] as $k => [$lo, $hi, $dp]) {
            if (!$has($k)) { $row[$k] = null; continue; }
            $v = $in[$k];
            if ((!is_int($v) && !is_float($v)) || !is_finite((float)$v) || $v < $lo || $v > $hi) return ['ok' => false, 'error' => 'bad_' . $k];
            $row[$k] = round((float)$v, $dp);
        }

        // Yes/no flags: false_fire defaults to 0, the others stay unknown (null) when absent.
        $row['false_fire'] = 0;
        if ($has('false_fire')) {
            $b = self::bool($in['false_fire']);
            if ($b === null) return ['ok' => false, 'error' => 'bad_false_fire'];
            $row['false_fire'] = $b;
        }
        foreach (['outline_whole', 'outline_touch', 'snapped_within_5s', 'press_found', 'press_big'] as $k) {
            if (!$has($k)) { $row[$k] = null; continue; }
            $b = self::bool($in[$k]);
            if ($b === null) return ['ok' => false, 'error' => 'bad_' . $k];
            $row[$k] = $b;
        }

        // The phone's clock, bounded by the server's: not older than the retention window, not more than a day ahead.
        $ms = self::int($in['occurred_at_ms'] ?? null, 0, 4102444800000);
        if ($ms === null) return ['ok' => false, 'error' => 'bad_occurred_at'];
        $ts = intdiv($ms, 1000);
        if ($ts < $nowTs - self::RETENTION_DAYS * 86400 || $ts > $nowTs + 86400) return ['ok' => false, 'error' => 'bad_occurred_at'];

        return ['ok' => true, 'row' => $row, 'occurred_at' => gmdate('Y-m-d H:i:s', $ts)];
    }

    // ── Store ─────────────────────────────────────────────────────────────

    /**
     * Stores a batch of records for one user. $now is 'Y-m-d H:i:s' (UTC).
     *
     * Result: ['ok' => false, 'error' => code, 'http' => 400] for a bad batch (not a list, empty, over BATCH_MAX), else
     * ['ok' => true, 'http' => 200|429, 'results' => [['record_id' => id|null, 'status' => ..., 'error'? => code], ...]]
     * in the same order as the input. Status is one of:
     *   stored        new record stored
     *   updated       an update item filled at least one still-empty field of an existing row
     *   duplicate     already stored (a resend), or an update with nothing left to fill: counts as success
     *   rejected      the record can never be stored (error says why): the app drops it, resending would only repeat this.
     *                 The one exception: an update with error not_found may be resent later (its row may not have arrived yet)
     *   rate_limited  over RATE_PER_HOUR new records, or UPDATE_RATE_PER_HOUR update items, for this user: the app keeps it and sends it later (http is 429)
     */
    public function submitBatch(string $business, int $userId, $records, string $now): array
    {
        if (!is_array($records) || $records === [] || array_keys($records) !== range(0, count($records) - 1)) {
            return ['ok' => false, 'error' => 'records_required', 'http' => 400];
        }
        if (count($records) > self::BATCH_MAX) return ['ok' => false, 'error' => 'too_many_records', 'http' => 400];

        $nowTs = (int)strtotime($now . ' UTC');
        $lock = $this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'snap_cases_u' . $userId : '';
        if ($lock !== '') {
            $g = $this->db->prepare('SELECT GET_LOCK(?, 5)');
            $g->execute([$lock]);
            if ((int)$g->fetchColumn() !== 1) return ['ok' => false, 'error' => 'busy', 'http' => 429];
        }
        try {
            $since = gmdate('Y-m-d H:i:s', $nowTs - 3600);
            $st = $this->db->prepare('SELECT COUNT(*) FROM snap_cases WHERE user_id = ? AND received_at > ?');
            $st->execute([$userId, $since]);
            $used = (int)$st->fetchColumn();

            $results = [];
            $limited = false;
            $seen = [];
            $updUsed = null;      // update items this user already sent this hour (loaded on the first update item)
            $updPending = 0;
            foreach ($records as $rec) {
                if (is_array($rec) && array_key_exists('update_of', $rec)) {
                    if ($updUsed === null) $updUsed = $this->updatesUsed($userId, $nowTs);
                    $uid = (is_string($rec['update_of']) && preg_match('/^[A-Za-z0-9-]{8,40}$/D', $rec['update_of'])) ? $rec['update_of'] : null;
                    if ($updUsed >= self::UPDATE_RATE_PER_HOUR) {
                        $limited = true;
                        $results[] = ['record_id' => $uid, 'status' => 'rate_limited'];
                        continue;
                    }
                    $updUsed++;
                    $updPending++;
                    $results[] = $this->applyUpdate($business, $userId, $rec, $nowTs);
                    continue;
                }
                $c = self::clean($rec, $nowTs);
                $id = (is_array($rec) && isset($rec['record_id']) && is_string($rec['record_id'])) ? mb_substr($rec['record_id'], 0, 40) : null;
                if (!$c['ok']) {
                    $results[] = ['record_id' => $c['error'] === 'bad_record_id' ? null : $id, 'status' => 'rejected', 'error' => $c['error']];
                    continue;
                }
                $rid = $c['row']['record_id'];
                if (isset($seen[$rid]) || $this->exists($rid)) {
                    $results[] = ['record_id' => $rid, 'status' => 'duplicate'];
                    continue;
                }
                if ($used >= self::RATE_PER_HOUR) {
                    $limited = true;
                    $results[] = ['record_id' => $rid, 'status' => 'rate_limited'];
                    continue;
                }
                $dup = $this->insert($c['row'], $c['occurred_at'], $business, $userId, $now);
                $seen[$rid] = true;
                if (!$dup) $used++;
                $results[] = ['record_id' => $rid, 'status' => $dup ? 'duplicate' : 'stored'];
            }
            if ($updPending > 0) $this->addUpdates($userId, $nowTs, $updPending);
            return ['ok' => true, 'http' => $limited ? 429 : 200, 'results' => $results];
        } finally {
            if ($lock !== '') { $r = $this->db->prepare('SELECT RELEASE_LOCK(?)'); $r->execute([$lock]); }
        }
    }

    /** Update items this user sent in the current hour bucket. */
    private function updatesUsed(int $userId, int $nowTs): int
    {
        $st = $this->db->prepare('SELECT n FROM snap_case_update_log WHERE user_id = ? AND hour_start = ?');
        $st->execute([$userId, gmdate('Y-m-d H:00:00', $nowTs)]);
        $n = $st->fetchColumn();
        return $n === false ? 0 : (int)$n;
    }

    private function addUpdates(int $userId, int $nowTs, int $n): void
    {
        $hour = gmdate('Y-m-d H:00:00', $nowTs);
        $u = $this->db->prepare('UPDATE snap_case_update_log SET n = n + ? WHERE user_id = ? AND hour_start = ?');
        $u->execute([$n, $userId, $hour]);
        if ($u->rowCount() === 0) {   // under the per-user lock, so no second writer inserts the same bucket
            $this->db->prepare('INSERT INTO snap_case_update_log (user_id, hour_start, n) VALUES (?, ?, ?)')->execute([$userId, $hour, $n]);
        }
    }

    /**
     * An UPDATE item {"update_of": record_id, ...UPDATE_KEYS}: fills fields of the same user's and business's existing
     * row, each only while it is still empty (NULL, 'unknown', 'none' or ''), so a replay changes nothing and nothing is
     * overwritten. Status: updated (something was filled), duplicate (nothing left to fill), or rejected with error
     * not_found (no such row for this user: also another user's row, said the same way; the app may resend it later,
     * for instance when the update arrives before its row) or a bad_* / unknown_key error (never retry).
     */
    private function applyUpdate(string $business, int $userId, array $in, int $nowTs): array
    {
        $id = $in['update_of'];
        $rid = (is_string($id) && preg_match('/^[A-Za-z0-9-]{8,40}$/D', $id)) ? $id : null;
        if ($rid === null) return ['record_id' => null, 'status' => 'rejected', 'error' => 'bad_record_id'];
        $fields = $in;
        unset($fields['update_of']);
        foreach ($fields as $k => $_) {
            if (!is_string($k) || !in_array($k, self::UPDATE_KEYS, true)) return ['record_id' => $rid, 'status' => 'rejected', 'error' => 'unknown_key'];
        }
        // The same checks as a new record: borrow them with stand-ins for the required keys, then keep only what was sent.
        $c = self::clean($fields + ['record_id' => $rid, 'platform' => 'android', 'shot_kind' => 'shutter', 'occurred_at_ms' => $nowTs * 1000], $nowTs);
        if (!$c['ok']) return ['record_id' => $rid, 'status' => 'rejected', 'error' => $c['error']];

        $st = $this->db->prepare('SELECT 1 FROM snap_cases WHERE record_id = ? AND user_id = ? AND business = ? LIMIT 1');
        $st->execute([$rid, $userId, self::label($business) ?? '']);
        if ($st->fetchColumn() === false) return ['record_id' => $rid, 'status' => 'rejected', 'error' => 'not_found'];

        $empty = ['outcome' => "outcome = 'unknown'", 'hint_shown' => "hint_shown = 'none'", 'reader_engine' => "reader_engine = ''",
            'reader_version' => "reader_version = ''"];
        $filled = 0;
        foreach (self::UPDATE_KEYS as $k) {
            if (!array_key_exists($k, $fields) || $fields[$k] === null) continue;
            $v = $c['row'][$k];
            if ($v === null || $v === 'unknown' || $v === 'none' || $v === '') continue;   // nothing to fill in
            $cond = $empty[$k] ?? ($k . ' IS NULL');
            $u = $this->db->prepare('UPDATE snap_cases SET ' . $k . ' = ? WHERE record_id = ? AND user_id = ? AND business = ? AND ' . $cond);
            $u->execute([$v, $rid, $userId, self::label($business) ?? '']);
            $filled += $u->rowCount();
        }
        return ['record_id' => $rid, 'status' => $filled > 0 ? 'updated' : 'duplicate'];
    }

    /** Inserts one cleaned record. Returns true when it was already there (a race between two resends). */
    private function insert(array $row, string $occurredAt, string $business, int $userId, string $now): bool
    {
        $cols = ['record_id', 'business', 'user_id', 'app_build', 'platform', 'device_class', 'camera_w', 'camera_h', 'analysis_fps',
            'find_ms_median', 'analysis_ms_median', 'first_outline_to_shot_ms', 'longest_no_outline_ms'];
        foreach (self::BLOCKERS as $b) $cols[] = 'blk_' . $b;
        $cols = array_merge($cols, ['shot_kind', 'gate_would_shoot_ms', 'shutter_ms', 'would_have_been_earlier_ms', 'false_fire',
            'outline_area', 'outline_whole', 'outline_touch', 'hint_shown', 'snapped_within_5s', 'outcome',
            'torch', 'torch_by', 'device_model', 'press_found', 'press_big', 'since_prev_ms', 'recorder_overhead_ms']);
        foreach (self::READER_FIELDS as $f) $cols[] = 'rd_' . $f;
        $cols = array_merge($cols, ['reader_engine', 'reader_version', 'read_ms', 'light_class', 'surface_class']);

        $row['business'] = self::label($business) ?? '';   // the server's own tenant key, never from the request; a label or empty
        $row['user_id'] = $userId;
        $args = [];
        foreach ($cols as $c) $args[] = $row[$c];
        $args[] = $occurredAt;
        $args[] = $now;
        $sql = 'INSERT INTO snap_cases (' . implode(', ', $cols) . ', occurred_at, received_at) VALUES ('
             . implode(', ', array_fill(0, count($cols) + 2, '?')) . ')';
        try {
            $this->db->prepare($sql)->execute($args);
        } catch (PDOException $e) {
            // Two resends racing: the unique key on record_id makes the second one a duplicate, not an error.
            if ((string)$e->getCode() === '23000' && $this->exists($row['record_id'])) return true;
            throw $e;
        }
        return false;
    }

    private function exists(string $recordId): bool
    {
        $st = $this->db->prepare('SELECT 1 FROM snap_cases WHERE record_id = ? LIMIT 1');
        $st->execute([$recordId]);
        return $st->fetchColumn() !== false;
    }

    // ── Retention ─────────────────────────────────────────────────────────

    /** Deletes rows received more than RETENTION_DAYS ago, in chunks. Returns the number deleted. */
    public function purge(string $now, int $days = self::RETENTION_DAYS): int
    {
        $cut = gmdate('Y-m-d H:i:s', (int)strtotime($now . ' UTC') - max(1, $days) * 86400);
        $total = 0;
        $pick = 'SELECT id FROM snap_cases WHERE received_at < ? ORDER BY id LIMIT ' . self::PURGE_CHUNK;
        for ($i = 0; $i < 200; $i++) {   // a runaway guard: at most 1,000,000 rows per run
            $st = $this->db->prepare($pick);
            $st->execute([$cut]);
            $ids = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
            if (!$ids) break;
            $this->db->prepare('DELETE FROM snap_cases WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')')->execute($ids);
            $total += count($ids);
            if (count($ids) < self::PURGE_CHUNK) break;
        }
        $this->db->prepare('DELETE FROM snap_case_update_log WHERE hour_start < ?')->execute([gmdate('Y-m-d H:i:s', (int)strtotime($now . ' UTC') - 2 * 86400)]);
        return $total;
    }

    // ── Read ──────────────────────────────────────────────────────────────

    /** @return array{total:int,last_received:?string} */
    public function overview(): array
    {
        $r = $this->db->query('SELECT COUNT(*) AS n, MAX(received_at) AS last FROM snap_cases')->fetch(PDO::FETCH_ASSOC);
        return ['total' => (int)($r['n'] ?? 0), 'last_received' => isset($r['last']) && $r['last'] !== null ? (string)$r['last'] : null];
    }

    /** Median of a list of numbers; null for an empty list. */
    public static function median(array $v): ?float
    {
        $v = array_values(array_filter($v, static function ($x) { return $x !== null; }));
        $n = count($v);
        if ($n === 0) return null;
        sort($v);
        $m = intdiv($n, 2);
        return $n % 2 ? (float)$v[$m] : ((float)$v[$m - 1] + (float)$v[$m]) / 2;
    }

    /** Median of values given as value => how many times; null when there are none. */
    public static function medianOfCounts(array $counts): ?float
    {
        $n = array_sum($counts);
        if ($n === 0) return null;
        ksort($counts);
        $lo = intdiv($n - 1, 2);
        $hi = intdiv($n, 2);
        $seen = 0; $a = null; $b = null;
        foreach ($counts as $v => $c) {
            $seen += $c;
            if ($a === null && $seen > $lo) $a = $v;
            if ($b === null && $seen > $hi) { $b = $v; break; }
        }
        return ((float)$a + (float)$b) / 2;
    }

    private static function emptyAcc(): array
    {
        $a = ['n' => 0, 'gate' => 0, 'known' => 0, 'retake' => 0, 'ff' => 0, 'shot' => [], 'earlier' => [], 'rd' => [], 'blk' => []];
        foreach (self::READER_FIELDS as $f) $a['rd'][$f] = ['read_accepted' => 0, 'edited' => 0, 'empty' => 0, 'added' => 0];
        foreach (self::BLOCKERS as $b) $a['blk'][$b] = 0;   // snaps in which this blocker was seen at least once
        return $a;
    }

    private static function bin(int $ms): int
    {
        return (int)(round($ms / self::BIN_MS) * self::BIN_MS);
    }

    /**
     * The raw, MERGEABLE counts behind summary(): per condition value (and '_all') counts and time counts to the nearest
     * 0.1 s, no row and no user. Two businesses' results merge with mergeAcc() and finish() reads them. Newest
     * SUMMARY_ROW_CAP rows only.
     *
     * @return array<string,array<string,mixed>>
     */
    public function collect(string $groupBy = 'surface_class', string $since = ''): array
    {
        if (!in_array($groupBy, self::GROUPS, true)) $groupBy = 'surface_class';
        $cols = [$groupBy . ' AS grp', 'shot_kind', 'gate_would_shoot_ms', 'first_outline_to_shot_ms', 'would_have_been_earlier_ms', 'false_fire', 'outcome'];
        foreach (self::READER_FIELDS as $f) $cols[] = 'rd_' . $f;
        foreach (self::BLOCKERS as $b) $cols[] = 'blk_' . $b;
        $sql = 'SELECT ' . implode(', ', $cols) . ' FROM snap_cases' . ($since !== '' ? ' WHERE received_at >= ?' : '')
             . ' ORDER BY id DESC LIMIT ' . self::SUMMARY_ROW_CAP;
        $st = $this->db->prepare($sql);
        $st->execute($since !== '' ? [$since] : []);

        $acc = [];
        $add = function (string $key, array $r) use (&$acc): void {
            if (!isset($acc[$key])) $acc[$key] = self::emptyAcc();
            $a = &$acc[$key];
            $a['n']++;
            if ($r['shot_kind'] === 'auto' || $r['gate_would_shoot_ms'] !== null) $a['gate']++;
            if ($r['first_outline_to_shot_ms'] !== null) { $k = self::bin((int)$r['first_outline_to_shot_ms']); $a['shot'][$k] = ($a['shot'][$k] ?? 0) + 1; }
            if ($r['would_have_been_earlier_ms'] !== null) { $k = self::bin((int)$r['would_have_been_earlier_ms']); $a['earlier'][$k] = ($a['earlier'][$k] ?? 0) + 1; }
            if ($r['outcome'] !== 'unknown') { $a['known']++; if ($r['outcome'] === 'retaken_10s') $a['retake']++; }
            if ((int)$r['false_fire'] === 1) $a['ff']++;
            foreach (self::READER_FIELDS as $f) {
                $v = $r['rd_' . $f];
                if ($v !== null && isset($a['rd'][$f][$v])) $a['rd'][$f][$v]++;
            }
            foreach (self::BLOCKERS as $b) if ((int)$r['blk_' . $b] > 0) $a['blk'][$b]++;
        };
        while ($r = $st->fetch(PDO::FETCH_ASSOC)) {
            $add((string)$r['grp'], $r);
            $add('_all', $r);
        }
        return $acc;
    }

    /** Adds the counts of $b to $a (both from collect()). */
    public static function mergeAcc(array $a, array $b): array
    {
        foreach (['n', 'gate', 'known', 'retake', 'ff'] as $k) $a[$k] += $b[$k];
        foreach (['shot', 'earlier'] as $k) foreach ($b[$k] as $bin => $c) $a[$k][$bin] = ($a[$k][$bin] ?? 0) + $c;
        foreach (self::READER_FIELDS as $f) foreach ($b['rd'][$f] as $res => $c) $a['rd'][$f][$res] += $c;
        foreach (self::BLOCKERS as $x) $a['blk'][$x] += $b['blk'][$x];
        return $a;
    }

    /**
     * Turns collected counts into the numbers a person reads, each WITH its sample size. One entry per condition value,
     * biggest first, with the pooled row under key '_all' first. Each entry:
     *   n                      snaps in the group
     *   gate_rate              share of snaps where the gate fired or would have fired (auto or shadow)
     *   median_to_shot_ms      median time from first outline to shot, to the nearest 0.1 s (n_to_shot snaps)
     *   median_earlier_ms      median of "gate would have been this much earlier than the person" (n_earlier snaps; negative = person first)
     *   retake_rate            retaken within 10 s, of the snaps whose outcome is known (n_outcome)
     *   false_fire_rate        share of snaps with a gate fire and no shutter within 3 s
     *   blockers[name]         ['snaps' => snaps where it was seen, 'rate' => share of the group's snaps]
     *   reader[field]          ['n' => reads, 'accepted'|'edited'|'empty'|'added' => counts, 'accept_rate' => 0..1|null]
     *   small                  true when n is under SMALL_SAMPLE: show the rate, do not read it as a trend
     * A rate with no snaps behind it is null, never 0.
     *
     * @param array<string,array<string,mixed>> $accs
     * @return array<string,array<string,mixed>>
     */
    public static function finish(array $accs): array
    {
        $out = [];
        foreach ($accs as $key => $a) {
            $reader = [];
            foreach (self::READER_FIELDS as $f) {
                $c = $a['rd'][$f];
                $n = $c['read_accepted'] + $c['edited'] + $c['empty'] + $c['added'];
                $reader[$f] = ['n' => $n, 'accepted' => $c['read_accepted'], 'edited' => $c['edited'], 'empty' => $c['empty'], 'added' => $c['added'],
                    'accept_rate' => $n > 0 ? $c['read_accepted'] / (float)$n : null];
            }
            $blockers = [];
            foreach (self::BLOCKERS as $b) $blockers[$b] = ['snaps' => $a['blk'][$b], 'rate' => $a['n'] > 0 ? $a['blk'][$b] / (float)$a['n'] : null];
            $out[$key] = [
                'n' => $a['n'],
                'gate_n' => $a['gate'],
                'gate_rate' => $a['n'] > 0 ? $a['gate'] / (float)$a['n'] : null,
                'n_to_shot' => array_sum($a['shot']),
                'median_to_shot_ms' => self::medianOfCounts($a['shot']),
                'n_earlier' => array_sum($a['earlier']),
                'median_earlier_ms' => self::medianOfCounts($a['earlier']),
                'n_outcome' => $a['known'],
                'retake_rate' => $a['known'] > 0 ? $a['retake'] / (float)$a['known'] : null,
                'false_fire_n' => $a['ff'],
                'false_fire_rate' => $a['n'] > 0 ? $a['ff'] / (float)$a['n'] : null,
                'blockers' => $blockers,
                'reader' => $reader,
                'small' => $a['n'] < self::SMALL_SAMPLE,
            ];
        }
        uksort($out, static function ($x, $y) use ($out) {
            if ($x === '_all') return -1;
            if ($y === '_all') return 1;
            return $out[$y]['n'] <=> $out[$x]['n'] ?: strcmp($x, $y);
        });
        return $out;
    }

    /** Per-condition numbers for this business: finish(collect()). */
    public function summary(string $groupBy = 'surface_class', string $since = ''): array
    {
        return self::finish($this->collect($groupBy, $since));
    }

    /**
     * POOLED numbers across businesses, built only from each business's own aggregate counts: nothing is copied between
     * databases, and no row, user id or text is ever read. $open is called with a business key and returns that
     * business's PDO (the page passes Database::forBusiness); a business that cannot be opened or has no snap_cases table
     * is counted in 'skipped'. A business with fewer than SMALL_BUSINESS snaps in the period is folded into 'other' (all
     * small businesses together are one contributor, and their total is shown only when there are two or more); a condition
     * with fewer than two contributors is left out; the counts of small businesses are still in the pooled cells.
     *
     * @param string[] $keys business keys
     * @return array{stats:array,by_business:array,other:array{businesses:int,n:?int},skipped:int,businesses:int}
     */
    public static function pool(array $keys, callable $open, string $groupBy = 'surface_class', string $since = ''): array
    {
        $merged = []; $cells = []; $by = []; $contributors = []; $other = ['businesses' => 0, 'n' => 0]; $skipped = 0; $used = 0;
        foreach ($keys as $key) {
            try {
                $acc = (new self($open($key)))->collect($groupBy, $since);
            } catch (Throwable $e) {
                $skipped++;
                continue;
            }
            $n = $acc['_all']['n'] ?? 0;
            if ($n === 0) continue;
            $used++;
            // All the small businesses count as ONE contributor ('_other'), so a cell never rests on a single small business.
            $who = $n < self::SMALL_BUSINESS ? '_other' : (string)$key;
            if ($who === '_other') { $other['businesses']++; $other['n'] += $n; }
            else $by[] = ['business' => (string)$key, 'n' => $n];
            $contributors[$who] = true;
            foreach ($acc as $cond => $a) {
                $merged[$cond] = isset($merged[$cond]) ? self::mergeAcc($merged[$cond], $a) : $a;
                $cells[$cond][$who] = true;
            }
        }
        // A condition that only one contributor has data for would show that business's own numbers: leave it out
        // (still in '_all'). With a single contributor overall there is nothing to hide, so nothing is left out.
        if (count($contributors) >= 2) {
            foreach ($merged as $cond => $_) if ($cond !== '_all' && count($cells[$cond]) < 2) unset($merged[$cond]);
        }
        if ($other['businesses'] < 2) $other['n'] = null;   // one small business would be shown with its exact count
        $stats = self::finish($merged);
        foreach ($stats as $cond => &$st) $st['businesses'] = count($cells[$cond] ?? []);
        unset($st);
        usort($by, static function ($x, $y) { return $y['n'] <=> $x['n'] ?: strcmp($x['business'], $y['business']); });
        return ['stats' => $stats, 'by_business' => $by, 'other' => $other, 'skipped' => $skipped, 'businesses' => $used];
    }
}
