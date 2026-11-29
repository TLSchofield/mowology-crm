<?php
declare(strict_types=1);

require_once __DIR__ . '/../../Accounting/Services/GstReportService.php';
require_once __DIR__ . '/../../Accounting/Services/TaxEngine.php';
require_once __DIR__ . '/../../Expenses/Services/ClosedBooks.php';
require_once __DIR__ . '/../../Ledger/Services/FiscalYear.php';

/**
 * MoneyOverviewService — the numbers behind the phone's Money tab (read-only, owner/manager only).
 *
 * One place for the six prime items; the endpoint (app/Modules/Money/Api/overview.php) only checks who is asking.
 * Nothing here writes. Nothing here names a crew member: a client is shown by the invoice's own client name.
 *
 * Rules (penny-bc-bookkeeping, ledger.md):
 *   - Income is counted ONCE, on the invoice: sales come from GstReportService::invoices() (the one GST/sales source,
 *     invoice subtotals before tax by issue date, not draft/cancelled/void, plus Jobber-era invoices already in the
 *     journal). Bank deposits are never summed, so a deposit that paid an invoice cannot be a second income line.
 *   - Closed books: a period never reaches back before ClosedBooks::before() (the business's own closed date).
 *     Each period reports the date it was clamped to (`from`) and `books_closed_before`.
 *   - Money owed is a live fact (what customers still owe now), not a period: it is not clamped.
 *   - Expenses come from the books (the journal's expense accounts, before tax: wages and fees as well as receipts, as the
 *     accountant sees them). A business with no ledger yet falls back to approved receipts (split by share, Personal left out).
 *   - GST is a REPORT: the same lines as the GST return (GstReportService), no advice wording.
 *   - Only sections whose feature is on for the business are returned.
 *
 * No namespace / no autoloader in production: require_once and `new`. PHP 7.4-safe.
 */
class MoneyOverviewService
{
    public const SECTIONS = ['sales', 'owed', 'invoices', 'expenses', 'gst', 'export'];
    public const OPEN_STATUSES = ['sent', 'viewed', 'partial', 'overdue'];
    public const TOP_CATEGORIES = 6;
    public const OLDEST_OVERDUE = 5;
    public const LAST_INVOICES = 10;
    public const EXPENSE_STATUSES = ['approved', 'forwarded'];
    /** Both keys: the owner/manager pair. Crew and the confined accountant login hold neither together. */
    public const REQUIRED_PERMISSIONS = ['ledger.view', 'billing.edit'];

    /** @var PDO */
    private $db;
    /** @var string */
    private $today;
    /** @var callable|null  fn(int $invoiceId): bool  — can a reminder go out for this invoice */
    private $remindable;

    public function __construct(PDO $db, ?string $today = null, ?callable $remindable = null)
    {
        $this->db = $db;
        $this->today = $today ?? date('Y-m-d');
        $this->remindable = $remindable;
    }

    // ── Pure ──────────────────────────────────────────────────────────────────

    /** Does a caller holding these permission keys see the Money tab? Every REQUIRED key, or the wildcard. Pure. */
    public static function mayView(array $permissions): bool
    {
        if (in_array('*', $permissions, true)) return true;
        foreach (self::REQUIRED_PERMISSIONS as $key) {
            if (!in_array($key, $permissions, true)) return false;
        }
        return true;
    }

    /** Which sections the caller asked for: 'all' (or empty/unknown) = every one, else just that one. Pure. */
    public static function sectionsFor(string $mode): array
    {
        $mode = strtolower(trim($mode));
        return in_array($mode, self::SECTIONS, true) ? [$mode] : self::SECTIONS;
    }

    /**
     * The periods: this month and the fiscal year to date, each clamped so it never starts before the closed date.
     * Pure. @return array<string,array{key:string,label:string,from:string,to:string,clamped:bool}>
     */
    public static function periods(string $today, string $fiscalEnd, ?string $closedBefore): array
    {
        $fy = FiscalYear::of($today, $fiscalEnd);
        $ytdFrom = FiscalYear::bounds($fy, $fiscalEnd)[0];
        $defs = [
            'month' => ['This month', substr($today, 0, 7) . '-01'],
            'ytd'   => ['Year to date', $ytdFrom],
        ];
        $out = [];
        foreach ($defs as $key => [$label, $from]) {
            $clamped = $closedBefore !== null && $from < $closedBefore;
            $out[$key] = ['key' => $key, 'label' => $label, 'from' => $clamped ? $closedBefore : $from,
                          'to' => $today, 'clamped' => $clamped];
            // Everything closed (closed date after today): an empty period, not an inverted one.
            if ($out[$key]['from'] > $today) $out[$key]['from'] = date('Y-m-d', strtotime($today . ' +1 day'));   // from > to: matches nothing
        }
        return $out;
    }

