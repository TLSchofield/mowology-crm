<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 3) . '/app/Services/Receipts/ReceiptReadCrossCheck.php';
require_once dirname(__DIR__, 3) . '/app/Services/Receipts/ReceiptIntakeRules.php';
require_once dirname(__DIR__, 3) . '/app/Modules/Expenses/Services/ReceiptCaptureService.php';
require_once dirname(__DIR__, 3) . '/app/Modules/Expenses/Services/ReceiptParserScoreService.php';
require_once dirname(__DIR__, 3) . '/app/Modules/ChiefOfStaff/Services/PennyBriefAdapter.php';

/** The photo reader: request, cleaning, overlay, free checks, escalation, and the scorecard's live-reader line. */
final class ReceiptPhotoReaderTest extends TestCase
{
    /** Words an owner must never read in anything Penny shows: there is one Penny; no readers, no second check, no engines. */
    private const BANNED = '/\\b(old|second|check read|rules?|models?|readers?|engines?|opus|sonnet|haiku|claude)\\b/i';
    private const BLOCK = ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => 'image/jpeg', 'data' => 'AAAA']];

    private function reply(array $fields, int $in = 1500, int $out = 700): array
    {
        return ['code' => 200, 'body' => json_encode([
            'stop_reason' => 'end_turn', 'usage' => ['input_tokens' => $in, 'output_tokens' => $out],
            'content' => [['type' => 'text', 'text' => json_encode($fields)]],
        ])];
    }

    private function good(array $over = []): array
    {
        return $over + ['vendor' => 'Acme Supply', 'vendor_gst_number' => '123456789RT0001', 'vendor_phone' => '604-555-0100',
            'date' => date('Y-m-d'), 'subtotal' => 100.0, 'gst' => 5.0, 'pst' => 7.0, 'total' => 112.0, 'payment_method' => 'debit',
            'card_last4' => '1234', 'items' => [['name' => 'Widget', 'quantity' => 2, 'line_total' => 100.0]]];
    }

    public function testReadsPhotoAndSendsOnlyTheImage(): void
    {
        $seen = null;
        $r = ReceiptPhotoReader::read('', null, ['block' => self::BLOCK, 'transport' => function (array $body) use (&$seen) {
            $seen = $body;
            return $this->reply($this->good());
        }]);
        $this->assertTrue($r['ok']);
        $this->assertSame('claude-sonnet-5-5', $seen['model']);
        $this->assertSame('image', $seen['messages'][0]['content'][0]['type']);
        $this->assertSame(112.0, $r['fields']['total']);
        $this->assertGreaterThan(0.0, $r['cost_usd']);
        $this->assertStringNotContainsString('lat', json_encode($seen['messages']));
    }

    public function testNoImageBlockAndDailyCapFailSoftly(): void
    {
        $r = ReceiptPhotoReader::read('/nope.jpg', null, ['transport' => fn() => $this->reply($this->good())]);
        $this->assertFalse($r['ok']);
        $this->assertSame('no_image_block', $r['error']);
        $r = ReceiptPhotoReader::read('', null, ['block' => self::BLOCK, 'capTaker' => fn() => false, 'transport' => fn() => $this->reply($this->good())]);
        $this->assertSame('daily_cap', $r['error']);
        $r = ReceiptPhotoReader::read('', null, ['block' => self::BLOCK, 'transport' => fn() => ['code' => 500, 'body' => '']]);
        $this->assertSame('api_error_500', $r['error']);
    }

    public function testCleanDropsImpossibleValues(): void
    {
        $c = ReceiptPhotoReader::clean($this->good(['date' => '2026-13-45', 'card_last4' => '12', 'payment_method' => 'cheque', 'total' => 'abc',
            'items' => [['name' => 'ok', 'quantity' => 0, 'line_total' => 5], ['name' => '', 'quantity' => 1, 'line_total' => 5], ['name' => 'huge', 'quantity' => 1, 'line_total' => 9999999]]]));
        $this->assertNull($c['date']);
        $this->assertNull($c['card_last4']);
        $this->assertNull($c['payment_method']);
        $this->assertNull($c['total']);
        $this->assertCount(1, $c['items']);
        $this->assertSame(1.0, $c['items'][0]['quantity']);
        $this->assertNull(ReceiptPhotoReader::clean($this->good(['date' => '2099-01-01']))['date']);
    }

    public function testOverlayModelWinsAndEmptyFieldKeepsRulesValue(): void
    {
        $rules = ['total' => '99.00', 'subtotal' => null, 'gst' => '1.00', 'pst' => null, 'date' => '2026-01-02', 'vendor_hint' => 'ACM', 'payment_method' => 'cash', 'card_last4' => null, 'line_items' => []];
        $f = ReceiptPhotoReader::clean($this->good(['date' => null, 'pst' => null]));
        $o = ReceiptPhotoReader::overlay($rules, $f, 'claude-sonnet-5-5');
        $this->assertSame('112.00', $o['total']);
        $this->assertSame('100.00', $o['subtotal']);
        $this->assertSame('2026-01-02', $o['date'], 'the model left the date empty: the rules date stays');
        $this->assertSame('Acme Supply', $o['vendor_hint']);
        $this->assertSame('99.00', $o['rules_read']['total']);
        $this->assertSame('photo_model', $o['reader']);
        $this->assertSame('100.00', $o['line_items'][0]['line_total']);
        $this->assertStringContainsString('Acme Supply', ReceiptPhotoReader::identityText($f));
        $this->assertStringNotContainsString('GST', ReceiptPhotoReader::identityText($f), 'no independent text to corroborate it: not passed on');
        $this->assertStringContainsString('GST 123456789RT0001', ReceiptPhotoReader::identityText($f, "ACME SUPPLY\nGST 123456789 RT0001\nTel 604 555 0100"));
        $this->assertStringContainsString('Tel 604-555-0100', ReceiptPhotoReader::identityText($f, "tel (604) 555-0100"));
        $this->assertStringNotContainsString('Tel', ReceiptPhotoReader::identityText($f, "Tel (604) 561-6798"), 'a phone the other text does not show is a misread: discarded');
    }

    public function testSumsPassNoSecondRead(): void
    {
        $calls = [];
        $r = ReceiptReadCrossCheck::readChecked('', null, ['total' => '112.00', 'date' => $this->good()['date']], ['always_second' => false, 'block' => self::BLOCK, 'transport' => function (array $b) use (&$calls) {
            $calls[] = $b['model'];
            return $this->reply($this->good());
        }]);
        $this->assertSame(['claude-sonnet-5-5'], $calls, 'with the always-second step off, clean agreeing reads need only one');
        $this->assertSame('ok', $r['check']['arith']);
        $this->assertSame('agree', $r['check']['rules_total']);
        $this->assertFalse($r['escalated']);
    }

    public function testSumsFailEscalateToOpusAndPassingReadWins(): void
    {
        $calls = [];
        $r = ReceiptReadCrossCheck::readChecked('', null, ['total' => '112.00'], ['block' => self::BLOCK, 'transport' => function (array $b) use (&$calls) {
            $calls[] = $b['model'];
            return $this->reply($b['model'] === 'claude-opus-5-5' ? $this->good() : $this->good(['total' => 12.0]));
        }]);
        $this->assertSame(['claude-sonnet-5-5', 'claude-opus-5-5'], $calls);
        $this->assertTrue($r['escalated']);
        $this->assertSame(112.0, $r['fields']['total']);
        $this->assertSame(12.0, $r['first']['total']);
        $this->assertSame('claude-opus-5-5', $r['model']);
    }

    public function testStillFailingSumsKeepFirstReadAndFlagIt(): void
    {
        $r = ReceiptReadCrossCheck::readChecked('', null, [], ['block' => self::BLOCK, 'transport' => fn() => $this->reply($this->good(['total' => 12.0]))]);
        $this->assertTrue($r['escalated']);
        $this->assertContains('sums_do_not_add_up', $r['check']['flags']);
        $this->assertSame('claude-sonnet-5-5', $r['model']);
    }

    public function testUntestableSumsAlwaysEscalate(): void
    {
        $f = $this->good(['subtotal' => null]);
        $this->assertTrue(ReceiptReadCrossCheck::shouldEscalate($f, ReceiptReadCrossCheck::check($f, ['total' => '112.00'])), 'sums cannot be checked: look again');
        $this->assertTrue(ReceiptReadCrossCheck::shouldEscalate($this->good(['total' => null]), ['arith' => 'untestable', 'rules_total' => 'none', 'flags' => []]));
        $ok = $this->good();
        $this->assertFalse(ReceiptReadCrossCheck::shouldEscalate($ok, ReceiptReadCrossCheck::check($ok, ['total' => '112.00', 'date' => $ok['date']])));
    }

    public function testSouthlandsCaseTotalOnlyReadEscalatesAndNullsStayNull(): void
    {
        // 2026-11-28, samtest: the model read only vendor, date and total (49.25); taxes and subtotal came back null.
        $only = $this->good(['subtotal' => null, 'gst' => null, 'pst' => null, 'total' => 49.25, 'items' => [], 'payment_method' => null,
                              'vendor_gst_number' => null, 'vendor_phone' => null]);
        $c = ReceiptReadCrossCheck::check($only, ['total' => '49.25', 'date' => $only['date'], 'gst' => '0.00', 'pst' => '0.00']);
        $this->assertContains('taxes_not_read', $c['flags']);
        $this->assertContains('subtotal_not_read', $c['flags']);
        $this->assertTrue(ReceiptReadCrossCheck::shouldEscalate($only, $c));
        $this->assertContains("Check the taxes. Penny couldn't read them from the photo.", ReceiptReadCrossCheck::notes($only, ['total' => '49.25', 'date' => $only['date']], $c));
        $o = ReceiptPhotoReader::overlay(['total' => '49.25', 'gst' => '0.00', 'pst' => '0.00', 'subtotal' => null, 'line_items' => []], ReceiptPhotoReader::clean($only), 'claude-sonnet-5-5');
        $this->assertNull($o['gst'], "the old reader's zero is a guess: unread stays null");
        $this->assertNull($o['pst']);
        $this->assertNull($o['subtotal']);
        $this->assertTrue($o['taxes_unread']);
        // an old-reader GST that is a real amount is kept
        $o2 = ReceiptPhotoReader::overlay(['total' => '49.25', 'gst' => '2.35', 'pst' => '0.00', 'subtotal' => null, 'line_items' => []], ReceiptPhotoReader::clean($only), 'm');
        $this->assertSame('2.35', $o2['gst']);
        $this->assertFalse($o2['taxes_unread']);
        $this->assertSame(['TAXES_NOT_READ'], ReceiptCaptureService::readerFlagCodes(['reader_flags' => ['taxes_not_read']]));
        $this->assertSame(['TOTAL_CHECK', 'DATE_CHECK'], ReceiptCaptureService::readerFlagCodes(['reader_flags' => ['rules_total_differs', 'date_differs']]), 'a disagreement with the independent read is amber');
        $this->assertSame(['TOTAL_CHECK', 'DATE_CHECK'], ReceiptCaptureService::readerFlagCodes(['reader_flags' => ['sums_do_not_add_up', 'no_date']]));
        $this->assertSame([], ReceiptCaptureService::readerFlagCodes([]));
    }

    public function testSecondReadThatFillsTheTaxesReplacesAnUntestableFirst(): void
    {
        $r = ReceiptReadCrossCheck::readChecked('', null, ['total' => '76.16'], ['block' => self::BLOCK, 'transport' => function (array $b) {
            return $b['model'] === 'claude-opus-5-5'
                ? $this->reply($this->good(['subtotal' => 68.0, 'gst' => 3.40, 'pst' => 4.76, 'total' => 76.16, 'items' => []]))
                : $this->reply($this->good(['subtotal' => null, 'gst' => null, 'pst' => null, 'total' => 76.16, 'items' => []]));
        }]);
        $this->assertTrue($r['escalated']);
        $this->assertSame('claude-opus-5-5', $r['model']);
        $this->assertSame(3.40, $r['fields']['gst']);
        $this->assertSame('ok', $r['check']['arith']);
    }

    public function testSmallReceiptInThePhotoEscalates(): void
    {
        $f = $this->good(['receipt_width_share' => 0.3]);
        $c = ReceiptReadCrossCheck::check($f, ['total' => '112.00', 'date' => $f['date']]);
        $this->assertContains('receipt_small_in_photo', $c['flags']);
        $this->assertTrue(ReceiptReadCrossCheck::shouldEscalate($f, $c));
        $this->assertNull(ReceiptPhotoReader::clean($this->good(['receipt_width_share' => 7]))['receipt_width_share']);
        $this->assertSame(0.3, ReceiptPhotoReader::clean($f)['receipt_width_share']);
    }

    public function testSlowFirstReadGetsNoSecondRead(): void
    {
        $n = 0;
        $r = ReceiptReadCrossCheck::readChecked('', null, [], ['block' => self::BLOCK, 'escalate_max_ms' => -1, 'transport' => function () use (&$n) {
            $n++;
            return $this->reply($this->good(['total' => 12.0]));
        }]);
        $this->assertSame(1, $n);
        $this->assertContains('escalation_skipped_slow', $r['flags_extra']);
    }

    public function testCapturedAtNormalisation(): void
    {
        $now = strtotime('2026-11-28 12:00:00');
        $this->assertSame(date('Y-m-d H:i:s', $now - 60), ReceiptIntakeRules::normalizeCapturedAt((string)($now - 60), $now));
        $this->assertSame(date('Y-m-d H:i:s', $now - 60), ReceiptIntakeRules::normalizeCapturedAt((string)(($now - 60) * 1000), $now));
        $this->assertNotNull(ReceiptIntakeRules::normalizeCapturedAt(gmdate('c', $now - 3600), $now));
        $this->assertNull(ReceiptIntakeRules::normalizeCapturedAt((string)($now + 7200), $now), 'future = wrong clock');
        $this->assertNull(ReceiptIntakeRules::normalizeCapturedAt((string)($now - 90 * 86400), $now));
        $this->assertNull(ReceiptIntakeRules::normalizeCapturedAt('garbage', $now));
        $this->assertNull(ReceiptIntakeRules::normalizeCapturedAt(null, $now));
    }

    public function testVendorNameMatchAndLiveScore(): void
    {
        $this->assertTrue(ReceiptParserScoreService::vendorNameMatches('HOME DEPOT #7012', 'Home Depot'));
        $this->assertTrue(ReceiptParserScoreService::vendorNameMatches('Dollarama', 'Dollarama Inc', ''));
        $this->assertTrue(ReceiptParserScoreService::vendorNameMatches('WorkSafe BC Claims', 'Compensation Board', 'worksafe bc, wcb'));
        $this->assertFalse(ReceiptParserScoreService::vendorNameMatches('WCB', 'Worksafe', 'worksafe bc, wcb'), 'a read under 4 letters never matches');
    }

    public function testLiveScoreCountsOnlyReadReceipts(): void
    {
        $rows = [
            ['total' => '112.00', 'amount' => '100.00', 'gst_amount' => '5.00', 'pst_amount' => '7.00', 'expense_date' => date('Y-m-d'), 'vendor_name' => 'Acme Supply',
             'live_read' => $this->good(), 'live_escalated' => 1, 'live_cost_usd' => 0.02],
            ['total' => '50.00', 'amount' => '50.00', 'gst_amount' => '0.00', 'pst_amount' => '0.00', 'expense_date' => '2026-01-01', 'vendor_name' => 'Other', 'live_read' => null, 'live_cost_usd' => 0],
            ['total' => '9.00', 'amount' => '9.00', 'expense_date' => '2026-01-01'],   // never read by the model: not counted
        ];
        $s = ReceiptParserScoreService::scoreLive($rows);
        $this->assertSame(2, $s['receipts']);
        $this->assertSame(1, $s['failed']);
        $this->assertSame(1, $s['escalated']);
        $this->assertSame(['right' => 1, 'of' => 2], $s['total']);
        $this->assertSame(['right' => 1, 'of' => 2], $s['vendor']);
    }

    public function testTabletSlipRulesReadTaxLineAsTotal(): void
    {
        // Southlands slip, 2026-11-28: paper total 76.16 (68.00 + GST 3.40 + PST 4.76); the rules reader said 3.40.
        $f = $this->good(['subtotal' => 68.0, 'gst' => 3.40, 'pst' => 4.76, 'total' => 76.16, 'date' => '2025-04-09',
            'items' => [['name' => 'Crusher dust', 'quantity' => 1, 'line_total' => 66.0]]]);
        $c = ReceiptReadCrossCheck::check($f, ['total' => '3.40', 'date' => date('Y-m-d')]);
        $this->assertSame('ok', $c['arith']);
        $this->assertSame('differ', $c['rules_total']);
        $this->assertSame('rules read a tax line as total', $c['rules_kind']);
        $this->assertContains('date_differs', $c['flags']);
        $notes = ReceiptReadCrossCheck::notes($f, ['total' => '3.40', 'date' => date('Y-m-d')], $c);
        $this->assertSame(['Check the total. Penny read $76.16.', 'Check the date. Penny read 9 Apr 2025.'], $notes, 'the independent read disagrees: amber with the photo value only');
        $this->assertTrue(ReceiptReadCrossCheck::shouldEscalate($f, $c), 'the independent read disagrees: the stronger read breaks the tie');
    }

    public function testTotalThatIsATaxLineOrBelowALineEscalates(): void
    {
        $f = $this->good(['subtotal' => 3.40, 'gst' => 3.40, 'pst' => 0.0, 'total' => 3.40,
            'items' => [['name' => 'Crusher dust', 'quantity' => 1, 'line_total' => 66.0]]]);
        $c = ReceiptReadCrossCheck::check($f, []);
        $this->assertContains('total_is_tax_line', $c['flags']);
        $this->assertContains('total_below_line', $c['flags']);
        $this->assertTrue(ReceiptReadCrossCheck::shouldEscalate($f, $c));
        $g = $this->good(['subtotal' => null, 'gst' => 5.0, 'pst' => 7.0, 'total' => 8.0, 'items' => []]);
        $this->assertContains('total_below_tax', ReceiptReadCrossCheck::check($g, [])['flags']);
    }

    public function testItemsNotMatchingSubtotalOnlyFlagged(): void
    {
        $f = $this->good(['items' => [['name' => 'x', 'quantity' => 1, 'line_total' => 40.0]]]);
        $c = ReceiptReadCrossCheck::check($f, ['total' => '112.00', 'date' => $f['date']]);
        $this->assertContains('items_do_not_match_subtotal', $c['flags']);
        $this->assertFalse(ReceiptReadCrossCheck::shouldEscalate($f, $c));
        $this->assertSame([], ReceiptReadCrossCheck::notes($f, ['total' => '112.00', 'date' => $f['date']], $c));
    }

    public function testDisagreementKindsAreCounted(): void
    {
        $row = ['total' => '112.00', 'amount' => '100.00', 'expense_date' => date('Y-m-d'), 'live_read' => $this->good(), 'live_flags' => 'rules_total_differs,rules_kind:rules_read_a_tax_line_as_total'];
        $s = ReceiptParserScoreService::scoreLive([$row, $row]);
        $this->assertSame(['rules read a tax line as total' => 2], $s['disagreements']);
    }

    public function testPhotoSentToTheModelCarriesNoMetadata(): void
    {
        $im = imagecreatetruecolor(400, 600);
        imagefill($im, 0, 0, imagecolorallocate($im, 240, 238, 232));
        ob_start(); imagejpeg($im, null, 90); $jpeg = (string)ob_get_clean();
        $payload = "Exif\0\0SECRETGPS-49.2827N-123.1207W";
        $app1 = "\xFF\xE1" . pack('n', strlen($payload) + 2) . $payload;
        $withExif = substr($jpeg, 0, 2) . $app1 . substr($jpeg, 2);
        $path = sys_get_temp_dir() . '/rcpt-exif-' . bin2hex(random_bytes(4)) . '.jpg';
        file_put_contents($path, $withExif);
        $this->assertStringContainsString('SECRETGPS', (string)file_get_contents($path), 'fixture carries the marker');
        $block = ReceiptPhotoReader::cleanBlock($path);
        unlink($path);
        $this->assertNotNull($block);
        $this->assertStringNotContainsString('SECRETGPS', base64_decode($block['source']['data']));
        $this->assertNull(ReceiptPhotoReader::cleanBlock('/no/such/file.jpg'));
    }

    public function testEngineIsOnUnlessTheSettingSaysRules(): void
    {
        $this->assertSame('model', ReceiptPhotoReader::engine(null));
        $db = new PDO('sqlite::memory:');
        $this->assertSame('model', ReceiptPhotoReader::engine($db), 'no ops_settings table: on');
        $db->exec("CREATE TABLE ops_settings (setting_key TEXT, setting_value TEXT)");
        $this->assertSame('model', ReceiptPhotoReader::engine($db), 'unset: on');
        $db->exec("INSERT INTO ops_settings VALUES ('receipt_reader_engine', 'rules')");
        $this->assertSame('rules', ReceiptPhotoReader::engine($db), 'rules = the old reader only');
    }

    private function tallJpeg(int $w, int $h): string
    {
        $im = imagecreatetruecolor($w, $h);
        imagefill($im, 0, 0, imagecolorallocate($im, 240, 238, 232));
        $path = sys_get_temp_dir() . '/rcpt-tall-' . bin2hex(random_bytes(4)) . '.jpg';
        imagejpeg($im, $path, 85);
        return $path;
    }

    public function testModelSettingIsAnAllowlistWithSonnetDefault(): void
    {
        $db = new PDO('sqlite::memory:');
        $db->exec("CREATE TABLE ops_settings (setting_key TEXT, setting_value TEXT)");
        $this->assertSame('claude-sonnet-5-5', ReceiptPhotoReader::model($db));
        $db->exec("INSERT INTO ops_settings VALUES ('receipt_reader_model', 'claude-haiku-5-5')");
        $this->assertSame('claude-haiku-5-5', ReceiptPhotoReader::model($db));
        $db->exec("UPDATE ops_settings SET setting_value = 'gpt-nonsense' WHERE setting_key = 'receipt_reader_model'");
        $this->assertSame('claude-sonnet-5-5', ReceiptPhotoReader::model($db), 'not on the list: the default');
        $this->assertFalse(ReceiptPhotoReader::tilesEnabled($db));
        $db->exec("INSERT INTO ops_settings VALUES ('receipt_reader_tiles', '1')");
        $this->assertTrue(ReceiptPhotoReader::tilesEnabled($db));
        $this->assertSame(2000, ReceiptPhotoReader::CAP_DEFAULT);
    }

    public function testThinSlipsAreDetectedAndTiled(): void
    {
        $tall = $this->tallJpeg(700, 2600);
        $normal = $this->tallJpeg(1500, 2000);
        $this->assertTrue(ReceiptPhotoReader::isThin($tall));
        $this->assertFalse(ReceiptPhotoReader::isThin($normal));
        $this->assertFalse(ReceiptPhotoReader::isThin('/nope.jpg'));
        $tiles = ReceiptPhotoReader::tileBlocks($tall);
        $this->assertGreaterThanOrEqual(2, count($tiles));
        $this->assertLessThanOrEqual(3, count($tiles));
        foreach ($tiles as $t) {
            $sz = getimagesizefromstring(base64_decode($t['source']['data']));
            $this->assertSame(700, $sz[0], 'full width kept: not shrunk');
            $this->assertLessThanOrEqual(1568, max($sz[0], $sz[1]));
        }
        $this->assertSame([], ReceiptPhotoReader::tileBlocks($normal));
        unlink($tall); unlink($normal);
    }

    public function testThinSlipAlwaysGetsTheStrongestReadAndSendsTiles(): void
    {
        $tall = $this->tallJpeg(700, 2600);
        $seen = [];
        $r = ReceiptReadCrossCheck::readChecked($tall, null, ['total' => '112.00'], ['tiles' => true, 'transport' => function (array $b) use (&$seen) {
            $seen[] = [$b['model'], count($b['messages'][0]['content'])];
            return $this->reply($this->good());
        }]);
        unlink($tall);
        $this->assertSame('claude-sonnet-5-5', $seen[0][0]);
        $this->assertSame('claude-opus-5-5', $seen[1][0], 'thin slip: Opus even though the sums were fine');
        $this->assertGreaterThanOrEqual(4, $seen[0][1], 'whole photo + at least two tiles + the instruction');
        $this->assertTrue($r['escalated']);
        $this->assertSame('claude-sonnet-5-5', $r['model'], 'Opus read it too, but both agree with the old reader, so the first read stands');
    }

    public function testTilesCoverAVeryLongSlipEndToEnd(): void
    {
        $tall = $this->tallJpeg(500, 4000);   // 8:1: three 2x-width tiles would leave gaps
        $tiles = ReceiptPhotoReader::tileBlocks($tall);
        unlink($tall);
        $this->assertCount(3, $tiles);
        // each tile is at least a third of the length (with overlap), so the three together span the slip
        $first = getimagesizefromstring(base64_decode($tiles[0]['source']['data']));
        $this->assertGreaterThanOrEqual(1500, $first[1], 'a tile is about a third of 4000 px plus overlap, kept near full detail');
    }

    public function testWorseThinSlipSecondReadNeverDisplacesAGoodFirstRead(): void
    {
        $tall = $this->tallJpeg(700, 2600);
        $r = ReceiptReadCrossCheck::readChecked($tall, null, ['total' => '100.00'], ['transport' => function (array $b) {
            return $b['model'] === 'claude-opus-5-5'
                ? $this->reply($this->good(['subtotal' => null, 'gst' => 0.0, 'pst' => 0.0, 'total' => 10.0, 'items' => []]))
                : $this->reply($this->good(['subtotal' => 90.0, 'gst' => 5.0, 'pst' => 5.0, 'total' => 100.0, 'items' => []]));
        }]);
        unlink($tall);
        $this->assertTrue($r['escalated']);
        $this->assertSame(100.0, $r['fields']['total'], 'the untestable second read must not replace a validated first read');
        $this->assertSame('claude-sonnet-5-5', $r['model']);
    }

    public function testOneUnreadTaxMakesTheSumsUntestableAndEscalates(): void
    {
        $f = $this->good(['subtotal' => 100.0, 'gst' => 5.0, 'pst' => null, 'total' => 105.0, 'items' => []]);
        $c = ReceiptReadCrossCheck::check($f, []);
        $this->assertSame('untestable', $c['arith']);
        $this->assertContains('taxes_not_read', $c['flags']);
        $this->assertTrue(ReceiptReadCrossCheck::shouldEscalate($f, $c));
        $this->assertSame(['TAXES_NOT_READ', 'TOTAL_CHECK'], ReceiptCaptureService::readerFlagCodes(['reader_flags' => $c['flags']]), 'no independent total and the sums cannot be tested: not silent');
    }

    public function testThinSlipKeepsAFirstReadTheOldReaderBacks(): void
    {
        $tall = $this->tallJpeg(700, 2600);
        $first = $this->good(['subtotal' => 100.0, 'gst' => 5.0, 'pst' => 0.0, 'total' => 105.0, 'items' => []]);
        $second = $this->good(['subtotal' => 200.0, 'gst' => 10.0, 'pst' => 0.0, 'total' => 210.0, 'items' => []]);
        $r = ReceiptReadCrossCheck::readChecked($tall, null, ['total' => '105.00', 'date' => $first['date']], ['transport' => fn(array $b) => $this->reply($b['model'] === 'claude-opus-5-5' ? $second : $first)]);
        unlink($tall);
        $this->assertTrue($r['escalated']);
        $this->assertSame(105.0, $r['fields']['total'], 'first read and old reader agree: a contradicting second read does not replace it');
    }

    public function testNoOwnerFacingFlagTextNamesTheReadersOrAnEngine(): void
    {
        $texts = [];
        foreach (['TAXES_NOT_READ', 'TOTAL_CHECK', 'DATE_CHECK'] as $code) $texts[] = RiskExplainer::say($code, ['total' => '10.00', 'amount' => '10.00', 'gst_amount' => '0.00']);
        $cases = [
            [$this->good(['subtotal' => null, 'gst' => null, 'pst' => null, 'total' => 49.25, 'date' => '2025-04-13', 'items' => []]), ['total' => '3.40', 'date' => '2025-04-15']],
            [$this->good(['total' => null, 'date' => null, 'items' => []]), []],
            [$this->good(['subtotal' => 3.4, 'gst' => 3.4, 'pst' => 0.0, 'total' => 3.4]), ['total' => '76.16']],
        ];
        foreach ($cases as [$f, $rules]) {
            $texts = array_merge($texts, ReceiptReadCrossCheck::notes($f, $rules, ReceiptReadCrossCheck::check($f, $rules)));
        }
        $this->assertGreaterThanOrEqual(6, count($texts));
        foreach ($texts as $t) {
            $this->assertDoesNotMatchRegularExpression(self::BANNED, $t, 'owner-facing text must not mention readers or engines: ' . $t);
        }
    }

    public function testGuardFailureTextAndNoBriefLineForOwners(): void
    {
        $f = $this->good(['subtotal' => 3.40, 'gst' => 3.40, 'pst' => 0.0, 'total' => 3.40, 'items' => []]);
        $notes = ReceiptReadCrossCheck::notes($f, [], ReceiptReadCrossCheck::check($f, []));
        $this->assertSame('Check the total. Penny read $3.40, but it does not fit the other amounts on the receipt.', $notes[0]);
        $this->assertFalse(method_exists('PennyBriefAdapter', 'liveReaderLine'), 'no accuracy line in the owner-facing brief: it lives on the admin panel only');
    }

    /** Tim's tablet, 2026-11-28, the Southlands slip: paper total 49.25, paper date 15 Apr 2025. */
    public function testSouthlandsMedia24And25And26(): void
    {
        $rules = ['total' => '49.25', 'date' => '2025-04-15'];
        // media 24: the stronger read got the total and date; taxes unreadable. Total and date agree with the independent read: silent there.
        $m24 = $this->good(['subtotal' => null, 'gst' => null, 'pst' => null, 'total' => 49.25, 'date' => '2025-04-15', 'items' => []]);
        $n24 = ReceiptReadCrossCheck::notes($m24, $rules, ReceiptReadCrossCheck::check($m24, $rules));
        $this->assertSame(["Check the taxes. Penny couldn't read them from the photo."], $n24);
        // media 25: a tidy 44.00 + 2.20 + 3.08 = 49.28 that is NOT the printed total: amber on the total only
        $m25 = $this->good(['subtotal' => 44.0, 'gst' => 2.20, 'pst' => 3.08, 'total' => 49.28, 'date' => '2025-04-15', 'items' => []]);
        $c25 = ReceiptReadCrossCheck::check($m25, $rules);
        $this->assertSame('ok', $c25['arith'], 'the sums add up and that is not proof');
        $this->assertSame(['Check the total. Penny read $49.28.'], ReceiptReadCrossCheck::notes($m25, $rules, $c25));
        $this->assertSame(['total' => true, 'subtotal' => false, 'gst' => false, 'pst' => false, 'date' => false],
            ReceiptReadCrossCheck::fieldFlags(['total' => '49.28', 'subtotal' => '44.00', 'gst' => '2.20', 'pst' => '3.08'], $c25['flags']));
        $this->assertSame(['TOTAL_CHECK'], ReceiptCaptureService::readerFlagCodes(['reader_flags' => $c25['flags']]));
        $this->assertTrue(ReceiptReadCrossCheck::shouldEscalate($m25, $c25), 'a disagreement goes to the stronger read');
        // media 26: same, and the YEAR differs (2026 vs the printed 2025): amber on total and date
        $m26 = $m25; $m26['date'] = '2026-04-15';
        $c26 = ReceiptReadCrossCheck::check($m26, $rules);
        $this->assertSame(['Check the total. Penny read $49.28.', 'Check the date. Penny read 15 Apr 2026.'], ReceiptReadCrossCheck::notes($m26, $rules, $c26));
        $this->assertSame(['TOTAL_CHECK', 'DATE_CHECK'], ReceiptCaptureService::readerFlagCodes(['reader_flags' => $c26['flags']]));
    }

    public function testSilentOnlyWhenBothReadersAgree(): void
    {
        $f = $this->good(['subtotal' => 44.0, 'gst' => 2.20, 'pst' => 3.08, 'total' => 49.28, 'date' => '2025-04-15', 'items' => []]);
        $agree = ['total' => '49.28', 'date' => '2025-04-15'];
        $this->assertSame([], ReceiptReadCrossCheck::notes($f, $agree, ReceiptReadCrossCheck::check($f, $agree)));
        // the independent read found nothing: silent only if the photo's own sums add up
        $none = [];
        $this->assertSame([], ReceiptReadCrossCheck::notes($f, $none, ReceiptReadCrossCheck::check($f, $none)));
        $partial = $this->good(['subtotal' => 44.0, 'gst' => 2.20, 'pst' => null, 'total' => 49.28, 'items' => []]);
        $this->assertContains('Check the total. Penny read $49.28.', ReceiptReadCrossCheck::notes($partial, $none, ReceiptReadCrossCheck::check($partial, $none)));
    }

    public function testEscalationThatAgreesWithTheIndependentReadReplacesTheTidyWrongRead(): void
    {
        $rules = ['total' => '49.25', 'date' => '2025-04-15'];
        $r = ReceiptReadCrossCheck::readChecked('', null, $rules, ['block' => self::BLOCK, 'transport' => function (array $b) {
            return $b['model'] === 'claude-opus-5-5'
                ? $this->reply($this->good(['subtotal' => null, 'gst' => null, 'pst' => null, 'total' => 49.25, 'date' => '2025-04-15', 'items' => []]))
                : $this->reply($this->good(['subtotal' => 44.0, 'gst' => 2.20, 'pst' => 3.08, 'total' => 49.28, 'date' => '2026-04-15', 'items' => []]));
        }]);
        $this->assertTrue($r['escalated']);
        $this->assertSame(49.25, $r['fields']['total'], 'the stronger read matches the printed total and date');
        $this->assertSame('2025-04-15', $r['fields']['date']);
    }

    public function testMedia23PstFromTheOldParseIsRejectedAndOnlyPstIsFlagged(): void
    {
        // samtest media 23: photo read subtotal 44, GST 2.20, PST unread, total 49.25; the old parse had PST "49.28" (the total's number).
        $f = ReceiptPhotoReader::clean($this->good(['subtotal' => 44.0, 'gst' => 2.20, 'pst' => null, 'total' => 49.25, 'items' => []]));
        $rules = ['total' => '49.28', 'subtotal' => null, 'gst' => '2.20', 'pst' => '49.28', 'line_items' => []];
        $o = ReceiptPhotoReader::overlay($rules, $f, 'claude-opus-5-5');
        $this->assertNull($o['pst'], 'a PST of 49.28 on a 44.00 subtotal is implausible: left unread');
        $this->assertSame('2.20', $o['gst']);
        $eff = $f; $eff['pst'] = null;
        $c = ReceiptReadCrossCheck::check($eff, $rules);
        $this->assertContains('pst_not_read', $c['flags']);
        $this->assertNotContains('gst_not_read', $c['flags']);
        $this->assertSame(['Check the total. Penny read $49.25.', "Check the PST. Penny couldn't read it from the photo."], ReceiptReadCrossCheck::notes($eff, $rules, $c), 'the old parse said 49.28: the owner sees only the photo value');
        $ff = ReceiptReadCrossCheck::fieldFlags(['total' => '49.25', 'subtotal' => '44.00', 'gst' => '2.20', 'pst' => null], $c['flags']);
        $this->assertFalse($ff['gst']);
        $this->assertTrue($ff['pst']);
    }

    public function testRulesFillMustBePlausibleAndAddUp(): void
    {
        $f = ReceiptPhotoReader::clean($this->good(['subtotal' => null, 'gst' => null, 'pst' => null, 'total' => 112.0, 'items' => []]));
        $ok = ReceiptPhotoReader::overlay(['subtotal' => '100.00', 'gst' => '5.00', 'pst' => '7.00', 'line_items' => []], $f, 'm');
        $this->assertSame(['100.00', '5.00', '7.00'], [$ok['subtotal'], $ok['gst'], $ok['pst']], 'plausible and adds up: filled');
        $bad = ReceiptPhotoReader::overlay(['subtotal' => '100.00', 'gst' => '5.00', 'pst' => '9.00', 'line_items' => []], $f, 'm');
        $this->assertNull($bad['gst'], 'does not add up to the total: nothing from the old parse is kept');
        $this->assertNull($bad['pst']);
        $big = ReceiptPhotoReader::overlay(['subtotal' => null, 'gst' => '90.00', 'pst' => null, 'line_items' => []], $f, 'm');
        $this->assertNull($big['gst'], 'a tax over 15% of the total is never a tax');
        $this->assertNull(ReceiptPhotoReader::overlay(['subtotal' => '500.00', 'line_items' => []], $f, 'm')['subtotal'], 'a subtotal above the total is rejected');
    }

    public function testNoDerivedValuesAnywhere(): void
    {
        $this->assertFalse(method_exists('ReceiptReadCrossCheck', 'derivePst'), 'no derived or suggested amounts: only what the photo showed');
        $this->assertNotContains('TAXES_DERIVED', RiskExplainer::CODES);
        $this->assertSame([], ReceiptCaptureService::readerFlagCodes(['reader_flags' => ['pst_derived']]));
    }

    public function testOldParseSubtotalThatIsTheTotalsOwnNumberIsRejected(): void
    {
        $f = ReceiptPhotoReader::clean($this->good(['subtotal' => null, 'gst' => 2.20, 'pst' => null, 'total' => 49.25, 'items' => []]));
        $o = ReceiptPhotoReader::overlay(['subtotal' => '49.28', 'line_items' => []], $f, 'm');
        $this->assertNull($o['subtotal'], '49.28 + 2.20 cannot fit inside a 49.25 total');
    }

    public function testExactThreeCentGapIsNotFloatNoise(): void
    {
        $f = $this->good(['subtotal' => 44.0, 'gst' => 2.20, 'pst' => 3.08, 'total' => 49.31, 'items' => []]);   // exactly 3 cents off
        $this->assertSame('ok', ReceiptReadCrossCheck::check($f, [])['arith']);
        $g = $this->good(['subtotal' => 44.0, 'gst' => 2.20, 'pst' => 3.08, 'total' => 49.32, 'items' => []]);   // 4 cents off
        $this->assertSame('fail', ReceiptReadCrossCheck::check($g, [])['arith']);
    }

    public function testCapturePathKeepsUnreadTaxesNullAndNeverDerivesTheSubtotal(): void
    {
        $in = ReceiptCaptureService::buildInput(['parsed' => ['reader' => 'photo_model', 'total' => '49.25', 'gst' => '2.20', 'pst' => null, 'subtotal' => null, 'date' => '2025-04-13'],
            'suggestions' => [], 'media_id' => 1], ReceiptCaptureService::crewFields([]), null, '2026-11-28');
        $this->assertSame('2.20', $in['gst_amount']);
        $this->assertNull($in['pst_amount'], 'unread PST is NULL, not 0.00');
        $this->assertSame('49.25', $in['amount'], 'no subtotal read: not "49.25 minus GST"');
        // an old-style parse (no photo reader) keeps its behaviour
        $old = ReceiptCaptureService::buildInput(['parsed' => ['total' => '49.25', 'gst' => '2.20', 'pst' => null, 'subtotal' => null], 'suggestions' => [], 'media_id' => 1], ReceiptCaptureService::crewFields([]), null, '2026-11-28');
        $this->assertSame('0.00', $old['pst_amount']);
        $this->assertSame('47.05', $old['amount']);
    }

    public function testEveryPhotoGetsTwoReadsAndDifferencesAreAmberPerField(): void
    {
        // media 23 vs 25: PST unread vs 3.08; 25 vs 26: the date flips 2025 / 2026.
        $a = $this->good(['subtotal' => 44.0, 'gst' => 2.20, 'pst' => null, 'total' => 49.28, 'date' => '2025-04-15', 'items' => []]);
        $b = $this->good(['subtotal' => 44.0, 'gst' => 2.20, 'pst' => 3.08, 'total' => 49.28, 'date' => '2026-04-15', 'items' => []]);
        $this->assertSame(['pst', 'date'], ReceiptReadCrossCheck::readsDiffer($a, $b));
        $this->assertSame(['date'], ReceiptReadCrossCheck::readsDiffer($b, array_merge($b, ['date' => '2025-04-15'])));
        $this->assertSame([], ReceiptReadCrossCheck::readsDiffer(['pst' => null, 'vendor' => 'Southlands Supply'], ['pst' => null, 'vendor' => 'SOUTHLANDS']), 'both unread: no difference; names compared loosely');
        $this->assertSame(['vendor'], ReceiptReadCrossCheck::readsDiffer(['vendor' => 'Southlands'], ['vendor' => 'Acme Hardware']));
        $notes = ReceiptReadCrossCheck::differNotes($b, ['pst', 'date']);
        $this->assertSame(['Check the PST. Penny read $3.08.', 'Check the date. Penny read 15 Apr 2026.'], $notes);
        $this->assertSame([], ReceiptReadCrossCheck::differNotes(array_merge($b, ['pst' => null]), ['pst']), 'a field left unread already has its own line');
        $calls = [];
        $r = ReceiptReadCrossCheck::readChecked('', null, [], ['block' => self::BLOCK, 'transport' => function (array $bb) use (&$calls, $a, $b) {
            $calls[] = $bb['model'];
            return $this->reply($bb['model'] === 'claude-opus-5-5' ? $b : $a);
        }]);
        $this->assertSame(['claude-sonnet-5-5', 'claude-opus-5-5'], $calls, 'a second, stronger read on every photo');
        $this->assertSame(['pst', 'date'], $r['reads_differ']);
        $this->assertSame(ReceiptPhotoReader::clean($a), $r['both_reads']['first']);
        $this->assertSame(ReceiptPhotoReader::clean($b), $r['both_reads']['second']);
        $this->assertSame(['TAXES_NOT_READ'] , array_values(array_intersect(['TAXES_NOT_READ'], ReceiptCaptureService::readerFlagCodes(['reader_flags' => ['pst_not_read']]))));
        $this->assertSame(['AMOUNTS_CHECK', 'DATE_CHECK'], ReceiptCaptureService::readerFlagCodes(['reader_flags' => ['reads_differ:pst', 'reads_differ:date']]));
        $live = ReceiptParserScoreService::scoreLive([['total' => '49.25', 'amount' => '44.00', 'expense_date' => '2025-04-15', 'live_read' => $b, 'live_flags' => 'reads_differ:pst,reads_differ:date']]);
        $this->assertSame(['photo reads differ on pst' => 1, 'photo reads differ on date' => 1], $live['disagreements']);
    }

    public function testSwapNeverTradesARightTotalForARightDate(): void
    {
        // reviewer finding: first read has the right total and the wrong year; the stronger read has the right year and a wrong total.
        $rules = ['total' => '49.25', 'date' => '2025-04-15'];
        $first = $this->good(['subtotal' => 44.0, 'gst' => 2.20, 'pst' => 3.05, 'total' => 49.25, 'date' => '2026-04-15', 'items' => []]);
        $second = $this->good(['subtotal' => 44.0, 'gst' => 2.20, 'pst' => 3.08, 'total' => 49.28, 'date' => '2025-04-15', 'items' => []]);
        $r = ReceiptReadCrossCheck::readChecked('', null, $rules, ['block' => self::BLOCK, 'transport' => fn(array $b) => $this->reply($b['model'] === 'claude-opus-5-5' ? $second : $first)]);
        $this->assertSame(49.25, $r['fields']['total'], 'one point each: no strict improvement, the first read stays');
    }

    public function testMisreadVendorNameIsNotPassedToTheMatcherWhenTheTextDoesNotShowIt(): void
    {
        $f = ['vendor' => 'Southlands Supply', 'vendor_phone' => null, 'vendor_gst_number' => null];
        $this->assertStringContainsString('Southlands', ReceiptPhotoReader::identityText($f, "SOUTHLANDS SUPPLY LTD\n123 Main"));
        $this->assertSame('', ReceiptPhotoReader::identityText($f, "ACME HARDWARE\n123 Main"), 'a name the independent text does not show is dropped');
        $this->assertStringContainsString('Southlands', ReceiptPhotoReader::identityText($f, ''), 'no text to check against: the name stands alone');
    }

    public function testShortVendorNamesPassOnAWholeWordMatch(): void
    {
        $f = ['vendor' => 'IGA', 'vendor_phone' => null, 'vendor_gst_number' => null];
        $this->assertStringContainsString('IGA', ReceiptPhotoReader::identityText($f, "IGA MARKETPLACE\n123 Main"));
        $this->assertSame('', ReceiptPhotoReader::identityText($f, "LEGACY FOODS\n123 Main"), 'IGA inside another word is not a match');
    }

    /** The Shell fuel slip, Apr 17 2025: paper subtotal 114.29, "Fuel includes GST 5.0% $5.71", "Fuel includes PST 7.0% $0.00", total 120.00. */
    public function testShellIncludedGstSlipPromptAndZeroTaxText(): void
    {
        $p = ReceiptPhotoReader::systemPrompt();
        $this->assertStringContainsString('includes GST', $p);
        $this->assertStringContainsString('that line\'s amount IS the gst', $p);
        $this->assertStringContainsString('GST tax on $0.00', $p);
        $this->assertStringContainsString('use the "includes" line', $p);
        // what the live reads returned on the photo (media 29): the stronger read took the zero table rows as the tax
        $sonnet = ReceiptPhotoReader::clean($this->good(['subtotal' => 120.0, 'gst' => 5.71, 'pst' => 0.0, 'total' => 120.0, 'date' => '2025-04-17', 'items' => []]));
        $opus   = ReceiptPhotoReader::clean($this->good(['subtotal' => 120.0, 'gst' => 0.0, 'pst' => 0.0, 'total' => 120.0, 'date' => '2025-04-17', 'items' => []]));
        $differ = ReceiptReadCrossCheck::readsDiffer($sonnet, $opus);
        $this->assertSame(['gst'], $differ);
        $this->assertSame(['Check the GST. Penny read $0.00, but this receipt mentions GST.'], ReceiptReadCrossCheck::differNotes($opus, $differ, [], ['gst']));
        $this->assertSame(['Check the GST. Penny read $0.00.'], ReceiptReadCrossCheck::differNotes($opus, $differ, [], []), 'no sign of GST on the receipt: just the value');
        // the right read (subtotal 114.29 + GST 5.71 + PST 0.00 = 120.00) is silent against an agreeing independent read
        $right = ReceiptPhotoReader::clean($this->good(['subtotal' => 114.29, 'gst' => 5.71, 'pst' => 0.0, 'total' => 120.0, 'date' => '2025-04-17', 'items' => []]));
        $rules = ['total' => '120.00', 'date' => '2025-04-17'];
        $this->assertSame('ok', ReceiptReadCrossCheck::check($right, $rules)['arith']);
        $this->assertSame([], ReceiptReadCrossCheck::notes($right, $rules, ReceiptReadCrossCheck::check($right, $rules)));
    }

    public function testTaxMentionsNeedAnAmountNotARegistrationNumber(): void
    {
        require_once dirname(__DIR__, 3) . '/app/Modules/Expenses/Services/ReceiptIntakeService.php';
        $svc = (new ReflectionClass('ReceiptIntakeService'))->newInstanceWithoutConstructor();
        $m = new ReflectionMethod($svc, 'taxMentions'); $m->setAccessible(true);
        $this->assertSame(['gst'], $m->invoke($svc, "Fuel includes GST 5.0% $5.71\nTOTAL 120.00", []));
        $this->assertSame([], $m->invoke($svc, "GST# 123456789 RT0001\nGST/HST Reg 12345 6789", []), 'a registration number is not a tax amount');
        $this->assertSame(['pst'], $m->invoke($svc, "x", ['both_reads' => ['first' => ['pst' => 3.08], 'second' => ['pst' => null]]]), 'another read found an amount');
    }
}
