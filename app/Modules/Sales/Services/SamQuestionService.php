<?php
/**
 * SamQuestionService — what Sam asks Tim when he can't tell on his own.
 *
 * First kind: a quote that ran out (valid-until passed, last 120 days) with no acceptance.
 * Sam can't know whether it was lost, is still alive, or was agreed by phone, so he asks:
 *   lost  → quote marked expired (counts as lost in the win rate, no more follow-ups)
 *   keep  → valid-until moved 30 days on, so it comes back to the follow-up queue
 *   won   → records the yes (verbal approval) when the app asks (`record`), else hands back the quote page's URL (old apps)
 * Asked once per quote. Every answer is a lesson in Sam's brain ("quotes cleared up").
 *
 * No namespace / no autoloader in production: require_once and `new`.
 */
require_once __DIR__ . '/SalesDeskService.php';

class SamQuestionService
{
    public const ANSWERS = ['lost', 'keep', 'won'];
    public const LOOKBACK_DAYS = 120;
    public const KEEP_DAYS = 30;

    private PDO $db;

    public function __construct(PDO $db)
    {
        $this->db = $db;
    }

    public function ready(): bool
    {
        try {
            return $this->db->query("SHOW TABLES LIKE 'sam_questions'")->rowCount() > 0;
        } catch (Throwable $e) {
            return false;
        }
    }

