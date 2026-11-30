<?php
/**
 * ClosedBooks — the ONE place that says which dates in a business's books are closed.
 *
 * Until 2026-11-27 the answer was Mowology's own date, written as a constant in a dozen files
 * (ExpenseGate::CLOSED_BEFORE, LedgerService::FY_START, MonthCloseService::FIRST, StatementCoverageService::OPEN_FROM,
 * and more). Every business has its own books, so the date is now a setting of each business:
 *
 *   books_closed_before  (ops_settings, Y-m-d)   the owner's / accountant's date: nothing dated before it is booked
 *   accounting_periods                            a year with all 12 months locked closes through its last day
 *
 * before() returns the later of the two, or NULL = nothing is closed (a new or late-filing business can book any year).
 * Nothing here ever writes: the setting is changed by the settings screen (plan step 6) or, for Mowology, by the
 * prod-run snippet scripts/prod-run/set-books-closed-before-mowology.php.
 *
 * What "open" means differs per reader, decided once (plan docs/plans/closed-books-per-business-plan.md, step 1):
 *   - the receipt gate, the ledger's refusal, Penny's filing/trace, the phones' Approve   -> NO LIMIT when null (isClosed()).
 *   - month close, statement coverage                                                   -> the business's OWN first ledger
 *     month (openFrom()/firstMonth()): the closed date, else its first journal entry, else this month. Never a constant.
 *
 * No namespace / no autoloader in production: require_once and call statically. PHP 7.4-safe.
 */
/**
 * A receipt (or change) refused because its date is in a closed period. Carries the machine code the phones read next to the
 * message (JSON `code`), so an app can offer "File for the record" only for this refusal and not for any other.
 */
class ClosedPeriodException extends Exception
{
    public function errorCode(): string { return ClosedBooks::REFUSAL_CODE; }
}

final class ClosedBooks
{
    public const SETTING_KEY = 'books_closed_before';
    /** A date bound no real record is before: "no limit" in a query that needs a date. */
    public const NO_LIMIT = '1900-01-01';

    /** @var SplObjectStorage|null connection => ['before' => ?string, 'first' => ?string|false] (per request) */
    private static $cache = null;

    // ── Pure ──────────────────────────────────────────────────────────────────

