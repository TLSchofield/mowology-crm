<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Tests for ExpenseApprovalService — the audited approve/reject transitions shared by
 * expenses.php (session, web) and receipt-actions.php (JWT, iOS). The self-approval
 * check and the required-reason check are the load-bearing rules here: they're what
 * app/Modules/Expenses/Api/expenses.php's action:update path used to be able to bypass
 * before both clients were routed through this service.
 */
class ExpenseApprovalServiceTest extends TestCase
{
    private function makeStmt(mixed $fetchReturn = false): PDOStatement
    {
        $s = $this->createMock(PDOStatement::class);
        $s->method('execute')->willReturn(true);
        $s->method('fetch')->willReturn($fetchReturn);
        return $s;
    }

    // ── approve ──────────────────────────────────────────────────────────

    public function test_approve_requires_expense_id(): void
    {
        $db = $this->createMock(PDO::class);
        $svc = new ExpenseApprovalService($db, new ExpenseGateSpy());

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Expense ID required');
        $svc->approve(0, ['id' => 5]);
    }

    public function test_approve_throws_when_expense_not_found(): void
    {
        $db = $this->createMock(PDO::class);
        $db->method('prepare')->willReturn($this->makeStmt(false));
        $svc = new ExpenseApprovalService($db, new ExpenseGateSpy());

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Expense not found');
        $svc->approve(42, ['id' => 5]);
    }

    public function test_approve_refuses_an_expense_already_sent_to_accounting(): void
    {
        $db = $this->createMock(PDO::class);
        $db->method('prepare')->willReturn($this->makeStmt(['id' => 42, 'status' => 'forwarded', 'created_by' => 9]));
        $this->expectExceptionMessage('Already sent to accounting');
        (new ExpenseApprovalService($db, new ExpenseGateSpy()))->approve(42, ['id' => 5]);
    }

    public function test_self_approval_check_is_answerable_before_approving(): void
    {
        $flag = function (int $v): PDO {
            $s = $this->createMock(PDOStatement::class);
            $s->method('execute')->willReturn(true);
            $s->method('fetchColumn')->willReturn($v);
            $db = $this->createMock(PDO::class);
            $db->method('prepare')->willReturn($s);
            return $db;
        };
        $this->assertFalse((new ExpenseApprovalService($flag(0)))->selfApprovalBlocked(9, 5), 'someone else submitted it');
        $this->assertTrue((new ExpenseApprovalService($flag(0)))->selfApprovalBlocked(5, 5));
        $this->assertFalse((new ExpenseApprovalService($flag(1)))->selfApprovalBlocked(5, 5), 'exempt in Team');
    }

    public function test_approve_blocks_self_approval(): void
    {
        $db = $this->createMock(PDO::class);
        $db->method('prepare')->willReturn($this->makeStmt(['id' => 42, 'status' => 'draft', 'created_by' => 5]));
        $svc = new ExpenseApprovalService($db, new ExpenseGateSpy());

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Cannot approve your own expense');
        $svc->approve(42, ['id' => 5]);
    }

    /**
     * One-step "File receipt" for the account owner (Tim, 2026-11-26/29): expense-save.php asks for owner_self_file only after
     * ReceiptSelfFiling::decide() said yes. The owner's per-user flag is off by default, so without this option approve()
     * would throw and the receipt would never file. The audit source says who approved it: the submitter.
     */
    public function test_owner_self_file_option_lets_the_submitter_approve_and_audits_the_source(): void
    {
        $db = $this->createMock(PDO::class);
        ClosedBooks::pretend($db, null);
        // Only the existence check is queried: with the option the per-user flag is never read.
        $db->expects($this->once())->method('prepare')->willReturn($this->makeStmt(['id' => 42, 'status' => 'pending_approval', 'created_by' => 5]));

        $gate = new ExpenseGateSpy();
        $result = (new ExpenseApprovalService($db, $gate))->approve(42, ['id' => 5], ['source' => 'self_file', 'owner_self_file' => true]);

        $this->assertTrue($result['success']);
        $this->assertCount(1, $gate->calls);
        $this->assertSame('approved', $gate->calls[0]['changes']['status']);
        $this->assertSame(5, $gate->calls[0]['changes']['approved_by']);
        $this->assertSame('self_file', $gate->calls[0]['source']);
        $this->assertSame('approve', $gate->calls[0]['opts']['transition']);
    }

