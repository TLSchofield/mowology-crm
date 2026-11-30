<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class InvoicePaymentRecordServiceTest extends TestCase
{
    private PDO $db;
    private string $now = '2026-11-29 10:00:00';
    private ?string $closed = '2026-01-01';
    private ?array $deposit = null;
    /** @var array<int,array> */
    private array $logs = [];
    private int $paidHooks = 0;

    protected function setUp(): void
    {
        $this->db = new PDO('sqlite::memory:');
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->db->exec("CREATE TABLE invoices (id INTEGER PRIMARY KEY, invoice_number TEXT, status TEXT, total REAL, amount_paid REAL DEFAULT 0,
                balance_due REAL, due_date TEXT, issue_date TEXT, created_at TEXT, contact_id INT, payment_method TEXT, payment_reference TEXT);
            CREATE TABLE invoice_payment_allocations (id INTEGER PRIMARY KEY AUTOINCREMENT, invoice_id INT, transaction_id INT, amount REAL,
                payment_date TEXT, method TEXT, reference TEXT, created_by INT, created_at TEXT);");
        $this->db->exec("INSERT INTO invoices (id, invoice_number, status, total, amount_paid, balance_due, due_date, issue_date, created_at, contact_id) VALUES
            (1,'INV-1','sent',200,0,200,'2026-11-10','2026-10-25','2026-10-25',5),
            (2,'INV-2','draft',100,0,100,'2026-11-10','2026-10-25','2026-10-25',5),
            (3,'INV-3','paid',100,100,0,'2026-11-10','2026-10-25','2026-10-25',5),
            (4,'INV-4','cancelled',100,0,100,'2026-11-10','2026-10-25','2026-10-25',5),
            (5,'INV-5','overdue',50,0,50,'2026-11-01','2026-10-25','2026-10-25',5)");
        $this->logs = [];
        $this->paidHooks = 0;
        $this->deposit = null;
    }

    private function svc(): InvoicePaymentRecordService
    {
        return new InvoicePaymentRecordService($this->db, [
            'now' => fn() => $this->now,
            'closedBefore' => fn() => $this->closed,
            'deposit' => fn() => $this->deposit,
            'log' => function ($u, $a, $d, $i) { $this->logs[] = compact('u', 'a', 'd', 'i'); },
            'afterPaid' => function () { $this->paidHooks++; },
            // Stand-in for InvoiceReconciliationService::applyAllocation (its own behaviour is shared with the desktop).
            'allocate' => function ($id, $amt, $method, $ref, $date, $uid) {
                $inv = $this->db->query("SELECT balance_due, amount_paid FROM invoices WHERE id = $id")->fetch(PDO::FETCH_ASSOC);
                $applied = round(min($amt, max(0, (float)$inv['balance_due'])), 2);
                if ($applied <= 0) return null;
                $this->db->prepare("INSERT INTO invoice_payment_allocations (invoice_id, amount, payment_date, method, reference, created_by, created_at) VALUES (?,?,?,?,?,?,?)")
                    ->execute([$id, $applied, $date, $method, $ref, $uid, $this->now]);
                $bal = round((float)$inv['balance_due'] - $applied, 2);
                $this->db->prepare("UPDATE invoices SET amount_paid = ?, balance_due = ?, status = ? WHERE id = ?")
                    ->execute([round((float)$inv['amount_paid'] + $applied, 2), $bal, $bal <= 0.005 ? 'paid' : 'partial', $id]);
                return ['applied' => $applied, 'fully_paid' => $bal <= 0.005, 'status' => $bal <= 0.005 ? 'paid' : 'partial'];
            },
        ]);
    }

    private function rec(array $over = []): array
    {
        return $this->svc()->record($over + ['invoice_id' => 1, 'amount' => '200.00', 'method' => 'cheque', 'payment_date' => '2026-11-28', 'reference' => '1042'], 9);
    }

    public function testFullPaymentPaysTheInvoiceOnceAndLogsWho(): void
    {
        $r = $this->rec();
        self::assertTrue($r['success']);
        self::assertSame('paid', $r['invoice']['status']);
        self::assertTrue($r['invoice']['fully_paid']);
        self::assertSame(0.0, $r['invoice']['balance_due']);
        self::assertSame(200.0, $r['payment']['amount']);
        self::assertSame(1, (int)$this->db->query("SELECT COUNT(*) FROM invoice_payment_allocations")->fetchColumn());
        self::assertSame('1042', $this->db->query("SELECT payment_reference FROM invoices WHERE id=1")->fetchColumn());
        self::assertSame('cheque', $this->db->query("SELECT payment_method FROM invoices WHERE id=1")->fetchColumn());
        self::assertCount(1, $this->logs);
        self::assertSame(9, $this->logs[0]['u']);
        self::assertSame(1, $this->paidHooks);
    }

    public function testPartialPaymentLeavesABalanceAndNoPaidHooks(): void
    {
        $r = $this->rec(['amount' => '75.50']);
        self::assertTrue($r['success']);
        self::assertSame('partial', $r['invoice']['status']);
        self::assertSame(124.5, $r['invoice']['balance_due']);
        self::assertFalse($r['invoice']['fully_paid']);
        self::assertSame(0, $this->paidHooks);
    }

    public function testBadAmountsAreRefusedAndNothingIsWritten(): void
    {
        foreach (['0', '-5', '-0.01', 'abc', '', '12.345', '1e3', '$50', null, 0, -10, 50.123, '99999999999'] as $bad) {
            $r = $this->rec(['amount' => $bad]);
            self::assertFalse($r['success'], var_export($bad, true));
            self::assertSame('bad_amount', $r['code'], var_export($bad, true));
            self::assertSame(422, $r['status']);
        }
        self::assertSame(0, (int)$this->db->query("SELECT COUNT(*) FROM invoice_payment_allocations")->fetchColumn());
    }

    public function testAnAmountAboveTheBalanceIsRefusedNotCapped(): void
    {
        $r = $this->rec(['amount' => '200.01']);
        self::assertSame('over_balance', $r['code']);
        self::assertSame(0, (int)$this->db->query("SELECT COUNT(*) FROM invoice_payment_allocations")->fetchColumn());
        self::assertSame(200.0, (float)$this->db->query("SELECT balance_due FROM invoices WHERE id=1")->fetchColumn());
    }

    public function testNoCardMethodsAndOnlyThreeAllowed(): void
    {
        foreach (['credit_card', 'card', 'stripe', 'other', '', 'CASH'] as $m) {
            self::assertSame('bad_method', $this->rec(['method' => $m])['code'], $m);
        }
        foreach (['cash', 'cheque', 'e_transfer'] as $i => $m) {
            $this->db->exec("UPDATE invoices SET status='sent', amount_paid=0, balance_due=200 WHERE id=1");
            $this->db->exec("DELETE FROM invoice_payment_allocations");
            self::assertTrue($this->rec(['method' => $m])['success'], $m);
        }
    }

    public function testInvoiceStatesAndUnknownInvoice(): void
    {
        self::assertSame('not_payable', $this->rec(['invoice_id' => 2])['code']);
        self::assertSame('already_paid', $this->rec(['invoice_id' => 3])['code']);
        self::assertSame('not_payable', $this->rec(['invoice_id' => 4])['code']);
        $r = $this->rec(['invoice_id' => 999]);
        self::assertSame('not_found', $r['code']);
        self::assertSame(404, $r['status']);
        self::assertSame('bad_invoice', $this->rec(['invoice_id' => 0])['code']);
    }

    public function testDates(): void
    {
        self::assertSame('bad_date', $this->rec(['payment_date' => '2026-02-30'])['code']);
        self::assertSame('bad_date', $this->rec(['payment_date' => 'yesterday'])['code']);
        self::assertSame('bad_date', $this->rec(['payment_date' => '2026-11-30'])['code'], 'future');
        self::assertSame('closed_period', $this->rec(['payment_date' => '2025-12-31'])['code']);
        self::assertTrue($this->rec(['payment_date' => '2026-01-01'])['success'], 'the first open day is fine');
        $this->closed = null;
        $this->db->exec("UPDATE invoices SET status='sent', amount_paid=0, balance_due=200 WHERE id=1");
        $this->db->exec("DELETE FROM invoice_payment_allocations");
        self::assertTrue($this->rec(['payment_date' => '2020-05-05'])['success'], 'a business with nothing closed books any year');
    }

    public function testDefaultDateIsToday(): void
    {
        $r = $this->svc()->record(['invoice_id' => 1, 'amount' => '10', 'method' => 'cash'], 9);
        self::assertSame('2026-11-29', $r['payment']['date']);
    }

    public function testADepositThatMayAlreadyBeThisPaymentBlocksIt(): void
    {
        $this->deposit = ['transaction_id' => 77, 'transaction_date' => '2026-11-27', 'amount' => 200.0, 'description' => 'x'];
        $r = $this->rec(['method' => 'e_transfer']);
        self::assertSame('deposit_may_match', $r['code']);
        self::assertSame(409, $r['status']);
        self::assertSame('2026-11-27', $r['deposit']['date']);
        self::assertStringNotContainsString('77', json_encode($r), 'no bank line id in the answer');
        self::assertSame(0, (int)$this->db->query("SELECT COUNT(*) FROM invoice_payment_allocations")->fetchColumn());
    }

    public function testSamePaymentTwiceInTwoMinutesIsRefusedButASecondPartialLaterIsFine(): void
    {
        self::assertTrue($this->rec(['amount' => '50'])['success']);
        self::assertSame('duplicate_recent', $this->rec(['amount' => '50'])['code']);
        self::assertSame(1, (int)$this->db->query("SELECT COUNT(*) FROM invoice_payment_allocations")->fetchColumn());
        self::assertTrue($this->rec(['amount' => '60'])['success'], 'a different amount is a different payment');
        $this->now = '2026-11-29 10:03:00';
        self::assertTrue($this->rec(['amount' => '50'])['success'], 'after two minutes it is allowed');
    }

    public function testADifferentUserCannotRecordTheSamePaymentInsideTwoMinutes(): void
    {
        self::assertTrue($this->rec(['amount' => '50'])['success']);
        $r = $this->svc()->record(['invoice_id' => 1, 'amount' => '50', 'method' => 'cheque', 'payment_date' => '2026-11-28'], 10);
        self::assertSame('duplicate_recent', $r['code']);
    }

    public function testNothingAfterTheCommitCanTurnARecordedPaymentIntoAFailure(): void
    {
        $svc = new InvoicePaymentRecordService($this->db, [
            'now' => fn() => $this->now, 'closedBefore' => fn() => null, 'deposit' => fn() => null,
            'afterPaid' => function () { throw new RuntimeException('attribution table gone'); },
            'log' => function () {},
            'allocate' => function ($id, $amt) {
                $this->db->prepare("INSERT INTO invoice_payment_allocations (invoice_id, amount, payment_date, method, created_by, created_at) VALUES (?,?,?,?,?,?)")
                    ->execute([$id, $amt, '2026-11-28', 'cash', 9, $this->now]);
                $this->db->exec("UPDATE invoices SET amount_paid = 200, balance_due = 0, status = 'paid' WHERE id = $id");
                return ['applied' => $amt, 'fully_paid' => true, 'status' => 'paid'];
            },
        ]);
        $r = $svc->record(['invoice_id' => 1, 'amount' => '200', 'method' => 'cash', 'payment_date' => '2026-11-28'], 9);
        self::assertTrue($r['success']);
        self::assertSame('paid', $r['invoice']['status']);
    }

    public function testRaceTheSecondRequestSeesTheNewBalance(): void
    {
        self::assertTrue($this->rec(['amount' => '200'])['success']);
        $second = $this->rec(['amount' => '200', 'method' => 'cash']);
        self::assertSame('already_paid', $second['code']);
        self::assertSame(1, (int)$this->db->query("SELECT COUNT(*) FROM invoice_payment_allocations")->fetchColumn());
    }

    public function testTooLongReferenceAndNote(): void
    {
        self::assertSame('bad_reference', $this->rec(['reference' => str_repeat('x', 101)])['code']);
        self::assertSame('bad_notes', $this->rec(['notes' => str_repeat('x', 201)])['code']);
    }

    public function testAThrowingAllocatorRollsBackAndLeaksNoDetail(): void
    {
        $svc = new InvoicePaymentRecordService($this->db, [
            'now' => fn() => $this->now, 'closedBefore' => fn() => null, 'deposit' => fn() => null,
            'allocate' => function () { throw new PDOException('SQLSTATE[42S02]: Base table mowology_landscape_crm.secret missing'); },
        ]);
        $r = $svc->record(['invoice_id' => 1, 'amount' => '10', 'method' => 'cash'], 9);
        self::assertSame('server_error', $r['code']);
        self::assertStringNotContainsString('SQLSTATE', json_encode($r));
        self::assertFalse($this->db->inTransaction());
    }

    public function testParseAmount(): void
    {
        self::assertSame(12.5, InvoicePaymentRecordService::parseAmount('12.5'));
        self::assertSame(12.5, InvoicePaymentRecordService::parseAmount(12.5));
        self::assertSame(12.0, InvoicePaymentRecordService::parseAmount(12));
        self::assertNull(InvoicePaymentRecordService::parseAmount(' -1'));
        self::assertNull(InvoicePaymentRecordService::parseAmount(NAN));
        self::assertNull(InvoicePaymentRecordService::parseAmount([1]));
    }

    public function testSummaryForTheScreen(): void
    {
        $this->rec(['amount' => '50']);
        $s = $this->svc()->summary(1);
        self::assertSame('partial', $s['invoice']['status']);
        self::assertTrue($s['can_record']);
        self::assertCount(1, $s['payments']);
        self::assertSame(['cash', 'cheque', 'e_transfer'], $s['methods']);
        $this->deposit = ['transaction_id' => 1, 'transaction_date' => '2026-11-27', 'amount' => 150.0];
        $s = $this->svc()->summary(1);
        self::assertFalse($s['can_record']);
        self::assertSame('deposit_may_match', $s['hold']['code']);
        self::assertFalse($this->svc()->summary(3)['can_record']);
        self::assertNull($this->svc()->summary(404)['invoice']);
    }
}
