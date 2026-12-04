<?php
declare(strict_types=1);
use PHPUnit\Framework\TestCase;

final class HelperGrantsTest extends TestCase
{
    public function testSixPlainGroupsWithTheDefaultsOn(): void
    {
        $d = HelperGrants::describe();
        $this->assertCount(6, $d);
        $on = array_column(array_filter($d, fn($g) => $g['default']), 'key');
        $this->assertSame(['schedule', 'clients', 'receipts'], array_values($on));
        foreach ($d as $g) { $this->assertNotSame('', $g['label']); $this->assertNotSame('', $g['hint']); }
    }
    public function testNothingForbiddenCanEverBeGranted(): void
    {
        $all = array_keys(HelperGrants::GROUPS);
        $perms = HelperGrants::permissionsFor(HelperGrants::normalise($all)['groups']);
        $this->assertSame([], array_values(array_intersect($perms, HelperGrants::NEVER)));
        foreach (['users.manage', 'roles.manage', 'settings.edit', 'ledger.post', 'expenses.send', 'hr.view', 'database.manage'] as $bad) {
            $this->assertNotContains($bad, $perms, $bad);
        }
    }
    public function testUnknownGroupIsRefusedNotDropped(): void
    {
        $this->assertNotNull(HelperGrants::normalise(['schedule', 'admin'])['error']);
        $this->assertNotNull(HelperGrants::normalise('schedule')['error']);
        $this->assertNotNull(HelperGrants::normalise([])['error']);
        $this->assertNotNull(HelperGrants::normalise([5])['error']);
    }
    public function testAGroupThatNeedsAnotherBringsIt(): void
    {
        $this->assertSame(['receipts', 'receipts_approve'], HelperGrants::normalise(['receipts_approve'])['groups']);
        $this->assertSame(['clients', 'quotes_invoices'], HelperGrants::normalise(['quotes_invoices'])['groups']);
    }
    public function testBooksAreReadAndProposeOnly(): void
    {
        $p = HelperGrants::permissionsFor(['books']);
        $this->assertSame(['ledger.view', 'ledger.propose'], $p);
    }
    public function testSavedPermissionsShowBackAsTheSameToggles(): void
    {
        $groups = HelperGrants::normalise(['schedule', 'books', 'receipts'])['groups'];
        $this->assertSame($groups, HelperGrants::groupsFromPermissions(HelperGrants::permissionsFor($groups)));
    }
    public function testEveryPermissionKeyIsSpelledLikeTheMigrations(): void
    {
        $known = [];
        foreach (glob(dirname(__DIR__, 3) . '/database/migrations/*.sql') as $f) {
            if (preg_match_all("/'([a-z_]+\.[a-z_]+)'/", (string)file_get_contents($f), $m)) foreach ($m[1] as $k) $known[$k] = true;
        }
        foreach (HelperGrants::GROUPS as $g) foreach ($g[2] as $key) $this->assertArrayHasKey($key, $known, "$key is not a permission the migrations define");
    }
}
