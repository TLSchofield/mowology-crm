<?php
/**
 * ExpenseLookupService — read-only lookups the receipt review form needs on BOTH
 * clients: vendor autocomplete, job search, category lists, and amount/date
 * duplicate detection.
 *
 * Before this service existed each lookup lived inline in a session-only web handler
 * (vendors.php?action=search, expenses.php?action=search_jobs / check_duplicates,
 * vendors.php?action=categories), so the native iOS app — which can only reach JWT
 * endpoints — had no vendor picker, no job picker, a hard-coded category list, and no
 * duplicate warning. The web handlers now delegate here and the JWT endpoint
 * (Api/expense-lookup.php) calls the same methods, so the two review forms can't drift.
 *
 * Global-namespace (no production autoloader): require_once the file and
 * `new ExpenseLookupService($db)` — matches every other service in this module.
 */
if (!defined('EXPENSE_ACCOUNTING_CATEGORIES')) require_once dirname(__DIR__) . '/ExpenseConstants.php';

class ExpenseLookupService
{
    public const MIN_QUERY_LENGTH   = 2;
    public const DUPLICATE_DAY_SPAN = 3;

    private PDO $db;

    public function __construct(PDO $db)
    {
        $this->db = $db;
    }

    // ── Pure helpers (unit-tested) ─────────────────────────────────────

    /** Trim + reject queries too short to be worth a LIKE scan. Returns null when unusable. */
    public static function normalizeQuery(?string $q): ?string
    {
        $q = trim((string)$q);
        return strlen($q) >= self::MIN_QUERY_LENGTH ? $q : null;
    }

    /** Whether a duplicate check has enough signal to run at all. */
    public static function canCheckDuplicates(?float $total, ?string $date): bool
    {
        return $total !== null && $total > 0 && !empty($date);
    }

    /**
     * The canonical category / payment-method lists. Static so both the session
     * (vendors.php?action=categories) and JWT clients read one source of truth.
     */
    public static function categories(): array
    {
        return [
            // The one list (ExpenseConstants) — a copy here lacked Safety and Personal, so a receipt Penny
            // put in Safety showed "Select…" on the web form (Tim, 2026-10-15).
            'accounting_categories' => array_values(EXPENSE_ACCOUNTING_CATEGORIES),
            'gbp_categories' => [
                'Garden center/nursery', 'Hardware store', 'Building materials',
                'Equipment rental', 'Gas station', 'Waste disposal/landfill',
                'Restaurant/food', 'Office supply', 'Auto parts',
                'Wholesale store', 'Other',
            ],
            'payment_methods' => [
                'cash', 'credit_card', 'debit', 'company_card', 'etransfer', 'cheque', 'owner_paid',
            ],
        ];
    }

    // ── Lookups ────────────────────────────────────────────────────────

    /** Vendor autocomplete: active vendors whose name or aliases contain $q. */
    /**
     * Pure: append commons vendors (id null, source 'commons') the business does not already have — by link or by
     * name — after its own matches, to a total of $max. A business's own vendor always outranks a commons one.
     * @param array[] $local  rows from the vendors table (id, name, kb_vendor_id?)
     * @param array[] $commons rows from VendorKnowledgeService::search()
     */
    public static function mergeCommonsVendors(array $local, array $commons, int $max = 20): array
    {
        $linked = [];
        $names  = [];
        foreach ($local as $v) {
            if (!empty($v['kb_vendor_id'])) $linked[(int)$v['kb_vendor_id']] = true;
            $names[mb_strtolower(trim((string)($v['name'] ?? '')))] = true;
        }
        foreach ($commons as $c) {
            if (count($local) >= $max) break;
            $kbId = (int)($c['id'] ?? 0);
            $name = trim((string)($c['display_name'] ?? ''));
            if ($kbId <= 0 || $name === '' || isset($linked[$kbId]) || isset($names[mb_strtolower($name)])) continue;
            $local[] = ['id' => null, 'name' => $name, 'aliases' => null, 'default_accounting_category' => null,
                        'default_gbp_category' => null, 'detail' => $c['detail'] ?? null, 'source' => 'commons', 'kb_vendor_id' => $kbId];
        }
        return $local;
    }

