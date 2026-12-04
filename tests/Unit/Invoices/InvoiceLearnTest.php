<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

class InvoiceLearnTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/invlearn-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/{,.}*', GLOB_BRACE) ?: [] as $f) if (is_file($f)) unlink($f);
        @rmdir($this->dir);
    }

    private function db(): PDO
    {
        $db = new PDO('sqlite::memory:');
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $db->exec("CREATE TABLE invoice_learn_batches (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INT, client_key TEXT DEFAULT '', status TEXT DEFAULT 'pending', page_count INT DEFAULT 0, pages_json TEXT, result_json TEXT, kept_json TEXT, error TEXT, read_count INT DEFAULT 0, claim_token TEXT, model TEXT DEFAULT '', cost_usd REAL DEFAULT 0, created_at TEXT DEFAULT CURRENT_TIMESTAMP, updated_at TEXT DEFAULT CURRENT_TIMESTAMP, confirmed_at TEXT, UNIQUE(user_id, client_key))");
        $db->exec('CREATE TABLE invoice_learn_usage (user_id INT, usage_day TEXT, used INT DEFAULT 0, PRIMARY KEY (user_id, usage_day))');
        $db->exec('CREATE TABLE products (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, description TEXT, base_price NUMERIC, category_id INTEGER, unit_type_id INTEGER, is_archived INTEGER DEFAULT 0, active INTEGER DEFAULT 1)');
        $db->exec('CREATE TABLE product_categories (id INTEGER PRIMARY KEY, name TEXT)');
        $db->exec("CREATE TABLE unit_types (id INTEGER PRIMARY KEY, name TEXT, abbreviation TEXT)");
        $db->exec("INSERT INTO unit_types VALUES (1, 'Hour', 'hr')");
        return $db;
    }

    private function fields(): array
    {
        return InvoiceReader::clean([
            'business' => ['name' => 'Green Co', 'address' => '1 A St', 'phone' => '', 'email' => '', 'website' => '', 'tax_number' => 'GST/TPS: 123456789 RT0001',
                'payment_instructions' => '', 'business_tagline' => '', 'header_hex_colour' => '#2d8659', 'logo_present' => true],
            'client' => ['name' => 'Pat Client', 'address' => ''], 'service_location' => ['name' => '', 'address' => ''],
            'invoice' => ['number' => 'INV-1', 'date' => '2026-01-07', 'due_date' => '2026-13-45', 'terms' => '', 'status_stamp' => '', 'currency' => 'CAD'],
            'lines' => [
                ['description' => 'Hedge trim', 'detail' => '', 'quantity' => 2, 'unit_price' => 45, 'unit' => 'hour', 'amount' => 90],
                ['description' => 'hedge trim', 'detail' => '', 'quantity' => 1, 'unit_price' => 55, 'unit' => '', 'amount' => 55],
                ['description' => 'Spring cleanup', 'detail' => '', 'quantity' => null, 'unit_price' => null, 'unit' => '', 'amount' => 120],
                ['description' => 'Mystery', 'detail' => '', 'quantity' => null, 'unit_price' => null, 'unit' => '', 'amount' => null],
            ],
            'subtotal' => '265.00', 'total' => 278.25, 'amount_paid' => null, 'amount_due' => null,
            'taxes' => [['name' => 'GST', 'rate' => 5, 'amount' => 13.25]],
        ]);
    }

    public function test_clean_strips_tax_label_bad_dates_and_junk_colour(): void
    {
        $f = $this->fields();
        $this->assertSame('123456789 RT0001', $f['business']['tax_number']);
        $this->assertSame('#2D8659', $f['business']['header_hex_colour']);
        $this->assertSame('', $f['invoice']['due_date']);
        $this->assertSame(265.0, $f['subtotal']);
    }

    public function test_proposals_group_by_name_use_median_and_skip_unpriced_lines(): void
    {
        $p = InvoiceLearnService::proposals($this->fields());
        $this->assertCount(2, $p['rows'], 'Mystery has no price, so it is not proposed');
        $this->assertSame('Hedge trim', $p['rows'][0]['name']);
        $this->assertSame(2, $p['rows'][0]['times_seen']);
        $this->assertSame(50.0, $p['rows'][0]['price']);
        $this->assertSame(120.0, $p['rows'][1]['price']);
        $this->assertSame('Pat Client', $p['notes']['client_seen']);
    }

    private function upload(): string
    {
        $f = tempnam(sys_get_temp_dir(), 'pg');
        file_put_contents($f, "%PDF-1.4\n1 0 obj<< /Type /Page >>endobj\ntrailer<<>>\n%%EOF");
        return $f;
    }

    public function test_submit_reads_stores_a_pending_row_and_never_touches_books(): void
    {
        $db = $this->db();
        $svc = new InvoiceLearnService($db, fn(array $paths) => ['ok' => true, 'error' => null, 'model' => 'm', 'cost_usd' => 0.01, 'ms' => 1, 'fields' => $this->fields()], $this->dir);
        $r = $svc->submit(7, 'k1', [['tmp_name' => $this->upload(), 'name' => 'a.pdf', 'size' => 50, 'error' => UPLOAD_ERR_OK]]);
        $this->assertTrue($r['success']);
        $this->assertSame('ready', $r['batch']['status']);
        $this->assertCount(2, $r['batch']['rows']);
        $this->assertSame(0, (int)$db->query('SELECT COUNT(*) FROM products')->fetchColumn(), 'reading writes no service');
        $this->assertCount(0, glob($this->dir . '/u7-*'), 'the photos are deleted once read');
        // a retry with the same client_key is the same batch
        $r2 = $svc->submit(7, 'k1', [['tmp_name' => $this->upload(), 'name' => 'a.pdf', 'size' => 50, 'error' => UPLOAD_ERR_OK]]);
        $this->assertSame($r['batch']['id'], $r2['batch']['id']);
        $this->assertSame(1, (int)$db->query('SELECT COUNT(*) FROM invoice_learn_batches')->fetchColumn());
        $this->assertNull($svc->view(8, $r['batch']['id']), 'another user cannot see it');
    }

    public function test_rejects_bad_type_and_too_many_pages(): void
    {
        $svc = new InvoiceLearnService($this->db(), fn() => [], $this->dir);
        $txt = tempnam(sys_get_temp_dir(), 'pg'); file_put_contents($txt, 'hello');
        $this->assertSame(415, $svc->submit(7, 'k', [['tmp_name' => $txt, 'name' => 'a.txt', 'size' => 5, 'error' => UPLOAD_ERR_OK]])['http_code']);
        $seven = array_fill(0, 7, ['tmp_name' => $txt, 'name' => 'a', 'size' => 5, 'error' => UPLOAD_ERR_OK]);
        $this->assertSame(400, $svc->submit(7, 'k2', $seven)['http_code']);
        $this->assertSame([], glob($this->dir . '/u7-*'));
    }

    public function test_failed_read_is_marked_failed(): void
    {
        $svc = new InvoiceLearnService($this->db(), fn() => ['ok' => false, 'error' => 'daily_cap'], $this->dir);
        $r = $svc->submit(7, 'k', [['tmp_name' => $this->upload(), 'name' => 'a.pdf', 'size' => 50, 'error' => UPLOAD_ERR_OK]]);
        $this->assertSame('failed', $r['batch']['status']);
        $this->assertSame('Reading invoices is busy today. Try again tomorrow.', $r['batch']['error'], 'the phone gets words, never the code');
    }

    public function test_confirm_writes_only_kept_rows_with_owner_corrections_and_is_once(): void
    {
        $db = $this->db();
        $svc = new InvoiceLearnService($db, fn() => ['ok' => true, 'fields' => $this->fields(), 'model' => 'm', 'cost_usd' => 0], $this->dir);
        $b = $svc->submit(7, 'k', [['tmp_name' => $this->upload(), 'name' => 'a.pdf', 'size' => 50, 'error' => UPLOAD_ERR_OK]])['batch'];
        $r = $svc->confirm(7, $b['id'], [['id' => 'r1', 'price' => 48, 'unit' => 'Hour'], ['id' => 'nope']], 7);
        $this->assertSame(1, $r['added']);
        $this->assertSame(1, $r['skipped']);
        $row = $db->query('SELECT * FROM products')->fetchAll();
        $this->assertCount(1, $row);
        $this->assertEquals(48, $row[0]['base_price']);
        $this->assertSame(1, (int)$row[0]['unit_type_id']);
        $again = $svc->confirm(7, $b['id'], [['id' => 'r2']], 7);
        $this->assertTrue($again['success'] && $again['repeat'], 'a retry after a lost answer gets the first answer');
        $this->assertSame(1, $again['added']);
        $this->assertCount(1, $db->query('SELECT * FROM products')->fetchAll(), 'and writes nothing again');
        $this->assertSame(404, $svc->confirm(8, $b['id'], [['id' => 'r2']], 8)['http_code']);
    }

    public function test_retry_with_same_key_after_a_failed_read_reads_again(): void
    {
        $calls = 0;
        $svc = new InvoiceLearnService($this->db(), function () use (&$calls) {
            return ++$calls === 1 ? ['ok' => false, 'error' => 'api_error_529'] : ['ok' => true, 'fields' => $this->fields(), 'model' => 'm', 'cost_usd' => 0];
        }, $this->dir);
        $page = [['tmp_name' => $this->upload(), 'name' => 'a.pdf', 'size' => 50, 'error' => UPLOAD_ERR_OK]];
        $this->assertSame('failed', $svc->submit(7, 'k', $page)['batch']['status']);
        $this->assertCount(1, glob($this->dir . '/u7-*.pdf'), 'a failed read keeps the photos for the retry');
        $this->assertSame('ready', $svc->submit(7, 'k', $page)['batch']['status']);
        $this->assertCount(0, glob($this->dir . '/u7-*.pdf'), 'the retry reads the stored pages (not stored twice) and then deletes them');
    }

    public function test_keys_are_kept_exactly_and_a_failed_service_keeps_the_batch_open(): void
    {
        $db = $this->db();
        $svc = new InvoiceLearnService($db, fn() => ['ok' => true, 'fields' => $this->fields(), 'model' => 'm', 'cost_usd' => 0], $this->dir);
        $page = [['tmp_name' => $this->upload(), 'name' => 'a.pdf', 'size' => 50, 'error' => UPLOAD_ERR_OK]];
        $this->assertSame(400, $svc->submit(7, 'invoice/123', $page)['http_code'], 'a key is refused, never trimmed into another');
        $a = $svc->submit(7, '', $page)['batch']['id'];
        $b = $svc->submit(7, '', $page)['batch']['id'];
        $this->assertNotSame($a, $b, 'two uploads with no key are two invoices');
        $r = $svc->confirm(7, $a, [['id' => 'r1', 'price' => -5]], 7);
        $this->assertFalse($r['success']);
        $this->assertSame('ready', $svc->view(7, $a)['status'], 'a service that failed to save leaves the batch open');
    }

    public function test_only_one_request_reads_a_batch_and_a_stale_read_can_be_taken_again(): void
    {
        $db = $this->db();
        $calls = 0;
        $svc = new InvoiceLearnService($db, function () use (&$calls) { $calls++; return ['ok' => true, 'fields' => $this->fields(), 'model' => 'm', 'cost_usd' => 0]; }, $this->dir);
        $page = [['tmp_name' => $this->upload(), 'name' => 'a.pdf', 'size' => 50, 'error' => UPLOAD_ERR_OK]];
        $id = $svc->submit(7, 'k', $page)['batch']['id'];
        $this->assertSame(1, $calls);
        // Another request is mid-read (status reading, just now): a retry must not call the model.
        $db->exec("UPDATE invoice_learn_batches SET status = 'reading', updated_at = CURRENT_TIMESTAMP WHERE id = $id");
        $r = $svc->submit(7, 'k', $page);
        $this->assertTrue($r['success']);
        $this->assertSame('reading', $r['batch']['status']);
        $this->assertSame(1, $calls, 'no second paid read');
        // That read died ten minutes ago: now it is read again.
        $db->exec("UPDATE invoice_learn_batches SET updated_at = datetime('now','-10 minutes') WHERE id = $id");
        $this->assertSame('ready', $svc->submit(7, 'k', $page)['batch']['status']);
        $this->assertSame(2, $calls);
    }

    public function test_one_person_cannot_use_unlimited_reads(): void
    {
        $db = $this->db();
        $svc = new InvoiceLearnService($db, fn() => ['ok' => true, 'fields' => $this->fields(), 'model' => 'm', 'cost_usd' => 0], $this->dir);
        $page = [['tmp_name' => $this->upload(), 'name' => 'a.pdf', 'size' => 50, 'error' => UPLOAD_ERR_OK]];
        for ($i = 0; $i < InvoiceLearnService::USER_DAILY_READS; $i++) $this->assertTrue($svc->submit(7, "k$i", $page)['success']);
        $r = $svc->submit(7, 'one-more', $page);
        $this->assertFalse($r['success']);
        $this->assertSame(422, $r['http_code']);
        $this->assertSame(InvoiceLearnService::LIMIT_TEXT, $r['error']);
        $this->assertTrue($svc->submit(8, 'other', $page)['success'], 'another person is not affected');
    }

    public function test_pages_are_counted_inside_pdfs_and_in_total(): void
    {
        $pdf = static function (int $pages): string {
            $f = tempnam(sys_get_temp_dir(), 'pdf');
            file_put_contents($f, "%PDF-1.4\n" . str_repeat("<< /Type /Page /Parent 1 0 R >>\n", $pages) . "<< /Type /Pages /Count $pages >>\n%%EOF");
            return $f;
        };
        $this->assertSame(100, InvoiceLearnService::pdfPages($pdf(100)));
        $svc = new InvoiceLearnService($this->db(), fn() => [], $this->dir);
        $r = $svc->submit(7, 'big', [['tmp_name' => $pdf(100), 'name' => 'a.pdf', 'size' => 5000, 'error' => UPLOAD_ERR_OK]]);
        $this->assertSame(400, $r['http_code'], 'one 100-page PDF is not one page');
        $r = $svc->submit(7, 'two', [['tmp_name' => $pdf(4), 'name' => 'a.pdf', 'size' => 500, 'error' => UPLOAD_ERR_OK], ['tmp_name' => $pdf(3), 'name' => 'b.pdf', 'size' => 500, 'error' => UPLOAD_ERR_OK]]);
        $this->assertSame(400, $r['http_code'], '4 + 3 pages is over six');
        $this->assertSame([], glob($this->dir . '/u7-*'));
    }

    public function test_unread_photos_and_old_proposals_expire_and_discard_deletes_photos(): void
    {
        $db = $this->db();
        $svc = new InvoiceLearnService($db, fn() => ['ok' => false, 'error' => 'api_error_500'], $this->dir);
        $page = [['tmp_name' => $this->upload(), 'name' => 'a.pdf', 'size' => 50, 'error' => UPLOAD_ERR_OK]];
        $a = $svc->submit(7, 'a', $page)['batch'];
        $this->assertSame("I couldn't read that one. Try again.", $a['error']);
        $this->assertCount(1, glob($this->dir . '/u7-*'), 'a failed read keeps the photos for the retry');
        $this->assertTrue($svc->discard(7, $a['id']));
        $this->assertCount(0, glob($this->dir . '/u7-*'), 'discard deletes the photos');
        $b = $svc->submit(7, 'b', $page)['batch'];
        $db->exec("UPDATE invoice_learn_batches SET updated_at = datetime('now','-8 days') WHERE id = " . (int)$b['id']);
        $svc->purgeOld();
        $this->assertSame('discarded', $svc->view(7, $b['id'])['status']);
        $this->assertCount(0, glob($this->dir . '/u7-*'), 'unread photos expire after a week');
    }

    public function test_an_unreadable_page_fails_the_whole_read_and_names_the_page(): void
    {
        $r = InvoiceReader::read(['/nonexistent/p1.jpg'], null, ['model' => 'm']);
        $this->assertFalse($r['ok']);
        $this->assertSame('unreadable_page_1', $r['error']);
        $this->assertSame("I couldn't read page 1. Take it again, a bit clearer.", InvoiceLearnService::plainError('unreadable_page_1'));
    }

    private function page(): array
    {
        return [['tmp_name' => $this->upload(), 'name' => 'a.pdf', 'size' => 50, 'error' => UPLOAD_ERR_OK]];
    }

    public function test_confirm_writes_each_proposal_once_and_only_one_confirm_at_a_time(): void
    {
        $db = $this->db();
        $svc = new InvoiceLearnService($db, fn() => ['ok' => true, 'fields' => $this->fields(), 'model' => 'm', 'cost_usd' => 0], $this->dir);
        $id = $svc->submit(7, 'k', $this->page())['batch']['id'];
        // the same proposal listed twice with different names: one row
        $r = $svc->confirm(7, $id, [['id' => 'r1', 'name' => 'Hedge A'], ['id' => 'r1', 'name' => 'Hedge B']], 7);
        $this->assertSame(1, $r['added']);
        $this->assertCount(1, $db->query('SELECT * FROM products')->fetchAll());
        // another confirm is mid-way (claimed just now): this one writes nothing
        $id2 = $svc->submit(7, 'k2', $this->page())['batch']['id'];
        $db->exec("UPDATE invoice_learn_batches SET status = 'confirming', updated_at = CURRENT_TIMESTAMP WHERE id = $id2");
        $r2 = $svc->confirm(7, $id2, [['id' => 'r1', 'name' => 'Other thing']], 7);
        $this->assertSame(409, $r2['http_code']);
        $this->assertCount(1, $db->query('SELECT * FROM products')->fetchAll());
    }

    public function test_a_read_that_lost_its_claim_cannot_overwrite_the_newer_answer(): void
    {
        $db = $this->db();
        $slow = null;
        $svc = new InvoiceLearnService($db, function () use ($db, &$slow) {
            // while this (first) read is running, it is taken over and the second reader finishes
            $db->exec("UPDATE invoice_learn_batches SET claim_token = 'newer', status = 'ready', result_json = '{\"rows\":[],\"notes\":[]}'");
            return ['ok' => false, 'error' => 'api_error_500'];
        }, $this->dir);
        $r = $svc->submit(7, 'k', $this->page());
        $this->assertSame('ready', $db->query('SELECT status FROM invoice_learn_batches')->fetchColumn(), 'the old read did not mark the finished batch failed');
        $this->assertTrue($r['success']);
    }

    public function test_the_daily_limit_counts_every_read_including_retries_of_old_batches(): void
    {
        $db = $this->db();
        $svc = new InvoiceLearnService($db, fn() => ['ok' => false, 'error' => 'api_error_500'], $this->dir);
        $svc->submit(7, 'old', $this->page());
        $db->exec("UPDATE invoice_learn_batches SET created_at = datetime('now','-3 days')");
        for ($i = 0; $i < InvoiceLearnService::USER_DAILY_READS + 2; $i++) $r = $svc->submit(7, 'old', $this->page());
        $this->assertSame(422, $r['http_code'], 'retrying an old failed batch uses today\'s reads');
        $this->assertSame(InvoiceLearnService::USER_DAILY_READS, (int)$db->query('SELECT used FROM invoice_learn_usage WHERE user_id = 7')->fetchColumn());
        $this->assertSame('failed', $db->query('SELECT status FROM invoice_learn_batches')->fetchColumn(), 'a refused read puts the batch back, not stuck reading');
    }

    public function test_a_pdf_whose_pages_cannot_be_counted_is_refused_and_packed_page_lists_are_counted(): void
    {
        $none = tempnam(sys_get_temp_dir(), 'pdf'); file_put_contents($none, "%PDF-1.5\n1 0 obj<< /Filter /FlateDecode >>stream\nxx\nendstream endobj\n%%EOF");
        $this->assertNull(InvoiceLearnService::pdfPages($none));
        $svc = new InvoiceLearnService($this->db(), fn() => [], $this->dir);
        $r = $svc->submit(7, 'k', [['tmp_name' => $none, 'name' => 'a.pdf', 'size' => 100, 'error' => UPLOAD_ERR_OK]]);
        $this->assertSame(400, $r['http_code']);
        $packed = tempnam(sys_get_temp_dir(), 'pdf');
        $objs = str_repeat("<< /Type /Page /Parent 1 0 R >>\n", 40);
        file_put_contents($packed, "%PDF-1.5\n5 0 obj<< /Type /ObjStm /N 40 /Filter /FlateDecode >>\nstream\n" . gzcompress($objs) . "\nendstream endobj\n%%EOF");
        $this->assertSame(40, InvoiceLearnService::pdfPages($packed), 'pages inside a compressed object stream are counted');
    }

    public function test_a_failed_read_is_an_error_answer_with_the_batch(): void
    {
        $svc = new InvoiceLearnService($this->db(), fn() => ['ok' => false, 'error' => 'api_error_500'], $this->dir);
        $r = $svc->submit(7, 'k', $this->page());
        $this->assertFalse($r['success']);
        $this->assertSame('failed', $r['batch']['status']);
        $this->assertSame("I couldn't read that one. Try again.", $r['error']);
    }

    public function test_a_confirm_that_lost_its_claim_stops_writing(): void
    {
        $db = $this->db();
        $svc = new InvoiceLearnService($db, fn() => ['ok' => true, 'fields' => $this->fields(), 'model' => 'm', 'cost_usd' => 0], $this->dir);
        $id = $svc->submit(7, 'k', $this->page())['batch']['id'];
        $rows = json_decode((string)$db->query('SELECT result_json FROM invoice_learn_batches')->fetchColumn(), true)['rows'];
        $this->assertGreaterThan(1, count($rows), 'fixture needs two proposals');
        // after the first service is written, a newer confirm takes the claim over
        $db->exec("CREATE TRIGGER steal AFTER INSERT ON products BEGIN UPDATE invoice_learn_batches SET claim_token = 'newer'; END");
        $r = $svc->confirm(7, $id, array_map(static fn($x) => ['id' => $x['id']], $rows), 7);
        $this->assertFalse($r['success']);
        $this->assertSame(409, $r['http_code']);
        $this->assertCount(1, $db->query('SELECT * FROM products')->fetchAll(), 'the old confirm stopped after it lost the claim');
        $this->assertSame('confirming', $db->query('SELECT status FROM invoice_learn_batches')->fetchColumn(), 'and did not overwrite the newer one');
    }

    public function test_pages_are_reported_by_the_count_not_the_files_and_stranded_confirms_expire(): void
    {
        $db = $this->db();
        $svc = new InvoiceLearnService($db, fn() => ['ok' => true, 'fields' => $this->fields(), 'model' => 'm', 'cost_usd' => 0], $this->dir);
        $pdf = tempnam(sys_get_temp_dir(), 'pdf');
        file_put_contents($pdf, "%PDF-1.4\n" . str_repeat("<< /Type /Page >>\n", 3) . "%%EOF");
        $svc->submit(7, 'pdf', [['tmp_name' => $pdf, 'name' => 'a.pdf', 'size' => 100, 'error' => UPLOAD_ERR_OK]]);
        $this->assertSame(3, (int)$db->query("SELECT page_count FROM invoice_learn_batches WHERE client_key = 'pdf'")->fetchColumn());
        $db->exec("UPDATE invoice_learn_batches SET status = 'confirming', updated_at = datetime('now','-9 days')");
        $svc->purgeOld();
        $this->assertSame('discarded', $db->query('SELECT status FROM invoice_learn_batches')->fetchColumn());
        $odd = tempnam(sys_get_temp_dir(), 'pdf');
        file_put_contents($odd, "%PDF-1.5\n5 0 obj<< /Type /ObjStm /Filter [/ASCII85Decode /FlateDecode] >>\nstream\nabc\nendstream endobj\n/Count 2\n%%EOF");
        $this->assertNull(InvoiceLearnService::pdfPages($odd), 'a stream we cannot open is refused, not guessed');
    }

    public function test_kaname_gets_one_quiet_item_only_while_read_invoices_wait(): void
    {
        $this->assertSame([], InvoiceLearnService::briefItemsFor(0));
        $one = InvoiceLearnService::briefItemsFor(1)[0];
        $this->assertSame('penny:invoice_learn_ready', $one['key']);
        $this->assertStringContainsString('an invoice', $one['text']);
        $this->assertStringContainsString('3 invoices', InvoiceLearnService::briefItemsFor(3)[0]['text']);
        $db = $this->db();
        $svc = new InvoiceLearnService($db, fn() => ['ok' => true, 'fields' => $this->fields(), 'model' => 'm', 'cost_usd' => 0], $this->dir);
        $this->assertSame([], $svc->briefItems());
        $id = $svc->submit(7, 'k', $this->page())['batch']['id'];
        $this->assertCount(1, $svc->briefItems(), 'a ready batch shows up');
        $svc->discard(7, $id);
        $this->assertSame([], $svc->briefItems(), 'and goes when it is thrown away');
    }

    public function test_may_use_is_admin_or_billing_edit_only(): void
    {
        $this->assertTrue(InvoiceLearnService::mayUse('admin', false));
        $this->assertTrue(InvoiceLearnService::mayUse('office', true));
        $this->assertFalse(InvoiceLearnService::mayUse('crew', false));
    }
}