    public function test_self_approval_is_still_blocked_without_the_owner_self_file_option(): void
    {
        $s = $this->makeStmt(['id' => 42, 'status' => 'pending_approval', 'created_by' => 5]);
        $s->method('fetchColumn')->willReturn(0);   // the per-user exemption is off
        $db = $this->createMock(PDO::class);
        $db->method('prepare')->willReturn($s);
        $gate = new ExpenseGateSpy();

        try {
            // A source name alone, or any other option, never lifts the rule.
            (new ExpenseApprovalService($db, $gate))->approve(42, ['id' => 5], ['source' => 'self_file']);
            $this->fail('self-approval must stay blocked unless the server passes owner_self_file');
        } catch (Exception $e) {
            $this->assertSame('Cannot approve your own expense', $e->getMessage());
        }
        $this->assertCount(0, $gate->calls);
    }

    public function test_approve_succeeds_for_a_different_approver(): void
    {
        $checkStmt = $this->makeStmt(['id' => 42, 'status' => 'draft', 'created_by' => 5]);
        $updateStmt = $this->makeStmt();

        $db = $this->createMock(PDO::class);
        ClosedBooks::pretend($db, null);   // nothing closed: these cases are about who approves, not the date
        $db->method('prepare')->willReturnOnConsecutiveCalls($checkStmt, $updateStmt);

        $gate = new ExpenseGateSpy();
        $svc = new ExpenseApprovalService($db, $gate);
        $result = $svc->approve(42, ['id' => 9]);

        $this->assertTrue($result['success']);
        $this->assertSame('Expense approved', $result['message']);
        // The write is the gate's audited 'approve' transition (which also does the learning).
        $this->assertCount(1, $gate->calls);
        $this->assertSame(42, $gate->calls[0]['id']);
        $this->assertSame('approved', $gate->calls[0]['changes']['status']);
        $this->assertSame(9, $gate->calls[0]['changes']['approved_by']);
        $this->assertSame('approve', $gate->calls[0]['opts']['transition']);
    }

    public function test_reject_goes_through_the_gate_as_the_reject_transition(): void
    {
        $db = $this->createMock(PDO::class);
        $db->method('prepare')->willReturnOnConsecutiveCalls($this->makeStmt(['id' => 42, 'created_by' => 5]), $this->makeStmt());
        $gate = new ExpenseGateSpy();
        (new ExpenseApprovalService($db, $gate))->reject(42, ['id' => 9], 'Personal purchase', ['source' => 'ios_receipt_actions']);
        $this->assertCount(1, $gate->calls);
        $this->assertSame('rejected', $gate->calls[0]['changes']['status']);
        $this->assertSame('Personal purchase', $gate->calls[0]['changes']['rejection_reason']);
        $this->assertSame('reject', $gate->calls[0]['opts']['transition']);
        $this->assertSame('ios_receipt_actions', $gate->calls[0]['source']);
    }

    // ── "Already booked — file it" (a receipt dated in a filed year) ─────

    private function fileDb(array $row): PDO
    {
        $db = $this->createMock(PDO::class);
        $db->method('prepare')->willReturn($this->makeStmt($row));
        ClosedBooks::pretend($db, '2026-01-01');   // Mowology's closed date
        return $db;
    }

    // ── approve in a closed period: ask, then file (Tim, 2026-11-28) ─────────

    private function approveDb(string $date, ?string $closed): PDO
    {
        $db = $this->createMock(PDO::class);
        $db->method('prepare')->willReturn($this->makeStmt(['id' => 7, 'status' => 'draft', 'expense_date' => $date, 'created_by' => 5]));
        ClosedBooks::pretend($db, $closed);
        return $db;
    }

    public function test_approve_in_a_closed_period_asks_first_and_changes_nothing(): void
    {
        $gate = new ExpenseGateSpy();
        try {
            (new ExpenseApprovalService($this->approveDb('2025-04-07', '2026-01-01'), $gate))->approve(7, ['id' => 9]);
            $this->fail('should ask');
        } catch (ClosedPeriodException $e) {
            $this->assertSame('That year is already filed. File it without booking it again?', $e->getMessage());
            $this->assertSame('closed_period', $e->errorCode());
        }
        $this->assertSame([], $gate->calls, 'nothing approved, nothing posted');
    }

