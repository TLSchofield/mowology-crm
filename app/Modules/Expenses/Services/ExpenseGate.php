<?php
/**
 * ExpenseGate — the one door for every change to an expense (Penny backlog item 2, migration 1233).
 *
 * Before (2026-10-07) an expense's money was written from ~20 places: the desktop modal, Penny's
 * card, the iOS endpoints, the receipts@ inbox, the bank desk, trip attribution, duplicate
 * clean-up, receipt facts, send-to-accounting… each with its own guards, its own learning (or
 * none) and no record of who changed what. Now every one of them calls
 *
 *     (new ExpenseGate($db))->apply($expenseId, $changes, $actor, $source, $opts)
 *
 * which, in this order:
 *   1. validates — the date, the amounts, the status (draft / submitted only, unless the
 *      audited transition that owns it — approve, reject, forward, cancel — says so), and a
 *      receipt sent to accounting keeps its money unless the send itself is the change;
 *   2. writes only the fields that really changed (+ line items, + a split by line);
 *   3. records an audit row in expense_change_log: who, from where, which fields, before / after;
 *   4. re-reads the printed facts and re-runs the duplicate check;
 *   5. teaches Penny — once per change: the capture baseline and line-item lessons on a save,
 *      a single line's rename / add / remove, the header lessons when it is approved or sent,
 *      the owner's split, and a bank rule when he re-categorises a receipt that a bank line
 *      carries;
 *   6. keeps the books append-only: a receipt already posted whose books fields changed is
 *      reversed and posted again; one that is rejected / cancelled after posting is reversed.
 *
 * $changes: expense columns (COLUMNS) plus
 *   'line_items'      => list   replace every line (desktop save, iOS save)
 *   'line_item'       => array  one line: ['op' => add|update|delete, 'id' => …, name, quantity, unit_price, line_total, product_id, sku_raw]
 *   'line_items_from' => int    move another expense's lines here when this one has none (duplicates)
 *   'allocations'     => list|null  split by line (ExpenseSplitService::save); [] / null ends the split
 *   ExpenseGate::DELETE => true remove the expense (its posted entry is reversed first)
 * $actor:  ['id' => ?int, 'kind' => 'user'|'penny'|'system']
 * $opts:   transition (approve|reject|forward|cancel), only_if (fn(array $before): bool),
 *          locked_if (fn(array $snapshot): bool) for a predicate that must still hold at write time,
 *          allow_locked, ocr_parsed (capture baseline), learn_lines (save payload), learn_now (office phone save teaches),
 *          learn_baseline (fallback baseline on approval), price_intel (bool)
 *
 * No namespace / no autoloader in production: require_once and `new`.
 */
if (!defined('APP_ROOT')) {
    require_once dirname(__DIR__, 3) . '/Core/paths.php';
}
require_once __DIR__ . '/ExpenseSplitService.php';
require_once __DIR__ . '/ExpenseGateHooks.php';
require_once __DIR__ . '/ClosedBooks.php';
if (!function_exists('saveLineItems')) {
    require_once APP_ROOT . '/Services/Receipts/ExpenseLineItems.php';
}

require_once dirname(__DIR__) . '/ExpenseConstants.php';

class ExpenseGate
{
    public const DELETE = '__delete';

    /** Expense columns the gate writes. */
    public const COLUMNS = [
        'expense_date', 'vendor_id', 'vendor_name_raw', 'description', 'amount', 'gst_amount', 'pst_amount', 'total',
        'accounting_category', 'shareholder_account', 'gbp_category', 'payment_method', 'receipt_media_id', 'receipt_lat', 'receipt_lng',
        'match_confidence', 'anomaly_flags', 'anomaly_score', 'raw_ocr_json', 'line_items_source', 'job_id', 'property_id',
        'contact_id', 'notes', 'status', 'odometer_start', 'odometer_end', 'fuel_litres', 'fuel_price_per_litre', 'asset_tag',
        'source', 'created_by', 'approved_by', 'approved_at', 'rejection_reason', 'forwarded_to_accounting', 'forwarded_at',
    ];
    /** The money fields — locked once sent to accounting. */
    public const MONEY = ['expense_date', 'vendor_id', 'vendor_name_raw', 'amount', 'gst_amount', 'pst_amount', 'total',
                          'accounting_category', 'shareholder_account', 'payment_method', 'job_id', 'asset_tag'];
    /** What the books carry for a posted receipt — a change re-posts it. */
    public const BOOKS = ['expense_date', 'vendor_id', 'amount', 'gst_amount', 'pst_amount', 'total', 'accounting_category', 'shareholder_account',
                          'payment_method', 'job_id', 'asset_tag'];
    /** A person changing one of these overrides what Penny / the receipt reader said (head_lessons). */
    public const LESSON_FIELDS = ['accounting_category', 'payment_method', 'job_id', 'vendor_id', 'vendor_name_raw', 'asset_tag'];
    /** Sources that record their own lesson (against Penny's suggestion) or are not a person's override. */
    // 'duplicates': a merge carrying a copy's fields into the kept receipt (and Split off giving them back) is not a person
    // correcting what the receipt said — it wrote job → 55 / 55 → null lessons (review 2026-11-06).
    public const LESSON_SKIP_SOURCES = ['penny_card', 'bank_desk', 'bank_line', 'duplicates'];
    public const OPEN = ['draft', 'pending_approval'];
    public const POSTED = ['approved', 'forwarded'];
    // The closed date is per business now: ClosedBooks::before($db) (setting books_closed_before + fully locked years).
    // The old constant CLOSED_BEFORE was Mowology's own date; ClosedBooksNoLiteralTest keeps a date like it from coming back.
    /** The audited transition that may set each closed status. */
    // 'reopen': an approved receipt back to draft by its audited path (ReceiptBankCheck: no statement line for it, 2026-10-15).
    // 'unmerge': a merged duplicate (rejected "Duplicate of receipt #X") back to the waiting status it had — Split off / Undo
    // on Penny's duplicate card (DuplicateReceiptService::unmerge(), expense_merges, migration 1442). Draft or pending_approval.
    public const TRANSITIONS = ['approve' => 'approved', 'reject' => 'rejected', 'forward' => 'forwarded', 'cancel' => 'cancelled', 'reopen' => 'draft',
                                'unmerge' => 'draft'];
    /** What an 'unmerge' may carry: the status it goes back to and the rejection fields it had before. */
    public const UNMERGE_FIELDS = ['status', 'approved_by', 'approved_at', 'rejection_reason'];

