<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * One contract over several properties: the monthly maths and the invoice lines.
 * The database parts run on in-memory SQLite with the few tables they touch.
 */
class ContractBundleServiceTest extends TestCase
{
    // ── term months ──────────────────────────────────────────────────────────
    public function test_april_to_october_is_seven_months(): void
    {
        $this->assertSame(7, ContractBundleService::termMonths('2026-04-01', '2026-10-31'));
        $this->assertSame(7, ContractBundleService::termMonths('2026-04-01', '2026-10-30'));
    }

    public function test_a_full_year_is_twelve_and_a_short_term_is_at_least_one(): void
    {
        $this->assertSame(12, ContractBundleService::termMonths('2026-01-01', '2026-12-31'));
        $this->assertSame(1, ContractBundleService::termMonths('2026-05-01', '2026-05-03'));
    }

    public function test_no_usable_end_date_means_unknown(): void
    {
        $this->assertSame(0, ContractBundleService::termMonths('2026-04-01', null));
        $this->assertSame(0, ContractBundleService::termMonths('2026-04-01', ''));
        $this->assertSame(0, ContractBundleService::termMonths('2026-04-01', '2026-03-01'));
    }

    // ── a property's amount per cycle ────────────────────────────────────────
    public function test_monthly_share_is_subtotal_over_months(): void
    {
        $this->assertSame(500.0, ContractBundleService::cycleShare(3500.0, 'monthly', 7));
        $this->assertSame(142.86, ContractBundleService::cycleShare(1000.0, 'monthly', 7));
    }

    public function test_monthly_share_unknown_without_a_term(): void
    {
        $this->assertNull(ContractBundleService::cycleShare(3500.0, 'monthly', 0));
    }

    public function test_other_cycles_keep_the_quote_amount(): void
    {
        $this->assertSame(3500.0, ContractBundleService::cycleShare(3500.0, 'seasonal', 0));
        $this->assertSame(3500.0, ContractBundleService::cycleShare(3500.0, 'annual', 12));
    }

    // ── allocate ─────────────────────────────────────────────────────────────
    public function test_allocate_adds_back_to_the_total_exactly(): void
    {
        $parts = ContractBundleService::allocate(10000, [1 => 100.0, 2 => 100.0, 3 => 100.0]);
        $this->assertSame(10000, array_sum($parts));
        $this->assertSame([1, 2, 3], array_keys($parts));
        $this->assertLessThanOrEqual(1, max($parts) - min($parts));
    }

    public function test_allocate_is_proportional(): void
    {
        $parts = ContractBundleService::allocate(21000, ['a' => 100.0, 'b' => 200.0]);
        $this->assertSame(['a' => 7000, 'b' => 14000], $parts);
    }

    public function test_allocate_with_zero_weights_splits_evenly(): void
    {
        $parts = ContractBundleService::allocate(1001, [1 => 0, 2 => 0]);
        $this->assertSame(1001, array_sum($parts));
    }

    public function test_allocate_never_loses_a_cent_across_awkward_totals(): void
    {
        foreach ([1, 7, 333, 99999, 123457] as $total) {
            $parts = ContractBundleService::allocate($total, [1 => 33.33, 2 => 66.67, 3 => 12.5, 4 => 0.01]);
            $this->assertSame($total, array_sum($parts), "total {$total}");
        }
    }

    // ── database parts ───────────────────────────────────────────────────────
    private function db(): PDO
    {
        $db = new PDO('sqlite::memory:');
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $db->sqliteCreateFunction('NOW', fn() => date('Y-m-d H:i:s'));
        $db->exec("CREATE TABLE properties (id INTEGER PRIMARY KEY, address TEXT, city TEXT, site_contact_id INT)");
        $db->exec("CREATE TABLE quote_requests (id INTEGER PRIMARY KEY, quote_id INT, contact_id INT)");
        $db->exec("CREATE TABLE quotes (id INTEGER PRIMARY KEY, quote_number TEXT, title TEXT, status TEXT, is_contract INT,
                   property_id INT, company_id INT, contact_id INT, subtotal REAL, amount REAL)");
        $db->exec("CREATE TABLE contracts (id INTEGER PRIMARY KEY, quote_id INT, billing_amount REAL, updated_at TEXT)");
        $db->exec("CREATE TABLE contract_quotes (id INTEGER PRIMARY KEY AUTOINCREMENT, contract_id INT, quote_id INT,
                   property_id INT, quote_subtotal REAL, monthly_amount REAL, sort_order INT DEFAULT 0, created_at TEXT,
                   UNIQUE (contract_id, quote_id))");
        foreach ([[1, '2165 W 45th'], [2, '2195 W 45th'], [3, '2205 W 45th'], [4, '2267 W 45th']] as [$id, $a]) {
            $db->prepare("INSERT INTO properties (id, address, city) VALUES (?, ?, 'Vancouver')")->execute([$id, $a]);
        }
        // Michelle = contact 10. Quotes 101..103 accepted contract quotes, 104 accepted but NOT a contract quote.
        $q = $db->prepare("INSERT INTO quotes VALUES (?, ?, 'Season', ?, ?, ?, NULL, ?, ?, ?)");
        $q->execute([101, 'QUO-101', 'accepted', 1, 1, 10, 3500.00, 3675.00]);
        $q->execute([102, 'QUO-102', 'accepted', 1, 2, 10, 1400.00, 1470.00]);
        $q->execute([103, 'QUO-103', 'accepted', 1, 3, 10, 2100.00, 2205.00]);
        $q->execute([104, 'QUO-104', 'accepted', 0, 4, 10, 300.00, 315.00]);
        $q->execute([105, 'QUO-105', 'accepted', 1, 4, 99, 900.00, 945.00]);   // someone else's
        $db->exec("INSERT INTO contracts (id, quote_id, billing_amount) VALUES (1, 101, 0)");
        return $db;
    }

