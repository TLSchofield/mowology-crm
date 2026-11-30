<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

class ProductQuickAddServiceTest extends TestCase
{
    private function db(bool $withActive = true): PDO
    {
        $db = new PDO('sqlite::memory:');
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $active = $withActive ? ', active INTEGER DEFAULT 1' : '';
        $db->exec('CREATE TABLE products (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, description TEXT, base_price NUMERIC, category_id INTEGER, unit_type_id INTEGER, is_archived INTEGER DEFAULT 0, display_order INTEGER DEFAULT 0' . $active . ')');
        $db->exec('CREATE TABLE product_categories (id INTEGER PRIMARY KEY, name TEXT)');
        $db->exec('CREATE TABLE unit_types (id INTEGER PRIMARY KEY, name TEXT, abbreviation TEXT)');
        return $db;
    }

    public function test_creates_product_and_returns_catalog_row(): void
    {
        $db = $this->db();
        $db->exec("INSERT INTO product_categories VALUES (1, 'Grounds')");
        $db->exec("INSERT INTO unit_types VALUES (2, 'Hours', 'hr')");
        $result = (new ProductQuickAddService($db))->create(['name' => 'Garden care', 'price' => '24.567', 'category_id' => 1, 'unit_type_id' => 2, 'description' => 'Care visit']);
        $this->assertTrue($result['ok']);
        $this->assertSame('Grounds', $result['item']['category_name']);
        $this->assertSame('hr', $result['item']['unit_abbreviation']);
        $row = $db->query('SELECT * FROM products')->fetch();
        $this->assertEquals(24.57, $row['base_price']);
        $this->assertSame(0, (int)$row['is_archived']);
        $this->assertSame(1, (int)$row['active']);
    }

    public function test_sets_taxable_and_created_by_only_where_the_columns_exist(): void
    {
        $db = $this->db();
        $db->exec('ALTER TABLE products ADD COLUMN taxable INTEGER DEFAULT 0');
        $db->exec('ALTER TABLE products ADD COLUMN created_by INTEGER');
        $result = (new ProductQuickAddService($db))->create(['name' => 'Hedge trim', 'price' => 40], 7);
        $this->assertTrue($result['ok']);
        $row = $db->query('SELECT taxable, created_by FROM products')->fetch();
        $this->assertSame(1, (int)$row['taxable']);
        $this->assertSame(7, (int)$row['created_by']);

        // Without those columns (the default test table) the insert still works.
        $plain = $this->db();
        $this->assertTrue((new ProductQuickAddService($plain))->create(['name' => 'Hedge trim', 'price' => 40], 7)['ok']);
    }

    public function test_duplicate_check_collapses_spaces_in_stored_names_too(): void
    {
        $db = $this->db();
        $db->exec("INSERT INTO products (name, base_price, is_archived) VALUES ('Garden   Care', 10, 0)");
        $result = (new ProductQuickAddService($db))->create(['name' => 'garden care', 'price' => 12]);
        $this->assertTrue($result['duplicate']);
        $this->assertSame(1, (int)$db->query('SELECT COUNT(*) FROM products')->fetchColumn());
    }

    public function test_duplicate_name_is_case_and_space_insensitive(): void
    {
        $db = $this->db();
        $db->exec("INSERT INTO products (name, base_price, is_archived) VALUES ('Garden Care', 10, 0)");
        $result = (new ProductQuickAddService($db))->create(['name' => '  garden   care ', 'price' => 12]);
        $this->assertFalse($result['ok']);
        $this->assertTrue($result['duplicate']);
        $this->assertSame('Garden Care', $result['item']['name']);
        $this->assertSame(1, (int)$db->query('SELECT COUNT(*) FROM products')->fetchColumn());
    }

    public function test_archived_product_does_not_block_creation(): void
    {
        $db = $this->db();
        $db->exec("INSERT INTO products (name, base_price, is_archived) VALUES ('Garden Care', 10, 1)");
        $result = (new ProductQuickAddService($db))->create(['name' => 'garden care', 'price' => 12]);
        $this->assertTrue($result['ok']);
        $this->assertSame(2, (int)$db->query('SELECT COUNT(*) FROM products')->fetchColumn());
    }

