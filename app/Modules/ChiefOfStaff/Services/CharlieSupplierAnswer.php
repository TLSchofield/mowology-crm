<?php
/**
 * CharlieSupplierAnswer — answers product questions from current supplier lists when the CRM has no match.
 * Read-only and deliberately small: SupplierSearchService owns matching and list freshness.
 */
require_once dirname(__DIR__, 2) . '/Operations/Services/SupplierSearchService.php';

class CharlieSupplierAnswer
{
    private PDO $db;
    private SupplierSearchService $search;
    /** @var string[]|null */
    private ?array $names = null;

    public function __construct(PDO $db, ?SupplierSearchService $search = null)
    {
        $this->db = $db;
        $this->search = $search ?? new SupplierSearchService($db);
    }

    /** Product words that SupplierSearchService::parseQuery() can understand. PURE. */
    public static function productWords(string $question): string
    {
        $question = mb_strtolower($question, 'UTF-8');
        $question = (string)preg_replace('/[^\p{L}0-9#.]+/u', ' ', $question);
        $question = (string)preg_replace('/(?<!\d)\.|\.(?!\d)/', ' ', $question);
        $stop = array_fill_keys(array_merge(CharlieAskService::STOP, [
            'do', 'we', 'have', 'any', 'is', 'are', 'there', 'who', 'what', 'which', 'where', 'sells', 'sell', 'has', 'got',
            'stock', 'in', 'in-stock', 'available', 'availability', 'price', 'prices', 'cost', 'costs', 'much', 'how', 'many', 'the',
            'a', 'an', 'of', 'for', 'on', 'at', 'to', 'from', 'it', 'them', 'supplier', 'suppliers', 'anyone', 'somebody',
            'someone', 'today', 'now', 'currently', 'please', 'can', 'could', 'you', 'i', 'me', 'my', 'our', 'us', 'need',
            'want', 'find', 'look', 'show', 'tell',
        ]), true);
        $words = [];
        foreach (preg_split('/\s+/', trim($question)) ?: [] as $word) {
            if ($word === '' || isset($stop[$word])) continue;
            $words[] = $word;
        }
        return implode(' ', $words);
    }

    /** A cautious spelling correction: short words and ambiguous corrections are left alone. PURE. */
    public static function nearest(string $word, array $names): ?string
    {
        $word = strtolower($word);
        // Only long words: "weather" is one letter from "heather", and a question about the weather is not about heather.
        if (strlen($word) < 8) return null;
        $names = array_values(array_unique(array_map('strtolower', $names)));
        if (in_array($word, $names, true)) return null;
        $allowed = 2;
        $best = null;
        $distance = $allowed + 1;
        $tie = false;
        foreach ($names as $name) {
            $d = levenshtein($word, $name);
            if ($d < $distance) {
                $best = $name;
                $distance = $d;
                $tie = false;
            } elseif ($d === $distance && $name !== $best) {
                $tie = true;
            }
        }
        return $distance <= $allowed && !$tie ? $best : null;
    }

