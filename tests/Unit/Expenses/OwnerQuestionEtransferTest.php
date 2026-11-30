<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** "Where should customers send e-Transfers?" — one question, asked before the first invoice goes out. */
class OwnerQuestionEtransferTest extends TestCase
{
    private function db(bool $invoice = true, ?string $payInstr = null): PDO
    {
        $db = new PDO('sqlite::memory:');
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $db->exec("CREATE TABLE ops_settings (setting_key TEXT, setting_value TEXT, description TEXT)");
        $db->exec("CREATE TABLE invoices (id INTEGER PRIMARY KEY)");
        $db->exec("CREATE TABLE expenses (id INTEGER PRIMARY KEY, status TEXT)");
        $db->exec("CREATE TABLE business_settings (id INTEGER PRIMARY KEY, company_phone TEXT, company_email TEXT, etransfer_email TEXT,
            invoice_message_header TEXT, invoice_payment_instructions TEXT, invoice_terms_text TEXT, invoice_footer_text TEXT)");
        $db->prepare("INSERT INTO business_settings (id, company_phone, company_email, invoice_payment_instructions) VALUES (1, '778 316 6065', 'claudia@x.ca', ?)")->execute([$payInstr]);
        if ($invoice) { $db->exec("INSERT INTO invoices (id) VALUES (1)"); }
        return $db;
    }

    private function keys(PDO $db): array { return array_column((new OwnerQuestionService($db))->open(), 'key'); }

    public function testNotDueBeforeTheFirstInvoice(): void
    {
        $this->assertNotContains('etransfer_address', $this->keys($this->db(false)));
    }

    public function testNotDueWhenTheBusinessAlreadyWroteItsPaymentInstructions(): void
    {
        $this->assertNotContains('etransfer_address', $this->keys($this->db(true, 'Pay Tim by cheque')));   // Mowology's case
    }

    public function testDueWithOneFieldPrefilledAndACallInsteadEscape(): void
    {
        $q = null;
        foreach ((new OwnerQuestionService($this->db()))->open() as $x) { if ($x['key'] === 'etransfer_address') { $q = $x; } }
        $this->assertNotNull($q);
        $this->assertSame('Where should customers send e-Transfers?', $q['title']);
        $this->assertSame('claudia@x.ca', $q['form']['fields'][0]['value']);
        $this->assertSame('call_instead', $q['choices'][0]['key']);
        $this->assertSame('Use this address', $q['confirm_label']);
        $this->assertFalse($q['optional']);
    }

    public function testAnswerSavesTheAddressAndFillsEmptyWording(): void
    {
        $db = $this->db();
        $r = (new OwnerQuestionService($db))->answer('etransfer_address', [], 1, ['etransfer_email' => ' Pay@X.ca ']);
        $this->assertTrue($r['ok']);
        $row = $db->query('SELECT * FROM business_settings')->fetch(PDO::FETCH_ASSOC);
        $this->assertSame('pay@x.ca', $row['etransfer_email']);
        $this->assertSame('Pay by Interac e-Transfer to pay@x.ca. Put the invoice number in the message.', $row['invoice_payment_instructions']);
        $this->assertNotContains('etransfer_address', $this->keys($db));
    }

    public function testBadEmailSavesNothing(): void
    {
        $db = $this->db();
        $r = (new OwnerQuestionService($db))->answer('etransfer_address', [], 1, ['etransfer_email' => 'not an email']);
        $this->assertFalse($r['ok']);
        $this->assertSame('bad_email', $r['error']);
        $this->assertNull($db->query('SELECT etransfer_email FROM business_settings')->fetchColumn());
        $this->assertContains('etransfer_address', $this->keys($db));
    }

    public function testCallInsteadPrintsNoEtransferLine(): void
    {
        $db = $this->db();
        $r = (new OwnerQuestionService($db))->answer('etransfer_address', ['call_instead'], 1);
        $this->assertTrue($r['ok']);
        $row = $db->query('SELECT * FROM business_settings')->fetch(PDO::FETCH_ASSOC);
        $this->assertNull($row['etransfer_email']);
        $this->assertSame('Call 778 316 6065 and we will arrange payment.', $row['invoice_payment_instructions']);
        $this->assertNotContains('etransfer_address', $this->keys($db));
    }
}
