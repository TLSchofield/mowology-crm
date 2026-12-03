<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** The cover page in front of a client's quotes: which quote and notes each property gets, and what the form can change. */
class QuoteCoverServiceTest extends TestCase
{
    private function props(): array
    {
        return [
            ['id' => 1, 'property_name' => 'CHURCH', 'address' => '2205 West 45th Avenue'],
            ['id' => 2, 'property_name' => '', 'address' => '2267 West 45th Avenue'],
            ['id' => 3, 'property_name' => 'x', 'address' => '2279 West 45th Avenue'],
        ];
    }

    public function test_each_property_gets_its_newest_open_quote(): void
    {
        $quotes = [ // newest first
            ['id' => 9, 'property_id' => 2, 'quote_number' => 'Q9', 'title' => 'New', 'amount' => '1202.25', 'notes_customer' => " Gate code 1 \n"],
            ['id' => 5, 'property_id' => 2, 'quote_number' => 'Q5', 'title' => 'Old', 'amount' => '2184', 'notes_customer' => 'old'],
            ['id' => 4, 'property_id' => 1, 'quote_number' => 'Q4', 'title' => '', 'amount' => '4095', 'notes_customer' => ''],
        ];
        $s = QuoteCoverService::buildSections($this->props(), $quotes);
        $this->assertSame('CHURCH - 2205 West 45th Avenue', $s[0]['heading']);
        $this->assertSame('Q4', $s[0]['quote_number']);
        $this->assertSame('2267 West 45th Avenue', $s[1]['heading']);
        $this->assertSame('Q9', $s[1]['quote_number']);
        $this->assertSame(1202.25, $s[1]['total']);
        $this->assertSame('Gate code 1', $s[1]['notes']);
    }

    public function test_property_without_an_open_quote_is_listed_with_no_quote(): void
    {
        $s = QuoteCoverService::buildSections($this->props(), []);
        $this->assertCount(3, $s);
        $this->assertNull($s[2]['quote_id']);
        $this->assertNull($s[2]['total']);
        $this->assertSame('', $s[2]['notes']);
    }

    public function test_form_edits_replace_notes_and_unticked_properties_are_left_out(): void
    {
        $base = QuoteCoverService::buildSections($this->props(), [
            ['id' => 4, 'property_id' => 1, 'quote_number' => 'Q4', 'title' => '', 'amount' => '10', 'notes_customer' => 'from quote'],
        ]);
        $r = QuoteCoverService::fromForm([
            'intro' => "  Hi there\r\nline two ",
            'closing' => 'Thanks',
            'include' => [1 => '1', 3 => '1'],
            'notes' => [1 => 'edited notes', 99 => 'not ours'],
        ], $base);
        $this->assertSame("Hi there\nline two", $r['intro']);
        $this->assertSame('Thanks', $r['closing']);
        $this->assertCount(2, $r['sections']);
        $this->assertSame('edited notes', $r['sections'][0]['notes']);
        $this->assertSame(3, $r['sections'][1]['property_id']);
    }

    public function test_untouched_notes_keep_the_quote_notes_and_text_is_capped(): void
    {
        $base = QuoteCoverService::buildSections($this->props(), [
            ['id' => 4, 'property_id' => 1, 'quote_number' => 'Q4', 'title' => '', 'amount' => '10', 'notes_customer' => 'from quote'],
        ]);
        $r = QuoteCoverService::fromForm(['include' => [1 => '1'], 'intro' => str_repeat('a', 5000)], $base);
        $this->assertSame('from quote', $r['sections'][0]['notes']);
        $this->assertSame(4000, mb_strlen($r['intro']));
    }

    public function test_default_intro_names_the_client(): void
    {
        $this->assertStringContainsString('Hello Michelle Henry,', QuoteCoverService::defaultIntro('Michelle Henry'));
        $this->assertStringContainsString('Hello there,', QuoteCoverService::defaultIntro(' '));
    }
}
