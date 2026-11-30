<?php
declare(strict_types=1);

require_once __DIR__ . '/../../Expenses/Services/ClosedBooks.php';

/**
 * InvoicePaymentRecordService — "record a payment received" (cash, cheque, e-transfer) from the phone (2026-11-29).
 *
 * The desktop's recorders (crm/invoices/record-payment.php, view.php mark_paid) both write through
 * InvoiceReconciliationService::applyAllocation(): an allocation row, the invoice's amount_paid / balance_due / status, and the
 * ONE income row on the invoice (income is counted once, on the invoice; a payment is an allocation, never a second income line).
 * This puts the phone's rules in front of that same call and does nothing else to the books.
 *
 * Differences from the desktop, each deliberate (docs/plans/money-actions-server-2026-11-29.md):
 *   - methods are cash | cheque | e_transfer only: Ittai takes no card payments;
 *   - an amount above the balance is REFUSED (the desktop's bulk recorder refuses too; applyAllocation alone would silently cap);
 *   - a draft is refused (send it first); void / cancelled / paid refused with their own codes;
 *   - a date in a closed period (ClosedBooks::before) is refused here, because the ledger sync would refuse it later;
 *   - an unlinked imported bank deposit that equals the balance means the money may already be in the books as income:
 *     recording here would count it twice until paired, so the owner pairs it at the Penny desk (no override in v1);
 *   - the same payment on the same invoice inside two minutes under a different request id (by anyone) is refused;
 *   - no receipt email (the books change; the client is not emailed from the phone in v1).
 * The caller wraps this in IdempotencyGuard (client_request_id). Two requests racing for one invoice are serialised by the invoice
 * row lock and the balance is re-checked inside the transaction.
 *
 * Never returns raw exception text. No namespace / no autoloader: require_once and `new`.
 */
class InvoicePaymentRecordService
{
    public const METHODS = ['cash', 'cheque', 'e_transfer'];
    public const PAYABLE = ['sent', 'viewed', 'partial', 'overdue'];
    public const DUPLICATE_SECONDS = 120;
    public const METHOD_LABEL = ['cash' => 'Cash', 'cheque' => 'Cheque', 'e_transfer' => 'e-Transfer'];

    private PDO $db;
    /** @var array<string,callable> */
    private array $deps;

    /**
     * @param array $deps optional seams: allocate(invoiceId,amount,method,?reference,date,userId):?array, closedBefore():?string,
     *                    deposit(array invoice):?array, log(userId,action,detail,invoiceId):void, afterPaid(invoiceId,amount):void,
     *                    today():string, now():string
     */
    public function __construct(PDO $db, array $deps = [])
    {
        $this->db = $db;
        $this->deps = $deps;
    }

    /** Whole cents from a request value, or null when it is not an amount in dollars and cents. Pure. */
    public static function parseAmount($raw): ?float
    {
        if (is_int($raw)) $raw = (string)$raw;
        if (is_float($raw)) {
            if (!is_finite($raw) || abs(round($raw, 2) - $raw) > 1e-9) return null;
            $raw = number_format($raw, 2, '.', '');
        }
        if (!is_string($raw)) return null;
        $raw = trim($raw);
        if (!preg_match('/^\d{1,8}(\.\d{1,2})?$/', $raw)) return null;
        return round((float)$raw, 2);
    }

