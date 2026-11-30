<?php
declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/Services/Invoices/InvoiceReader.php';
require_once dirname(__DIR__, 3) . '/Core/Uploads.php';
require_once dirname(__DIR__, 2) . '/Products/Services/ProductQuickAddService.php';

/**
 * InvoiceLearnService — "Snap an invoice": Penny reads an invoice the owner already has and PROPOSES what she learned.
 *
 * Rules (docs/plans/2026-11-29-learn-from-photographed-invoices.md):
 *  1. The photo is reference data only. This class never creates an invoice, a payment, income or a ledger row, and never touches a
 *     closed year. The only writes are the pending batch row (invoice_learn_batches) and, on confirm, the services the owner kept
 *     (through ProductQuickAddService, the same path as Add > Service).
 *  2. Everything read is a proposal; confirmation writes only the rows the owner kept (they may correct a name or a price).
 *  3. Clients on an invoice are other people's data: shown as "seen on this invoice", never created, never shared.
 *  4. Penny gives no financial or tax advice: the identity and tax lines are "what I read", nothing more.
 * No namespace / no autoloader: require_once and `new`.
 */
class InvoiceLearnService
{
    public const MAX_BYTES = 10 * 1024 * 1024;
    public const MAX_PAGES = InvoiceReader::MAX_PAGES;
    public const MAX_TOTAL_BYTES = 24 * 1024 * 1024;   // all pages of one invoice (the phone refuses the same)
    public const USER_DAILY_READS = 20;                // reads (each one is a paid model call) per person per day, retries included
    public const STALE_READING_SECONDS = 300;          // a read that never finished (server stopped) can be taken again after this
    public const UNREAD_KEEP_DAYS = 7;                 // photos not yet read (or that failed) are deleted after this
    public const READY_KEEP_DAYS = 30;                 // proposals nobody confirmed are dropped after this
    private const TYPES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'application/pdf' => 'pdf'];

    private PDO $db;
    /** @var callable|null fn(list<string> $paths): array{ok,error,model,cost_usd,ms,fields} — tests inject */
    private $reader;
    private ?string $dir;

    public function __construct(PDO $db, ?callable $reader = null, ?string $dir = null)
    {
        $this->db = $db;
        $this->reader = $reader;
        $this->dir = $dir;
    }

    /** Who may use Snap an invoice: an admin, or anyone with billing.edit (the same key as Add > Service). */
    public static function mayUse(string $role, bool $hasBillingEdit): bool
    {
        return $role === 'admin' || $hasBillingEdit;
    }

    public function ready(): bool
    {
        try {
            $this->db->query('SELECT claim_token FROM invoice_learn_batches LIMIT 1');
            $this->db->query('SELECT 1 FROM invoice_learn_usage LIMIT 1');
            return true;
        } catch (Throwable $e) {
            return false;
        }
    }

    /**
     * @param array $files list of ['tmp_name','name','size','error'] (the pages, in order)
     * @return array{success:bool, error?:string, http_code?:int, batch?:array}
     */
    public function submit(int $userId, string $clientKey, array $files): array
    {
        if (!$this->ready()) return ['success' => false, 'error' => 'Invoice reading needs migrations 1465 and 1466.', 'http_code' => 503];
        // The key is the phone's own opaque id for this invoice: kept exactly or refused (never trimmed into another invoice's key).
        // No key = a one-off upload with a key of its own.
        $this->purgeOld();   // expiry runs on every upload (and on every open), never only on some path
        if ($clientKey === '') $clientKey = 'srv-' . bin2hex(random_bytes(10));
        if (!preg_match('/^[A-Za-z0-9_-]{1,64}$/', $clientKey)) return ['success' => false, 'error' => 'Bad upload key.', 'http_code' => 400];
        if ($clientKey !== '') {
            $st = $this->db->prepare('SELECT id FROM invoice_learn_batches WHERE user_id = ? AND client_key = ? LIMIT 1');
            $st->execute([$userId, $clientKey]);
            $id = $st->fetchColumn();
            if ($id !== false) {
                $b = $this->view($userId, (int)$id);
                // A retry of an upload that is already read answers with the same batch; one that never got read (or failed) is read now.
                // 'reading' goes through the claim too: only one request at a time reads a batch (a read that never finished is taken again after a while).
                if ($b && !in_array($b['status'], ['pending', 'failed', 'reading'], true)) return ['success' => true, 'batch' => $b];
                return $this->readBatch($userId, (int)$id);
            }
        }
        $files = array_values($files);
        if (!$files) return ['success' => false, 'error' => 'No pages were sent.', 'http_code' => 400];
        if (count($files) > self::MAX_PAGES) return ['success' => false, 'error' => 'An invoice can have up to ' . self::MAX_PAGES . ' pages.', 'http_code' => 400];
        if ($this->atDailyLimit($userId)) return ['success' => false, 'error' => self::LIMIT_TEXT, 'http_code' => 422];

        $dir = $this->dir ?? uploadsDir('invoice-learn');
        if (!is_file($dir . '/.htaccess')) @file_put_contents($dir . '/.htaccess', "Options -Indexes\nRequire all denied\n");
        if (!is_file($dir . '/.htaccess')) return ['success' => false, 'error' => 'Could not protect the invoice folder.', 'http_code' => 500];   // fail closed
        $names = [];
        $fail = function (string $msg, int $code) use (&$names, $dir): array {
            foreach ($names as $n) @unlink($dir . '/' . $n);
            return ['success' => false, 'error' => $msg, 'http_code' => $code];
        };
        $total = 0;
        $pageTotal = 0;
        foreach ($files as $i => $f) {
            if (($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || empty($f['tmp_name'])) return $fail('A page did not upload.', 400);
            $size = (int)($f['size'] ?? filesize((string)$f['tmp_name']));
            if ($size <= 0 || $size > self::MAX_BYTES) return $fail('A page is too big (10 MB at most).', 413);
            $type = (string)(mime_content_type((string)$f['tmp_name']) ?: '');
            if (!isset(self::TYPES[$type])) return $fail('Photos (JPEG, PNG) and PDFs only.', 415);
            $total += $size;
            if ($total > self::MAX_TOTAL_BYTES) return $fail('Those pages add up to too much (24 MB at most).', 413);
            // The limit is on PAGES, not files: a PDF counts every page it holds.
            $pp = $type === 'application/pdf' ? self::pdfPages((string)$f['tmp_name']) : 1;
            if ($pp === null) return $fail("I couldn't count the pages in that PDF. Photograph the pages instead.", 400);
            $pageTotal += $pp;
            if ($pageTotal > self::MAX_PAGES) return $fail('An invoice can have up to ' . self::MAX_PAGES . ' pages.', 400);
            $name = 'u' . $userId . '-' . bin2hex(random_bytes(8)) . '-p' . ($i + 1) . '.' . self::TYPES[$type];
            $ok = is_uploaded_file((string)$f['tmp_name']) ? move_uploaded_file((string)$f['tmp_name'], $dir . '/' . $name)
                : @copy((string)$f['tmp_name'], $dir . '/' . $name);   // copy: tests
            if (!$ok) return $fail('Could not keep the page.', 500);
            $names[] = $name;
        }
        $ins = $this->db->prepare("INSERT INTO invoice_learn_batches (user_id, client_key, status, page_count, pages_json) VALUES (?, ?, 'pending', ?, ?)");
        $ins->execute([$userId, $clientKey, $pageTotal, json_encode($names)]);
        return $this->readBatch($userId, (int)$this->db->lastInsertId());
    }

    /**
     * Reads a batch's pages and stores the proposals. Only the request that wins the claim (pending/failed -> reading) calls the model,
     * so a retry or a second upload with the same key can never bill twice. A failed read leaves it 'failed' (the phone offers a retry).
     * The photos are deleted as soon as they are read: the proposals are all the review needs.
     */
    private function readBatch(int $userId, int $id): array
    {
        $row = $this->row($userId, $id);
        if (!$row) return ['success' => false, 'error' => 'Not found.', 'http_code' => 404];
        // 1. Claim the batch with a token of our own. Only the holder of the token may finish it, so a read that was taken over
        //    after it stalled can never overwrite the newer answer (and a second request can never read at the same time).
        $token = bin2hex(random_bytes(8));
        $claim = $this->db->prepare("UPDATE invoice_learn_batches SET status = 'reading', claim_token = ?, read_count = read_count + 1 WHERE id = ? AND user_id = ? AND (status IN ('pending','failed') OR (status = 'reading' AND " . $this->olderThanSql('updated_at', self::STALE_READING_SECONDS) . "))");
        $claim->execute([$token, $id, $userId]);
        if ($claim->rowCount() < 1) return $this->answer($userId, $id);   // someone else is reading it (or it is done): same answer
        // 2. Take one of today's reads in a single statement (check and count together, so two requests cannot both pass).
        if (!$this->takeRead($userId)) {
            $back = in_array($row['status'], ['pending', 'failed'], true) ? $row['status'] : 'failed';
            $this->db->prepare("UPDATE invoice_learn_batches SET status = ?, claim_token = NULL WHERE id = ? AND claim_token = ?")->execute([$back, $id, $token]);
            return ['success' => false, 'error' => self::LIMIT_TEXT, 'http_code' => 422];
        }
        $dir = $this->dir ?? uploadsDir('invoice-learn');
        $paths = [];
        foreach ((array)json_decode((string)$row['pages_json'], true) as $n) $paths[] = $dir . '/' . basename((string)$n);
        try {
            $r = $this->reader ? ($this->reader)($paths) : InvoiceReader::read($paths, $this->db);
        } catch (Throwable $e) {
            error_log('InvoiceLearnService read: ' . $e->getMessage());
            $r = ['ok' => false, 'error' => 'exception'];
        }
        if (empty($r['ok'])) {
            $done = $this->db->prepare("UPDATE invoice_learn_batches SET status = 'failed', error = ?, claim_token = NULL WHERE id = ? AND claim_token = ?");
            $done->execute([substr((string)($r['error'] ?? 'read_failed'), 0, 80), $id, $token]);
        } else {
            $res = self::proposals((array)$r['fields']);
            $status = $res['rows'] ? 'ready' : 'nothing';
            $done = $this->db->prepare('UPDATE invoice_learn_batches SET status = ?, error = NULL, result_json = ?, model = ?, cost_usd = ?, claim_token = NULL WHERE id = ? AND claim_token = ?');
            $done->execute([$status, json_encode($res), substr((string)($r['model'] ?? ''), 0, 64), (float)($r['cost_usd'] ?? 0), $id, $token]);
            if ($done->rowCount() > 0) $this->deleteFiles($row);   // only the holder of the claim cleans up
        }
        return $this->answer($userId, $id);
    }

    /** The reply for a batch: a failed read is an error answer (with the batch, so the phone can say why and offer a retry). */
    private function answer(int $userId, int $id): array
    {
        $b = $this->view($userId, $id);
        if ($b && $b['status'] === 'failed') return ['success' => false, 'error' => (string)($b['error'] ?? "I couldn't read that one. Try again."), 'batch' => $b];
        return ['success' => true, 'batch' => $b];
    }

    public const LIMIT_TEXT = "That's a lot of invoices for one day. Try again tomorrow.";

    /** Words for a stored reader code. The code itself never reaches the phone. */
    public static function plainError(?string $code): ?string
    {
        if ($code === null || $code === '') return null;
        if (preg_match('/^unreadable_page_(\d+)$/', $code, $m)) return "I couldn't read page " . (int)$m[1] . '. Take it again, a bit clearer.';
        if ($code === 'daily_cap') return 'Reading invoices is busy today. Try again tomorrow.';
        if ($code === 'no_image_block') return "I couldn't open those pages. Take them again.";
        return "I couldn't read that one. Try again.";
    }

    /**
     * Pages in a PDF, counted from the file itself (page objects, or the page tree's /Count; page lists packed inside compressed
     * object streams are unpacked first). Null when the count cannot be determined: the upload is then refused, never guessed.
     */
    public static function pdfPages(string $path): ?int
    {
        $c = (string)@file_get_contents($path);
        $scan = $c;
        if (preg_match_all('#/Type\s*/ObjStm.{0,400}?stream\r?\n(.*?)endstream#s', $c, $m)) {
            foreach (array_slice($m[1], 0, 200) as $z) {
                $d = @gzuncompress($z, 8 * 1024 * 1024);
                if ($d !== false) $scan .= "\n" . $d;
                else return null;   // an object stream we cannot open (another filter): its pages are hidden, so refuse rather than guess
            }
        }
        $n = (int)preg_match_all('#/Type\s*/Page(?![A-Za-z])#', $scan);
        if ($n > 0) return $n;
        if (preg_match_all('#/Count\s+(\d+)#', $scan, $m) && $m[1]) return max(1, (int)max(array_map('intval', $m[1])));
        return null;
    }

    private function sqlite(): bool
    {
        return $this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
    }

    /** SQL for "<col> is more than N seconds ago" on the database's own clock (MySQL in production, SQLite in tests). */
    private function olderThanSql(string $col, int $seconds): string
    {
        $seconds = max(0, $seconds);
        return $this->sqlite() ? "(strftime('%s','now') - strftime('%s', $col)) > $seconds" : "TIMESTAMPDIFF(SECOND, $col, NOW()) > $seconds";
    }

    /** True when this person has used today's reads (read only; takeRead is the one that counts). */
    private function atDailyLimit(int $userId): bool
    {
        $st = $this->db->prepare('SELECT used FROM invoice_learn_usage WHERE user_id = ? AND usage_day = ?');
        $st->execute([$userId, date('Y-m-d')]);
        return (int)$st->fetchColumn() >= self::USER_DAILY_READS;
    }

    /** Takes one of today's reads. The check and the count are ONE statement, so concurrent requests cannot both pass. */
    private function takeRead(int $userId): bool
    {
        $day = date('Y-m-d');
        try {
            $this->db->prepare('INSERT INTO invoice_learn_usage (user_id, usage_day, used) VALUES (?, ?, 0)')->execute([$userId, $day]);
        } catch (Throwable $e) {
            // the day's row already exists
        }
        $st = $this->db->prepare('UPDATE invoice_learn_usage SET used = used + 1 WHERE user_id = ? AND usage_day = ? AND used < ?');
        $st->execute([$userId, $day, self::USER_DAILY_READS]);
        return $st->rowCount() > 0;
    }

    /** Deletes the stored photos of a batch. Safe to call twice. */
    private function deleteFiles(array $row): void
    {
        $dir = $this->dir ?? uploadsDir('invoice-learn');
        foreach ((array)json_decode((string)($row['pages_json'] ?? ''), true) as $n) @unlink($dir . '/' . basename((string)$n));
    }

    /** Kaname's list: one quiet Penny item while read invoices wait for the owner's review. Read only; no item when none wait. */
    public const BRIEF_KIND = 'penny:invoice_learn_ready';

    public function briefItems(): array
    {
        try {
            if (!$this->ready()) return [];
            $n = (int)$this->db->query("SELECT COUNT(*) FROM invoice_learn_batches WHERE status = 'ready'")->fetchColumn();
        } catch (Throwable $e) {
            return [];
        }
        return self::briefItemsFor($n);
    }

    /** Pure. */
    public static function briefItemsFor(int $ready): array
    {
        if ($ready < 1) return [];
        $text = $ready === 1 ? 'Penny read an invoice and found services for your list. Take a look.'
            : "Penny read $ready invoices and found services for your list. Take a look.";
        return [['key' => self::BRIEF_KIND, 'kind' => self::BRIEF_KIND, 'priority' => 2, 'text' => $text, 'url' => '/crm/expenses_appstack.php', 'value' => null]];
    }

    /** Photos not read (or that failed) are deleted after UNREAD_KEEP_DAYS; proposals nobody confirmed are dropped after READY_KEEP_DAYS. Cheap: runs on a new upload. */
    public function purgeOld(): void
    {
        try {
            $q = "SELECT * FROM invoice_learn_batches WHERE (status IN ('pending','failed','reading','confirming') AND " . $this->olderThanSql('updated_at', self::UNREAD_KEEP_DAYS * 86400)
               . ") OR (status IN ('ready','nothing') AND " . $this->olderThanSql('updated_at', self::READY_KEEP_DAYS * 86400) . ') LIMIT 50';
            foreach ($this->db->query($q)->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $this->deleteFiles($row);
                $this->db->prepare("UPDATE invoice_learn_batches SET status = 'discarded', result_json = NULL WHERE id = ?")->execute([(int)$row['id']]);
            }
        } catch (Throwable $e) {
            error_log('InvoiceLearnService purge (non-fatal): ' . $e->getMessage());
        }
    }

    /**
     * Pure. What the reader found, as proposals: one row per distinct service or product (a name seen on several lines is one
     * row, with how many times and its usual price), plus read-only notes. Lines with no price are not proposed.
     *
     * @return array{rows:list<array>, notes:array}
     */
    public static function proposals(array $f): array
    {
        $by = [];
        foreach ((array)($f['lines'] ?? []) as $l) {
            $name = trim((string)($l['description'] ?? ''));
            if ($name === '') continue;
            $qty = isset($l['quantity']) && $l['quantity'] > 0 ? (float)$l['quantity'] : null;
            $price = isset($l['unit_price']) ? (float)$l['unit_price'] : null;
            if ($price === null && isset($l['amount'])) $price = $qty && $qty > 0 ? round((float)$l['amount'] / $qty, 2) : (float)$l['amount'];
            if ($price === null || $price < 0 || $price > 1000000) continue;
            $key = mb_strtolower($name);
            $by[$key]['name'] = $by[$key]['name'] ?? $name;
            $by[$key]['prices'][] = round($price, 2);
            $by[$key]['unit'] = $by[$key]['unit'] ?? (string)($l['unit'] ?? '');
            $by[$key]['detail'] = $by[$key]['detail'] ?? (string)($l['detail'] ?? '');
        }
        $rows = [];
        $i = 0;
        foreach ($by as $g) {
            $p = $g['prices'];
            sort($p);
            $n = count($p);
            $median = $n % 2 ? $p[intdiv($n, 2)] : round(($p[$n / 2 - 1] + $p[$n / 2]) / 2, 2);
            $rows[] = ['id' => 'r' . (++$i), 'name' => $g['name'], 'price' => $median, 'unit' => $g['unit'], 'times_seen' => $n,
                'detail' => mb_substr($g['detail'], 0, 200)];
        }
        $b = (array)($f['business'] ?? []);
        $inv = (array)($f['invoice'] ?? []);
        $taxes = [];
        foreach ((array)($f['taxes'] ?? []) as $t) {
            if (!empty($t['name'])) $taxes[] = ['name' => $t['name'], 'rate' => $t['rate'] ?? null];
        }
        $client = trim((string)(($f['client']['name'] ?? '')));
        return ['rows' => $rows, 'notes' => [
            'business' => array_filter(['name' => $b['name'] ?? '', 'address' => $b['address'] ?? '', 'phone' => $b['phone'] ?? '',
                'email' => $b['email'] ?? '', 'tax_number' => $b['tax_number'] ?? ''], static fn($v) => $v !== ''),
            'invoice' => array_filter(['number' => $inv['number'] ?? '', 'date' => $inv['date'] ?? ''], static fn($v) => $v !== ''),
            'taxes' => $taxes,
            'client_seen' => $client,   // shown as "seen on this invoice"; never created, never shared
        ]];
    }

    private function row(int $userId, int $id): ?array
    {
        $st = $this->db->prepare('SELECT * FROM invoice_learn_batches WHERE id = ? AND user_id = ? LIMIT 1');
        $st->execute([$id, $userId]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r ?: null;
    }

    /** The phone's view of one batch: status, rows and notes. Null when it is not this user's. */
    public function view(int $userId, int $id): ?array
    {
        $r = $this->row($userId, $id);
        if (!$r) return null;
        $res = $r['result_json'] ? (array)json_decode((string)$r['result_json'], true) : ['rows' => [], 'notes' => []];
        return ['id' => (int)$r['id'], 'status' => (string)$r['status'], 'pages' => (int)$r['page_count'], 'error' => self::plainError($r['error'] !== null ? (string)$r['error'] : null),
            'rows' => $res['rows'] ?? [], 'notes' => $res['notes'] ?? [], 'created_at' => (string)$r['created_at']];
    }

    /** This user's batches still waiting for them (ready or nothing found), newest first, so a review survives a closed app. */
    public function open(int $userId): array
    {
        $this->purgeOld();
        $st = $this->db->prepare("SELECT id FROM invoice_learn_batches WHERE user_id = ? AND status IN ('ready','nothing','failed') ORDER BY id DESC LIMIT 20");
        $st->execute([$userId]);
        return array_values(array_filter(array_map(fn($id) => $this->view($userId, (int)$id), $st->fetchAll(PDO::FETCH_COLUMN))));
    }

    /**
     * Writes ONLY the kept rows. $keep: list of ['id' => 'r1', 'name'? , 'price'?, 'unit'?] (the owner's corrections win).
     * @return array{success:bool, error?:string, http_code?:int, added:int, already:int, skipped:int, results:list<array>}
     */
    public function confirm(int $userId, int $id, array $keep, ?int $actorId = null): array
    {
        $none = ['added' => 0, 'already' => 0, 'skipped' => 0, 'results' => []];
        $b = $this->row($userId, $id);
        if (!$b) return ['success' => false, 'error' => 'Not found.', 'http_code' => 404] + $none;
        if ($b['status'] === 'confirmed') return $this->confirmedReply($b);   // a retry after a lost answer: the first answer again
        // Claim the batch before any service is written: two confirms at once (or a double tap) cannot both write.
        $claim = $this->db->prepare("UPDATE invoice_learn_batches SET status = 'confirming', claim_token = ? WHERE id = ? AND user_id = ? AND (status = 'ready' OR (status = 'confirming' AND " . $this->olderThanSql('updated_at', self::STALE_READING_SECONDS) . '))');
        $token = bin2hex(random_bytes(8));
        $claim->execute([$token, $id, $userId]);
        if ($claim->rowCount() < 1) {
            $now = $this->row($userId, $id);
            if ($now && $now['status'] === 'confirmed') return $this->confirmedReply($now);
            return ['success' => false, 'error' => 'Nothing to confirm on this one.', 'http_code' => 409] + $none;
        }
        $res = (array)json_decode((string)$b['result_json'], true);
        $known = [];
        foreach ((array)($res['rows'] ?? []) as $r) $known[(string)$r['id']] = $r;
        $svc = new ProductQuickAddService($this->db);
        $units = $this->unitTypes();
        $added = $already = 0;
        $results = [];
        $seen = [];
        foreach ($keep as $k) {
            $rid = (string)($k['id'] ?? '');
            if (!isset($known[$rid]) || isset($seen[$rid])) continue;   // only what was proposed, and each proposal once
            $seen[$rid] = true;
            // A confirm taken over after it stalled must stop: only the holder of the claim writes.
            if (!$this->holdsConfirm($id, $token)) return $this->lostConfirm($userId, $id, $none);
            $base = $known[$rid];
            $unit = trim((string)($k['unit'] ?? $base['unit'] ?? ''));
            $r = $svc->create([
                'name' => (string)($k['name'] ?? $base['name']),
                'price' => $k['price'] ?? $base['price'],
                'unit_type_id' => $units[mb_strtolower($unit)] ?? null,
                'description' => (string)($base['detail'] ?? ''),
            ], $actorId);
            if (!empty($r['ok'])) $added++;
            elseif (!empty($r['duplicate'])) $already++;
            $results[] = ['id' => $rid, 'ok' => !empty($r['ok']), 'duplicate' => !empty($r['duplicate']), 'message' => (string)($r['message'] ?? '')];
        }
        $failed = count(array_filter($results, static fn($x) => !$x['ok'] && !$x['duplicate']));
        if ($failed > 0) {
            // A kept service did not save: the batch goes back to 'ready' so the owner can try again (rows already added come back as "already").
            $this->db->prepare("UPDATE invoice_learn_batches SET status = 'ready' WHERE id = ? AND status = 'confirming' AND claim_token = ?")->execute([$id, $token]);
            return ['success' => false, 'error' => 'Some services could not be saved. Try again.', 'http_code' => 502, 'added' => $added, 'already' => $already, 'skipped' => count($known) - count($results), 'results' => $results];
        }
        $fin = $this->db->prepare("UPDATE invoice_learn_batches SET status = 'confirmed', kept_json = ?, confirmed_at = CURRENT_TIMESTAMP WHERE id = ? AND status = 'confirming' AND claim_token = ?");
        $fin->execute([json_encode(['ids' => array_map(static fn($x) => $x['id'], $results), 'added' => $added, 'already' => $already, 'skipped' => count($known) - count($results)]), $id, $token]);
        if ($fin->rowCount() < 1) return $this->lostConfirm($userId, $id, $none);
        $this->deleteFiles($b);
        return ['success' => true, 'added' => $added, 'already' => $already, 'skipped' => count($known) - count($results), 'results' => $results];
    }

    private function holdsConfirm(int $id, string $token): bool
    {
        $st = $this->db->prepare("SELECT 1 FROM invoice_learn_batches WHERE id = ? AND status = 'confirming' AND claim_token = ?");
        $st->execute([$id, $token]);
        return (bool)$st->fetchColumn();
    }

    /** This confirm lost its claim to a newer one: give the newer answer if there is one, else say it is in hand. */
    private function lostConfirm(int $userId, int $id, array $none): array
    {
        $now = $this->row($userId, $id);
        if ($now && $now['status'] === 'confirmed') return $this->confirmedReply($now);
        return ['success' => false, 'error' => 'Nothing to confirm on this one.', 'http_code' => 409] + $none;
    }

    private function confirmedReply(array $b): array
    {
        $k = (array)json_decode((string)$b['kept_json'], true);
        return ['success' => true, 'repeat' => true, 'added' => (int)($k['added'] ?? 0), 'already' => (int)($k['already'] ?? 0), 'skipped' => (int)($k['skipped'] ?? 0), 'results' => []];
    }

    public function discard(int $userId, int $id): bool
    {
        $row = $this->row($userId, $id);
        $st = $this->db->prepare("UPDATE invoice_learn_batches SET status = 'discarded' WHERE id = ? AND user_id = ? AND status IN ('ready','nothing','failed')");
        $st->execute([$id, $userId]);
        if ($st->rowCount() > 0 && $row) $this->deleteFiles($row);
        return $st->rowCount() > 0;
    }

    /** @return array<string,int> unit name or abbreviation (lower case) => unit_types.id */
    private function unitTypes(): array
    {
        $out = [];
        try {
            foreach ($this->db->query('SELECT id, name, abbreviation FROM unit_types')->fetchAll(PDO::FETCH_ASSOC) as $u) {
                $out[mb_strtolower((string)$u['name'])] = (int)$u['id'];
                if (!empty($u['abbreviation'])) $out[mb_strtolower((string)$u['abbreviation'])] = (int)$u['id'];
            }
        } catch (Throwable $e) {
        }
        return $out;
    }
}
