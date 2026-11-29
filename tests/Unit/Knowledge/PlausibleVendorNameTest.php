<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 3) . '/app/Modules/Knowledge/Services/VendorIdentity.php';
require_once dirname(__DIR__, 3) . '/app/Modules/Knowledge/Services/LocalVendorKnowledgeStore.php';
require_once dirname(__DIR__, 3) . '/app/Services/Receipts/ReceiptParser.php';
require_once dirname(__DIR__, 3) . '/app/Services/Receipts/ReceiptSmartMatch.php';

/**
 * A fuel slip was filed under "1 ANSACTION RECORD" (its header "TRANSACTION RECORD" with the "TR" cut off, 2026-11-28).
 * Receipt boilerplate and cut-off names never become a vendor; the GST number printed on the paper picks the vendor.
 */
final class PlausibleVendorNameTest extends TestCase
{
    /** @dataProvider junk */
    public function testJunkIsNotAName(string $line): void
    {
        $this->assertFalse(VendorIdentity::plausibleName($line), $line);
    }

    public static function junk(): array
    {
        return [['1 ANSACTION RECORD'], ['TRANSACTION RECORD'], ['RECEIPT'], ['INVOICE'], ['TAX INVOICE'], ['CUSTOMER COPY'],
            ['Customer  Copy'], ['604 555 1234'], ['49016'], ['#49016 / 12'], ['CITY OF'], ['PORT OF'], ['TRANSACTION REC0RD'], ['TRANSACTION RED'], ['TRANSACTION REORD'], ['16&MACDONLD TWN PNTY'], ['Paypoint: 01K'], ['TRANS #:'], ['Cashier: manager'], ['V6L 2N3'], ['PUMP 6'], ['Vancouver, BC'], ['1 ANSACTI0N RECORD'], ['THE'], ['www.'], ['DATE:'], ['STORE #: 43016'], ['wwwwwwwwwwww'], ['2ND'], ['--'], ['ab']];
    }

    /** @dataProvider names */
    public function testRealNamesPass(string $line): void
    {
        $this->assertTrue(VendorIdentity::plausibleName($line), $line);
    }

    public static function names(): array
    {
        return [['Home Depot'], ['7-ELEVEN'], ['CITY OF VANCOUVER'], ['VANCOUVER'], ['Invoice Cabinets Ltd'], ['Customs Brokers'],
            ['3M'], ['Studio 54'], ['Transaction Services Inc.'], ['Staples: The Business Depot'], ['Motel 6'], ['Forever 21'], ['Bed Bath & Beyond'], ['A&W']];
    }

    public function testTheHeaderScanSkipsJunkAndTakesTheNextPlausibleLine(): void
    {
        $this->assertNull(extractVendorHint(['1 ANSACTION RECORD', 'TRANSACTION RECORD', '49016', '604-555-1234']));
        $this->assertSame('Pacific Fuel', extractVendorHint(['1 ANSACTION RECORD', '', 'RECEIPT', 'Pacific Fuel', 'Store 49016']));
        $this->assertSame('CITY OF VANCOUVER', extractVendorHint(['CITY OF', 'CITY OF VANCOUVER', 'LANDFILL']));
        $this->assertSame('VANCOUVER', extractVendorHint(['city of', 'VANCOUVER', '320-507 west broadway']));
        $this->assertNull(extractVendorHint(['CITY OF']));
    }

    public function testAJunkHintNeverNamesAVendor(): void
    {
        $this->assertSame('', LocalVendorKnowledgeStore::creationName('1 ANSACTION RECORD', null));
        $this->assertSame('PACIFIC FUEL', LocalVendorKnowledgeStore::creationName('Pacific Fuel', null));
        $this->assertSame('City of Vancouver Landfill', LocalVendorKnowledgeStore::creationName('CITY OF', ['name' => 'City of Vancouver Landfill']));
    }

    private function db(): PDO
    {
        $db = new PDO('sqlite::memory:');
        $db->exec('CREATE TABLE vendors (id INTEGER PRIMARY KEY, name TEXT, aliases TEXT, default_accounting_category TEXT, default_gbp_category TEXT,
                   phone TEXT, gst_exempt INT DEFAULT 0, pst_exempt INT DEFAULT 0, gst_number TEXT, is_active INT DEFAULT 1)');
        return $db;
    }

    public function testTheGateSkipsJunk(): void
    {
        $db = $this->db();
        foreach (['1 ANSACTION RECORD', 'CITY OF'] as $h) {
            $this->assertSame('skip', gateVendorAutoCreation($h, $db)['action'], $h);
        }
        $this->assertSame('create', gateVendorAutoCreation('Pacific Fuel', $db)['action']);
    }

    public function testGstNumberPicksTheSavedVendorAlone(): void
    {
        $db = $this->db();
        $db->exec("INSERT INTO vendors (id,name,gst_number) VALUES (1,'Pacific Fuel','123456789RT0001'), (2,'Other Co','987654321')");
        $hit = matchVendorByGstNumber("1 ansaction record\nstore 49016\ngst reg 123456789 rt0001\njourney rewards", $db);
        $this->assertSame(1, (int)$hit['id']);
        $this->assertSame(90, $hit['confidence']);
        $this->assertSame(1, (int)matchVendorByGstNumber('gst# 123456789', $db)['id'], 'bare 9-digit number on the paper');
        $this->assertSame(2, (int)matchVendorByGstNumber('hst 987654321rt0001', $db)['id'], 'bare number saved on the vendor');
    }

