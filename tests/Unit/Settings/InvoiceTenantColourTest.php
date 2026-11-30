<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** The invoice's amount-due panel follows the business's own colour; the original business keeps the Ittai navy. */
class InvoiceTenantColourTest extends TestCase
{
    private function render(array $brand, string $status): string
    {
        $root = dirname(__DIR__, 3);
        $business = ['company_name' => 'Co', 'company_phone' => '1', 'company_email' => 'a@b.ca', 'company_website' => 'b.ca',
            'company_address' => 'x', 'company_tagline' => '', 'gst_registration' => '', 'invoice_message_header' => '',
            'invoice_payment_instructions' => 'e-Transfer', 'invoice_terms_text' => '', 'invoice_footer_text' => ''];
        $paid = $status === 'paid';
        $invoice = ['invoice_number' => 'INV-1', 'status' => $status, 'issue_date' => '2026-11-30', 'due_date' => '2026-12-14',
            'company_name' => 'Strata', 'billing_entity_name' => '', 'bill_to_name' => '', 'contact_first' => '', 'contact_last' => '',
            'contact_phone' => '', 'billing_phone' => '', 'billing_address' => '1 St', 'billing_city' => 'V', 'billing_province' => 'BC',
            'billing_postal_code' => 'V5K', 'property_name' => '', 'property_address' => '', 'property_city' => '', 'job_title' => '',
            'plan_number' => '', 'notes' => '', 'payment_terms' => 'Net 14', 'payment_date' => $paid ? '2026-12-01' : '',
            'payment_method' => $paid ? 'e-Transfer' : '', 'payment_reference' => '', 'subtotal' => 520, 'tax_rate' => .05,
            'tax_amount' => 26, 'total' => 546, 'amount_paid' => $paid ? 546 : 0, 'balance_due' => $paid ? 0 : 546];
        $lineItems = [['description' => 'Lawn', 'service_date' => '2026-11-30', 'plan_title' => '', 'quantity' => 1, 'unit_price' => 520, 'line_total' => 520]];
        $projectRoot = $root . '/public';
        $prev = error_reporting(0);
        ob_start();
        include $root . '/public/crm/templates/pdf/invoice.php';
        $html = (string)ob_get_clean();
        error_reporting($prev);
        return preg_replace('#<style>.*?</style>#s', '', $html);
    }

    public function testOriginalBusinessKeepsNavyPanel(): void
    {
        $b = TenantBrand::resolve([], true, '/nonexistent');
        $this->assertStringContainsString('background:#233A5E', $this->render($b, 'sent'));
    }

    public function testTenantPanelAndLabelsFollowItsColour(): void
    {
        $b = TenantBrand::resolve(['brand_color_primary' => '#7A2E8E'], false, '/nonexistent');
        $this->assertTrue($b['custom']);
        foreach (['sent', 'overdue', 'paid'] as $st) {
            $html = $this->render($b, $st);
            $this->assertStringNotContainsString('233A5E', $html, $st);
            $this->assertStringContainsString(strtoupper($b['primary']), strtoupper($html), $st);
        }
    }
}
