<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 3) . '/app/Modules/Expenses/Services/VendorDetailsService.php';

/**
 * Step C: a confirmed receipt teaches its vendor the identifiers it prints (GST number, phone); never over a different
 * one, never from a draft, and a correction takes back what this receipt added.
 */
final class VendorLearnOnConfirmTest extends TestCase
{
    private const SLIP = "PACIFIC FUEL\n3250 Main Street\nVancouver, BC\n(604) 555-0142\nSTURE #: 43016\nGST REG 123456789 RT0001\nTOTAL 40.00";

    private function db(): PDO
    {
        $db = new PDO('sqlite::memory:');
        $db->exec('CREATE TABLE vendors (id INTEGER PRIMARY KEY, name TEXT, phone TEXT, website TEXT, gst_number TEXT, is_active INT DEFAULT 1)');
        $db->exec("CREATE TABLE expenses (id INTEGER PRIMARY KEY, vendor_id INT, status TEXT, raw_ocr_json TEXT)");
        $db->exec("CREATE TABLE vendor_locations (id INTEGER PRIMARY KEY, vendor_id INT, label TEXT, address TEXT, city TEXT, phone TEXT, is_preferred INT, source TEXT, receipts_seen INT DEFAULT 0, last_seen_at TEXT)");
        return $db;
    }

    private function receipt(PDO $db, int $id, int $vendor, string $status, string $text): void
    {
        $db->prepare('INSERT INTO expenses (id, vendor_id, status, raw_ocr_json) VALUES (?,?,?,?)')->execute([$id, $vendor, $status, $text]);
    }

    public function test_store_number_near_spellings(): void
    {
        $this->assertSame('43016', VendorDetailsService::read("X\nSTURE #: 43016")['store_number']);
        $this->assertSame('43016', VendorDetailsService::read("X\nSTOKE 43016")['store_number']);
        $this->assertSame('43016', VendorDetailsService::read("X\nSTURE #:\n43016\nY")['store_number']);
        $this->assertSame('605', VendorDetailsService::read("STORE #605 - MARINE")['store_number']);
        $this->assertNull(VendorDetailsService::read("X\nSTURE 12")['store_number'], 'a near-spelling needs 4-6 digits');
    }

    public function test_a_confirmed_receipt_teaches_gst_and_phone(): void
    {
        $db = $this->db();
        $db->exec("INSERT INTO vendors (id,name) VALUES (1,'Pacific Fuel')");
        $this->receipt($db, 10, 1, 'approved', self::SLIP);
        $r = (new VendorDetailsService($db))->fillFromReceipt(10);
        $this->assertContains('gst_number', $r['vendor']);
        $this->assertContains('phone', $r['vendor']);
        $this->assertSame('123456789RT0001', $db->query('SELECT gst_number FROM vendors WHERE id=1')->fetchColumn());
    }

    public function test_a_draft_teaches_nothing(): void
    {
        $db = $this->db();
        $db->exec("INSERT INTO vendors (id,name) VALUES (1,'Pacific Fuel')");
        $this->receipt($db, 10, 1, 'pending_approval', self::SLIP);
        $r = (new VendorDetailsService($db))->fillFromReceipt(10);
        $this->assertSame([], $r['vendor']);
        $this->assertNull($db->query('SELECT gst_number FROM vendors WHERE id=1')->fetchColumn());
    }

    public function test_a_different_saved_number_is_never_overwritten_and_is_logged(): void
    {
        $db = $this->db();
        $db->exec("INSERT INTO vendors (id,name,gst_number) VALUES (1,'Pacific Fuel','999999999RT0001')");
        $this->receipt($db, 10, 1, 'approved', self::SLIP);
        $prev = ini_set('error_log', '/dev/null');
        $r = (new VendorDetailsService($db))->fillFromReceipt(10);
        ini_set('error_log', (string)$prev);
        $this->assertSame('999999999RT0001', $db->query('SELECT gst_number FROM vendors WHERE id=1')->fetchColumn());
        $this->assertSame('differs', $r['conflicts'][0]['kind']);
    }

    public function test_the_same_number_in_another_form_is_no_conflict(): void
    {
        $db = $this->db();
        $db->exec("INSERT INTO vendors (id,name,gst_number) VALUES (1,'Pacific Fuel','123-456-789')");
        $this->receipt($db, 10, 1, 'approved', self::SLIP);
        $this->assertSame([], (new VendorDetailsService($db))->fillFromReceipt(10)['conflicts']);
    }

    public function test_a_number_another_vendor_holds_is_not_given_to_a_second(): void
    {
        $db = $this->db();
        $db->exec("INSERT INTO vendors (id,name) VALUES (1,'Pacific Fuel')");
        $db->exec("INSERT INTO vendors (id,name,gst_number) VALUES (2,'Other','123456789')");
        $this->receipt($db, 10, 1, 'approved', self::SLIP);
        $prev = ini_set('error_log', '/dev/null');
        $r = (new VendorDetailsService($db))->fillFromReceipt(10);
        ini_set('error_log', (string)$prev);
        $this->assertNull($db->query('SELECT gst_number FROM vendors WHERE id=1')->fetchColumn());
        $this->assertSame('held_by_other', $r['conflicts'][0]['kind']);
    }

