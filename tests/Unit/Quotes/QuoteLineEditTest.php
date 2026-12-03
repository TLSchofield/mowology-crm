<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** Edit one service in place on the quote view: which quotes allow it, and what a saved line must look like. */
class QuoteLineEditTest extends TestCase
{
    public function test_open_quotes_allow_line_edits(): void
    {
        foreach (['draft', 'sent', 'viewed'] as $s) {
            $this->assertTrue(QuoteService::canEditLines($s, false), $s);
        }
    }

    public function test_accepted_declined_and_expired_quotes_lock_their_services(): void
    {
        foreach (['accepted', 'declined', 'expired', ''] as $s) {
            $this->assertFalse(QuoteService::canEditLines($s, false), "status '$s' must be locked");
        }
    }

    public function test_signed_contract_is_locked_even_while_open(): void
    {
        $this->assertFalse(QuoteService::canEditLines('draft', true));
        $this->assertFalse(QuoteService::canEditLines('sent', true));
    }

    public function test_valid_line_gets_total_of_quantity_times_price(): void
    {
        $r = QuoteService::lineEditFields([
            'service_type' => '  Weekly mowing  ',
            'description'  => 'Front and back',
            'quantity'     => '3',
            'unit_price'   => '45.5',
        ]);
        $this->assertNull($r['error']);
        $this->assertSame('Weekly mowing', $r['fields']['service_type']);
        $this->assertSame('Front and back', $r['fields']['description']);
        $this->assertSame(3.0, $r['fields']['quantity']);
        $this->assertSame(45.5, $r['fields']['unit_price']);
        $this->assertSame(136.5, $r['fields']['line_total']);
    }

    public function test_total_rounds_to_cents(): void
    {
        $r = QuoteService::lineEditFields(['service_type' => 'Mulch', 'quantity' => '1.333', 'unit_price' => '10']);
        $this->assertNull($r['error']);
        $this->assertSame(13.3, $r['fields']['line_total']);
    }

    public function test_blank_name_is_refused(): void
    {
        $r = QuoteService::lineEditFields(['service_type' => '   ', 'quantity' => '1', 'unit_price' => '1']);
        $this->assertNotNull($r['error']);
        $this->assertNull($r['fields']);
    }

    public function test_quantity_must_be_above_zero(): void
    {
        foreach (['0', '-2', 'abc', ''] as $q) {
            $r = QuoteService::lineEditFields(['service_type' => 'X', 'quantity' => $q, 'unit_price' => '5']);
            $this->assertNotNull($r['error'], "quantity '$q' must be refused");
        }
    }

    public function test_quantity_that_rounds_to_zero_is_refused(): void
    {
        $r = QuoteService::lineEditFields(['service_type' => 'X', 'quantity' => '0.001', 'unit_price' => '50']);
        $this->assertNotNull($r['error']);
        $this->assertNull($r['fields']);
    }

    public function test_price_may_be_zero_but_not_negative(): void
    {
        $zero = QuoteService::lineEditFields(['service_type' => 'Included', 'quantity' => '1', 'unit_price' => '0']);
        $this->assertNull($zero['error']);
        $this->assertSame(0.0, $zero['fields']['line_total']);

        $neg = QuoteService::lineEditFields(['service_type' => 'X', 'quantity' => '1', 'unit_price' => '-1']);
        $this->assertNotNull($neg['error']);
    }
}
