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

    // ── The quote editor (quote workflow screen in edit mode): lines posted as JSON ──

    private static function line(array $over = []): array
    {
        return $over + ['service_type' => 'Lawn Cut', 'description' => '', 'quantity' => 26, 'unit_price' => 80, 'line_total' => 2080];
    }

    public function test_editor_lines_pass_when_each_has_a_name_and_numbers(): void
    {
        $this->assertNull(QuoteService::checkLines([self::line(), self::line(['service_type' => 'Aeration', 'quantity' => 1, 'unit_price' => 265, 'line_total' => 265])]));
    }

    public function test_editor_needs_at_least_one_line(): void
    {
        $this->assertSame('Please add at least one service.', QuoteService::checkLines([]));
    }

    public function test_editor_names_the_line_that_is_wrong(): void
    {
        $this->assertSame('Give service 2 a name.', QuoteService::checkLines([self::line(), self::line(['service_type' => '  '])]));
        $this->assertStringContainsString('Quantity for "Lawn Cut"', (string)QuoteService::checkLines([self::line(['quantity' => 0])]));
        $this->assertStringContainsString('Price for "Lawn Cut" must be a number', (string)QuoteService::checkLines([self::line(['unit_price' => 'abc'])]));
        $this->assertStringContainsString('Total for "Lawn Cut"', (string)QuoteService::checkLines([self::line(['line_total' => null])]));
        $this->assertStringContainsString('not valid', (string)QuoteService::checkLines(['nonsense']));
    }

    public function test_editor_keeps_a_rule_priced_total_that_is_not_quantity_times_price(): void
    {
        // A line priced by a rule (minimum visit, included units) is accepted as posted.
        $this->assertNull(QuoteService::checkLines([self::line(['quantity' => 1, 'unit_price' => 40, 'line_total' => 95])]));
    }

    public function test_saved_row_values_cover_the_pricing_columns_but_never_the_clients_choices(): void
    {
        $v = QuoteService::lineRowValues([
            'service_type' => '  Lawn Cut ', 'quantity' => '26', 'unit_price' => '80', 'line_total' => '2080',
            'client_locked' => 1, 'client_declined' => 1,         // posted by a browser: must be ignored
            'is_optional' => true, 'section_name' => '  ', 'pricing_snapshot' => '{"rule":1}',
        ], 4);
        $this->assertCount(19, $v, 'the pricing columns only: no client_locked / client_declined');
        $this->assertSame('Lawn Cut', $v[3]);
        $this->assertSame(26.0, $v[5]);
        $this->assertSame('each', $v[6], 'unit type defaults');
        $this->assertSame(2080.0, $v[8], 'the posted total is kept (rule-priced lines differ from qty x price)');
        $this->assertSame(4, $v[9], 'sort order is the position');
        $this->assertSame(1, $v[10]);
        $this->assertNull($v[18], 'a blank section is stored as NULL');
        $this->assertSame('{"rule":1}', $v[15]);
        $this->assertNotContains(true, $v, 'booleans from the form are stored as integers');
    }

    public function test_editor_accepts_a_negative_bundle_discount_line(): void
    {
        // Bundles add a "Bundle Discount" line with a negative price (QuoteCalculator); editing such a quote must work.
        $this->assertNull(QuoteService::checkLines([
            self::line(),
            self::line(['service_type' => 'Bundle Discount (Spring)', 'quantity' => 1, 'unit_price' => -50, 'line_total' => -50]),
        ]));
    }

    public function test_editor_ids_must_be_whole_numbers_and_appear_once(): void
    {
        $this->assertNull(QuoteService::checkLines([self::line(['id' => 5]), self::line(['id' => '6']), self::line(['id' => 0]), self::line()]));
        $this->assertSame('Service 1 is not valid. Reload the page and try again.', QuoteService::checkLines([self::line(['id' => '12abc'])]));
        $this->assertSame('Service 1 is not valid. Reload the page and try again.', QuoteService::checkLines([self::line(['id' => 1.5])]));
        $this->assertSame('A service appears twice. Reload the page and try again.', QuoteService::checkLines([self::line(['id' => 5]), self::line(['id' => '5'])]));
    }

    public function test_a_quote_made_another_way_gets_a_quoted_request_that_is_not_a_new_lead(): void
    {
        $row = QuoteService::requestRowForQuote(
            ['id' => 131, 'property_id' => 77, 'contact_id' => 5, 'company_id' => 9, 'created_at' => '2026-12-03 12:03:38'],
            42
        );
        $this->assertSame(131, $row['quote_id']);
        $this->assertSame('quoted', $row['status'], 'must not appear as a new or reviewing request');
        $this->assertSame('crm-edit', $row['source'], 'distinguishable from website and direct requests');
        $this->assertSame(5, $row['contact_id'], "the quote's own contact wins");
        $this->assertSame(77, $row['property_id']);
        $this->assertSame(9, $row['company_id']);
        $this->assertSame('2026-12-03 12:03:38', $row['converted_at']);
    }

    public function test_request_for_a_quote_without_a_contact_uses_the_properties_site_contact(): void
    {
        $row = QuoteService::requestRowForQuote(['id' => 1, 'property_id' => 2, 'contact_id' => null, 'company_id' => null], 42);
        $this->assertSame(42, $row['contact_id']);
        $this->assertNull($row['company_id']);

        $none = QuoteService::requestRowForQuote(['id' => 1, 'property_id' => 2], null);
        $this->assertNull($none['contact_id']);
    }

    public function test_editor_refuses_a_too_long_name_or_description(): void
    {
        $this->assertStringContainsString('too long', (string)QuoteService::checkLines([self::line(['service_type' => str_repeat('a', 256)])]));
        $this->assertStringContainsString('too long', (string)QuoteService::checkLines([self::line(['description' => str_repeat('a', 5001)])]));
    }

    public function test_client_notes_are_trimmed_and_line_endings_unified(): void
    {
        $r = QuoteService::clientNotesValue("  Gate code 1234\r\nDogs in yard  ");
        $this->assertNull($r['error']);
        $this->assertSame("Gate code 1234\nDogs in yard", $r['value']);
    }

    public function test_blank_client_notes_clear_the_field(): void
    {
        $r = QuoteService::clientNotesValue("   \n ");
        $this->assertNull($r['error']);
        $this->assertSame('', $r['value']);
    }

    public function test_client_notes_over_5000_characters_are_refused(): void
    {
        $r = QuoteService::clientNotesValue(str_repeat('a', 5001));
        $this->assertNotNull($r['error']);
        $this->assertNull($r['value']);
        $this->assertNull(QuoteService::clientNotesValue(str_repeat('a', 5000))['error']);
    }
}
