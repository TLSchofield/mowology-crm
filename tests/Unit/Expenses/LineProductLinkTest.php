<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * A receipt line on a supplier-catalogue product gets the business's OWN product (LineProductLinkService,
 * migration 1472, 2026-12-02). The example is a real one: "2 m CBM" is catalogue "Compost Bark Mulch";
 * the business sells "Black Composted Bark Mulch".
 */
class LineProductLinkTest extends TestCase
{
    private static function db(array $own): PDO
    {
        $db = PriceListFixtures::sqlite();
        $db->exec("INSERT INTO catalog_families (slug, name, matcher, default_use_kind, sort_order) VALUES ('hardscape','Bulk','name','consumable',2)");
        $db->exec("CREATE TABLE products (id INTEGER PRIMARY KEY, name TEXT, is_archived INT DEFAULT 0, track_inventory INT DEFAULT 0, current_stock REAL DEFAULT 0)");
        $db->exec("CREATE TABLE expense_line_items (id INTEGER PRIMARY KEY, expense_id INT, name TEXT, quantity REAL DEFAULT 1, product_id INT,
                   catalog_product_id INT, catalog_match TEXT, catalog_suggested_id INT, catalog_score REAL)");
        $db->exec("CREATE TABLE catalog_own_product_links (id INTEGER PRIMARY KEY AUTOINCREMENT, catalog_product_id INT NOT NULL UNIQUE, product_id INT NOT NULL,
                   source TEXT NOT NULL, created_by INT, created_at TEXT DEFAULT CURRENT_TIMESTAMP)");
        $db->exec("CREATE TABLE expense_line_own_choices (line_item_id INTEGER PRIMARY KEY, product_id INT, chosen_by INT, created_at TEXT DEFAULT CURRENT_TIMESTAMP)");
        $ins = $db->prepare("INSERT INTO products (id, name) VALUES (?, ?)");
        foreach ($own as $id => $name) $ins->execute([$id, $name]);
        return $db;
    }

    /** Catalogue product id for a name. */
    private static function cat(PDO $db, string $name): int
    {
        $r = (new CatalogService($db))->resolve('hardscape', ['name' => $name], null, false);
        return (int)$r['product_id'];
    }

    private static function line(PDO $db, int $id, ?int $cat, ?int $own = null): void
    {
        $db->prepare("INSERT INTO expense_line_items (id, expense_id, name, catalog_product_id, product_id, catalog_match) VALUES (?, 1, '2 m CBM', ?, ?, 'alias')")
           ->execute([$id, $cat, $own]);
    }

    public function testExactNameLinksAndIsStored(): void
    {
        $db = self::db([5 => 'compost  BARK mulch!', 6 => 'Garden Soil']);
        $cat = self::cat($db, 'Compost Bark Mulch');
        $r = (new LineProductLinkService($db))->resolve($cat);
        $this->assertSame('linked', $r['state']);
        $this->assertSame(5, $r['product_id']);
        $this->assertSame('exact', $db->query("SELECT source FROM catalog_own_product_links WHERE catalog_product_id = $cat")->fetchColumn());
    }

    public function testStoredLinkWins(): void
    {
        $db = self::db([5 => 'Compost Bark Mulch', 6 => 'Bark Mulch Premium']);
        $cat = self::cat($db, 'Compost Bark Mulch');
        $db->exec("INSERT INTO catalog_own_product_links (catalog_product_id, product_id, source) VALUES ($cat, 6, 'confirmed')");
        $r = (new LineProductLinkService($db))->resolve($cat);
        $this->assertSame(['linked', 6], [$r['state'], $r['product_id']]);
    }

