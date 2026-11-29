<?php
/**
 * PennyBriefAdapter — Penny's brief for Charlie, built read-only from her own services.
 *
 * Penny has no brief() (her files belong to another session), so Charlie reads
 * BookkeeperDeskService::stats() and PennyQuestionService::open(). Both are plain
 * SELECTs. Never call scan() or prepare() from here: those write, and prepare() spends
 * AI credit.
 *
 * No namespace / no autoloader in production: require_once and `new`.
 */
class PennyBriefAdapter
{
    /** GST below this isn't worth Tim's morning. */
    public const GST_FLOOR = 50.0;
    public const BIG_QUESTION = 200.0;
    public const BIG_BACKLOG = 10;

    private PDO $db;

    public function __construct(PDO $db)
    {
        $this->db = $db;
    }

    public function brief(string $ownerFirstName = ''): array
    {
        $brief = $this->books($ownerFirstName);
        // Clues spotted in money (a strata plan paying a building on file as a house) — priority 2.
        try {
            require_once APP_ROOT . '/Modules/Comms/Services/ClueService.php';
            $brief = ClueService::mergeBrief($brief, (new ClueService($this->db))->briefItems(ClueService::HEAD_PENNY));
        } catch (Throwable $e) {
            error_log('Penny brief (clues): ' . $e->getMessage());
        }
        // Cash-flow forecast: the "like last year" view dipping under the floor (priority 1–2).
        try {
            require_once APP_ROOT . '/Modules/Accounting/Services/RecurringBillService.php';
            require_once APP_ROOT . '/Modules/Accounting/Services/CashFlowForecastService.php';
            $brief = self::withItems($brief, (new CashFlowForecastService($this->db))->briefItems());
        } catch (Throwable $e) {
            error_log('Penny brief (cash flow): ' . $e->getMessage());
        }
        // Product proposals from label photos and receipts — priority 3 (migration 1225).
        try {
            $pp = APP_ROOT . '/Modules/Products/Services/ProductProposalService.php';
            if (is_file($pp)) {
                require_once $pp;
                $brief = self::withItems($brief, (new ProductProposalService($this->db))->briefItems());
            }
        } catch (Throwable $e) {
            error_log('Penny brief (products): ' . $e->getMessage());
        }
        // Last month's statements not in yet (from the 3rd) — read from the once-a-day check.
        try {
            require_once APP_ROOT . '/Modules/Accounting/Services/StatementCoverageService.php';
            $sc = new StatementCoverageService($this->db);
            if ($sc->ready()) {
                $items = StatementCoverageService::briefItems($sc->latest(), date('Y-m-d'));
                if ($items) {
                    $brief['items'] = array_merge((array)($brief['items'] ?? []), $items);
                    $brief['count'] = (int)($brief['count'] ?? 0) + count($items);
                }
            }
        } catch (Throwable $e) {
            error_log('Penny brief (statements): ' . $e->getMessage());
        }
        // Last month's Wave payroll report not imported (from the 5th); the shareholder balance
        // in Nov–Dec (migration 1255). Read only.
        try {
            $wp = APP_ROOT . '/Modules/Accounting/Services/WavePayrollImportService.php';
            if (is_file($wp)) {
                require_once $wp;
                require_once APP_ROOT . '/Modules/Accounting/Services/ShareholderAccountService.php';
                $pay = new WavePayrollImportService($this->db);
                if ($pay->ready()) {
                    $brief = self::withItems($brief, array_merge($pay->brief(date('Y-m-d')),
                                                                 (new ShareholderAccountService($this->db))->brief(date('Y-m-d'))));
                }
            }
        } catch (Throwable $e) {
            error_log('Penny brief (payroll): ' . $e->getMessage());
        }
        // Card charges with no receipt that Penny is chasing (migration 1245).
        try {
            $mr = APP_ROOT . '/Modules/Expenses/Services/MissingReceiptService.php';
            if (is_file($mr)) {
                require_once $mr;
                $mrs = new MissingReceiptService($this->db);
                if ($mrs->ready()) $brief = self::withItems($brief, $mrs->briefItems());
            }
        } catch (Throwable $e) {
            error_log('Penny brief (missing receipts): ' . $e->getMessage());
        }
        // Nightly receipt-reader score: mention changes, and a Monday pulse even when steady.
        try {
            require_once APP_ROOT . '/Modules/Expenses/Services/ReceiptParserScoreService.php';
            $item = self::receiptScoreItem((new ReceiptParserScoreService($this->db))->latestTwo(), date('Y-m-d'));
            if ($item !== null) $brief = self::withItems($brief, [$item]);
        } catch (Throwable $e) {
            error_log('Penny brief (receipt reader): ' . $e->getMessage());
        }
        // Questions Penny is waiting on (how you pay, company details, accounting software): the top line
        // and Kaname's list read this brief, so an open question must be in it (Tim, 2026-11-28: "Penny says all clear").
        try {
            require_once APP_ROOT . '/Modules/Expenses/Services/OwnerQuestionService.php';
            $brief = self::withItems($brief, self::questionItems((new OwnerQuestionService($this->db))->open()));
        } catch (Throwable $e) {
            error_log('Penny brief (owner questions): ' . $e->getMessage());
        }
        return $brief;
    }