    private const INTS = ['vendor_id', 'job_id', 'property_id', 'contact_id', 'receipt_media_id', 'created_by', 'approved_by',
                          'odometer_start', 'odometer_end'];
    private const INTS_NOT_NULL = ['match_confidence', 'anomaly_score', 'forwarded_to_accounting'];
    private const MONEY_COLS = ['amount', 'gst_amount', 'pst_amount', 'total'];
    private const FLOATS = ['receipt_lat', 'receipt_lng', 'fuel_litres', 'fuel_price_per_litre'];

    private PDO $db;
    private ExpenseGateHooks $hooks;
    private ExpenseSplitService $split;
    /** column => exists (later-migration columns) */
    private array $columns = [];
    /** expense_change_log not there yet (before migration 1233) — said once */
    private bool $auditMissing = false;

    public function __construct(PDO $db, ?ExpenseGateHooks $hooks = null, ?ExpenseSplitService $split = null)
    {
        $this->db = $db;
        $this->hooks = $hooks ?? new ExpenseGateHooks($db);
        $this->split = $split ?? new ExpenseSplitService($db);
    }

    /**
     * An expense row from a save payload (desktop create / iOS save): the columns the review
     * form sends, with $overrides (date, total, anomaly score, status, created_by) on top. Pure.
     */
    public static function rowFromInput(array $input, array $overrides = []): array
    {
        $keys = ['vendor_id', 'vendor_name_raw', 'description', 'amount', 'gst_amount', 'pst_amount', 'accounting_category',
                 'gbp_category', 'payment_method', 'receipt_media_id', 'receipt_lat', 'receipt_lng', 'match_confidence',
                 'raw_ocr_json', 'job_id', 'property_id', 'contact_id', 'notes', 'odometer_start', 'odometer_end',
                 'fuel_litres', 'fuel_price_per_litre', 'line_items_source'];
        $row = [];
        foreach ($keys as $k) {
            if (array_key_exists($k, $input)) $row[$k] = $input[$k];
        }
        if (isset($row['line_items_source'])) $row['line_items_source'] = substr((string)$row['line_items_source'], 0, 20);
        return $overrides + $row;
    }

    /** The actor array from a session / JWT user. */
    public static function actor(?array $user, string $kind = 'user'): array
    {
        return ['id' => isset($user['id']) && (int)$user['id'] > 0 ? (int)$user['id'] : null, 'kind' => $kind];
    }

    /**
     * A receipt dated in a filed year must not be approved or changed in the books (Tim, 2026-10-26). The ledger refuses to post
     * a 2025-dated receipt into 2025, so approving one posted a NEW entry dated today (#18, Shell $150, 2025-05-14: a second copy of
     * an expense already in the filed 2025 books). Only a step that would put it in the books, or change what the books carry, is
     * refused: rejecting, re-opening and edits that leave the books alone (notes, lines) are fine. Pure.
     * @param ?string $closedBefore ClosedBooks::before() for this business (null = nothing is closed, so nothing is refused)
     * @param array $before the receipt as saved ([] on create)  @param array $cols what the save sets  @param array $set the changed columns
     * @param bool $structure the save changes the split or its lines (those repost the receipt too — Codex review 2026-10-26)
     * @return ?string the reason to show, or null
     */
    public static function closedYearProblem(?string $closedBefore, array $before, array $cols, array $set, bool $create, bool $structure = false): ?string
    {
        $status = (string)($cols['status'] ?? $before['status'] ?? '');
        if (!in_array($status, self::POSTED, true)) return null;
        $date = substr((string)($cols['expense_date'] ?? $before['expense_date'] ?? ''), 0, 10);
        if (!ClosedBooks::isClosed($closedBefore, $date)) return null;
        $wasPosted = !$create && in_array((string)($before['status'] ?? ''), self::POSTED, true);
        $booksChange = $create || !$wasPosted || $structure || (bool)array_intersect(array_keys($set), self::BOOKS);
        if (!$booksChange) return null;
        return ClosedBooks::refusal($date);
    }

    /**
     * Apply a change to one expense (or create one when $expenseId is null).
     * @return array{ok: bool, expense_id: int, action: string, changed: list<string>, noop: bool,
     *               duplicates: array, reposted: bool, line_item_id?: int, allocations?: array, message?: string}
     * @throws InvalidArgumentException on a bad value, Exception when the expense is missing or locked
     */
    /**
     * A refusal message when this payment method cannot fund a posted receipt, else null. Known: the app's list
     * (EXPENSE_PAYMENT_METHODS) plus the spellings LedgerSyncService::fundingCodeFor already understands.
     */
    public static function paymentMethodProblem($method): ?string
    {
        $pm = trim((string)preg_replace('/[\s\-]+/', '_', strtolower(trim((string)$method))), '_');
        if ($pm === '') {
            return 'Choose how this was paid before it is approved.';
        }
        $known = array_merge(EXPENSE_PAYMENT_METHODS, ['credit', 'visa', 'mastercard', 'amex', 'card', 'paid_personally', 'personal_card', 'debit_card']);
        if (in_array($pm, $known, true) || strpos($pm, 'debit') !== false || strpos($pm, 'credit') !== false) {
            return null;
        }
        return 'That payment method is not one this system knows. Choose how this was paid.';
    }

