<?php
/**
 * ExpenseApprovalService — the audited approve/reject transitions for an expense.
 *
 * Extracted from app/Modules/Expenses/Api/expenses.php's handleApprove()/handleReject()
 * so the session-authenticated web endpoint (expenses.php action:approve/reject) and the
 * JWT-authenticated mobile endpoint (app/Modules/Expenses/Api/receipt-actions.php) share
 * one code path — the exact self-approval check and approved_by/approved_at audit stamp
 * apply everywhere an expense can be approved or rejected, not just from the desktop
 * Review Queue tab. $currentUser only needs an 'id' key; both getCurrentUser() (session)
 * and a JWT payload from requireJwt() satisfy that shape, so no auth-specific branching
 * is needed inside the service.
 *
 * Permission checks (expenses.approve) stay in each caller, since the session vs JWT
 * checks (userHasPermission() vs jwtUserHasPermission()) are auth-mechanism-specific.
 */
require_once __DIR__ . '/ExpenseGate.php';
require_once __DIR__ . '/ClosedBooks.php';

class ExpenseApprovalService
{
    private PDO $db;
    /** @var ExpenseGate|null the expense gate (migration 1233) — tests pass a spy */
    private $gate;

    public function __construct(PDO $db, $gate = null)
    {
        $this->db = $db;
        $this->gate = $gate;
    }

    private function gate(): ExpenseGate
    {
        return $this->gate ?? ($this->gate = new ExpenseGate($this->db));
    }

    /** The creator can't approve their own expense unless Team management exempts them. */
    public function selfApprovalBlocked(int $createdBy, int $userId): bool
    {
        if ($createdBy !== $userId) {
            return false;
        }
        $flagStmt = $this->db->prepare("SELECT can_approve_own_expenses FROM users WHERE id = ?");
        $flagStmt->execute([$userId]);
        return !(int)$flagStmt->fetchColumn();
    }

    /**
     * @param int   $expenseId
     * @param array $currentUser  Must include 'id'.
     * @return array ['success' => bool, 'message' => string]
     * @throws Exception if the expense doesn't exist or the caller created it (self-approval)
     */
    public function approve(int $expenseId, array $currentUser, array $opts = []): array
    {
        if (!$expenseId) {
            throw new Exception('Expense ID required');
        }

        $check = $this->db->prepare("SELECT id, status, created_by, expense_date FROM expenses WHERE id = ?");
        $check->execute([$expenseId]);
        $expense = $check->fetch(PDO::FETCH_ASSOC);
        if (!$expense) {
            throw new Exception('Expense not found');
        }

        // A receipt already sent to accounting is part of the books — re-approving it
        // (e.g. a mobile bulk approve that includes it) would knock it back to 'approved'.
        if (($expense['status'] ?? '') === 'forwarded') {
            throw new Exception('Already sent to accounting');
        }
        // A receipt set aside (a duplicate copy, a merge, a rejection) is not approvable: a stale
        // bulk-approve list from the phone posted both copies and doubled the ITC (review 2026-10-12).
        if (($expense['status'] ?? '') === 'rejected') {
            throw new Exception('This receipt was set aside (rejected or a duplicate copy) — restore it before approving');
        }

        // Prevent self-approval (the creator cannot approve their own expense),
        // unless this specific user has been given the exemption in Team
        // management (users.can_approve_own_expenses) — e.g. an owner who does
        // a lot of the purchasing himself, with no one else to approve it.
        // Queried fresh rather than trusted from $currentUser: the session copy
        // (getCurrentUser()) would be stale until re-login, and the JWT payload
        // in receipt-actions.php only ever carries ['id' => ...].
        // $opts['owner_self_file'] is set ONLY by app/Modules/Expenses/Api/expense-save.php after ReceiptSelfFiling::decide() said
        // yes (the account owner, or someone holding the Team-management exemption, with the approve permission). The phone's
        // one-step "File receipt" (Tim, 2026-11-26/29) would otherwise be refused here for an owner whose per-user flag is off.
        if (empty($opts['owner_self_file']) && $this->selfApprovalBlocked((int)$expense['created_by'], (int)$currentUser['id'])) {
            throw new Exception('Cannot approve your own expense');
        }

        // A receipt dated in a period this business has closed is never booked again (Tim, 2026-11-28): approving it asks first
        // ("That year is already filed. File it without booking it again?"; code closed_period, nothing changed). Once the person
        // says yes ($opts['file_if_closed'], the apps send confirm_file=1) the same approve routes to fileAsBooked: the data is
        // stored and learned from exactly as an approval would, and NOTHING is posted.
        if (in_array((string)($expense['status'] ?? ''), ['draft', 'pending_approval'], true)
            && ClosedBooks::isClosed(ClosedBooks::before($this->db), $expense['expense_date'] ?? '')) {
            if (empty($opts['file_if_closed'])) throw new ClosedPeriodException(ClosedBooks::fileQuestion());
            return ['filed' => true] + $this->fileAsBooked($expenseId, $currentUser, ['learn_baseline' => $opts['learn_baseline'] ?? null]);
        }

        // Through the expense gate: the audited 'approve' transition. Approval is the moment
        // the receipt's values are confirmed — the gate teaches the parser from the capture
        // baseline vs the approved values, once (learnFromConfirmedExpense), and audits it.
        $this->gate()->apply($expenseId, [
            'status' => 'approved', 'approved_by' => (int)$currentUser['id'], 'approved_at' => 'now',
        ], ['id' => (int)$currentUser['id'], 'kind' => 'user'], (string)($opts['source'] ?? 'approval'), [
            'transition' => 'approve',
            'learn_baseline' => $opts['learn_baseline'] ?? null,
        ]);

        return ['success' => true, 'message' => 'Expense approved'];
    }

