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
        $db->exec("CREATE TABLE invoice_learn_batches (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INT, client_key TEXT DEFAULT '', status TEXT DEFAULT 'pending', page_count INT DEFAULT 0, pages_json TEXT, result_json TEXT, kept_json TEXT, error TEXT, model TEXT DEFAULT '', cost_usd REAL DEFAULT 0, created_at TEXT DEFAULT CURRENT_TIMESTAMP, updated_at TEXT DEFAULT CURRENT_TIMESTAMP, confirmed_at TEXT, UNIQUE(user_id, client_key))");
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
        file_put_contents($f, "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF");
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
        $this->assertCount(1, glob($this->dir . '/u7-*.pdf'));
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
        $this->assertSame('daily_cap', $r['batch']['error']);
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
        $this->assertSame(409, $svc->confirm(7, $b['id'], [['id' => 'r2']], 7)['http_code'], 'a confirmed batch cannot be confirmed again');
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
        $this->assertSame('ready', $svc->submit(7, 'k', $page)['batch']['status']);
        $this->assertSame(1, count(glob($this->dir . '/u7-*.pdf')), 'the retry does not store the pages twice');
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
}
