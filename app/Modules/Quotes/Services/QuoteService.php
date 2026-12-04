<?php
/**
 * QuoteService — Business logic for the quotes module.
 *
 * Extracted from the monolithic create.php / view.php pages.
 * Pages should call these methods instead of issuing raw SQL directly.
 *
 * Responsibilities:
 *  - Fetch a quote (with full contact resolution join)
 *  - Create / update a quote + line items (transactional)
 *  - Manage access tokens (generate / refresh)
 *  - Apply status transitions (sent, accepted, declined, expired)
 *  - Resolve the customer contact chain for email/SMS delivery
 *
 * NOT responsible for:
 *  - Email/SMS delivery   → use messaging.php helpers (sendEmail, sendSms)
 *  - PDF generation       → use PdfGenerator
 *  - Attribution tracking → AttributionService
 *  - Activity logging     → logActivityExtended()
 *
 * All callers must requireLogin() + verifyCSRFToken() before calling mutations.
 */
declare(strict_types=1);
require_once dirname(__DIR__, 3) . '/Services/Messaging/IdentityMail.php';

class QuoteService
{
    private PDO $db;

    public function __construct(PDO $db)
    {
        $this->db = $db;
    }

    // ══════════════════════════════════════════════════════════════════════════
    // FETCHING
    // ══════════════════════════════════════════════════════════════════════════

