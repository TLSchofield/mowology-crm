<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 3) . '/app/Services/Receipts/ReceiptParser.php';

/** An amount with a thousands comma is the amount, not its first three digits (invoice 1881, expense 617, 2026-12-01). */
final class ReceiptParserThousandsTest extends TestCase
{
    private const INVOICE = "Fern Tree Gardens\n756 E 11TH AVE\nVancouver BC V5T 2E5\nGST/HST Registration No.: 797745494RT0001\nINVOICE\nBILL TO\nMowology\nINVOICE 1881\nDATE 29/11/2026\nTERMS Due on receipt\nDUE DATE 29/11/2026\nDATE ACTIVITY QTY RATE AMOUNT\n19/11/2026 Gardening Services 1,547.00\n SUBTOTAL 1,547.00\nGST @ 5% 77.35\nTOTAL 1,624.35\nBALANCE DUE \$1,624.35\nThank you for your business!\nPage 1 of 1";

    public function testAThousandsCommaTotalIsTheWholeAmount(): void
    {
        $p = parseReceiptText(self::INVOICE);
        $this->assertSame('1624.35', $p['total']);
        $this->assertSame('77.35', $p['gst']);
        $this->assertSame('1547.00', $p['subtotal']);
        $this->assertArrayNotHasKey('amounts_repaired', $p);
    }

    public function testStripOnlyRemovesRealThousandsCommas(): void
    {
        $this->assertSame('TOTAL 1624.35', stripThousandsSeparators('TOTAL 1,624.35'));
        $this->assertSame('999999.99', stripThousandsSeparators('999,999.99'));
        $this->assertSame('TOTAL $1,234,567.89', stripThousandsSeparators('TOTAL $1,234,567.89'), 'seven digits: left as printed, never cut to six');
        $this->assertSame('TOTAL 1,62', stripThousandsSeparators('TOTAL 1,62'), 'a decimal comma stays');
        $this->assertSame('1,000 units', stripThousandsSeparators('1,000 units'), 'no cents: not an amount');
        $this->assertSame('postal 1,234,5678.90x', stripThousandsSeparators('postal 1,234,5678.90x'), 'groups must be exactly three');
        $this->assertSame('ref 9.1,624.35', stripThousandsSeparators('ref 9.1,624.35'), 'a number already inside another is not touched');
    }

    public function testAnOrdinaryReceiptIsUnchanged(): void
    {
        $p = parseReceiptText("HOME DEPOT\nDate: 2026-11-20\nSUBTOTAL 61.20\nGST 3.06\nTOTAL 64.26\n");
        $this->assertSame('64.26', $p['total']);
    }
}