    /** Ask about quotes that ran out. Cheap SQL — safe on card load. */
    public function scan(): int
    {
        if (!$this->ready()) return 0;
        $amt = SalesDeskService::AMOUNT_SQL;
        $notTest = SalesDeskService::NOT_TEST_SQL;
        $s = $this->db->prepare("
            INSERT IGNORE INTO sam_questions (kind, dedupe_key, quote_id, contact_id, amount)
            SELECT 'expired_quote', CONCAT('expired_quote:', q.id), q.id, q.contact_id, {$amt}
            FROM quotes q
            LEFT JOIN contacts c ON c.id = q.contact_id
            WHERE q.status IN ('sent', 'viewed') AND q.valid_until IS NOT NULL
              AND q.valid_until < CURDATE() AND q.valid_until >= DATE_SUB(CURDATE(), INTERVAL ? DAY)
              AND {$notTest}
        ");
        $s->execute([self::LOOKBACK_DAYS]);
        return $s->rowCount();
    }

    public function open(string $name = '', int $limit = 5): array
    {
        if (!$this->ready()) return [];
        $amt = SalesDeskService::AMOUNT_SQL;
        $rows = $this->db->query("
            SELECT sq.id, sq.quote_id, q.quote_number, q.valid_until, {$amt} AS amount, q.status,
                   c.first_name, c.last_name, co.company_name AS company_name, p.address
            FROM sam_questions sq
            JOIN quotes q ON q.id = sq.quote_id
            LEFT JOIN contacts c ON c.id = q.contact_id
            LEFT JOIN companies co ON co.id = q.company_id
            LEFT JOIN properties p ON p.id = q.property_id
            WHERE sq.status = 'open' AND q.status IN ('sent', 'viewed')
            ORDER BY amount DESC, sq.id
            LIMIT " . max(1, min(20, $limit))
        )->fetchAll(PDO::FETCH_ASSOC);
        return array_map(fn($r) => [
            'id'       => (int)$r['id'],
            'quote_id' => (int)$r['quote_id'],
            'question' => self::wording($r, $name),
        ], $rows);
    }

    /**
     * $record = the phone asked for the yes to be recorded in the same tap (verbal approval, as the quote page's own button does) instead of
     * handing back the quote page's URL. Old apps never send it and still get the URL.
     * @return array{ok: bool, message: string, url?: string, recorded?: bool}
     */
    public function answer(int $id, string $answer, int $userId, string $name = '', bool $record = false): array
    {
        if (!in_array($answer, self::ANSWERS, true)) return ['ok' => false, 'message' => 'Unknown answer'];
        $s = $this->db->prepare("SELECT quote_id, status FROM sam_questions WHERE id = ?");
        $s->execute([$id]);
        $q = $s->fetch(PDO::FETCH_ASSOC);
        if (!$q || $q['status'] !== 'open') return ['ok' => false, 'message' => 'Already answered'];
        $quoteId = (int)$q['quote_id'];

        // The yes is recorded FIRST: if it fails the question stays open, so the phone can simply try again.
        $recorded = null;
        if ($answer === 'won' && $record) {
            $recorded = $this->recordYes($quoteId, $userId, $name);
            if (!$recorded['ok']) return ['ok' => false, 'message' => $recorded['message'], 'recorded' => false];
        }

        $this->db->beginTransaction();
        try {
            $mark = $this->db->prepare("UPDATE sam_questions SET status = 'answered', answer = ?, answered_by = ?, answered_at = NOW() WHERE id = ? AND status = 'open'");
            $mark->execute([$answer, $userId, $id]);
            if ($mark->rowCount() !== 1) { $this->db->rollBack(); return ['ok' => false, 'message' => 'Already answered']; }   // a second tap that raced the first
            if ($answer === 'lost') {
                $this->db->prepare("UPDATE quotes SET status = 'expired' WHERE id = ? AND status IN ('sent', 'viewed')")->execute([$quoteId]);
            } elseif ($answer === 'keep') {
                $this->db->prepare("UPDATE quotes SET valid_until = DATE_ADD(CURDATE(), INTERVAL " . self::KEEP_DAYS . " DAY) WHERE id = ? AND status IN ('sent', 'viewed')")
                    ->execute([$quoteId]);
            }
            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        try {   // a lesson (head_lessons): what became of a quote Sam asked about
            if (!class_exists('HeadLessons')) require_once dirname(__DIR__, 3) . '/Services/HeadLessons.php';
            $n = $this->db->prepare("SELECT quote_number FROM quotes WHERE id = ?");
            $n->execute([$quoteId]);
            HeadLessons::recordQuietly($this->db, ['head' => 'sam', 'subject_kind' => 'quote', 'subject_key' => (string)$n->fetchColumn(),
                'field' => 'outcome', 'said' => 'waiting', 'correct' => $answer, 'source' => 'sam_question',
                'ref_type' => 'quote', 'ref_id' => $quoteId, 'corrected_by' => $userId]);
        } catch (Throwable $e) { /* never blocks the answer */ }
        if (function_exists('logActivityExtended')) {
            $what = ['lost' => 'marked lost (expired) from Sam\'s question', 'keep' => 'kept open another ' . self::KEEP_DAYS . ' days from Sam\'s question',
                     'won' => 'Tim said it was won another way (Sam\'s question)'][$answer];
            logActivityExtended($userId, 'Quote ' . $answer, 'Quote ' . $what, null, null, $quoteId);
        }
        $hi = $name !== '' ? ", {$name}" : '';
        $out = ['ok' => true, 'message' => [
            'lost' => "Got it{$hi} — marked lost. I won't chase it again.",
            'keep' => "Got it{$hi} — kept open " . self::KEEP_DAYS . " more days. It's back on my follow-up list.",
            'won'  => "Nice{$hi}. I'll open the quote so you can record the yes.",
        ][$answer]];
        if ($recorded !== null) {
            $out['message'] = $recorded['message'];
            $out['recorded'] = true;
        } elseif ($answer === 'won') {
            $out['url'] = '/crm/quotes/view.php?id=' . $quoteId;
        }
        return $out;
    }

    /**
     * "They said yes": the same verbal approval the quote page records (QuoteService::approveVerbal), then the same follow-through
     * (QuoteApprovalService::afterApproval: the job and its plan). Never throws: the answer is already saved.
     * @return array{ok: bool, message: string}
     */
    public function recordYes(int $quoteId, int $userId, string $name = ''): array
    {
        try {
            require_once dirname(__DIR__, 2) . '/Quotes/Services/QuoteService.php';
            $svc = new QuoteService($this->db);
            $q = $svc->getWithContact($quoteId);
            if (!$q) return ['ok' => false, 'message' => 'I could not find that quote to accept it.'];
            $num = (string)($q['quote_number'] ?? 'The quote');
            if (($q['status'] ?? '') === 'accepted') return ['ok' => true, 'message' => $num . ' was already accepted.'];
            if (!in_array($q['status'] ?? '', ['sent', 'viewed'], true)) return ['ok' => false, 'message' => $num . ' is ' . ($q['status'] ?? 'closed') . ', so I left it as it is.'];
            $c = $svc->resolveContact($q);
            $who = trim((string)($c['name'] ?? '')) ?: 'The client';
            $this->db->beginTransaction();
            try {
                $svc->approveVerbal($quoteId, $who, $name !== '' ? $name : 'the office', '');
                $this->db->commit();
            } catch (Throwable $e) {
                if ($this->db->inTransaction()) $this->db->rollBack();
                throw $e;
            }
            if (function_exists('logActivityExtended')) logActivityExtended($userId, 'Quote accepted (verbal)', $num . ' recorded as a yes from Sam\'s question', null, null, $quoteId);
            try {
                require_once dirname(__DIR__) . '/Services/QuoteApprovalService.php';
                (new QuoteApprovalService($this->db))->afterApproval($quoteId);
            } catch (Throwable $e) {
                error_log('[sam question] approval ' . $quoteId . ': ' . $e->getMessage());
                return ['ok' => true, 'message' => $num . ' is accepted, but its job did not start by itself. Check the Unscheduled tray.'];
            }
            return ['ok' => true, 'message' => $num . ' is accepted. The job is on its way.'];
        } catch (Throwable $e) {
            error_log('[sam question] record yes ' . $quoteId . ': ' . $e->getMessage());
            return ['ok' => false, 'message' => 'The quote did not accept. Try again in a moment.'];
        }
    }

    public function answeredCount(): int
    {
        if (!$this->ready()) return 0;
        return (int)$this->db->query("SELECT COUNT(*) FROM sam_questions WHERE status = 'answered'")->fetchColumn();
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Pure (unit tested)
    // ─────────────────────────────────────────────────────────────────────────

    public static function wording(array $r, string $name = ''): string
    {
        $who = trim((string)($r['first_name'] ?? '') . ' ' . (string)($r['last_name'] ?? '')) ?: ((string)($r['company_name'] ?? '') ?: 'a customer');
        $where = trim((string)($r['address'] ?? '')) !== '' ? ' at ' . $r['address'] : '';
        return sprintf('%s %s for %s%s (%s) ran out on %s and I never saw a yes. Lost, still alive, or did they say yes another way?',
            $name !== '' ? "Hey {$name} —" : 'Hey —',
            (string)$r['quote_number'], $who, $where,
            SalesDeskService::money((float)$r['amount']),
            date('M j', strtotime((string)$r['valid_until'])));
    }
}
