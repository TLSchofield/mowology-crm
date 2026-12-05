<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * The walker enforces the button design rules (Tim, 2026-12-04). docs/design/buttons/BUTTONS.md section 1 lists the rules;
 * scripts/design-rules/rules.json says how each is checked. Adding a rule to the spec without saying how it is enforced fails here,
 * so a rule cannot be written down and then forgotten. The checks themselves: scripts/guardian/rules.py (source) and
 * scripts/design-rules/check-buttons.mjs (rendered).
 */
class ButtonRulesEnforcedTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = realpath(__DIR__ . '/../../..');
    }

    /** @return string[] rule numbers in BUTTONS.md section 1 */
    private function specRuleNumbers(): array
    {
        $md = (string)file_get_contents($this->root . '/docs/design/buttons/BUTTONS.md');
        $this->assertSame(1, preg_match('/^## 1\. Rules\n(.*?)^## /ms', $md, $m), 'BUTTONS.md needs a "## 1. Rules" section');
        preg_match_all('/^(\d+)\. \*\*/m', $m[1], $nums);
        $this->assertNotEmpty($nums[1], 'no numbered rules found in BUTTONS.md section 1');
        return $nums[1];
    }

    /** @return array<string,mixed> */
    private function map(): array
    {
        $j = json_decode((string)file_get_contents($this->root . '/scripts/design-rules/rules.json'), true);
        $this->assertIsArray($j['rules'] ?? null);
        return $j;
    }

    /** @return string[] */
    private function renderedIds(): array
    {
        $src = (string)file_get_contents($this->root . '/scripts/design-rules/check-buttons.mjs');
        $this->assertSame(1, preg_match("/RULE_IDS\s*=\s*\[(.*?)\]/s", $src, $m), 'RULE_IDS not found in check-buttons.mjs');
        preg_match_all("/'([a-z-]+)'/", $m[1], $ids);
        return $ids[1];
    }

    /** @return string[] */
    private function guardianButtonIds(): array
    {
        $src = (string)file_get_contents($this->root . '/scripts/guardian/rules.py');
        preg_match_all('/^\s*"(button-[a-z-]+)":\s*\(/m', $src, $ids);
        return $ids[1];
    }

    public function testEveryRuleInTheSpecSaysHowItIsEnforced(): void
    {
        $rules = $this->map()['rules'];
        foreach ($this->specRuleNumbers() as $n) {
            $this->assertArrayHasKey($n, $rules, "BUTTONS.md rule $n has no entry in scripts/design-rules/rules.json: say which check enforces it, or which walk row covers it");
            $e = $rules[$n];
            $has = !empty($e['enforced_by']) || (isset($e['manual']) && strlen(trim((string)$e['manual'])) > 20);
            $this->assertTrue($has, "rule $n needs 'enforced_by' checks or a 'manual' note naming the walk row");
        }
    }

    public function testNoMappingForARuleThatIsNotInTheSpec(): void
    {
        $spec = $this->specRuleNumbers();
        foreach (array_keys($this->map()['rules']) as $n) {
            $this->assertContains((string)$n, $spec, "rules.json maps rule $n but BUTTONS.md has no such rule");
        }
    }

    public function testEveryNamedCheckExists(): void
    {
        $j = $this->map();
        $named = array_merge($j['also'] ?? [], ...array_map(fn($e) => $e['enforced_by'] ?? [], $j['rules']));
        $rendered = $this->renderedIds();
        $guardian = $this->guardianButtonIds();
        foreach ($named as $c) {
            [$kind, $id] = explode(':', $c, 2) + [1 => ''];
            if ($kind === 'rendered') {
                $this->assertContains($id, $rendered, "rules.json names $c but check-buttons.mjs has no such check");
            } elseif ($kind === 'guardian') {
                $this->assertContains($id, $guardian, "rules.json names $c but rules.py has no such rule");
            } else {
                $this->fail("rules.json check '$c' must start with rendered: or guardian:");
            }
        }
    }

    public function testNoCheckExistsThatNothingMaps(): void
    {
        $j = $this->map();
        $named = array_merge($j['also'] ?? [], ...array_map(fn($e) => $e['enforced_by'] ?? [], $j['rules']));
        foreach ($this->renderedIds() as $id) {
            $this->assertContains("rendered:$id", $named, "check-buttons.mjs enforces '$id' but rules.json does not say which BUTTONS.md rule it serves");
        }
        foreach ($this->guardianButtonIds() as $id) {
            $this->assertContains("guardian:$id", $named, "rules.py enforces '$id' but rules.json does not say which BUTTONS.md rule it serves");
        }
    }

    public function testTheWalkListCarriesTheDesignRulesRow(): void
    {
        $walk = (string)file_get_contents($this->root . '/docs/plans/android-walk-order.md');
        $this->assertStringContainsString('check-buttons.mjs', $walk, 'the walk list must carry the design-rules row (stage 12)');
        $smoke = (string)file_get_contents($this->root . '/scripts/local-site.sh');
        $this->assertStringContainsString('check-buttons.mjs', $smoke, 'scripts/local-site.sh smoke must run the rendered design rules');
    }
}
