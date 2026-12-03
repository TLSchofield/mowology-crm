<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

class ClientPipelineLoaderTest extends TestCase
{
    /** @var PDO */
    private $db;

    protected function setUp(): void
    {
        $this->db = new PDO('sqlite::memory:');
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->db->exec("CREATE TABLE contacts (id INTEGER PRIMARY KEY, first_name TEXT, lifecycle_stage TEXT,
            prospect_status TEXT, is_active INTEGER DEFAULT 1, created_at TEXT)");
        $this->db->exec("CREATE TABLE companies (id INTEGER PRIMARY KEY, primary_contact_id INTEGER)");
    }

    private function addContact(int $id, ?string $stage, string $created, int $active = 1): void
    {
        $this->db->prepare("INSERT INTO contacts (id, first_name, lifecycle_stage, is_active, created_at) VALUES (?,?,?,?,?)")
            ->execute([$id, "C$id", $stage, $active, $created]);
    }

    private function load(array $keys, int $cap = 25): array
    {
        return ClientPipelineLoader::newestContactsPerStage(
            $this->db,
            'ct.id, ct.first_name, ct.created_at',
            'COALESCE(ct.lifecycle_stage, ct.prospect_status)',
            'SELECT COALESCE(primary_contact_id, 0) FROM companies',
            $keys,
            $cap
        );
    }

    public function testLoadsOnlyTheNewestPerStageAndNeverMoreThanTheCap(): void
    {
        for ($i = 1; $i <= 30; $i++) {
            $this->addContact($i, 'lead', sprintf('2026-11-%02d 10:00:00', $i));   // ids 1..30, newest = 30
        }
        $this->addContact(100, 'opportunity', '2026-10-01 10:00:00');
        $this->addContact(101, 'opportunity', '2026-10-02 10:00:00');

        $rows = $this->load(['lead', 'opportunity'], 25);
        $lead = array_values(array_filter($rows, fn($r) => $r['id'] <= 30));
        $opp  = array_values(array_filter($rows, fn($r) => $r['id'] >= 100));

        $this->assertCount(25, $lead);
        $this->assertSame(30, (int)$lead[0]['id'], 'newest first');
        $this->assertSame(6, (int)$lead[24]['id'], 'the five oldest (1..5) are left out');
        $this->assertCount(2, $opp, 'a small stage is returned whole');
    }

    public function testNullStageUsesIsNullAndInactiveOrCompanyContactsAreLeftOut(): void
    {
        $this->addContact(1, null, '2026-11-01 10:00:00');                 // no stage: the '' key
        $this->addContact(2, null, '2026-11-02 10:00:00', 0);              // inactive
        $this->addContact(3, null, '2026-11-03 10:00:00');                 // primary contact of a company
        $this->db->exec("INSERT INTO companies (id, primary_contact_id) VALUES (1, 3)");
        $this->addContact(4, 'lead', '2026-11-04 10:00:00');

        $rows = $this->load(['']);
        $this->assertSame([1], array_map('intval', array_column($rows, 'id')));
        $this->assertSame([], $this->load(['unknown_stage']));
    }

    public function testCapColumnShowsNewestCompaniesThenContactsAndCountsTheRest(): void
    {
        $companies = [['id' => 1, 'created_at' => '2026-11-01'], ['id' => 2, 'created_at' => '2026-11-09']];
        $contacts = [];
        for ($i = 1; $i <= 30; $i++) {
            $contacts[] = ['id' => 100 + $i, 'created_at' => sprintf('2026-10-%02d', $i)];
        }
        $col = ClientPipelineLoader::capColumn($companies, $contacts, 1436, 25);

        $this->assertSame([2, 1], array_column($col['companies'], 'id'), 'newest company first');
        $this->assertCount(23, $col['contacts'], '25 cards in all');
        $this->assertSame(130, (int)$col['contacts'][0]['id'], 'newest contact first');
        $this->assertSame(1436 + 0, $col['total']);
        $this->assertSame(1436 - 25, $col['more']);
    }

    public function testCapColumnPicksTheNewestAcrossCompaniesAndContacts(): void
    {
        // An old company must not take a slot from newer contacts.
        $companies = [['id' => 1, 'created_at' => '2026-01-01 00:00:00']];
        $contacts = [];
        for ($i = 1; $i <= 30; $i++) {
            $contacts[] = ['id' => 100 + $i, 'created_at' => sprintf('2026-10-%02d 00:00:00', $i)];
        }
        $col = ClientPipelineLoader::capColumn($companies, $contacts, 31, 25);
        $this->assertSame([], $col['companies'], 'the oldest card is the one that is left out');
        $this->assertCount(25, $col['contacts']);
        $this->assertSame(130, (int)$col['contacts'][0]['id']);
        $this->assertSame(6, $col['more']);

        // A recent company among older contacts is kept, and sits ahead of the contacts.
        $col = ClientPipelineLoader::capColumn(
            [['id' => 2, 'created_at' => '2026-12-01 00:00:00']],
            $contacts, 31, 25
        );
        $this->assertSame([2], array_column($col['companies'], 'id'));
        $this->assertCount(24, $col['contacts']);

        // Equal dates: the company wins the tie.
        $col = ClientPipelineLoader::capColumn(
            [['id' => 3, 'created_at' => '2026-10-30 00:00:00']],
            [['id' => 200, 'created_at' => '2026-10-30 00:00:00']], null, 1
        );
        $this->assertSame([3], array_column($col['companies'], 'id'));
        $this->assertSame([], $col['contacts']);
    }

    public function testCapColumnWithoutACountUsesWhatWasLoaded(): void
    {
        $col = ClientPipelineLoader::capColumn([], [['id' => 1, 'created_at' => 'x']], null, 25);
        $this->assertSame(1, $col['total']);
        $this->assertSame(0, $col['more']);

        // A stale count lower than the loaded rows never hides rows or goes negative.
        $col = ClientPipelineLoader::capColumn([], [['id' => 1, 'created_at' => 'a'], ['id' => 2, 'created_at' => 'b']], 1, 25);
        $this->assertSame(2, $col['total']);
        $this->assertSame(0, $col['more']);
    }

    public function testFoldNullStageMovesTheEmptyKeyIntoProspect(): void
    {
        $this->assertSame(['prospect' => 7, 'lead' => 3], ClientPipelineLoader::foldNullStage(['' => 4, 'prospect' => 3, 'lead' => 3]));
        $this->assertSame(['prospect' => 4], ClientPipelineLoader::foldNullStage(['' => 4]));
        $this->assertSame(['lead' => 3], ClientPipelineLoader::foldNullStage(['lead' => 3]));
    }
}
