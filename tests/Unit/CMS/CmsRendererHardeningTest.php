<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** Codex nightly 2026-11-18: renderer include names and JSON-LD must be safe whatever the database holds. */
class CmsRendererHardeningTest extends TestCase
{
    public function test_template_names_refuse_traversal(): void
    {
        foreach (['../../x', 'a/b', '..', 'a.b', '', 'x y', str_repeat('a', 65)] as $bad) {
            $this->assertSame('default', CmsHtmlSanitizer::safeTemplateName($bad), $bad);
        }
        $this->assertSame('', CmsHtmlSanitizer::safeTemplateName('../x', ''));
        $this->assertSame('hero', CmsHtmlSanitizer::safeTemplateName('hero'));
        $this->assertSame('two-col_1', CmsHtmlSanitizer::safeTemplateName('two-col_1'));
        $this->assertSame('default', CmsHtmlSanitizer::safeTemplateName(null));
    }

    public function test_json_ld_cannot_close_the_script_tag(): void
    {
        $json = CmsHtmlSanitizer::jsonLd(['name' => '</script><script>alert(1)</script>', 'u' => 'https://a.b/c']);
        $this->assertStringNotContainsString('</script>', $json);
        $this->assertStringNotContainsString('<', $json);
        $this->assertSame('</script><script>alert(1)</script>', json_decode($json, true)['name']);
        $this->assertStringContainsString('https://a.b/c', $json);
    }
}
