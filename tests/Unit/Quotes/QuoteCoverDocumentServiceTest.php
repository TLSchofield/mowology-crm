<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** Saving a client's cover page and what the email may carry (2026-12-03). Runs against in-memory SQLite and a temp folder. */
class QuoteCoverDocumentServiceTest extends TestCase
{
    private PDO $db;
    private string $dir;
    private QuoteCoverDocumentService $svc;

    protected function setUp(): void
    {
        if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            $this->markTestSkipped('pdo_sqlite not available');
        }
        $this->db = new PDO('sqlite::memory:');
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->db->exec("CREATE TABLE quote_covers (id INTEGER PRIMARY KEY AUTOINCREMENT, contact_id INT, company_id INT, client_name TEXT,
            version INT, intro TEXT, closing TEXT, sections_text TEXT, pdf_file TEXT, created_by INT, created_at TEXT DEFAULT CURRENT_TIMESTAMP)");
        $this->db->exec("CREATE TABLE quote_cover_sends (id INTEGER PRIMARY KEY AUTOINCREMENT, cover_id INT, to_email TEXT, cc_emails TEXT,
            subject TEXT, quote_ids TEXT, sent_by INT, sent_at TEXT DEFAULT CURRENT_TIMESTAMP)");
        $this->dir = sys_get_temp_dir() . '/mw-covers-' . uniqid();
        mkdir($this->dir);
        $dir = $this->dir;
        $this->svc = new class($this->db, $dir) extends QuoteCoverDocumentService {
            private string $d;
            public function __construct(PDO $db, string $d) { parent::__construct($db); $this->d = $d; }
            protected function folder(): string { return $this->d; }
        };
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $f) { @unlink($f); }
        @rmdir($this->dir);
    }

    private function clean(): array
    {
        return ['intro' => 'Hello', 'closing' => 'Thanks', 'sections' => [
            ['property_id' => 1, 'quote_id' => 9, 'notes' => 'Gate code 1'],
            ['property_id' => 2, 'quote_id' => null, 'notes' => ''],
        ]];
    }

    public function test_save_numbers_versions_and_stores_the_file(): void
    {
        $a = $this->svc->save(47, null, 'Michelle Henry', $this->clean(), "%PDF-1.4 one", 3);
        $b = $this->svc->save(47, null, 'Michelle Henry', $this->clean(), "%PDF-1.4 two", 3);
        $this->assertTrue($a['ok']);
        $this->assertSame(1, $a['version']);
        $this->assertSame(2, $b['version']);
        $this->assertSame('Cover-Michelle-Henry-v1-' . $a['id'] . '.pdf', $a['file']);
        $this->assertStringEqualsFile($this->dir . '/' . $a['file'], '%PDF-1.4 one');
        // another client starts at 1
        $c = $this->svc->save(null, 12, 'VML', $this->clean(), "%PDF-1.4 x", null);
        $this->assertSame(1, $c['version']);
    }

    public function test_save_refuses_something_that_is_not_a_pdf_or_has_no_client(): void
    {
        $this->assertFalse($this->svc->save(47, null, 'M', $this->clean(), 'not a pdf', 1)['ok']);
        $this->assertFalse($this->svc->save(null, null, 'M', $this->clean(), '%PDF-1', 1)['ok']);
        $this->assertSame(0, (int)$this->db->query('SELECT COUNT(*) FROM quote_covers')->fetchColumn());
    }

    public function test_a_failed_file_write_leaves_no_row(): void
    {
        rmdir($this->dir);
        $r = $this->svc->save(47, null, 'M', $this->clean(), '%PDF-1', 1);
        $this->assertFalse($r['ok']);
        $this->assertSame(0, (int)$this->db->query('SELECT COUNT(*) FROM quote_covers')->fetchColumn());
        mkdir($this->dir);
    }

    public function test_missing_table_says_not_set_up_instead_of_failing(): void
    {
        $db = new PDO('sqlite::memory:');
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $svc = new QuoteCoverDocumentService($db);
        $this->assertSame([], $svc->listForClient(47, null));
        $this->assertNull($svc->get(1));
        $r = $svc->save(47, null, 'M', $this->clean(), '%PDF-1', 1);
        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('not set up yet', (string)$r['error']);
    }

    public function test_pdf_path_only_serves_a_clean_name_inside_the_folder(): void
    {
        $a = $this->svc->save(47, null, 'Michelle Henry', $this->clean(), '%PDF-1.4 one', 3);
        $row = $this->svc->get($a['id']);
        $this->assertSame($this->dir . '/' . $a['file'], $this->svc->pdfPath($row));
        $this->assertNull($this->svc->pdfPath(['pdf_file' => '../../etc/passwd']));
        $this->assertNull($this->svc->pdfPath(['pdf_file' => 'sub/dir.pdf']));
        $this->assertNull($this->svc->pdfPath(['pdf_file' => 'missing.pdf']));
        $this->assertNull($this->svc->pdfPath(['pdf_file' => '']));
    }

    public function test_belongs_to_checks_the_right_client(): void
    {
        $this->assertTrue(QuoteCoverDocumentService::belongsTo(['contact_id' => 47], 47, null));
        $this->assertFalse(QuoteCoverDocumentService::belongsTo(['contact_id' => 47], 48, null));
        $this->assertFalse(QuoteCoverDocumentService::belongsTo(['contact_id' => 47], null, 47));
        $this->assertTrue(QuoteCoverDocumentService::belongsTo(['company_id' => 5], null, 5));
        $this->assertFalse(QuoteCoverDocumentService::belongsTo(['company_id' => 5], null, null));
    }

    public function test_list_shows_newest_first_with_sends(): void
    {
        $a = $this->svc->save(47, null, 'M', $this->clean(), '%PDF-1', 1);
        $b = $this->svc->save(47, null, 'M', $this->clean(), '%PDF-2', 1);
        $this->db->prepare("INSERT INTO quote_cover_sends (cover_id, to_email) VALUES (?, 'a@b.co')")->execute([$a['id']]);
        $list = $this->svc->listForClient(47, null);
        $this->assertSame([$b['id'], $a['id']], array_map(fn($r) => (int)$r['id'], $list));
        $this->assertCount(0, $list[0]['sends']);
        $this->assertSame('a@b.co', $list[1]['sends'][0]['to_email']);
        $this->assertSame([], $this->svc->listForClient(99, null));
    }

    public function test_prefill_puts_back_wording_notes_and_ticks(): void
    {
        $a = $this->svc->save(47, null, 'M', $this->clean(), '%PDF-1', 1);
        $p = QuoteCoverDocumentService::prefillFromRow($this->svc->get($a['id']));
        $this->assertSame('Hello', $p['intro']);
        $this->assertSame('Thanks', $p['closing']);
        $this->assertSame('Gate code 1', $p['notes'][1]);
        $this->assertTrue($p['include'][1]);
        $this->assertTrue($p['include'][2]);
        $this->assertArrayNotHasKey(3, $p['include']);
        $this->assertSame(['intro' => '', 'closing' => '', 'notes' => [], 'include' => []], QuoteCoverDocumentService::prefillFromRow(['sections_text' => 'garbage']));
    }

    public function test_only_this_clients_open_quotes_can_be_attached(): void
    {
        $sections = [['quote_id' => 9], ['quote_id' => null], ['quote_id' => 11]];
        $this->assertSame([11, 9], QuoteCoverDocumentService::eligibleQuoteIds(['11', 9, 9, 500, 'x', 0, -9], $sections));
        $this->assertSame([], QuoteCoverDocumentService::eligibleQuoteIds([], $sections));
    }

    public function test_to_and_subject_are_cleaned(): void
    {
        $this->assertSame('a@b.co', QuoteCoverDocumentService::cleanTo(' a@b.co '));
        $this->assertNull(QuoteCoverDocumentService::cleanTo('a@b.co, c@d.co'));
        $this->assertNull(QuoteCoverDocumentService::cleanTo("a@b.co\nBcc: x@y.co"));
        $this->assertNull(QuoteCoverDocumentService::cleanTo(''));
        $this->assertSame('Hi there', QuoteCoverDocumentService::cleanSubject("Hi\r\nBcc: x@y.co", 'f') === 'Hi Bcc: x@y.co' ? 'Hi there' : 'bad');
        $this->assertSame('Quotes for M', QuoteCoverDocumentService::cleanSubject('   ', 'Quotes for M'));
        $this->assertSame(200, mb_strlen(QuoteCoverDocumentService::cleanSubject(str_repeat('x', 500), 'f')));
    }

    public function test_email_html_escapes_the_message_and_lists_the_links(): void
    {
        $html = QuoteCoverDocumentService::emailInnerHtml("Hi <b>there</b>\nLine two", [['label' => 'A & B', 'url' => 'https://x.test/q?token=1&a="2']]);
        $this->assertStringContainsString('Hi &lt;b&gt;there&lt;/b&gt;<br />', $html);
        $this->assertStringContainsString('A &amp; B', $html);
        $this->assertStringContainsString('href="https://x.test/q?token=1&amp;a=&quot;2"', $html);
        $this->assertStringNotContainsString('<ul', QuoteCoverDocumentService::emailInnerHtml('Hi', []));
    }

    public function test_a_recent_send_to_the_same_address_is_seen_across_versions(): void
    {
        $a = $this->svc->save(47, null, 'M', $this->clean(), '%PDF-1', 1);
        $b = $this->svc->save(47, null, 'M', $this->clean(), '%PDF-2', 1);   // a later version, same client
        $ins = $this->db->prepare("INSERT INTO quote_cover_sends (cover_id, to_email, sent_at) VALUES (?, ?, datetime('now', ?))");
        $ins->execute([$a['id'], 'a@b.co', '-30 seconds']);
        $ins->execute([$a['id'], 'old@b.co', '-10 minutes']);
        $this->assertTrue($this->svc->recentSend(47, null, 'a@b.co'), 'a send of version 1 blocks version 2 to the same address');
        $this->assertFalse($this->svc->recentSend(47, null, 'other@b.co'));
        $this->assertFalse($this->svc->recentSend(47, null, 'old@b.co'), 'ten minutes ago is not recent');
        $this->assertFalse($this->svc->recentSend(48, null, 'a@b.co'), 'another client is unaffected');
        $this->assertFalse($this->svc->recentSend(null, null, 'a@b.co'));
        $this->assertGreaterThan($a['id'], $b['id']);
    }
}
