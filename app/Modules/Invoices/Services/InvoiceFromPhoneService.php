<?php
/**
 * InvoiceFromPhoneService — what Add → Invoice shows (2026-11-08): finished visits really waiting on an invoice
 * (UnbilledVisitService's own definition, so contracts and pre-sold work never appear) and the draft invoices ready to
 * send. Creating and sending stay in InvoiceFromVisitService.
 */
declare(strict_types=1);

require_once __DIR__ . '/InvoiceRouting.php';
require_once dirname(__DIR__, 2) . '/Accounting/Services/TaxEngine.php';

class InvoiceFromPhoneService
{
    /** @var PDO */
    private $db;

    public function __construct(PDO $db)
    {
        $this->db = $db;
    }

    /**
     * Newest first; only the 'unbilled' bucket. Pure.
     * @return array<int, array{visit_id:int, plan_id:int, date:string, title:string, amount:float}>
     */
    public static function waiting(array $visits, string $today, int $limit = 100): array
    {
        $out = [];
        foreach ($visits as $v) {
            if (UnbilledVisitService::classify($v, $today) !== 'unbilled') continue;
            $out[] = ['visit_id' => (int)$v['id'], 'plan_id' => (int)$v['plan_id'], 'date' => (string)$v['scheduled_date'],
                      'title' => (string)($v['plan_title'] ?? 'Visit'), 'amount' => UnbilledVisitService::value($v)];
        }
        usort($out, static function ($a, $b) { return strcmp($b['date'], $a['date']) ?: $b['visit_id'] <=> $a['visit_id']; });
        return array_slice($out, 0, $limit);
    }

    /** @return array<int, array{visit_id:int, date:string, title:string, amount:float, client:string, address:string}> */
    public function unbilled(): array
    {
        $rows = self::waiting((new UnbilledVisitService($this->db))->visits(), date('Y-m-d'));
        if (!$rows) return [];
        $plans = implode(',', array_unique(array_map(static function ($r) { return (int)$r['plan_id']; }, $rows)));   // ints only
        $where = [];
        foreach ($this->db->query("
            SELECT jp.id, p.address, p.city, c.first_name, c.last_name
            FROM job_plans jp LEFT JOIN properties p ON p.id = jp.property_id LEFT JOIN contacts c ON c.id = p.site_contact_id
            WHERE jp.id IN ({$plans})
        ")->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $where[(int)$r['id']] = [
                'client'  => trim(($r['first_name'] ?? '') . ' ' . ($r['last_name'] ?? '')),
                'address' => trim(($r['address'] ?? '') . (!empty($r['city']) ? ', ' . $r['city'] : '')),
            ];
        }
        return array_map(static function ($r) use ($where) {
            $w = $where[$r['plan_id']] ?? ['client' => '', 'address' => ''];
            unset($r['plan_id']);
            return $r + $w;
        }, $rows);
    }