    public function test_two_numbers_on_the_paper_teach_none(): void
    {
        $db = $this->db();
        $db->exec("INSERT INTO vendors (id,name) VALUES (1,'Pacific Fuel')");
        $this->receipt($db, 10, 1, 'approved', "PACIFIC FUEL\ncustomer gst 111111111 rt0001\nsupplier gst 222222222 rt0001");
        (new VendorDetailsService($db))->fillFromReceipt(10);
        $this->assertNull($db->query('SELECT gst_number FROM vendors WHERE id=1')->fetchColumn());
    }

    public function test_a_correction_takes_back_what_this_receipt_added(): void
    {
        $db = $this->db();
        $db->exec("INSERT INTO vendors (id,name) VALUES (1,'Wrong'), (2,'Pacific Fuel')");
        $this->receipt($db, 10, 1, 'approved', self::SLIP);
        $svc = new VendorDetailsService($db);
        $svc->fillFromReceipt(10);
        $this->assertSame('123456789RT0001', $db->query('SELECT gst_number FROM vendors WHERE id=1')->fetchColumn());
        $this->assertSame(1, (int)$db->query("SELECT COUNT(*) FROM vendor_locations WHERE vendor_id=1")->fetchColumn());
        $db->exec('UPDATE expenses SET vendor_id = 2 WHERE id = 10');
        $taken = $svc->unlearnFromReceipt(10, 1);
        $this->assertContains('gst_number', $taken);
        $this->assertContains('phone', $taken);
        $this->assertNull($db->query('SELECT gst_number FROM vendors WHERE id=1')->fetchColumn());
        $this->assertSame(0, (int)$db->query("SELECT COUNT(*) FROM vendor_locations WHERE vendor_id=1")->fetchColumn());
        $svc->fillFromReceipt(10);
        $this->assertSame('123456789RT0001', $db->query('SELECT gst_number FROM vendors WHERE id=2')->fetchColumn());
    }

    public function test_a_correction_keeps_what_another_receipt_supports(): void
    {
        $db = $this->db();
        $db->exec("INSERT INTO vendors (id,name,gst_number,phone) VALUES (1,'Pacific Fuel','123456789RT0001','(604) 555-0142')");
        $this->receipt($db, 10, 1, 'approved', self::SLIP);
        $this->receipt($db, 11, 1, 'approved', self::SLIP);
        $db->exec('UPDATE expenses SET vendor_id = 2 WHERE id = 10');
        $this->assertSame([], (new VendorDetailsService($db))->unlearnFromReceipt(10, 1));
        $this->assertSame('123456789RT0001', $db->query('SELECT gst_number FROM vendors WHERE id=1')->fetchColumn());
    }

    public function test_a_correction_keeps_a_different_saved_value(): void
    {
        $db = $this->db();
        $db->exec("INSERT INTO vendors (id,name,gst_number) VALUES (1,'Pacific Fuel','555555555RT0001')");
        $this->receipt($db, 10, 1, 'approved', self::SLIP);
        $db->exec('UPDATE expenses SET vendor_id = 2 WHERE id = 10');
        $this->assertNotContains('gst_number', (new VendorDetailsService($db))->unlearnFromReceipt(10, 1));
        $this->assertSame('555555555RT0001', $db->query('SELECT gst_number FROM vendors WHERE id=1')->fetchColumn());
    }

    public function test_backfill_plan(): void
    {
        $a = "x\ngst 123456789 rt0001"; $b = "y\nGST REG 123456789RT0001";
        $two = "z\ngst 111111111 rt0001\ngst 222222222 rt0001";
        $plan = VendorDetailsService::planGstBackfill([1 => [$a, $b], 2 => [$a], 3 => [$two, $two], 4 => ["q\ngst 777777777 rt0001", "q\ngst 777777777 rt0001"], 5 => ["q\ngst 777777777 rt0001", "q\ngst 777777777 rt0001"]],
            [1 => '', 2 => '', 3 => '', 4 => '', 5 => '']);
        $this->assertSame('123456789RT0001', $plan[1]['printed']);
        $this->assertSame(2, $plan[1]['receipts']);
        $this->assertArrayNotHasKey(2, $plan, 'one receipt is not enough');
        $this->assertArrayNotHasKey(3, $plan, 'receipts with two numbers count for none');
        $this->assertArrayNotHasKey(4, $plan, 'two vendors would get the same number');
        $this->assertArrayNotHasKey(5, $plan);
    }

    public function test_backfill_skips_vendors_that_have_a_number_or_whose_number_is_held(): void
    {
        $t = "x\ngst 123456789 rt0001";
        $this->assertSame([], VendorDetailsService::planGstBackfill([1 => [$t, $t]], [1 => '999999999']));
        $this->assertSame([], VendorDetailsService::planGstBackfill([1 => [$t, $t], 2 => []], [1 => '', 2 => '123456789RT0001']));
    }
}