    public function test_approve_once_confirmed_files_it_and_posts_nothing(): void
    {
        $gate = new ExpenseGateSpy();
        $r = (new ExpenseApprovalService($this->approveDb('2025-04-07', '2026-01-01'), $gate))->approve(7, ['id' => 9], ['file_if_closed' => true]);
        $this->assertTrue($r['success']);
        $this->assertTrue($r['filed']);
        $this->assertCount(1, $gate->calls);
        $this->assertSame('rejected', $gate->calls[0]['changes']['status'], 'set aside, never approved');
        $this->assertSame('file_booked', $gate->calls[0]['source']);
    }

    public function test_approve_with_no_closed_year_books_an_old_receipt_normally(): void
    {
        $gate = new ExpenseGateSpy();
        $r = (new ExpenseApprovalService($this->approveDb('2025-04-07', null), $gate))->approve(7, ['id' => 9], ['file_if_closed' => true]);
        $this->assertTrue($r['success']);
        $this->assertArrayNotHasKey('filed', $r);
        $this->assertSame('approved', $gate->calls[0]['changes']['status']);
    }

    public function test_approve_in_the_open_period_is_unchanged_for_a_business_with_a_closed_year(): void
    {
        $gate = new ExpenseGateSpy();
        $r = (new ExpenseApprovalService($this->approveDb('2026-03-10', '2026-01-01'), $gate))->approve(7, ['id' => 9]);
        $this->assertTrue($r['success']);
        $this->assertSame('approved', $gate->calls[0]['changes']['status']);
    }

    public function test_batch_files_only_the_ids_the_person_confirmed(): void
    {
        $gate = new ExpenseGateSpy();
        $svc = new ExpenseApprovalService($this->approveDb('2025-04-07', '2026-01-01'), $gate);
        $r = $svc->approveBatch([7], ['id' => 9], ['file_ids' => []]);
        $this->assertSame([], $r['approved']);
        $this->assertSame('closed_period', $r['failed'][0]['code']);
        $this->assertSame([], $gate->calls, 'not confirmed: asked, not filed');
        $r = $svc->approveBatch([7], ['id' => 9], ['file_ids' => ['7']]);
        $this->assertSame([7], $r['approved']);
        $this->assertSame('rejected', $gate->calls[0]['changes']['status']);
    }

    public function test_an_already_approved_closed_period_receipt_is_not_asked_again(): void
    {
        $db = $this->createMock(PDO::class);
        $db->method('prepare')->willReturn($this->makeStmt(['id' => 7, 'status' => 'approved', 'expense_date' => '2025-04-07', 'created_by' => 5]));
        ClosedBooks::pretend($db, '2026-01-01');
        $gate = new ExpenseGateSpy();
        (new ExpenseApprovalService($db, $gate))->approve(7, ['id' => 9]);
        $this->assertSame('approved', $gate->calls[0]['changes']['status'], 'as before: no question that could never succeed');
    }

    public function test_file_as_booked_sets_it_aside_through_the_gate_and_posts_nothing(): void
    {
        $gate = new ExpenseGateSpy();
        $r = (new ExpenseApprovalService($this->fileDb(['id' => 7, 'status' => 'draft', 'expense_date' => '2025-05-12', 'created_by' => 5]), $gate))->fileAsBooked(7, ['id' => 9]);
        $this->assertTrue($r['success']);
        $this->assertCount(1, $gate->calls);
        $this->assertSame('rejected', $gate->calls[0]['changes']['status']);
        $this->assertSame('reject', $gate->calls[0]['opts']['transition']);
        $this->assertSame('file_booked', $gate->calls[0]['source']);
        $this->assertSame(ClosedBooks::filedReason(false), $gate->calls[0]['changes']['rejection_reason'], 'no bank line traced: it does not claim the books already hold it');
    }

    public function test_file_as_booked_refuses_a_receipt_from_the_open_year_or_one_already_decided(): void
    {
        foreach ([['draft', '2026-03-01', 'only for a receipt dated in a period that is closed'], ['approved', '2025-05-12', 'still open'], ['rejected', '2025-05-12', 'still open']] as [$st, $d, $msg]) {
            $gate = new ExpenseGateSpy();
            try {
                (new ExpenseApprovalService($this->fileDb(['id' => 7, 'status' => $st, 'expense_date' => $d, 'created_by' => 5]), $gate))->fileAsBooked(7, ['id' => 9]);
                $this->fail("$st $d should be refused");
            } catch (Exception $e) {
                $this->assertStringContainsString($msg, $e->getMessage());
            }
            $this->assertSame([], $gate->calls, 'nothing changed');
        }
    }