    /** A real calendar date as Y-m-d, or null. Pure. */
    public static function parseDate($raw): ?string
    {
        $v = trim((string)$raw);
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $v, $m)) return null;
        return checkdate((int)$m[2], (int)$m[3], (int)$m[1]) ? $v : null;
    }

    // ── Read: what the screen shows ─────────────────────────────────────────────

    /**
     * @return array{invoice:?array,can_record:bool,hold:?array,deposit_hint:?array,methods:array,payments:array}
     */
    public function summary(int $invoiceId): array
    {
        $out = ['invoice' => null, 'can_record' => false, 'hold' => null, 'deposit_hint' => null,
                'methods' => self::METHODS, 'payments' => []];
        try {
            $inv = $this->loadInvoice($invoiceId, false);
            if (!$inv) return $out;
            $out['invoice'] = self::invoiceView($inv);
            $s = $this->db->prepare("SELECT id, payment_date, amount, method, reference FROM invoice_payment_allocations WHERE invoice_id = ? ORDER BY id");
            $s->execute([$invoiceId]);
            foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $p) {
                $out['payments'][] = ['id' => (int)$p['id'], 'date' => (string)$p['payment_date'], 'amount' => (float)$p['amount'],
                                      'method' => (string)$p['method'], 'reference' => (string)($p['reference'] ?? '')];
            }
            if ($why = self::statusRefusal($inv)) {
                $out['hold'] = ['code' => $why['code'], 'message' => $why['error']];
                return $out;
            }
            if ($dep = $this->depositFor($inv)) {
                $out['deposit_hint'] = ['date' => (string)$dep['transaction_date'], 'amount' => (float)$dep['amount']];
                $out['hold'] = ['code' => 'deposit_may_match', 'message' => self::depositMessage($dep)];
                return $out;
            }
            $out['can_record'] = true;
        } catch (Throwable $e) {
            error_log('[InvoicePaymentRecord] summary: ' . $e->getMessage());
            $out['can_record'] = false;
        }
        return $out;
    }

    // ── Write ───────────────────────────────────────────────────────────────────

    /**
     * @param array{invoice_id:mixed,amount:mixed,method:mixed,payment_date?:mixed,reference?:mixed,notes?:mixed} $in
     * @return array{success:bool,status:int,code?:string,error?:string,payment?:array,invoice?:array}
     */
    public function record(array $in, int $userId): array
    {
        $own = false;
        try {
            $invoiceId = (int)($in['invoice_id'] ?? 0);
            if ($invoiceId <= 0) return self::refuse(422, 'bad_invoice', 'Choose an invoice.');

            $amount = self::parseAmount($in['amount'] ?? null);
            if ($amount === null || $amount <= 0) return self::refuse(422, 'bad_amount', 'Enter the amount received in dollars and cents, more than zero.');

            $method = (string)($in['method'] ?? '');
            if (!in_array($method, self::METHODS, true)) return self::refuse(422, 'bad_method', 'Choose cash, cheque or e-transfer. Card payments are not recorded here.');

            $today = $this->today();
            $dateRaw = trim((string)($in['payment_date'] ?? ''));
            $date = $dateRaw === '' ? $today : self::parseDate($dateRaw);
            if ($date === null) return self::refuse(422, 'bad_date', 'That date is not a real date.');
            if ($date > $today) return self::refuse(422, 'bad_date', 'The payment date cannot be in the future.');
            $closed = $this->closedBefore();
            if ($closed !== null && $date < $closed) {
                return self::refuse(422, 'closed_period', 'That date is in a period whose books are closed. Ask your accountant before changing it.');
            }

            $reference = trim((string)($in['reference'] ?? ''));
            if (mb_strlen($reference) > 100) return self::refuse(422, 'bad_reference', 'The reference is too long.');
            $notes = trim((string)($in['notes'] ?? ''));
            if (mb_strlen($notes) > 200) return self::refuse(422, 'bad_notes', 'The note is too long.');

            $this->db->beginTransaction();
            $own = true;

            $inv = $this->loadInvoice($invoiceId, true);
            if (!$inv) { $this->db->rollBack(); return self::refuse(404, 'not_found', 'That invoice was not found.'); }
            if ($why = self::statusRefusal($inv)) { $this->db->rollBack(); return $why; }
            $balance = round((float)$inv['balance_due'], 2);
            if ($amount > $balance + 0.005) {
                $this->db->rollBack();
                return self::refuse(422, 'over_balance', 'That is more than the $' . number_format($balance, 2) . ' still owing on this invoice.');
            }
            if ($dep = $this->depositFor($inv)) {
                $this->db->rollBack();
                return ['success' => false, 'status' => 409, 'code' => 'deposit_may_match', 'error' => self::depositMessage($dep),
                        'deposit' => ['date' => (string)$dep['transaction_date'], 'amount' => (float)$dep['amount']]];
            }
            if ($this->recentDuplicate($invoiceId, $amount, $method, $date)) {
                $this->db->rollBack();
                return self::refuse(409, 'duplicate_recent', 'That same payment was just recorded. If it really is a second one, try again in two minutes.');
            }

            $alloc = $this->allocate($invoiceId, $amount, $method, $reference !== '' ? $reference : null, $date, $userId);
            if (!$alloc) { $this->db->rollBack(); return self::refuse(409, 'already_paid', 'That invoice is already paid.'); }
            $applied = round((float)$alloc['applied'], 2);

            $this->db->prepare("UPDATE invoices SET payment_method = ?, payment_reference = COALESCE(NULLIF(?, ''), payment_reference) WHERE id = ?")
                ->execute([$method, $reference, $invoiceId]);

            $q = $this->db->prepare("SELECT id FROM invoice_payment_allocations WHERE invoice_id = ? ORDER BY id DESC LIMIT 1");
            $q->execute([$invoiceId]);
            $allocationId = (int)$q->fetchColumn();

            $detail = 'Payment of ' . number_format($applied, 2) . ' recorded via ' . self::METHOD_LABEL[$method] . ' from the phone, dated ' . $date;
            if ($reference !== '') $detail .= ' (Ref: ' . $reference . ')';
            if ($notes !== '') $detail .= ' — ' . $notes;
            $this->log($userId, 'Payment recorded', $detail, $invoiceId);

            $this->db->commit();
            $own = false;
        } catch (Throwable $e) {
            if ($own && $this->db->inTransaction()) { try { $this->db->rollBack(); } catch (Throwable $x) { /* gone */ } }
            error_log('[InvoicePaymentRecord] record: ' . $e->getMessage());
            return self::refuse(500, 'server_error', 'The payment could not be recorded. Check the invoice before trying again.');
        }

        // The money is committed. Nothing below may turn it into a failure (Codex review 2026-11-29): enrichment is best effort
        // and the answer is built from what the transaction already told us.
        $fully = !empty($alloc['fully_paid']);
        if ($fully) {
            try { $this->afterPaid($invoiceId, $applied); }
            catch (Throwable $e) { error_log('[InvoicePaymentRecord] after paid: ' . $e->getMessage()); }
        }
        $after = [];
        try { $after = $this->loadInvoice($invoiceId, false) ?: []; }
        catch (Throwable $e) { error_log('[InvoicePaymentRecord] reload: ' . $e->getMessage()); }
        if (!$after) {
            $after = ['id' => $invoiceId, 'invoice_number' => $inv['invoice_number'], 'status' => $fully ? 'paid' : 'partial', 'total' => $inv['total'],
                      'amount_paid' => round((float)$inv['amount_paid'] + $applied, 2), 'balance_due' => round($balance - $applied, 2), 'due_date' => $inv['due_date']];
        }
        return ['success' => true, 'status' => 200,
                'payment' => ['allocation_id' => $allocationId, 'amount' => $applied, 'method' => $method, 'date' => $date, 'reference' => $reference],
                'invoice' => self::invoiceView($after) + ['fully_paid' => $fully]];
    }

    // ── Rules ───────────────────────────────────────────────────────────────────

    /** Status-level refusal, or null when the invoice can take a payment. Pure. */
    public static function statusRefusal(array $inv): ?array
    {
        $status = (string)$inv['status'];
        $balance = round((float)$inv['balance_due'], 2);
        if ($status === 'paid' || ($balance <= 0.005 && in_array($status, self::PAYABLE, true))) {
            return self::refuse(409, 'already_paid', 'That invoice is already paid.');
        }
        if ($status === 'draft' || $status === 'pending') {
            return self::refuse(409, 'not_payable', 'Send the invoice first. A payment is recorded against an invoice the client has.');
        }
        if (!in_array($status, self::PAYABLE, true)) {
            return self::refuse(409, 'not_payable', 'This invoice is ' . ($status === 'cancelled' || $status === 'void' ? 'cancelled' : $status) . ' and cannot take a payment.');
        }
        return null;
    }

    private static function depositMessage(array $dep): string
    {
        return 'A bank deposit of $' . number_format((float)$dep['amount'], 2) . ' on ' . $dep['transaction_date']
            . ' may already be this payment. Match it at the Penny desk so it is not counted twice.';
    }

    private static function invoiceView(array $inv): array
    {
        return ['id' => (int)($inv['id'] ?? 0), 'number' => (string)($inv['invoice_number'] ?? ''), 'status' => (string)($inv['status'] ?? ''),
                'total' => round((float)($inv['total'] ?? 0), 2), 'amount_paid' => round((float)($inv['amount_paid'] ?? 0), 2),
                'balance_due' => round((float)($inv['balance_due'] ?? 0), 2), 'due_date' => $inv['due_date'] ?? null];
    }

    private function loadInvoice(int $invoiceId, bool $lock): ?array
    {
        $forUpdate = $lock && $this->db->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite' ? ' FOR UPDATE' : '';
        $s = $this->db->prepare("SELECT id, invoice_number, status, total, amount_paid, balance_due, due_date, issue_date, created_at, contact_id
                                   FROM invoices WHERE id = ?" . $forUpdate);
        $s->execute([$invoiceId]);
        $r = $s->fetch(PDO::FETCH_ASSOC);
        return $r ?: null;
    }

    /** Invoice-wide: two people racing with different request ids must not both record the same payment (Codex review 2026-11-29). */
    private function recentDuplicate(int $invoiceId, float $amount, string $method, string $date): bool
    {
        $since = date('Y-m-d H:i:s', strtotime($this->now()) - self::DUPLICATE_SECONDS);
        $s = $this->db->prepare("SELECT COUNT(*) FROM invoice_payment_allocations
                                  WHERE invoice_id = ? AND ABS(amount - ?) < 0.005 AND method = ? AND payment_date = ? AND created_at >= ?");
        $s->execute([$invoiceId, $amount, $method, $date, $since]);
        return (int)$s->fetchColumn() > 0;
    }

    private static function refuse(int $status, string $code, string $message): array
    {
        return ['success' => false, 'status' => $status, 'code' => $code, 'error' => $message];
    }

    // ── Seams (production defaults) ─────────────────────────────────────────────

    private function now(): string
    {
        if (isset($this->deps['now'])) return (string)($this->deps['now'])();
        try {
            $v = $this->db->query('SELECT NOW()')->fetchColumn();
            if ($v) return (string)$v;
        } catch (Throwable $e) { /* fall through */ }
        return date('Y-m-d H:i:s');
    }

    private function today(): string
    {
        return isset($this->deps['today']) ? (string)($this->deps['today'])() : substr($this->now(), 0, 10);
    }

    private function closedBefore(): ?string
    {
        if (isset($this->deps['closedBefore'])) return ($this->deps['closedBefore'])();
        return ClosedBooks::before($this->db);
    }

    private function depositFor(array $inv): ?array
    {
        if (isset($this->deps['deposit'])) return ($this->deps['deposit'])($inv);
        require_once __DIR__ . '/ReminderGate.php';
        return (new ReminderGate($this->db))->unlinkedDepositFor($inv);
    }

    private function allocate(int $invoiceId, float $amount, string $method, ?string $reference, string $date, int $userId): ?array
    {
        if (isset($this->deps['allocate'])) return ($this->deps['allocate'])($invoiceId, $amount, $method, $reference, $date, $userId);
        require_once dirname(__DIR__, 2) . '/Accounting/Services/InvoiceReconciliationService.php';
        return (new InvoiceReconciliationService($this->db))->applyAllocation($invoiceId, $amount, $method, $reference, $date, null, $userId);
    }

    private function log(int $userId, string $action, string $detail, int $invoiceId): void
    {
        if (isset($this->deps['log'])) { ($this->deps['log'])($userId, $action, $detail, $invoiceId); return; }
        if (function_exists('logActivityExtended')) logActivityExtended($userId, $action, $detail, null, null, null, $invoiceId);
    }

    /** Best effort after the commit, as the desktop recorder does: marketing attribution and the implied-consent clock. */
    private function afterPaid(int $invoiceId, float $amount): void
    {
        if (isset($this->deps['afterPaid'])) { ($this->deps['afterPaid'])($invoiceId, $amount); return; }
        try {
            $svc = dirname(__DIR__, 2) . '/Marketing/Services/AttributionService.php';
            if (is_file($svc)) { require_once $svc; AttributionService::onInvoicePaid($this->db, $invoiceId, $amount); }
        } catch (Throwable $e) {
            error_log('[InvoicePaymentRecord] attribution: ' . $e->getMessage());
        }
        try {
            $this->db->prepare("UPDATE contacts SET consent_email_implied_at = NOW() WHERE id = (SELECT contact_id FROM invoices WHERE id = ?)")->execute([$invoiceId]);
        } catch (Throwable $e) {
            error_log('[InvoicePaymentRecord] implied consent: ' . $e->getMessage());
        }
    }
}