    /**
     * "Already booked — file it" (Tim, 2026-10-26): a receipt dated in a filed year is the same purchase as an entry already
     * in the closed books, so approving it would book it again. This keeps the receipt and photo (set aside, linked to its bank
     * line like any rejected receipt), teaches the parser and Penny from the saved values exactly as an approval would, and
     * posts NOTHING. Only for an open receipt dated before ClosedBooks::before() (this business's closed date; none = nothing to file).
     * $opts['traced'] = true when a bank line was actually traced (ClosedYearReceiptTrace): only then does the reason say "already in the books".
     * @return array ['success' => bool, 'message' => string]
     */
    public function fileAsBooked(int $expenseId, array $currentUser, array $opts = []): array
    {
        if (!$expenseId) throw new Exception('Expense ID required');
        $st = $this->db->prepare("SELECT id, status, expense_date, created_by FROM expenses WHERE id = ?");
        $st->execute([$expenseId]);
        $e = $st->fetch(PDO::FETCH_ASSOC);
        if (!$e) throw new Exception('Expense not found');
        if (!in_array((string)$e['status'], ['draft', 'pending_approval'], true)) throw new Exception('Only a receipt that is still open can be filed this way');
        $date = substr((string)$e['expense_date'], 0, 10);
        $closedBefore = ClosedBooks::before($this->db);
        if ($date === '' || !ClosedBooks::isClosed($closedBefore, $date)) throw new Exception('This is only for a receipt dated in a period that is closed');
        // Penny (ClosedYearReceiptTrace, id 0) files only a receipt whose one bank line she found; a person is checked as before.
        $byPenny = (int)$currentUser['id'] === 0 && ($currentUser['kind'] ?? '') === 'penny';
        if (!$byPenny && $this->selfApprovalBlocked((int)$e['created_by'], (int)$currentUser['id'])) throw new Exception('Cannot approve your own expense');

        $actor = $byPenny ? ['id' => null, 'kind' => 'penny'] : ['id' => (int)$currentUser['id'], 'kind' => 'user'];
        // Re-checked inside the gate on the row it reads (Codex 2026-10-26): a receipt approved, posted or set aside in the
        // meantime is left alone, and only the request that really made the change teaches (a double-click teaches once).
        $res = $this->gate()->apply($expenseId, [
            'status' => 'rejected', 'approved_by' => $byPenny ? null : (int)$currentUser['id'], 'approved_at' => 'now',
            'rejection_reason' => ClosedBooks::filedReason(!empty($opts['traced'])),
        ], $actor, 'file_booked', ['transition' => 'reject', 'only_if' => function (array $b) use ($closedBefore): bool {
            return in_array((string)($b['status'] ?? ''), ['draft', 'pending_approval'], true)
                && ClosedBooks::isClosed($closedBefore, $b['expense_date'] ?? '');
        }]);
        if (!empty($res['noop'])) return ['success' => true, 'message' => 'Nothing to change: it was already dealt with'];

        // A person's filing confirms the receipt and teaches; Penny's (ClosedYearReceiptTrace) proves only the amount.
        if (!$byPenny) {
            require_once __DIR__ . '/ExpenseGateHooks.php';
            (new ExpenseGateHooks($this->db))->learnConfirmed($expenseId, $opts['learn_baseline'] ?? null, true);
        }
        return ['success' => true, 'message' => !empty($opts['traced']) ? 'Filed: kept with its photo, nothing booked again' : 'Filed for the record: kept with its photo, nothing was booked'];
    }