    public function test_file_as_booked_keeps_the_self_approval_rule(): void
    {
        $this->expectExceptionMessage('Cannot approve your own expense');
        (new ExpenseApprovalService($this->fileDb(['id' => 7, 'status' => 'draft', 'expense_date' => '2025-05-12', 'created_by' => 9, 'can_approve_own_expenses' => 0]), new ExpenseGateSpy()))->fileAsBooked(7, ['id' => 9]);
    }

    private function makeColumnStmt(mixed $columnReturn): PDOStatement
    {
        $s = $this->createMock(PDOStatement::class);
        $s->method('execute')->willReturn(true);
        $s->method('fetchColumn')->willReturn($columnReturn);
        return $s;
    }

    public function test_approve_allows_self_approval_when_flag_enabled(): void
    {
        $checkStmt  = $this->makeStmt(['id' => 42, 'status' => 'draft', 'created_by' => 5]);
        $flagStmt   = $this->makeColumnStmt(1);
        $updateStmt = $this->makeStmt();

        $db = $this->createMock(PDO::class);
        ClosedBooks::pretend($db, null);   // nothing closed: these cases are about who approves, not the date
        $db->method('prepare')->willReturnOnConsecutiveCalls($checkStmt, $flagStmt, $updateStmt);

        $svc = new ExpenseApprovalService($db, new ExpenseGateSpy());
        $result = $svc->approve(42, ['id' => 5]); // same user created + approves

        $this->assertTrue($result['success']);
        $this->assertSame('Expense approved', $result['message']);
    }

    public function test_approve_still_blocks_self_approval_when_flag_disabled(): void
    {
        $checkStmt = $this->makeStmt(['id' => 42, 'status' => 'draft', 'created_by' => 5]);
        $flagStmt  = $this->makeColumnStmt(0);

        $db = $this->createMock(PDO::class);
        $db->method('prepare')->willReturnOnConsecutiveCalls($checkStmt, $flagStmt);

        $svc = new ExpenseApprovalService($db, new ExpenseGateSpy());

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Cannot approve your own expense');
        $svc->approve(42, ['id' => 5]);
    }

    // ── reject ───────────────────────────────────────────────────────────

    public function test_reject_requires_expense_id(): void
    {
        $db = $this->createMock(PDO::class);
        $svc = new ExpenseApprovalService($db, new ExpenseGateSpy());

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Expense ID required');
        $svc->reject(0, ['id' => 5], 'not needed');
    }

    public function test_reject_requires_a_non_empty_reason(): void
    {
        $db = $this->createMock(PDO::class);
        $svc = new ExpenseApprovalService($db, new ExpenseGateSpy());

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Rejection reason is required');
        $svc->reject(42, ['id' => 5], '   ');
    }

    public function test_reject_throws_when_expense_not_found(): void
    {
        $db = $this->createMock(PDO::class);
        $db->method('prepare')->willReturn($this->makeStmt(false));
        $svc = new ExpenseApprovalService($db, new ExpenseGateSpy());

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Expense not found');
        $svc->reject(42, ['id' => 5], 'wrong category');
    }

    public function test_reject_succeeds_with_a_reason(): void
    {
        $checkStmt = $this->makeStmt(['id' => 42, 'created_by' => 5]);
        $updateStmt = $this->makeStmt();
        $activityLogStmt = $this->makeStmt();

        $db = $this->createMock(PDO::class);
        $db->method('prepare')->willReturnOnConsecutiveCalls($checkStmt, $updateStmt, $activityLogStmt);

        $svc = new ExpenseApprovalService($db, new ExpenseGateSpy());
        $result = $svc->reject(42, ['id' => 9], 'Missing GST breakdown');

        $this->assertTrue($result['success']);
        $this->assertSame('Expense rejected', $result['message']);
    }

    public function test_reject_still_succeeds_if_activity_log_insert_fails(): void
    {
        $checkStmt = $this->makeStmt(['id' => 42, 'created_by' => 5]);
        $updateStmt = $this->makeStmt();
        $callCount = 0;

        $db = $this->createMock(PDO::class);
        $db->method('prepare')->willReturnCallback(function () use (&$callCount, $checkStmt, $updateStmt) {
            $callCount++;
            if ($callCount === 1) return $checkStmt;
            // (the status write is the gate's — ExpenseGateSpy here)
            throw new PDOException('activity_log missing');
        });

        $svc = new ExpenseApprovalService($db, new ExpenseGateSpy());
        $result = $svc->reject(42, ['id' => 9], 'Missing GST breakdown');

        $this->assertTrue($result['success']);
    }

