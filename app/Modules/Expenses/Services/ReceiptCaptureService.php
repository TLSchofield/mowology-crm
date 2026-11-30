<?php
/**
 * ReceiptCaptureService — a phone's receipt in ONE call (Android native receipts 1.7.0, 2026-10-16).
 *
 * The photo is read (ReceiptIntakeService::intake, the same reader as every other surface) and saved as a
 * pending_approval expense through ExpenseGate — capture-only: approval stays on the desk / Penny's queue.
 * Why one call and not receipt-upload + expense-save (the iPhone's two steps): a phone queue that sends while
 * the signal comes and goes can lose the first answer, send the photo again and make a second expense.
 * Here every receipt carries the phone's own reference (client_ref, receipt_capture_keys, migration 1370):
 * a repeat answers with the expense already made.
 *
 * What the crew typed wins over what was read: a typed total replaces the read one (and when they differ,
 * the read tax split is dropped — the office checks it); the note becomes the description; a visit picked
 * on the phone gives the job and property. Pure parts (cleanRef, crewFields, buildInput) are tested.
 * Tenant-neutral; global namespace (require_once + new).
 */
declare(strict_types=1);

class ReceiptCaptureService
{
    public const SOURCE = 'phone_capture';
    public const DEFAULT_DESCRIPTION = 'From the phone - please review';
    public const MAX_TOTAL = 100000.0;

    private PDO $db;
    /** @var callable(int, array, ?float, ?float): array */
    private $intake;
    private ?ExpenseGate $gate;
    /** @var callable(array): array */
    private $anomaly;
    /** @var callable(int, int): bool  may this person tag this visit (crew on it, own timer, or office) */
    private $mayUseVisit;

    public function __construct(PDO $db, ?callable $intake = null, ?ExpenseGate $gate = null, ?callable $anomaly = null,
                                ?callable $mayUseVisit = null)
    {
        $this->db = $db;
        $this->intake = $intake ?? function (int $userId, array $file, ?float $lat, ?float $lng, ?array $deviceOcr = null, ?string $capturedAt = null): array {
            require_once APP_ROOT . '/Modules/Expenses/Services/ReceiptIntakeService.php';
            return (new ReceiptIntakeService($this->db))->intake($userId, $file, $lat, $lng, null, $deviceOcr, $capturedAt);
        };
        $this->gate = $gate;
        $this->anomaly = $anomaly ?? function (array $data): array {
            require_once APP_ROOT . '/Services/Receipts/AnomalyDetector.php';
            return detectAnomalies($data, $this->db);
        };
        // The timer's rule (Codex review 2026-10-16): a crew login tags only a visit it is on.
        $this->mayUseVisit = $mayUseVisit ?? function (int $visitId, int $userId): bool {
            require_once APP_ROOT . '/Modules/Team/Services/TimeclockFunctions.php';
            return userMayActOnVisit($visitId, $userId);
        };
    }

    /** The phone's reference: 8–64 letters, digits, '-' or '_'; anything else is no reference. */
    public static function cleanRef($ref): ?string
    {
        $ref = trim((string)$ref);
        return preg_match('/^[A-Za-z0-9_-]{8,64}$/', $ref) ? $ref : null;
    }

    /**
     * The crew's own fields from the request → {total: ?float, note: string, visit_id: ?int, lat: ?float, lng: ?float}.
     * A total must be a positive amount under MAX_TOTAL ("12,50" reads as 12.50, as on the iPhone).
     */
    public static function crewFields(array $post): array
    {
        $raw = str_replace([',', '$', ' '], ['.', '', ''], trim((string)($post['total'] ?? '')));
        $total = is_numeric($raw) ? round((float)$raw, 2) : null;
        if ($total !== null && ($total <= 0 || $total >= self::MAX_TOTAL)) $total = null;
        $note = trim(preg_replace('/\s+/u', ' ', (string)($post['note'] ?? '')));
        $num = static fn($v, float $lim) => (is_numeric($v) && abs((float)$v) <= $lim) ? (float)$v : null;
        $lat = $num($post['lat'] ?? null, 90); $lng = $num($post['lng'] ?? null, 180);
        if ($lat === null || $lng === null || ($lat == 0.0 && $lng == 0.0)) { $lat = null; $lng = null; }
        $fields = [
            'total'    => $total,
            'note'     => mb_substr($note, 0, 500),
            'visit_id' => ctype_digit((string)($post['visit_id'] ?? '')) && (int)$post['visit_id'] > 0 ? (int)$post['visit_id'] : null,
            'lat'      => $lat,
            'lng'      => $lng,
        ];
        // When the phone took the photo (its own clock), for the at-purchase GPS test; absent for older app versions.
        if (!empty($post['captured_at'])) $fields['captured_at'] = (string)$post['captured_at'];
        // The phone's own text read, when it sent one (DeviceOcrCompare.php); absent for older app versions.
        if (!empty($post['client_ocr_text'])) {
            require_once APP_ROOT . '/Services/Receipts/DeviceOcrCompare.php';
            $device = cleanDeviceOcr($post);
            if ($device) $fields['device_ocr'] = $device;
        }
        return $fields;
    }

