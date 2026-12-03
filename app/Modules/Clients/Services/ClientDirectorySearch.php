<?php
declare(strict_types=1);

/**
 * ClientDirectorySearch — search the WHOLE client database for the Clients page search box.
 *
 * The Clients page only loads the sales pipeline (see clients_appstack.php), so the old
 * "filter the rows already on the page" search cannot find a finished client. This runs
 * on the server instead: companies (name, billing email, primary contact), contacts
 * (name, email, phone) and — via ClientPropertySearchIndex, which follows every property
 * link — the clients that own or manage a property ("laburnum", "VR738").
 *
 * Every typed word must match somewhere (any order). Limited results; read-only.
 * All user text reaches SQL only as bound LIKE parameters.
 */
class ClientDirectorySearch
{
    /** Longest the LIKE-matched property id list is allowed to get. */
    private const MAX_PROPERTY_IDS = 500;

    /** @var PDO */
    private $db;

    /** @var callable returns ClientPropertySearchIndex::build()'s shape */
    private $propertyIndex;

    public function __construct(PDO $db, ?callable $propertyIndex = null)
    {
        $this->db = $db;
        $this->propertyIndex = $propertyIndex ?: static function () use ($db): array {
            return (new ClientPropertySearchIndex($db))->build();
        };
    }

    /** @return string[] up to 5 lower-cased words */
    public static function words(string $q): array
    {
        $q = trim(function_exists('mb_strtolower') ? mb_strtolower($q) : strtolower($q));
        if ($q === '') {
            return [];
        }
        $parts = preg_split('/\s+/u', $q) ?: [];
        return array_slice(array_values(array_filter($parts, static function ($w) {
            return $w !== '';
        })), 0, 5);
    }

    /** "%word%" with LIKE wildcards in the word made literal ('!' is the escape character). */
    public static function like(string $word): string
    {
        return '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $word) . '%';
    }

    /**
     * @return array{companies: array<int,array>, contacts: array<int,array>, truncated: bool}
     */
    public function search(string $q, int $limit = 30): array
    {
        $out = ['companies' => [], 'contacts' => [], 'truncated' => false];
        $words = self::words($q);
        if (!$words || strlen(implode('', $words)) < 2) {
            return $out;
        }
        $limit = max(1, min(100, $limit));

        $hits = $this->propertyHits($words);
        $companies = $this->companies($words, array_keys($hits['company']), $limit + 1);
        $contacts  = $this->contacts($words, array_keys($hits['contact']), $limit + 1);

        $out['truncated'] = count($companies) > $limit || count($contacts) > $limit;
        foreach (array_slice($companies, 0, $limit) as $r) {
            $contactName = trim(trim((string)$r['pc_first']) . ' ' . trim((string)$r['pc_last']));
            $out['companies'][] = [
                'id'       => (int)$r['id'],
                'name'     => (string)$r['company_name'],
                'sub'      => implode(' · ', array_filter([$contactName, (string)$r['billing_email'], (string)$r['pc_phone']], 'strlen')),
                'stage'    => (string)($r['lifecycle_stage'] ?? ''),
                'status'   => (string)($r['account_status'] ?? ''),
                'property' => $hits['company'][(int)$r['id']] ?? null,
            ];
        }
        foreach (array_slice($contacts, 0, $limit) as $r) {
            $out['contacts'][] = [
                'id'       => (int)$r['id'],
                'name'     => trim(trim((string)$r['first_name']) . ' ' . trim((string)$r['last_name'])),
                'sub'      => implode(' · ', array_filter([(string)$r['email'], (string)$r['phone']], 'strlen')),
                'property' => $hits['contact'][(int)$r['id']] ?? null,
            ];
        }
        return $out;
    }

