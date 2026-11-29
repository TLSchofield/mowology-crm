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

    public function ready(): bool
    {
        try {
            $this->db->query('SELECT 1 FROM invoice_learn_batches LIMIT 1');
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
        if (!$this->ready()) return ['success' => false, 'error' => 'Invoice reading needs migration 1465.', 'http_code' => 503];
        // The key is the phone's own opaque id for this invoice: kept exactly or refused (never trimmed into another invoice's key).
        // No key = a one-off upload with a key of its own.
        if ($clientKey === '') $clientKey = 'srv-' . bin2hex(random_bytes(10));
        if (!preg_match('/^[A-Za-z0-9_-]{1,64}$/', $clientKey)) return ['success' => false, 'error' => 'Bad upload key.', 'http_code' => 400];
        if ($clientKey !== '') {
            $st = $this->db->prepare('SELECT id FROM invoice_learn_batches WHERE user_id = ? AND client_key = ? LIMIT 1');
            $st->execute([$userId, $clientKey]);
            $id = $st->fetchColumn();
            if ($id !== false) {
                $b = $this->view($userId, (int)$id);
                // A retry of an upload that is already read answers with the same batch; one that never got read (or failed) is read now.
                if ($b && !in_array($b['status'], ['pending', 'failed'], true)) return ['success' => true, 'batch' => $b];
                return $this->readBatch($userId, (int)$id);
            }
        }
        $files = array_values($files);
        if (!$files) return ['success' => false, 'error' => 'No pages were sent.', 'http_code' => 400];
        if (count($files) > self::MAX_PAGES) return ['success' => false, 'error' => 'An invoice can have up to ' . self::MAX_PAGES . ' pages.', 'http_code' => 400];

        $dir = $this->dir ?? uploadsDir('invoice-learn');
        if (!is_file($dir . '/.htaccess')) @file_put_contents($dir . '/.htaccess', "Options -Indexes\nRequire all denied\n");
        if (!is_file($dir . '/.htaccess')) return ['success' => false, 'error' => 'Could not protect the invoice folder.', 'http_code' => 500];   // fail closed
        $names = [];
        $fail = function (string $msg, int $code) use (&$names, $dir): array {
            foreach ($names as $n) @unlink($dir . '/' . $n);
            return ['success' => false, 'error' => $msg, 'http_code' => $code];
        };
        foreach ($files as $i => $f) {
            if (($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || empty($f['tmp_name'])) return $fail('A page did not upload.', 400);
            $size = (int)($f['size'] ?? filesize((string)$f['tmp_name']));
            if ($size <= 0 || $size > self::MAX_BYTES) return $fail('A page is too big (10 MB at most).', 413);
            $type = (string)(mime_content_type((string)$f['tmp_name']) ?: '');
            if (!isset(self::TYPES[$type])) return $fail('Photos (JPEG, PNG) and PDFs only.', 415);
            $name = 'u' . $userId . '-' . bin2hex(random_bytes(8)) . '-p' . ($i + 1) . '.' . self::TYPES[$type];
            $ok = is_uploaded_file((string)$f['tmp_name']) ? move_uploaded_file((string)$f['tmp_name'], $dir . '/' . $name)
                : @copy((string)$f['tmp_name'], $dir . '/' . $name);   // copy: tests
            if (!$ok) return $fail('Could not keep the page.', 500);
            $names[] = $name;
        }
        $ins = $this->db->prepare("INSERT INTO invoice_learn_batches (user_id, client_key, status, page_count, pages_json) VALUES (?, ?, 'pending', ?, ?)");
        $ins->execute([$userId, $clientKey, count($names), json_encode($names)]);
        return $this->readBatch($userId, (int)$this->db->lastInsertId());
    }

    /** Reads a pending batch's pages and stores the proposals. A failed read leaves it 'failed' (the phone offers a retry). */
    private function readBatch(int $userId, int $id): array
    {
        $row = $this->row($userId, $id);
        if (!$row) return ['success' => false, 'error' => 'Not found.', 'http_code' => 404];
        $dir = $this->dir ?? uploadsDir('invoice-learn');
        $paths = [];
        foreach ((array)json_decode((string)$row['pages_json'], true) as $n) $paths[] = $dir . '/' . basename((string)$n);
        $r = $this->reader ? ($this->reader)($paths) : InvoiceReader::read($paths, $this->db);
        if (empty($r['ok'])) {
            $this->db->prepare("UPDATE invoice_learn_batches SET status = 'failed', error = ? WHERE id = ?")->execute([substr((string)($r['error'] ?? 'read_failed'), 0, 80), $id]);
        } else {
            $res = self::proposals((array)$r['fields']);
            $status = $res['rows'] ? 'ready' : 'nothing';
            $this->db->prepare('UPDATE invoice_learn_batches SET status = ?, error = NULL, result_json = ?, model = ?, cost_usd = ? WHERE id = ?')
                ->execute([$status, json_encode($res), substr((string)($r['model'] ?? ''), 0, 64), (float)($r['cost_usd'] ?? 0), $id]);
        }
        return ['success' => true, 'batch' => $this->view($userId, $id)];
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
        return ['id' => (int)$r['id'], 'status' => (string)$r['status'], 'pages' => (int)$r['page_count'], 'error' => $r['error'],
            'rows' => $res['rows'] ?? [], 'notes' => $res['notes'] ?? [], 'created_at' => (string)$r['created_at']];
    }

    /** This user's batches still waiting for them (ready or nothing found), newest first, so a review survives a closed app. */
    public function open(int $userId): array
    {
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
        $b = $this->row($userId, $id);
        if (!$b) return ['success' => false, 'error' => 'Not found.', 'http_code' => 404, 'added' => 0, 'already' => 0, 'skipped' => 0, 'results' => []];
        if ($b['status'] !== 'ready') return ['success' => false, 'error' => 'Nothing to confirm on this one.', 'http_code' => 409, 'added' => 0, 'already' => 0, 'skipped' => 0, 'results' => []];
        $res = (array)json_decode((string)$b['result_json'], true);
        $known = [];
        foreach ((array)($res['rows'] ?? []) as $r) $known[(string)$r['id']] = $r;
        $svc = new ProductQuickAddService($this->db);
        $units = $this->unitTypes();
        $added = $already = 0;
        $results = [];
        foreach ($keep as $k) {
            $rid = (string)($k['id'] ?? '');
            if (!isset($known[$rid])) continue;   // only what was proposed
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
            // A kept service did not save: the batch stays 'ready' so the owner can try again (rows already added come back as "already").
            return ['success' => false, 'error' => 'Some services could not be saved. Try again.', 'http_code' => 502, 'added' => $added, 'already' => $already, 'skipped' => count($known) - count($results), 'results' => $results];
        }
        $this->db->prepare("UPDATE invoice_learn_batches SET status = 'confirmed', kept_json = ?, confirmed_at = CURRENT_TIMESTAMP WHERE id = ?")
            ->execute([json_encode(array_map(static fn($x) => $x['id'], $results)), $id]);
        return ['success' => true, 'added' => $added, 'already' => $already, 'skipped' => count($known) - count($results), 'results' => $results];
    }

    public function discard(int $userId, int $id): bool
    {
        $st = $this->db->prepare("UPDATE invoice_learn_batches SET status = 'discarded' WHERE id = ? AND user_id = ? AND status IN ('ready','nothing','failed')");
        $st->execute([$id, $userId]);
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