    /**
     * Only drafts this person made: from a visit, or stand-alone from the phone (createManual stamps source = 'phone_manual'). Contract
     * auto-drafts and invoices someone is holding on purpose must not be one tap from going out.
     * @return array<int, array{invoice_id:int, number:string, client:string, total:float}>
     */
    public function drafts(int $userId): array
    {
        $s = $this->db->prepare("
            SELECT i.id, i.invoice_number, i.total_amount, TRIM(CONCAT_WS(' ', c.first_name, c.last_name)) AS client
            FROM invoices i LEFT JOIN contacts c ON c.id = i.contact_id
            WHERE i.status = 'draft' AND i.created_by = ? AND i.contract_id IS NULL AND (i.visit_id IS NOT NULL OR i.source = 'phone_manual')
            ORDER BY i.created_at DESC
            LIMIT 50
        ");
        $s->execute([$userId]);
        $rows = $s->fetchAll(PDO::FETCH_ASSOC);
        return array_map(static function ($r) {
            return ['invoice_id' => (int)$r['id'], 'number' => (string)$r['invoice_number'], 'client' => (string)$r['client'], 'total' => (float)$r['total_amount']];
        }, $rows);
    }

    /**
     * What the owner reviews before Send: one of THEIR phone drafts (same rule as drafts()) with its lines, totals, due date
     * and exactly who the email will go to — the same recipients InvoiceFromVisitService::send resolves (invoice_contacts with
     * an email, else the invoice's contact). `can_send` is false with no recipient, so the phone blocks Send and says why.
     * Read only; sending stays in InvoiceFromVisitService::send.
     * @return array|null null when it is not their draft
     */
    public function draftDetail(int $invoiceId, int $userId): ?array
    {
        $s = $this->db->prepare("
            SELECT i.id, i.invoice_number, i.subtotal, i.tax_rate, i.tax_amount, i.total_amount, i.due_date, i.notes,
                   i.service_address, i.service_city,
                   TRIM(CONCAT_WS(' ', c.first_name, c.last_name)) AS client, c.email AS contact_email
            FROM invoices i LEFT JOIN contacts c ON c.id = i.contact_id
            WHERE i.id = ? AND i.status = 'draft' AND i.created_by = ? AND i.contract_id IS NULL AND (i.visit_id IS NOT NULL OR i.source = 'phone_manual')
        ");
        $s->execute([$invoiceId, $userId]);
        $inv = $s->fetch(PDO::FETCH_ASSOC);
        if (!$inv) return null;

        $l = $this->db->prepare("SELECT description, quantity, unit_price, line_total FROM invoice_line_items WHERE invoice_id = ? ORDER BY sort_order, id");
        $l->execute([$invoiceId]);
        $lines = array_map(static function ($r) {
            return ['description' => (string)$r['description'], 'quantity' => (float)$r['quantity'], 'unit_price' => (float)$r['unit_price'], 'line_total' => (float)$r['line_total']];
        }, $l->fetchAll(PDO::FETCH_ASSOC));

        $r = $this->db->prepare("
            SELECT ic.email_address, TRIM(CONCAT_WS(' ', con.first_name, con.last_name)) AS name
            FROM invoice_contacts ic LEFT JOIN contacts con ON con.id = ic.contact_id
            WHERE ic.invoice_id = ? AND TRIM(ic.email_address) != ''
        ");
        $r->execute([$invoiceId]);
        $recipients = array_map(static function ($x) { return ['name' => (string)$x['name'], 'email' => trim((string)$x['email_address'])]; }, $r->fetchAll(PDO::FETCH_ASSOC));
        if (!$recipients && trim((string)$inv['contact_email']) !== '') {
            $recipients = [['name' => (string)$inv['client'], 'email' => trim((string)$inv['contact_email'])]];
        }

        return [
            'invoice_id' => (int)$inv['id'], 'number' => (string)$inv['invoice_number'], 'client' => (string)$inv['client'],
            'address' => trim((string)$inv['service_address'] . ((string)$inv['service_city'] !== '' ? ', ' . $inv['service_city'] : '')),
            'lines' => $lines, 'subtotal' => (float)$inv['subtotal'], 'tax_rate' => (float)$inv['tax_rate'], 'tax_amount' => (float)$inv['tax_amount'],
            'total' => (float)$inv['total_amount'], 'due_date' => (string)$inv['due_date'], 'notes' => (string)($inv['notes'] ?? ''),
            'recipients' => $recipients, 'can_send' => count($recipients) > 0,
        ];
    }

    public const MAX_LINES = 50;

    /**
     * Stand-alone invoice lines from the phone's: totals are worked out here, never taken from the phone. Pure.
     * @return array<int, array{description:string, quantity:float, unit_price:float, line_total:float}>|string the lines, or why they can't be used
     */
    public static function buildManualLines(array $lines)
    {
        if (!$lines) return 'An invoice needs at least one line.';
        if (count($lines) > self::MAX_LINES) return 'An invoice can have ' . self::MAX_LINES . ' lines at most.';
        $out = [];
        foreach ($lines as $l) {
            if (!is_array($l)) return 'Every line needs a description.';
            $description = trim((string)($l['description'] ?? ''));
            $quantity = self::decimal($l['quantity'] ?? null);
            $price = self::decimal($l['unit_price'] ?? null);
            if ($description === '') return 'Every line needs a description.';
            if (mb_strlen($description) > 500) return 'A line description is too long (500 characters at most).';
            if ($quantity === null || $quantity <= 0 || $quantity > 100000) return 'Every line needs a quantity above zero.';
            if ($price === null) return 'Every line needs a valid price.';
            if ($price < 0) return 'A line can\'t have a negative price.';
            if ($price > 1000000) return 'A line price is too large.';
            $out[] = ['description' => $description, 'quantity' => $quantity, 'unit_price' => round($price, 2),
                      'line_total' => round($quantity * round($price, 2), 2)];
        }
        return $out;
    }

    /** A JSON number or a plain decimal string, else null: "abc", "", true, "1e999" and NaN are not numbers (they used to become 0). Pure. */
    private static function decimal($v): ?float
    {
        if (is_bool($v) || $v === null) return null;
        if (is_int($v)) return (float)$v;
        if (is_float($v)) return is_finite($v) ? $v : null;
        if (is_string($v) && preg_match('/^-?\d{1,12}(\.\d{1,6})?$/', trim($v))) return (float)trim($v);
        return null;
    }

    /**
     * Totals at the business's own GST fraction (0 when not registered). Pure.
     * @return array{subtotal:float, tax_amount:float, total:float}
     */
    public static function totals(array $lines, float $taxFraction): array
    {
        $subtotal = round(array_sum(array_column($lines, 'line_total')), 2);
        $tax = round($subtotal * $taxFraction, 2);
        return ['subtotal' => $subtotal, 'tax_amount' => $tax, 'total' => round($subtotal + $tax, 2)];
    }

    /**
     * A draft invoice not tied to a visit: a property + lines the owner typed or picked from the price list. It shows
     * under "Your drafts" and goes out through InvoiceFromVisitService::send like any other. Billed the same way a
     * visit invoice is: GST at the business rate, a PM-managed building bills the management firm's accounts.
     * @return array{success:bool, invoice_id?:int, invoice_number?:string, subtotal?:float, tax_amount?:float, total?:float, error?:string, status?:int}
     */
    public function createManual(array $input, int $userId): array
    {
        $propertyId = (int)($input['property_id'] ?? 0);
        $s = $this->db->prepare("
            SELECT p.id, p.address, p.city, p.province, p.postal_code, p.site_contact_id,
                   con.email AS contact_email
            FROM properties p LEFT JOIN contacts con ON con.id = p.site_contact_id
            WHERE p.id = ?
        ");
        $s->execute([$propertyId]);
        $prop = $s->fetch(PDO::FETCH_ASSOC);
        if (!$prop) return ['success' => false, 'error' => 'That property could not be found.', 'status' => 422];

        $lines = self::buildManualLines(is_array($input['lines'] ?? null) ? $input['lines'] : []);
        if (is_string($lines)) return ['success' => false, 'error' => $lines, 'status' => 422];
        $notes = trim((string)($input['notes'] ?? ''));
        if (mb_strlen($notes) > 2000) return ['success' => false, 'error' => 'Those notes are too long (2000 characters at most).', 'status' => 422];

        $taxFraction = TaxEngine::gstRate($this->db);
        $t = self::totals($lines, $taxFraction);
        if ($t['subtotal'] <= 0) return ['success' => false, 'error' => 'An invoice needs a total above zero.', 'status' => 422];

        $contactId = (int)($prop['site_contact_id'] ?? 0) ?: null;
        $companyId = $this->companyFor($contactId);
        $today = date('Y-m-d');
        $dueDate = date('Y-m-d', strtotime('+30 days'));

        $this->db->beginTransaction();
        try {
            $number = $this->nextNumber();
            $this->db->prepare("
                INSERT INTO invoices (
                    invoice_number, company_id, contact_id, property_id,
                    invoice_date, issue_date, due_date,
                    subtotal, tax_rate, tax_amount, gst_number,
                    total_amount, total, balance_due,
                    notes, access_token, token_expires_at,
                    service_address, service_city, service_province, service_postal_code,
                    bill_to_name, status, created_by, source
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NULL, 'draft', ?, 'phone_manual')
            ")->execute([
                $number, $companyId, $contactId, $propertyId,
                $today, $today, $dueDate,
                $t['subtotal'], $taxFraction, $t['tax_amount'], $this->gstNumber() ?: null,
                $t['total'], $t['total'], $t['total'],
                $notes ?: null, $this->newToken(), date('Y-m-d H:i:s', strtotime('+90 days')),
                (string)($prop['address'] ?? ''), (string)($prop['city'] ?? ''), (string)($prop['province'] ?? 'BC'), (string)($prop['postal_code'] ?? ''),
                $userId,
            ]);
            $invoiceId = (int)$this->db->lastInsertId();
            InvoiceRouting::stampClientId($this->db, $invoiceId);

            $li = $this->db->prepare("
                INSERT INTO invoice_line_items (invoice_id, description, quantity, unit_price, line_total, sort_order)
                VALUES (?, ?, ?, ?, ?, ?)
            ");
            foreach ($lines as $i => $l) {
                $li->execute([$invoiceId, $l['description'], $l['quantity'], $l['unit_price'], $l['line_total'], $i]);
            }

            // Recipients, as the visit path does: a PM-managed building bills the firm's accounts, else the site contact.
            $ic = $this->db->prepare("INSERT INTO invoice_contacts (invoice_id, contact_id, contact_role, email_address) VALUES (?, ?, ?, ?)");
            $pm = $this->managementRecipients($propertyId);
            if ($pm) {
                foreach ($pm as $r) $ic->execute([$invoiceId, $r['contact_id'] ?: null, $r['contact_role'] ?: 'billing_contact', $r['email_address']]);
            } elseif ($contactId && !empty($prop['contact_email'])) {
                $ic->execute([$invoiceId, $contactId, 'primary_recipient', $prop['contact_email']]);
            }
            $this->db->commit();
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) { try { $this->db->rollBack(); } catch (Throwable $re) {} }
            throw $e;
        }
        return ['success' => true, 'invoice_id' => $invoiceId, 'invoice_number' => $number,
                'subtotal' => $t['subtotal'], 'tax_amount' => $t['tax_amount'], 'total' => $t['total']];
    }

    // Overridable so the checks run without the MySQL-only helpers.
    protected function nextNumber(): string { return generateInvoiceNumber(); }
    protected function newToken(): string { return generateAccessToken(); }

    protected function gstNumber(): string
    {
        try { return trim((string)$this->db->query("SELECT gst_registration FROM business_settings LIMIT 1")->fetchColumn()); }
        catch (Throwable $e) { return ''; }
    }

    /** A PM person's invoice is billed to their COMPANY (INV-2026-0527): the contact's employer, as the desktop form does. */
    protected function companyFor(?int $contactId): ?int
    {
        if (!$contactId) return null;
        try {
            $s = $this->db->prepare("SELECT COALESCE(employer_company_id, company_id) FROM contacts WHERE id = ?");
            $s->execute([$contactId]);
            return (int)($s->fetchColumn() ?: 0) ?: null;
        } catch (Throwable $e) { return null; }
    }

    protected function managementRecipients(int $propertyId): array
    {
        try { return InvoiceRouting::managedFirmRecipients($propertyId, $this->db); }
        catch (Throwable $e) { error_log('[InvoiceFromPhoneService] PM routing failed for property ' . $propertyId . ': ' . $e->getMessage()); return []; }
    }
}
