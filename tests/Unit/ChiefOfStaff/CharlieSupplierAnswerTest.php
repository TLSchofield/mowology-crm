<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class CharlieSupplierAnswerTest extends TestCase
{
    /** @dataProvider productWordCases */
    public function test_product_words(string $question, string $expected): void
    {
        $this->assertSame($expected, CharlieSupplierAnswer::productWords($question));
    }

    public static function productWordCases(): array
    {
        return [
            ['do we have impatiens in stock', 'impatiens'],
            ['price of japanese maple #5?', 'japanese maple #5'],
            ['how much is lavender 1 gal', 'lavender 1 gal'],
            ['Find cedar 2m, please', 'cedar 2m'],
            ['Do you have maple 6cm?', 'maple 6cm'],
            ['Do we have cedar 4 inch or 4in?', 'cedar 4 inch or 4in'],
        ];
    }

    public function test_nearest_is_cautious_about_exact_short_and_tied_words(): void
    {
        $this->assertSame('impatiens', CharlieSupplierAnswer::nearest('impatience', ['impatiens', 'hydrangea']));
        $this->assertSame('hydrangea', CharlieSupplierAnswer::nearest('hydrangia', ['impatiens', 'hydrangea']));
        $this->assertNull(CharlieSupplierAnswer::nearest('hosta', ['hosta', 'heuchera']));
        $this->assertNull(CharlieSupplierAnswer::nearest('rose', ['rosa']));
        $this->assertNull(CharlieSupplierAnswer::nearest('maplee', ['maples', 'maplet']));
        // a 7-letter word is never corrected: the weather is not heather
        $this->assertNull(CharlieSupplierAnswer::nearest('weather', ['heather', 'hosta']));
        $this->assertSame('lavender', CharlieSupplierAnswer::nearest('lavendar', ['lavender', 'heather']));
    }

    public function testWholeWordsDropsPartWordHits(): void
    {
        $this->assertTrue(CharlieSupplierAnswer::aboutPerson('Where is Heather?'));
        $this->assertTrue(CharlieSupplierAnswer::aboutPerson("what's Rose's phone"));
        $this->assertFalse(CharlieSupplierAnswer::aboutPerson('who has boxwood'));
        $this->assertFalse(CharlieSupplierAnswer::aboutPerson('do we have heather #1'));
        $this->assertSame('désirée #2', CharlieSupplierAnswer::productWords('Any Désirée #2?'));
        $found = ['results' => [
            ['name' => "Hydrangea 'Bobo'", 'common' => 'Panicle hydrangea', 'offers' => [['item' => 'HYDRANGEA BOBO']]],
            ['name' => 'Acer palmatum', 'common' => 'Japanese maple', 'offers' => [['item' => 'ACER PALM. BLOODGOOD']]],
        ]];
        $this->assertSame([], CharlieSupplierAnswer::wholeWords($found, 'bob')['results']);
        $this->assertCount(1, CharlieSupplierAnswer::wholeWords($found, 'japanese maples #5')['results']);
        $this->assertCount(1, CharlieSupplierAnswer::wholeWords($found, 'hydrangea')['results']);
    }

    public function test_phrase_includes_prices_stock_dates_staleness_and_correction(): void
    {
        $search = ['results' => [[
            'name' => 'Impatiens walleriana', 'common' => 'Impatiens', 'size' => '#5',
            'offers' => [
                ['supplier' => 'Green Farm', 'price' => 12.5, 'available' => 14, 'in_stock' => true, 'list_date' => '2026-11-10', 'age_days' => 20, 'stale' => false],
                ['supplier' => 'Specimen Trees', 'price' => 14, 'available' => null, 'in_stock' => true, 'list_date' => '2026-10-01', 'age_days' => 60, 'stale' => true],
            ],
            'best' => [],
        ]]];
        $answer = CharlieSupplierAnswer::phrase($search, true, 'impatiens', '2026-11-30');
        $this->assertStringStartsWith('I read that as Impatiens. ', $answer);
        $this->assertStringContainsString('Impatiens #5: Green Farm has 14 at $12.50 (list of 10 Nov)', $answer);
        $this->assertStringContainsString('Specimen Trees $14.00 — list is 60 days old', $answer);

        $without = CharlieSupplierAnswer::phrase($search, false, null, '2026-11-30');
        $this->assertStringNotContainsString('$', $without);
        $this->assertStringContainsString('Green Farm has 14 (list of 10 Nov)', $without);
    }

    public function test_phrase_says_plainly_when_every_offer_is_sold_out(): void
    {
        $answer = CharlieSupplierAnswer::phrase(['results' => [[
            'name' => 'Hosta', 'common' => '', 'size' => '1 gal',
            'offers' => [['supplier' => 'Green Farm', 'price' => 8, 'available' => 0, 'in_stock' => false, 'list_date' => '2026-11-10', 'age_days' => 20, 'stale' => false]],
        ]]], true, null, '2026-11-30');
        $this->assertStringContainsString('no supplier has it in stock', $answer);
        $this->assertStringContainsString('Green Farm has sold out at $8.00', $answer);
    }

    public function test_answer_returns_direct_hit_and_hides_action_without_price_permission(): void
    {
        $search = new CharlieSupplierFakeSearch($this->db(), [
            'lavender' => $this->hit('Lavender'),
        ]);
        $answerer = new CharlieSupplierFakeNames($this->db(), $search, ['lavender']);
        $answer = $answerer->answer('Do we have lavender?', false);
        $this->assertSame('supplier', $answer['source']);
        $this->assertSame([], $answer['actions']);
        $this->assertStringContainsString('Lavender #1', $answer['answer']);
    }

    public function test_answer_corrects_spelling_and_links_to_the_corrected_search(): void
    {
        $search = new CharlieSupplierFakeSearch($this->db(), [
            'impatience' => ['results' => []],
            'impatiens' => $this->hit('Impatiens'),
        ]);
        $answerer = new CharlieSupplierFakeNames($this->db(), $search, ['impatiens']);
        $answer = $answerer->answer('Any impatience?', true);
        $this->assertStringStartsWith('I read that as Impatiens. ', $answer['answer']);
        $this->assertSame('/crm/suppliers/best-price.php?q=impatiens', $answer['actions'][0]['url']);
    }

    public function test_answer_recognises_a_known_plant_that_is_not_stocked(): void
    {
        $search = new CharlieSupplierFakeSearch($this->db(), ['hosta' => ['results' => []]]);
        $answerer = new CharlieSupplierFakeNames($this->db(), $search, ['hosta']);
        $answer = $answerer->answer('Do we have hosta?', true);
        $this->assertSame('No supplier has Hosta on a current list.', $answer['answer']);
        $this->assertSame([], $answer['actions']);
    }

    private function db(): PDO
    {
        $db = new PDO('sqlite::memory:');
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        return $db;
    }

    private function hit(string $name): array
    {
        return ['results' => [[
            'name' => $name, 'common' => '', 'size' => '#1',
            'offers' => [['supplier' => 'Green Farm', 'price' => 9.5, 'available' => 4, 'in_stock' => true, 'list_date' => '2026-11-10', 'age_days' => 20, 'stale' => false]],
        ]]];
    }
}

class CharlieSupplierFakeSearch extends SupplierSearchService
{
    private array $answers;

    public function __construct(PDO $db, array $answers)
    {
        parent::__construct($db);
        $this->answers = $answers;
    }

    public function search(string $q, ?int $propertyId = null, int $limit = 12, ?string $today = null): array
    {
        return $this->answers[$q] ?? ['results' => []];
    }
}

class CharlieSupplierFakeNames extends CharlieSupplierAnswer
{
    private array $fakeNames;

    public function __construct(PDO $db, SupplierSearchService $search, array $names)
    {
        parent::__construct($db, $search);
        $this->fakeNames = $names;
    }

    public function plantNames(): array
    {
        return $this->fakeNames;
    }
}