    /**
     * The expense to save, from what was read (intake) and what the crew typed. Pure.
     * @param array      $intake ReceiptIntakeService::intake() result
     * @param array      $crew   crewFields()
     * @param array|null $visit  {plan_id, property_id} of the visit the crew picked
     */
    public static function buildInput(array $intake, array $crew, ?array $visit, string $today): array
    {
        $p = is_array($intake['parsed'] ?? null) ? $intake['parsed'] : [];
        $s = is_array($intake['suggestions'] ?? null) ? $intake['suggestions'] : [];
        $money = static fn($v) => is_numeric($v) ? round(max(0.0, (float)$v), 2) : 0.0;

        $readTotal = $money($p['total'] ?? null);
        $gst = $money($p['gst'] ?? null);
        $pst = $money($p['pst'] ?? null);
        $total = $readTotal;
        $typedDiffers = false;
        if ($crew['total'] !== null) {
            $typedDiffers = abs($crew['total'] - $readTotal) > 0.02;
            $total = $crew['total'];
        }
        if ($typedDiffers) {
            // The read split belongs to a different total; the office splits the tax on review.
            $gst = 0.0; $pst = 0.0; $sub = $total;
        } else {
            $sub = $money($p['subtotal'] ?? null);
            if ($sub <= 0 && $total > 0) $sub = round(max(0.0, $total - $gst - $pst), 2);
        }

        // The photo reader's unread amounts are NOT zero and a subtotal is never worked out from nothing: an unread tax is saved as
        // NULL (the column allows it), and with no subtotal read the amount is the whole total (no "total minus taxes" guess).
        $photo = ($p['reader'] ?? '') === 'photo_model' && !$typedDiffers;
        $gstOut = $photo && ($p['gst'] ?? null) === null ? null : number_format($gst, 2, '.', '');
        $pstOut = $photo && ($p['pst'] ?? null) === null ? null : number_format($pst, 2, '.', '');
        if ($photo && ($p['subtotal'] ?? null) === null) $sub = $total;

        $date = (string)($p['date'] ?? '');
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || $date > date('Y-m-d', strtotime($today . ' +1 day'))) $date = $today;

        $lines = [];
        foreach ((array)($p['line_items'] ?? []) as $it) {
            if (!is_array($it)) continue;
            $lines[] = [
                'name'       => (string)($it['name'] ?? 'Unknown Item'),
                'ocr_name'   => (string)($it['ocr_name'] ?? $it['name'] ?? ''),
                'quantity'   => $it['quantity'] ?? 1,
                'unit_price' => $it['unit_price'] ?? null,
                'line_total' => $it['line_total'] ?? $it['amount'] ?? 0,
                'sku_raw'    => $it['sku_raw'] ?? null,
                'product_id' => $it['product_id'] ?? null,
            ];
        }

