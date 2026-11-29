<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** InvoiceFromPhoneService::createManual — a stand-alone invoice from the phone (property + lines), no visit. */
class InvoiceManualCreateTest extends TestCase
{
    private PDO $db;

    protected function setUp(): void
    {
        if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            $this->markTestSkipped('pdo_sqlite not available');
        }
        $this->db = new PDO('sqlite::memory:');
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->db->sqliteCreateFunction('CONCAT_WS', static function ($sep, ...$parts) { return implode($sep, array_filter($parts, 'strlen')); });
        $this->db->exec("CREATE TABLE contacts (id INTEGER PRIMARY KEY, first_name TEXT, last_name TEXT, email TEXT, employer_company_id INT, company_id INT)");
        $this->db->exec("CREATE TABLE properties (id INTEGER PRIMARY KEY, address TEXT, city TEXT, province TEXT, postal_code TEXT, site_contact_id INT, client_id INT)");
        $this->db->exec("CREATE TABLE clients (id INTEGER PRIMARY KEY, legacy_company_id INT, legacy_contact_id INT)");
        $this->db->exec("CREATE TABLE job_plans (id INTEGER PRIMARY KEY, client_id INT)");
        $this->db->exec("CREATE TABLE business_settings (gst_rate REAL, gst_registration TEXT)");
        $this->db->exec("CREATE TABLE ops_settings (setting_key TEXT, setting_value TEXT)");
        $this->db->exec("CREATE TABLE invoices (id INTEGER PRIMARY KEY AUTOINCREMENT, invoice_number TEXT, company_id INT, contact_id INT, property_id INT,
            plan_id INT, visit_id INT, contract_id INT, client_id INT, invoice_date TEXT, issue_date TEXT, due_date TEXT, subtotal REAL, tax_rate REAL, tax_amount REAL,
            gst_number TEXT, total_amount REAL, total REAL, balance_due REAL, notes TEXT, access_token TEXT, token_expires_at TEXT, service_address TEXT, service_city TEXT,
            service_province TEXT, service_postal_code TEXT, bill_to_name TEXT, status TEXT, created_by INT, source TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP)");
        $this->db->exec("CREATE TABLE invoice_line_items (id INTEGER PRIMARY KEY AUTOINCREMENT, invoice_id INT, description TEXT, quantity REAL, unit_price REAL, line_total REAL, sort_order INT)");
        $this->db->exec("CREATE TABLE invoice_contacts (id INTEGER PRIMARY KEY AUTOINCREMENT, invoice_id INT, contact_id INT, contact_role TEXT, email_address TEXT)");
        $this->db->exec("INSERT INTO contacts VALUES (4, 'Ann', 'Lee', 'ann@example.com', 12, NULL)");
        $this->db->exec("INSERT INTO properties VALUES (9, '1 Oak St', 'Vancouver', 'BC', 'V5K 1A1', 4, NULL)");
        $this->db->exec("INSERT INTO business_settings VALUES (5.0, '123456789RT0001')");
    }

    private function svc(array $pm = []): InvoiceFromPhoneService
    {
        return new class($this->db, $pm) extends InvoiceFromPhoneService {
            private $pm;
            public function __construct($db, $pm) { parent::__construct($db); $this->pm = $pm; }
            protected function nextNumber(): string { return 'INV-2026-0001'; }
            protected function newToken(): string { return 'tok'; }
            protected function managementRecipients(int $propertyId): array { return $this->pm; }
        };
    }

    private function line(string $d = 'Spring cleanup', $q = 2, $p = 40.125): array
    {
        return ['description' => $d, 'quantity' => $q, 'unit_price' => $p, 'line_total' => 1];
    }

    public function test_totals_are_worked_out_here_with_gst(): void
    {
        $r = $this->svc()->createManual(['property_id' => 9, 'lines' => [$this->line('  Spring cleanup ', 2, 40.125), $this->line('Mulch', 1, 10)]], 3);
        $this->assertTrue($r['success']);
        $this->assertSame(90.26, $r['subtotal']);          // 2 x 40.13 (price rounded to cents) + 10
        $this->assertSame(4.51, $r['tax_amount']);
        $this->assertSame(94.77, $r['total']);
        $inv = $this->db->query("SELECT * FROM invoices")->fetch(PDO::FETCH_ASSOC);
        $this->assertSame('draft', $inv['status']);
        $this->assertNull($inv['visit_id']);
        $this->assertSame(3, (int)$inv['created_by']);
        $this->assertSame(12, (int)$inv['company_id']);     // the contact's employer, not the person
        $this->assertSame('123456789RT0001', $inv['gst_number']);
        $this->assertSame(2, (int)$this->db->query("SELECT COUNT(*) FROM invoice_line_items")->fetchColumn());
        $this->assertSame('Spring cleanup', $this->db->query("SELECT description FROM invoice_line_items ORDER BY id LIMIT 1")->fetchColumn());
    }

    public function test_not_registered_for_gst_charges_none(): void
    {
        $this->db->exec("INSERT INTO ops_settings VALUES ('gst_registered', 'no')");
        $r = $this->svc()->createManual(['property_id' => 9, 'lines' => [$this->line('Mow', 1, 100)]], 3);
        $this->assertSame(0.0, $r['tax_amount']);
        $this->assertSame(100.0, $r['total']);
    }

    public function test_the_site_contact_gets_it_unless_a_management_firm_bills(): void
    {
        $this->svc()->createManual(['property_id' => 9, 'lines' => [$this->line('Mow', 1, 50)]], 3);
        $this->assertSame('ann@example.com', $this->db->query("SELECT email_address FROM invoice_contacts")->fetchColumn());

        $this->db->exec("DELETE FROM invoice_contacts");
        $this->svc([['contact_id' => 0, 'contact_role' => 'billing_contact', 'email_address' => 'ap@firm.example']])
             ->createManual(['property_id' => 9, 'lines' => [$this->line('Mow', 1, 50)]], 3);
        $this->assertSame(['ap@firm.example'], $this->db->query("SELECT email_address FROM invoice_contacts")->fetchAll(PDO::FETCH_COLUMN));
    }

    public function test_refusals_say_why_and_write_nothing(): void
    {
        $s = $this->svc();
        $this->assertSame('That property could not be found.', $s->createManual(['property_id' => 99, 'lines' => [$this->line()]], 3)['error']);
        $this->assertSame('An invoice needs at least one line.', $s->createManual(['property_id' => 9, 'lines' => []], 3)['error']);
        $this->assertSame('Every line needs a description.', $s->createManual(['property_id' => 9, 'lines' => [$this->line(' ')]], 3)['error']);
        $this->assertSame('Every line needs a quantity above zero.', $s->createManual(['property_id' => 9, 'lines' => [$this->line('x', 0)]], 3)['error']);
        $this->assertSame("A line can't have a negative price.", $s->createManual(['property_id' => 9, 'lines' => [$this->line('x', 1, -1)]], 3)['error']);
        $this->assertSame('An invoice needs a total above zero.', $s->createManual(['property_id' => 9, 'lines' => [$this->line('x', 1, 0)]], 3)['error']);
        $this->assertSame(0, (int)$this->db->query("SELECT COUNT(*) FROM invoices")->fetchColumn());
    }

    public function test_a_number_that_is_not_a_number_is_refused_not_stored_as_free(): void
    {
        foreach (['abc', '', true, '1e999', NAN, INF, null, [], '1,5'] as $bad) {
            $r = InvoiceFromPhoneService::buildManualLines([['description' => 'x', 'quantity' => 1, 'unit_price' => $bad]]);
            $this->assertSame('Every line needs a valid price.', $r, var_export($bad, true));
            $q = InvoiceFromPhoneService::buildManualLines([['description' => 'x', 'quantity' => $bad, 'unit_price' => 1]]);
            $this->assertSame('Every line needs a quantity above zero.', $q, var_export($bad, true));
        }
        $ok = InvoiceFromPhoneService::buildManualLines([['description' => 'x', 'quantity' => '2', 'unit_price' => '10.50'], ['description' => 'y', 'quantity' => 1.5, 'unit_price' => 4]]);
        $this->assertSame([21.0, 6.0], array_column($ok, 'line_total'));
    }

    public function test_the_draft_is_stamped_as_made_on_the_phone(): void
    {
        $this->svc()->createManual(['property_id' => 9, 'lines' => [$this->line('Mow', 1, 50)]], 3);
        $this->assertSame('phone_manual', $this->db->query("SELECT source FROM invoices")->fetchColumn());
    }

    public function test_too_many_lines_refused(): void
    {
        $many = array_fill(0, InvoiceFromPhoneService::MAX_LINES + 1, $this->line());
        $this->assertStringContainsString('at most', InvoiceFromPhoneService::buildManualLines($many));
    }

    public function test_a_manual_draft_shows_in_drafts_but_a_contract_draft_does_not(): void
    {
        $this->svc()->createManual(['property_id' => 9, 'lines' => [$this->line('Mow', 1, 50)]], 3);
        $this->db->exec("INSERT INTO invoices (invoice_number, status, created_by, contract_id, total_amount) VALUES ('INV-C', 'draft', 3, 5, 10)");
        $this->db->exec("INSERT INTO invoices (invoice_number, status, created_by, total_amount) VALUES ('INV-OTHER', 'draft', 8, 10)");
        $this->db->exec("INSERT INTO invoices (invoice_number, status, created_by, contract_id, visit_id, total_amount) VALUES ('INV-CV', 'draft', 3, 5, 77, 10)");   // a contract draft tied to a visit
        $this->db->exec("INSERT INTO invoices (invoice_number, status, created_by, total_amount) VALUES ('INV-DESK', 'draft', 3, 10)");   // a planless desktop draft someone is holding
        $d = $this->svc()->drafts(3);
        $this->assertCount(1, $d);
        $this->assertSame('INV-2026-0001', $d[0]['number']);
    }

    public function test_the_review_shows_lines_totals_due_date_and_who_it_goes_to(): void
    {
        $this->svc()->createManual(['property_id' => 9, 'lines' => [$this->line('Mow', 2, 50), $this->line('Edge', 1, 10)], 'notes' => 'Thanks'], 3);
        $d = $this->svc()->draftDetail(1, 3);
        $this->assertSame('INV-2026-0001', $d['number']);
        $this->assertSame('Ann Lee', $d['client']);
        $this->assertSame(['Mow', 'Edge'], array_column($d['lines'], 'description'));
        $this->assertSame(110.0, $d['subtotal']); $this->assertSame(115.5, $d['total']);
        $this->assertSame([['name' => 'Ann Lee', 'email' => 'ann@example.com']], $d['recipients']);
        $this->assertTrue($d['can_send']);
        $this->assertSame(date('Y-m-d', strtotime('+30 days')), $d['due_date']);
    }

    public function test_no_recipient_email_blocks_send(): void
    {
        $this->db->exec("UPDATE contacts SET email = ''");
        $this->svc()->createManual(['property_id' => 9, 'lines' => [$this->line('Mow', 1, 50)]], 3);
        $d = $this->svc()->draftDetail(1, 3);
        $this->assertSame([], $d['recipients']); $this->assertFalse($d['can_send']);
    }

    public function test_only_your_own_phone_drafts_can_be_reviewed(): void
    {
        $this->svc()->createManual(['property_id' => 9, 'lines' => [$this->line('Mow', 1, 50)]], 3);
        $this->assertNull($this->svc()->draftDetail(1, 8));
        $this->db->exec("INSERT INTO invoices (invoice_number, status, created_by, total_amount) VALUES ('INV-DESK', 'draft', 3, 10)");
        $this->assertNull($this->svc()->draftDetail(2, 3));
        $this->db->exec("UPDATE invoices SET status = 'sent' WHERE id = 1");
        $this->assertNull($this->svc()->draftDetail(1, 3));
    }
}