    /** Whole days $due is before $today (0 when not past due). Pure. */
    public static function daysOverdue(?string $due, string $today): int
    {
        $d = $due !== null ? substr(trim($due), 0, 10) : '';
        if ($d === '' || $d >= $today) return 0;
        return (int)round((strtotime($today . ' 00:00:00 UTC') - strtotime($d . ' 00:00:00 UTC')) / 86400);
    }

    /** What an invoice still owes: balance_due, else total minus paid, never negative. Pure. */
    public static function balanceOf(array $inv): float
    {
        if (isset($inv['balance_due']) && $inv['balance_due'] !== null && $inv['balance_due'] !== '') {
            return max(0.0, round((float)$inv['balance_due'], 2));
        }
        return max(0.0, round((float)($inv['total'] ?? 0) - (float)($inv['amount_paid'] ?? 0), 2));
    }

    /** Sum of sales (subtotal before tax) over invoice rows. Pure. */
    public static function salesTotal(array $invoices): array
    {
        $net = 0.0; $tax = 0.0; $n = 0;
        foreach ($invoices as $inv) {
            $net += (float)($inv['subtotal'] ?? 0);
            $tax += (float)($inv['tax_amount'] ?? 0);
            $n++;
        }
        return ['sales' => round($net, 2), 'tax_charged' => round($tax, 2), 'invoice_count' => $n];
    }

    /**
     * Money owed from open invoice rows: totals and the oldest overdue ones. Pure.
     * @param array $rows  open invoices (id, invoice_number, client_name, due_date, total, amount_paid, balance_due)
     * @param callable|null $remindable fn(int $id): bool
     */
    public static function owed(array $rows, string $today, ?callable $remindable = null): array
    {
        $unpaid = 0.0; $overdue = 0.0; $overdueRows = [];
        foreach ($rows as $r) {
            $bal = self::balanceOf($r);
            if ($bal <= 0) continue;
            $unpaid += $bal;
            $days = self::daysOverdue($r['due_date'] ?? null, $today);
            if ($days > 0) {
                $overdue += $bal;
                $overdueRows[] = ['row' => $r, 'balance' => $bal, 'days' => $days];
            }
        }
        usort($overdueRows, static function ($a, $b) {
            return $b['days'] <=> $a['days'] ?: $b['balance'] <=> $a['balance'] ?: ((int)$a['row']['id'] <=> (int)$b['row']['id']);
        });
        $oldest = [];
        foreach (array_slice($overdueRows, 0, self::OLDEST_OVERDUE) as $o) {
            $id = (int)$o['row']['id'];
            $can = false;
            if ($remindable !== null) {
                try { $can = (bool)$remindable($id); } catch (Throwable $e) { $can = false; }
            }
            $oldest[] = [
                'invoice_id'      => $id,
                'invoice_number'  => (string)$o['row']['invoice_number'],
                'client_name'     => (string)($o['row']['client_name'] ?? ''),
                'amount_owing'    => $o['balance'],
                'due_date'        => substr((string)$o['row']['due_date'], 0, 10),
                'days_overdue'    => $o['days'],
                'can_send_reminder' => $can,
            ];
        }
        return [
            'unpaid_total'    => round($unpaid, 2),
            'overdue_total'   => round($overdue, 2),
            'overdue_count'   => count($overdueRows),
            'oldest_overdue'  => $oldest,
        ];
    }