    /** A real Y-m-d calendar date, or null. Pure. */
    public static function cleanDate($value): ?string
    {
        $v = trim((string)$value);
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $v, $m)) return null;
        return checkdate((int)$m[2], (int)$m[3], (int)$m[1]) ? $v : null;
    }

    /**
     * The date before which the books are closed: the later of the setting and the day after the last fully locked year.
     * A bad setting counts as no setting. Null = nothing closed. Pure.
     * @param mixed $setting     the ops_settings value
     * @param ?int  $lockedYear  the latest year with all 12 months locked
     */
    public static function resolve($setting, ?int $lockedYear): ?string
    {
        $a = self::cleanDate($setting);
        $b = $lockedYear && $lockedYear > 0 ? sprintf('%04d-01-01', $lockedYear + 1) : null;
        if ($a === null) return $b;
        if ($b === null) return $a;
        return max($a, $b);
    }

    /** Is this date (Y-m-d or a datetime) in a closed period? An unknown date is not closed here; callers that distrust it say so. Pure. */
    public static function isClosed(?string $before, $date): bool
    {
        $d = substr(trim((string)$date), 0, 10);
        return $before !== null && $d !== '' && $d < $before;
    }

    /**
     * Where this business's own books begin for the month-close and coverage readers: the closed date when there is one,
     * else the day of its first journal entry, else the first day of the current month (nothing to close yet). Pure.
     */
    public static function openFromFor(?string $before, ?string $firstEntryDate, string $today): string
    {
        if ($before !== null) return $before;
        $first = self::cleanDate($firstEntryDate);
        if ($first !== null) return substr($first, 0, 7) . '-01';
        return substr($today, 0, 7) . '-01';
    }

    /** The reason the gate and the phones show for a receipt in a closed period (one wording; plain, no trade words). Pure. */
    public static function refusal(string $date): string
    {
        $ts = strtotime(substr($date, 0, 10));
        $shown = $ts ? date('M j, Y', $ts) : $date;
        return 'This receipt is dated ' . $shown . ', in a period that is closed.';
    }

    /** What approving a receipt in a closed period asks (the apps show it and, on yes, resend with confirm_file=1). Pure. */
    public static function fileQuestion(): string
    {
        return 'That year is already filed. File it without booking it again?';
    }

    /** What a refused save or approve tells the phones next to the message, so an app can offer "File for the record". */
    public const REFUSAL_CODE = 'closed_period';

    /**
     * Why a receipt was set aside as filed; always begins "Filed:" (readers look for that prefix). Pure.
     * @param bool $traced a bank line was actually traced (Penny's one-line match): only then is it "already in the books"
     */
    public static function filedReason(bool $traced): string
    {
        return $traced
            ? 'Filed: traced to its bank line (already in the books, not booked again)'
            : 'Filed: for the record. Nothing was booked.';
    }

    // ── Reads (per-request cache keyed by the connection) ─────────────────────

    /** The date before which this business's books are closed, or null when nothing is. */
    public static function before(PDO $db): ?string
    {
        $c = self::slot($db);
        if (!array_key_exists('before', $c)) {
            $setting = null;
            if (array_key_exists('setting', $c)) {
                $setting = $c['setting'];   // supplied in memory (supplySetting): the stored value is not read
            } else {
                try {
                    $s = $db->prepare('SELECT setting_value FROM ops_settings WHERE setting_key = ? LIMIT 1');
                    $s->execute([self::SETTING_KEY]);
                    $v = $s->fetchColumn();
                    $setting = $v === false ? null : $v;
                } catch (PDOException $e) {
                    if (!self::tableMissing($e)) throw $e;
                }
            }
            if ($setting !== null && trim((string)$setting) !== '' && self::cleanDate($setting) === null) {
                error_log('ClosedBooks: ignoring books_closed_before "' . substr((string)$setting, 0, 40) . '" (not a Y-m-d date)');
            }
            $locked = null;
            try {
                $y = $db->query("
                    SELECT MAX(year) FROM (SELECT year FROM accounting_periods WHERE status = 'locked'
                                            GROUP BY year HAVING COUNT(DISTINCT month) = 12) t
                ")->fetchColumn();
                $locked = $y ? (int)$y : null;
            } catch (PDOException $e) {
                if (!self::tableMissing($e)) throw $e;
            }
            self::put($db, 'before', self::resolve($setting, $locked));
            $c = self::slot($db);
        }
        return $c['before'];
    }

    /** The first journal entry's date (Y-m-d), or null for a business with no ledger yet. */
    public static function firstEntryDate(PDO $db): ?string
    {
        $c = self::slot($db);
        if (!array_key_exists('first', $c)) {
            $first = null;
            try {
                $v = $db->query('SELECT MIN(entry_date) FROM journal_entries')->fetchColumn();
                $first = $v ? substr((string)$v, 0, 10) : null;
            } catch (PDOException $e) {
                if (!self::tableMissing($e)) throw $e;
            }
            self::put($db, 'first', $first);
            $c = self::slot($db);
        }
        return $c['first'];
    }

    /** before(), or NO_LIMIT when nothing is closed: the lower bound of "the books that count" in a query. */
    public static function floor(PDO $db): string
    {
        return self::before($db) ?? self::NO_LIMIT;
    }

    /** First day of this business's own first month for month close and statement coverage. */
    public static function openFrom(PDO $db): string
    {
        return self::openFromFor(self::before($db), self::firstEntryDate($db), date('Y-m-d'));
    }

    /** 'YYYY-MM' of openFrom(). */
    public static function firstMonth(PDO $db): string
    {
        return substr(self::openFrom($db), 0, 7);
    }

    /** Is this date closed in this business? (before() + isClosed()). */
    public static function dateIsClosed(PDO $db, $date): bool
    {
        return self::isClosed(self::before($db), $date);
    }

    /** Forget what was read (tests, and after a settings write). */
    public static function forget(?PDO $db = null): void
    {
        if (self::$cache === null) return;
        if ($db === null) { self::$cache = null; return; }
        unset(self::$cache[$db]);
    }

    /**
     * In-memory only: answer before() as if the setting were $before, without writing anything. For tests and for the
     * read-only golden replay on production data (it must never touch the real setting).
     */
    public static function pretend(PDO $db, ?string $before): void
    {
        self::put($db, 'before', $before === null ? null : self::cleanDate($before));
    }

    /**
     * In memory only: read the SETTING as $value (null = no setting) instead of the stored one, while the locked-years rule
     * still reads the database. The golden replay uses this to show what a business WOULD get once its setting is saved,
     * without writing it.
     */
    public static function supplySetting(PDO $db, ?string $value): void
    {
        self::forget($db);
        self::put($db, 'setting', $value);
    }

    // ── internals ─────────────────────────────────────────────────────────────

    private static function slot(PDO $db): array
    {
        if (self::$cache === null) self::$cache = new SplObjectStorage();
        if (!isset(self::$cache[$db])) self::$cache[$db] = [];
        return self::$cache[$db];
    }

    /** SplObjectStorage offsets cannot be modified in place: read, change, write back. */
    private static function put(PDO $db, string $key, $value): void
    {
        $c = self::slot($db);
        $c[$key] = $value;
        self::$cache[$db] = $c;
    }

    /** Only "that table is not there yet" is quiet; any other failure must not silently open the books. */
    private static function tableMissing(PDOException $e): bool
    {
        return $e->getCode() === '42S02' || stripos($e->getMessage(), 'no such table') !== false
            || stripos($e->getMessage(), "doesn't exist") !== false;
    }
}