    /** Pure: Penny's open owner questions as brief items (OwnerQuestionService::open() shape). */
    public static function questionItems(array $questions): array
    {
        $items = [];
        foreach ($questions as $q) {
            $key = (string)($q['key'] ?? '');
            $title = trim((string)($q['title'] ?? ''));
            if ($key === '' || $title === '') continue;
            $items[] = ['key' => 'penny:question:' . $key, 'kind' => 'penny:owner_question', 'priority' => 1, 'yes' => true,
                        'text' => 'Penny has a question for you: ' . $title, 'url' => '/crm/expenses_appstack.php',
                        'value' => null];
        }
        return $items;
    }

    /** Pure: two newest score rows to Penny's brief item, if today's rules call for one. */
    public static function receiptScoreItem(array $runs, string $today): ?array
    {
        if (!$runs) return null;
        $new = $runs[0];
        $old = $runs[1] ?? null;
        $newOf = (int)($new['total_of'] ?? 0);
        if ($newOf <= 0) return null;
        $newShare = 100 * (int)($new['total_right'] ?? 0) / $newOf;
        $oldShare = $old && (int)($old['total_of'] ?? 0) > 0
            ? 100 * (int)$old['total_right'] / (int)$old['total_of'] : null;
        $delta = $oldShare === null ? null : $newShare - $oldShare;
        $hashChanged = $old !== null && (string)($new['parser_hash'] ?? '') !== (string)($old['parser_hash'] ?? '');
        $monday = (int)date('N', strtotime($today)) === 1;
        if (!$hashChanged && ($delta === null || abs($delta) < 2.0) && !$monday) return null;

        $text = 'Receipt reader: totals right on ' . number_format($newShare, 1) . '% of ' . $newOf . ' approved receipts';
        if ($delta !== null) $text .= ' (' . ($delta >= 0 ? '+' : '') . number_format($delta, 1) . ' since ' . (string)$old['run_date'] . ')';
        $misses = json_decode((string)($new['misses_json'] ?? ''), true);
        if (is_array($misses) && $misses) {
            $kind = array_key_first($misses);
            $miss = $misses[$kind];
            $text .= '. Biggest miss: ' . $kind . ' — ' . (int)($miss['count'] ?? $miss['n'] ?? 0)
                  . ' receipts, ' . (int)($miss['vendors'] ?? $miss['vendor_count'] ?? 0) . ' vendors.';
        } else {
            $text .= '.';
        }
        $text .= self::liveReaderLine($new);
        if ($delta !== null && $delta < 0) $text = 'Warning: ' . lcfirst($text);
        return ['key' => 'penny:receipt_reader', 'kind' => 'penny:receipt_reader',
                'priority' => $delta !== null && $delta < 0 ? 1 : 3,
                'text' => $text, 'url' => '/crm/expenses_appstack.php', 'value' => round($newShare, 1)];
    }

    /** Totals and vendor right on the old reader, 2026-11-28, 317 approved receipts (baseline-current-reader-2026-11-28.json). */
    public const OLD_READER_TOTAL_PCT  = 74.1;
    public const OLD_READER_VENDOR_PCT = 56.5;

    /**
     * Pure: the live (photo) reader's line for the scorecard item, or '' until ten receipts have been read by it.
     * Shows its totals and vendor names against the old reader's fixed baseline, so the improvement is visible.
     */
    public static function liveReaderLine(array $run): string
    {
        $n = (int)($run['live_receipts'] ?? 0);
        $tOf = (int)($run['live_total_of'] ?? 0);
        if ($n < 10 || $tOf <= 0) return '';
        $t = 100 * (int)($run['live_total_right'] ?? 0) / $tOf;
        $line = ' Reading from the photo, Penny gets the total right on ' . number_format($t, 1) . '% of ' . $tOf . ' receipts (was ' . number_format(self::OLD_READER_TOTAL_PCT, 1) . '% before)';
        $vOf = (int)($run['live_vendor_of'] ?? 0);
        if ($vOf > 0) {
            $line .= ', vendor names ' . number_format(100 * (int)($run['live_vendor_right'] ?? 0) / $vOf, 1) . '% (was ' . number_format(self::OLD_READER_VENDOR_PCT, 1) . '%)';
        }
        if ((int)($run['live_failed'] ?? 0) > 0) $line .= ', ' . (int)$run['live_failed'] . ' could not be read';
        return $line . '.';
    }

    /** Pure: add items to a brief (count follows). */
    public static function withItems(array $brief, array $items): array
    {
        if (!$items) return $brief;
        $brief['items'] = array_merge($brief['items'] ?? [], $items);
        $brief['count'] = count($brief['items']);
        return $brief;
    }

