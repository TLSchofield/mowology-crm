<?php
/**
 * LineProductLinkService — a receipt line matched to the shared supplier catalogue also gets the business's OWN
 * product (products table) when that is clear (Tim, 2026-12-02). Migration 1472.
 *
 * resolve(catalogProductId), in order:
 *   1. a stored link (catalog_own_product_links)                                   → linked
 *   2. the catalogue name (or a common name) equals an own product's name, once    → linked, stored as 'exact'
 *   3. one own product clearly most alike (word overlap ≥ SUGGEST_AT, ≥ MARGIN ahead) → suggested (never applied by itself)
 *   4. otherwise                                                                    → none
 * fillLine()/fillExpense() apply only a 'linked' answer, and only to a line with no own product and no hand choice.
 * confirm() is a person's "yes": it sets the line, notes the choice, and teaches the catalogue → product link.
 * noteChoice() is called by ExpenseLineItemService::link() so a hand link or unlink is never overwritten.
 * Tenant-neutral. Global-namespace service: require_once the file.
 */
require_once __DIR__ . '/ReceiptCatalogService.php';

class LineProductLinkService
{
    public const SUGGEST_AT = 0.6;
    public const MARGIN = 0.2;

    private PDO $db;
    /** @var ?array<int, array{id: int, name: string, norm: string, tokens: string[]}> */
    private ?array $own = null;
    private ?bool $ready = null;

    public function __construct(PDO $db)
    {
        $this->db = $db;
    }

    public function ready(): bool
    {
        if ($this->ready !== null) return $this->ready;
        try {
            $this->db->query("SELECT 1 FROM catalog_own_product_links LIMIT 1");
            $this->db->query("SELECT 1 FROM expense_line_own_choices LIMIT 1");
            return $this->ready = true;
        } catch (Throwable $e) {
            return $this->ready = false;
        }
    }

    /** Lower case, letters and digits only, one space between words. PURE. */
    public static function normalise(string $s): string
    {
        return trim(preg_replace('/\s+/', ' ', preg_replace('/[^a-z0-9]+/', ' ', strtolower($s))));
    }

    /**
     * How alike two names are by words: the larger share of one name's words found in the other. PURE.
     * @param string[] $a @param string[] $b
     */
    public static function overlap(array $a, array $b): float
    {
        $a = array_values(array_unique($a));
        $b = array_values(array_unique($b));
        if (!$a || !$b) return 0.0;
        $both = count(array_intersect($a, $b));
        return max($both / count($a), $both / count($b));
    }