        $ocrText = (string)($intake['ocr_text'] ?? '');
        // No review sheet on Android: the card the receipt names sets the payment method, and a decisive schedule
        // match (the crew's own visit, GPS on the property, bought during it) tags the job — the office can change both.
        $card = is_array($intake['card'] ?? null) ? $intake['card'] : null;
        $payment = (string)($card['payment_method'] ?? '') !== '' ? (string)$card['payment_method'] : (string)($p['payment_method'] ?? '');
        $auto = null;
        if (!$visit) {
            foreach ((array)($intake['job_suggestions'] ?? []) as $js) {
                if (is_array($js) && !empty($js['auto_select']) && !empty($js['plan_id'])) { $auto = $js; break; }
            }
        }
        return [
            'expense_date'        => $date,
            'vendor_id'           => !empty($s['vendor_id']) ? (int)$s['vendor_id'] : null,
            'vendor_name_raw'     => (string)($s['vendor_name'] ?? $p['vendor_hint'] ?? ''),
            'payment_method'      => $payment,
            'amount'              => number_format($sub, 2, '.', ''),
            'gst_amount'          => $gstOut,
            'pst_amount'          => $pstOut,
            'total'               => $total,
            'accounting_category' => (string)($s['accounting_category'] ?? ''),
            'job_id'              => $visit && !empty($visit['plan_id']) ? (int)$visit['plan_id'] : ($auto ? (int)$auto['plan_id'] : null),
            'property_id'         => $visit && !empty($visit['property_id']) ? (int)$visit['property_id'] : ($auto && !empty($auto['property_id']) ? (int)$auto['property_id'] : null),
            'description'         => $crew['note'] !== '' ? $crew['note'] : self::DEFAULT_DESCRIPTION,
            'receipt_media_id'    => (int)($intake['media_id'] ?? 0),
            'receipt_lat'         => $crew['lat'],
            'receipt_lng'         => $crew['lng'],
            'raw_ocr_json'        => $ocrText !== '' ? $ocrText : null,
            'ocr_parsed'          => $p ? json_encode($p) : null,
            'line_items_source'   => $p['line_items_source'] ?? null,
            'line_items'          => $typedDiffers ? [] : $lines,
            'typed_total'         => $typedDiffers,
        ];
    }

    /**
     * Read the photo and save the receipt — or answer with the one already saved for this reference.
     * @return array{http: int, body: array}
     */
    public function capture(int $userId, array $file, array $crew, string $ref, string $today): array
    {
        $lock = 'rcap:' . $userId . ':' . $ref;
        $this->lock($lock);
        try {
            $s = $this->db->prepare("SELECT id, media_id, expense_id FROM receipt_capture_keys WHERE user_id = ? AND client_ref = ? LIMIT 1");
            $s->execute([$userId, $ref]);
            $key = $s->fetch(PDO::FETCH_ASSOC) ?: null;
            if ($key && (int)$key['expense_id'] > 0) {
                return ['http' => 200, 'body' => ['success' => true, 'duplicate' => true] + $this->summary((int)$key['expense_id'])];
            }
            // The photo was stored last time but the answer stopped short: an expense made from it is this receipt.
            if ($key && (int)$key['media_id'] > 0) {
                $e = $this->db->prepare("SELECT id FROM expenses WHERE receipt_media_id = ? ORDER BY id LIMIT 1");
                $e->execute([(int)$key['media_id']]);
                $made = (int)($e->fetchColumn() ?: 0);
                if ($made > 0) {
                    $this->db->prepare("UPDATE receipt_capture_keys SET expense_id = ? WHERE id = ?")->execute([$made, (int)$key['id']]);
                    return ['http' => 200, 'body' => ['success' => true, 'duplicate' => true] + $this->summary($made)];
                }
            }

            $res = ($this->intake)($userId, $file, $crew['lat'], $crew['lng'], $crew['device_ocr'] ?? null, $crew['captured_at'] ?? null);
            if (empty($res['success'])) {
                $code = (int)($res['http_code'] ?? 500);
                return ['http' => $code >= 400 ? $code : 500, 'body' => ['success' => false, 'error' => (string)($res['error'] ?? 'Upload failed')]];
            }
            // Claim the reference with the stored photo BEFORE the expense, so a save that dies half-way is found above.
            $mediaId = (int)($res['media_id'] ?? 0) ?: null;
            if ($key) {
                $this->db->prepare("UPDATE receipt_capture_keys SET media_id = ? WHERE id = ?")->execute([$mediaId, (int)$key['id']]);
                $keyId = (int)$key['id'];
            } else {
                $this->db->prepare("INSERT INTO receipt_capture_keys (user_id, client_ref, media_id, expense_id, source, created_at)
                                    VALUES (?, ?, ?, NULL, 'app', ?)")->execute([$userId, $ref, $mediaId, date('Y-m-d H:i:s')]);
                $keyId = (int)$this->db->lastInsertId();
            }

            // A visit this person may not tag is dropped, not refused: the receipt still saves, the office sets the job.
            $visit = $crew['visit_id'] && ($this->mayUseVisit)($crew['visit_id'], $userId) ? $this->visit($crew['visit_id'], $today) : null;
            $input = self::buildInput($res, $crew, $visit, $today);
            $flags = ''; $score = 0;
            try {
                $a = ($this->anomaly)(array_merge($input, ['created_by' => $userId]));
                $flags = (string)($a['flags'] ?? ''); $score = (int)($a['score'] ?? 0);
            } catch (Throwable $e) {
                error_log('ReceiptCaptureService anomaly: ' . $e->getMessage());
            }

            // The photo reader's doubts become review flags (there is no review sheet on Android before the save).
            $readerCodes = self::readerFlagCodes(is_array($res['parsed'] ?? null) ? $res['parsed'] : []);
            if ($readerCodes) {
                $flags = implode(',', array_values(array_unique(array_merge($flags !== '' ? explode(',', $flags) : [], $readerCodes))));
                $score = max($score, 20);
            }

            $ocrd = !empty($input['raw_ocr_json']) && !empty($input['ocr_parsed']);
            $gate = $this->gate ?? $this->defaultGate();
            $created = $gate->apply(null, ExpenseGate::rowFromInput($input, [
                'expense_date'  => $input['expense_date'],
                'total'         => $input['total'],
                'anomaly_flags' => $flags !== '' ? $flags : null,
                'anomaly_score' => $score,
                'status'        => 'pending_approval',
                'created_by'    => $userId,
            ]) + ($input['line_items'] ? ['line_items' => $input['line_items']] : []),
                ['id' => $userId, 'kind' => 'user'], self::SOURCE, [
                'ocr_parsed'  => $ocrd ? $input['ocr_parsed'] : null,
                // A crew member's typed total is a correction: it teaches now, provisionally, like every phone save.
                'learn_now'   => $ocrd,
                'learn_lines' => $ocrd && !$input['typed_total'] ? $input : null,
                'price_intel' => !$input['typed_total'],
            ]);
            $expenseId = (int)$created['expense_id'];

            $this->db->prepare("UPDATE receipt_capture_keys SET expense_id = ? WHERE id = ?")->execute([$expenseId, $keyId]);

            // The expense table stores an unread tax as 0.00 (ExpenseGate normalises money columns), so the phone is told which
            // fields were NOT read: field_flags (true = needs the owner's eye) and the plain-words notes. Same as parsed.flags / parsed.reader_notes.
            $pp = is_array($res['parsed'] ?? null) ? $res['parsed'] : [];
            return ['http' => 200, 'body' => ['success' => true, 'duplicate' => false,
                'field_flags' => (object)(is_array($pp['flags'] ?? null) ? $pp['flags'] : []),
                'notes' => array_values((array)($pp['reader_notes'] ?? [])),
                'taxes_unread' => !empty($pp['taxes_unread'])] + $this->summary($expenseId)];
        } finally {
            $this->unlock($lock);
        }
    }

    /**
     * Review-flag codes (RiskExplainer) for what the photo reader doubted: unread taxes or a vendor that normally charges tax,
     * a total or date the independent read does not agree with (or whose own amounts do not fit), a date it could not read. Pure.
     *
     * @return list<string>
     */
    public static function readerFlagCodes(array $parsed): array
    {
        $f = (array)($parsed['reader_flags'] ?? []);
        $codes = [];
        if (array_intersect(['taxes_not_read', 'gst_not_read', 'pst_not_read', 'vendor_tax_check'], $f)) $codes[] = 'TAXES_NOT_READ';
        if (array_intersect(['sums_do_not_add_up', 'total_below_line', 'total_below_tax', 'total_is_tax_line', 'no_total', 'rules_total_differs', 'total_unverified', 'reads_differ:total'], $f)) $codes[] = 'TOTAL_CHECK';
        if (array_intersect(['reads_differ:subtotal', 'reads_differ:gst', 'reads_differ:pst'], $f)) $codes[] = 'AMOUNTS_CHECK';
        if (array_intersect(['no_date', 'date_differs', 'reads_differ:date'], $f)) $codes[] = 'DATE_CHECK';
        return $codes;
    }

    /** What the phone shows on its Sent list. */
    private function summary(int $expenseId): array
    {
        $s = $this->db->prepare("SELECT id, expense_date, total, vendor_name_raw, status FROM expenses WHERE id = ?");
        $s->execute([$expenseId]);
        $r = $s->fetch(PDO::FETCH_ASSOC) ?: [];
        return [
            'expense_id' => $expenseId,
            'date'       => $r['expense_date'] ?? null,
            'total'      => isset($r['total']) ? round((float)$r['total'], 2) : null,
            'vendor'     => (string)($r['vendor_name_raw'] ?? ''),
            'status'     => (string)($r['status'] ?? 'pending_approval'),
        ];
    }

    /** The picked visit's job (plan) and property — only a visit within two weeks of today. */
    private function visit(int $visitId, string $today): ?array
    {
        $s = $this->db->prepare("SELECT v.plan_id, p.property_id FROM job_visits v JOIN job_plans p ON p.id = v.plan_id
                                 WHERE v.id = ? AND v.scheduled_date BETWEEN ? AND ? LIMIT 1");
        $s->execute([$visitId, date('Y-m-d', strtotime($today . ' -14 days')), date('Y-m-d', strtotime($today . ' +14 days'))]);
        $r = $s->fetch(PDO::FETCH_ASSOC);
        return $r ? ['plan_id' => (int)$r['plan_id'], 'property_id' => (int)$r['property_id']] : null;
    }

    private function defaultGate(): ExpenseGate
    {
        require_once APP_ROOT . '/Modules/Expenses/Services/ExpenseGate.php';
        return new ExpenseGate($this->db);
    }

    private function lock(string $name): void
    {
        if ($this->db->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') return;
        $s = $this->db->prepare("SELECT GET_LOCK(?, 20)");
        $s->execute([$name]);
        if ((int)$s->fetchColumn() !== 1) throw new RuntimeException('Busy - try again');
    }

    private function unlock(string $name): void
    {
        if ($this->db->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') return;
        $this->db->prepare("SELECT RELEASE_LOCK(?)")->execute([$name]);
    }
}
