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
    /** Lines looked at per receipt save. */
    public const MAX_LINES = 60;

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

    /** Lower case (any alphabet), letters and digits only, one space between words. PURE. */
    public static function normalise(string $s): string
    {
        return trim(preg_replace('/\s+/u', ' ', preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower($s, 'UTF-8'))));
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
        return $this->resolveMany([$catalogProductId], $store)[$catalogProductId] ?? ['state' => 'none'];
    }

    /**
     * resolve() for several catalogue products with one query for the stored links and one for the catalogue rows.
     * Only the catalogue's canonical name auto-links; a common name or a close wording is a suggestion.
     * @param int[] $ids
     * @return array<int, array{state: string, product_id?: int, name?: string, source?: string}> keyed by catalogue product id
     */
    public function resolveMany(array $ids, bool $store = true): array
    {
        $out = [];
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn($i) => $i > 0)));
        foreach ($ids as $i) $out[$i] = ['state' => 'none'];
        if (!$ids || !$this->ready()) return $out;
        $in = implode(',', array_fill(0, count($ids), '?'));
        $s = $this->db->prepare("SELECT l.catalog_product_id, l.product_id, l.source, p.name FROM catalog_own_product_links l
                                 JOIN products p ON p.id = l.product_id WHERE l.catalog_product_id IN ($in) AND p.is_archived = 0");
        $s->execute($ids);
        foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[(int)$r['catalog_product_id']] = ['state' => 'linked', 'product_id' => (int)$r['product_id'], 'name' => (string)$r['name'], 'source' => (string)$r['source']];
        }
        $todo = array_values(array_filter($ids, static fn($i) => $out[$i]['state'] === 'none'));
        if (!$todo) return $out;
        $in = implode(',', array_fill(0, count($todo), '?'));
        $c = $this->db->prepare("SELECT id, canonical_name, common_names FROM catalog_products WHERE id IN ($in)");
        $c->execute($todo);
        $own = $this->ownProducts();
        foreach ($c->fetchAll(PDO::FETCH_ASSOC) as $cat) {
            $id = (int)$cat['id'];
            $canon = self::normalise((string)$cat['canonical_name']);
            $commons = array_values(array_filter(array_map([self::class, 'normalise'], explode('|', (string)$cat['common_names'])), 'strlen'));
            $exact = [];
            $viaCommon = [];
            foreach ($own as $p) {
                if ($p['norm'] === '') continue;
                if ($p['norm'] === $canon) $exact[] = $p;
                elseif (in_array($p['norm'], $commons, true)) $viaCommon[] = $p;
            }
            if (count($exact) === 1) {
                if ($store) $this->remember($id, $exact[0]['id'], 'exact', null);
                $out[$id] = ['state' => 'linked', 'product_id' => $exact[0]['id'], 'name' => $exact[0]['name'], 'source' => 'exact'];
                continue;
            }
            if (count($exact) > 1) continue;   // two products with the same name: a person picks
            if (count($viaCommon) === 1) {      // a common name is only a likely match: one tap to confirm
                $out[$id] = ['state' => 'suggested', 'product_id' => $viaCommon[0]['id'], 'name' => $viaCommon[0]['name']];
                continue;
            }
            $want = ReceiptCatalogService::tokens((string)$cat['canonical_name']);
            $scored = [];
            foreach ($own as $p) {
                $sc = self::overlap($want, $p['tokens']);
                if ($sc >= self::SUGGEST_AT) $scored[] = ['p' => $p, 'score' => $sc];
            }
            usort($scored, static fn($x, $y) => $y['score'] <=> $x['score']);
            if (!$scored) continue;
            $next = $scored[1]['score'] ?? 0.0;
            if ($scored[0]['score'] - $next < self::MARGIN) continue;
            $out[$id] = ['state' => 'suggested', 'product_id' => $scored[0]['p']['id'], 'name' => $scored[0]['p']['name']];
        }
        return $out;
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
        $rows = $s->fetchAll(PDO::FETCH_ASSOC);
        $ask = [];
        foreach ($rows as $r) if (empty($r['product_id']) && empty($r['chosen']) && !empty($r['catalog_product_id'])) $ask[] = (int)$r['catalog_product_id'];
        $res = $this->resolveMany($ask, false);
        foreach ($rows as $r) {
            $id = (int)$r['id'];
            if (!empty($r['product_id'])) { $out[$id] = ['state' => 'linked', 'product_id' => (int)$r['product_id'], 'name' => (string)$r['own_name']]; continue; }
            if (!empty($r['chosen']) || empty($r['catalog_product_id'])) { $out[$id] = ['state' => 'none', 'declined' => !empty($r['chosen'])]; continue; }
            $x = $res[(int)$r['catalog_product_id']] ?? ['state' => 'none'];
            // 'linked' with no own product yet = a stored link this line has not taken: offer it as a one-tap too.
            $out[$id] = $x['state'] === 'linked' ? ['state' => 'suggested'] + $x : $x;
        }
        return $out;
    }

    /** Fill one line's empty own-product link from its catalogue product, when the answer is 'linked'. True when it did. */
    public function fillLine(int $lineId): bool
    {
        if (!$this->ready()) return false;
        $s = $this->db->prepare("SELECT id, product_id, catalog_product_id, quantity FROM expense_line_items WHERE id = ?");
        $s->execute([$lineId]);
        $l = $s->fetch(PDO::FETCH_ASSOC);
        if (!$l || !empty($l['product_id']) || empty($l['catalog_product_id'])) return false;
        $r = $this->resolve((int)$l['catalog_product_id']);
        return $r['state'] === 'linked' && $this->applyFill((int)$l['id'], (int)$r['product_id'], (float)($l['quantity'] ?? 1));
    }

    /** Fill the eligible lines of a receipt (the first MAX_LINES). Returns how many were linked. */
    public function fillExpense(int $expenseId): int
    {
        if (!$this->ready()) return 0;
        $s = $this->db->prepare("SELECT l.id, l.catalog_product_id, l.quantity FROM expense_line_items l
                                 WHERE l.expense_id = ? AND l.product_id IS NULL AND l.catalog_product_id IS NOT NULL
                                   AND NOT EXISTS (SELECT 1 FROM expense_line_own_choices c WHERE c.line_item_id = l.id)
                                 ORDER BY l.id LIMIT " . self::MAX_LINES);
        $s->execute([$expenseId]);
        $lines = $s->fetchAll(PDO::FETCH_ASSOC);
        if (!$lines) return 0;
        $res = $this->resolveMany(array_column($lines, 'catalog_product_id'));
        $n = 0;
        foreach ($lines as $l) {
            $r = $res[(int)$l['catalog_product_id']] ?? ['state' => 'none'];
            if ($r['state'] === 'linked' && $this->applyFill((int)$l['id'], (int)$r['product_id'], (float)($l['quantity'] ?? 1))) $n++;
        }
        return $n;
    }

    /** A person's "yes, this is my product": one locked step sets the line (stock follows), notes the choice, teaches the catalogue link. */
    public function confirm(int $lineId, int $productId, ?int $userId = null): array
    {
        if (!$this->ready()) return ['ok' => false, 'message' => 'Not set up yet.'];
        $p = $this->db->prepare("SELECT id, name FROM products WHERE id = ? AND is_archived = 0");
        $p->execute([$productId]);
        $prod = $p->fetch(PDO::FETCH_ASSOC);
        $l = $this->db->prepare("SELECT catalog_product_id FROM expense_line_items WHERE id = ?");
        $l->execute([$lineId]);
        $line = $l->fetch(PDO::FETCH_ASSOC);
        if (!$prod || !$line) return ['ok' => false, 'message' => 'That line or product is gone.'];
        require_once __DIR__ . '/ExpenseLineItemService.php';
        $catalogId = (int)($line['catalog_product_id'] ?? 0);
        (new ExpenseLineItemService($this->db))->moveOwnProduct($lineId, $productId, $userId, function () use ($catalogId, $productId, $userId): void {
            if ($catalogId > 0) $this->remember($catalogId, $productId, 'confirmed', $userId);
        });
        return ['ok' => true, 'product' => ['id' => (int)$prod['id'], 'name' => (string)$prod['name']]];
    }

    /** A person set (or cleared, null) a line's own product: remember it so nothing fills it by itself later. Safe inside a transaction. */
    public function noteChoice(int $lineId, ?int $productId, ?int $userId = null): void
    {
        if (!$this->ready()) return;
        $this->upsert('expense_line_own_choices', ['line_item_id' => $lineId, 'product_id' => $productId, 'chosen_by' => $userId], 'line_item_id', ['product_id', 'chosen_by']);
    }

    /** Store (or replace) the catalogue → own product link. */
    private function remember(int $catalogProductId, int $productId, string $source, ?int $by): void
    {
        $this->upsert('catalog_own_product_links', ['catalog_product_id' => $catalogProductId, 'product_id' => $productId, 'source' => $source, 'created_by' => $by],
                      'catalog_product_id', ['product_id', 'source', 'created_by']);
    }

    /** One-statement insert-or-update on a unique key: two people at once cannot trip it. Table and column names are fixed in this file. */
    private function upsert(string $table, array $row, string $key, array $update): void
    {
        $cols = array_keys($row);
        $sql = "INSERT INTO $table (" . implode(', ', $cols) . ') VALUES (' . implode(', ', array_fill(0, count($cols), '?')) . ') ';
        $set = [];
        if ($this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
            foreach ($update as $c) $set[] = "$c = VALUES($c)";
            $sql .= 'ON DUPLICATE KEY UPDATE ' . implode(', ', $set);
        } else {
            foreach ($update as $c) $set[] = "$c = excluded.$c";
            $sql .= "ON CONFLICT($key) DO UPDATE SET " . implode(', ', $set);
        }
        $this->db->prepare($sql)->execute(array_values($row));
    }

    /** The automatic fill: only a line that still has no own product and no hand choice, decided in the UPDATE itself. */
    private function applyFill(int $lineId, int $productId, float $qty): bool
    {
        $own = !$this->db->inTransaction();
        if ($own) $this->db->beginTransaction();
        try {
            $u = $this->db->prepare("UPDATE expense_line_items SET product_id = ? WHERE id = ? AND product_id IS NULL
                                     AND NOT EXISTS (SELECT 1 FROM expense_line_own_choices WHERE line_item_id = ?)");
            $u->execute([$productId, $lineId, $lineId]);
            $did = $u->rowCount() === 1;
            if ($did && function_exists('updateProductInventory')) updateProductInventory($this->db, $productId, $qty);
            if ($own) $this->db->commit();
            return $did;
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