    /**
     * What the business's own product is for a catalogue product.
     * @return array{state: string, product_id?: int, name?: string, source?: string}
     */
    public function resolve(int $catalogProductId, bool $store = true): array
    {
        $none = ['state' => 'none'];
        if (!$this->ready() || $catalogProductId <= 0) return $none;
        $s = $this->db->prepare("SELECT l.product_id, l.source, p.name FROM catalog_own_product_links l
                                 JOIN products p ON p.id = l.product_id WHERE l.catalog_product_id = ? AND p.is_archived = 0");
        $s->execute([$catalogProductId]);
        if ($r = $s->fetch(PDO::FETCH_ASSOC)) {
            return ['state' => 'linked', 'product_id' => (int)$r['product_id'], 'name' => (string)$r['name'], 'source' => (string)$r['source']];
        }
        $c = $this->db->prepare("SELECT canonical_name, common_names FROM catalog_products WHERE id = ?");
        $c->execute([$catalogProductId]);
        $cat = $c->fetch(PDO::FETCH_ASSOC);
        if (!$cat) return $none;

        $names = array_filter(array_merge([(string)$cat['canonical_name']], explode('|', (string)$cat['common_names'])), 'strlen');
        $norms = array_values(array_filter(array_map([self::class, 'normalise'], $names), 'strlen'));
        $own = $this->ownProducts();
        $exact = [];
        foreach ($own as $p) if ($p['norm'] !== '' && in_array($p['norm'], $norms, true)) $exact[] = $p;
        if (count($exact) === 1) {
            if ($store) $this->remember($catalogProductId, $exact[0]['id'], 'exact', null);
            return ['state' => 'linked', 'product_id' => $exact[0]['id'], 'name' => $exact[0]['name'], 'source' => 'exact'];
        }
        if (count($exact) > 1) return $none;   // two products with the same name: a person picks

        $want = ReceiptCatalogService::tokens((string)$cat['canonical_name']);
        $scored = [];
        foreach ($own as $p) {
            $sc = self::overlap($want, $p['tokens']);
            if ($sc >= self::SUGGEST_AT) $scored[] = ['p' => $p, 'score' => $sc];
        }
        usort($scored, static fn($x, $y) => $y['score'] <=> $x['score']);
        if (!$scored) return $none;
        $next = $scored[1]['score'] ?? 0.0;
        if ($scored[0]['score'] - $next < self::MARGIN) return $none;
        return ['state' => 'suggested', 'product_id' => $scored[0]['p']['id'], 'name' => $scored[0]['p']['name']];
    }

    /**
     * What the editor shows for each saved line of a receipt: its own product, or the one to suggest. Reads only.
     * @return array<int, array{state: string, product_id?: int, name?: string, declined?: bool}> keyed by line id
     */
    public function forExpense(int $expenseId): array
    {
        if (!$this->ready()) return [];
        $s = $this->db->prepare("SELECT l.id, l.product_id, l.catalog_product_id, p.name AS own_name, c.line_item_id AS chosen
                                 FROM expense_line_items l LEFT JOIN products p ON p.id = l.product_id
                                 LEFT JOIN expense_line_own_choices c ON c.line_item_id = l.id WHERE l.expense_id = ?");
        $s->execute([$expenseId]);
        $out = [];
        foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (!empty($r['product_id'])) { $out[(int)$r['id']] = ['state' => 'linked', 'product_id' => (int)$r['product_id'], 'name' => (string)$r['own_name']]; continue; }
            if (!empty($r['chosen']) || empty($r['catalog_product_id'])) { $out[(int)$r['id']] = ['state' => 'none', 'declined' => !empty($r['chosen'])]; continue; }
            $x = $this->resolve((int)$r['catalog_product_id'], false);
            // 'linked' with no own product yet = about to fill (a stored link the line has not taken): offer it as a one-tap too.
            $out[(int)$r['id']] = $x['state'] === 'linked' ? ['state' => 'suggested'] + $x : $x;
        }
        return $out;
    }

    /** Fill one line's empty own-product link from its catalogue product, when the answer is 'linked'. True when it did. */
    public function fillLine(int $lineId): bool
    {
        if (!$this->ready()) return false;
        $s = $this->db->prepare("SELECT l.id, l.product_id, l.catalog_product_id, l.quantity FROM expense_line_items l
                                 LEFT JOIN expense_line_own_choices c ON c.line_item_id = l.id
                                 WHERE l.id = ? AND c.line_item_id IS NULL");
        $s->execute([$lineId]);
        $l = $s->fetch(PDO::FETCH_ASSOC);
        if (!$l || !empty($l['product_id']) || empty($l['catalog_product_id'])) return false;
        $r = $this->resolve((int)$l['catalog_product_id']);
        if ($r['state'] !== 'linked') return false;
        $this->setLine((int)$l['id'], null, (int)$r['product_id'], (float)($l['quantity'] ?? 1));
        return true;
    }

    /** Fill every eligible line of a receipt. Returns how many were linked. */
    public function fillExpense(int $expenseId): int
    {
        if (!$this->ready()) return 0;
        $s = $this->db->prepare("SELECT id FROM expense_line_items WHERE expense_id = ? AND product_id IS NULL AND catalog_product_id IS NOT NULL");
        $s->execute([$expenseId]);
        $n = 0;
        foreach ($s->fetchAll(PDO::FETCH_COLUMN) as $id) if ($this->fillLine((int)$id)) $n++;
        return $n;
    }

    /** A person's "yes, this is my product": sets the line, notes the choice, teaches the catalogue → product link. */
    public function confirm(int $lineId, int $productId, ?int $userId = null): array
    {
        if (!$this->ready()) return ['ok' => false, 'message' => 'Not set up yet.'];
        $p = $this->db->prepare("SELECT id, name FROM products WHERE id = ? AND is_archived = 0");
        $p->execute([$productId]);
        $prod = $p->fetch(PDO::FETCH_ASSOC);
        $l = $this->db->prepare("SELECT id, product_id, catalog_product_id, quantity FROM expense_line_items WHERE id = ?");
        $l->execute([$lineId]);
        $line = $l->fetch(PDO::FETCH_ASSOC);
        if (!$prod || !$line) return ['ok' => false, 'message' => 'That line or product is gone.'];
        $this->setLine($lineId, !empty($line['product_id']) ? (int)$line['product_id'] : null, $productId, (float)($line['quantity'] ?? 1));
        $this->noteChoice($lineId, $productId, $userId);
        if (!empty($line['catalog_product_id'])) $this->remember((int)$line['catalog_product_id'], $productId, 'confirmed', $userId);
        return ['ok' => true, 'product' => ['id' => (int)$prod['id'], 'name' => (string)$prod['name']]];
    }

    /** A person set (or cleared, null) a line's own product: remember it so nothing fills it by itself later. */
    public function noteChoice(int $lineId, ?int $productId, ?int $userId = null): void
    {
        if (!$this->ready()) return;
        $has = $this->db->prepare("SELECT 1 FROM expense_line_own_choices WHERE line_item_id = ?");
        $has->execute([$lineId]);
        if ($has->fetchColumn()) {
            $this->db->prepare("UPDATE expense_line_own_choices SET product_id = ?, chosen_by = ? WHERE line_item_id = ?")->execute([$productId, $userId, $lineId]);
        } else {
            $this->db->prepare("INSERT INTO expense_line_own_choices (line_item_id, product_id, chosen_by) VALUES (?, ?, ?)")->execute([$lineId, $productId, $userId]);
        }
    }

    /** Store (or replace) the catalogue → own product link. */
    private function remember(int $catalogProductId, int $productId, string $source, ?int $by): void
    {
        $has = $this->db->prepare("SELECT id FROM catalog_own_product_links WHERE catalog_product_id = ?");
        $has->execute([$catalogProductId]);
        if ($id = $has->fetchColumn()) {
            $this->db->prepare("UPDATE catalog_own_product_links SET product_id = ?, source = ?, created_by = ? WHERE id = ?")->execute([$productId, $source, $by, $id]);
        } else {
            $this->db->prepare("INSERT INTO catalog_own_product_links (catalog_product_id, product_id, source, created_by) VALUES (?, ?, ?, ?)")
                     ->execute([$catalogProductId, $productId, $source, $by]);
        }
    }

    /** Move a line's own product; stock follows the link like ExpenseLineItemService::link. */
    private function setLine(int $lineId, ?int $oldProductId, int $newProductId, float $qty): void
    {
        $own = !$this->db->inTransaction();
        if ($own) $this->db->beginTransaction();
        try {
            $stock = function_exists('updateProductInventory');
            if ($oldProductId && $stock) updateProductInventory($this->db, $oldProductId, -$qty);
            $this->db->prepare("UPDATE expense_line_items SET product_id = ? WHERE id = ?")->execute([$newProductId, $lineId]);
            if ($stock) updateProductInventory($this->db, $newProductId, $qty);
            if ($own) $this->db->commit();
        } catch (Throwable $e) {
            if ($own && $this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }

    /** The business's own products with their words, read once. */
    private function ownProducts(): array
    {
        if ($this->own === null) {
            $this->own = [];
            $rows = $this->db->query("SELECT id, name FROM products WHERE is_archived = 0 ORDER BY id LIMIT 5000")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as $r) {
                $this->own[] = ['id' => (int)$r['id'], 'name' => (string)$r['name'], 'norm' => self::normalise((string)$r['name']),
                                'tokens' => ReceiptCatalogService::tokens((string)$r['name'])];
            }
        }
        return $this->own;
    }
}