    public function test_invalid_name_and_prices_insert_nothing(): void
    {
        $db = $this->db();
        $service = new ProductQuickAddService($db);
        $this->assertSame('A service needs a name.', $service->create(['name' => " \t ", 'price' => 1])['message']);
        $this->assertSame('Enter a price of 0 or more.', $service->create(['name' => 'A', 'price' => -1])['message']);
        $this->assertSame('Enter a price of 0 or more.', $service->create(['name' => 'B', 'price' => 'nope'])['message']);
        $this->assertSame(0, (int)$db->query('SELECT COUNT(*) FROM products')->fetchColumn());
    }

    public function test_unknown_category_and_unit_are_rejected(): void
    {
        $db = $this->db();
        $service = new ProductQuickAddService($db);
        $this->assertSame('That category no longer exists.', $service->create(['name' => 'A', 'price' => 1, 'category_id' => 99])['message']);
        $this->assertSame('That unit no longer exists.', $service->create(['name' => 'B', 'price' => 1, 'unit_type_id' => 99])['message']);
        $this->assertSame(0, (int)$db->query('SELECT COUNT(*) FROM products')->fetchColumn());
    }

    public function test_works_without_active_column(): void
    {
        $db = $this->db(false);
        $result = (new ProductQuickAddService($db))->create(['name' => 'Garden care', 'price' => 10]);
        $this->assertTrue($result['ok']);
        $this->assertSame('Garden care', $db->query('SELECT name FROM products')->fetchColumn());
    }

    public function test_form_options_are_sorted_and_missing_tables_return_empty(): void
    {
        $db = $this->db();
        $db->exec("INSERT INTO product_categories VALUES (1, 'Zeta'), (2, 'Alpha')");
        $db->exec("INSERT INTO unit_types VALUES (1, 'Visits', 'visit'), (2, 'Hours', 'hr')");
        $result = (new ProductQuickAddService($db))->formOptions();
        $this->assertSame(['Alpha', 'Zeta'], array_column($result['categories'], 'name'));
        $this->assertSame(['Hours', 'Visits'], array_column($result['units'], 'name'));

        $missing = new PDO('sqlite::memory:');
        $missing->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->assertSame(['categories' => [], 'units' => []], (new ProductQuickAddService($missing))->formOptions());
    }

    public function test_a_typed_in_product_may_have_no_price_and_keeps_its_cost(): void
    {
        $db = $this->db();
        $db->exec('ALTER TABLE products ADD COLUMN base_cost NUMERIC');
        $result = (new ProductQuickAddService($db))->create(['kind' => 'product', 'name' => 'Bark mulch', 'price' => '', 'cost' => '12.345']);
        $this->assertTrue($result['ok']);
        $this->assertSame('Added "Bark mulch" to products.', $result['message']);
        $row = $db->query('SELECT base_price, base_cost FROM products')->fetch();
        $this->assertEquals(0, $row['base_price']);
        $this->assertEquals(12.35, $row['base_cost']);
    }

    public function test_a_service_still_needs_a_price_and_ignores_cost(): void
    {
        $db = $this->db();
        $db->exec('ALTER TABLE products ADD COLUMN base_cost NUMERIC');
        $service = new ProductQuickAddService($db);
        $this->assertSame('Enter a price of 0 or more.', $service->create(['name' => 'Visit', 'price' => ''])['message']);
        $this->assertTrue($service->create(['name' => 'Visit', 'price' => 30, 'cost' => 5])['ok']);
        $this->assertNull($db->query('SELECT base_cost FROM products')->fetchColumn());
    }

    public function test_product_rejects_a_bad_cost_and_names_itself_in_the_name_error(): void
    {
        $db = $this->db();
        $service = new ProductQuickAddService($db);
        $this->assertSame('A product needs a name.', $service->create(['kind' => 'product', 'name' => ' '])['message']);
        $this->assertSame('Enter a cost of 0 or more.', $service->create(['kind' => 'product', 'name' => 'Soil', 'cost' => '-2'])['message']);
        $this->assertSame(0, (int)$db->query('SELECT COUNT(*) FROM products')->fetchColumn());
    }

