<?php
declare(strict_types=1);

/**
 * ClientPipelineLoader — what the Clients page loads for each pipeline column.
 *
 * The page shows the NEWEST 25 cards per stage and a count for the rest (Tim, 2026-12-03:
 * "cap at 25"); the search box finds everyone else. Production had 1,436 imported contacts in the
 * Lead column alone, so loading every card made the page 3.6 MB.
 *
 * MySQL 5.7 has no window functions, so "newest N per stage" is one small query per stage.
 * The SQL fragments passed in come from clients_appstack.php (static strings that vary with which
 * columns the database has); no user input reaches them.
 */
class ClientPipelineLoader
{
    public const COLUMN_CAP = 25;

    /**
     * Newest $cap standalone contacts for each stage key (a '' key means the NULL stage).
     *
     * @param string   $selectCols       trusted column list, e.g. "ct.id, ct.first_name, ..."
     * @param string   $stageExpr        trusted stage expression, e.g. "COALESCE(ct.lifecycle_stage, ct.prospect_status)"
     * @param string   $excludeSubquery  trusted subquery of contact ids that belong to a company
     * @param string[] $stageKeys
     * @return array<int,array>
     */
    public static function newestContactsPerStage(
        PDO $db, string $selectCols, string $stageExpr, string $excludeSubquery, array $stageKeys, int $cap = self::COLUMN_CAP
    ): array {
        $rows = [];
        foreach ($stageKeys as $key) {
            $key = (string)$key;
            $isNull = ($key === '');
            $stmt = $db->prepare("
                SELECT {$selectCols}
                FROM contacts ct
                WHERE ct.id NOT IN ({$excludeSubquery})
                  AND ct.is_active = 1
                  AND " . ($isNull ? "{$stageExpr} IS NULL" : "{$stageExpr} = ?") . "
                ORDER BY ct.created_at DESC, ct.id DESC
                LIMIT " . max(1, (int)$cap));
            $stmt->execute($isNull ? [] : [$key]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $rows[] = $r;
            }
        }
        return $rows;
    }

    /**
     * Stage totals keep contacts with no stage under '' (SQL NULL); the kanban shows them in "prospect".
     *
     * @param array<string,int> $totals
     * @return array<string,int>
     */
    public static function foldNullStage(array $totals): array
    {
        if (isset($totals[''])) {
            $totals['prospect'] = ($totals['prospect'] ?? 0) + $totals[''];
            unset($totals['']);
        }
        return $totals;
    }

    /**
     * One kanban column, capped. Companies come first, then contacts, newest first, $cap cards in all.
     *
     * @param array<int,array> $companies  rows with created_at
     * @param array<int,array> $contacts   rows with created_at
     * @param int|null         $total      true number in the stage (from a COUNT); null = what was loaded
     * @return array{companies: array, contacts: array, total: int, more: int}
     */
    public static function capColumn(array $companies, array $contacts, ?int $total, int $cap = self::COLUMN_CAP): array
    {
        $byNewest = static function (array $a, array $b): int {
            return strcmp((string)($b['created_at'] ?? ''), (string)($a['created_at'] ?? ''));
        };
        usort($companies, $byNewest);
        usort($contacts, $byNewest);

        $shownCompanies = array_slice($companies, 0, $cap);
        $shownContacts  = array_slice($contacts, 0, max(0, $cap - count($shownCompanies)));
        $shown = count($shownCompanies) + count($shownContacts);
        $total = max($total ?? 0, count($companies) + count($contacts));

        return [
            'companies' => $shownCompanies,
            'contacts'  => $shownContacts,
            'total'     => $total,
            'more'      => max(0, $total - $shown),
        ];
    }
}