    public function apply(?int $expenseId, array $changes, array $actor, string $source, array $opts = []): array
    {
        $create = !$expenseId;
        $delete = !empty($changes[self::DELETE]);
        $before = [];
        if (!$create) {
            $before = $this->row((int)$expenseId);
            if (!$before) throw new Exception('Expense not found');
            if (isset($opts['only_if']) && is_callable($opts['only_if']) && !$opts['only_if']($before)) {
                return self::result((int)$expenseId, 'none', [], true, ['message' => 'Nothing to change']);
            }
        }
        $transition = (string)($opts['transition'] ?? '');
        // Re-open is narrow: an approved receipt back to draft, carrying only its status and a note (Codex review 2026-10-15).
        if ($transition === 'reopen') {
            if ($create || ($before['status'] ?? '') !== 'approved' || array_diff(array_keys($changes), ['status', 'notes'])
                || ($changes['status'] ?? null) !== 'draft') {
                throw new InvalidArgumentException('Re-open takes an approved receipt back to draft, with a note, and nothing else');
            }
        }

        // Un-merge is as narrow: a rejected receipt back to a waiting status, with its old rejection fields, nothing else.
        if ($transition === 'unmerge') {
            if ($create || ($before['status'] ?? '') !== 'rejected' || array_diff(array_keys($changes), self::UNMERGE_FIELDS)
                || !in_array($changes['status'] ?? null, self::OPEN, true)) {
                throw new InvalidArgumentException('Split off takes a set-aside copy back to waiting, and nothing else');
            }
        }

        // ── 1. Validate and normalise ─────────────────────────────────────────
        $cols = [];
        foreach ($changes as $k => $v) {
            if (in_array($k, self::COLUMNS, true)) $cols[$k] = self::normalise($k, $v);
        }
        if ($this->hasColumn('amount')) $cols = self::withDerivedSubtotal($before, $cols, $create);
        $cols = $this->withoutMissingColumns($cols);
        if (array_key_exists('status', $cols)) {
            $allowed = self::TRANSITIONS[$transition] ?? null;
            if (!in_array($cols['status'], self::OPEN, true) && $cols['status'] !== $allowed) {
                unset($cols['status']);          // only the audited path may close a receipt — keep what it is
            }
            // Re-opening an approved/sent receipt (back to draft/pending) also needs its audited path —
            // a plain edit carrying status 'draft' reversed its books (review 2026-10-12).
            if (!$create && $allowed === null && in_array($cols['status'] ?? null, self::OPEN, true)
                && !in_array((string)($before['status'] ?? ''), self::OPEN, true)) {
                unset($cols['status']);
            }
        }
        $set = $create ? $cols : self::diff($before, $cols);
        $linesChange = array_key_exists('line_items', $changes) || !empty($changes['line_item']) || !empty($changes['line_items_from']);
        $splitChange = array_key_exists('allocations', $changes) && $this->split->ready();
        if ($splitChange && empty($changes['allocations']) && ($create || !$this->split->hasSplit((int)$expenseId))) {
            $splitChange = false;                // "split off" on a receipt that isn't split: nothing to do
        }

        $locked = !$create && (($before['status'] ?? '') === 'forwarded' || (int)($before['forwarded_to_accounting'] ?? 0) === 1);
        if ($locked && empty($opts['allow_locked']) && ($delete || $linesChange || $splitChange || array_intersect(array_keys($set), array_merge(self::MONEY, ['status'])))) {
            throw new Exception('This expense has been sent to accounting and can no longer be edited');
        }
        if (!$delete && !$set && !$linesChange && !$splitChange) {
            return self::result((int)$expenseId, 'none', [], true);
        }
        // A receipt dated in a filed year never reaches the books (see closedYearProblem()); an explicit override exists for history builders.
        // Deleting a posted receipt dated in a filed year counts as a books change too: its reversal would land in the open period while the filed year keeps the charge (Codex nightly 2026-11-30).
        if (empty($opts['allow_closed_year']) && ($why = self::closedYearProblem(ClosedBooks::before($this->db), $before, $cols, $set, $create, $linesChange || $splitChange || $delete))) {
            throw new ClosedPeriodException($why);
        }
        // GST that can't be right (owner, 2026-10-19: "surely if the gst is obviously wrong the receipt shouldnt
        // save"; #114, a $2.61 coffee read as $5.00 GST, failed the nightly posting for months). TaxCheck:
        //   impossible — a person's edit is refused; a NEW receipt (phone / email / desktop capture, which save as the
        //                person too) is kept as a flagged draft so a capture is never lost; approving / sending it
        //                is refused for everyone, so it can't reach the books;
        //   high       — above this company's GST rate but possible (out-of-province HST): saved, flagged.
        if (!$delete && ($create || array_intersect(array_keys($set), ['gst_amount', 'pst_amount', 'total', 'status']))) {
            $after0 = array_merge($before, $cols);
            $tc = self::taxCheck($after0, $this->gstRate());
            if ($tc['level'] === 'impossible' && (in_array((string)($after0['status'] ?? ''), self::POSTED, true)
                                                   || (!$create && ($actor['kind'] ?? 'user') === 'user'))) {
                throw new InvalidArgumentException($tc['message']);
            }
            $flags = self::withTaxFlag((string)($after0['anomaly_flags'] ?? ''), $tc['level']);
            if ($flags !== (string)($before['anomaly_flags'] ?? '') || $create) {
                $cols['anomaly_flags'] = $flags;
                $set = $create ? $cols : self::diff($before, $cols);
            }
        }

        // How it was paid decides which ledger account funds the receipt (LedgerSyncService::fundingCodeFor): blank posts to
        // chequing, an unknown word posts to chequing, and an app's silent default posted as a fact (2026-11-26 receipt-flow
        // review). So a receipt cannot become approved / sent, and a posted one cannot lose its method, without a known one.
        // Drafts, pending and rejected rows may be blank (the owner has not said yet). Other edits to an old blank approved
        // row are not blocked: only the approve / send transition and a change to the method itself are checked.
        if (!$delete && empty($opts['allow_blank_payment']) && ($create || array_intersect(array_keys($set), ['payment_method', 'status']))) {
            $after1 = array_merge($before ?? [], $cols);
            if (in_array((string)($after1['status'] ?? ''), self::POSTED, true)
                && ($why = self::paymentMethodProblem($after1['payment_method'] ?? null))) {
                throw new InvalidArgumentException($why);
            }
        }
        // ── 2. Write ─────────────────────────────────────────────────────────
        $own = !$this->db->inTransaction();
        if ($own) $this->db->beginTransaction();
        $extra = [];
        $lineBefore = null; $lineAfter = null;
        try {
            // Conditional background writes must test their never-touch rule in the same
            // transaction as the write. Lock parent first, then both child ranges: on InnoDB
            // this also prevents a new line/allocation appearing between this test and replace.
            if (!$create && isset($opts['locked_if']) && is_callable($opts['locked_if'])) {
                $snapshot = $this->lockedSnapshot((int)$expenseId);
                if (!$opts['locked_if']($snapshot)) {
                    if ($own) $this->db->commit();
                    return self::result((int)$expenseId, 'none', [], true, ['message' => 'Nothing to change']);
                }
                $before = $snapshot['expense'];
            }
            $splitBefore = !$create && $this->split->ready() ? $this->split->forExpense((int)$expenseId) : [];
            $linesBefore = !$create ? $this->lineSummary((int)$expenseId) : null;
            if ($delete) {
                // The posted entry is reversed (append-only) inside the same transaction as the delete
                // — posting joins it — so a failed delete no longer leaves the receipt with its entry
                // already reversed (review 2026-10-12). Strict: a reversal that fails (e.g. a locked
                // month) refuses the delete; it used to be swallowed and the entry left live (2026-10-13).
                try {
                    $this->hooks->unpost((int)$expenseId, $actor['id'] ?? null, 'receipt deleted', true);
                } catch (RuntimeException $e) {
                    throw new RuntimeException('Not deleted: its entry in the books couldn\'t be reversed (' . $e->getMessage() . ').', 0, $e);
                }
                $id = (int)$expenseId;
                $action = 'delete';
                // One of several receipts on a bank line: off the line, which then books what's left (Codex re-review 2026-10-16).
                require_once APP_ROOT . '/Modules/Accounting/Services/BankLineReceipts.php';
                $was = (new BankLineReceipts($this->db))->forget($id);
                if ($was !== null) {
                    require_once APP_ROOT . '/Modules/Accounting/Services/LedgerService.php';
                    (new LedgerService($this->db))->settleGroupLine($was, $actor['id'] ?? null);
                }
                if (function_exists('reverseLineItemInventory')) reverseLineItemInventory($this->db, $id);
                if ($this->split->ready()) $this->split->clear($id);
                // Plain statement, id cast to int: on production a PREPARED delete here fails with MySQL 1615 ("needs to be re-prepared")
                // because the table has four foreign-key children (2026-10-26, #490); the same delete run plainly works.
                $this->db->exec('DELETE FROM expenses WHERE id = ' . (int)$id);
                $this->audit($id, 'delete', $source, $actor, array_keys($before), self::auditValues($before), [], null);
                if ($own) $this->db->commit();
                return self::result($id, 'delete', [], false);
            }

            if ($create) {
                $cols += ['status' => 'draft'];
                $id = $this->insert($cols);
                $action = 'create';
            } else {
                $id = (int)$expenseId;
                if ($set) $this->update($id, $set);
                $action = self::actionFor($transition, $set, $linesChange, $splitChange);
            }

            if (array_key_exists('line_items', $changes)) {
                $items = is_array($changes['line_items']) ? $changes['line_items'] : [];
                if (!$create && !empty($opts['keep_linked'])) {
                    // A re-scan: only the unlinked (OCR) lines are replaced; product-linked ones were checked by hand.
                    $this->db->prepare("DELETE FROM expense_line_items WHERE expense_id = ? AND product_id IS NULL")->execute([$id]);
                } elseif (!$create) {
                    if (function_exists('reverseLineItemInventory')) reverseLineItemInventory($this->db, $id);
                    $this->db->prepare("DELETE FROM expense_line_items WHERE expense_id = ?")->execute([$id]);
                }
                if ($items) saveLineItems($this->db, $id, $items);
            }
            if (!empty($changes['line_item'])) {
                [$lineBefore, $lineAfter] = $this->lineOp($id, (array)$changes['line_item']);
                if ($lineAfter) $extra['line_item_id'] = (int)$lineAfter['id'];
            }
            if (!empty($changes['line_items_from'])) {
                $extra['lines_moved'] = $this->moveLines((int)$changes['line_items_from'], $id);
            }

            $allocations = null;
            if ($splitChange) {
                $choices = is_array($changes['allocations']) ? $changes['allocations'] : [];
                if ($choices) {
                    $allocations = $this->split->save($id, $choices, $actor['id'] ?? null, ($actor['kind'] ?? 'user') === 'penny' ? 'penny' : 'owner');
                } else {
                    $this->split->clear($id);    // the split ends: the receipt's own job and category again
                    $allocations = [];
                }
                $extra['allocations'] = $allocations;
                if (self::splitSummary($splitBefore) == self::splitSummary($allocations)) {
                    $splitChange = false;        // saved again as it was: not a change (no audit, no re-post)
                    unset($extra['allocations']);
                }
            } elseif ($splitBefore && ($linesChange || array_intersect(array_keys($set), ['total', 'gst_amount', 'pst_amount', 'accounting_category', 'job_id']))) {
                $extra['allocations'] = $this->split->rebalance($id, $actor['id'] ?? null);
                if (self::splitSummary($splitBefore) == self::splitSummary($extra['allocations'])) unset($extra['allocations']);
            }
            if (!$create && !$set && !$linesChange && !$splitChange) {
                if ($own) $this->db->commit();
                return self::result($id, 'none', [], true);
            }
            if (!$create) $action = self::actionFor($transition, $set, $linesChange, $splitChange);

            $after = $this->row($id);
            $changed = array_keys($set);
            if ($linesChange) $changed[] = 'lines';
            if ($splitChange) $changed[] = 'allocations';

            $wasPosted = !$create && in_array($before['status'] ?? '', self::POSTED, true);
            $isPosted = in_array($after['status'] ?? '', self::POSTED, true);
            $booksChanged = ($linesChange && $splitBefore) || $splitChange || isset($extra['allocations'])
                         || (bool)array_intersect(array_keys($set), self::BOOKS);
            $repost = $wasPosted && $isPosted && $booksChanged;
            $unpost = $wasPosted && !$isPosted;
            // The books change joins this write's transaction, strictly: a failure throws and nothing is saved.
            // Inside a caller's transaction that was already so (Fable review 2026-10-13); when the gate owned the
            // transaction the receipt committed first and a failed repost/reversal was only logged, leaving the
            // books on the old receipt with no runner to repair it (Codex nightly 2026-11-05). Same rule as delete.
            $userId = $actor['id'] ?? null;
            $reposted = false;
            if ($repost) {
                $reposted = $this->hooks->repost($id, $userId, 'receipt changed after posting (' . $source . ')', true);
            } elseif ($unpost) {
                $this->hooks->unpost($id, $userId, 'receipt ' . ($after['status'] ?? 'changed') . ' after posting', true);
            }

            $this->audit($id, $action, $source, $actor, $changed,
                $create ? [] : self::auditValues(array_intersect_key($before, $set)) + ($linesChange ? ['lines' => $linesBefore] : []) + ($splitChange ? ['allocations' => self::splitSummary($splitBefore)] : []),
                self::auditValues($set) + ($linesChange ? ['lines' => $this->lineSummary($id)] : []) + (isset($extra['allocations']) ? ['allocations' => self::splitSummary($extra['allocations'])] : []),
                $repost ? 'books re-posted' : ($unpost ? 'posted entry reversed' : null));
            if ($own) $this->db->commit();
        } catch (Throwable $e) {
            if ($own && $this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }

        // ── 3. After: facts, duplicates, learning, books ─────────────────────
        $result = self::result($id, $action, $changed, false, $extra);
        $raw = trim((string)($after['raw_ocr_json'] ?? ''));
        if ($raw !== '' && ($create || $linesChange || array_intersect($changed, ['raw_ocr_json', 'expense_date', 'vendor_id', 'vendor_name_raw', 'total']))) {
            $this->hooks->facts($id);
        }
        if ($create || array_intersect($changed, ['total', 'expense_date', 'vendor_id', 'vendor_name_raw', 'receipt_media_id'])) {
            $result['duplicates'] = $this->hooks->duplicates($id);
        }
        if ($create || array_intersect($changed, ['total', 'expense_date', 'status'])) {
            $this->hooks->chase($id);   // a receipt Penny was chasing (missing-receipt item) may just have arrived
        }
        // A date the reader can't have read right (handwritten): the bank line's date, or a flag (ReceiptDateCheck).
        if ($source !== 'date_check' && ($create || array_intersect($changed, ['total', 'expense_date']))) {
            $this->hooks->dateCheck($id);
        }
        // Its product lines against the shared catalogue (ReceiptCatalogService, migration 1378).
        if ($create || $linesChange || array_intersect($changed, ['accounting_category', 'vendor_id', 'vendor_name_raw'])) {
            $this->hooks->catalog($id);
        }
        $this->learn($id, $create, $before, $after, $changed, $changes, $actor, $source, $opts, $lineBefore, $lineAfter, $extra);
        // A receipt dated in a filed year is filed and traced to its bank line by itself (Tim, 2026-11-06), after the
        // learning above so the saved values teach first. Not from the filing itself (it is no longer open by then).
        if (!in_array($source, ['file_booked', 'file_undo'], true) && ($create || array_intersect($changed, ['total', 'expense_date', 'status', 'raw_ocr_json']))
            && in_array((string)($after['status'] ?? ''), ['draft', 'pending_approval'], true)
            && ClosedBooks::dateIsClosed($this->db, $after['expense_date'] ?? '')) {
            $this->hooks->closedYear($id);
        }

        if ($repost) {
            $result['reposted'] = $reposted;
            // Not posted yet, or migration 1131 missing: saved, and the books follow at the nightly sync.
            if (!$reposted) $result['repost_failed'] = true;
        }
        return $result;
    }

    /** State protected until this transaction commits; FOR UPDATE is unsupported by SQLite tests. */
    private function lockedSnapshot(int $id): array
    {
        $lock = $this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
        $expense = $this->db->prepare('SELECT * FROM expenses WHERE id = ?' . $lock);
        $expense->execute([$id]);
        $row = $expense->fetch(PDO::FETCH_ASSOC) ?: [];
        if (!$row) throw new Exception('Expense not found');

        // Line values too, so a locked_if can tell a person's edit to an existing line from no change (Codex review 2026-11-05).
        $lines = $this->db->prepare('SELECT id, product_id, name, quantity, unit_price, line_total FROM expense_line_items WHERE expense_id = ? ORDER BY sort_order, id' . $lock);
        $lines->execute([$id]);
        $allocationRows = [];
        if ($this->split->ready()) {
            $allocations = $this->db->prepare('SELECT id FROM expense_line_allocations WHERE expense_id = ? ORDER BY id' . $lock);
            $allocations->execute([$id]);
            $allocationRows = $allocations->fetchAll(PDO::FETCH_ASSOC);
        }
        return ['expense' => $row, 'lines' => $lines->fetchAll(PDO::FETCH_ASSOC),
                'allocations' => $allocationRows];
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Learning — each signal once per change
    // ─────────────────────────────────────────────────────────────────────────

    private function learn(int $id, bool $create, array $before, array $after, array $changed, array $changes, array $actor,
                           string $source, array $opts, ?array $lineBefore, ?array $lineAfter, array $extra): void
    {
        $person = ($actor['kind'] ?? 'user') === 'user';
        if ($create && !empty($opts['ocr_parsed']) && trim((string)($after['raw_ocr_json'] ?? '')) !== '') {
            $this->hooks->storeBaseline($id, $opts['ocr_parsed']);
        }
        if (!empty($opts['learn_lines']) && trim((string)($after['raw_ocr_json'] ?? '')) !== '') {
            $this->hooks->learnLines($id, $after, (array)$opts['learn_lines']);
        }
        if (!empty($changes['line_item'])) {
            $this->hooks->learnLineOp((string)($changes['line_item']['op'] ?? ''), $lineBefore, $lineAfter, $after);
        }
        if (!empty($opts['price_intel']) && !empty($changes['line_items']) && !empty($after['vendor_id'])) {
            $this->hooks->priceIntel($id, (int)$after['vendor_id'], (array)$changes['line_items'], (string)$after['expense_date']);
        }
        $nowConfirmed = in_array($after['status'] ?? '', self::POSTED, true) && ($create || !in_array($before['status'] ?? '', self::POSTED, true));
        if ($nowConfirmed) {
            $this->hooks->learnConfirmed($id, isset($opts['learn_baseline']) && is_array($opts['learn_baseline']) ? $opts['learn_baseline'] : null);
            // Reconciliation: link it to its ONE exact bank / card line, so the nightly posting books the purchase once.
            $this->hooks->linkBank($id, $after);
        }
        // A posted receipt moved to another vendor: what it taught the old one goes back, the new one learns it.
        if (!$create && !$nowConfirmed && in_array($after['status'] ?? '', self::POSTED, true) && in_array($before['status'] ?? '', self::POSTED, true)
            && !empty($before['vendor_id']) && !empty($after['vendor_id']) && (int)$before['vendor_id'] !== (int)$after['vendor_id']) {
            $this->hooks->vendorCorrected($id, (int)$before['vendor_id']);
        }
        // An owner's or manager's phone save is their confirmation: it teaches now, once (claimReceiptLearning).
        if (!$nowConfirmed && $create && !empty($opts['learn_now']) && ($after['status'] ?? '') === 'pending_approval') {
            $this->hooks->learnConfirmed($id, null, false, true);
        }
        if (array_key_exists('allocations', $changes) && !empty($extra['allocations']) && ($person || ($actor['kind'] ?? '') === 'penny')) {
            $this->hooks->learnSplit($id, $extra['allocations']);
        }
        if (!$create && $person && in_array('accounting_category', $changed, true) && $source !== 'bank_desk') {
            $this->hooks->learnBank($id, $after, $actor['id'] ?? null);
        }
        // A person changed what the receipt said: one lesson per field (head_lessons, migration 1348).
        // Penny's card records against her own suggestion (BookkeeperDeskService::decide) instead.
        $overridden = array_values(array_intersect($changed, self::LESSON_FIELDS));
        if (array_key_exists('allocations', $changes) && in_array('allocations', $changed, true)) $overridden[] = 'allocations';
        if (!$create && $person && $overridden && !in_array($source, self::LESSON_SKIP_SOURCES, true)) {
            $this->hooks->lessons($id, $before, $after, $overridden, $actor['id'] ?? null, $source, $extra['allocations'] ?? null);
        }
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Writing
    // ─────────────────────────────────────────────────────────────────────────

    private function row(int $id): array
    {
        $s = $this->db->prepare("SELECT * FROM expenses WHERE id = ?");
        $s->execute([$id]);
        return $s->fetch(PDO::FETCH_ASSOC) ?: [];
    }

    private function insert(array $cols): int
    {
        $names = array_keys($cols);
        $sql = "INSERT INTO expenses (" . implode(', ', $names) . ") VALUES (" . implode(', ', array_fill(0, count($names), '?')) . ")";
        $this->exec($sql, array_values($cols));
        return (int)$this->db->lastInsertId();
    }

    private function update(int $id, array $set): void
    {
        if ($this->hasColumn('updated_at')) $set['updated_at'] = date('Y-m-d H:i:s');
        $sets = implode(', ', array_map(function ($c) { return "{$c} = ?"; }, array_keys($set)));
        $this->exec("UPDATE expenses SET {$sets} WHERE id = ?", array_merge(array_values($set), [$id]));
    }

    /** MySQL 1615 ("needs to be re-prepared") on this host's short table cache: re-prepare once. */
    private function exec(string $sql, array $params): void
    {
        try {
            $this->db->prepare($sql)->execute($params);
        } catch (PDOException $e) {
            if (strpos($e->getMessage(), '1615') === false) throw $e;
            $this->db->prepare($sql)->execute($params);
        }
    }

    /** A column that arrived with a later migration: written when it exists, never fatal before. */
    private const OPTIONAL = ['line_items_source', 'asset_tag', 'source', 'shareholder_account'];

    private function withoutMissingColumns(array $cols): array
    {
        foreach (self::OPTIONAL as $c) {
            if (array_key_exists($c, $cols) && !$this->hasColumn($c)) unset($cols[$c]);
        }
        return $cols;
    }

    private function hasColumn(string $col): bool
    {
        $seen = &$this->columns;
        $key = $col;
        if (!array_key_exists($key, $seen)) {
            try {
                $this->db->query("SELECT {$col} FROM expenses LIMIT 0");
                $seen[$key] = true;
            } catch (Throwable $e) {
                $seen[$key] = false;
            }
        }
        return $seen[$key];
    }

    /** One line: add / update / delete. @return array{0: ?array, 1: ?array} the line before and after */
    private function lineOp(int $expenseId, array $op): array
    {
        $kind = (string)($op['op'] ?? '');
        $before = null;
        if ($kind !== 'add') {
            $s = $this->db->prepare("SELECT * FROM expense_line_items WHERE id = ? AND expense_id = ?");
            $s->execute([(int)($op['id'] ?? 0), $expenseId]);
            $before = $s->fetch(PDO::FETCH_ASSOC) ?: null;
            if (!$before) throw new Exception('Line item not found');
        }
        $name = trim((string)($op['name'] ?? ($before['name'] ?? '')));
        if ($kind !== 'delete' && $name === '') throw new InvalidArgumentException('Item name required');
        if ($kind === 'add') {
            $sort = $this->db->prepare("SELECT COALESCE(MAX(sort_order), -1) + 1 FROM expense_line_items WHERE expense_id = ?");
            $sort->execute([$expenseId]);
            $productId = !empty($op['product_id']) ? (int)$op['product_id'] : null;
            $qty = (float)($op['quantity'] ?? 1);
            $this->db->prepare("INSERT INTO expense_line_items (expense_id, product_id, name, quantity, unit_price, line_total, sku_raw, sort_order)
                                VALUES (?, ?, ?, ?, ?, ?, ?, ?)")
               ->execute([$expenseId, $productId, $name, $qty, $op['unit_price'] ?? null, round((float)($op['line_total'] ?? 0), 2),
                          $op['sku_raw'] ?? null, (int)$sort->fetchColumn()]);
            $newId = (int)$this->db->lastInsertId();
            if ($productId && function_exists('updateProductInventory')) updateProductInventory($this->db, $productId, $qty);
            return [null, $this->lineRow($newId)];
        }
        if ($kind === 'update') {
            $qty = array_key_exists('quantity', $op) ? (float)$op['quantity'] : (float)$before['quantity'];
            $unit = array_key_exists('unit_price', $op) ? ($op['unit_price'] === null || $op['unit_price'] === '' ? null : (float)$op['unit_price'])
                                                        : ($before['unit_price'] !== null ? (float)$before['unit_price'] : null);
            $total = array_key_exists('line_total', $op) ? (float)$op['line_total'] : (float)$before['line_total'];
            $this->db->prepare("UPDATE expense_line_items SET name = ?, quantity = ?, unit_price = ?, line_total = ? WHERE id = ?")
               ->execute([$name, $qty, $unit, $total, (int)$before['id']]);
            if ($name !== (string)$before['name']) {
                // A renamed line is another product: its catalogue link / "not this" goes, the catalogue hook matches it again.
                try {
                    $this->db->prepare("UPDATE expense_line_items SET catalog_product_id = NULL, catalog_match = NULL, catalog_suggested_id = NULL, catalog_score = NULL WHERE id = ?")
                             ->execute([(int)$before['id']]);
                } catch (PDOException $e) { /* before migration 1378 */ }
            }
            if (!empty($before['product_id']) && function_exists('updateProductInventory')) {
                updateProductInventory($this->db, (int)$before['product_id'], $qty - (float)$before['quantity']);
            }
            return [$before, $this->lineRow((int)$before['id'])];
        }
        if ($kind === 'delete') {
            if (!empty($before['product_id']) && function_exists('updateProductInventory')) {
                updateProductInventory($this->db, (int)$before['product_id'], -(float)$before['quantity']);
            }
            $this->db->prepare("DELETE FROM expense_line_items WHERE id = ?")->execute([(int)$before['id']]);
            return [$before, null];
        }
        throw new InvalidArgumentException('Unknown line change');
    }

    private function lineRow(int $id): ?array
    {
        $s = $this->db->prepare("SELECT * FROM expense_line_items WHERE id = ?");
        $s->execute([$id]);
        return $s->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** A copy's lines move to the kept receipt when that has none. @return bool moved */
    private function moveLines(int $fromId, int $toId): bool
    {
        try {
            $c = $this->db->prepare("SELECT COUNT(*) FROM expense_line_items WHERE expense_id = ?");
            $c->execute([$toId]);
            if ((int)$c->fetchColumn() > 0) return false;
            $u = $this->db->prepare("UPDATE expense_line_items SET expense_id = ? WHERE expense_id = ?");
            $u->execute([$toId, $fromId]);
            return $u->rowCount() > 0;
        } catch (PDOException $e) {
            return false;
        }
    }

    private function lineSummary(int $id): ?string
    {
        try {
            $s = $this->db->prepare("SELECT COUNT(*) AS n, COALESCE(SUM(line_total), 0) AS t FROM expense_line_items WHERE expense_id = ?");
            $s->execute([$id]);
            $r = $s->fetch(PDO::FETCH_ASSOC);
            return (int)$r['n'] . ' lines · $' . number_format((float)$r['t'], 2);
        } catch (Throwable $e) {
            return null;
        }
    }

    private function audit(int $id, string $action, string $source, array $actor, array $fields, array $before, array $after, ?string $note): void
    {
        if ($this->auditMissing) return;              // before migration 1233: said once, not per change
        try {
            $this->db->prepare("INSERT INTO expense_change_log (expense_id, action, source, actor_user_id, actor_kind, fields, before_text, after_text, note, created_at)
                                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
               ->execute([$id, $action, mb_substr($source, 0, 40), $actor['id'] ?? null, mb_substr((string)($actor['kind'] ?? 'user'), 0, 20),
                          mb_substr(implode(',', $fields), 0, 500), $before ? json_encode($before) : null, $after ? json_encode($after) : null,
                          $note, date('Y-m-d H:i:s')]);
        } catch (Throwable $e) {
            if (stripos($e->getMessage(), 'expense_change_log') !== false) $this->auditMissing = true;
            error_log('ExpenseGate audit (expense ' . $id . ', ' . $source . '): ' . $e->getMessage());   // before migration 1233
        }
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Pure (unit tested)
    // ─────────────────────────────────────────────────────────────────────────

    public const TAX_FLAG_WRONG = 'GST_WRONG';
    public const TAX_FLAG_CHECK = 'GST_CHECK';
    /** The highest sales tax that can sit on a Canadian receipt as GST/HST (HST 15%) — above it is impossible. */
    public const MAX_SALES_TAX = 0.15;

    /**
     * A receipt with a total but no subtotal gets subtotal = total − GST − PST (2026-11-06). 77 stored receipts
     * had amount 0.00 beside a read total and taxes (42 Chevron), so their pre-tax items could never be checked
     * against the subtotal; the phone capture path already derived it (ReceiptCaptureService), other paths did not.
     * On a create (an empty or 0.00 subtotal); on an edit only while the receipt is open, only when the edit touches
     * the total or taxes, and never when it sends a subtotal itself (a person's explicit 0 stands; a posted receipt's
     * books never move by this — Codex review 2026-11-06). Only when the result is positive. PURE.
     */
    public static function withDerivedSubtotal(array $before, array $cols, bool $create): array
    {
        if (!$create) {
            if (array_key_exists('amount', $cols) || !array_intersect(array_keys($cols), ['gst_amount', 'pst_amount', 'total'])) return $cols;
            if (!in_array((string)($cols['status'] ?? $before['status'] ?? ''), self::OPEN, true)) return $cols;
        }
        $after = array_merge($before, $cols);
        if (!array_key_exists('total', $after) || (float)($after['amount'] ?? 0) > 0) return $cols;
        $sub = round((float)$after['total'] - (float)($after['gst_amount'] ?? 0) - (float)($after['pst_amount'] ?? 0), 2);
        if ($sub > 0 && (float)$after['total'] > 0) $cols['amount'] = $sub;
        return $cols;
    }

    /**
     * Is this receipt's GST possible? (regions skill CA: GST above the rate × the pre-tax subtotal can't come
     * from GST alone; less is normal — zero-rated groceries, deposits.) Rounding allowance: 2¢ or 1%. PURE.
     * @return array{level: ?string, message: ?string}   level: null | 'high' | 'impossible'
     */
    public static function taxCheck(array $row, float $gstRate = 0.05): array
    {
        $total = round((float)($row['total'] ?? 0), 2);
        $gst = round((float)($row['gst_amount'] ?? 0), 2);
        $pst = round((float)($row['pst_amount'] ?? 0), 2);
        if ($total <= 0 || $gst <= 0) return ['level' => null, 'message' => null];
        $net = round($total - $gst - $pst, 2);
        $slack = static fn($x) => max(0.02, 0.01 * $x);
        if ($net <= 0 || $gst > self::MAX_SALES_TAX * $net + $slack($net)) {
            return ['level' => 'impossible', 'message' => 'The GST ($' . number_format($gst, 2) . ") can't be right for a $" . number_format($total, 2)
                . ' receipt — at ' . rtrim(rtrim(number_format($gstRate * 100, 1), '0'), '.') . '% it would be about $' . number_format($gstRate * $total / (1 + $gstRate), 2) . '. Check the GST on the paper.'];
        }
        if ($gst > $gstRate * $net + $slack($net)) {
            return ['level' => 'high', 'message' => 'The GST is more than ' . rtrim(rtrim(number_format($gstRate * 100, 1), '0'), '.') . '% of the subtotal — fine for HST from another province, otherwise check it.'];
        }
        return ['level' => null, 'message' => null];
    }

    /** anomaly_flags with the GST flag for $level (and only that one). PURE. */
    public static function withTaxFlag(string $flags, ?string $level): string
    {
        $list = array_values(array_filter(array_map('trim', explode(',', strtoupper($flags))), fn($f) => $f !== '' && $f !== self::TAX_FLAG_WRONG && $f !== self::TAX_FLAG_CHECK));
        if ($level === 'impossible') $list[] = self::TAX_FLAG_WRONG;
        if ($level === 'high') $list[] = self::TAX_FLAG_CHECK;
        return implode(',', $list);
    }

    private ?float $gstRateCache = null;

    private function gstRate(): float
    {
        if ($this->gstRateCache === null) {
            try {
                if (!class_exists('TaxEngine')) require_once dirname(__DIR__, 2) . '/Accounting/Services/TaxEngine.php';
                $this->gstRateCache = TaxEngine::configuredGstRate($this->db);   // the rate on the paper: a non-registrant still pays it, so a 5% GST line is not 'high' or 'wrong'
            } catch (Throwable $e) {
                $this->gstRateCache = 0.05;
            }
        }
        return $this->gstRateCache;
    }

    /** A column's value as it is stored. @throws InvalidArgumentException */
    public static function normalise(string $col, $v)
    {
        if (in_array($col, self::MONEY_COLS, true)) {
            if ($v === null || $v === '') return 0.0;
            if (!is_numeric($v) || !is_finite((float)$v)) throw new InvalidArgumentException("That amount isn't a number");
            return round((float)$v, 2);
        }
        if (in_array($col, self::INTS, true)) return $v === null || $v === '' || (int)$v === 0 ? null : (int)$v;
        if (in_array($col, self::INTS_NOT_NULL, true)) return (int)$v;
        if (in_array($col, self::FLOATS, true)) return $v === null || $v === '' || (float)$v == 0.0 ? null : (float)$v;
        if ($col === 'expense_date') {
            $d = substr(trim((string)$v), 0, 10);
            $dt = DateTime::createFromFormat('Y-m-d', $d);
            if (!$dt || $dt->format('Y-m-d') !== $d) throw new InvalidArgumentException("That date isn't valid");
            return $d;
        }
        if (in_array($col, ['approved_at', 'forwarded_at'], true)) return $v === 'now' ? date('Y-m-d H:i:s') : ($v === '' ? null : $v);
        if ($v === null) return null;
        if (in_array($col, ['raw_ocr_json', 'notes', 'description'], true)) return (string)$v;
        $t = trim((string)$v);
        return $t === '' ? null : $t;
    }

    /** The columns whose value really changes. */
    public static function diff(array $before, array $cols): array
    {
        $out = [];
        foreach ($cols as $k => $v) {
            $old = $before[$k] ?? null;
            if (in_array($k, self::MONEY_COLS, true) || in_array($k, self::FLOATS, true)) {
                if ($old === null && $v === null) continue;
                if ($old !== null && $v !== null && abs((float)$old - (float)$v) < 0.005) continue;
                if (in_array($k, self::MONEY_COLS, true) && $old === null && (float)$v == 0.0) continue;
            } elseif (in_array($k, self::INTS, true)) {
                if (($old === null || (int)$old === 0 ? null : (int)$old) === $v) continue;
            } elseif (in_array($k, self::INTS_NOT_NULL, true)) {
                if ((int)$old === (int)$v) continue;
            } elseif ((string)($old ?? '') === (string)($v ?? '')) {
                continue;
            }
            $out[$k] = $v;
        }
        return $out;
    }

    public static function actionFor(string $transition, array $set, bool $lines, bool $split): string
    {
        if ($transition !== '' && isset(self::TRANSITIONS[$transition]) && ($set['status'] ?? null) === self::TRANSITIONS[$transition]) return $transition;
        if ($transition === 'unmerge' && in_array($set['status'] ?? null, self::OPEN, true)) return 'unmerge';
        if (!$set && $split && !$lines) return 'split';
        if (!$set && $lines) return 'lines';
        return 'update';
    }

    /** Values for the audit row — OCR text is too big to keep twice. */
    private static function auditValues(array $vals): array
    {
        if (array_key_exists('raw_ocr_json', $vals)) $vals['raw_ocr_json'] = $vals['raw_ocr_json'] === null ? null : '[OCR text, ' . strlen((string)$vals['raw_ocr_json']) . ' bytes]';
        unset($vals['ocr_parsed_json']);
        return $vals;
    }

    private static function splitSummary(array $allocs): array
    {
        return array_map(function ($a) {
            return ['label' => $a['label'], 'job_id' => $a['job_id'], 'category' => $a['accounting_category'], 'stock' => (bool)$a['is_stock'],
                    'net' => $a['net_amount'], 'gst' => $a['gst_amount'], 'pst' => $a['pst_amount']];
        }, $allocs);
    }

    private static function result(int $id, string $action, array $changed, bool $noop, array $extra = []): array
    {
        return array_merge(['ok' => true, 'expense_id' => $id, 'action' => $action, 'changed' => $changed, 'noop' => $noop,
                            'duplicates' => [], 'reposted' => false], $extra);
    }
}
