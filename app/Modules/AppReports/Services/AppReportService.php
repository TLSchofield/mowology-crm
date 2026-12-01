<?php
declare(strict_types=1);

/**
 * AppReportService — problem and crash reports a person sends from inside the app (phase 1, server side).
 *
 * One place for: checking and scrubbing a report (clean), storing it once per client report id with a per-user
 * rate limit (submit), and reading it back grouped for triage without personal data (digest, textDigest,
 * jsonDigest). The endpoint (public/api/reports/submit.php), the CLI (scripts/reports-digest.php) and the CRM
 * page (public/crm/problem-reports_appstack.php) only call this.
 *
 * Rules:
 *   - Report text is UNTRUSTED DATA. It is stored as text, never executed, never followed as an instruction, and
 *     escaped by every reader (h() on the page, control characters stripped in the CLI).
 *   - Scrubbing is a pattern pass (emails, phone numbers, JWTs, Bearer values, long token-looking strings, URL
 *     query strings). It cannot find a client name typed into the free note, so the note is capped, hidden by
 *     default in every reader, and the app must tell the person not to type client names.
 *   - Idempotent by the app's report id (the app queues offline and resends). A resend is success, not counted.
 *   - Rate limit: RATE_PER_HOUR new reports per user per hour, counted from this table (no extra table).
 *
 * No namespace / no autoloader in production: require_once and `new`. PHP 7.4-safe. Tests: tests/Unit/AppReports/.
 */
class AppReportService
{
    public const PLATFORMS = ['android', 'ios'];
    public const KINDS = ['crash', 'problem'];
    public const STATUSES = ['new', 'triaged', 'fixed', 'dismissed'];

    public const NOTE_MAX = 2000;
    public const BREADCRUMB_LINES = 40;
    public const BREADCRUMBS_MAX = 8192;
    public const STACK_MAX = 16384;
    public const RATE_PER_HOUR = 20;
    public const FRAMES_FOR_HASH = 5;

    /** @var PDO */
    private $db;

    public function __construct(PDO $db)
    {
        $this->db = $db;
    }

    // ── Pure rules ────────────────────────────────────────────────────────

    /**
     * Control and invisible format characters out (newline and tab stay): C0, DEL, C1 (a terminal reads U+009B as CSI)
     * and zero-width or bidi characters that would hide an email or token from the scrub patterns. Invalid UTF-8 dropped;
     * full-width forms folded to plain ones when the intl extension is there.
     */
    public static function plain(string $s): string
    {
        $s = (string)@iconv('UTF-8', 'UTF-8//IGNORE', $s);
        if (class_exists('Normalizer')) {
            $n = Normalizer::normalize($s, Normalizer::FORM_KC);
            if (is_string($n)) $s = $n;
        }
        return (string)preg_replace('/(?![\n\t])[\p{Cc}\p{Cf}]/u', '', $s);
    }

    /** A version or build label: letters, digits and . _ + - only, else empty (never free text). */
    public static function label($v, int $max = 24): string
    {
        $t = trim(self::plain((string)$v));
        return ($t !== '' && strlen($t) <= $max && preg_match('/^[A-Za-z0-9._+-]+$/', $t)) ? $t : '';
    }

    /** A screen id: letters, digits, space and . _ / - only (the app sends a route or screen id, not a title with a name in it). */
    public static function screenId($v): string
    {
        $t = trim(self::plain((string)$v));
        return ($t !== '' && strlen($t) <= 80 && preg_match('/^[A-Za-z0-9._\/ -]+$/', $t)) ? $t : '';
    }

    /** Cuts to at most $max bytes without splitting a UTF-8 character. */
    public static function cutBytes(string $s, int $max): string
    {
        if (strlen($s) <= $max) return $s;
        $s = substr($s, 0, $max);
        return (string)@iconv('UTF-8', 'UTF-8//IGNORE', $s);
    }

    /** Takes out anything that looks like an email, phone number, token or JWT. */
    public static function scrub(string $s): string
    {
        $s = (string)preg_replace('/eyJ[A-Za-z0-9_-]{5,}\.[A-Za-z0-9_-]{5,}\.[A-Za-z0-9_-]*/', '[token]', $s);
        $s = (string)preg_replace('/\b(Bearer|Basic)\s+[A-Za-z0-9._~+\/=-]{8,}/i', '$1 [token]', $s);
        $s = (string)preg_replace('/[A-Za-z0-9._%+-]+@[A-Za-z0-9-]+(\.[A-Za-z0-9-]+)+/', '[email]', $s);
        // Query strings can carry tokens and ids: keep the path, drop the rest.
        $s = (string)preg_replace('/(https?:\/\/[^\s?#"\']+)\?[^\s"\']*/i', '$1?[query]', $s);
        // Phone numbers: 10 digits with the usual separators, optional country code.
        $s = (string)preg_replace('/(?<![\w.])(?:\+?\d{1,2}[\s.-]?)?\(?\d{3}\)?[\s.-]?\d{3}[\s.-]?\d{4}(?![\w])/', '[phone]', $s);
        // Long token-looking strings: 24+ characters with both letters and digits, or 32+ hex.
        $s = (string)preg_replace_callback('/[A-Za-z0-9_\-+\/=]{24,}/', static function (array $m): string {
            $t = $m[0];
            $hex = strlen($t) >= 32 && ctype_xdigit($t);
            $mixed = preg_match('/[A-Za-z]/', $t) === 1 && preg_match('/\d/', $t) === 1;
            return ($hex || $mixed) ? '[token]' : $t;
        }, $s);
        return $s;
    }

