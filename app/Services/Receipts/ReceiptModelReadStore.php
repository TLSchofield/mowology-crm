<?php
declare(strict_types=1);

/**
 * ReceiptModelReadStore — keeps what the live photo reader read, per receipt photo, so the nightly scorecard can
 * score the reader that is actually in use against the owner's approvals (table receipt_model_reads, migration 1462).
 *
 * Never throws: a missing table (migration not run yet) or a database fault only loses the stored copy.
 */
final class ReceiptModelReadStore
{
    /**
     * @param array $r          result of ReceiptReadCrossCheck::readChecked()
     * @param array $rulesRead  the rules parser's header values for the same photo (parsed['rules_read'] or the parse itself)
     */
    public static function save(PDO $db, int $mediaId, array $r, array $rulesRead): void
    {
        try {
            $keep = ['total', 'subtotal', 'gst', 'pst', 'date', 'vendor_hint', 'payment_method', 'card_last4'];
            $rules = [];
            foreach ($keep as $k) $rules[$k] = $rulesRead[$k] ?? null;
            $db->prepare("INSERT INTO receipt_model_reads
                (media_id, model, ok, error, escalated, arith, flags, read_json, first_json, rules_json, cost_usd, ms)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
               ->execute([
                   $mediaId, (string)($r['model'] ?? ''), !empty($r['ok']) ? 1 : 0, $r['error'] ?? null,
                   !empty($r['escalated']) ? 1 : 0, (string)($r['check']['arith'] ?? ''),
                   // reads_differ and rules_kind first (the scorecard counts them), the error text last and capped: the column is 255 wide
                   mb_substr(implode(',', array_merge($r['check']['flags'] ?? [],
                       array_map(static fn($f) => 'reads_differ:' . $f, (array)($r['reads_differ'] ?? [])),
                       !empty($r['check']['rules_kind']) ? ['rules_kind:' . str_replace(' ', '_', $r['check']['rules_kind'])] : [],
                       array_map(static fn($f) => mb_substr((string)$f, 0, 40), (array)($r['flags_extra'] ?? [])))), 0, 255),
                   json_encode($r['fields'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                   isset($r['both_reads']) ? json_encode($r['both_reads'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : (isset($r['first']) ? json_encode($r['first'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null),
                   json_encode($rules, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                   round((float)($r['cost_usd'] ?? 0), 6), (int)($r['ms'] ?? 0),
               ]);
        } catch (Throwable $e) {
            error_log('ReceiptModelReadStore (non-fatal): ' . $e->getMessage());
        }
    }
}
