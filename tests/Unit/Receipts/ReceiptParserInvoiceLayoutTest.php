<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 3) . '/app/Services/Receipts/ReceiptParser.php';

/** Accounting-software invoice layout: activity table, invoice number, terms, due date. Invented names. */
final class ReceiptParserInvoiceLayoutTest extends TestCase
{
    private function invoice(string $table, string $subtotal = '1,547.00', string $total = '1,624.35'): string
    {
        return "Acme Gardens\n1 Example St\nVancouver BC V0V 0V0\n7780000000\nowner@acme.example\n"
            . "GST/HST Registration No.: 000000000RT0001\nINVOICE\nBILL TO\nSample Client\n10 Demo Ave\n"
            . "INVOICE 1881\nDATE 29/11/2026\nTERMS Due on receipt\nDUE DATE 29/11/2026\n"
            . "DATE ACTIVITY QTY RATE AMOUNT\n" . $table
            . " SUBTOTAL $subtotal\nGST @ 5% 77.35\nTOTAL $total\nBALANCE DUE \$$total\nThank you for your business!\nPage 1 of 1";
    }

    public function testFullExample(): void
    {
        $r = parseReceiptText($this->invoice("19/11/2026 Gardening Services 1,547.00\n"));
        $this->assertSame('1624.35', $r['total']);
        $this->assertSame('1881', $r['invoice_number']);
        $this->assertSame('Due on receipt', $r['terms']);
        $this->assertSame('2026-11-29', $r['due_date']);
        $this->assertCount(1, $r['line_items']);
        $it = $r['line_items'][0];
        $this->assertSame('Gardening Services', $it['name']);
        $this->assertEquals(1, $it['quantity']);
        $this->assertEquals(1547.00, $it['unit_price']);
        $this->assertEquals(1547.00, (float)$it['line_total']);
        $this->assertSame('2026-11-19', $it['date']);
        $this->assertSame('match', $r['line_items_quality']);
    }

    public function testTwoRowsAndContinuation(): void
    {
        $r = parseReceiptText($this->invoice("19/11/2026 Pruning 1,000.00\n(front beds)\n20/11/2026 Cleanup 547.00\n"));
        $this->assertCount(2, $r['line_items']);
        $this->assertSame('Pruning (front beds)', $r['line_items'][0]['name']);
        $this->assertSame('2026-11-20', $r['line_items'][1]['date']);
        $this->assertSame('match', $r['line_items_quality']);
    }

    public function testQtyAndRate(): void
    {
        $r = parseReceiptText($this->invoice("19/11/2026 Mulch 2 400.00 800.00\n20/11/2026 Labour 7.5 99.6 747.00\n"));
        $this->assertCount(2, $r['line_items']);
        $this->assertEquals(2, $r['line_items'][0]['quantity']);
        $this->assertEquals(400.00, $r['line_items'][0]['unit_price']);
        $this->assertSame('800.00', $r['line_items'][0]['line_total']);
    }

    public function testThousandsCommaInTable(): void
    {
        $r = parseReceiptText($this->invoice("19/11/2026 Install 1 1,200.00 1,200.00\n20/11/2026 Soil 347.00\n"));
        $this->assertCount(2, $r['line_items']);
        $this->assertSame('1200.00', $r['line_items'][0]['line_total']);
        $this->assertSame('match', $r['line_items_quality']);
    }

    public function testItemsThatDoNotAddUpAreNotAdopted(): void
    {
        $r = parseReceiptText($this->invoice("19/11/2026 Gardening Services 1,000.00\n"));
        $this->assertSame([], $r['line_items']);
    }

    public function testBareInvoiceWordAndVariants(): void
    {
        $this->assertNull(extractInvoiceNumber(['INVOICE', 'DATE 29/11/2026']));
        $this->assertSame('1881', extractInvoiceNumber(['Invoice #1881']));
        $this->assertSame('A-77', extractInvoiceNumber(['INVOICE NO. A-77']));
        $this->assertSame('Net 30', extractInvoiceTerms(['INVOICE', 'Net 30']));
    }

    public function testOrdinaryTillReceiptUnchanged(): void
    {
        $r = parseReceiptText("HARDWARE STORE\n2026-11-02 14:31\nGLOVES 12.00\nTWINE 8.00\nSUBTOTAL 20.00\nGST 1.00\nTOTAL 21.00\nVISA 21.00");
        $this->assertNull($r['invoice_number']);
        $this->assertNull($r['terms']);
        $this->assertNull($r['due_date']);
        $this->assertSame('21.00', $r['total']);
        $this->assertSame('1.00', $r['gst']);
        $this->assertSame('2026-11-02', $r['date']);
        foreach ($r['line_items'] as $it) {
            $this->assertNotSame('invoice_activity', $it['name_source'] ?? '');
        }
    }

