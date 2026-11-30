<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 3) . '/app/Modules/Quotes/Services/DraftQuoteEmailService.php';

class DraftQuoteEmailServiceTest extends TestCase
{
    private function db(string $status = 'draft', ?string $email = null, ?int $contact = 1): PDO
    {
        $db = new PDO('sqlite::memory:');
        $db->exec("CREATE TABLE quotes (id INTEGER PRIMARY KEY, status TEXT, contact_id INTEGER)");
        $db->exec("CREATE TABLE contacts (id INTEGER PRIMARY KEY, email TEXT)");
        $db->prepare("INSERT INTO contacts (id, email) VALUES (1, ?)")->execute([$email]);
        $db->prepare("INSERT INTO quotes (id, status, contact_id) VALUES (5, ?, ?)")->execute([$status, $contact]);
        return $db;
    }

    public function test_clean_accepts_a_plain_address_and_lowercases(): void
    {
        $this->assertSame('dana@example.com', DraftQuoteEmailService::clean('  Dana@Example.com '));
        $this->assertNull(DraftQuoteEmailService::clean('dana at example'));
        $this->assertNull(DraftQuoteEmailService::clean(''));
    }

    public function test_fills_an_empty_email_on_a_draft(): void
    {
        $db = $this->db();
        $r = (new DraftQuoteEmailService($db))->fill(5, 'dana@example.com');
        $this->assertTrue($r['ok']);
        $this->assertSame('dana@example.com', $db->query("SELECT email FROM contacts WHERE id = 1")->fetchColumn());
    }

    public function test_never_overwrites_an_existing_email(): void
    {
        $db = $this->db('draft', 'old@example.com');
        $r = (new DraftQuoteEmailService($db))->fill(5, 'new@example.com');
        $this->assertFalse($r['ok']);
        $this->assertSame('old@example.com', $db->query("SELECT email FROM contacts WHERE id = 1")->fetchColumn());
    }

    public function test_refuses_a_quote_that_has_gone_out_or_has_no_client(): void
    {
        $this->assertFalse((new DraftQuoteEmailService($this->db('sent')))->fill(5, 'a@b.ca')['ok']);
        $this->assertFalse((new DraftQuoteEmailService($this->db('draft', null, 0)))->fill(5, 'a@b.ca')['ok']);
        $this->assertFalse((new DraftQuoteEmailService($this->db()))->fill(99, 'a@b.ca')['ok']);
    }
}