    /**
     * Expenses by category: the top N by amount, the rest as "Other". Pure.
     * @param array $rows  [{category, amount}] after splits and Personal were applied
     * @return array{total:float,categories:array<int,array{category:string,amount:float}>}
     */
    public static function byCategory(array $rows, int $top = self::TOP_CATEGORIES): array
    {
        $sum = [];
        foreach ($rows as $r) {
            $cat = trim((string)($r['category'] ?? '')) ?: 'Uncategorized';
            $sum[$cat] = ($sum[$cat] ?? 0.0) + (float)($r['amount'] ?? 0);
        }
        $total = round(array_sum($sum), 2);
        $list = [];
        foreach ($sum as $cat => $amt) $list[] = ['category' => (string)$cat, 'amount' => round($amt, 2)];
        usort($list, static function ($a, $b) { return $b['amount'] <=> $a['amount'] ?: strcmp($a['category'], $b['category']); });
        $head = array_slice($list, 0, $top);
        $rest = array_slice($list, $top);
        if ($rest) {
            $head[] = ['category' => 'Other', 'amount' => round(array_sum(array_column($rest, 'amount')), 2)];
        }
        return ['total' => $total, 'categories' => $head];
    }

    /**
     * Receipt rows to {category, amount}: a split receipt by its shares (net of tax), Personal dropped. Pure.
     * @param array $rows   expenses (id, category, amount)
     * @param array $splits expense id => [{net_amount, accounting_category}]
     */
    public static function expenseLines(array $rows, array $splits): array
    {
        $out = [];
        foreach ($rows as $r) {
            $shares = $splits[(int)$r['id']] ?? [];
            if ($shares) {
                foreach ($shares as $s) {
                    $cat = (string)($s['accounting_category'] ?? $r['category'] ?? '');
                    if (strcasecmp($cat, 'Personal') === 0) continue;
                    $out[] = ['category' => $cat, 'amount' => (float)$s['net_amount']];
                }
                continue;
            }
            if (strcasecmp((string)($r['category'] ?? ''), 'Personal') === 0) continue;
            $out[] = ['category' => (string)($r['category'] ?? ''), 'amount' => (float)$r['amount']];
        }
        return $out;
    }

    /** The GST report lines the phone shows (report only: what was collected, what was paid on expenses, the difference). Pure. */
    public static function gstLines(array $report): array
    {
        return [
            'period_label'            => (string)$report['period_label'],
            'from'                    => (string)$report['date_from'],
            'to'                      => (string)$report['date_to'],
            'gst_collected'           => round((float)$report['line_103'], 2),
            'gst_paid_on_expenses'    => round((float)$report['line_106'], 2),
            'net'                     => round((float)$report['line_109'], 2),
            'net_is_refund'           => (float)$report['line_109'] < 0,
            'note'                    => (string)($report['meals_limit_label'] ?? ''),
        ];
    }

    // ── Reads ─────────────────────────────────────────────────────────────────

    /**
     * Which sections this business has switched on. A section is on only when something that FEEDS it exists:
     * an invoice that was sent (not a draft, cancelled or void one), an approved or posted receipt, a ledger entry.
     * A receipt still waiting for approval feeds nothing yet, so it does not switch Expenses on (see emptyState()).
     */
    public function features(array $permissions): array
    {
        $hasInvoices = $this->exists("SELECT 1 FROM invoices WHERE status NOT IN ('draft','cancelled','void') LIMIT 1");
        $hasLedger = $this->exists('SELECT 1 FROM journal_entries LIMIT 1');
        $in = "'" . implode("','", self::EXPENSE_STATUSES) . "'";
        $hasExpenses = $hasLedger || $this->exists("SELECT 1 FROM expenses WHERE status IN ($in) LIMIT 1");
        $registered = TaxEngine::gstRegistered($this->db);
        return [
            'sales'    => $hasInvoices,
            'owed'     => $hasInvoices,
            'invoices' => $hasInvoices,
            'expenses' => $hasExpenses,
            'gst'      => $registered && ($hasInvoices || $hasExpenses),
            'export'   => $hasLedger && (in_array('*', $permissions, true) || in_array('ledger.view', $permissions, true)),
        ];
    }

    /** Receipts handed in and waiting for approval: they are not in any figure yet. */
    public function receiptsWaiting(): int
    {
        try {
            return (int)$this->db->query("SELECT COUNT(*) FROM expenses WHERE status = 'pending_approval'")->fetchColumn();
        } catch (Throwable $e) {
            return 0;
        }
    }

