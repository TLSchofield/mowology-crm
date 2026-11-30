<?php

class ProductQuickAddService
{
    private PDO $db;
    /** @var array<string,bool> */
    private array $columnCache = [];

    public function __construct(PDO $db)
    {
        $this->db = $db;
    }

    public function formOptions(): array
    {
        try {
            $categories = $this->db->query('SELECT id, name FROM product_categories ORDER BY name')->fetchAll(PDO::FETCH_ASSOC);
            $units = $this->db->query('SELECT id, name, abbreviation FROM unit_types ORDER BY name')->fetchAll(PDO::FETCH_ASSOC);
            foreach ($categories as &$category) {
                $category['id'] = (int)$category['id'];
            }
            unset($category);
            foreach ($units as &$unit) {
                $unit['id'] = (int)$unit['id'];
            }
            unset($unit);
            return ['categories' => $categories, 'units' => $units];
        } catch (Throwable $e) {
            error_log('ProductQuickAddService::formOptions failed: ' . $e->getMessage());
            return ['categories' => [], 'units' => []];
        }
    }

    public function create(array $in, ?int $userId = null): array
    {
        try {
            // kind 'service' (default, the invoice screen's quick add) or 'product' (the phone's typed-in product:
            // price may be blank, an optional cost is kept). Both land in the one catalogue table.
            $kindIn = $in['kind'] ?? 'service';
            if ($kindIn === null || $kindIn === '') $kindIn = 'service';
            if (!in_array($kindIn, ['service', 'product'], true)) {
                return ['ok' => false, 'message' => 'That kind of item is not supported.'];
            }
            $kind = $kindIn;
            $noun = $kind === 'product' ? 'product' : 'service';
            $name = preg_replace('/\s+/u', ' ', trim((string)($in['name'] ?? '')));
            if ($name === '') {
                return ['ok' => false, 'message' => 'A ' . $noun . ' needs a name.'];
            }
            $name = mb_substr($name, 0, 255);

            $priceInput = $in['price'] ?? null;
            if ($kind === 'product' && ($priceInput === null || trim((string)$priceInput) === '')) {
                $priceInput = 0;   // a product you only use has no selling price yet
            }
            if ($priceInput === null || $priceInput === '' || !is_numeric($priceInput) || (float)$priceInput < 0) {
                return ['ok' => false, 'message' => 'Enter a price of 0 or more.'];
            }
            $price = round((float)$priceInput, 2);
            $cost = null;
            $costInput = $in['cost'] ?? null;
            if ($kind === 'product' && $costInput !== null && trim((string)$costInput) !== '') {
                if (!is_numeric($costInput) || (float)$costInput < 0) {
                    return ['ok' => false, 'message' => 'Enter a cost of 0 or more.'];
                }
                $cost = round((float)$costInput, 2);
            }
            $categoryId = $this->optionalId($in['category_id'] ?? null);
            $unitTypeId = $this->optionalId($in['unit_type_id'] ?? null);

            if ($categoryId !== null && !$this->exists('product_categories', $categoryId)) {
                return ['ok' => false, 'message' => 'That category no longer exists.'];
            }
            if ($unitTypeId !== null && !$this->exists('unit_types', $unitTypeId)) {
                return ['ok' => false, 'message' => 'That unit no longer exists.'];
            }

            // products.category_id / unit_type_id are NOT NULL on the live and tenant databases: a service saved with
            // none chosen failed ("Column 'category_id' cannot be null", 2026-11-29; 'unit_type_id' on the web, 2026-11-19).
            // Use the business's own general-purpose option, else its first one; none at all leaves it NULL as before.
            $categoryId = $categoryId ?? $this->defaultOptionId('product_categories', ['general', 'other', 'uncategorized', 'uncategorised']);
            $unitTypeId = $unitTypeId ?? $this->defaultOptionId('unit_types', ['each', 'ea', 'unit', 'service', 'visit']);

            $description = trim((string)($in['description'] ?? ''));
            $description = $description === '' ? null : mb_substr($description, 0, 2000);

            // Compare with whitespace collapsed and case folded on BOTH sides, so a stored
            // "Garden   Care" still blocks "garden care". The catalog is small; read it once.
            $wanted = mb_strtolower($name);
            $existingId = false;
            foreach ($this->db->query('SELECT id, name FROM products WHERE is_archived = 0')->fetchAll(PDO::FETCH_ASSOC) as $p) {
                if (mb_strtolower(preg_replace('/\s+/u', ' ', trim((string)$p['name']))) === $wanted) {
                    $existingId = (int)$p['id'];
                    break;
                }
            }
            if ($existingId !== false) {
                return [
                    'ok' => false,
                    'duplicate' => true,
                    'item' => $this->catalogRow((int)$existingId),
                    'message' => '"' . $name . '" is already in your catalogue.',
                ];
            }

            $columns = ['name', 'description', 'base_price', 'category_id', 'unit_type_id', 'is_archived'];
            $values = [$name, $description, $price, $categoryId, $unitTypeId, 0];
            // Optional columns, written only where they exist — the same set QboOnboardingService
            // gives a new service (taxable: services carry GST; created_by: who added it).
            if ($this->hasColumn('active')) {
                $columns[] = 'active';
                $values[] = 1;
            }
            if ($this->hasColumn('taxable')) {
                $columns[] = 'taxable';
                $values[] = 1;
            }
            if ($cost !== null && $this->hasColumn('base_cost')) {
                $columns[] = 'base_cost';
                $values[] = $cost;
            }
            if ($userId !== null && $userId > 0 && $this->hasColumn('created_by')) {
                $columns[] = 'created_by';
                $values[] = $userId;
            }
            $placeholders = implode(', ', array_fill(0, count($columns), '?'));
            $stmt = $this->db->prepare('INSERT INTO products (' . implode(', ', $columns) . ') VALUES (' . $placeholders . ')');
            $stmt->execute($values);
            $id = (int)$this->db->lastInsertId();

            // Two simultaneous saves of the same name can both pass the check above. The later row (higher id) removes
            // itself and reports the earlier one, so a double submit never leaves two.
            foreach ($this->db->query('SELECT id, name FROM products WHERE is_archived = 0 AND id < ' . $id)->fetchAll(PDO::FETCH_ASSOC) as $p) {
                if (mb_strtolower(preg_replace('/\s+/u', ' ', trim((string)$p['name']))) === $wanted) {
                    $this->db->prepare('DELETE FROM products WHERE id = ?')->execute([$id]);
                    return [
                        'ok' => false,
                        'duplicate' => true,
                        'item' => $this->catalogRow((int)$p['id']),
                        'message' => '"' . $name . '" is already in your catalogue.',
                    ];
                }
            }

            return [
                'ok' => true,
                'item' => $this->catalogRow($id),
                'message' => 'Added "' . $name . '" to ' . $noun . 's.',
            ];
        } catch (Throwable $e) {
            error_log('ProductQuickAddService::create failed: ' . $e->getMessage());
            // A business with no categories or units yet cannot save (the columns are NOT NULL): say what is missing.
            if (stripos($e->getMessage(), 'cannot be null') !== false && (stripos($e->getMessage(), 'category_id') !== false || stripos($e->getMessage(), 'unit_type_id') !== false)) {
                return ['ok' => false, 'message' => 'Add a category and a unit in Settings first, then save this again.'];
            }
            return ['ok' => false, 'message' => 'Could not save that ' . ((isset($kind) && $kind === 'product') ? 'product' : 'service') . '.'];
        }
    }