    public function testClearlyMostAlikeIsSuggestedNotLinked(): void
    {
        $db = self::db([11 => 'Black Composted Bark Mulch', 12 => 'Garden Soil']);
        $cat = self::cat($db, 'Compost Bark Mulch');
        $svc = new LineProductLinkService($db);
        $r = $svc->resolve($cat);
        $this->assertSame(['suggested', 11], [$r['state'], $r['product_id']]);
        self::line($db, 1, $cat);
        $this->assertFalse($svc->fillLine(1), 'a suggestion is never applied by itself');
        $this->assertNull($db->query("SELECT product_id FROM expense_line_items WHERE id = 1")->fetchColumn());
    }

    public function testTwoCloseProductsIsNone(): void
    {
        $db = self::db([11 => 'Black Composted Bark Mulch', 13 => 'Brown Composted Bark Mulch']);
        $cat = self::cat($db, 'Compost Bark Mulch');
        $this->assertSame('none', (new LineProductLinkService($db))->resolve($cat)['state']);
    }

    public function testNothingAlikeIsNone(): void
    {
        $db = self::db([12 => 'Garden Soil']);
        $this->assertSame('none', (new LineProductLinkService($db))->resolve(self::cat($db, 'Compost Bark Mulch'))['state']);
    }

    public function testExactLinkFillsAnEmptyLine(): void
    {
        $db = self::db([5 => 'Compost Bark Mulch']);
        $cat = self::cat($db, 'Compost Bark Mulch');
        self::line($db, 1, $cat);
        $this->assertSame(1, (new LineProductLinkService($db))->fillExpense(1));
        $this->assertSame(5, (int)$db->query("SELECT product_id FROM expense_line_items WHERE id = 1")->fetchColumn());
    }

    public function testConfirmTeachesTheNextLine(): void
    {
        $db = self::db([11 => 'Black Composted Bark Mulch']);
        $cat = self::cat($db, 'Compost Bark Mulch');
        self::line($db, 1, $cat);
        self::line($db, 2, $cat);
        $svc = new LineProductLinkService($db);
        $this->assertTrue($svc->confirm(1, 11, 7)['ok']);
        $this->assertSame(11, (int)$db->query("SELECT product_id FROM expense_line_items WHERE id = 1")->fetchColumn());
        $this->assertSame('confirmed', $db->query("SELECT source FROM catalog_own_product_links WHERE catalog_product_id = $cat")->fetchColumn());
        $this->assertTrue($svc->fillLine(2), 'the next line with that catalogue product links itself');
        $this->assertSame(11, (int)$db->query("SELECT product_id FROM expense_line_items WHERE id = 2")->fetchColumn());
    }

    public function testHandUnlinkedLineIsLeftAlone(): void
    {
        $db = self::db([5 => 'Compost Bark Mulch']);
        $cat = self::cat($db, 'Compost Bark Mulch');
        self::line($db, 1, $cat);
        $svc = new LineProductLinkService($db);
        $svc->noteChoice(1, null);                       // a person cleared it
        $this->assertSame(0, $svc->fillExpense(1));
        $this->assertNull($db->query("SELECT product_id FROM expense_line_items WHERE id = 1")->fetchColumn());
        $states = $svc->forExpense(1);
        $this->assertSame('none', $states[1]['state']);
        $this->assertTrue($states[1]['declined']);
    }

    public function testALineAlreadyLinkedByHandIsKept(): void
    {
        $db = self::db([5 => 'Compost Bark Mulch', 6 => 'Other']);
        $cat = self::cat($db, 'Compost Bark Mulch');
        self::line($db, 1, $cat, 6);
        $svc = new LineProductLinkService($db);
        $this->assertFalse($svc->fillLine(1));
        $this->assertSame(6, (int)$db->query("SELECT product_id FROM expense_line_items WHERE id = 1")->fetchColumn());
        $this->assertSame(['linked', 6], [$svc->forExpense(1)[1]['state'], $svc->forExpense(1)[1]['product_id']]);
    }

    public function testNotReadyBeforeTheMigration(): void
    {
        $db = PriceListFixtures::sqlite();
        $svc = new LineProductLinkService($db);
        $this->assertFalse($svc->ready());
        $this->assertSame('none', $svc->resolve(1)['state']);
        $this->assertFalse($svc->fillLine(1));
    }