    /**
     * Fetch a quote with all related contact/property/company data.
     *
     * Contact resolution priority:
     *   1. quote_requests contact (the person who submitted the online form)
     *   2. The property's manager, when the site contact works for the quoting
     *      company (see preferManagingContact())
     *   3. Company primary contact (from company_properties junction)
     *   4. Property site contact
     *   5. Company billing fields
     *
     * Returns null if the quote does not exist.
     */
    public function getWithContact(int $quoteId): ?array
    {
        $stmt = $this->db->prepare("
            SELECT
                q.*,
                p.address       AS property_address,
                p.city          AS property_city,
                p.postal_code   AS property_postal,
                p.property_type,
                p.site_contact_id,
                NULLIF(p.billing_entity_name, '') AS property_billing_entity,
                c.company_name,
                c.billing_email,
                c.billing_phone,
                ct.id           AS contact_id,
                ct.first_name   AS contact_first,
                ct.last_name    AS contact_last,
                ct.email        AS contact_email,
                ct.phone        AS contact_phone,
                qr.contact_id   AS qr_contact_id,
                qrc.first_name  AS qr_first_name,
                qrc.last_name   AS qr_last_name,
                qrc.email       AS qr_email,
                qrc.phone       AS qr_phone,
                pc.id           AS prop_contact_id,
                pc.first_name   AS prop_contact_first,
                pc.last_name    AS prop_contact_last,
                pc.email        AS prop_contact_email,
                pc.phone        AS prop_contact_phone,
                pc.employer_company_id AS prop_contact_employer_id,
                q.contact_id    AS quote_contact_id,
                rc.first_name   AS rc_first_name,
                rc.last_name    AS rc_last_name,
                rc.email        AS rc_email,
                rc.phone        AS rc_phone,
                u.full_name     AS created_by_name
            FROM quotes q
            LEFT JOIN properties p           ON q.property_id = p.id
            LEFT JOIN company_properties cp  ON p.id = cp.property_id AND cp.is_primary = 1
            LEFT JOIN companies c            ON q.company_id = c.id
            LEFT JOIN contacts ct            ON c.primary_contact_id = ct.id
            LEFT JOIN quote_requests qr      ON qr.quote_id = q.id
            LEFT JOIN contacts qrc           ON qr.contact_id = qrc.id
            LEFT JOIN contacts pc            ON p.site_contact_id = pc.id
            LEFT JOIN contacts rc            ON q.contact_id = rc.id
            LEFT JOIN users u               ON q.created_by = u.id
            WHERE q.id = ?
        ");
        $stmt->execute([$quoteId]);
        $quote = $stmt->fetch(PDO::FETCH_ASSOC);
        return $quote ? self::applyChosenRecipient(self::preferManagingContact($quote)) : null;
    }

    /**
     * A recipient chosen for this quote (the "Send to" picker, or the property/company
     * "Quotes go to" setting at creation — migration 1186) beats every other source,
     * including the online-request contact. It becomes the contact_* fields, so send,
     * follow-up, the customer box and the PDF all follow it.
     *
     * Chosen = quotes.recipient_chosen = 1. Before 1186 runs (no such column), a
     * quotes.contact_id that differs from the billing (site) contact counts as chosen.
     * Legacy quotes whose contact_id is just the billing contact keep the old ladder.
     */
    public static function applyChosenRecipient(array $quote): array
    {
        $qc = (int)($quote['quote_contact_id'] ?? 0);
        $contactExists = ($quote['rc_first_name'] ?? null) !== null || ($quote['rc_email'] ?? null) !== null;
        if ($qc <= 0 || !$contactExists) {
            return $quote;
        }
        $chosen = array_key_exists('recipient_chosen', $quote)
            ? (int)$quote['recipient_chosen'] === 1
            : $qc !== (int)($quote['site_contact_id'] ?? 0);
        if (!$chosen) {
            return $quote;
        }

        $quote['contact_id']    = $qc;
        $quote['contact_first'] = $quote['rc_first_name'];
        $quote['contact_last']  = $quote['rc_last_name'];
        $quote['contact_email'] = $quote['rc_email'];
        $quote['contact_phone'] = $quote['rc_phone'];
        foreach (['qr_contact_id', 'qr_first_name', 'qr_last_name', 'qr_email', 'qr_phone'] as $k) {
            $quote[$k] = null;
        }
        $quote['recipient_is_chosen'] = true;
        return $quote;
    }

    /**
     * A managed building's quote goes to the property manager who runs it, not
     * to the management company's primary contact (often an accounts inbox).
     *
     * When the property's site contact is employed by the quoting company, their
     * details replace the company-contact fields, so send, the on-screen
     * customer box and the PDF all resolve to the manager. A site contact who
     * does not work for the company (an onsite caretaker, a tenant) never
     * displaces the company contact.
     */
    public static function preferManagingContact(array $quote): array
    {
        $companyId  = (int)($quote['company_id'] ?? 0);
        $employerId = (int)($quote['prop_contact_employer_id'] ?? 0);
        if (!$companyId || $employerId !== $companyId || empty($quote['prop_contact_id'])) {
            return $quote;
        }

        $quote['contact_id']    = $quote['prop_contact_id'];
        $quote['contact_first'] = $quote['prop_contact_first'] ?? null;
        $quote['contact_last']  = $quote['prop_contact_last'] ?? null;
        $quote['contact_email'] = $quote['prop_contact_email'] ?? null;
        $quote['contact_phone'] = $quote['prop_contact_phone'] ?? null;
        return $quote;
    }

    /**
     * Fetch line items for a quote, ordered by sort_order.
     */
    public function getLineItems(int $quoteId): array
    {
        $stmt = $this->db->prepare(
            "SELECT * FROM quote_line_items WHERE quote_id = ? ORDER BY sort_order"
        );
        $stmt->execute([$quoteId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Fetch quote + line items for the edit form.
     * Returns ['quote' => array|null, 'line_items' => array].
     */
    public function getForEdit(int $quoteId): array
    {
        $stmt = $this->db->prepare("SELECT * FROM quotes WHERE id = ?");
        $stmt->execute([$quoteId]);
        $quote = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;

        $lineItems = $quote ? $this->getLineItems($quoteId) : [];

        return ['quote' => $quote, 'line_items' => $lineItems];
    }

    /**
     * Fetch quote request data for form prefill (when creating from an online request).
     */
    public function getQuoteRequest(int $quoteRequestId): ?array
    {
        $stmt = $this->db->prepare("
            SELECT qr.*, c.first_name, c.last_name, p.id AS property_id, p.address, p.city
            FROM quote_requests qr
            LEFT JOIN contacts c ON qr.contact_id = c.id
            LEFT JOIN properties p ON qr.property_id = p.id
            WHERE qr.id = ?
        ");
        $stmt->execute([$quoteRequestId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /**
     * Fetch a contact and their active properties for form prefill.
     * Returns ['contact' => array|null, 'properties' => array].
     */
    public function getContactPrefill(int $contactId): array
    {
        $cStmt = $this->db->prepare("SELECT id, first_name, last_name FROM contacts WHERE id = ?");
        $cStmt->execute([$contactId]);
        $contact = $cStmt->fetch(PDO::FETCH_ASSOC) ?: null;

        $properties = [];
        if ($contact) {
            $pStmt = $this->db->prepare("
                SELECT id, address, city, province, postal_code, property_type, status, latitude, longitude
                FROM properties
                WHERE site_contact_id = ? AND status = 'active'
                ORDER BY address
            ");
            $pStmt->execute([$contactId]);
            $properties = $pStmt->fetchAll(PDO::FETCH_ASSOC);
        }

        return ['contact' => $contact, 'properties' => $properties];
    }

    // ══════════════════════════════════════════════════════════════════════════
    // MUTATIONS
    // ══════════════════════════════════════════════════════════════════════════

    /**
     * Create a new quote with line items.
     *
     * @param array    $data          Validated form fields (property_id, title, service_type, etc.)
     * @param array    $lineItems     Decoded line items array
     * @param int      $userId        Created-by user
     * @param int|null $quoteRequestId  If creating from a quote request, link it on success
     * @return int     New quote ID
     * @throws PDOException|\RuntimeException
     */
    public function create(array $data, array $lineItems, int $userId, ?int $quoteRequestId = null): int
    {
        $propertyId = (int)$data['property_id'];
        // A caller that knows the business's own rate passes it as a fraction (the phone: TaxEngine); others get the default.
        $totals     = $this->calculateTotals($lineItems, isset($data['tax_fraction']) ? (float)$data['tax_fraction'] : null);

        [$companyId, $siteContactId] = $this->lookupPropertyRelations($propertyId);

        // Quotes go to the building's / company's quote contact, not the billing contact
        // (migration 1186). Falls back to the site contact exactly as before.
        require_once __DIR__ . '/QuoteRecipientService.php';
        $recipients = new QuoteRecipientService($this->db);
        $resolved   = $recipients->forProperty($propertyId);
        $explicitContactId = (int)($data['contact_id'] ?? 0);
        $quoteContactId = $explicitContactId > 0 ? $explicitContactId : ($resolved['contact_id'] ?? $siteContactId);

        $quoteNumber = $this->generateQuoteNumber();
        $accessToken = $this->generateAccessToken();

        $ownsTransaction = !$this->db->inTransaction();
        if ($ownsTransaction) {
            $this->db->beginTransaction();
        }
        try {
            $stmt = $this->db->prepare("
                INSERT INTO quotes (
                    quote_number, property_id, company_id, contact_id, title, service_type,
                    amount, subtotal, tax_rate, tax_amount, valid_until, terms,
                    notes_customer, notes_internal, description,
                    access_token, token_expires_at, created_by, status, is_contract
                ) VALUES (
                    ?, ?, ?, ?, ?, ?,
                    ?, ?, ?, ?, ?, ?,
                    ?, ?, ?,
                    ?, DATE_ADD(NOW(), INTERVAL 30 DAY), ?, 'draft', ?
                )
            ");
            $stmt->execute([
                $quoteNumber, $propertyId, $companyId, $quoteContactId,
                $data['title'], $data['service_type'] ?? 'landscaping',
                $totals['total'], $totals['subtotal'], $totals['tax_rate'], $totals['tax_amount'],
                $data['valid_until'] ?: null, $data['terms'] ?? '',
                $data['notes_customer'] ?? '', $data['notes_internal'] ?? '', $data['description'] ?? '',
                $accessToken, $userId, (int)($data['is_contract'] ?? 0),
            ]);

            $quoteId = (int)$this->db->lastInsertId();

            $this->insertLineItems($quoteId, $lineItems);

            // An explicit contact (Sam's request: the person who asked) is a chosen recipient too, or the quote's
            // "Send to" would fall back to the property's contact (Codex review 2026-11-05).
            if ($explicitContactId > 0 || in_array($resolved['source'], ['property', 'company'], true)) {
                $recipients->markChosen($quoteId);
            }

            if ($quoteRequestId) {
                $this->db->prepare(
                    "UPDATE quote_requests SET quote_id = ?, status = 'quoted' WHERE id = ?"
                )->execute([$quoteId, $quoteRequestId]);
            }

            if ($ownsTransaction) {
                $this->db->commit();
            }
        } catch (\Throwable $e) {
            if ($ownsTransaction && $this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }

        return $quoteId;
    }

    /**
     * Update an existing quote + replace its line items.
     *
     * @param int   $quoteId
     * @param array $data      Validated form fields
     * @param array $lineItems New line items (replaces existing)
     * @throws PDOException|\RuntimeException
     */
    public function update(int $quoteId, array $data, array $lineItems): void
    {
        $propertyId = (int)$data['property_id'];
        $totals     = $this->calculateTotals($lineItems);

        [$companyId] = $this->lookupPropertyRelations($propertyId);

        $this->db->beginTransaction();
        try {
            $this->db->prepare("
                UPDATE quotes SET
                    property_id     = ?,
                    company_id      = ?,
                    title           = ?,
                    service_type    = ?,
                    amount          = ?,
                    subtotal        = ?,
                    tax_rate        = ?,
                    tax_amount      = ?,
                    valid_until     = ?,
                    terms           = ?,
                    notes_customer  = ?,
                    notes_internal  = ?,
                    description     = ?,
                    is_contract     = ?,
                    pdf_path        = NULL,
                    pdf_version     = 0,
                    pdf_generated_at = NULL,
                    updated_at      = NOW()
                WHERE id = ?
            ")->execute([
                $propertyId, $companyId,
                $data['title'], $data['service_type'] ?? 'landscaping',
                $totals['total'], $totals['subtotal'], $totals['tax_rate'], $totals['tax_amount'],
                $data['valid_until'] ?: null, $data['terms'] ?? '',
                $data['notes_customer'] ?? '', $data['notes_internal'] ?? '', $data['description'] ?? '',
                (int)($data['is_contract'] ?? 0),
                $quoteId,
            ]);

            $this->db->prepare("DELETE FROM quote_line_items WHERE quote_id = ?")->execute([$quoteId]);
            $this->insertLineItems($quoteId, $lineItems);

            $this->db->commit();
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    // ══════════════════════════════════════════════════════════════════════════
    // SINGLE SERVICE EDIT (quote view page, "Edit" on a line)
    // ══════════════════════════════════════════════════════════════════════════

    /**
     * Can a service line be edited in place? Only while the quote is still open
     * (draft, sent, viewed) and it is not a signed contract. Accepted, declined
     * and expired quotes are the client's answer and stay as they were.
     */
    public static function canEditLines(string $status, bool $isContract): bool
    {
        return !$isContract && in_array($status, ['draft', 'sent', 'viewed'], true);
    }

    /**
     * The newest unsent draft quote on a property, if any. "Quote & Measure" asks this first so a
     * second click does not quietly start a second quote for the same property.
     */
    public function openDraftForProperty(int $propertyId): ?int
    {
        if ($propertyId <= 0) {
            return null;
        }
        $st = $this->db->prepare("SELECT id FROM quotes WHERE property_id = ? AND status = 'draft' AND is_contract = 0 ORDER BY id DESC LIMIT 1");
        $st->execute([$propertyId]);
        $id = (int)$st->fetchColumn();
        return $id > 0 ? $id : null;
    }

    /**
     * Normalise the client notes text (what the customer reads on their quote page).
     * Pure (no DB). Line endings are unified; blank text clears the notes.
     *
     * @return array{error:?string,value:?string}
     */
    public static function clientNotesValue($raw): array
    {
        $t = trim(str_replace(["\r\n", "\r"], "\n", (string)$raw));
        if (mb_strlen($t) > 5000) {
            return ['error' => 'Client notes are too long (5000 characters at most).', 'value' => null];
        }
        return ['error' => null, 'value' => $t];
    }

    /**
     * Save the client notes on an open quote. The saved PDF is dropped so the next
     * send or download carries the new text. Locks the quote row so a concurrent
     * accept/decline cannot slip in between the status check and the save.
     */
    public function updateClientNotes(int $quoteId, $notes, int $userId = 0): array
    {
        $parsed = self::clientNotesValue($notes);
        if ($parsed['error'] !== null) {
            return ['ok' => false, 'message' => $parsed['error']];
        }
        $this->db->beginTransaction();
        try {
            $st = $this->db->prepare("SELECT status, is_contract FROM quotes WHERE id = ? FOR UPDATE");
            $st->execute([$quoteId]);
            $quote = $st->fetch(PDO::FETCH_ASSOC);
            if (!$quote) {
                $this->db->rollBack();
                return ['ok' => false, 'message' => 'Quote not found.'];
            }
            if (!self::canEditLines((string)$quote['status'], !empty($quote['is_contract']))) {
                $this->db->rollBack();
                return ['ok' => false, 'message' => 'This quote can no longer be edited.'];
            }
            $this->db->prepare("
                UPDATE quotes SET notes_customer = ?, pdf_path = NULL, pdf_version = 0,
                    pdf_generated_at = NULL, updated_at = NOW()
                WHERE id = ?
            ")->execute([$parsed['value'], $quoteId]);
            $this->db->commit();
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) { $this->db->rollBack(); }
            throw $e;
        }
        if (function_exists('logActivityExtended')) {
            try {
                logActivityExtended($userId, 'quote_client_notes_edited', 'Client notes edited on quote #' . $quoteId, null, null, $quoteId);
            } catch (\Throwable $e) { /* logging must never fail the save */ }
        }
        return ['ok' => true, 'message' => 'Client notes saved.'];
    }

    /**
     * Validate and normalise the fields of one edited service line.
     * Pure (no DB) so the rules can be unit-tested.
     *
     * @return array{error: ?string, fields: ?array} fields = service_type, description, quantity, unit_price, line_total
     */
    public static function lineEditFields(array $in): array
    {
        $service = trim((string)($in['service_type'] ?? ''));
        $desc    = trim((string)($in['description'] ?? ''));
        $qtyRaw  = trim((string)($in['quantity'] ?? ''));
        $priceRaw = trim((string)($in['unit_price'] ?? ''));

        if ($service === '') {
            return ['error' => 'Give the service a name.', 'fields' => null];
        }
        if (mb_strlen($service) > 255) {
            return ['error' => 'The service name is too long (255 characters at most).', 'fields' => null];
        }
        if (mb_strlen($desc) > 5000) {
            return ['error' => 'The description is too long.', 'fields' => null];
        }
        if (!is_numeric($qtyRaw) || (float)$qtyRaw <= 0 || (float)$qtyRaw > 1000000) {
            return ['error' => 'Quantity must be a number above zero.', 'fields' => null];
        }
        if (!is_numeric($priceRaw) || (float)$priceRaw < 0 || (float)$priceRaw > 10000000) {
            return ['error' => 'Unit price must be zero or more.', 'fields' => null];
        }

        $qty   = round((float)$qtyRaw, 2);
        $price = round((float)$priceRaw, 2);
        if ($qty <= 0) {
            return ['error' => 'Quantity must be at least 0.01.', 'fields' => null];
        }

        return [
            'error'  => null,
            'fields' => [
                'service_type' => $service,
                'description'  => $desc,
                'quantity'     => $qty,
                'unit_price'   => $price,
                'line_total'   => round($qty * $price, 2),
            ],
        ];
    }

    /**
     * Save one edited service line and recalculate the quote's totals.
     * Replaces only that row, so the client's line ticks, sort order and
     * sections are untouched. Clears the stored PDF so it is regenerated.
     *
     * @return array{ok: bool, message: string}
     */
    public function updateLineItem(int $quoteId, int $lineId, array $input, int $userId = 0): array
    {
        $parsed = self::lineEditFields($input);
        if ($parsed['error'] !== null) {
            return ['ok' => false, 'message' => $parsed['error']];
        }
        $f = $parsed['fields'];

        $this->db->beginTransaction();
        try {
            // Lock the quote row, then check its status inside the transaction so a
            // concurrent accept / decline cannot slip in between the check and the save.
            $st = $this->db->prepare("SELECT status, is_contract, tax_rate FROM quotes WHERE id = ? FOR UPDATE");
            $st->execute([$quoteId]);
            $quote = $st->fetch(PDO::FETCH_ASSOC);
            if (!$quote) {
                $this->db->rollBack();
                return ['ok' => false, 'message' => 'Quote not found.'];
            }
            if (!self::canEditLines((string)$quote['status'], !empty($quote['is_contract']))) {
                $this->db->rollBack();
                return ['ok' => false, 'message' => 'This quote can no longer be changed. Its services are locked.'];
            }

            $own = $this->db->prepare("SELECT id FROM quote_line_items WHERE id = ? AND quote_id = ?");
            $own->execute([$lineId, $quoteId]);
            if (!$own->fetchColumn()) {
                $this->db->rollBack();
                return ['ok' => false, 'message' => 'That service is not on this quote.'];
            }

            $this->db->prepare("
                UPDATE quote_line_items SET
                    service_type = ?, description = ?, quantity = ?, unit_price = ?, line_total = ?
                WHERE id = ? AND quote_id = ?
            ")->execute([$f['service_type'], $f['description'], $f['quantity'], $f['unit_price'], $f['line_total'], $lineId, $quoteId]);

            $this->refreshTotals($quoteId, $quote);

            $this->db->commit();
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }

        if (function_exists('logActivityExtended')) {
            try {
                logActivityExtended(
                    $userId,
                    'quote_line_edited',
                    'Edited service "' . $f['service_type'] . '" (qty ' . $f['quantity'] . ' × $' . number_format($f['unit_price'], 2) . ')',
                    null, null, $quoteId
                );
            } catch (\Throwable $e) {
                error_log('quote_line_edited log failed: ' . $e->getMessage());
            }
        }

        return ['ok' => true, 'message' => 'Service saved.'];
    }

    /**
     * Recalculate a quote's totals from its saved lines and clear the stored PDF so it is regenerated.
     * Call inside the caller's transaction. Reads every column: the totals helper skips optional and
     * client-declined lines, and keeps the tax rate this quote was already priced at (only a quote
     * with none stored falls back to the default).
     *
     * @param array $quote the quotes row (needs tax_rate)
     */
    private function refreshTotals(int $quoteId, array $quote): void
    {
        $sumSt = $this->db->prepare("SELECT * FROM quote_line_items WHERE quote_id = ?");
        $sumSt->execute([$quoteId]);
        $lines = $sumSt->fetchAll(PDO::FETCH_ASSOC);
        $keepRate = (isset($quote['tax_rate']) && $quote['tax_rate'] !== '') ? (float)$quote['tax_rate'] : null;
        $totals = $this->calculateTotals($lines, $keepRate);

        $this->db->prepare("
            UPDATE quotes SET
                amount = ?, subtotal = ?, tax_rate = ?, tax_amount = ?,
                pdf_path = NULL, pdf_version = 0, pdf_generated_at = NULL,
                updated_at = NOW()
            WHERE id = ?
        ")->execute([$totals['total'], $totals['subtotal'], $totals['tax_rate'], $totals['tax_amount'], $quoteId]);
    }

    /**
     * The quote_requests row that links a quote made another way (the create screen, a phone quote) to
     * the quote workflow screen, which is keyed on a request. Pure (no DB). The request is created as
     * already "quoted" with its own source, so it never shows up as a new lead.
     *
     * @param array    $quote         the quotes row (id, property_id, contact_id, company_id, created_at)
     * @param int|null $siteContactId the property's site contact, used when the quote has no contact of its own
     * @return array<string,mixed> column => value
     */
    public static function requestRowForQuote(array $quote, ?int $siteContactId): array
    {
        $contactId = !empty($quote['contact_id']) ? (int)$quote['contact_id'] : ($siteContactId ?: null);
        return [
            'contact_id'          => $contactId,
            'property_id'         => !empty($quote['property_id']) ? (int)$quote['property_id'] : null,
            'company_id'          => !empty($quote['company_id']) ? (int)$quote['company_id'] : null,
            'service_types'       => '',
            'urgency'             => 'inquiring',
            'project_description' => '',
            'status'              => 'quoted',
            'quote_id'            => (int)$quote['id'],
            'source'              => 'crm-edit',
            'converted_at'        => $quote['created_at'] ?? null,
        ];
    }

    /**
     * The request behind a quote, for opening the quote workflow screen on it. A quote with none
     * (made another way) gets one, once; a quote that can no longer be edited gets nothing.
     *
     * @return int|null the request id, or null when the quote is missing or locked
     */
    public function requestForQuote(int $quoteId): ?int
    {
        if ($quoteId <= 0) {
            return null;
        }
        $this->db->beginTransaction();
        try {
            $st = $this->db->prepare("SELECT id, status, is_contract, property_id, contact_id, company_id, created_at FROM quotes WHERE id = ? FOR UPDATE");
            $st->execute([$quoteId]);
            $quote = $st->fetch(PDO::FETCH_ASSOC);
            if (!$quote || !self::canEditLines((string)$quote['status'], !empty($quote['is_contract']))) {
                $this->db->rollBack();
                return null;
            }

            $ex = $this->db->prepare("SELECT id FROM quote_requests WHERE quote_id = ? ORDER BY id DESC LIMIT 1");
            $ex->execute([$quoteId]);
            $existing = (int)$ex->fetchColumn();
            if ($existing > 0) {
                $this->db->rollBack();   // nothing to write
                return $existing;
            }

            $site = $this->db->prepare("SELECT site_contact_id FROM properties WHERE id = ?");
            $site->execute([(int)$quote['property_id']]);
            $row = self::requestRowForQuote($quote, ($sc = $site->fetchColumn()) ? (int)$sc : null);

            $cols = array_keys($row);
            $this->db->prepare(
                "INSERT INTO quote_requests (" . implode(', ', $cols) . ") VALUES (" . implode(', ', array_fill(0, count($cols), '?')) . ")"
            )->execute(array_values($row));
            $newId = (int)$this->db->lastInsertId();
            $this->db->commit();
            return $newId;
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    /** A posted line id must be a plain whole number ("12abc" is not 12). */
    private static function validLineId($v): bool
    {
        return is_int($v) || (is_string($v) && ctype_digit($v));
    }

    /**
     * Check the lines posted by the quote editor before anything is saved. Pure (no DB).
     * Unlike lineEditFields this does not recompute line_total: lines priced by a rule
     * (minimums, included units) legitimately differ from quantity x unit price.
     *
     * @return string|null an error message, or null when the lines are fine
     */
    public static function checkLines(array $lines): ?string
    {
        if (!$lines) {
            return 'Please add at least one service.';
        }
        $seenIds = [];
        foreach (array_values($lines) as $i => $line) {
            $n = $i + 1;
            if (!is_array($line)) {
                return "Service $n is not valid. Reload the page and try again.";
            }
            // A line id says which saved line this is. It must be a plain whole number and appear once.
            if (isset($line['id']) && $line['id'] !== '' && $line['id'] !== 0 && $line['id'] !== '0') {
                if (!self::validLineId($line['id'])) {
                    return "Service $n is not valid. Reload the page and try again.";
                }
                if (isset($seenIds[(int)$line['id']])) {
                    return 'A service appears twice. Reload the page and try again.';
                }
                $seenIds[(int)$line['id']] = true;
            }
            $name = trim((string)($line['service_type'] ?? ''));
            if ($name === '') {
                return "Give service $n a name.";
            }
            if (mb_strlen($name) > 255) {
                return "The name of service $n is too long (255 characters at most).";
            }
            if (mb_strlen((string)($line['description'] ?? '')) > 5000) {
                return "The description of \"$name\" is too long.";
            }
            foreach (['quantity' => 'Quantity', 'unit_price' => 'Price', 'line_total' => 'Total'] as $key => $label) {
                if (!isset($line[$key]) || !is_numeric($line[$key])) {
                    return "$label for \"$name\" must be a number.";
                }
            }
            if ((float)$line['quantity'] <= 0) {
                return "Quantity for \"$name\" must be above zero.";
            }
        }
        return null;
    }

    /**
     * Save the quote editor (the quote workflow screen in edit mode) onto an existing open quote:
     * title, service type, valid-until, terms, notes and the full list of lines. Lines are matched by
     * id and updated in place (see syncLines), so their ids and the client's ticks and the office's
     * locks are never touched. The property, recipient and status stay as they were.
     * Checks the status inside the transaction so a client accepting at the same moment cannot be overwritten.
     *
     * @param array $fields title, service_type, valid_until, terms, notes_customer, notes_internal
     * @return array{ok: bool, message: string}
     */
    public function updateOpenQuote(int $quoteId, array $fields, array $lineItems, int $userId = 0): array
    {
        $lineItems = array_values($lineItems);
        $problem = self::checkLines($lineItems);
        if ($problem !== null) {
            return ['ok' => false, 'message' => $problem];
        }

        $this->db->beginTransaction();
        try {
            $st = $this->db->prepare("SELECT status, is_contract, tax_rate FROM quotes WHERE id = ? FOR UPDATE");
            $st->execute([$quoteId]);
            $quote = $st->fetch(PDO::FETCH_ASSOC);
            if (!$quote) {
                $this->db->rollBack();
                return ['ok' => false, 'message' => 'Quote not found.'];
            }
            if (!self::canEditLines((string)$quote['status'], !empty($quote['is_contract']))) {
                $this->db->rollBack();
                return ['ok' => false, 'message' => 'This quote can no longer be changed. Its services are locked.'];
            }

            // The Contract Pathway switch rides along only when the caller sent it (the Quote & Measure edit form does).
            $setContract = array_key_exists('is_contract', $fields);
            $this->db->prepare("
                UPDATE quotes SET
                    title = ?, service_type = ?, valid_until = ?, terms = ?,
                    notes_customer = ?, notes_internal = ?," . ($setContract ? ' is_contract = ?,' : '') . " updated_at = NOW()
                WHERE id = ?
            ")->execute(array_merge([
                trim((string)($fields['title'] ?? '')),
                $fields['service_type'] ?? 'landscaping',
                !empty($fields['valid_until']) ? $fields['valid_until'] : null,
                trim((string)($fields['terms'] ?? '')),
                trim((string)($fields['notes_customer'] ?? '')),
                trim((string)($fields['notes_internal'] ?? '')),
            ], $setContract ? [!empty($fields['is_contract']) ? 1 : 0] : [], [$quoteId]));

            $this->syncLines($quoteId, $lineItems);
            $this->refreshTotals($quoteId, $quote);

            $this->db->commit();
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }

        if (function_exists('logActivityExtended')) {
            try {
                logActivityExtended($userId, 'quote_edited', 'Edited the quote (' . count($lineItems) . ' service' . (count($lineItems) === 1 ? '' : 's') . ')', null, null, $quoteId);
            } catch (\Throwable $e) {
                error_log('quote_edited log failed: ' . $e->getMessage());
            }
        }

        return ['ok' => true, 'message' => 'Quote updated.'];
    }

    /**
     * The values stored for one quote line, in column order (without client_locked / client_declined:
     * those belong to the client and the office and are never taken from a posted form). Pure.
     *
     * @return array<int,mixed> product_id, pricing_rule_id, measurement_group_key, service_type, description,
     *         quantity, unit_type, unit_price, line_total, sort_order, is_optional, units_used, price_per_unit,
     *         minimum_applied, included_units, pricing_snapshot, bundle_id, is_upsell, section_name
     */
    public static function lineRowValues(array $item, int $sortOrder): array
    {
        $section = isset($item['section_name']) && trim((string)$item['section_name']) !== '' ? trim((string)$item['section_name']) : null;
        return [
            !empty($item['product_id'])       ? (int)$item['product_id']      : null,
            !empty($item['pricing_rule_id'])  ? (int)$item['pricing_rule_id'] : null,
            $item['measurement_group_key']    ?? null,
            trim((string)($item['service_type'] ?? 'Service')),
            (string)($item['description']     ?? ''),
            (float)($item['quantity']         ?? 1),
            $item['unit_type']                ?? 'each',
            (float)($item['unit_price']       ?? 0),
            (float)($item['line_total']       ?? 0),
            $sortOrder,
            (int)($item['is_optional']        ?? 0),
            isset($item['units_used'])        ? (float)$item['units_used']     : null,
            isset($item['price_per_unit'])    ? (float)$item['price_per_unit'] : null,
            (int)($item['minimum_applied']    ?? 0),
            isset($item['included_units'])    ? (float)$item['included_units'] : null,
            $item['pricing_snapshot']         ?? null,
            !empty($item['bundle_id'])        ? (int)$item['bundle_id']        : null,
            (int)($item['is_upsell']          ?? 0),
            $section,
        ];
    }

    /**
     * Make the quote's lines match the edited list, keeping the rows that still exist.
     * A posted line whose id belongs to this quote is UPDATED in place (so its id, and what the client and
     * the office set on it, stay); any other line is INSERTED as new; a stored line that was not posted is
     * DELETED. A posted id that repeats is inserted as a new line the second time. Call inside a transaction.
     */
    private function syncLines(int $quoteId, array $lineItems): void
    {
        $st = $this->db->prepare("SELECT id FROM quote_line_items WHERE quote_id = ?");
        $st->execute([$quoteId]);
        $stored = array_fill_keys(array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN)), true);

        $cols = "product_id = ?, pricing_rule_id = ?, measurement_group_key = ?, service_type = ?, description = ?,
                 quantity = ?, unit_type = ?, unit_price = ?, line_total = ?, sort_order = ?, is_optional = ?,
                 units_used = ?, price_per_unit = ?, minimum_applied = ?, included_units = ?,
                 pricing_snapshot = ?, bundle_id = ?, is_upsell = ?, section_name = ?";
        $update = $this->db->prepare("UPDATE quote_line_items SET $cols WHERE id = ? AND quote_id = ?");
        $insert = $this->db->prepare("
            INSERT INTO quote_line_items (
                product_id, pricing_rule_id, measurement_group_key, service_type, description,
                quantity, unit_type, unit_price, line_total, sort_order, is_optional,
                units_used, price_per_unit, minimum_applied, included_units,
                pricing_snapshot, bundle_id, is_upsell, section_name, quote_id
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");

        $kept = [];
        foreach ($lineItems as $i => $item) {
            $values = self::lineRowValues($item, (int)$i);
            $id = (isset($item['id']) && self::validLineId($item['id'])) ? (int)$item['id'] : 0;
            if ($id > 0 && isset($stored[$id]) && !isset($kept[$id])) {
                $update->execute(array_merge($values, [$id, $quoteId]));
                $kept[$id] = true;
            } else {
                $insert->execute(array_merge($values, [$quoteId]));
            }
        }

        $gone = array_diff(array_keys($stored), array_keys($kept));
        if ($gone) {
            $this->db->prepare("DELETE FROM quote_line_items WHERE quote_id = ? AND id IN (" . implode(',', array_fill(0, count($gone), '?')) . ")")
                ->execute(array_merge([$quoteId], array_values($gone)));
        }
    }

    // ══════════════════════════════════════════════════════════════════════════
    // ACCESS TOKEN MANAGEMENT
    // ══════════════════════════════════════════════════════════════════════════

    /**
     * Ensure the quote has a valid access token with a fresh 30-day window.
     *
     * Creates one if absent; refreshes expiry on every call (so resent links
     * always get a full new window). Returns the token string.
     */
    public function ensureAccessToken(int $quoteId, array &$quote): string
    {
        if (empty($quote['access_token'])) {
            $token = $this->generateAccessToken();
            $this->db->prepare(
                "UPDATE quotes SET access_token = ?, token_expires_at = DATE_ADD(NOW(), INTERVAL 30 DAY) WHERE id = ?"
            )->execute([$token, $quoteId]);
            $quote['access_token'] = $token;
        } else {
            $this->db->prepare(
                "UPDATE quotes SET token_expires_at = DATE_ADD(NOW(), INTERVAL 30 DAY) WHERE id = ?"
            )->execute([$quoteId]);
            $token = $quote['access_token'];
        }
        return $token;
    }

    // ══════════════════════════════════════════════════════════════════════════
    // STATUS TRANSITIONS
    // ══════════════════════════════════════════════════════════════════════════

    /**
     * Mark a quote as sent. Updates status, sent_at, and sent_via.
     */
    public function markSent(int $quoteId, string $sentVia): void
    {
        // Only a draft/sent/viewed quote becomes 'sent'. Re-sending the link of an accepted,
        // declined or expired quote records the send but never undoes the client's answer
        // (Fable review 2026-10-12: "Resend Link" on an accepted quote reset it to sent).
        $this->db->prepare(
            "UPDATE quotes SET status = CASE WHEN status IN ('draft','sent','viewed') THEN 'sent' ELSE status END,
                    sent_at = NOW(), sent_via = ? WHERE id = ?"
        )->execute([$sentVia, $quoteId]);
        $this->pipelineStage($quoteId);
        try {
            require_once dirname(__DIR__, 2) . '/Sales/Services/SamRequestService.php';
            (new SamRequestService($this->db))->recordOutcome($quoteId);
        } catch (\Throwable $e) {
            error_log('Sam request outcome hook (' . $quoteId . '): ' . $e->getMessage());
        }
    }

    /** The status a quote has after a send: draft/sent/viewed → sent; any answer stays. */
    public static function statusAfterSend(string $current): string
    {
        return in_array($current, ['draft', 'sent', 'viewed', ''], true) ? 'sent' : $current;
    }

    /** A verbal yes is recorded once, and not over a decline (re-send the quote first). */
    public static function canApproveVerbally(string $current): bool
    {
        return !in_array($current, ['accepted', 'declined'], true);
    }

    /**
     * Whether the client may accept online: the quote was sent (or opened) and has not run out.
     * valid_until is the last day it is good for (inclusive).
     */
    public static function canAcceptOnline(string $status, ?string $validUntil, DateTimeImmutable $today): bool
    {
        if (!in_array($status, ['sent', 'viewed'], true)) return false;
        if ($validUntil !== null && $validUntil !== '' && $validUntil < $today->format('Y-m-d')) return false;
        return true;
    }

    /**
     * The hidden form nonce for the client's accept/decline POST, bound to this quote and its link
     * token. A cross-site form cannot know it; a stale page after a token change cannot reuse it.
     */
    public static function acceptNonce(int $quoteId, string $accessToken, string $secret): string
    {
        if ($secret === '' || $accessToken === '' || $quoteId <= 0) return '';
        return hash_hmac('sha256', 'quote-accept|' . $quoteId . '|' . $accessToken, $secret);
    }

    public static function formSecret(): string
    {
        if (defined('QUOTE_FORM_SECRET') && strlen((string)QUOTE_FORM_SECRET) >= 32) return (string)QUOTE_FORM_SECRET;
        // A fallback secret is never used raw: derive a quote-accept sub-key so this nonce shares no key
        // with unsubscribe links or JWTs (Fable audit 2026-10-12).
        foreach (['UNSUBSCRIBE_SECRET', 'BLUEMOON_JWT_SECRET'] as $c) {
            if (defined($c) && strlen((string)constant($c)) >= 32) return self::derivedFormSecret((string)constant($c));
        }
        return '';
    }

    public static function derivedFormSecret(string $master): string
    {
        return hash_hmac('sha256', 'quote-accept-nonce', $master);
    }

    /** The quote-ready text: no link, check your email, the office phone (CLAUDE.md rule 11). */
    public static function quoteSentSms(string $quoteNumber): string
    {
        $n = preg_replace('/[^A-Za-z0-9-]/', '', $quoteNumber);
        return _idFromName() . ": your quote {$n} is ready. Check your email (and junk folder)." . (_idPhone() !== '' ? ' Questions? Call ' . _idPhone() . '.' : '') . ' Reply STOP to opt out.';
    }

    /**
     * Record a verbal approval (admin acting on behalf of customer).
     */
    public function approveVerbal(int $quoteId, string $approverName, string $adminName, string $remoteAddr): void
    {
        $this->db->prepare("
            UPDATE quotes SET
                status            = 'accepted',
                accepted_at       = NOW(),
                accepted_by_name  = ?,
                accepted_ip_address = ?
            WHERE id = ?
        ")->execute([
            "{$approverName} (verbal approval by {$adminName})",
            $remoteAddr,
            $quoteId,
        ]);
        $this->pipelineStage($quoteId);
    }

    /** Why a quote was lost, as the owner picks it (quotes.lost_reason). */
    public const LOST_REASONS = [
        'price'          => 'Price',
        'timing'         => 'Timing',
        'went_elsewhere' => 'Went elsewhere',
        'no_response'    => 'No response',
        'other'          => 'Other',
    ];

    /** The owner can decline a quote the client has not answered (sent or opened). Nothing is sent. */
    public static function canDecline(string $current): bool
    {
        return in_array($current, ['sent', 'viewed'], true);
    }

    /** Only a declined quote reopens, back to sent. */
    public static function canReopen(string $current): bool
    {
        return $current === 'declined';
    }

    /**
     * The owner declines a quote on the client's behalf, with an optional reason from LOST_REASONS (anything else is
     * stored as null). Same state the client's own decline produces, so lists, the pipeline and Sam's follow-ups
     * (which only read sent/viewed) stop on it. Sends nothing. Returns false when the quote was not open.
     */
    public function decline(int $quoteId, string $reason = ''): bool
    {
        $reason = isset(self::LOST_REASONS[$reason]) ? $reason : null;
        // Like the pipeline board's "closed lost": stage and probability follow the status.
        $n = $this->moveOpenStatus(
            "UPDATE quotes SET status = 'declined', lost_reason = ?, pipeline_stage = 'closed_lost', probability = 0,
                    stage_entered_at = NOW(), updated_at = NOW() WHERE id = ? AND status IN ('sent','viewed')",
            "UPDATE quotes SET status = 'declined', updated_at = NOW() WHERE id = ? AND status IN ('sent','viewed')",
            [$reason, $quoteId]
        );
        if ($n === 0) return false;
        try {
            $this->db->prepare("UPDATE quote_requests SET status = 'declined', updated_at = NOW() WHERE quote_id = ?")
                ->execute([$quoteId]);
        } catch (\Throwable $e) {
            error_log('[QuoteService] decline → quote_requests: ' . $e->getMessage());
        }
        $this->pipelineStage($quoteId);
        return true;
    }

    /** Undo a decline: back to sent, reason cleared. Sends nothing. Returns false when it was not declined. */
    public function reopen(int $quoteId): bool
    {
        $n = $this->moveOpenStatus(
            "UPDATE quotes SET status = 'sent', lost_reason = NULL, pipeline_stage = 'quoted', probability = 50,
                    stage_entered_at = NOW(), updated_at = NOW() WHERE id = ? AND status = 'declined'",
            "UPDATE quotes SET status = 'sent', updated_at = NOW() WHERE id = ? AND status = 'declined'",
            [$quoteId]
        );
        if ($n === 0) return false;
        try {
            $this->db->prepare("UPDATE quote_requests SET status = 'quoted', updated_at = NOW() WHERE quote_id = ? AND status = 'declined'")
                ->execute([$quoteId]);
        } catch (\Throwable $e) {
            error_log('[QuoteService] reopen → quote_requests: ' . $e->getMessage());
        }
        $this->pipelineStage($quoteId);
        return true;
    }

    /** Runs the update with the pipeline columns; a business without them (pre-1110) gets the plain one. Rows changed. */
    private function moveOpenStatus(string $withStage, string $plain, array $args): int
    {
        try {
            $s = $this->db->prepare($withStage);
            $s->execute($args);
        } catch (\PDOException $e) {
            // a business without migration 1110 has no stage or reason columns: status only
            $s = $this->db->prepare($plain);
            $s->execute(array_slice($args, -1));
        }
        return $s->rowCount();
    }

    /**
     * Generic status update (decline, expire, revert to draft, etc.)
     */
    public function updateStatus(int $quoteId, string $status): void
    {
        $this->db->prepare("UPDATE quotes SET status = ?, updated_at = NOW() WHERE id = ?")
            ->execute([$status, $quoteId]);
        $this->pipelineStage($quoteId);
    }

    /** Sam's pipeline stage for everyone this quote touches. Never blocks the status change. */
    private function pipelineStage(int $quoteId): void
    {
        try {
            require_once dirname(__DIR__, 2) . '/Sales/Services/PipelineStageService.php';
            PipelineStageService::onEvent($this->db, 'quote', $quoteId);
        } catch (Throwable $e) {
            error_log('[pipeline] quote#' . $quoteId . ': ' . $e->getMessage());
        }
    }

    /**
     * Increment the follow-up counter (gracefully ignores pre-migration tables).
     */
    public function recordFollowUp(int $quoteId): void
    {
        try {
            $this->db->prepare(
                "UPDATE quotes SET follow_up_sent_at = NOW(), follow_up_count = COALESCE(follow_up_count, 0) + 1 WHERE id = ?"
            )->execute([$quoteId]);
        } catch (\PDOException $e) {
            error_log('[QuoteService] follow_up column update skipped (pre-migration?): ' . $e->getMessage());
        }
    }

    // ══════════════════════════════════════════════════════════════════════════
    // CONTACT RESOLUTION
    // ══════════════════════════════════════════════════════════════════════════

    /**
     * Resolve the customer contact chain from a quote row. The ladder now lives in
     * QuoteRecipientService::resolveContact() (the single quote-recipient entry, 2026-11-24);
     * this delegate keeps the existing callers working.
     */
    public function resolveContact(array $quote): array
    {
        require_once __DIR__ . '/QuoteRecipientService.php';
        return QuoteRecipientService::resolveContact($quote);
    }

    /**
     * Colour a quote by where it stands (owner, 2026-10-08): green accepted, red declined,
     * orange opened (viewed on the portal or the email was opened), '' = sent, not seen yet.
     */
    public static function colourState(array $q): string
    {
        $status = strtolower((string)($q['status'] ?? ''));
        if ($status === 'accepted') return 'accepted';
        if ($status === 'declined') return 'declined';
        if ($status === 'viewed' || (int)($q['view_count'] ?? 0) > 0
            || !empty($q['viewed_at']) || !empty($q['email_opened_at'])) {
            return 'opened';
        }
        return '';
    }

    /**
     * Every quote email subject names the property (owner rule 2026-10-08): a
     * property manager receiving a dozen quotes must tell them apart from the
     * inbox. Appended only when the editable template subject doesn't already
     * contain the address. The address leads, so it survives a truncated inbox list.
     */
    public static function subjectWithAddress(string $subject, ?string $address): string
    {
        $subject = trim($subject);
        $address = trim((string)$address);
        if ($address === '' || stripos($subject, $address) !== false) {
            return $subject;
        }
        // Address FIRST: inbox lists (Outlook) cut long subjects off, and a property
        // manager scanning a dozen emails reads the start (Joann at Dorset, 2026-10-08).
        return $subject === '' ? $address : $address . ' - ' . $subject;
    }

    /**
     * The block a contract quote's email carries below the template text.
     *
     * A contract quote is the seasonal agreement itself, and signing it online
     * IS signing the contract: the client draws a signature and ticks that they
     * agree to the terms, and the contract made from it inherits that signature
     * (ContractService::adoptQuoteSignature). No paper copy is asked for (owner
     * decision 2026-10-04). The full terms are printed in the body so a manager
     * can read them before opening the link; the attached PDF is for their files.
     *
     * Fixed in code rather than in the editable Settings template, so editing the
     * general "Quote Sent" wording can never drop the signing requirement.
     */
    public static function contractSigningHtml(string $terms, string $signUrl, string $questionsEmail): string
    {
        $p   = "margin:0 0 16px;font-family:'Helvetica Neue',Helvetica,Arial,sans-serif;font-size:15px;line-height:1.75;color:#0D3B2E;";
        $esc = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        $html = '<div style="border:2px solid #2D8659;border-radius:6px;padding:16px 18px;margin:8px 0 20px;background:#E8F3F0;">'
              . '<p style="' . $p . 'margin-bottom:10px;"><strong>This quote is a seasonal service contract, and it must be signed online before service starts.</strong></p>'
              . '<p style="' . $p . 'margin-bottom:6px;"><a href="' . $esc($signUrl) . '" style="color:#1A5F4A;">Open the quote</a>, read the Terms &amp; Conditions, tick that you agree, and sign. Your online signature is your signature on the contract; there is nothing to print or send back.</p>'
              . '<p style="' . $p . 'margin-bottom:0;">The full terms are below, and a PDF copy is attached for your records. Questions? Reply to this email or write to '
              . '<a href="mailto:' . $esc($questionsEmail) . '" style="color:#1A5F4A;">' . $esc($questionsEmail) . '</a>.</p>'
              . '</div>';

        $terms = trim(str_replace(["\r\n", "\r"], "\n", $terms));
        if ($terms !== '') {
            $html .= '<p style="' . $p . 'margin-bottom:8px;"><strong>Terms &amp; Conditions</strong></p>'
                   . '<div style="border-top:1px solid #e5ede9;padding-top:12px;font-size:13px;">';
            foreach (preg_split('/\n{2,}/', $terms) as $para) {
                $para = trim($para);
                if ($para === '') {
                    continue;
                }
                $html .= '<p style="' . str_replace('font-size:15px', 'font-size:13px', $p) . '">' . nl2br($esc($para)) . '</p>';
            }
            $html .= '</div>';
        }

        return $html;
    }

    /**
     * Resolve the display name shown on the quote ("who is this for").
     *
     * Precedence:
     *   1. Strata / managed property — the property billing entity (e.g.
     *      "Strata Plan VR15/40") IS the customer, so it's shown ALONE and ahead
     *      of any on-site individual. No "C/O company" suffix.
     *   2. Individual person — quote-request contact → company primary contact
     *      → property site contact (residential quotes resolve here).
     *   3. Company name (commercial, no strata entity).
     *   4. Nothing resolvable → 'N/A'.
     *
     * Requires the quote row from getWithContact() (provides property_billing_entity).
     */
    public function resolveDisplayName(array $quote): string
    {
        $entity = trim((string)($quote['property_billing_entity'] ?? ''));
        if ($entity !== '') {
            return $entity;
        }

        $person = trim(($quote['qr_first_name'] ?? '') . ' ' . ($quote['qr_last_name'] ?? ''))
            ?: trim(($quote['contact_first'] ?? '') . ' ' . ($quote['contact_last'] ?? ''))
            ?: trim(($quote['prop_contact_first'] ?? '') . ' ' . ($quote['prop_contact_last'] ?? ''));
        if ($person !== '') {
            return $person;
        }

        return trim((string)($quote['company_name'] ?? '')) ?: 'N/A';
    }

    // ══════════════════════════════════════════════════════════════════════════
    // TOTALS
    // ══════════════════════════════════════════════════════════════════════════

    /**
     * Calculate subtotal, tax, and total from an array of line items.
     *
     * Mirrors calculateQuoteTotals() in functions.php but lives here so
     * it's testable in isolation and available to the service layer.
     *
     * @param array $lineItems  Each item must have 'line_total', optionally 'tax_rate'.
     * @return array [subtotal, tax_rate, tax_amount, total]
     */
    public function calculateTotals(array $lineItems, ?float $taxFraction = null): array
    {
        // If the legacy helper is loaded, delegate to it for consistency
        // Not registered for GST: no tax on any line, whatever the lines or the legacy default say.
        if (!$this->gstRegistered()) {
            $totals = function_exists('calculateQuoteTotals') ? calculateQuoteTotals($lineItems, 0.0) : null;
            if ($totals === null) {
                $sub = 0.0;
                foreach ($lineItems as $item) $sub += (float)($item['line_total'] ?? 0);
                $totals = ['subtotal' => round($sub, 2), 'total' => round($sub, 2)];
            }
            return ['subtotal' => $totals['subtotal'], 'tax_rate' => 0.0, 'tax_amount' => 0.0, 'total' => $totals['total']];
        }
        if (function_exists('calculateQuoteTotals')) {
            return $taxFraction === null ? calculateQuoteTotals($lineItems) : calculateQuoteTotals($lineItems, $taxFraction);
        }

        $subtotal = 0.0;
        $taxRate  = 0.0;
        foreach ($lineItems as $item) {
            $subtotal += (float)($item['line_total'] ?? 0);
            if (!empty($item['tax_rate'])) {
                $taxRate = max($taxRate, (float)$item['tax_rate']);
            }
        }
        $taxAmount = round($subtotal * $taxRate / 100, 2);
        $total     = round($subtotal + $taxAmount, 2);

        return [
            'subtotal'   => round($subtotal, 2),
            'tax_rate'   => $taxRate,
            'tax_amount' => $taxAmount,
            'total'      => $total,
        ];
    }

    /** False only for a business that said in onboarding it is not registered for GST. */
    private function gstRegistered(): bool
    {
        try {
            if (!class_exists('TaxEngine')) require_once dirname(__DIR__, 2) . '/Accounting/Services/TaxEngine.php';
            return TaxEngine::gstRegistered($this->db);
        } catch (Throwable $e) {
            return true;
        }
    }

    // ══════════════════════════════════════════════════════════════════════════
    // PRIVATE HELPERS
    // ══════════════════════════════════════════════════════════════════════════

    /**
     * Insert line items for a quote. Replaces existing only if called after a DELETE.
     */
    private function insertLineItems(int $quoteId, array $lineItems): void
    {
        $stmt = $this->db->prepare("
            INSERT INTO quote_line_items (
                quote_id, product_id, pricing_rule_id, measurement_group_key,
                service_type, description, quantity, unit_type,
                unit_price, line_total, sort_order, is_optional,
                units_used, price_per_unit, minimum_applied, included_units,
                pricing_snapshot, bundle_id, is_upsell, section_name
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");

        foreach ($lineItems as $i => $item) {
            $sectionName = isset($item['section_name']) && trim($item['section_name']) !== ''
                ? trim($item['section_name'])
                : null;

            $stmt->execute([
                $quoteId,
                !empty($item['product_id'])       ? (int)$item['product_id']      : null,
                !empty($item['pricing_rule_id'])   ? (int)$item['pricing_rule_id'] : null,
                $item['measurement_group_key']     ?? null,
                $item['service_type']              ?? 'Service',
                $item['description']               ?? '',
                (float)($item['quantity']          ?? 1),
                $item['unit_type']                 ?? 'each',
                (float)($item['unit_price']        ?? 0),
                (float)($item['line_total']        ?? 0),
                $i,
                (int)($item['is_optional']         ?? 0),
                isset($item['units_used'])         ? (float)$item['units_used']      : null,
                isset($item['price_per_unit'])     ? (float)$item['price_per_unit']  : null,
                (int)($item['minimum_applied']     ?? 0),
                isset($item['included_units'])     ? (float)$item['included_units']  : null,
                $item['pricing_snapshot']          ?? null,
                !empty($item['bundle_id'])         ? (int)$item['bundle_id']         : null,
                (int)($item['is_upsell']           ?? 0),
                $sectionName,
            ]);
        }
    }

    /**
     * Look up company_id and site_contact_id for a property.
     * Returns [company_id|null, site_contact_id|null].
     */
    private function lookupPropertyRelations(int $propertyId): array
    {
        $stmt = $this->db->prepare("
            SELECT c.id AS company_id, p.site_contact_id
            FROM properties p
            LEFT JOIN company_properties cp ON p.id = cp.property_id AND cp.is_primary = 1
            LEFT JOIN companies c           ON cp.company_id = c.id
            WHERE p.id = ?
            LIMIT 1
        ");
        $stmt->execute([$propertyId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return [$row['company_id'] ?? null, $row['site_contact_id'] ?? null];
    }

    /**
     * Generate a unique quote number (QUO-YYYY-NNNN).
     * Delegates to the legacy helper if available.
     */
    private function generateQuoteNumber(): string
    {
        if (function_exists('generateQuoteNumber')) {
            return generateQuoteNumber();
        }

        $year = date('Y');
        $stmt = $this->db->query(
            "SELECT MAX(CAST(SUBSTRING_INDEX(quote_number, '-', -1) AS UNSIGNED)) AS max_n FROM quotes WHERE quote_number LIKE 'QUO-{$year}-%'"
        );
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $n   = ((int)($row['max_n'] ?? 0)) + 1;
        return sprintf('QUO-%s-%04d', $year, $n);
    }

    /**
     * Generate a cryptographically secure access token.
     * Delegates to the legacy helper if available.
     */
    private function generateAccessToken(): string
    {
        if (function_exists('generateAccessToken')) {
            return generateAccessToken();
        }
        return bin2hex(random_bytes(32));
    }
}