    /**
     * Vendor type-ahead. With $withCommons (the client opted in with commons=1) a business that has not met a vendor
     * yet still finds it: shared/curated commons vendors follow its own matches. Commons rows have id null.
     */
    /** Pure: the aliases a row should show: those that are not just the vendor's own name in other letters. */
    public static function usefulAliases(string $name, ?string $aliases): string
    {
        $keep = [];
        foreach (explode(',', (string)$aliases) as $a) {
            $a = trim($a);
            if ($a !== '' && mb_strtolower($a) !== mb_strtolower(trim($name))) $keep[] = $a;
        }
        return implode(',', $keep);
    }

    /**
     * Vendor type-ahead. Every row carries `detail`: the usual category (what Penny learned for this vendor, else its
     * default, else the commons' category for a vendor not yet local), so the second line says something the name does not.
     */
    public function searchVendors(?string $q, bool $withCommons = false): array
    {
        $rows = $this->decorateVendorRows($this->searchLocalVendors($q));
        if (!$withCommons || self::normalizeQuery($q) === null || count($rows) >= 20) return $rows;
        try {
            if (!class_exists('VendorKnowledgeService')) require_once dirname(__DIR__, 2) . '/Modules/Knowledge/Services/VendorKnowledgeService.php';
            $found = (new VendorKnowledgeService($this->db))->search((string)$q, 8);
            if (!$found) return $rows;
            $tax = class_exists('CategoryTaxonomy') ? new CategoryTaxonomy($this->db) : null;
            foreach ($found as &$f) $f['detail'] = $tax ? $tax->toLocal($f['category_code'] ?? null) : null;
            unset($f);
            return self::mergeCommonsVendors($this->withKbLinks($rows), $found);
        } catch (Throwable $e) {
            return $rows;   // the commons is a bonus; the typeahead must never fail because of it
        }
    }

    /** Adds `detail` and drops aliases that only repeat the name. */
    private function decorateVendorRows(array $rows): array
    {
        if (!$rows) return $rows;
        $learned = [];
        try {
            $ids = implode(',', array_map('intval', array_column($rows, 'id')));
            $learned = $this->db->query("SELECT vendor_id, learned_accounting_category FROM vendor_parse_profiles WHERE vendor_id IN ($ids) AND learned_accounting_category IS NOT NULL AND learned_accounting_category <> ''")->fetchAll(PDO::FETCH_KEY_PAIR);
        } catch (Throwable $e) { /* no profiles table: default category only */ }
        foreach ($rows as &$r) {
            $r['detail'] = ($learned[$r['id']] ?? '') !== '' ? $learned[$r['id']] : (($r['default_accounting_category'] ?? '') !== '' ? $r['default_accounting_category'] : null);
            if (!empty($r['aliases'])) $r['aliases'] = self::usefulAliases((string)$r['name'], (string)$r['aliases']);
        }
        unset($r);
        return $rows;
    }

    /** Local rows carrying their kb_vendor_id (when the column exists), for the merge's dedupe. */
    private function withKbLinks(array $rows): array
    {
        if (!$rows) return $rows;
        try {
            $ids = array_map('intval', array_column($rows, 'id'));
            $s = $this->db->query("SELECT id, kb_vendor_id FROM vendors WHERE id IN (" . implode(',', $ids) . ")");
            $map = $s->fetchAll(PDO::FETCH_KEY_PAIR);
            foreach ($rows as &$r) $r['kb_vendor_id'] = $map[$r['id']] ?? null;
            unset($r);
        } catch (Throwable $e) { /* column missing: dedupe by name only */ }
        return $rows;
    }