    /** Turn grouped supplier offers into a short plain-text answer. PURE. */
    public static function phrase(array $search, bool $prices, ?string $readAs, string $today): string
    {
        $lines = [];
        foreach (array_slice($search['results'] ?? [], 0, 3) as $result) {
            $name = trim((string)($result['common'] ?? '')) ?: (string)($result['name'] ?? 'Product');
            $size = trim((string)($result['size'] ?? ''));
            $label = trim($name . ' ' . $size);
            $offers = is_array($result['offers'] ?? null) ? array_values($result['offers']) : [];
            $stocked = array_values(array_filter($offers, static function ($offer): bool {
                return ($offer['in_stock'] ?? null) === true;
            }));
            // SupplierSearch also ranks unlisted stock highly; Charlie must put confirmed stock first.
            $shown = $offers;
            usort($shown, static function ($a, $b): int {
                $aStock = ($a['in_stock'] ?? null) === true ? 0 : 1;
                $bStock = ($b['in_stock'] ?? null) === true ? 0 : 1;
                return [$aStock, (float)($a['price'] ?? PHP_FLOAT_MAX)] <=> [$bStock, (float)($b['price'] ?? PHP_FLOAT_MAX)];
            });
            // Only "not in stock" when every list says 0; a list with no stock column is "stock not listed", not "out".
            $allOut = $offers !== [] && !array_filter($offers, static function ($o): bool { return ($o['available'] ?? null) === null || (int)$o['available'] > 0; });
            if (!$stocked && !$allOut && $shown) {
                $line = $label . ': ';
            } elseif (!$stocked) {
                if (!$shown) {
                    $lines[] = $label . ': no supplier has it in stock.';
                    continue;
                }
                $line = $label . ': no supplier has it in stock. ';
            } else {
                $line = $label . ': ';
            }
            $parts = [];
            foreach (array_slice($shown, 0, 3) as $i => $offer) {
                $supplier = (string)($offer['supplier'] ?? 'Supplier');
                $available = $offer['available'] ?? null;
                $state = $available === null ? 'stock not listed' : ((int)$available === 0 ? 'sold out' : (string)(int)$available);
                $part = $supplier;
                if ($i === 0) $part .= ' has ' . $state;
                elseif ($available !== null && (int)$available <= 0) $part .= ' ' . $state;
                if ($prices && isset($offer['price']) && is_numeric($offer['price'])) {
                    $part .= ($i === 0 ? ' at $' : ' $') . number_format((float)$offer['price'], 2, '.', ',');
                }
                $date = self::dateLabel((string)($offer['list_date'] ?? ''));
                if ($i === 0 && $date !== '') $part .= ' (list of ' . $date . ')';
                if (!empty($offer['stale'])) $part .= ' — list is ' . (int)($offer['age_days'] ?? 0) . ' days old';
                $parts[] = $part;
            }
            $line .= implode(' · ', $parts);
            $lines[] = $line;
        }
        $prefix = $readAs !== null && $readAs !== '' ? 'I read that as ' . ucfirst($readAs) . '. ' : '';
        return $prefix . implode("\n", $lines);
    }