    public function testTermsNeedInvoiceStructure(): void
    {
        $r = parseReceiptText("ACME GAS\nDue on receipt\nFuel 50.00\nTOTAL 50.00");
        $this->assertNull($r['terms']);
        $this->assertNull(extractInvoiceTerms(['BANK', 'Net 30']));
        $this->assertSame('Net 30', extractInvoiceTerms(['TERMS Net 30']));
        $this->assertSame('Net 30', extractInvoiceTerms(['INVOICE', 'Net 30']));
    }

    public function testBalanceForwardRowsAreNotItems(): void
    {
        $r = parseReceiptText("ACME SERVICES\nINVOICE 42\nDATE ACTIVITY QTY RATE AMOUNT\n11/01/2026 Balance forward 75.00\n11/02/2026 Repair 25.00\nTOTAL 100.00");
        $this->assertSame([], $r['line_items']);
        $rows = extractInvoiceActivityItems(['DATE ACTIVITY QTY RATE AMOUNT', '11/01/2026 Payment received 75.00', 'thanks', '11/02/2026 Repair 25.00']);
        $this->assertCount(1, $rows);
        $this->assertSame('Repair', $rows[0]['name']);
    }

    public function testDecimalEndingDescriptionKeepsWholeText(): void
    {
        $rows = extractInvoiceActivityItems(['DATE ACTIVITY QTY RATE AMOUNT', '11/01/2026 Treatment area 1.25 100.00']);
        $this->assertSame('Treatment area 1.25', $rows[0]['name']);
        $rows = extractInvoiceActivityItems(['DATE ACTIVITY QTY AMOUNT', '11/01/2026 Mulch 2 400.00 800.00']);
        $this->assertCount(1, $rows);
        $this->assertSame('Mulch 2 400.00', $rows[0]['name']);
    }

    public function testTermsMustBeKnownPhraseWithInvoiceEvidence(): void
    {
        $this->assertNull(parseReceiptText("ACME\nITEM 5.00\nTERMS AND CONDITIONS APPLY\nTOTAL 5.00")['terms']);
        $this->assertSame('Net 30', extractInvoiceTerms(['TERMS: Net 30']));
        $hydro = parseReceiptText("HYDRO\nDESCRIPTION QTY AMOUNT\nPower 1 40.00\nNet 30\nTOTAL 40.00");
        $this->assertNull($hydro['terms']);
        $this->assertNull(extractInvoiceTerms(['DESCRIPTION QTY RATE AMOUNT', 'Net 30']));
        $this->assertNull(extractInvoiceTerms(['DATE ACTIVITY QTY RATE AMOUNT', 'Net 30']));
    }

    public function testTaxLikeRowsAreNotItems(): void
    {
        $rows = extractInvoiceActivityItems(['DATE ACTIVITY QTY RATE AMOUNT', '11/01/2026 Repair 25.00', '11/01/2026 Carbon Tax 5.00',
            '11/01/2026 Fuel surcharge 2.00', '11/01/2026 Environmental fee 1.00', '11/01/2026 Bottle deposit 0.10']);
        $this->assertCount(1, $rows);
        $this->assertCount(1, dropTaxLineItems([['name' => 'Carbon Tax', 'line_total' => '5.00'], ['name' => 'Taxidermy', 'line_total' => '9.00']]));
    }

    public function testRateHeaderIsNotTermsEvidence(): void
    {
        $this->assertNull(extractInvoiceTerms(['DATE ACTIVITY RATE AMOUNT', 'Net 30']));
    }

    public function testPhoneNumberIsNotAnAmount(): void
    {
        $rows = extractInvoiceActivityItems(['DATE ACTIVITY QTY AMOUNT', '11/01/2026 Call 604.555.1212', '11/02/2026 Repair 25.00']);
        $this->assertCount(1, $rows);
        $this->assertSame('Repair', $rows[0]['name']);
    }

    public function testRoundedUnitPriceWithinTolerance(): void
    {
        $rows = extractInvoiceActivityItems(['DATE ACTIVITY QTY RATE AMOUNT', '11/01/2026 2 Man Crew 6 16.67 100.00']);
        $this->assertSame('2 Man Crew', $rows[0]['name']);
        $this->assertEquals(6, $rows[0]['quantity']);
        $this->assertEquals(16.67, $rows[0]['unit_price']);
        $this->assertSame('100.00', $rows[0]['line_total']);
        $this->assertSame([], extractInvoiceActivityItems(['DATE ACTIVITY QTY RATE AMOUNT', '11/01/2026 Crew 6 16.67 120.00']));
    }
}
