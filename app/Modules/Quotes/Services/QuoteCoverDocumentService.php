<?php
/**
 * QuoteCoverDocumentService — save a client's cover page and email it with the quotes (Tim, 2026-12-03:
 * "how come it doesn't save on the system and allow me to email it?"; email = cover plus the ticked quotes).
 *
 * Save: every save is a new version row in quote_covers (wording, properties, quotes) and the PDF file in this
 * business's pdfs/covers folder (PdfStore). Only the file NAME is stored; the path is rebuilt and checked on read.
 * Email: ONE email to one address with the cover PDF and each ticked quote's PDF attached, a "read and approve
 * online" link per quote, the building's property manager copied (QuoteRecipientService), then each quote is marked
 * sent exactly as a normal quote send does (QuoteSendService), and the send is logged in quote_cover_sends.
 * Nothing sends unless every PDF was made; a second send to the same address within two minutes is refused.
 *
 * Code before migration 1474: a missing table reads as "no saved covers" and a save says so instead of failing.
 * No namespace / no autoloader in production: require_once and `new`.
 */
declare(strict_types=1);

class QuoteCoverDocumentService
{
    private PDO $db;

    public function __construct(PDO $db)
    {
        $this->db = $db;
    }

    // ── pure helpers (tested) ────────────────────────────────────────────────

    /** A valid single email address, or null. */
    public static function cleanTo(string $to): ?string
    {
        $to = trim($to);
        return ($to !== '' && strlen($to) <= 255 && filter_var($to, FILTER_VALIDATE_EMAIL)) ? $to : null;
    }

    /** One line, no header injection, capped. */
    public static function cleanSubject(string $subject, string $fallback): string
    {
        $s = trim(preg_replace('/[\r\n\t]+/', ' ', $subject) ?? '');
        $s = mb_substr($s, 0, 200);
        return $s !== '' ? $s : $fallback;
    }

    public static function defaultSubject(string $clientName): string
    {
        $who = trim($clientName);
        return $who !== '' ? 'Quotes for ' . $who : 'Your quotes';
    }

    public static function defaultMessage(string $clientName): string
    {
        $who = trim($clientName) !== '' ? trim($clientName) : 'there';
        return "Hello {$who},\n\nThank you for the opportunity. Attached are a cover letter and a quote for each property. You can also read and approve each quote online with the links below.\n\nPlease let us know if you have any questions.";
    }

    /**
     * Quote ids that may go in the email: only quotes that are the open quote of one of THIS client's properties
     * (the page's sections). Anything else posted is dropped; order kept, duplicates removed.
     *
     * @param array<int,mixed> $requested
     * @param array<int,array<string,mixed>> $sections
     * @return int[]
     */
    public static function eligibleQuoteIds(array $requested, array $sections): array
    {
        $allowed = [];
        foreach ($sections as $s) {
            if (!empty($s['quote_id'])) {
                $allowed[(int)$s['quote_id']] = true;
            }
        }
        $out = [];
        foreach ($requested as $r) {
            $id = (int)$r;
            if ($id > 0 && isset($allowed[$id]) && !in_array($id, $out, true)) {
                $out[] = $id;
            }
        }
        return $out;
    }

    /**
     * The email's inner HTML: the owner's message (plain text, escaped, line breaks kept) then one link per quote.
     *
     * @param array<int,array{label:string,url:string}> $links
     */
    public static function emailInnerHtml(string $message, array $links): string
    {
        $msg = nl2br(htmlspecialchars(trim(str_replace(["\r\n", "\r"], "\n", $message)), ENT_QUOTES, 'UTF-8'));
        $html = '<p style="margin:0 0 16px 0;">' . $msg . '</p>';
        if ($links) {
            $html .= '<ul style="margin:0 0 16px 0;padding-left:20px;">';
            foreach ($links as $l) {
                $html .= '<li style="margin:0 0 8px 0;"><a href="' . htmlspecialchars($l['url'], ENT_QUOTES, 'UTF-8') . '">'
                    . htmlspecialchars($l['label'], ENT_QUOTES, 'UTF-8') . '</a></li>';
            }
            $html .= '</ul>';
        }
        return $html;
    }

