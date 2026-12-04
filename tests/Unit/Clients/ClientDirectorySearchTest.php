<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

class ClientDirectorySearchTest extends TestCase
{
    /** @var PDO */
    private $db;

    protected function setUp(): void
    {
        $this->db = new PDO('sqlite::memory:');
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->db->exec("CREATE TABLE contacts (id INTEGER PRIMARY KEY, first_name TEXT, last_name TEXT,
            email TEXT, phone TEXT, mobile TEXT, is_active INTEGER DEFAULT 1)");
        $this->db->exec("CREATE TABLE companies (id INTEGER PRIMARY KEY, company_name TEXT, billing_email TEXT,
            account_status TEXT, lifecycle_stage TEXT, primary_contact_id INTEGER)");

        $this->db->exec("INSERT INTO contacts (id, first_name, last_name, email, phone) VALUES
            (1, 'Dana', 'Quay', 'dana@quay.example', '604-555-0101'),
            (2, 'Sam', 'Rivers', 'sam@rivers.example', '604-555-0202'),
            (3, 'Old', 'Gone', 'gone@example.com', '604-555-0303')");
        $this->db->exec("UPDATE contacts SET is_active = 0 WHERE id = 3");
        $this->db->exec("INSERT INTO companies (id, company_name, billing_email, account_status, lifecycle_stage, primary_contact_id) VALUES
            (10, 'Quay Pacific', 'ap@quaypacific.example', 'active', 'client', 1),
            (11, 'Riverside Strata', 'office@riverside.example', 'active', 'client', 2),
            (12, '100% Lawns', NULL, 'active', 'prospect', NULL)");
    }

    private function search(string $q, array $propertyIndex = ['company' => [], 'contact' => []]): array
    {
        return (new ClientDirectorySearch($this->db, static function () use ($propertyIndex) {
            return $propertyIndex;
        }))->search($q);
    }

    public function testTooShortQueryReturnsNothing(): void
    {
        $r = $this->search('q');
        $this->assertSame([], $r['companies']);
        $this->assertSame([], $r['contacts']);
        $this->assertSame([], $this->search('   ')['companies']);
    }

    public function testFindsFinishedClientsByCompanyName(): void
    {
        $r = $this->search('quay');
        $this->assertSame([10], array_column($r['companies'], 'id'));
        $this->assertSame('client', $r['companies'][0]['stage']);
        $this->assertStringContainsString('Dana Quay', $r['companies'][0]['sub']);
    }

    public function testFindsCompanyThroughItsPrimaryContact(): void
    {
        $this->assertSame([11], array_column($this->search('sam rivers')['companies'], 'id'));
        $this->assertSame([11], array_column($this->search('604-555-0202')['companies'], 'id'));
    }

    public function testEveryWordMustMatchInAnyOrder(): void
    {
        $this->assertSame([1], array_column($this->search('quay dana')['contacts'], 'id'));
        $this->assertSame([], $this->search('dana rivers')['contacts']);
    }

    public function testInactiveContactsAreNotReturned(): void
    {
        $this->assertSame([], $this->search('gone')['contacts']);
    }

    public function testPropertyNameFindsTheOwningClientAndShowsTheMatch(): void
    {
        $index = [
            'company' => [11 => ['Laburnum Heights — VR738 — 1551 West 11th Avenue']],
            'contact' => [2 => ['Laburnum Heights — VR738 — 1551 West 11th Avenue']],
        ];
        $r = $this->search('laburnum', $index);
        $this->assertSame([11], array_column($r['companies'], 'id'));
        $this->assertSame('Laburnum Heights — VR738 — 1551 West 11th Avenue', $r['companies'][0]['property']);
        $this->assertSame([2], array_column($r['contacts'], 'id'));

        // All words must be in the same property label.
        $this->assertSame([], $this->search('laburnum quay', $index)['companies']);
        $this->assertSame([11], array_column($this->search('vr738 1551', $index)['companies'], 'id'));
    }

    public function testLikeWildcardsInTheQueryAreLiteral(): void
    {
        // "%" must not match everything; "100%" matches only the company that really has it.
        $this->assertSame([], $this->search('%%')['companies']);
        $this->assertSame([12], array_column($this->search('100%')['companies'], 'id'));
        $this->assertSame([], $this->search('__')['companies']);
    }

    public function testResultsAreLimitedAndFlagged(): void
    {
        for ($i = 100; $i < 140; $i++) {
            $this->db->exec("INSERT INTO companies (id, company_name) VALUES ($i, 'Maple Court $i')");
        }
        $r = (new ClientDirectorySearch($this->db, static function () {
            return ['company' => [], 'contact' => []];
        }))->search('maple', 10);
        $this->assertCount(10, $r['companies']);
        $this->assertTrue($r['truncated']);
    }

    public function testPropertyIndexFailureStillSearchesNames(): void
    {
        $svc = new ClientDirectorySearch($this->db, static function () {
            throw new RuntimeException('boom');
        });
        $this->assertSame([10], array_column($svc->search('quay pacific')['companies'], 'id'));
    }

    public function testSearchStillWorksWithoutTheLifecycleStageColumn(): void
    {
        $db = new PDO('sqlite::memory:');
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $db->exec("CREATE TABLE contacts (id INTEGER PRIMARY KEY, first_name TEXT, last_name TEXT,
            email TEXT, phone TEXT, mobile TEXT, is_active INTEGER DEFAULT 1)");
        $db->exec("CREATE TABLE companies (id INTEGER PRIMARY KEY, company_name TEXT, billing_email TEXT,
            account_status TEXT, primary_contact_id INTEGER)");
        $db->exec("INSERT INTO companies (id, company_name) VALUES (10, 'Quay Pacific')");

        $r = (new ClientDirectorySearch($db, static function () {
            return ['company' => [], 'contact' => []];
        }))->search('quay');

        $this->assertSame([10], array_column($r['companies'], 'id'));
        $this->assertSame('', $r['companies'][0]['stage']);
    }

    public function testWordsAndLikeHelpers(): void
    {
        $this->assertSame(['a1', 'b2'], ClientDirectorySearch::words("  A1   B2 "));
        $this->assertCount(5, ClientDirectorySearch::words('a b c d e f g'));
        $this->assertSame('%50!%!_x%', ClientDirectorySearch::like('50%_x'));
    }
}
