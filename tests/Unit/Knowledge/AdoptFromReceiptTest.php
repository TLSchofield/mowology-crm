<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 3) . '/app/Modules/Knowledge/Services/VendorKnowledgeService.php';
require_once dirname(__DIR__, 3) . '/app/Services/Receipts/ReceiptParser.php';
require_once dirname(__DIR__, 3) . '/app/Services/Receipts/ReceiptSmartMatch.php';

/**
 * Step D: nothing local matches (a brand-new business), the commons knows the vendor: the local vendor is made from it and
 * the receipt files under it. Never from a candidate, never against a different GST number, never by phone alone.
 */
final class AdoptFromReceiptTest extends TestCase
{
    private const SLIP_GST = "SOUTHLANDS\nlong thin slip\n4 PLANTS 20.00\nGST REG 104943949 RT0001\nTOTAL 21.00";

    private static function kb(array $over = []): array
    {
        return array_merge(['id' => 6, 'display_name' => 'SOUTHLANDS SUPPLY DEPOT', 'name_key' => 'southlands supply depot', 'gst_number' => '104943949',
            'phone_digits' => '6045618708', 'domain' => 'ssdepot.ca', 'status' => 'curated', 'facts' => []], $over);
    }

    /** @return array{0:VendorKnowledgeService,1:PDO} */
    private function service(array $kb, array $aliasKeys = ['southlands nursery']): array
    {
        $db = new PDO('sqlite::memory:');
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $db->exec("CREATE TABLE vendors (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, aliases TEXT, default_accounting_category TEXT, default_gbp_category TEXT, phone TEXT, website TEXT, gst_exempt INTEGER DEFAULT 0, pst_exempt INTEGER DEFAULT 0, gst_number TEXT, name_key TEXT, domain TEXT, kb_vendor_id INTEGER, is_active INTEGER DEFAULT 1)");
        $svc = new VendorKnowledgeService($db);
        $store = new class($kb, $aliasKeys) implements VendorKnowledgeStore {
            public function __construct(private array $v, private array $aliases) {}
            public function resolve(array $i): ?array {
                if (!empty($i['gst_number']) && $i['gst_number'] === ($this->v['gst_number'] ?? null)) return $this->v;
                if (!empty($i['phone_digits']) && $i['phone_digits'] === ($this->v['phone_digits'] ?? null)) return $this->v;
                if (!empty($i['domain']) && $i['domain'] === ($this->v['domain'] ?? null)) return $this->v;
                $k = $i['name_key'] ?? null;
                if ($k !== null && ($k === $this->v['name_key'] || in_array($k, $this->aliases, true))) return $this->v;
                return null;
            }
            public function search(string $q, int $limit = 8): array { return []; }
            public function vendor(int $id): ?array { return $id === $this->v['id'] && in_array($this->v['status'], ['shared', 'curated'], true) ? $this->v : null; }
            public function contribute(array $lesson, string $tenantKey) { return false; }
            public function ready(): bool { return true; }
        };
        $p = new ReflectionProperty(VendorKnowledgeService::class, 'store');
        $p->setAccessible(true);
        $p->setValue($svc, $store);
        return [$svc, $db];
    }

    public function testAnEmptyBusinessGetsTheVendorFromTheCommonsByGstNumber(): void
    {
        [$svc, $db] = $this->service(self::kb());
        $s = kbAdoptVendorIntoSuggestions(self::SLIP_GST, $db, ['vendor_id' => null], $svc);
        $this->assertSame(1, $s['vendor_id']);
        $this->assertSame('SOUTHLANDS SUPPLY DEPOT', $s['vendor_name']);
        $this->assertTrue($s['vendor_from_commons']);
        $row = $db->query('SELECT * FROM vendors WHERE id = 1')->fetch(PDO::FETCH_ASSOC);
        $this->assertSame(6, (int)$row['kb_vendor_id']);
        $this->assertSame('104943949', $row['gst_number']);
        $this->assertSame('(604) 561-8708', $row['phone']);
    }

    public function testAnAliasOnTheHeaderNamesItWithNoNumberOnThePaper(): void
    {
        [$svc, $db] = $this->service(self::kb());
        $s = kbAdoptVendorIntoSuggestions("SOUTHLANDS NURSERY\n3 PLANTS 12.00\nTOTAL 12.00", $db, [], $svc);
        $this->assertSame(1, $s['vendor_id']);
    }

