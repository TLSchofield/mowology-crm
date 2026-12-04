<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * ClosedBooks — the one resolver for "books closed before" (plan docs/plans/closed-books-per-business-plan.md, step 1).
 * Resolver rows: null, setting only, lock only, both, bad value. Then each routed reader once with the date set (Mowology's
 * behaviour, unchanged) and once with nothing closed (a late filer's behaviour).
 */
class ClosedBooksTest extends TestCase
{
    private function db(?string $setting = null, array $lockedMonths = []): PDO
    {
        ClosedBooks::forget();
        $db = ExpenseGateTestDb::make();
        if ($setting !== null) $db->prepare("INSERT INTO ops_settings (setting_key, setting_value) VALUES ('books_closed_before', ?)")->execute([$setting]);
        foreach ($lockedMonths as [$y, $m]) $db->exec("INSERT INTO accounting_periods (year, month, status) VALUES ($y, $m, 'locked')");
        return $db;
    }

    private function year(int $y, int $months = 12): array
    {
        return array_map(static fn($m) => [$y, $m], range(1, $months));
    }

    // ── The resolver ────────────────────────────────────────────────────

    public function test_resolve_rows_pure(): void
    {
        $this->assertNull(ClosedBooks::resolve(null, null), 'neither: nothing closed');
        $this->assertSame('2026-01-01', ClosedBooks::resolve('2026-01-01', null), 'setting only');
        $this->assertSame('2026-01-01', ClosedBooks::resolve(null, 2025), 'lock only: the day after the last locked year');
        $this->assertSame('2026-01-01', ClosedBooks::resolve('2025-06-30', 2025), 'both: the later');
        $this->assertSame('2027-01-01', ClosedBooks::resolve('2026-01-01', 2026), 'both: the lock is later');
        $this->assertSame('2026-07-01', ClosedBooks::resolve('2026-07-01', 2025), 'both: the setting is later');
        foreach (['garbage', '2026-13-45', '2026/01/01', '01-01-2026', '2026-1-1', '', '   '] as $bad) {
            $this->assertNull(ClosedBooks::resolve($bad, null), "bad value '$bad' counts as no setting");
            $this->assertSame('2026-01-01', ClosedBooks::resolve($bad, 2025), "bad value '$bad' leaves the lock standing");
        }
    }

    public function test_is_closed_pure(): void
    {
        $this->assertFalse(ClosedBooks::isClosed(null, '2025-04-07'), 'nothing closed');
        $this->assertTrue(ClosedBooks::isClosed('2026-01-01', '2025-12-31'));
        $this->assertTrue(ClosedBooks::isClosed('2026-01-01', '2025-12-31 23:59:59'));
        $this->assertFalse(ClosedBooks::isClosed('2026-01-01', '2026-01-01'), 'the closed date itself is open');
        $this->assertFalse(ClosedBooks::isClosed('2026-01-01', ''), 'an unknown date is not closed here');
    }

    public function test_open_from_for_is_the_business_own_start_pure(): void
    {
        $this->assertSame('2026-01-01', ClosedBooks::openFromFor('2026-01-01', '2025-01-01', '2026-11-27'), 'a closed date wins, whatever the journal holds');
        $this->assertSame('2025-04-01', ClosedBooks::openFromFor(null, '2025-04-07', '2026-11-27'), 'else its first journal entry\'s month');
        $this->assertSame('2026-11-01', ClosedBooks::openFromFor(null, null, '2026-11-27'), 'else this month: nothing to close yet');
    }

    public function test_database_rows(): void
    {
        $this->assertNull(ClosedBooks::before($this->db()), 'a fresh business has nothing closed');
        $this->assertSame('2026-01-01', ClosedBooks::before($this->db('2026-01-01')));
        $this->assertSame('2026-01-01', ClosedBooks::before($this->db(null, $this->year(2025))), 'a fully locked year closes through its last day');
        $this->assertNull(ClosedBooks::before($this->db(null, $this->year(2025, 11))), '11 of 12 months locked is not a closed year (same rule as the coverage report)');
        $this->assertSame('2026-01-01', ClosedBooks::before($this->db('2025-06-30', $this->year(2025))));
        $this->assertNull(ClosedBooks::before($this->db('not a date')), 'a bad value is ignored');
    }

    public function test_a_missing_table_is_quiet_but_a_real_failure_is_not(): void
    {
        ClosedBooks::forget();
        $bare = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->assertNull(ClosedBooks::before($bare), 'no settings table yet: nothing closed');
        ClosedBooks::forget();
        $broken = $this->db('2026-01-01');
        $broken->exec('DROP TABLE ops_settings');
        $broken->exec('CREATE TABLE ops_settings (x INTEGER)');   // table exists, column does not: a real failure
        $this->expectException(PDOException::class);
        ClosedBooks::before($broken);
    }

    public function test_cache_pretend_and_forget(): void
    {
        $db = $this->db('2026-01-01');
        $this->assertSame('2026-01-01', ClosedBooks::before($db));
        $db->exec("UPDATE ops_settings SET setting_value = '2027-01-01'");
        $this->assertSame('2026-01-01', ClosedBooks::before($db), 'cached for the request');
        ClosedBooks::forget($db);
        $this->assertSame('2027-01-01', ClosedBooks::before($db));
        ClosedBooks::pretend($db, '2025-01-01');
        $this->assertSame('2025-01-01', ClosedBooks::before($db), 'in memory only');
        $this->assertSame('2027-01-01', (string)$db->query("SELECT setting_value FROM ops_settings")->fetchColumn(), 'nothing was written');
        ClosedBooks::pretend($db, null);
        $this->assertNull(ClosedBooks::before($db));
        $other = $this->db('2026-01-01');
        $this->assertSame('2026-01-01', ClosedBooks::before($other), 'keyed by connection: another business is its own');
    }

    public function test_a_supplied_setting_replaces_the_stored_one_but_the_lock_still_counts(): void
    {
        $db = $this->db('2027-01-01', $this->year(2025));
        ClosedBooks::supplySetting($db, '2026-01-01');
        $this->assertSame('2026-01-01', ClosedBooks::before($db), 'the supplied value, not the stored 2027');
        ClosedBooks::supplySetting($db, '2025-03-01');
        $this->assertSame('2026-01-01', ClosedBooks::before($db), 'the locked 2025 still closes through its last day');
        ClosedBooks::supplySetting($db, null);
        $this->assertSame('2026-01-01', ClosedBooks::before($db), 'no setting supplied: the lock alone');
        $this->assertSame('2027-01-01', (string)$db->query("SELECT setting_value FROM ops_settings")->fetchColumn(), 'nothing was written');
    }

    public function test_the_first_month_is_the_business_own_never_a_constant(): void
    {
        $db = $this->db();
        $this->assertSame(date('Y-m'), ClosedBooks::firstMonth($db), 'no ledger and nothing closed: this month');
        $db->exec("INSERT INTO journal_entries (entry_date, source_type, status) VALUES ('2025-04-07', 'expense', 'posted')");
        ClosedBooks::forget($db);
        $this->assertSame('2025-04', ClosedBooks::firstMonth($db), 'its first journal entry');
        $closed = $this->db('2026-01-01');
        $closed->exec("INSERT INTO journal_entries (entry_date, source_type, status) VALUES ('2025-01-01', 'expense', 'posted')");
        ClosedBooks::forget($closed);
        $this->assertSame('2026-01', ClosedBooks::firstMonth($closed), 'a closed date wins (Mowology: 2026-01)');
    }

    // ── The words ───────────────────────────────────────────────────────

    public function test_the_refusal_is_one_plain_neutral_sentence(): void
    {
        $this->assertSame('This receipt is dated Apr 7, 2025, in a period that is closed.', ClosedBooks::refusal('2025-04-07'));
        $this->assertSame('This receipt is dated Apr 7, 2025, in a period that is closed.', ClosedBooks::refusal('2025-04-07 10:00:00'));
        $this->assertSame('closed_period', ClosedBooks::REFUSAL_CODE);
        foreach ([ClosedBooks::refusal('2025-04-07'), ClosedBooks::filedReason(true), ClosedBooks::filedReason(false)] as $s) {
            $this->assertDoesNotMatchRegularExpression('/\b20\d\d books|your 20|filed year|landscap|crew|lawn|garden/i', $s, 'no year claim, no trade word: ' . $s);
        }
    }

    public function test_the_filing_reasons(): void
    {
        $this->assertSame('Filed: traced to its bank line (already in the books, not booked again)', ClosedBooks::filedReason(true));
        $this->assertSame('Filed: for the record. Nothing was booked.', ClosedBooks::filedReason(false));
        $this->assertStringStartsWith('Filed:', ClosedBooks::filedReason(false), 'readers (expense-save, ExpenseCreateGuard, the expenses page, undo) match the exact prefix Filed:');
        $this->assertStringStartsWith('Filed:', ClosedBooks::filedReason(true), 'the traced reason keeps the Filed: prefix the readers parse');
    }

    // ── Reader: the gate ────────────────────────────────────────────────

    public function test_gate_closed_year_problem_pure(): void
    {
        $this->assertSame(ClosedBooks::refusal('2025-04-07'), ExpenseGate::closedYearProblem('2026-01-01', [], ['status' => 'approved', 'expense_date' => '2025-04-07'], ['status' => 'approved', 'expense_date' => '2025-04-07'], true));
        $this->assertNull(ExpenseGate::closedYearProblem(null, [], ['status' => 'approved', 'expense_date' => '2025-04-07'], ['status' => 'approved', 'expense_date' => '2025-04-07'], true), 'nothing closed: nothing refused');
        $posted = ['status' => 'approved', 'expense_date' => '2025-04-07'];
        $this->assertSame(ClosedBooks::refusal('2025-04-07'), ExpenseGate::closedYearProblem('2026-01-01', $posted, [], [], false, true), 'deleting a posted filed-year receipt is a books change');
        $this->assertNull(ExpenseGate::closedYearProblem('2026-01-01', ['status' => 'pending_approval', 'expense_date' => '2025-04-07'], [], [], false, true), 'deleting a draft never touched the books');
        $this->assertNull(ExpenseGate::closedYearProblem('2026-01-01', [], ['status' => 'pending_approval', 'expense_date' => '2025-04-07'], ['status' => 'pending_approval'], true), 'not a posting status');
        $this->assertNull(ExpenseGate::closedYearProblem('2026-01-01', ['status' => 'approved', 'expense_date' => '2025-04-07'], [], ['notes' => 'x'], false), 'a note on a posted receipt leaves the books alone');
    }

    private function gateKit(?string $closed): array
    {
        ClosedBooks::forget();
        $db = ExpenseGateTestDb::make();
        if ($closed !== null) $db->prepare("INSERT INTO ops_settings (setting_key, setting_value) VALUES ('books_closed_before', ?)")->execute([$closed]);
        ExpenseGateTestDb::lawnboy412($db);
        $db->exec("UPDATE expenses SET expense_date = '2025-04-07' WHERE id = 412");
        return [$db, new ExpenseGate($db, new ExpenseGateHooksSpy())];
    }

    public function test_the_gate_refuses_a_receipt_in_a_closed_period_with_the_machine_code(): void
    {
        [$db, $gate] = $this->gateKit('2026-01-01');
        try {
            $gate->apply(412, ['status' => 'approved'], ['id' => 6, 'kind' => 'user'], 'desktop_approve', ['transition' => 'approve']);
            $this->fail('should be refused');
        } catch (ClosedPeriodException $e) {
            $this->assertSame(ClosedBooks::refusal('2025-04-07'), $e->getMessage());
            $this->assertSame('closed_period', $e->errorCode());
            $this->assertSame(['code' => 'closed_period'], ApiResponse::codeField($e));
            $this->assertTrue(ApiResponse::isSafe($e), 'the phones are shown this message');
        }
        $this->assertSame('pending_approval', (string)$db->query("SELECT status FROM expenses WHERE id = 412")->fetchColumn());
        $this->assertSame([], ApiResponse::codeField(new Exception('x')), 'no code for any other refusal');
    }

    public function test_the_gate_approves_the_same_receipt_when_nothing_is_closed(): void
    {
        [$db, $gate] = $this->gateKit(null);
        $gate->apply(412, ['status' => 'approved'], ['id' => 6, 'kind' => 'user'], 'desktop_approve', ['transition' => 'approve']);
        $this->assertSame('approved', (string)$db->query("SELECT status FROM expenses WHERE id = 412")->fetchColumn(), 'a late filer approves a 2025 receipt');
    }

    // ── Reader: the ledger ──────────────────────────────────────────────

    private function expenseEntry(string $date): array
    {
        return ['entry_date' => $date, 'memo' => 'Receipt', 'source_type' => 'expense', 'source_id' => 412,
                'lines' => [['account_id' => 1, 'debit' => 0, 'credit' => 105.00], ['account_id' => 2, 'debit' => 105.00, 'credit' => 0]]];
    }

    public function test_the_ledger_refuses_automatic_postings_before_the_closed_date_only(): void
    {
        [$db] = $this->gateKit('2026-01-01');
        $ledger = new LedgerService($db);
        $this->assertSame('2026-01-01', $ledger->closedBefore());
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Closed year: expense #412 is dated 2025-04-07, before 2026-01-01');
        $ledger->postEntry($this->expenseEntry('2025-04-07'));
    }

    public function test_the_ledger_posts_a_past_year_for_a_business_with_nothing_closed(): void
    {
        [$db] = $this->gateKit(null);
        $id = (new LedgerService($db))->postEntry($this->expenseEntry('2025-04-07'));
        $row = $db->query("SELECT entry_date, status FROM journal_entries WHERE id = " . (int)$id)->fetch();
        $this->assertSame(['entry_date' => '2025-04-07', 'status' => 'posted'], $row, 'dated in the real month, posted, not re-dated');
    }

    public function test_the_ledger_still_posts_a_closed_date_as_a_manual_or_adjusting_entry(): void
    {
        [$db] = $this->gateKit('2026-01-01');
        $e = $this->expenseEntry('2025-04-07');
        $e['source_type'] = 'manual';
        $this->assertGreaterThan(0, (new LedgerService($db))->postEntry($e), 'manual entries are not affected (unchanged)');
    }

    // ── Reader: filing, trace and Penny ─────────────────────────────────

    public function test_file_as_booked_says_what_is_true(): void
    {
        [$db] = $this->gateKit('2026-01-01');
        $db->exec("UPDATE expenses SET created_by = 2 WHERE id = 412");
        $svc = new ExpenseApprovalService($db);
        $r = $svc->fileAsBooked(412, ['id' => 9]);
        $this->assertTrue($r['success']);
        $this->assertSame('Filed: for the record. Nothing was booked.', (string)$db->query("SELECT rejection_reason FROM expenses WHERE id = 412")->fetchColumn());
        $this->assertSame('rejected', (string)$db->query("SELECT status FROM expenses WHERE id = 412")->fetchColumn(), 'stays rejected: dozens of readers exclude on it');
        $this->assertSame(0, (int)$db->query("SELECT COUNT(*) FROM journal_entries")->fetchColumn(), 'nothing booked');
    }

    public function test_file_as_booked_with_a_traced_line_keeps_the_traced_wording(): void
    {
        [$db] = $this->gateKit('2026-01-01');
        $db->exec("UPDATE expenses SET created_by = 2 WHERE id = 412");
        (new ExpenseApprovalService($db))->fileAsBooked(412, ['id' => 9], ['traced' => true]);
        $this->assertSame(ClosedBooks::filedReason(true), (string)$db->query("SELECT rejection_reason FROM expenses WHERE id = 412")->fetchColumn());
    }

    public function test_nothing_closed_means_nothing_to_file(): void
    {
        [$db] = $this->gateKit(null);
        $db->exec("UPDATE expenses SET created_by = 2 WHERE id = 412");
        $this->expectExceptionMessage('only for a receipt dated in a period that is closed');
        (new ExpenseApprovalService($db))->fileAsBooked(412, ['id' => 9]);
    }

    public function test_trace_and_penny_pure_readers_follow_the_date(): void
    {
        $row = ['status' => 'draft', 'expense_date' => '2025-04-02', 'total' => '9.00', 'payment_method' => 'debit'];
        $this->assertTrue(ClosedYearReceiptTrace::applies($row, '2026-01-01'));
        $this->assertFalse(ClosedYearReceiptTrace::applies($row, null), 'nothing closed: nothing to trace');
        $line = [['transaction_id' => 1, 'amount' => 38.00, 'date' => '2025-04-03']];
        $this->assertNotNull(ClosedYearReceiptTrace::pick($line, 38.00, '2025-04-02', '2026-01-01'));
        $this->assertNull(ClosedYearReceiptTrace::pick($line, 38.00, '2025-04-02', null));
        $this->assertSame(1, ClosedYearReceiptTrace::pick($line, 38.00, '2025-04-02', '2026-01-01')['transaction_id']);
    }

    // ── Reader: month close and coverage start at the business's own month ──

    public function test_month_close_starts_at_the_business_own_first_month(): void
    {
        $db = $this->db('2026-01-01');
        $this->assertSame('2026-01', (new MonthCloseService($db))->firstMonth(), 'Mowology: unchanged');
        $fresh = $this->db();
        $fresh->exec("INSERT INTO journal_entries (entry_date, source_type, status) VALUES ('2025-04-07', 'expense', 'posted')");
        $this->assertSame('2025-04', (new MonthCloseService($fresh))->firstMonth(), 'a late filer: where its own books start');
    }

    public function test_the_receipt_bank_check_looks_at_every_year_when_nothing_is_closed(): void
    {
        $this->assertSame('2026-01-01', ClosedBooks::floor($this->db('2026-01-01')));
        $this->assertSame(ClosedBooks::NO_LIMIT, ClosedBooks::floor($this->db()));
    }
}