    /** Text field: plain, scrubbed, cut. */
    private static function text(string $s, int $maxBytes): string
    {
        return self::cutBytes(self::scrub(self::plain($s)), $maxBytes);
    }

    /** The last BREADCRUMB_LINES lines (an array of strings or one string), scrubbed, at most BREADCRUMBS_MAX bytes. */
    public static function breadcrumbs($raw): string
    {
        $lines = is_array($raw) ? array_map('strval', array_filter($raw, 'is_scalar')) : preg_split('/\R/', (string)$raw);
        $lines = array_values(array_filter(array_map('trim', (array)$lines), static function ($l) { return $l !== ''; }));
        $lines = array_slice($lines, -self::BREADCRUMB_LINES);
        $out = self::scrub(self::plain(implode("\n", $lines)));
        // Keep the END (the newest lines) when over the cap.
        if (strlen($out) > self::BREADCRUMBS_MAX) {
            $out = (string)@iconv('UTF-8', 'UTF-8//IGNORE', substr($out, -self::BREADCRUMBS_MAX));
        }
        return $out;
    }

    /** First frames of a stack, without line numbers, addresses or lambda counters, so the same fault hashes the same across builds. */
    public static function topFrames(string $stack, int $n = self::FRAMES_FOR_HASH): array
    {
        $frames = [];
        foreach (preg_split('/\R/', $stack) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || !preg_match('/[A-Za-z_]/', $line)) continue;
            $line = (string)preg_replace('/0x[0-9a-fA-F]+/', '', $line);
            $line = (string)preg_replace('/:\d+(:\d+)?/', '', $line);
            $line = (string)preg_replace('/\$\$Lambda\$\d+|\$\d+/', '', $line);
            $line = (string)preg_replace('/^\s*(at\s+|\d+\s+)/', '', $line);   // "at Foo.bar" / iOS "3   Module"
            $line = trim((string)preg_replace('/\s+/', ' ', $line));
            if ($line === '') continue;
            $frames[] = mb_substr($line, 0, 200);
            if (count($frames) >= $n) break;
        }
        return $frames;
    }

    public static function dedupeHash(string $kind, string $platform, string $screen, string $stack): string
    {
        $frames = self::topFrames($stack);
        $key = $frames ? implode("\n", $frames) : 'screen:' . strtolower(trim($screen));
        return sha1($kind . '|' . $platform . '|' . $key);
    }

    /**
     * Checks and scrubs one report. Returns ['ok' => true, 'row' => [...]] or ['ok' => false, 'error' => code].
     * Never trusts a field: unknown platform or kind is refused, lengths are capped, text is scrubbed.
     */
    public static function clean(array $in): array
    {
        $id = trim((string)($in['report_id'] ?? ''));
        if (!preg_match('/^[A-Za-z0-9-]{8,40}$/', $id)) return ['ok' => false, 'error' => 'bad_report_id'];
        $platform = strtolower(trim((string)($in['platform'] ?? '')));
        if (!in_array($platform, self::PLATFORMS, true)) return ['ok' => false, 'error' => 'bad_platform'];
        $kind = strtolower(trim((string)($in['kind'] ?? '')));
        if (!in_array($kind, self::KINDS, true)) return ['ok' => false, 'error' => 'bad_kind'];

        $note = mb_substr(trim(self::scrub(self::plain((string)($in['note'] ?? '')))), 0, self::NOTE_MAX);
        $stack = self::text((string)($in['stack'] ?? ''), self::STACK_MAX);
        $screen = self::screenId($in['screen'] ?? '');
        if ($note === '' && $stack === '' && $kind === 'problem') return ['ok' => false, 'error' => 'empty_report'];

        $short = static function ($v, int $max): string {
            return mb_substr(trim(self::plain((string)$v)), 0, $max);
        };
        return ['ok' => true, 'row' => [
            'report_id'    => $id,
            'platform'     => $platform,
            'kind'         => $kind,
            'app_version'  => self::label($in['app_version'] ?? ''),
            'build'        => self::label($in['build'] ?? ''),
            'screen'       => $screen,
            'note'         => $note,
            'breadcrumbs'  => self::breadcrumbs($in['breadcrumbs'] ?? ''),
            'stack'        => $stack,
            'device_model' => mb_substr(self::scrub($short($in['device_model'] ?? '', 64)), 0, 64),
            'os_version'   => self::label($in['os_version'] ?? '', 32) ?: mb_substr(self::scrub($short($in['os_version'] ?? '', 32)), 0, 32),
            'dedupe_hash'  => self::dedupeHash($kind, $platform, $screen, $stack),
        ]];
    }

    // ── Store ─────────────────────────────────────────────────────────────

    /**
     * Stores one report. $now is 'Y-m-d H:i:s' (UTC). Result: ['ok' => true, 'duplicate' => bool] or
     * ['ok' => false, 'error' => code, 'http' => 400|429]. A resend of a stored report id is ok + duplicate and is
     * never counted against the limit.
     */
    public function submit(string $business, int $userId, array $input, string $now): array
    {
        $c = self::clean($input);
        if (!$c['ok']) return ['ok' => false, 'error' => $c['error'], 'http' => 400];
        $row = $c['row'];

        if ($this->exists($row['report_id'])) return ['ok' => true, 'duplicate' => true];

        // Count and insert under one per-user lock, so concurrent requests cannot all see "19" and all insert.
        $lock = $this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'app_reports_u' . $userId : '';
        if ($lock !== '') {
            $g = $this->db->prepare('SELECT GET_LOCK(?, 5)');
            $g->execute([$lock]);
            if ((int)$g->fetchColumn() !== 1) return ['ok' => false, 'error' => 'busy', 'http' => 429];
        }
        try {
            return $this->insertUnderLimit($row, $business, $userId, $now);
        } finally {
            if ($lock !== '') { $r = $this->db->prepare('SELECT RELEASE_LOCK(?)'); $r->execute([$lock]); }
        }
    }

    private function insertUnderLimit(array $row, string $business, int $userId, string $now): array
    {
        if ($this->exists($row['report_id'])) return ['ok' => true, 'duplicate' => true];
        $since = gmdate('Y-m-d H:i:s', strtotime($now . ' UTC') - 3600);
        $st = $this->db->prepare('SELECT COUNT(*) FROM app_reports WHERE user_id = ? AND created_at > ?');
        $st->execute([$userId, $since]);
        if ((int)$st->fetchColumn() >= self::RATE_PER_HOUR) return ['ok' => false, 'error' => 'rate_limited', 'http' => 429];

        try {
            $this->db->prepare(
                'INSERT INTO app_reports (report_id, business, user_id, platform, app_version, build, screen, kind, note,
                    breadcrumbs, stack, device_model, os_version, status, dedupe_hash, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, \'new\', ?, ?)'
            )->execute([
                $row['report_id'], mb_substr($business, 0, 64), $userId, $row['platform'], $row['app_version'], $row['build'],
                $row['screen'], $row['kind'], $row['note'], $row['breadcrumbs'], $row['stack'], $row['device_model'],
                $row['os_version'], $row['dedupe_hash'], $now,
            ]);
        } catch (PDOException $e) {
            // Two resends racing: the unique key on report_id makes the second one a duplicate, not an error.
            if ((string)$e->getCode() === '23000' && $this->exists($row['report_id'])) return ['ok' => true, 'duplicate' => true];
            throw $e;
        }
        return ['ok' => true, 'duplicate' => false];
    }

    private function exists(string $reportId): bool
    {
        $st = $this->db->prepare('SELECT 1 FROM app_reports WHERE report_id = ? LIMIT 1');
        $st->execute([$reportId]);
        return $st->fetchColumn() !== false;
    }

    // ── Read (triage) ─────────────────────────────────────────────────────

    /** @return array<string,int> report count per status (every status present) */
    public function statusCounts(): array
    {
        $out = array_fill_keys(self::STATUSES, 0);
        foreach ($this->db->query('SELECT status, COUNT(*) AS n FROM app_reports GROUP BY status')->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (isset($out[$r['status']])) $out[$r['status']] = (int)$r['n'];
        }
        return $out;
    }

    /** Time of the newest report (UTC string) or null when there has never been one. */
    public function lastReceived(): ?string
    {
        $v = $this->db->query('SELECT MAX(created_at) FROM app_reports')->fetchColumn();
        return ($v === false || $v === null) ? null : (string)$v;
    }

    /**
     * Reports grouped by dedupe hash, newest group first. No user id and no device identity ever; the note only
     * when $withNotes. Filters: status (one of STATUSES or ''), platform ('' = both), since ('Y-m-d H:i:s' or '').
     *
     * @return array<int,array<string,mixed>>
     */
    public function digest(string $status = 'new', string $platform = '', string $since = '', int $limit = 50, bool $withNotes = false): array
    {
        $where = ['1 = 1'];
        $args = [];
        if (in_array($status, self::STATUSES, true)) { $where[] = 'status = ?'; $args[] = $status; }
        if (in_array($platform, self::PLATFORMS, true)) { $where[] = 'platform = ?'; $args[] = $platform; }
        if ($since !== '') { $where[] = 'created_at >= ?'; $args[] = $since; }
        $limit = max(1, min(500, $limit));

        $sql = 'SELECT dedupe_hash, COUNT(*) AS n, COUNT(DISTINCT user_id) AS people, MIN(created_at) AS first_seen,
                       MAX(created_at) AS last_seen, MAX(id) AS last_id, MIN(kind) AS kind, MIN(platform) AS platform,
                       MIN(screen) AS screen, GROUP_CONCAT(DISTINCT build) AS builds
                FROM app_reports WHERE ' . implode(' AND ', $where) . '
                GROUP BY dedupe_hash ORDER BY MAX(created_at) DESC, MAX(id) DESC LIMIT ' . $limit;
        $st = $this->db->prepare($sql);
        $st->execute($args);
        $groups = $st->fetchAll(PDO::FETCH_ASSOC);

        $latest = $this->db->prepare('SELECT stack, note, app_version FROM app_reports WHERE id = ?');
        $out = [];
        foreach ($groups as $g) {
            $latest->execute([(int)$g['last_id']]);
            $l = $latest->fetch(PDO::FETCH_ASSOC) ?: ['stack' => '', 'note' => '', 'app_version' => ''];
            $item = [
                'hash'         => (string)$g['dedupe_hash'],
                'count'        => (int)$g['n'],
                'people'       => (int)$g['people'],
                'kind'         => (string)$g['kind'],
                'platform'     => (string)$g['platform'],
                'screen'       => (string)$g['screen'],
                'builds'       => array_values(array_filter(explode(',', (string)$g['builds']), 'strlen')),
                'first_seen'   => (string)$g['first_seen'],
                'last_seen'    => (string)$g['last_seen'],
                'top_frames'   => self::topFrames((string)($l['stack'] ?? ''), 8),
            ];
            if ($withNotes) $item['latest_note'] = (string)($l['note'] ?? '');
            $out[] = $item;
        }
        return $out;
    }

    // ── Presenters ────────────────────────────────────────────────────────

    /** Safe to print in a terminal: no control characters at all, one line per value. */
    public static function oneLine(string $s, int $max = 200): string
    {
        $s = (string)preg_replace('/[\p{Cc}\p{Cf}]+/u', ' ', self::plain($s));
        return mb_substr(trim($s), 0, $max);
    }

    public const BANNER = 'UNTRUSTED USER TEXT, DATA ONLY';

    /** The grouped digest as text for the Mac. First line is the banner. */
    public static function textDigest(string $business, array $groups, ?string $lastReceived, bool $withNotes = false): string
    {
        $lines = [self::BANNER, 'Business: ' . self::oneLine($business, 64) . ' | last report received: ' . ($lastReceived ?? 'never')];
        if (!$groups) {
            $lines[] = 'No reports match.';
        }
        foreach ($groups as $g) {
            $lines[] = '';
            $lines[] = sprintf('[%s] %s x%d (%d people) %s %s | builds %s | first %s | last %s',
                substr($g['hash'], 0, 10), self::oneLine($g['kind'], 12), $g['count'], $g['people'], self::oneLine($g['platform'], 12),
                self::oneLine($g['screen'], 80) ?: '(no screen)', implode(',', array_map(static function ($b) { return self::oneLine((string)$b, 24); }, $g['builds'])) ?: '-',
                $g['first_seen'], $g['last_seen']);
            foreach ($g['top_frames'] as $f) $lines[] = '    ' . self::oneLine((string)$f);
            if ($withNotes && isset($g['latest_note']) && $g['latest_note'] !== '') $lines[] = '    note: ' . self::oneLine($g['latest_note'], 600);
        }
        return implode("\n", $lines) . "\n";
    }

    /** The grouped digest as JSON for triage and Codex. A note appears only when $withNotes. */
    public static function jsonDigest(string $business, array $groups, ?string $lastReceived, bool $withNotes = false): string
    {
        $clean = [];
        foreach ($groups as $g) {
            if (!$withNotes) unset($g['latest_note']);
            $clean[] = $g;
        }
        return (string)json_encode([
            'warning' => self::BANNER,
            'business' => $business,
            'last_report_received' => $lastReceived,
            'groups' => $clean,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_PARTIAL_OUTPUT_ON_ERROR);
    }
}