    /**
     * Property labels containing every word, per client row.
     * @param string[] $words
     * @return array{company: array<int,string>, contact: array<int,string>} entity id => first matching label
     */
    private function propertyHits(array $words): array
    {
        $hits = ['company' => [], 'contact' => []];
        try {
            $index = ($this->propertyIndex)();
        } catch (Throwable $e) {
            error_log('ClientDirectorySearch property index: ' . $e->getMessage());
            return $hits;
        }
        foreach (['company', 'contact'] as $kind) {
            foreach ($index[$kind] ?? [] as $id => $labels) {
                foreach ($labels as $label) {
                    if (self::containsAll((string)$label, $words)) {
                        $hits[$kind][(int)$id] = (string)$label;
                        break;
                    }
                }
                if (count($hits[$kind]) >= self::MAX_PROPERTY_IDS) {
                    break;
                }
            }
        }
        return $hits;
    }

    /** @param string[] $words */
    private static function containsAll(string $text, array $words): bool
    {
        foreach ($words as $w) {
            if (stripos($text, $w) === false) {
                return false;
            }
        }
        return true;
    }

    /**
     * (word1 matches any column) AND (word2 matches any column) …
     * @param string[] $words
     * @param string[] $columns trusted column names (never user input)
     * @return array{0: string, 1: array<int,string>} SQL fragment and its bound params
     */
    private function wordClauses(array $words, array $columns): array
    {
        $parts = [];
        $params = [];
        foreach ($words as $w) {
            $ors = [];
            foreach ($columns as $col) {
                $ors[] = "$col LIKE ? ESCAPE '!'";
                $params[] = self::like($w);
            }
            $parts[] = '(' . implode(' OR ', $ors) . ')';
        }
        return [implode(' AND ', $parts), $params];
    }

    /** @param string[] $words @param int[] $propertyIds @return array<int,array> */
    private function companies(array $words, array $propertyIds, int $limit): array
    {
        [$where, $params] = $this->wordClauses($words, [
            'c.company_name', 'c.billing_email', 'pc.first_name', 'pc.last_name', 'pc.email', 'pc.phone',
        ]);
        if ($propertyIds) {
            $where = '(' . $where . ' OR c.id IN (' . implode(',', array_fill(0, count($propertyIds), '?')) . '))';
            $params = array_merge($params, array_map('intval', $propertyIds));
        }
        // The Clients page tolerates a database without companies.lifecycle_stage, so this does too.
        foreach (['c.lifecycle_stage', 'NULL AS lifecycle_stage'] as $stageCol) {
            try {
                $stmt = $this->db->prepare("
                    SELECT c.id, c.company_name, c.billing_email, c.account_status, $stageCol,
                           pc.first_name AS pc_first, pc.last_name AS pc_last, pc.phone AS pc_phone
                    FROM companies c
                    LEFT JOIN contacts pc ON c.primary_contact_id = pc.id
                    WHERE $where
                    ORDER BY c.company_name
                    LIMIT " . (int)$limit);
                $stmt->execute($params);
                return $stmt->fetchAll(PDO::FETCH_ASSOC);
            } catch (PDOException $e) {
                if ($stageCol !== 'c.lifecycle_stage') {
                    throw $e;
                }
            }
        }
        return [];
    }

    /** @param string[] $words @param int[] $propertyIds @return array<int,array> */
    private function contacts(array $words, array $propertyIds, int $limit): array
    {
        [$where, $params] = $this->wordClauses($words, [
            'ct.first_name', 'ct.last_name', 'ct.email', 'ct.phone', 'ct.mobile',
        ]);
        if ($propertyIds) {
            $where = '(' . $where . ' OR ct.id IN (' . implode(',', array_fill(0, count($propertyIds), '?')) . '))';
            $params = array_merge($params, array_map('intval', $propertyIds));
        }
        $stmt = $this->db->prepare("
            SELECT ct.id, ct.first_name, ct.last_name, ct.email, ct.phone
            FROM contacts ct
            WHERE ct.is_active = 1 AND $where
            ORDER BY ct.last_name, ct.first_name
            LIMIT " . (int)$limit);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}