    /**
     * What to tell an owner who has no figures yet, worded truthfully (finding 46): null when any figure section is on.
     * Pure. @return array{reason:string,message:string,receipts_waiting:int}|null
     */
    public static function emptyState(array $features, int $receiptsWaiting): ?array
    {
        foreach (['sales', 'owed', 'invoices', 'expenses', 'gst'] as $k) {
            if (!empty($features[$k])) return null;
        }
        if ($receiptsWaiting > 0) {
            return ['reason' => 'receipts_waiting', 'receipts_waiting' => $receiptsWaiting,
                    'message' => ($receiptsWaiting === 1 ? '1 receipt is' : $receiptsWaiting . ' receipts are')
                               . ' waiting for your approval. Figures appear here once a receipt is approved or an invoice is sent.'];
        }
        return ['reason' => 'nothing_yet', 'receipts_waiting' => 0,
                'message' => 'Figures appear here once you send an invoice or approve a receipt.'];
    }

    /**
     * The whole payload (or the one section named by $mode). Caller has already checked mayView().
     * @param string[] $permissions the caller's permission keys
     */
    public function overview(array $permissions, string $mode = 'all'): array
    {
        $features = $this->features($permissions);
        $closed = ClosedBooks::before($this->db);
        $periods = self::periods($this->today, FiscalYear::setting($this->db), $closed);

        $out = [
            'as_of'               => $this->today,
            'books_closed_before' => $closed,
            'features'            => $features,
            'receipts_waiting'    => $this->receiptsWaiting(),
            'empty_state'         => self::emptyState($features, $this->receiptsWaiting()),
        ];
        foreach (self::sectionsFor($mode) as $section) {
            if (empty($features[$section])) continue;
            $out[$section] = $this->{'section' . ucfirst($section)}($periods);
        }
        return $out;
    }

    private function sectionSales(array $periods): array
    {
        $gst = new GstReportService($this->db);
        $res = [];
        foreach ($periods as $key => $p) {
            $t = self::salesTotal($gst->invoices($p['from'], $p['to']));
            $res[$key] = ['label' => $p['label'], 'from' => $p['from'], 'to' => $p['to'], 'clamped_to_closed_books' => $p['clamped']] + $t;
        }
        return ['this_month' => $res['month'], 'year_to_date' => $res['ytd'], 'basis' => 'invoices, before tax'];
    }

