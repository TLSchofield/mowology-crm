<?php
/**
 * DraftQuoteEmailService — the phone's "Add their email" on a draft quote (Sam → Review quote).
 *
 * Fills the client's email only when it is empty, only for a draft quote, and only with a plain valid address.
 * It never overwrites an address someone already saved. No namespace / no autoloader: require_once and `new`.
 */
class DraftQuoteEmailService
{
    private PDO $db;

    public function __construct(PDO $db) { $this->db = $db; }

    /** The address as it will be stored, or null when it is not one. */
    public static function clean(string $raw): ?string
    {
        $e = strtolower(trim($raw));
        if ($e === '' || strlen($e) > 190) return null;
        return filter_var($e, FILTER_VALIDATE_EMAIL) ? $e : null;
    }

    /** @return array{ok: bool, message: string, error: ?string} */
    public function fill(int $quoteId, string $raw): array
    {
        $email = self::clean($raw);
        if ($email === null) return $this->no('That does not look like an email address.');
        $s = $this->db->prepare("SELECT status, contact_id FROM quotes WHERE id = ?");
        $s->execute([$quoteId]);
        $q = $s->fetch(PDO::FETCH_ASSOC);
        if (!$q) return $this->no('Quote not found.');
        if ($q['status'] !== 'draft') return $this->no('This quote has already gone out.');
        $cid = (int)($q['contact_id'] ?? 0);
        if ($cid <= 0) return $this->no('This quote has no client record to attach an email to.');
        // One statement: the quote must still be a draft for THIS contact at the moment of the write.
        $u = $this->db->prepare("UPDATE contacts SET email = ? WHERE id = ? AND (email IS NULL OR email = '')
                                 AND EXISTS (SELECT 1 FROM quotes WHERE quotes.id = ? AND quotes.status = 'draft' AND quotes.contact_id = contacts.id)");
        $u->execute([$email, $cid, $quoteId]);
        if ($u->rowCount() === 0) return $this->no('The client already has an email on file.');
        return ['ok' => true, 'message' => 'Email saved.', 'error' => null];
    }

    private function no(string $m): array { return ['ok' => false, 'message' => $m, 'error' => $m]; }
}