    /**
     * @param int    $expenseId
     * @param array  $currentUser  Must include 'id'.
     * @param string $reason       Required — rejection reason.
     * @return array ['success' => bool, 'message' => string]
     * @throws Exception if the expense doesn't exist or no reason was given
     */
    public function reject(int $expenseId, array $currentUser, string $reason, array $opts = []): array
    {
        if (!$expenseId) {
            throw new Exception('Expense ID required');
        }

        $reason = trim($reason);
        if ($reason === '') {
            throw new Exception('Rejection reason is required');
        }

        $check = $this->db->prepare("SELECT id, created_by FROM expenses WHERE id = ?");
        $check->execute([$expenseId]);
        $expense = $check->fetch(PDO::FETCH_ASSOC);
        if (!$expense) {
            throw new Exception('Expense not found');
        }

        // Through the expense gate: the audited 'reject' transition (a posted receipt's entry
        // is reversed — append-only).
        $this->gate()->apply($expenseId, [
            'status' => 'rejected', 'approved_by' => (int)$currentUser['id'], 'approved_at' => 'now', 'rejection_reason' => $reason,
        ], ['id' => (int)$currentUser['id'], 'kind' => 'user'], (string)($opts['source'] ?? 'approval'), ['transition' => 'reject']);

        // Notify the expense creator via activity log
        try {
            $this->db->prepare("
                INSERT INTO activity_log (user_id, action, entity_type, entity_id, details, created_at)
                VALUES (?, 'expense_rejected', 'expense', ?, ?, NOW())
            ")->execute([$currentUser['id'], $expenseId, json_encode(['reason' => $reason])]);
        } catch (Throwable $e) {
            // Activity log is non-critical
        }

        return ['success' => true, 'message' => 'Expense rejected'];
    }

    /**
     * Approve multiple expenses in one call — the mobile bulk-approval entry point.
     * Mirrors handleBatchForward()'s capped-array pattern (expenses.php) but continues
     * past per-item failures (e.g. one self-approval attempt in a mixed batch) instead
     * of aborting the whole batch, so a bad id doesn't block the rest.
     *
     * @param int[] $expenseIds
     * @param array $currentUser Must include 'id'.
     * @return array ['success' => true, 'approved' => int[], 'failed' => [['id' => int, 'error' => string], ...]]
     */
    public function approveBatch(array $expenseIds, array $currentUser, array $opts = []): array
    {
        // $opts['file_ids'] = the ids the person confirmed "file it" for; any other closed-period id in the list is asked, not filed.
        $confirmed = array_flip(array_map('intval', (array)($opts['file_ids'] ?? [])));
        unset($opts['file_ids']);
        return $this->runBatch($expenseIds, fn(int $id) => $this->approve($id, $currentUser, $opts + ['file_if_closed' => isset($confirmed[$id])]));
    }

    /**
     * Reject multiple expenses with the same reason in one call.
     *
     * @param int[]  $expenseIds
     * @param array  $currentUser Must include 'id'.
     * @param string $reason      Required — applied to every expense in the batch.
     * @return array ['success' => true, 'rejected' => int[], 'failed' => [['id' => int, 'error' => string], ...]]
     */
    public function rejectBatch(array $expenseIds, array $currentUser, string $reason): array
    {
        return $this->runBatch($expenseIds, fn(int $id) => $this->reject($id, $currentUser, $reason), 'rejected');
    }

    /**
     * @param int[]    $expenseIds
     * @param callable $action     fn(int $id): array — approve() or reject() for one id
     * @param string   $successKey Response key for the list of succeeded ids
     */
    private function runBatch(array $expenseIds, callable $action, string $successKey = 'approved'): array
    {
        $ids = array_map('intval', $expenseIds);
        $ids = array_values(array_unique(array_filter($ids, fn($id) => $id > 0)));

        if (empty($ids)) {
            throw new Exception('expense_ids array is required');
        }
        if (count($ids) > 50) {
            throw new Exception('Maximum 50 expenses per batch');
        }

        $succeeded = [];
        $failed    = [];
        foreach ($ids as $id) {
            try {
                $action($id);
                $succeeded[] = $id;
            } catch (Throwable $e) {
                $failed[] = ['id' => $id, 'error' => $e->getMessage()] + ($e instanceof ClosedPeriodException ? ['code' => $e->errorCode()] : []);
            }
        }

        return ['success' => true, $successKey => $succeeded, 'failed' => $failed];
    }
}