    public function test_eligible_quotes_are_the_same_clients_uncontracted_contract_quotes(): void
    {
        $svc = new ContractBundleService($this->db());
        $ids = array_map(fn($r) => (int)$r['id'], $svc->eligibleQuotes(101));
        $this->assertSame([102, 103], $ids);   // not 104 (not a contract quote), not 105 (other client)
    }

    public function test_a_quote_already_on_a_contract_is_not_offered_again(): void
    {
        $db = $this->db();
        $db->exec("INSERT INTO contracts (id, quote_id, billing_amount) VALUES (2, 102, 0)");
        $ids = array_map(fn($r) => (int)$r['id'], (new ContractBundleService($db))->eligibleQuotes(101));
        $this->assertSame([103], $ids);
    }

    public function test_attach_stores_rows_and_sets_the_contract_total(): void
    {
        $db  = $this->db();
        $svc = new ContractBundleService($db);
        $r = $svc->attach(1, [101, 102, 103], [101 => 500.00, 102 => 200.00, 103 => 300.00]);
        $this->assertTrue($r['ok'], implode(' ', $r['errors']));
        $this->assertSame(1000.0, $r['total']);
        $this->assertEquals(1000.0, (float)$db->query("SELECT billing_amount FROM contracts WHERE id = 1")->fetchColumn());
        $this->assertSame([101 => 500.0, 102 => 200.0, 103 => 300.0], $svc->shareByQuote(1));
    }

    public function test_attach_refuses_a_quote_that_is_not_a_contract_quote(): void
    {
        $r = (new ContractBundleService($this->db()))->attach(1, [101, 104], [101 => 500, 104 => 100]);
        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('QUO-104', $r['errors'][0]);
    }

    public function test_attach_refuses_a_quote_on_another_contract(): void
    {
        $db = $this->db();
        $db->exec("INSERT INTO contracts (id, quote_id, billing_amount) VALUES (2, 102, 0)");
        $r = (new ContractBundleService($db))->attach(1, [101, 102], [101 => 500, 102 => 100]);
        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('already on another contract', $r['errors'][0]);
    }

    public function test_attach_needs_an_amount_for_every_quote_and_at_least_two_quotes(): void
    {
        $svc = new ContractBundleService($this->db());
        $this->assertFalse($svc->attach(1, [101, 102], [101 => 500])['ok']);
        $this->assertFalse($svc->attach(1, [101], [101 => 500])['ok']);
    }

    public function test_attach_twice_replaces_rather_than_doubles(): void
    {
        $db  = $this->db();
        $svc = new ContractBundleService($db);
        $svc->attach(1, [101, 102], [101 => 500, 102 => 200]);
        $svc->attach(1, [101, 102, 103], [101 => 500, 102 => 200, 103 => 300]);
        $this->assertSame(3, (int)$db->query("SELECT COUNT(*) FROM contract_quotes WHERE contract_id = 1")->fetchColumn());
    }

    public function test_invoice_lines_one_per_property_adding_to_the_subtotal(): void
    {
        $db  = $this->db();
        $svc = new ContractBundleService($db);
        $svc->attach(1, [101, 102, 103], [101 => 500.00, 102 => 200.00, 103 => 300.00]);
        $lines = $svc->invoiceLines(1, 'Monthly landscaping service', 'December 2026', 1000.00);
        $this->assertCount(3, $lines);
        $this->assertSame(1000.0, round(array_sum(array_column($lines, 'amount')), 2));
        $this->assertStringContainsString('2165 W 45th', $lines[0]['description']);
        $this->assertStringContainsString('December 2026', $lines[0]['description']);
    }