    public function test_an_unknown_kind_is_rejected_not_turned_into_a_service(): void
    {
        $db = $this->db();
        $result = (new ProductQuickAddService($db))->create(['kind' => 'Product', 'name' => 'Fertilizer', 'price' => 20, 'cost' => 10]);
        $this->assertFalse($result['ok']);
        $this->assertSame('That kind of item is not supported.', $result['message']);
        $this->assertSame(0, (int)$db->query('SELECT COUNT(*) FROM products')->fetchColumn());
    }
    public function test_no_category_or_unit_chosen_uses_the_businesss_general_option_not_null(): void
    {
        // Live databases refuse a NULL category/unit (2026-11-29); the service picks a default instead.
        $db = $this->db();
        $db->exec("INSERT INTO product_categories VALUES (1, 'Grounds'), (3, 'General')");
        $db->exec("INSERT INTO unit_types VALUES (2, 'Hours', 'hr'), (4, 'Each', 'ea')");
        $this->assertTrue((new ProductQuickAddService($db))->create(['name' => 'Mowing visit', 'price' => 50])['ok']);
        $row = $db->query("SELECT category_id, unit_type_id FROM products WHERE name = 'Mowing visit'")->fetch();
        $this->assertSame(3, (int)$row['category_id']);
        $this->assertSame(4, (int)$row['unit_type_id']);
    }

    public function test_without_a_general_option_the_first_one_is_used_and_an_explicit_choice_still_wins(): void
    {
        $db = $this->db();
        $db->exec("INSERT INTO product_categories VALUES (5, 'Grounds'), (6, 'Trees')");
        $db->exec("INSERT INTO unit_types VALUES (7, 'Hours', 'hr')");
        $service = new ProductQuickAddService($db);
        $this->assertTrue($service->create(['name' => 'Pruning', 'price' => 80])['ok']);
        $row = $db->query("SELECT category_id, unit_type_id FROM products WHERE name = 'Pruning'")->fetch();
        $this->assertSame(5, (int)$row['category_id']);
        $this->assertSame(7, (int)$row['unit_type_id']);
        $this->assertTrue($service->create(['name' => 'Tree work', 'price' => 90, 'category_id' => 6])['ok']);
        $this->assertSame(6, (int)$db->query("SELECT category_id FROM products WHERE name = 'Tree work'")->fetchColumn());
    }

    public function test_a_new_business_with_no_categories_or_units_gets_a_plain_default_created(): void
    {
        $db = $this->db();
        $this->assertTrue((new ProductQuickAddService($db))->create(['name' => 'Odd job', 'price' => 20])['ok']);
        $row = $db->query("SELECT category_id, unit_type_id FROM products WHERE name = 'Odd job'")->fetch();
        $this->assertSame('General', $db->query('SELECT name FROM product_categories WHERE id = ' . (int)$row['category_id'])->fetchColumn());
        $this->assertSame('Each', $db->query('SELECT name FROM unit_types WHERE id = ' . (int)$row['unit_type_id'])->fetchColumn());
        // A second service reuses them; it does not create more.
        $this->assertTrue((new ProductQuickAddService($db))->create(['name' => 'Another job', 'price' => 30])['ok']);
        $this->assertSame(1, (int)$db->query('SELECT COUNT(*) FROM product_categories')->fetchColumn());
        $this->assertSame(1, (int)$db->query('SELECT COUNT(*) FROM unit_types')->fetchColumn());
    }
    public function test_general_beats_other_whatever_the_ids_and_the_first_row_is_the_last_resort(): void
    {
        $db = $this->db();
        $db->exec("INSERT INTO product_categories VALUES (1, 'Other'), (2, 'General')");
        $db->exec("INSERT INTO unit_types VALUES (1, 'Service', 'svc'), (2, 'Each', 'ea')");
        $this->assertTrue((new ProductQuickAddService($db))->create(['name' => 'Gutter clean', 'price' => 70])['ok']);
        $row = $db->query("SELECT category_id, unit_type_id FROM products WHERE name = 'Gutter clean'")->fetch();
        $this->assertSame(2, (int)$row['category_id']);
        $this->assertSame(2, (int)$row['unit_type_id']);
    }
}
