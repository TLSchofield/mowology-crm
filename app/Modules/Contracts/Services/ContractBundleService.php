<?php
declare(strict_types=1);

/**
 * ContractBundleService — one contract covering several properties.
 *
 * A client with several properties gets one quote per property. The owner ticks which of the accepted
 * contract quotes (quotes.is_contract = 1) belong on one contract; the rest stay ordinary quotes.
 * Each ticked quote becomes a row in contract_quotes with its own monthly amount, and
 * contracts.billing_amount is the sum of those rows. contracts.property_id stays the primary property
 * (the quote the owner started from), so every reader of a contract's single property keeps working.
 * A contract with no rows is an ordinary single-property contract.
 *
 * Money is worked in whole cents so the shares always add back to the total.
 */
class ContractBundleService
{
    public function __construct(private PDO $db) {}

    // ── pure maths ───────────────────────────────────────────────────────────

    /**
     * Whole months a contract runs: start to end inclusive, rounded to the nearest month, at least 1.
     * 2026-04-01 to 2026-10-31 is 7. Returns 0 when there is no usable end date (monthly amount unknown).
     */
    public static function termMonths(?string $start, ?string $end): int
    {
        if (!$start || !$end) return 0;
        $s = date_create($start);
        $e = date_create($end);
        if (!$s || !$e || $e < $s) return 0;
        $days = (int)$s->diff($e)->days + 1;
        return max(1, (int)round($days / 30.4375));
    }

    /**
     * One property's amount per billing cycle (dollars, before GST).
     * Monthly cycle: quote subtotal / months in the term. Any other cycle: the quote subtotal as it is
     * (the amount is per cycle already). Null when a monthly share cannot be worked out (no end date).
     */
    public static function cycleShare(float $quoteSubtotal, string $billingCycle, int $months): ?float
    {
        if ($billingCycle !== 'monthly') return round($quoteSubtotal, 2);
        if ($months < 1) return null;
        return round($quoteSubtotal / $months, 2);
    }

    /**
     * Split $totalCents across the keys of $weights in proportion to their weights, largest remainder,
     * so the parts add to exactly $totalCents. All-zero weights split evenly. Keys are kept.
     *
     * @param array<int|string,int|float> $weights
     * @return array<int|string,int> cents per key
     */
    public static function allocate(int $totalCents, array $weights): array
    {
        $n = count($weights);
        if ($n === 0) return [];
        $sum = 0.0;
        foreach ($weights as $w) $sum += max(0.0, (float)$w);
        if ($sum <= 0) {
            $weights = array_fill_keys(array_keys($weights), 1);
            $sum = (float)$n;
        }
        $parts = [];
        $rem   = [];
        $given = 0;
        foreach ($weights as $k => $w) {
            $exact     = $totalCents * max(0.0, (float)$w) / $sum;
            $parts[$k] = (int)floor($exact);
            $rem[$k]   = $exact - $parts[$k];
            $given    += $parts[$k];
        }
        arsort($rem);
        $left = $totalCents - $given;
        foreach (array_keys($rem) as $k) {
            if ($left <= 0) break;
            $parts[$k]++;
            $left--;
        }
        return $parts;
    }

    public static function toCents(float $dollars): int
    {
        return (int)round($dollars * 100);
    }

    /** MySQL 1146 / SQLite "no such table": the migration for contract_quotes has not run on this database. */
    private static function tableMissing(\PDOException $e): bool
    {
        $driverCode = (int)($e->errorInfo[1] ?? 0);
        return $driverCode === 1146 || stripos($e->getMessage(), 'no such table') !== false;
    }

    // ── reading ──────────────────────────────────────────────────────────────