    public function test_two_quotes_on_the_same_property_make_one_invoice_line(): void
    {
        $db = $this->db();
        $db->exec("INSERT INTO quotes VALUES (106, 'QUO-106', 'Garden', 'accepted', 1, 1, NULL, 10, 700.00, 735.00)");   // same property as 101
        $svc = new ContractBundleService($db);
        $svc->attach(1, [101, 106, 102], [101 => 500.00, 106 => 100.00, 102 => 200.00]);
        $lines = $svc->invoiceLines(1, 'Season', 'December 2026', 800.00);
        $this->assertCount(2, $lines);
        $this->assertSame(600.0, $lines[0]['amount']);
        $this->assertSame(800.0, round(array_sum(array_column($lines, 'amount')), 2));
    }

    public function test_invoice_lines_fall_back_when_rows_do_not_add_to_the_amount_billed(): void
    {
        $db  = $this->db();
        $svc = new ContractBundleService($db);
        $svc->attach(1, [101, 102], [101 => 500.00, 102 => 200.00]);
        $this->assertSame([], $svc->invoiceLines(1, 'x', 'y', 750.00));
    }

    public function test_a_single_property_contract_gets_no_itemised_lines(): void
    {
        $this->assertSame([], (new ContractBundleService($this->db()))->invoiceLines(1, 'x', 'y', 500.00));
    }

    public function test_rescale_keeps_each_propertys_proportion_and_the_exact_total(): void
    {
        $db  = $this->db();
        $svc = new ContractBundleService($db);
        $svc->attach(1, [101, 102, 103], [101 => 500.00, 102 => 200.00, 103 => 300.00]);
        $this->assertTrue($svc->rescaleToTotal(1, 1050.00));   // a 5% renewal
        $shares = $svc->shareByQuote(1);
        $this->assertSame([101 => 525.0, 102 => 210.0, 103 => 315.0], $shares);
        $this->assertSame(1050.0, round(array_sum($shares), 2));
    }

    public function test_rescale_to_an_awkward_total_still_adds_up(): void
    {
        $db  = $this->db();
        $svc = new ContractBundleService($db);
        $svc->attach(1, [101, 102, 103], [101 => 142.86, 102 => 142.86, 103 => 142.86]);
        $svc->rescaleToTotal(1, 450.01);
        $this->assertSame(450.01, round(array_sum($svc->shareByQuote(1)), 2));
    }

    public function test_rescale_is_a_no_op_when_nothing_changed_or_not_a_bundle(): void
    {
        $db  = $this->db();
        $svc = new ContractBundleService($db);
        $this->assertFalse($svc->rescaleToTotal(1, 500.00));   // no rows
        $svc->attach(1, [101, 102], [101 => 500.00, 102 => 200.00]);
        $this->assertFalse($svc->rescaleToTotal(1, 700.00));
    }

    // ── code can reach a database before migration 1473 does ─────────────────
    public function test_without_the_table_every_contract_is_a_single_property_one(): void
    {
        $db = new PDO('sqlite::memory:');
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $db->exec("CREATE TABLE properties (id INTEGER PRIMARY KEY, address TEXT, city TEXT, site_contact_id INT)");
        $db->exec("CREATE TABLE quote_requests (id INTEGER PRIMARY KEY, quote_id INT, contact_id INT)");
        $db->exec("CREATE TABLE quotes (id INTEGER PRIMARY KEY, quote_number TEXT, title TEXT, status TEXT, is_contract INT,
                   property_id INT, company_id INT, contact_id INT, subtotal REAL, amount REAL)");
        $db->exec("CREATE TABLE contracts (id INTEGER PRIMARY KEY, quote_id INT, billing_amount REAL, updated_at TEXT)");
        $db->exec("INSERT INTO properties (id, address, city) VALUES (1, 'A', 'V')");
        $db->exec("INSERT INTO quotes VALUES (101, 'Q101', 't', 'accepted', 1, 1, NULL, 10, 100, 105)");
        $svc = new ContractBundleService($db);   // no contract_quotes table here
        $this->assertSame([], $svc->rowsForContract(1));
        $this->assertSame([], $svc->shareByQuote(1));
        $this->assertSame([], $svc->invoiceLines(1, 'x', 'y', 100.0));
        $this->assertFalse($svc->rescaleToTotal(1, 120.0));
        $this->assertSame([], $svc->eligibleQuotes(101));
    }
}