    // ── approveBatch / rejectBatch ──────────────────────────────────────

    public function test_approveBatch_requires_expense_ids(): void
    {
        $db = $this->createMock(PDO::class);
        $svc = new ExpenseApprovalService($db, new ExpenseGateSpy());

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('expense_ids array is required');
        $svc->approveBatch([], ['id' => 5]);
    }

    public function test_approveBatch_caps_at_fifty(): void
    {
        $db = $this->createMock(PDO::class);
        $svc = new ExpenseApprovalService($db, new ExpenseGateSpy());

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Maximum 50 expenses per batch');
        $svc->approveBatch(range(1, 51), ['id' => 5]);
    }

    public function test_approveBatch_continues_past_a_failed_item(): void
    {
        // id 42: created by someone else — approves cleanly (check + update).
        // id 43: created by the same user who's approving — self-approval, fails at
        // the check + own-flag lookup (flag disabled, so it's still blocked).
        $check42  = $this->makeStmt(['id' => 42, 'status' => 'draft', 'created_by' => 5]);
        $update42 = $this->makeStmt();
        $check43  = $this->makeStmt(['id' => 43, 'status' => 'draft', 'created_by' => 9]);
        $flag43   = $this->makeColumnStmt(0);

        $db = $this->createMock(PDO::class);
        ClosedBooks::pretend($db, null);   // nothing closed: these cases are about who approves, not the date
        $db->method('prepare')->willReturnOnConsecutiveCalls($check42, $check43, $flag43);

        $svc = new ExpenseApprovalService($db, new ExpenseGateSpy());
        $result = $svc->approveBatch([42, 43], ['id' => 9]);

        $this->assertTrue($result['success']);
        $this->assertSame([42], $result['approved']);
        $this->assertCount(1, $result['failed']);
        $this->assertSame(43, $result['failed'][0]['id']);
        $this->assertSame('Cannot approve your own expense', $result['failed'][0]['error']);
    }

    public function test_approveBatch_dedupes_and_ignores_invalid_ids(): void
    {
        $check42  = $this->makeStmt(['id' => 42, 'status' => 'draft', 'created_by' => 5]);
        $update42 = $this->makeStmt();

        $db = $this->createMock(PDO::class);
        ClosedBooks::pretend($db, null);   // nothing closed: these cases are about who approves, not the date
        // Duplicate 42s and a zero/negative id collapse to a single real lookup pair.
        $db->method('prepare')->willReturnOnConsecutiveCalls($check42, $update42);

        $svc = new ExpenseApprovalService($db, new ExpenseGateSpy());
        $result = $svc->approveBatch([42, 42, 0, -1], ['id' => 9]);

        $this->assertSame([42], $result['approved']);
        $this->assertSame([], $result['failed']);
    }

    public function test_rejectBatch_requires_expense_ids(): void
    {
        $db = $this->createMock(PDO::class);
        $svc = new ExpenseApprovalService($db, new ExpenseGateSpy());

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('expense_ids array is required');
        $svc->rejectBatch([], ['id' => 5], 'reason');
    }

    public function test_rejectBatch_isolates_a_missing_reason_per_item(): void
    {
        // reject() validates the reason before touching the DB, so an empty reason
        // fails every item in the batch without any prepare() calls happening.
        $db = $this->createMock(PDO::class);
        $svc = new ExpenseApprovalService($db, new ExpenseGateSpy());

        $result = $svc->rejectBatch([1, 2], ['id' => 9], '   ');

        $this->assertTrue($result['success']);
        $this->assertSame([], $result['rejected']);
        $this->assertCount(2, $result['failed']);
        $this->assertSame('Rejection reason is required', $result['failed'][0]['error']);
    }

    public function test_rejectBatch_succeeds_for_valid_ids(): void
    {
        $check1        = $this->makeStmt(['id' => 1, 'created_by' => 5]);
        $update1       = $this->makeStmt();
        $activityLog1  = $this->makeStmt();

        $db = $this->createMock(PDO::class);
        $db->method('prepare')->willReturnOnConsecutiveCalls($check1, $update1, $activityLog1);

        $svc = new ExpenseApprovalService($db, new ExpenseGateSpy());
        $result = $svc->rejectBatch([1], ['id' => 9], 'Bad receipt');

        $this->assertTrue($result['success']);
        $this->assertSame([1], $result['rejected']);
        $this->assertSame([], $result['failed']);
    }
}
