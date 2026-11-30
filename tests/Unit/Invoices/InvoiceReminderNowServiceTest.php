<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class InvoiceReminderNowServiceTest extends TestCase
{
    private PDO $db;
    /** @var array<int,array> */
    private array $mails = [];
    private bool $mailOk = true;
    private string $now = '2026-11-29 10:00:00';
    private array $decision;

    protected function setUp(): void
    {
        $this->db = new PDO('sqlite::memory:');
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->db->exec("CREATE TABLE invoices (id INTEGER PRIMARY KEY, invoice_number TEXT, status TEXT, total REAL, balance_due REAL,
                due_date TEXT, issue_date TEXT, created_at TEXT, access_token TEXT, contact_id INT, company_id INT, property_id INT,
                reminder_count INT DEFAULT 0, first_reminder_sent_at TEXT, last_reminder_sent_at TEXT);
            CREATE TABLE activity_log (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INT, action TEXT, details TEXT, invoice_id INT, created_at TEXT);");
        $this->db->exec("INSERT INTO invoices (id, invoice_number, status, total, balance_due, due_date, issue_date, created_at, access_token, contact_id)
            VALUES (1,'INV-2026-0001','overdue',100,100,'2026-11-01','2026-10-15','2026-10-15','tok',5),
                   (2,'INV-2026-0002','draft',100,100,'2026-11-01','2026-10-15','2026-10-15',NULL,5),
                   (3,'INV-2026-0003','paid',100,0,'2026-11-01','2026-10-15','2026-10-15',NULL,5)");
        $person = ['contact_id' => 5, 'contact_name' => 'Pat Client', 'contact_role' => 'primary_recipient', 'email_address' => 'pat@example.com', 'receive_sms' => true, 'phone' => '6045550100'];
        $this->decision = ['reason' => 'ok', 'type' => 'overdue', 'tone' => ['tone' => 'neutral'], 'recipients' => [$person]];
        $this->mails = [];
        $this->mailOk = true;
    }

    private function svc(array $over = []): InvoiceReminderNowService
    {
        return new InvoiceReminderNowService($this->db, $over + [
            'recipients' => fn() => [['contact_id' => 5, 'contact_name' => 'Pat Client', 'contact_role' => 'primary_recipient', 'email_address' => 'pat@example.com', 'receive_sms' => true, 'phone' => '6045550100']],
            'decide'  => fn() => $this->decision,
            'onTheWay' => fn() => false,
            'pdf'     => fn() => '/tmp/x.pdf',
            'blocked' => function () {},
            'mail'    => function ($to, $subject, $html, $attach) { $this->mails[] = compact('to', 'subject', 'attach'); return $this->mailOk; },
            'sms'     => fn() => true,
            'wrap'    => fn($b) => $b,
            'now'     => fn() => $this->now,
            'siteUrl' => fn() => 'https://example.test',
        ]);
    }

    public function testSendsOneEmailRecordsLastSentAndAuditButNotTheCronCount(): void
    {
        $r = $this->svc()->send(1, 9);
        self::assertTrue($r['success']);
        self::assertCount(1, $this->mails);
        self::assertSame('pat@example.com', $this->mails[0]['to']);
        self::assertNull($this->mails[0]['attach']);
        $row = $this->db->query("SELECT reminder_count, first_reminder_sent_at, last_reminder_sent_at FROM invoices WHERE id=1")->fetch(PDO::FETCH_ASSOC);
        self::assertSame(0, (int)$row['reminder_count']);
        self::assertSame($this->now, $row['last_reminder_sent_at']);
        self::assertSame($this->now, $row['first_reminder_sent_at']);
        $log = $this->db->query("SELECT user_id, action, details FROM activity_log")->fetchAll(PDO::FETCH_ASSOC);
        self::assertCount(1, $log);
        self::assertSame(9, (int)$log[0]['user_id']);
        self::assertSame(InvoiceReminderNowService::ACTION, $log[0]['action']);
        self::assertStringContainsString('pat@example.com', $log[0]['details']);
    }

    public function testSecondSendInsideADayIsRefusedAndMailsNothing(): void
    {
        self::assertTrue($this->svc()->send(1, 9)['success']);
        $this->now = '2026-11-29 20:00:00';
        $r = $this->svc()->send(1, 9);
        self::assertFalse($r['success']);
        self::assertSame(429, $r['status']);
        self::assertSame('too_soon', $r['code']);
        self::assertSame('2026-11-30 10:00:00', $r['next_allowed_at']);
        self::assertCount(1, $this->mails, 'one email in total');
        $this->now = '2026-11-30 10:00:01';
        self::assertTrue($this->svc()->send(1, 9)['success'], 'allowed again after 24 hours');
        self::assertCount(2, $this->mails);
    }

    public function testACronReminderTodayAlsoBlocksAManualOne(): void
    {
        $this->db->exec("UPDATE invoices SET last_reminder_sent_at = '2026-11-29 09:00:00' WHERE id = 1");
        $r = $this->svc()->send(1, 9);
        self::assertSame('too_soon', $r['code']);
        self::assertCount(0, $this->mails);
    }

    public function testSoftHoldNeedsConfirmAndHardHoldsNeverSend(): void
    {
        $this->decision['reason'] = 'recent_payment';
        $held = $this->svc()->send(1, 9);
        self::assertSame('held', $held['code']);
        self::assertTrue($held['hold']['soft']);
        self::assertCount(0, $this->mails);
        self::assertNull($this->db->query("SELECT last_reminder_sent_at FROM invoices WHERE id=1")->fetchColumn(), 'a held request takes no claim');

        self::assertTrue($this->svc()->send(1, 9, true)['success']);

        $this->db->exec("UPDATE invoices SET last_reminder_sent_at = NULL WHERE id = 1");
        $this->decision['reason'] = 'ap_inbox';
        $ap = $this->svc()->send(1, 9, true);
        self::assertSame('only_ap_inbox', $ap['code'], 'confirm never overrides an AP-only invoice');
        self::assertCount(1, $this->mails);
    }

    public function testPaymentOnTheWayNotPayableDraftPaidAndMissing(): void
    {
        self::assertSame('payment_on_the_way', $this->svc(['onTheWay' => fn() => true])->send(1, 9)['code']);
        self::assertSame('not_payable', $this->svc()->send(2, 9)['code']);
        self::assertSame('already_paid', $this->svc()->send(3, 9)['code']);
        self::assertSame(404, $this->svc()->send(99, 9)['status']);
        self::assertSame('no_recipient', $this->svc(['recipients' => fn() => [], 'decide' => fn() => $this->decision])->send(1, 9)['code']);
        self::assertCount(0, $this->mails);
    }

    public function testFailedDeliveryPutsTheClaimBackSoARetryWorks(): void
    {
        $this->mailOk = false;
        $r = $this->svc()->send(1, 9);
        self::assertSame('delivery_failed', $r['code']);
        self::assertNull($this->db->query("SELECT last_reminder_sent_at FROM invoices WHERE id=1")->fetchColumn());
        self::assertSame(0, (int)$this->db->query("SELECT COUNT(*) FROM activity_log")->fetchColumn());
        $this->mailOk = true;
        self::assertTrue($this->svc()->send(1, 9)['success']);
    }

    public function testAnAccountsPayableAddressGetsThePdfOrNothing(): void
    {
        $ap = ['contact_id' => 0, 'contact_name' => '', 'contact_role' => 'accounting', 'email_address' => 'ap@pm.example', 'receive_sms' => false, 'phone' => null];
        $this->decision['recipients'] = [$ap];
        $r = $this->svc()->send(1, 9);
        self::assertTrue($r['success']);
        self::assertSame('/tmp/x.pdf', $this->mails[0]['attach']);
        self::assertTrue($r['sent']['emails'][0]['pdf']);

        $this->db->exec("UPDATE invoices SET last_reminder_sent_at = NULL WHERE id = 1");
        $this->mails = [];
        $blocked = [];
        $r = $this->svc(['pdf' => fn() => null, 'blocked' => function ($id, $ctx) use (&$blocked) { $blocked[] = [$id, $ctx]; }])->send(1, 9);
        self::assertSame('pdf_unavailable', $r['code']);
        self::assertCount(0, $this->mails, 'no link-only mail to an AP inbox');
        self::assertSame([[1, 'reminder']], $blocked);
        self::assertNull($this->db->query("SELECT last_reminder_sent_at FROM invoices WHERE id=1")->fetchColumn());
    }

    public function testPerUserHourlyCap(): void
    {
        $ins = $this->db->prepare("INSERT INTO activity_log (user_id, action, details, invoice_id, created_at) VALUES (9, ?, 'x', 50, '2026-11-29 09:30:00')");
        for ($i = 0; $i < InvoiceReminderNowService::USER_HOURLY_CAP; $i++) $ins->execute([InvoiceReminderNowService::ACTION]);
        $r = $this->svc()->send(1, 9);
        self::assertSame('rate_limited', $r['code']);
        self::assertSame(429, $r['status']);
        self::assertCount(0, $this->mails);
        self::assertTrue($this->svc()->send(1, 10)['success'], 'another user is not capped');
    }

    public function testAThrowingMailerKeepsTheClaimAndLeaksNoDetail(): void
    {
        $r = $this->svc(['mail' => function () { throw new RuntimeException('SMTP password rejected for smtp.secret.host'); }])->send(1, 9);
        self::assertSame('server_error', $r['code']);
        self::assertSame(500, $r['status']);
        self::assertStringNotContainsString('SMTP', json_encode($r));
        self::assertNotNull($this->db->query("SELECT last_reminder_sent_at FROM invoices WHERE id=1")->fetchColumn(), 'claim kept: a retry cannot mail twice');
    }

    public function testSmsOnlyWhenAskedAndConsented(): void
    {
        $texts = 0;
        $svc = fn() => $this->svc(['sms' => function () use (&$texts) { $texts++; return true; }]);
        self::assertSame(0, $svc()->send(1, 9)['sent']['sms']);
        self::assertSame(0, $texts);
        $this->db->exec("UPDATE invoices SET last_reminder_sent_at = NULL WHERE id = 1");
        self::assertSame(1, $svc()->send(1, 9, false, true)['sent']['sms']);
    }

    public function testAFailedEmailNeverLeavesATextBehind(): void
    {
        $texts = 0;
        $this->mailOk = false;
        $r = $this->svc(['sms' => function () use (&$texts) { $texts++; return true; }])->send(1, 9, false, true);
        self::assertSame('delivery_failed', $r['code']);
        self::assertSame(0, $texts, 'the text says check your email, so it waits for the email');
        self::assertNull($this->db->query("SELECT last_reminder_sent_at FROM invoices WHERE id=1")->fetchColumn());
    }

    public function testAPaymentLandingBetweenTheLookAndTheClaimIsNeverChased(): void
    {
        // The invoice is payable when first read, paid by the time the claim is taken.
        $reads = 0;
        $svc = $this->svc(['recipients' => function () use (&$reads) {
            $reads++;
            $this->db->exec("UPDATE invoices SET status='paid', balance_due=0 WHERE id = 1");
            return [['contact_id' => 5, 'contact_name' => 'Pat', 'contact_role' => 'primary_recipient', 'email_address' => 'pat@example.com', 'receive_sms' => false, 'phone' => null]];
        }]);
        $r = $svc->send(1, 9);
        self::assertFalse($r['success']);
        self::assertSame('already_paid', $r['code']);
        self::assertCount(0, $this->mails);
        self::assertNull($this->db->query("SELECT last_reminder_sent_at FROM invoices WHERE id=1")->fetchColumn());
    }

    public function testPreviewTellsTheScreenWhatWillHappen(): void
    {
        $p = $this->svc()->preview(1, 9);
        self::assertTrue($p['can_send']);
        self::assertNull($p['hold']);
        self::assertSame('pat@example.com', $p['recipients'][0]['email']);
        $this->svc()->send(1, 9);
        $p = $this->svc()->preview(1, 9);
        self::assertFalse($p['can_send']);
        self::assertSame($this->now, $p['last_sent_at']);
        self::assertSame('manual', $p['last_sent_kind']);
        $this->decision['reason'] = 'before_grace';
        $this->db->exec("UPDATE invoices SET last_reminder_sent_at = NULL WHERE id = 1");
        $p = $this->svc()->preview(1, 9);
        self::assertSame('before_grace', $p['hold']['code']);
        self::assertTrue($p['hold']['soft']);
    }
}