    public function testADifferentGstNumberNeverMatches(): void
    {
        $db = $this->db();
        $db->exec("INSERT INTO vendors (id,name,gst_number) VALUES (1,'Pacific Fuel','123456789RT0001')");
        $this->assertNull(matchVendorByGstNumber('gst 555555555rt0001', $db));
        $this->assertNull(matchVendorByGstNumber('no number printed here', $db));
    }

    public function testTwoVendorsWithOneNumberAreLeftToOtherEvidence(): void
    {
        $db = $this->db();
        $db->exec("INSERT INTO vendors (id,name,gst_number) VALUES (1,'A Fuel','123456789RT0001'), (2,'B Fuel','123456789RT0001')");
        $this->assertNull(matchVendorByGstNumber('gst 123456789rt0001', $db));
    }

    public function testAnInactiveVendorIsNotMatched(): void
    {
        $db = $this->db();
        $db->exec("INSERT INTO vendors (id,name,gst_number,is_active) VALUES (1,'Gone','123456789RT0001',0)");
        $this->assertNull(matchVendorByGstNumber('gst 123456789rt0001', $db));
    }

    public function testNoGstColumnIsNotAnError(): void
    {
        $db = new PDO('sqlite::memory:');
        $db->exec('CREATE TABLE vendors (id INTEGER PRIMARY KEY, name TEXT, is_active INT)');
        $this->assertNull(matchVendorByGstNumber('gst 123456789rt0001', $db));
    }

    public function testAddressLineAndLongBoilerplateRun(): void
    {
        $this->assertSame('ACME SUPPLY', extractVendorHint(['TRANSACTION RECORD', '123 Main Street', 'ACME SUPPLY']));
        $this->assertSame('ACME SUPPLY', extractVendorHint(['RECEIPT', 'CUSTOMER COPY', 'TRANSACTION RECORD', 'TAX INVOICE', 'PAYMENT SUMMARY',
            'PURCHASE DETAILS', 'MERCHANT COPY', 'THANK YOU', 'ACME SUPPLY']));
    }

    public function testAnExistingVendorWithAPaperWordNameStillMatches(): void
    {
        $db = $this->db();
        $db->exec("INSERT INTO vendors (id,name) VALUES (1,'Bill')");
        $g = gateVendorAutoCreation('BILL', $db);
        $this->assertSame('match', $g['action']);
        $this->assertSame(1, (int)$g['vendor']['id']);
    }

    public function testTwoNumbersOnThePaperDecideNothing(): void
    {
        $db = $this->db();
        $db->exec("INSERT INTO vendors (id,name,gst_number) VALUES (1,'Cust','111111111RT0001'), (2,'Supp','222222222RT0001')");
        $this->assertNull(matchVendorByGstNumber("customer gst 111111111 rt0001\nsupplier gst 222222222 rt0001", $db));
        $this->assertSame(2, (int)matchVendorByGstNumber("gst 222222222 rt0001\nbn 222222222", $db)['id'], 'the same number twice is one number');
    }

    public function testAFormattedSavedNumberStillMatches(): void
    {
        $db = $this->db();
        $db->exec("INSERT INTO vendors (id,name,gst_number) VALUES (1,'Pacific Fuel','123-456-789 RT0001')");
        $this->assertSame(1, (int)matchVendorByGstNumber('gst 123456789 rt0001', $db)['id']);
    }

    public function testTheHeaderEndsWhereTheItemsBegin(): void
    {
        $this->assertNull(extractVendorHint(['TRANSACTION RECORD', 'CUSTOMER COPY', 'DATE:', 'ITEM QTY', 'ORGANIC BANANAS 2.49']));
        $this->assertNull(extractVendorHint(['TRANSACTION RECORD', 'DATE:', 'TIME:', 'STORE #:', 'CASHIER:', 'Quantity', 'ORGANIC BANANAS']));
    }

    public function testASeparatedGstNumberIsRead(): void
    {
        $this->assertSame('123456789RT0001', VendorIdentity::gstNumber('gst # 123-456-789 rt0001'));
        $this->assertSame('123456789RT0001', VendorIdentity::gstNumber('123 456 789 RT 0001'));
        $db = $this->db();
        $db->exec("INSERT INTO vendors (id,name,gst_number) VALUES (1,'Pacific Fuel','123456789RT0001')");
        $this->assertSame(1, (int)matchVendorByGstNumber('gst # 123-456-789 rt0001', $db)['id']);
    }

    public function testABareSeparatedBusinessNumberIsRead(): void
    {
        $this->assertSame('123456789', VendorIdentity::gstNumber('gst # 123-456-789'));
        $this->assertSame(['123456789'], VendorIdentity::gstNumbers('GST # 123 456 789'));
        $db = $this->db();
        $db->exec("INSERT INTO vendors (id,name,gst_number) VALUES (1,'Pacific Fuel','123456789')");
        $this->assertSame(1, (int)matchVendorByGstNumber('gst # 123-456-789', $db)['id']);
    }
}