    private static function stock(PDO $db, int $id): float
    {
        return (float)$db->query("SELECT current_stock FROM products WHERE id = $id")->fetchColumn();
    }

    public function testRepeatedConfirmCountsStockOnce(): void
    {
        $db = self::db([5 => 'Compost Bark Mulch', 6 => 'Other']);
        $db->exec("UPDATE products SET track_inventory = 1");
        $cat = self::cat($db, 'Compost Bark Mulch');
        self::line($db, 1, $cat);
        $db->exec("UPDATE expense_line_items SET quantity = 2 WHERE id = 1");
        $svc = new LineProductLinkService($db);
        $svc->confirm(1, 5, 1);
        $svc->confirm(1, 5, 2);                 // the second tap of a double confirm
        $this->assertSame(2.0, self::stock($db, 5));
        $svc->confirm(1, 6, 2);                 // changed her mind: stock moves, not doubles
        $this->assertSame([0.0, 2.0], [self::stock($db, 5), self::stock($db, 6)]);
        $this->assertSame(1, (int)$db->query("SELECT COUNT(*) FROM catalog_own_product_links")->fetchColumn());
        $this->assertSame(1, (int)$db->query("SELECT COUNT(*) FROM expense_line_own_choices")->fetchColumn());
    }

    public function testFillCannotOverwriteAChoiceMadeAfterItRead(): void
    {
        $db = self::db([5 => 'Compost Bark Mulch']);
        $db->exec("UPDATE products SET track_inventory = 1");
        $cat = self::cat($db, 'Compost Bark Mulch');
        self::line($db, 1, $cat);
        $svc = new LineProductLinkService($db);
        $m = new ReflectionMethod($svc, 'applyFill');
        $m->setAccessible(true);
        $svc->noteChoice(1, null);               // a person cleared it between the read and the write
        $this->assertFalse($m->invoke($svc, 1, 5, 1.0));
        $this->assertNull($db->query("SELECT product_id FROM expense_line_items WHERE id = 1")->fetchColumn());
        $this->assertSame(0.0, self::stock($db, 5));
        self::line($db, 2, $cat, 9);              // already linked by someone else
        $this->assertFalse($m->invoke($svc, 2, 5, 1.0));
        $this->assertSame(0.0, self::stock($db, 5));
    }

    public function testUnicodeNamesAreNotCollapsed(): void
    {
        $this->assertNotSame(LineProductLinkService::normalise('Café'), LineProductLinkService::normalise('Cafè'));
        $this->assertSame('café bar', LineProductLinkService::normalise('  CAFÉ,  Bar '));
        $db = self::db([5 => 'Cafè Mix']);
        $this->assertNotSame('linked', (new LineProductLinkService($db))->resolve(self::cat($db, 'Café Mix'))['state']);
    }

    public function testCommonNameOnlyIsASuggestion(): void
    {
        $db = self::db([5 => 'CBM']);
        $cat = self::cat($db, 'Compost Bark Mulch');
        $db->exec("UPDATE catalog_products SET common_names = 'CBM|Bark' WHERE id = $cat");
        $svc = new LineProductLinkService($db);
        $r = $svc->resolve($cat);
        $this->assertSame(['suggested', 5], [$r['state'], $r['product_id']]);
        self::line($db, 1, $cat);
        $this->assertSame(0, $svc->fillExpense(1));
    }

    public function testFillExpenseReadsLinesInBulkAndCapsThem(): void
    {
        $db = self::db([5 => 'Compost Bark Mulch']);
        $cat = self::cat($db, 'Compost Bark Mulch');
        for ($i = 1; $i <= LineProductLinkService::MAX_LINES + 5; $i++) self::line($db, $i, $cat);
        $this->assertSame(LineProductLinkService::MAX_LINES, (new LineProductLinkService($db))->fillExpense(1));
    }
}