    /**
     * The form values a saved cover puts back on the page.
     *
     * @param array<string,mixed> $row a quote_covers row
     * @return array{intro:string,closing:string,notes:array<int,string>,include:array<int,bool>}
     */
    public static function prefillFromRow(array $row): array
    {
        $notes = [];
        $include = [];
        $decoded = json_decode((string)($row['sections_text'] ?? ''), true);
        if (is_array($decoded)) {
            foreach ($decoded as $s) {
                if (!is_array($s) || empty($s['property_id'])) {
                    continue;
                }
                $pid = (int)$s['property_id'];
                $include[$pid] = true;
                $notes[$pid] = (string)($s['notes'] ?? '');
            }
        }
        return ['intro' => (string)($row['intro'] ?? ''), 'closing' => (string)($row['closing'] ?? ''), 'notes' => $notes, 'include' => $include];
    }

    /** Safe file name for a saved cover. */
    public static function fileName(string $clientName, int $version, int $id): string
    {
        $slug = trim((string)preg_replace('/[^A-Za-z0-9]+/', '-', $clientName), '-');
        return 'Cover-' . ($slug !== '' ? substr($slug, 0, 60) : 'client') . '-v' . $version . '-' . $id . '.pdf';
    }

    private static function tableMissing(PDOException $e): bool
    {
        $m = $e->getMessage();
        return ($e->errorInfo[1] ?? null) === 1146 || stripos($m, 'no such table') !== false || stripos($m, "doesn't exist") !== false;
    }

    /** Where this business's saved covers live. Overridden in tests. */
    protected function folder(): string
    {
        require_once dirname(__DIR__, 3) . '/Core/PdfStore.php';
        return PdfStore::dir('covers');
    }

    // ── save / read ──────────────────────────────────────────────────────────