    /** The id of the preferred general-purpose row of an option table (by name, then abbreviation), else its first row, else null. */
    private function defaultOptionId(string $table, array $preferred): ?int
    {
        if (!in_array($table, ['product_categories', 'unit_types'], true)) {
            return null;
        }
        try {
            $rows = $this->db->query('SELECT * FROM ' . $table . ' ORDER BY id ASC')->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            return null;
        }
        if (!$rows) {
            // A brand-new business has no categories or units yet and the phone has no Settings screen for them:
            // create one plain, trade-neutral default so the first service can be saved at all.
            try {
                if ($table === 'product_categories') {
                    $this->db->prepare('INSERT INTO product_categories (name) VALUES (?)')->execute(['General']);
                } else {
                    $this->db->prepare('INSERT INTO unit_types (name, abbreviation) VALUES (?, ?)')->execute(['Each', 'ea']);
                }
                return (int)$this->db->lastInsertId();
            } catch (Throwable $e) {
                error_log('ProductQuickAddService: could not create a default for ' . $table . ': ' . $e->getMessage());
                return null;
            }
        }
        // The preference list is in order of preference: "General" beats "Other" whatever their ids.
        foreach ($preferred as $want) {
            foreach ($rows as $r) {
                foreach (['name', 'abbreviation'] as $field) {
                    if (isset($r[$field]) && mb_strtolower(trim((string)$r[$field])) === $want) {
                        return (int)$r['id'];
                    }
                }
            }
        }
        return (int)$rows[0]['id'];
    }

    private function optionalId($value): ?int
    {
        if ($value === null || $value === '' || $value === 0 || $value === '0') {
            return null;
        }
        if ((is_int($value) && $value > 0) || (is_string($value) && preg_match('/^[1-9]\d*$/', $value))) {
            return (int)$value;
        }
        return -1;
    }

    private function exists(string $table, int $id): bool
    {
        $stmt = $this->db->prepare('SELECT id FROM ' . $table . ' WHERE id = ? LIMIT 1');
        $stmt->execute([$id]);
        return $stmt->fetchColumn() !== false;
    }

    private function hasColumn(string $column): bool
    {
        if (!preg_match('/^[a-z_]+$/', $column)) {
            return false;
        }
        if (!array_key_exists($column, $this->columnCache)) {
            try {
                $this->db->query('SELECT ' . $column . ' FROM products LIMIT 0');
                $this->columnCache[$column] = true;
            } catch (Throwable $e) {
                $this->columnCache[$column] = false;
            }
        }
        return $this->columnCache[$column];
    }

    private function catalogRow(int $id): array
    {
        $stmt = $this->db->prepare("\n            SELECT p.id, p.name, p.description, p.base_price,\n                   c.name AS category_name, u.abbreviation AS unit_abbreviation\n            FROM products p\n            LEFT JOIN product_categories c ON p.category_id = c.id\n            LEFT JOIN unit_types u ON p.unit_type_id = u.id\n            WHERE p.id = ?\n        ");
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $row['id'] = (int)$row['id'];
        return $row;
    }
}