    private function books(string $ownerFirstName): array
    {
        $svc = APP_ROOT . '/Modules/Expenses/Services/BookkeeperDeskService.php';
        $q = APP_ROOT . '/Modules/Expenses/Services/PennyQuestionService.php';
        if (!is_file($svc)) return self::fromStats(null, []);
        require_once $svc;
        $desk = new BookkeeperDeskService($this->db);
        if (!$desk->ready()) return self::fromStats(null, []);
        $stats = $desk->stats(null);
        $questions = [];
        if (is_file($q)) {
            require_once $q;
            $pq = new PennyQuestionService($this->db);
            if ($pq->ready()) $questions = $pq->open(5, $ownerFirstName);
        }
        return self::fromStats($stats, $questions);
    }

    /** Pure: Penny's numbers and open questions → the shared brief shape. */
    public static function fromStats(?array $stats, array $questions): array
    {
        $items = [];
        if ($stats) {
            $ready = (int)($stats['ready'] ?? 0);
            $drafts = (int)($stats['drafts'] ?? 0);
            $gst = (float)($stats['gst_stuck'] ?? 0);
            if ($ready > 0) {
                $items[] = ['key' => 'penny:receipts_ready', 'kind' => 'penny:receipts_ready', 'priority' => $ready >= self::BIG_BACKLOG ? 1 : 2,
                            'text' => $ready . ' receipt' . ($ready === 1 ? ' is' : 's are') . ' ready for you to approve',
                            'url' => '/crm/dashboard_appstack.php#mw-penny', 'value' => null];
            } elseif ($drafts > 0) {
                $items[] = ['key' => 'penny:drafts', 'kind' => 'penny:drafts', 'priority' => 3,
                            'text' => $drafts . ' draft receipt' . ($drafts === 1 ? '' : 's') . ' waiting in the backlog',
                            'url' => '/crm/expenses_appstack.php', 'value' => null];
            }
            if ($gst >= self::GST_FLOOR) {
                $items[] = ['key' => 'penny:gst_stuck', 'kind' => 'penny:gst_stuck', 'priority' => 2,
                            'text' => '$' . number_format($gst, 0) . ' of GST to claim back is sitting in unapproved receipts',
                            'url' => '/crm/dashboard_appstack.php#mw-penny', 'value' => round($gst, 2)];
            }
        }
        foreach ($questions as $q) {
            $amount = (float)($q['amount'] ?? 0);
            $source = ($q['kind'] ?? '') === 'payment_source';   // a receipt's payment source fixed from its bank line
            $twin = ($q['kind'] ?? '') === 'possible_twin';
            $badLink = ($q['kind'] ?? '') === 'bad_link';
            $kind = $twin ? 'penny:twin' : ($badLink ? 'penny:bad_link' : ($source ? 'penny:payment_source' : 'penny:unbilled'));
            $priority = ($twin || $badLink) ? ($amount >= 20 ? 1 : 2)
                : ($source ? (empty($q['ask']) ? 3 : 2) : ($amount >= self::BIG_QUESTION ? 1 : 2));
            $items[] = ['key' => 'penny:question:' . (int)$q['id'], 'kind' => $kind,
                        'priority' => $priority,
                        'text' => self::plainQuestion((string)($q['question'] ?? '')),
                        'url' => '/crm/dashboard_appstack.php#mw-pq', 'value' => round($amount, 2)];
        }
        $n = count($questions);
        $ready = (int)($stats['ready'] ?? 0);
        $bits = [];
        if ($ready > 0) $bits[] = $ready . ' receipt' . ($ready === 1 ? '' : 's') . ' ready';
        $twins = count(array_filter($questions, fn($q) => ($q['kind'] ?? '') === 'possible_twin'));
        if ($twins > 0) $bits[] = $twins . ' possible duplicate receipt' . ($twins === 1 ? '' : 's');
        $n -= count(array_filter($questions, fn($q) => in_array(($q['kind'] ?? ''), ['payment_source', 'possible_twin', 'bad_link'], true)));
        if ($n > 0) $bits[] = $n . ' billing question' . ($n === 1 ? '' : 's');
        return [
            'head'     => 'penny',
            'headline' => $bits ? ucfirst(implode(', ', $bits)) : 'The books are up to date',
            'items'    => $items,
            'count'    => count($items),
        ];
    }

    /** Penny's question without her greeting: Charlie does the greeting. */
    public static function plainQuestion(string $q): string
    {
        $q = preg_replace('/^Hey[^—]*—\s*/u', '', trim($q));
        $q = preg_replace('/\bI can\'t find\b/', "Penny can't find", $q);   // Charlie is the one speaking now
        return $q === '' ? 'Penny has a billing question' : mb_strtoupper(mb_substr($q, 0, 1)) . mb_substr($q, 1);
    }
}