    /** Names used only for conservative typo correction. Missing newer tables are harmless. */
    public function plantNames(): array
    {
        if ($this->names !== null) return $this->names;
        $names = [];
        try {
            $rows = $this->db->query("SELECT group_key, common_names FROM catalog_products WHERE family = 'plants'")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as $row) {
                $group = strtolower(trim((string)($row['group_key'] ?? '')));
                if ($group !== '') $names[] = $group;
                foreach (preg_split('/[^a-z]+/', strtolower((string)($row['common_names'] ?? ''))) ?: [] as $word) {
                    if (strlen($word) >= 4) $names[] = $word;
                }
            }
        } catch (Throwable $e) { /* catalogue not installed */ }
        try {
            $rows = $this->db->query('SELECT genus, name FROM plant_name_keys')->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as $row) {
                $genus = strtolower(trim((string)($row['genus'] ?? '')));
                if ($genus !== '') $names[] = $genus;
                $parts = preg_split('/[^a-z]+/', strtolower((string)($row['name'] ?? ''))) ?: [];
                if (isset($parts[0]) && $parts[0] !== '') $names[] = $parts[0];
            }
        } catch (Throwable $e) { /* name keys not installed */ }
        $this->names = array_values(array_unique($names));
        return $this->names;
    }

    /** Supplier answer, or null when the question is not recognisably about a stocked product. */
    public function answer(string $question, bool $prices): ?array
    {
        try {
            // A question about a person or a place is never answered with plants ("where is Heather?").
            if (self::aboutPerson($question)) return null;
            $words = self::productWords($question);
            if ($words === '' || strlen(str_replace(' ', '', $words)) < 3) return null;
            $found = self::wholeWords($this->search->search($words, null, 3), $words);
            if (!empty($found['results'])) return $this->result($found, $words, $prices, null);

            $names = $this->plantNames();
            $parts = preg_split('/\s+/', $words) ?: [];
            $corrected = $parts;
            $changed = false;
            foreach ($parts as $i => $word) {
                if (self::isSize($word)) continue;
                $near = self::nearest($word, $names);
                if ($near !== null) {
                    $corrected[$i] = $near;
                    $changed = true;
                }
            }
            $readAs = $changed ? implode(' ', $corrected) : null;
            $lookup = $readAs ?? $words;
            if ($changed) {
                $found = self::wholeWords($this->search->search($lookup, null, 3), $lookup);
                if (!empty($found['results'])) return $this->result($found, $lookup, $prices, $readAs);
            }

            // "Not on any list" only when every word is a plant name we know — otherwise the question was about something else.
            $plantWords = array_values(array_filter($corrected, static function ($w): bool { return !self::isSize((string)$w); }));
            $known = $plantWords !== [];
            foreach ($plantWords as $w) if (!in_array(strtolower((string)$w), $names, true)) $known = false;
            if ($known) {
                $answer = ($readAs !== null ? 'I read that as ' . ucfirst($readAs) . '. ' : '')
                    . 'No supplier has ' . ucfirst($lookup) . ' on a current list.';
                $newest = $this->newestLists();
                if ($newest) $answer .= ' Newest lists: ' . implode(', ', $newest) . '.';
                return ['answer' => $answer, 'source' => 'supplier', 'actions' => [], 'hit' => false];
            }
            return null;
        } catch (Throwable $e) {
            error_log('Charlie supplier answer: ' . $e->getMessage());
            return null;
        }
    }

    private function result(array $found, string $words, bool $prices, ?string $readAs): array
    {
        $actions = [];
        if ($prices) $actions[] = ['kind' => 'open', 'label' => 'All prices', 'url' => '/crm/suppliers/best-price.php?q=' . rawurlencode($words)];
        return ['answer' => self::phrase($found, $prices, $readAs, date('Y-m-d')), 'source' => 'supplier', 'actions' => $actions, 'hit' => true];
    }

    /** @return string[] */
    private function newestLists(): array
    {
        try {
            $rows = $this->db->query("SELECT a.name, MAX(l.list_date) d FROM supplier_price_lists l JOIN supplier_accounts a ON a.id = l.supplier_account_id WHERE l.kind = 'availability' GROUP BY a.id, a.name ORDER BY d DESC LIMIT 3")->fetchAll(PDO::FETCH_ASSOC);
            $out = [];
            foreach ($rows as $row) {
                $date = self::dateLabel((string)($row['d'] ?? ''));
                if (isset($row['name']) && $date !== '') $out[] = (string)$row['name'] . ' (' . $date . ')';
            }
            return $out;
        } catch (Throwable $e) {
            return [];
        }
    }

    /**
     * Keep only results where every word of the question is a whole word of the product (plural allowed). The supplier
     * search matches parts of words, so "bob" (a person nobody found in the CRM) would otherwise return a "Bobo" hydrangea.
     * PURE.
     */
    public static function wholeWords(array $found, string $words): array
    {
        $want = array_values(array_filter(preg_split('/\s+/u', mb_strtolower($words, 'UTF-8')) ?: [], static function ($w): bool {
            return $w !== '' && !self::isSize($w);
        }));
        if (!$want || empty($found['results'])) return $found;
        $found['results'] = array_values(array_filter($found['results'], static function ($r) use ($want): bool {
            $text = mb_strtolower(($r['name'] ?? '') . ' ' . ($r['common'] ?? ''), 'UTF-8');
            foreach ((array)($r['offers'] ?? []) as $o) $text .= ' ' . mb_strtolower((string)($o['item'] ?? ''), 'UTF-8');
            foreach ($want as $w) {
                $hit = false;
                foreach (array_unique([$w, (string)preg_replace('/s$/', '', $w), (string)preg_replace('/es$/', '', $w)]) as $stem) {
                    if ($stem !== '' && preg_match('/(?<!\p{L})' . preg_quote($stem, '/') . '(?:s|es)?(?!\p{L})/u', $text)) { $hit = true; break; }
                }
                if (!$hit) return false;
            }
            return true;
        }));
        return $found;
    }

    /** "Where is…", "who is…", call / phone / email / address: a person or a place, not a product. PURE. */
    public static function aboutPerson(string $question): bool
    {
        return (bool)preg_match('/\b(?:who|where|whose)\s+(?:is|was|are|does|did)\b|\b(?:call|phone|number|email|e-mail|text|address|lives?|client|customer|tenant|owner|contact)\b/iu', $question);
    }

    private static function isSize(string $word): bool
    {
        return (bool)preg_match('/^(?:#\d+|\d+(?:\.\d+)?(?:m|cm|gal)?|gal|gallons?|g|pot|cm|cal|m|no\.?\d*)$/', $word);
    }

    private static function dateLabel(string $date): string
    {
        $time = strtotime($date);
        return $time === false ? '' : date('j M', $time);
    }
}