    private function sectionOwed(array $periods): array
    {
        $in = implode(',', array_fill(0, count(self::OPEN_STATUSES), '?'));
        $stmt = $this->db->prepare("
            SELECT i.id, i.invoice_number, i.due_date, i.total, i.amount_paid, i.balance_due,
                   " . self::clientNameSql() . " AS client_name
            FROM invoices i
            " . self::clientJoinsSql() . "
            WHERE i.status IN ($in)
        ");
        $stmt->execute(self::OPEN_STATUSES);
        return self::owed($stmt->fetchAll(PDO::FETCH_ASSOC), $this->today, $this->remindableFn());
    }

    private function sectionInvoices(array $periods): array
    {
        $stmt = $this->db->prepare("
            SELECT i.id, i.invoice_number, i.issue_date, i.due_date, i.status, i.total, i.amount_paid, i.balance_due,
                   " . self::clientNameSql() . " AS client_name
            FROM invoices i
            " . self::clientJoinsSql() . "
            WHERE i.status NOT IN ('cancelled','void')
            ORDER BY i.issue_date DESC, i.id DESC
            LIMIT " . (int)self::LAST_INVOICES);
        $stmt->execute();
        $list = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $list[] = [
                'invoice_id'     => (int)$r['id'],
                'invoice_number' => (string)$r['invoice_number'],
                'client_name'    => (string)($r['client_name'] ?? ''),
                'issue_date'     => substr((string)$r['issue_date'], 0, 10),
                'status'         => (string)$r['status'],
                'total'          => round((float)$r['total'], 2),
                'amount_owing'   => in_array($r['status'], self::OPEN_STATUSES, true) ? self::balanceOf($r) : 0.0,
            ];
        }
        return ['invoices' => $list];
    }

    private function sectionExpenses(array $periods): array
    {
        $fromBooks = $this->exists('SELECT 1 FROM journal_entries LIMIT 1');
        $res = [];
        foreach ($periods as $key => $p) {
            $lines = $fromBooks ? $this->journalExpenseLines($p['from'], $p['to']) : $this->receiptExpenseLines($p['from'], $p['to']);
            $cat = self::byCategory($lines);
            $res[$key] = ['label' => $p['label'], 'from' => $p['from'], 'to' => $p['to'], 'clamped_to_closed_books' => $p['clamped'],
                          'total' => $cat['total'], 'categories' => $cat['categories']];
        }
        return ['this_month' => $res['month'], 'year_to_date' => $res['ytd'],
                'basis' => $fromBooks ? 'the books, before tax' : 'approved receipts, before tax'];
    }

    /** Expense accounts of the journal's income statement: the whole cost picture (wages, fees, receipts), as the accountant sees it. */
    private function journalExpenseLines(string $from, string $to): array
    {
        if (!class_exists('ReportingService')) require_once __DIR__ . '/../../Accounting/Services/ReportingService.php';
        $is = (new ReportingService($this->db))->getIncomeStatement($from, $to);
        $lines = [];
        foreach ($is['expenses'] as $e) {
            if (abs((float)$e['amount']) < 0.005) continue;
            $lines[] = ['category' => (string)$e['name'], 'amount' => (float)$e['amount']];
        }
        return $lines;
    }

    /** A business with no ledger yet: approved receipts by category (split receipts by share, Personal left out). */
    private function receiptExpenseLines(string $from, string $to): array
    {
        $in = implode(',', array_fill(0, count(self::EXPENSE_STATUSES), '?'));
        $stmt = $this->db->prepare("
            SELECT e.id, e.accounting_category AS category, e.amount
            FROM expenses e
            WHERE e.expense_date BETWEEN ? AND ? AND e.status IN ($in)
        ");
        $stmt->execute(array_merge([$from, $to], self::EXPENSE_STATUSES));
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $splits = [];
        if ($rows) {
            try {
                if (!class_exists('ExpenseSplitService')) require_once __DIR__ . '/../../Expenses/Services/ExpenseSplitService.php';
                $splits = (new ExpenseSplitService($this->db))->forExpenses(array_column($rows, 'id'));
            } catch (Throwable $e) {
                $splits = [];   // no split table on this install: whole receipts
            }
        }
        return self::expenseLines($rows, $splits);
    }

    private function sectionGst(array $periods): array
    {
        $gst = new GstReportService($this->db);
        $q = (new TaxEngine($this->db))->currentQuarter();
        $year = (int)substr($this->today, 0, 4);
        [$qFrom, $qTo, $qLabel] = GstReportService::periodRange($year, $q);
        $qTo = min($qTo, $this->today);   // quarter to date, not to its end
        $qFrom = max($qFrom, ClosedBooks::floor($this->db));
        if ($qFrom > $qTo) $qFrom = $qTo;
        $quarter = self::gstLines($gst->reportForRange($qFrom, $qTo, $qLabel));
        $ytdP = $periods['ytd'];
        $ytd = self::gstLines($gst->reportForRange($ytdP['from'], $ytdP['to'], 'Year to date'));
        return ['quarter_to_date' => $quarter, 'year_to_date' => $ytd, 'is_report_only' => true];
    }

    private function sectionExport(array $periods): array
    {
        // The accountant's journal file is a web download behind the signed-in web session (ledger.view). A phone token
        // cannot fetch it directly: the app opens this path in the in-app web view, where the owner is signed in.
        return [
            'available'   => true,
            'path'        => '/crm/ledger/export.php?report=accountant&period=this_year',
            'format'      => 'xlsx',
            'needs_web_session' => true,
        ];
    }

    // ── helpers ───────────────────────────────────────────────────────────────

    private function exists(string $sql): bool
    {
        try {
            return (bool)$this->db->query($sql)->fetchColumn();
        } catch (Throwable $e) {
            return false;   // table missing on this install: that feature is not on
        }
    }

    private function remindableFn(): callable
    {
        if ($this->remindable !== null) return $this->remindable;
        $db = $this->db;
        return static function (int $invoiceId) use ($db): bool {
            if (!function_exists('resolveReminderRecipients')) {
                require_once __DIR__ . '/../../Invoices/Services/InvoiceRouting.php';
            }
            return count(chaseableRecipients(resolveReminderRecipients($invoiceId, $db), $db)) > 0;
        };
    }

    /** Same client label the GST report uses (property site contact, else the company). */
    private static function clientNameSql(): string
    {
        return "COALESCE(CONCAT(pc.first_name,' ',pc.last_name), co.company_name, 'Unknown')";
    }

    private static function clientJoinsSql(): string
    {
        return "LEFT JOIN properties p ON i.property_id = p.id
                LEFT JOIN contacts pc ON p.site_contact_id = pc.id
                LEFT JOIN companies co ON i.company_id = co.id";
    }
}