    /**
     * Save one version. $clean is QuoteCoverService::fromForm()'s result (with client and date added).
     *
     * @return array{ok:bool,id:?int,version:?int,file:?string,error:?string}
     */
    public function save(?int $contactId, ?int $companyId, string $clientName, array $clean, string $pdfBytes, ?int $userId): array
    {
        $fail = static fn(string $m): array => ['ok' => false, 'id' => null, 'version' => null, 'file' => null, 'error' => $m];
        if ($pdfBytes === '' || strncmp($pdfBytes, '%PDF', 4) !== 0) {
            return $fail('The PDF could not be made.');
        }
        if (!$contactId && !$companyId) {
            return $fail('No client.');
        }
        $own = !$this->db->inTransaction();
        try {
            $col = $contactId ? 'contact_id' : 'company_id';
            $key = $contactId ?: $companyId;
            $st = $this->db->prepare("SELECT COALESCE(MAX(version), 0) + 1 FROM quote_covers WHERE {$col} = ?");
            $st->execute([$key]);
            $version = (int)$st->fetchColumn();

            $sections = [];
            foreach ((array)($clean['sections'] ?? []) as $s) {
                $sections[] = ['property_id' => (int)$s['property_id'], 'quote_id' => $s['quote_id'] ? (int)$s['quote_id'] : null, 'notes' => (string)$s['notes']];
            }
            $this->db->prepare("INSERT INTO quote_covers (contact_id, company_id, client_name, version, intro, closing, sections_text, pdf_file, created_by)
                VALUES (?, ?, ?, ?, ?, ?, ?, '', ?)")
                ->execute([$contactId ?: null, $contactId ? null : $companyId, mb_substr($clientName, 0, 255), $version,
                    (string)($clean['intro'] ?? ''), (string)($clean['closing'] ?? ''), json_encode($sections, JSON_UNESCAPED_UNICODE), $userId]);
            $id = (int)$this->db->lastInsertId();

            $file = self::fileName($clientName, $version, $id);
            $dir = $this->folder();
            if (!is_dir($dir) || @file_put_contents($dir . '/' . $file, $pdfBytes) === false) {
                $this->db->prepare('DELETE FROM quote_covers WHERE id = ?')->execute([$id]);
                return $fail('The PDF could not be stored.');
            }
            $this->db->prepare('UPDATE quote_covers SET pdf_file = ? WHERE id = ?')->execute([$file, $id]);
            return ['ok' => true, 'id' => $id, 'version' => $version, 'file' => $file, 'error' => null];
        } catch (PDOException $e) {
            if (self::tableMissing($e)) {
                return $fail('Saving covers is not set up yet. It switches on within a few minutes of the update; try again shortly.');
            }
            error_log('QuoteCoverDocumentService::save ' . $e->getMessage());
            return $fail('Could not save the cover.');
        }
    }

    /** @return array<string,mixed>|null */
    public function get(int $id): ?array
    {
        try {
            $st = $this->db->prepare('SELECT * FROM quote_covers WHERE id = ?');
            $st->execute([$id]);
            $r = $st->fetch(PDO::FETCH_ASSOC);
            return $r ?: null;
        } catch (PDOException $e) {
            return null;
        }
    }

    /** Does this saved cover belong to the client the page is open for? */
    public static function belongsTo(array $row, ?int $contactId, ?int $companyId): bool
    {
        if ($contactId) {
            return (int)($row['contact_id'] ?? 0) === $contactId;
        }
        return $companyId !== null && (int)($row['company_id'] ?? 0) === $companyId;
    }

    /** Absolute path of a saved cover's PDF, or null. The stored name is checked, never trusted as a path. */
    public function pdfPath(array $row): ?string
    {
        $f = (string)($row['pdf_file'] ?? '');
        if (!preg_match('/^[A-Za-z0-9._-]+\.pdf$/', $f) || strpos($f, '..') !== false) {
            return null;
        }
        $p = $this->folder() . '/' . $f;
        return is_file($p) && is_readable($p) ? $p : null;
    }

    /**
     * Saved covers for the client, newest first, each with its sends.
     *
     * @return array<int,array<string,mixed>>
     */
    public function listForClient(?int $contactId, ?int $companyId, int $limit = 15): array
    {
        if (!$contactId && !$companyId) {
            return [];
        }
        try {
            $col = $contactId ? 'contact_id' : 'company_id';
            $st = $this->db->prepare("SELECT id, version, created_at, pdf_file FROM quote_covers WHERE {$col} = ? ORDER BY id DESC LIMIT " . max(1, min(50, $limit)));
            $st->execute([$contactId ?: $companyId]);
            $rows = $st->fetchAll(PDO::FETCH_ASSOC);
            if (!$rows) {
                return [];
            }
            $ids = array_map(static fn($r) => (int)$r['id'], $rows);
            $in = implode(',', array_fill(0, count($ids), '?'));
            $sd = $this->db->prepare("SELECT cover_id, to_email, sent_at FROM quote_cover_sends WHERE cover_id IN ($in) ORDER BY id DESC");
            $sd->execute($ids);
            $sends = [];
            foreach ($sd->fetchAll(PDO::FETCH_ASSOC) as $s) {
                $sends[(int)$s['cover_id']][] = $s;
            }
            foreach ($rows as &$r) {
                $r['sends'] = $sends[(int)$r['id']] ?? [];
            }
            unset($r);
            return $rows;
        } catch (PDOException $e) {
            return [];
        }
    }

    // ── email ────────────────────────────────────────────────────────────────

    /**
     * Was a cover already emailed to this address for this client in the last two minutes? Every send saves a new
     * version, so this looks across all of the client's covers, not one. Uses the database's own clock.
     */
    public function recentSend(?int $contactId, ?int $companyId, string $to, int $seconds = 120): bool
    {
        if (!$contactId && !$companyId) {
            return false;
        }
        $mysql = $this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        $since = $mysql ? 'NOW() - INTERVAL ' . (int)$seconds . ' SECOND' : "datetime('now', '-" . (int)$seconds . " seconds')";
        $col = $contactId ? 'c.contact_id' : 'c.company_id';
        try {
            $st = $this->db->prepare("SELECT COUNT(*) FROM quote_cover_sends s JOIN quote_covers c ON c.id = s.cover_id
                WHERE {$col} = ? AND s.to_email = ? AND s.sent_at > {$since}");
            $st->execute([$contactId ?: $companyId, $to]);
            return (int)$st->fetchColumn() > 0;
        } catch (PDOException $e) {
            return false;
        }
    }

    /**
     * Who would be copied — shown to the owner before anything is sent.
     *
     * @param int[] $quoteIds
     * @return string[]
     */
    public function ccFor(array $quoteIds, ?int $contactId, string $to): array
    {
        require_once __DIR__ . '/QuoteRecipientService.php';
        try {
            return (new QuoteRecipientService($this->db))->ccEmailsForQuotes($quoteIds, $contactId, $to);
        } catch (Throwable $e) {
            return [];
        }
    }

    /**
     * Email a saved cover with the quotes' PDFs.
     *
     * @param int[] $quoteIds already passed through eligibleQuoteIds()
     * @param array{id?:int|string,name?:string} $user
     * @return array{ok:bool,message:string,cc:string[]}
     */
    public function send(int $coverId, array $quoteIds, string $to, string $subject, string $message, array $user, ?int $contactId, ?int $companyId = null): array
    {
        $no = static fn(string $m): array => ['ok' => false, 'message' => $m, 'cc' => []];
        $toClean = self::cleanTo($to);
        if ($toClean === null) {
            return $no('That email address does not look right.');
        }
        $cover = $this->get($coverId);
        if (!$cover) {
            return $no('That cover was not found.');
        }
        if (!self::belongsTo($cover, $contactId, $contactId ? null : $companyId)) {
            return $no('That cover belongs to another client, so nothing was sent.');
        }
        $coverPath = $this->pdfPath($cover);
        if ($coverPath === null) {
            return $no("The saved cover's PDF is missing, so nothing was sent. Save it again.");
        }

        $lock = 'mw_cover_send_' . ($cover['contact_id'] ? 'c' . (int)$cover['contact_id'] : 'k' . (int)$cover['company_id']);
        $held = false;
        try {
            $g = $this->db->prepare('SELECT GET_LOCK(?, 15)');
            $g->execute([$lock]);
            $held = (int)$g->fetchColumn() === 1;
        } catch (Throwable $e) { /* no named locks (SQLite tests) */ }
        if (!$held && $this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
            return $no('This cover is being sent right now. Try again in a moment.');
        }
        try {
            return $this->sendLocked($cover, $coverPath, $quoteIds, $toClean, $subject, $message, $user, $contactId);
        } finally {
            if ($held) {
                $this->db->prepare('SELECT RELEASE_LOCK(?)')->execute([$lock]);
            }
        }
    }

    private function sendLocked(array $cover, string $coverPath, array $quoteIds, string $to, string $subject, string $message, array $user, ?int $contactId): array
    {
        $no = static fn(string $m): array => ['ok' => false, 'message' => $m, 'cc' => []];
        $coverId = (int)$cover['id'];

        // Two clicks (or two tabs) must not email the client twice (checked inside the per-client lock).
        if ($this->recentSend($cover['contact_id'] ? (int)$cover['contact_id'] : null, $cover['company_id'] ? (int)$cover['company_id'] : null, $to)) {
            return $no('This was just sent to ' . $to . '. Wait a couple of minutes before sending it again.');
        }

        if (!function_exists('formatCurrency')) require_once APP_ROOT . '/Services/CrmFunctions.php';
        if (!function_exists('sendEmail')) require_once APP_ROOT . '/Services/Messaging/MessagingService.php';
        if (!function_exists('logQuoteSentEvent')) require_once APP_ROOT . '/Modules/Portfolio/Services/RoiFunctions.php';
        if (!class_exists('EmailWrapper')) require_once APP_ROOT . '/Services/Messaging/EmailWrapper.php';
        require_once __DIR__ . '/QuoteService.php';
        require_once __DIR__ . '/QuoteSendService.php';

        $svc = new QuoteService($this->db);
        $companyInfo = EmailWrapper::getCompanyInfo();
        $origin = QuoteSendService::origin($companyInfo['company_website'] ?? null);

        require_once PUBLIC_ROOT . '/crm/includes/pdf_bootstrap.php';
        require_once PUBLIC_ROOT . '/crm/includes/PdfGenerator.php';
        $pdfGen = new PdfGenerator();

        // Every PDF first: nothing is sent if one cannot be made.
        $attachments = [$coverPath => 'Cover-' . preg_replace('/[^A-Za-z0-9\-]+/', '-', (string)$cover['client_name']) . '.pdf'];
        $links = [];
        $quotes = [];
        foreach ($quoteIds as $qid) {
            $q = $svc->getWithContact((int)$qid);
            if (!$q) {
                return $no('A quote on the list was not found, so nothing was sent.');
            }
            $svc->ensureAccessToken((int)$qid, $q);
            try {
                $path = $pdfGen->getPdfPath('quote', (int)$qid);
                if (!$path) {
                    $r = $pdfGen->generateQuotePdf((int)$qid);
                    $path = !empty($r['success']) ? $r['path'] : null;
                }
            } catch (Throwable $e) {
                error_log('Cover send quote PDF: ' . $e->getMessage());
                $path = null;
            }
            if (!$path || !is_readable($path)) {
                return $no('The PDF for quote ' . $q['quote_number'] . " couldn't be made, so nothing was sent.");
            }
            $attachments[$path] = 'Quote-' . preg_replace('/[^A-Za-z0-9\-]+/', '', (string)$q['quote_number']) . '.pdf';
            $addr = trim((string)($q['property_address'] ?? ''));
            $links[] = [
                'label' => ($addr !== '' ? $addr . ': ' : '') . 'Quote ' . $q['quote_number'] . ' (' . formatCurrency($q['amount']) . ') - read and approve online',
                'url'   => $origin . '/customer/quote.php?token=' . $q['access_token'],
            ];
            $quotes[(int)$qid] = $q;
        }

        $fallback = self::defaultSubject((string)$cover['client_name']);
        $subject = self::cleanSubject($subject, $fallback);
        $body = EmailWrapper::wrap(self::emailInnerHtml(mb_substr($message, 0, 4000), $links), null, null, $companyInfo);
        $cc = $this->ccFor($quoteIds, $contactId, $to);

        // Record the send BEFORE the email goes, so the two-minute guard holds even if logging would fail afterwards;
        // if the email then fails, the record is taken back. No record, no email.
        try {
            $this->db->prepare('INSERT INTO quote_cover_sends (cover_id, to_email, cc_emails, subject, quote_ids, sent_by) VALUES (?, ?, ?, ?, ?, ?)')
                ->execute([$coverId, $to, mb_substr(implode(', ', $cc), 0, 1000), $subject, implode(',', $quoteIds), (int)($user['id'] ?? 0) ?: null]);
            $sendId = (int)$this->db->lastInsertId();
        } catch (Throwable $e) {
            error_log('Cover send log: ' . $e->getMessage());
            return $no("The send couldn't be recorded, so nothing was sent. Try again in a moment.");
        }
        $res = sendEmail($to, $subject, $body, null, '', $attachments, $cc);
        if (empty($res['success'])) {
            error_log('Cover email failed for cover ' . $coverId . ': ' . ($res['error'] ?? 'unknown'));
            try { $this->db->prepare('DELETE FROM quote_cover_sends WHERE id = ?')->execute([$sendId]); } catch (Throwable $e) { /* leaves a record: the guard errs on the safe side */ }
            return $no('The email could not be sent. Check the address and try again.');
        }

        // Sent. From here a bookkeeping slip must not read as "not sent".
        foreach ($quotes as $qid => $q) {
            try {
                $old = (string)$q['status'];
                $new = QuoteService::statusAfterSend($old);
                $svc->markSent($qid, 'email');
                if ($new !== $old) {
                    trackFieldChange('quote', $qid, 'status', $old, $new, (int)($user['id'] ?? 0));
                }
                logQuoteSentEvent($qid);
                logActivityExtended($user['id'] ?? null, 'Quote sent',
                    'Quote sent by email with the client cover page (email: ' . $to . ($cc ? ', cc: ' . implode(', ', $cc) : '') . ') with PDF attached',
                    null, null, $qid);
            } catch (Throwable $e) {
                error_log('Cover send quote bookkeeping ' . $qid . ': ' . $e->getMessage());
            }
        }
        return ['ok' => true, 'message' => 'Sent to ' . $to . ' with the cover and ' . count($quotes) . ' quote' . (count($quotes) === 1 ? '' : 's') . '.', 'cc' => $cc];
    }
}
