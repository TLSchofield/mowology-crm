<?php
declare(strict_types=1);

/** Audit history for changes to time_clock_entries. */
final class TimeEntryHistoryService
{
    private static bool $missingTableLogged = false;

    /** Build the value portion of a history row without touching the database. */
    public static function row(array $old, array $new, int $changedBy, string $source, string $reason, string $now): array
    {
        $reason = trim($reason);
        $reason = function_exists('mb_substr') ? mb_substr($reason, 0, 255) : substr($reason, 0, 255);
        return [
            'changed_by'       => $changedBy,
            'changed_at'       => $now,
            'source'           => $source,
            'old_clock_in'     => $old['clock_in'] ?? null,
            'old_clock_out'    => $old['clock_out'] ?? null,
            'old_total_minutes'=> isset($old['total_minutes']) ? (int)$old['total_minutes'] : null,
            'old_status'       => $old['status'] ?? null,
            'new_clock_in'     => $new['clock_in'] ?? null,
            'new_clock_out'    => $new['clock_out'] ?? null,
            'new_total_minutes'=> isset($new['total_minutes']) ? (int)$new['total_minutes'] : null,
            'new_status'       => $new['status'] ?? null,
            'reason'           => $reason,
        ];
    }

    /** Record one change. A not-yet-deployed history table must never stop clocking. */
    public static function record(PDO $db, int $entryId, int $userId, array $old, array $new, int $changedBy, string $source, string $reason): void
    {
        $row = self::row($old, $new, $changedBy, $source, $reason, date('Y-m-d H:i:s'));
        try {
            $s = $db->prepare("INSERT INTO time_entry_history
                (entry_id, user_id, changed_by, changed_at, source,
                 old_clock_in, old_clock_out, old_total_minutes, old_status,
                 new_clock_in, new_clock_out, new_total_minutes, new_status, reason)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
            $s->execute([
                $entryId, $userId, $row['changed_by'], $row['changed_at'], $row['source'],
                $row['old_clock_in'], $row['old_clock_out'], $row['old_total_minutes'], $row['old_status'],
                $row['new_clock_in'], $row['new_clock_out'], $row['new_total_minutes'], $row['new_status'], $row['reason'],
            ]);
        } catch (PDOException $e) {
            // The change is already saved: an audit-write failure must never fail the clock action or skip
            // what follows it (trip close, SMS in auto_clockout). Log it so the loss is visible (Codex 2026-12-03).
            if (!self::isMissingTable($e)) {
                error_log('[time-entry-history] not recorded for entry #' . $entryId . ': ' . $e->getMessage());
            } elseif (!self::$missingTableLogged) {
                error_log('[time-entry-history] table is not available yet; change was not recorded');
                self::$missingTableLogged = true;
            }
        }
    }

    private static function isMissingTable(PDOException $e): bool
    {
        return $e->getCode() === '42S02'
            || (stripos($e->getMessage(), 'time_entry_history') !== false
                && (stripos($e->getMessage(), 'exist') !== false || stripos($e->getMessage(), 'no such table') !== false));
    }

    /** History for one entry, newest change first. */
    public static function forEntry(PDO $db, int $entryId): array
    {
        try {
            $s = $db->prepare('SELECT * FROM time_entry_history WHERE entry_id = ? ORDER BY changed_at DESC, id DESC');
            $s->execute([$entryId]);
            return $s->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            if (self::isMissingTable($e)) return [];   // migration 1469 not run yet
            throw $e;
        }
    }
}
