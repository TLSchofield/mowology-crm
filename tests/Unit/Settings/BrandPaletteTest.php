<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class BrandPaletteTest extends TestCase
{
    /** @dataProvider primaryProvider */
    public function test_build_selects_and_normalises_primary(array $input, string $expected): void
    {
        $palette = BrandPalette::build($input);
        $this->assertSame($expected, $palette['primary']);
        $this->assertSame('#111111', $palette['ink']);
        if ($expected !== '') {
            $this->assertSame(TenantBrand::mix($expected, '#FFFFFF', 0.90), $palette['tint']);
            $this->assertGreaterThanOrEqual(4.5, TenantBrand::contrast($expected, '#FFFFFF'));
        }
    }

    public static function primaryProvider(): array
    {
        return [
            'pale yellow is not primary' => [['#FFF080'], ''],
            'near black' => [['#050505'], '#050505'],
            'neon green is made readable' => [['00ff00'], TenantBrand::readable('#00FF00')],
            'mid grey is made readable as fallback' => [['#777777'], TenantBrand::readable('#777777')],
            'three digit' => [['#159'], '#115599'],
            'lowercase without hash' => [['1f4e79'], '#1F4E79'],
            'garbage' => [['not-colour'], ''],
            'empty' => [[], ''],
        ];
    }

    public function test_filters_neutral_candidates_when_a_brand_colour_exists(): void
    {
        $palette = BrandPalette::build(['#FFFFFF', '#888888', '#1F4E79']);
        $this->assertSame('#1F4E79', $palette['primary']);
    }

    public function test_near_identical_blues_do_not_create_a_secondary(): void
    {
        $palette = BrandPalette::build(['#174A7E', '#194D82']);
        $this->assertSame('', $palette['secondary']);
        $this->assertContains('secondary colours were too close', $palette['notes']);
    }

    public function test_distinct_colour_can_be_secondary(): void
    {
        $palette = BrandPalette::build(['#174A7E', '#D02020']);
        $this->assertSame('#D02020', $palette['secondary']);
    }

    public function test_records_readability_change_and_greyscale_safety(): void
    {
        $palette = BrandPalette::build(['#00FF00']);
        $this->assertContains('darkened for readability', $palette['notes']);
        $this->assertTrue(BrandPalette::greyscaleSafe('#1F4E79'));
        $this->assertFalse(BrandPalette::greyscaleSafe('#F5F5F5'));
        $this->assertFalse(BrandPalette::greyscaleSafe('garbage'));
    }
}
