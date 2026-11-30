<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** Default invoice wording (approved 2026-11-30) and the hints that help an owner raise the bar. */
class InvoiceWordingTest extends TestCase
{
    public function testDefaultsWithEtransferPhoneAndEmail(): void
    {
        $d = InvoiceWording::defaults(['company_phone' => '778 316 6065', 'company_email' => 'hi@x.ca', 'etransfer_email' => 'pay@x.ca']);
        $this->assertSame('Your invoice is below. Thank you for your business.', $d['invoice_message_header']);
        $this->assertSame('Pay by Interac e-Transfer to pay@x.ca. Put the invoice number in the message.', $d['invoice_payment_instructions']);
        $this->assertSame("Payment is due on the date shown. If that date won't work, tell us before it passes.", $d['invoice_terms_text']);
        $this->assertSame('Questions about this invoice? Call 778 316 6065 or email hi@x.ca.', $d['invoice_footer_text']);
    }

    public function testNoEtransferFallsBackToCallThenReply(): void
    {
        $call = InvoiceWording::defaults(['company_phone' => '778 316 6065']);
        $this->assertSame('Call 778 316 6065 and we will arrange payment.', $call['invoice_payment_instructions']);
        $this->assertSame('Questions about this invoice? Call 778 316 6065.', $call['invoice_footer_text']);
        $none = InvoiceWording::defaults([]);
        $this->assertSame('Reply to the email this came with and we will arrange payment.', $none['invoice_payment_instructions']);
        $this->assertSame('Questions about this invoice? Reply to the email it came with.', $none['invoice_footer_text']);
        $bad = InvoiceWording::defaults(['company_phone' => '1', 'etransfer_email' => 'not an email']);
        $this->assertStringStartsWith('Call 1', $bad['invoice_payment_instructions']);
    }

    public function testDefaultsFollowTheRules(): void
    {
        $d = InvoiceWording::defaults(['company_phone' => '778 316 6065', 'company_email' => 'hi@x.ca', 'etransfer_email' => 'pay@x.ca']);
        foreach ($d as $text) {
            $this->assertStringNotContainsString('!', $text);
            $this->assertDoesNotMatchRegularExpression('#https?://|www\.#i', $text);
            $this->assertStringNotContainsStringIgnoringCase('card', $text);
            $this->assertStringNotContainsStringIgnoringCase('please', $text);
            $this->assertLessThanOrEqual(25, str_word_count($text));
        }
    }

    public function testHints(): void
    {
        $this->assertContains('Tell customers how to pay. It saves them a call.', InvoiceWording::hints('invoice_payment_instructions', '', ['company_phone' => '1']));
        $this->assertNotContains('Tell customers how to pay. It saves them a call.', InvoiceWording::hints('invoice_payment_instructions', 'Pay by e-Transfer to a@b.ca', []));
        $this->assertContains('Add a phone number or email so customers can reach you.', InvoiceWording::hints('invoice_footer_text', 'Thanks', []));
        $this->assertContains('Keep this short. Customers look for the amount and due date first.', InvoiceWording::hints('invoice_terms_text', str_repeat('word ', 70)));
        $this->assertContains('Plain wording reads as more professional.', InvoiceWording::hints('invoice_message_header', 'THANK YOU!'));
        $this->assertContains('Add your GST number. Business customers need it to claim GST back.', InvoiceWording::hints('gst_registration', '', ['charges_gst' => true]));
        $this->assertSame([], InvoiceWording::hints('gst_registration', '123456789RT0001', ['charges_gst' => true]));
    }

    public function testFillEmptyNeverOverwritesOwnWords(): void
    {
        $db = new PDO('sqlite::memory:');
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $db->exec("CREATE TABLE ops_settings (setting_key TEXT, setting_value TEXT, description TEXT)");
        $db->exec("CREATE TABLE business_settings (id INTEGER PRIMARY KEY, company_phone TEXT, company_email TEXT,
            invoice_message_header TEXT, invoice_payment_instructions TEXT, invoice_terms_text TEXT, invoice_footer_text TEXT)");
        $db->exec("INSERT INTO business_settings (id, company_phone, company_email, invoice_message_header, invoice_payment_instructions)
            VALUES (1, '778 316 6065', 'hi@x.ca', 'My own thanks', NULL)");
        $written = InvoiceWording::fillEmpty($db);
        $row = $db->query('SELECT * FROM business_settings')->fetch(PDO::FETCH_ASSOC);
        $this->assertSame('My own thanks', $row['invoice_message_header']);
        $this->assertNotContains('invoice_message_header', $written);
        $this->assertSame('Call 778 316 6065 and we will arrange payment.', $row['invoice_payment_instructions']);
        $this->assertSame([], InvoiceWording::fillEmpty($db));   // second run writes nothing
    }
}