    public function testAPhoneAloneNeverCreatesAVendor(): void
    {
        [$svc, $db] = $this->service(self::kb());
        $s = kbAdoptVendorIntoSuggestions("SLIP\n604-561-8708\nTOTAL 12.00", $db, [], $svc);
        $this->assertArrayNotHasKey('vendor_id', $s);
        $this->assertSame(0, (int)$db->query('SELECT COUNT(*) FROM vendors')->fetchColumn());
    }

    public function testACandidateIsNeverAdopted(): void
    {
        [$svc, $db] = $this->service(self::kb(['status' => 'candidate']));
        $s = kbAdoptVendorIntoSuggestions(self::SLIP_GST, $db, [], $svc);
        $this->assertArrayNotHasKey('vendor_id', $s);
        $this->assertSame(0, (int)$db->query('SELECT COUNT(*) FROM vendors')->fetchColumn());
    }

    public function testADifferentGstNumberOnThePaperRefuses(): void
    {
        [$svc, $db] = $this->service(self::kb());
        $s = kbAdoptVendorIntoSuggestions("SOUTHLANDS NURSERY\nGST REG 555555555 RT0001\nTOTAL 12.00", $db, [], $svc);
        $this->assertArrayNotHasKey('vendor_id', $s);
        $this->assertSame(0, (int)$db->query('SELECT COUNT(*) FROM vendors')->fetchColumn());
    }

    public function testAdoptingTwiceMakesOneVendor(): void
    {
        [$svc, $db] = $this->service(self::kb());
        kbAdoptVendorIntoSuggestions(self::SLIP_GST, $db, [], $svc);
        $db->exec('UPDATE vendors SET is_active = 1');
        kbAdoptVendorIntoSuggestions(self::SLIP_GST, $db, [], $svc);
        $this->assertSame(1, (int)$db->query('SELECT COUNT(*) FROM vendors')->fetchColumn());
    }

    public function testAHandTypedTwinIsLinked(): void
    {
        [$svc, $db] = $this->service(self::kb());
        $db->exec("INSERT INTO vendors (name, is_active) VALUES ('southlands supply depot', 1)");
        $s = kbAdoptVendorIntoSuggestions(self::SLIP_GST, $db, [], $svc);
        $this->assertSame(1, $s['vendor_id']);
        $this->assertSame(1, (int)$db->query('SELECT COUNT(*) FROM vendors')->fetchColumn());
        $this->assertSame(6, (int)$db->query('SELECT kb_vendor_id FROM vendors WHERE id = 1')->fetchColumn());
    }

    /** Samtest, 2026-11-28: a long thin Southlands Supply slip, header split so the logo read as "LANDS", GST and phone printed. */
    private const SOUTHLANDS_THIN = "LANDS\nSUPPLY DEPOT\n6710 Southlands Rd\nVancouver BC\nTel 604 561 8708\nGST REG 104943949 RT0001\n3 SHRUB 45.00\nSUBTOTAL 45.00\nGST 2.25\nTOTAL 47.25";

    public function testSouthlandsThinSlipIsKnownToAnEmptyBusiness(): void
    {
        [$svc, $db] = $this->service(self::kb());
        $this->assertSame('LANDS', extractVendorHint(explode("\n", self::SOUTHLANDS_THIN)), 'the header read stays junk-ish: the identifiers must carry it');
        // What the branch did before Step D: the commons name for creation, found by the printed GST number.
        $old = kbCommonsVendorForCreation(self::SOUTHLANDS_THIN, $db, $svc);
        $this->assertSame('SOUTHLANDS SUPPLY DEPOT', $old['name']);
        // Step D: the vendor is made from the commons whatever the header read.
        $s = kbAdoptVendorIntoSuggestions(self::SOUTHLANDS_THIN, $db, [], $svc);
        $this->assertSame('SOUTHLANDS SUPPLY DEPOT', $s['vendor_name']);
        $this->assertSame(6, (int)$db->query('SELECT kb_vendor_id FROM vendors WHERE id = ' . $s['vendor_id'])->fetchColumn());
    }
}
