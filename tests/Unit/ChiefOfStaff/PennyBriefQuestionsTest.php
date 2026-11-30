<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** Penny's open owner questions reach the brief, so the top line and Kaname's list stop saying "all clear". */
class PennyBriefQuestionsTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        require_once dirname(__DIR__, 3) . '/app/Modules/ChiefOfStaff/Services/PennyBriefAdapter.php';
    }

    public function test_each_open_question_becomes_one_needs_you_item(): void
    {
        $items = PennyBriefAdapter::questionItems([
            ['key' => 'payment_methods', 'title' => 'How do you pay for things?'],
            ['key' => 'company_details', 'title' => 'Are these your company details?'],
        ]);
        $this->assertSame(['penny:question:payment_methods', 'penny:question:company_details'], array_column($items, 'key'));
        $this->assertSame([1, 1], array_column($items, 'priority'), 'priority 1 is what the brief shows as needing the owner');
        $this->assertSame([true, true], array_column($items, 'yes'), 'yes is what counts an item as needing the owner (HeadStateService)');
        $this->assertStringContainsString('How do you pay for things?', $items[0]['text']);
    }

    public function test_an_optional_set_up_question_is_listed_but_not_counted_as_needing_you(): void
    {
        $items = PennyBriefAdapter::questionItems([
            ['key' => 'payment_methods', 'title' => 'How do you pay?', 'optional' => true],
            ['key' => 'company_details', 'title' => 'Check your company details', 'optional' => false],
        ]);
        $this->assertSame([false, true], array_column($items, 'yes'));
        $this->assertSame([3, 1], array_column($items, 'priority'));
        $this->assertCount(2, $items, 'still in the brief, so Penny never says all clear while one is open');
    }

    public function test_no_questions_or_blank_ones_add_nothing(): void
    {
        $this->assertSame([], PennyBriefAdapter::questionItems([]));
        $this->assertSame([], PennyBriefAdapter::questionItems([['key' => '', 'title' => 'x'], ['key' => 'k', 'title' => ' ']]));
    }

    public function test_the_items_join_the_brief_and_count_follows(): void
    {
        $brief = PennyBriefAdapter::withItems(['items' => [], 'count' => 0], PennyBriefAdapter::questionItems([['key' => 'k', 'title' => 'T']]));
        $this->assertSame(1, $brief['count']);
    }
}