    /**
     * Accepted contract quotes for the same client as $primaryQuoteId that are not on any contract yet.
     * Same client = the same resolved contact (quote contact, else the request's contact, else the
     * property's site contact) or the same company.
     *
     * @return array<int,array<string,mixed>>
     */
    public function eligibleQuotes(int $primaryQuoteId): array
    {
        $p = $this->db->prepare("
            SELECT q.company_id,
                   COALESCE(q.contact_id, qr.contact_id, pr.site_contact_id) AS resolved_contact_id
            FROM quotes q
            JOIN properties pr ON pr.id = q.property_id
            LEFT JOIN quote_requests qr ON qr.quote_id = q.id
            WHERE q.id = ?
        ");
        $p->execute([$primaryQuoteId]);
        $prim = $p->fetch(PDO::FETCH_ASSOC);
        if (!$prim) return [];
        $contactId = (int)($prim['resolved_contact_id'] ?? 0);
        $companyId = (int)($prim['company_id'] ?? 0);
        if ($contactId === 0 && $companyId === 0) return [];

        try {
        $st = $this->db->prepare("
            SELECT q.id, q.quote_number, q.title, q.subtotal, q.amount, q.property_id,
                   pr.address AS property_address, pr.city AS property_city,
                   q.company_id,
                   COALESCE(q.contact_id, qr.contact_id, pr.site_contact_id) AS resolved_contact_id
            FROM quotes q
            JOIN properties pr ON pr.id = q.property_id
            LEFT JOIN quote_requests qr ON qr.quote_id = q.id
            WHERE q.status = 'accepted'
              AND q.is_contract = 1
              AND q.id <> ?
              AND NOT EXISTS (SELECT 1 FROM contracts c WHERE c.quote_id = q.id)
              AND NOT EXISTS (SELECT 1 FROM contract_quotes cq WHERE cq.quote_id = q.id)
            ORDER BY pr.address, q.id
        ");
        $st->execute([$primaryQuoteId]);
        $found = $st->fetchAll(PDO::FETCH_ASSOC);
        } catch (\PDOException $e) {
            if (self::tableMissing($e)) return [];   // migration 1473 not run here yet: no multi-property option
            throw $e;
        }
        $out = [];
        $seen = [];
        foreach ($found as $r) {
            $sameContact = $contactId > 0 && (int)$r['resolved_contact_id'] === $contactId;
            $sameCompany = $companyId > 0 && (int)$r['company_id'] === $companyId;
            if (!$sameContact && !$sameCompany) continue;
            if (isset($seen[(int)$r['id']])) continue;   // a quote with two request rows
            $seen[(int)$r['id']] = true;
            $out[] = $r;
        }
        return $out;
    }

    /** Rows on a contract, in order. Empty for an ordinary single-property contract. */
    public function rowsForContract(int $contractId): array
    {
        try {
            $st = $this->db->prepare("
                SELECT cq.id, cq.quote_id, cq.property_id, cq.quote_subtotal, cq.monthly_amount, cq.sort_order,
                       q.quote_number, q.title AS quote_title,
                       pr.address AS property_address, pr.city AS property_city
                FROM contract_quotes cq
                JOIN quotes q ON q.id = cq.quote_id
                LEFT JOIN properties pr ON pr.id = cq.property_id
                WHERE cq.contract_id = ?
                ORDER BY cq.sort_order, cq.id
            ");
            $st->execute([$contractId]);
            return $st->fetchAll(PDO::FETCH_ASSOC);
        } catch (\PDOException $e) {
            // Migration 1473 not run here yet: every contract is an ordinary single-property one.
            // Code can reach a database before its migration does; contract edits, renewals and the
            // billing run must not fail because of it.
            if (self::tableMissing($e)) return [];
            throw $e;
        }
    }

    /** @return array<int,float> quote id => its amount per billing cycle; empty when not a multi-property contract */
    public function shareByQuote(int $contractId): array
    {
        $out = [];
        foreach ($this->rowsForContract($contractId) as $r) {
            $out[(int)$r['quote_id']] = (float)$r['monthly_amount'];
        }
        return $out;
    }

    /**
     * Invoice lines for one billing run: one per property, adding to $subtotal exactly.
     * Empty (caller writes its single line) when this is not a multi-property contract or the rows no
     * longer add to the amount being billed — a total nobody can explain line by line is not itemised.
     *
     * @return array<int,array{description:string,amount:float}>
     */
    public function invoiceLines(int $contractId, string $baseLabel, string $periodLabel, float $subtotal): array
    {
        $rows = $this->rowsForContract($contractId);
        if (count($rows) < 2) return [];
        // One line per PROPERTY: two quotes on the same property (say lawn and garden) are one line, in cents.
        $byProperty = [];
        foreach ($rows as $r) {
            $key = (int)$r['property_id'];
            if (!isset($byProperty[$key])) {
                $addr = trim((string)$r['property_address'] . (($r['property_city'] ?? '') !== '' ? ', ' . $r['property_city'] : ''));
                $byProperty[$key] = ['label' => $addr !== '' ? $addr : (string)$r['quote_number'], 'cents' => 0];
            }
            $byProperty[$key]['cents'] += self::toCents((float)$r['monthly_amount']);
        }
        $sum = 0;
        $lines = [];
        foreach ($byProperty as $p) {
            $sum += $p['cents'];
            $lines[] = [
                'description' => $baseLabel . ': ' . $p['label'] . ' — ' . $periodLabel,
                'amount'      => round($p['cents'] / 100, 2),
            ];
        }
        return $sum === self::toCents($subtotal) ? $lines : [];
    }

    // ── writing ──────────────────────────────────────────────────────────────

    /**
     * Put quotes on a contract. $monthly maps quote id => amount per billing cycle (dollars); the first
     * quote id is the primary one. Every quote must be accepted, a contract quote, and on no contract.
     * Returns the total, which the caller stores as contracts.billing_amount.
     *
     * @param int[]                $quoteIds primary first
     * @param array<int,float|string> $monthly
     * @return array{ok:bool,total:float,errors:string[]}
     */
    public function attach(int $contractId, array $quoteIds, array $monthly): array
    {
        $quoteIds = array_values(array_unique(array_map('intval', $quoteIds)));
        if (count($quoteIds) < 2) {
            return ['ok' => false, 'total' => 0.0, 'errors' => ['Tick at least one more quote to make a multi-property contract.']];
        }
        $errors = [];
        $rows   = [];
        $totalCents = 0;
        $q = $this->db->prepare("SELECT id, quote_number, status, is_contract, property_id, subtotal FROM quotes WHERE id = ?");
        $used = $this->db->prepare("
            SELECT 1 FROM contracts WHERE quote_id = ? AND id <> ?
            UNION SELECT 1 FROM contract_quotes WHERE quote_id = ? AND contract_id <> ?
            LIMIT 1
        ");
        foreach ($quoteIds as $i => $qid) {
            $q->execute([$qid]);
            $quote = $q->fetch(PDO::FETCH_ASSOC);
            if (!$quote || $quote['status'] !== 'accepted' || empty($quote['is_contract'])) {
                $errors[] = 'Quote ' . ($quote['quote_number'] ?? "#{$qid}") . ' is not an accepted contract quote.';
                continue;
            }
            $used->execute([$qid, $contractId, $qid, $contractId]);
            if ($used->fetchColumn()) {
                $errors[] = "Quote {$quote['quote_number']} is already on another contract.";
                continue;
            }
            $raw = $monthly[$qid] ?? null;
            if ($raw === null || $raw === '' || !is_numeric($raw) || (float)$raw < 0) {
                $errors[] = "Quote {$quote['quote_number']} needs an amount per month.";
                continue;
            }
            $cents = self::toCents((float)$raw);
            $totalCents += $cents;
            $rows[] = [$qid, (int)$quote['property_id'], (float)$quote['subtotal'], $cents / 100, $i];
        }
        if ($errors) return ['ok' => false, 'total' => 0.0, 'errors' => $errors];

        $own = !$this->db->inTransaction();
        try {
            if ($own) $this->db->beginTransaction();
            $this->db->prepare("DELETE FROM contract_quotes WHERE contract_id = ?")->execute([$contractId]);
            $ins = $this->db->prepare("
                INSERT INTO contract_quotes (contract_id, quote_id, property_id, quote_subtotal, monthly_amount, sort_order)
                VALUES (?, ?, ?, ?, ?, ?)
            ");
            foreach ($rows as [$qid, $propId, $sub, $amt, $sort]) {
                $ins->execute([$contractId, $qid, $propId, $sub, $amt, $sort]);
            }
            $this->db->prepare("UPDATE contracts SET billing_amount = ?, updated_at = NOW() WHERE id = ?")
                     ->execute([$totalCents / 100, $contractId]);
            if ($own) $this->db->commit();
        } catch (\Throwable $e) {
            if ($own && $this->db->inTransaction()) $this->db->rollBack();
            error_log('[ContractBundleService] attach failed: ' . $e->getMessage());
            return ['ok' => false, 'total' => 0.0, 'errors' => ['Could not put the quotes on the contract.']];
        }
        return ['ok' => true, 'total' => round($totalCents / 100, 2), 'errors' => []];
    }

    /**
     * The contract's amount changed (edited on the contract page, or a renewal increase): spread the new
     * total over the properties in proportion to what each pays now. No-op for a single-property contract
     * or when the rows already add up. Returns true when rows were changed.
     */
    public function rescaleToTotal(int $contractId, float $newTotal): bool
    {
        $rows = $this->rowsForContract($contractId);
        if (count($rows) < 2) return false;
        $weights = [];
        $current = 0;
        foreach ($rows as $r) {
            $weights[(int)$r['id']] = (float)$r['monthly_amount'];
            $current += self::toCents((float)$r['monthly_amount']);
        }
        $target = self::toCents($newTotal);
        if ($current === $target) return false;
        $parts = self::allocate($target, $weights);
        $up = $this->db->prepare("UPDATE contract_quotes SET monthly_amount = ? WHERE id = ? AND contract_id = ?");
        foreach ($parts as $rowId => $cents) {
            $up->execute([$cents / 100, $rowId, $contractId]);
        }
        return true;
    }
}