    private function searchLocalVendors(?string $q): array
    {
        $q = self::normalizeQuery($q);
        if ($q === null) {
            return [];
        }
        $stmt = $this->db->prepare("
            SELECT id, name, aliases, default_accounting_category, default_gbp_category
            FROM vendors
            WHERE is_active = 1
              AND (name LIKE ? OR aliases LIKE ?)
            ORDER BY name
            LIMIT 20
        ");
        $like = '%' . addcslashes($q, '%_\\') . '%';
        $stmt->execute([$like, $like]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /**
     * Job-plan search (plan number, job title, service, address, building name, client,
     * property manager) for attaching an expense to a job. Returns property_id and
     * contact_id alongside the plan so the client can persist all three payer/site
     * identifiers the same way a GPS job suggestion does.
     *
     * $onDate (the receipt date): jobs with a visit scheduled that day come first and carry
     * scheduled_on_date = 1; with no query, only that day's jobs are returned — so the
     * picker can list "on the schedule that day" before anything is typed.
     */
    public function searchJobs(?string $q, ?string $onDate = null): array
    {
        $q = self::normalizeQuery($q);
        $onDate = ($onDate !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $onDate)) ? $onDate : null;
        if ($q === null && $onDate === null) {
            return [];
        }
        $params = [];
        $scheduled = '0';
        if ($onDate !== null) {
            $scheduled = "EXISTS (SELECT 1 FROM job_visits jv JOIN calendar_stops cs ON cs.id = jv.stop_id
                                  WHERE jv.plan_id = jp.id AND cs.stop_date = ? AND jv.status <> 'cancelled')";
            $params[] = $onDate;
        }
        $where = '';
        if ($q !== null) {
            $like = '%' . $q . '%';
            $where = "WHERE (
                  jp.plan_number LIKE ?
                  OR jp.title LIKE ?
                  OR jp.service_type LIKE ?
                  OR p.address LIKE ?
                  OR p.property_name LIKE ?
                  OR CONCAT(c.first_name, ' ', c.last_name) LIKE ?
                  OR EXISTS (SELECT 1 FROM company_properties cp JOIN companies co ON co.id = cp.company_id
                             WHERE cp.property_id = p.id AND co.company_name LIKE ?)
              )";
            array_push($params, $like, $like, $like, $like, $like, $like, $like);
        }
        $sql = "
            SELECT * FROM (
                SELECT
                    jp.id,
                    jp.plan_number,
                    jp.title,
                    jp.service_type,
                    jp.status,
                    jp.property_id,
                    p.site_contact_id AS contact_id,
                    p.address,
                    p.property_name,
                    CONCAT(c.first_name, ' ', c.last_name) AS contact_name,
                    {$scheduled} AS scheduled_on_date
                FROM job_plans jp
                LEFT JOIN properties p ON p.id = jp.property_id
                LEFT JOIN contacts c ON c.id = p.site_contact_id
                {$where}
            ) j
            " . ($q === null ? 'WHERE j.scheduled_on_date = 1' : '') . "
            ORDER BY j.scheduled_on_date DESC, j.status = 'active' DESC, j.id DESC
            LIMIT 15
        ";
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /** CRM product search for linking a receipt line item (name or SKU). */
    public function searchProducts(?string $q): array
    {
        $q = self::normalizeQuery($q);
        if ($q === null) {
            return [];
        }
        $stmt = $this->db->prepare("
            SELECT id, name, sku, track_inventory, current_stock
            FROM products
            WHERE COALESCE(active, 1) = 1 AND COALESCE(is_archived, 0) = 0
              AND (name LIKE ? OR sku LIKE ?)
            ORDER BY name
            LIMIT 20
        ");
        $like = '%' . $q . '%';
        $stmt->execute([$like, $like]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /**
     * Likely-duplicate expenses: same total (to the cent) within ±3 days, and — when
     * vendor info is supplied — the same vendor_id OR a vendor_name_raw match.
     *
     * @return array  Each row: id, expense_date, total, status, vendor_name_raw,
     *                vendor_name, receipt_media_id, receipt_path (proxied URL or null).
     */
    public function findDuplicates(?string $vendorName, ?int $vendorId, ?float $total, ?string $date, ?int $excludeId = null): array
    {
        if (!self::canCheckDuplicates($total, $date)) {
            return [];
        }

        $where  = [
            'ABS(e.total - ?) < 0.01',
            'e.expense_date BETWEEN DATE_SUB(?, INTERVAL ' . self::DUPLICATE_DAY_SPAN . ' DAY) AND DATE_ADD(?, INTERVAL ' . self::DUPLICATE_DAY_SPAN . ' DAY)',
        ];
        $params = [$total, $date, $date];

        if ($excludeId) {
            $where[]  = 'e.id != ?';
            $params[] = $excludeId;
        }

        $vendorClause = [];
        if ($vendorId) {
            $vendorClause[] = 'e.vendor_id = ?';
            $params[]       = $vendorId;
        }
        if ($vendorName !== null && strlen(trim($vendorName)) >= self::MIN_QUERY_LENGTH) {
            $vendorClause[] = 'e.vendor_name_raw LIKE ?';
            $params[]       = '%' . trim($vendorName) . '%';
        }
        if ($vendorClause) {
            $where[] = '(' . implode(' OR ', $vendorClause) . ')';
        }

        $stmt = $this->db->prepare("
            SELECT e.id, e.expense_date, e.total, e.status,
                   e.vendor_name_raw, e.receipt_media_id,
                   v.name AS vendor_name
            FROM expenses e
            LEFT JOIN vendors v ON v.id = e.vendor_id
            WHERE " . implode(' AND ', $where) . "
            ORDER BY e.expense_date DESC
            LIMIT 5
        ");
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

        foreach ($rows as &$row) {
            $row['receipt_path'] = !empty($row['receipt_media_id'])
                ? '/crm/api/serve-receipt.php?id=' . (int)$row['receipt_media_id']
                : null;
        }
        unset($row);

        return $rows;
    }

    // ── The receipt item picker ("Add Item") ───────────────────────────
    //
    // Chevron #355 (2026-10-13): the picker offered Crusher Dust, Road Base, Diesel and Traffic
    // Cones for a gas-station coffee — Chevron has no vendor_products, so any typing fell through
    // to the whole CRM product list. Now: this vendor's usual items first (what was bought there
    // before, from past receipt lines and SKU memory, ranked by how often and how lately), then
    // this vendor's catalogue, and the rest of the CRM products only on a typed search.

    /** Header words a receipt reader once saved as "items". */
    private const ITEM_JUNK = ['AMOUNT', 'PRODUCT', 'QTY', 'PRICE', 'ITEM', 'ITEMS', 'DESCRIPTION', 'TOTAL'];

    /** A past item's display name: printed prices and "(x2)" removed ("CRF 0.84" → "CRF"). Pure. */
    public static function usualItemName(string $name): string
    {
        if (!function_exists('layoutItemName')) require_once APP_ROOT . '/Services/Receipts/ReceiptParser.php';
        $n = layoutItemName($name);
        $n = preg_replace('/\(\s*x\s*\d+\s*\)/i', '', $n);
        return trim((string)preg_replace('/\s{2,}/', ' ', (string)$n));
    }

    /** Not an item at all: tax / total labels, header words, no word of 3+ letters. Pure. */
    public static function isJunkItemName(string $name): bool
    {
        if (!function_exists('isTaxOrSummaryLabel')) require_once APP_ROOT . '/Services/Receipts/ReceiptParser.php';
        $n = trim($name);
        return $n === '' || !preg_match('/[A-Za-z]{3,}/', $n) || isTaxOrSummaryLabel($n)
            || in_array(strtoupper($n), self::ITEM_JUNK, true);
    }

    /**
     * Rank a vendor's past items. Rows: {name, n, confirmed, last (Y-m-d), last_total, last_qty}.
     * Grouped by display name (case-insensitive); score = times bought + times on an approved
     * receipt + 3 when bought in the last 30 days (1.5 within 90). Ties: most recent first. Pure.
     * @return list<array{name: string, price: ?float, times: int, last: ?string}>
     */
    public static function rankUsualItems(array $rows, string $today, ?string $q = null, int $limit = 12): array
    {
        $groups = [];
        foreach ($rows as $r) {
            $name = self::usualItemName((string)($r['name'] ?? ''));
            if (self::isJunkItemName($name)) continue;
            $k = strtolower($name);
            $g = $groups[$k] ?? ['name' => $name, 'best' => -1, 'n' => 0, 'confirmed' => 0, 'last' => null, 'price' => null];
            $n = (int)($r['n'] ?? 0);
            $c = (int)($r['confirmed'] ?? 0);
            $rank = $c * 1000 + $n;                                   // the spelling people confirmed most
            if ($rank > $g['best']) { $g['best'] = $rank; $g['name'] = $name; }
            $g['n'] += $n;
            $g['confirmed'] += $c;
            $last = $r['last'] ?? null;
            if ($last && ($g['last'] === null || $last > $g['last'])) {
                $g['last'] = $last;
                $qty = (float)($r['last_qty'] ?? 1) ?: 1.0;
                $g['price'] = isset($r['last_total']) && is_numeric($r['last_total']) && (float)$r['last_total'] > 0
                    ? round((float)$r['last_total'] / $qty, 2) : $g['price'];
            }
            $groups[$k] = $g;
        }
        $q = $q !== null ? strtolower(trim($q)) : '';
        $t = strtotime($today) ?: time();
        $out = [];
        foreach ($groups as $k => $g) {
            if ($q !== '' && strpos($k, $q) === false) continue;
            $days = $g['last'] ? ($t - (strtotime($g['last']) ?: $t)) / 86400 : 9999;
            $score = $g['n'] + $g['confirmed'] + ($days <= 30 ? 3 : ($days <= 90 ? 1.5 : 0));
            $out[] = ['name' => $g['name'], 'price' => $g['price'], 'times' => $g['n'], 'last' => $g['last'], '_s' => $score];
        }
        usort($out, fn($a, $b) => [$b['_s'], (string)$b['last']] <=> [$a['_s'], (string)$a['last']]);
        return array_map(function ($i) { unset($i['_s']); return $i; }, array_slice($out, 0, $limit));
    }

    /**
     * The "Add Item" picker for a receipt: {usual, catalogue, other}.
     *   usual     — this vendor's past receipt lines + SKU memory, ranked (rankUsualItems)
     *   catalogue — this vendor's vendor_products (active)
     *   other     — CRM products, ONLY on a typed search (2+ characters)
     * Web: expenses.php ?action=item_suggestions; iPhone: expense-lookup type=vendor_items.
     */
    public function vendorItemSuggestions(int $vendorId, ?string $q, int $limit = 12): array
    {
        $q = trim((string)$q);
        $usual = [];
        $catalogue = [];
        if ($vendorId > 0) {
            $rows = [];
            try {
                $s = $this->db->prepare("
                    SELECT eli.name, COUNT(*) AS n,
                           SUM(e.status IN ('approved', 'forwarded')) AS confirmed,
                           MAX(e.expense_date) AS last,
                           SUBSTRING_INDEX(GROUP_CONCAT(eli.line_total ORDER BY e.expense_date DESC, eli.id DESC), ',', 1) AS last_total,
                           SUBSTRING_INDEX(GROUP_CONCAT(eli.quantity ORDER BY e.expense_date DESC, eli.id DESC), ',', 1) AS last_qty
                    FROM expense_line_items eli
                    JOIN expenses e ON e.id = eli.expense_id
                    WHERE e.vendor_id = ? AND e.status NOT IN ('rejected', 'cancelled')
                    GROUP BY eli.name
                    ORDER BY MAX(e.expense_date) DESC
                    LIMIT 300
                ");
                $s->execute([$vendorId]);
                $rows = $s->fetchAll(PDO::FETCH_ASSOC);
            } catch (Throwable $e) { /* no history */ }
            try {
                $s = $this->db->prepare("
                    SELECT item_name AS name, times_seen AS n, COALESCE(times_confirmed, 0) AS confirmed,
                           DATE(last_seen_at) AS last, NULL AS last_total, 1 AS last_qty
                    FROM vendor_product_skus
                    WHERE vendor_id = ? AND item_name IS NOT NULL AND item_name <> ''
                    LIMIT 200
                ");
                $s->execute([$vendorId]);
                $rows = array_merge($rows, $s->fetchAll(PDO::FETCH_ASSOC));
            } catch (Throwable $e) { /* before migration 1115 */ }
            $usual = self::rankUsualItems($rows, date('Y-m-d'), $q, $limit);

            try {
                $sql = "SELECT id, name, category, unit, price_per_unit FROM vendor_products WHERE vendor_id = ? AND is_active = 1";
                $params = [$vendorId];
                if ($q !== '') { $sql .= " AND (name LIKE ? OR ocr_aliases LIKE ?)"; $params[] = '%' . $q . '%'; $params[] = '%' . $q . '%'; }
                $s = $this->db->prepare($sql . " ORDER BY category, name LIMIT 40");
                $s->execute($params);
                $catalogue = $s->fetchAll(PDO::FETCH_ASSOC);
            } catch (Throwable $e) { /* no catalogue */ }
        }
        // The rest of the CRM's products: typed searches only — never offered unasked.
        $other = self::normalizeQuery($q) !== null ? $this->searchProducts($q) : [];
        return ['usual' => $usual, 'catalogue' => $catalogue, 'other' => $other];
    }
}
