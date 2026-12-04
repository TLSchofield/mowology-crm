<?php
/**
 * PdfGenerator — Creates branded PDF documents for quotes and invoices.
 *
 * Usage:
 *   require_once APP_ROOT . '/Services/Pdf/pdf_bootstrap.php';
 *   require_once APP_ROOT . '/Services/Pdf/PdfGenerator.php';
 *
 *   $gen = new PdfGenerator();
 *   $result = $gen->generateQuotePdf($quoteId);
 *   // $result = ['success' => true, 'path' => '...', 'version' => 2, 'filename' => 'QUO-2026-0001_v2.pdf']
 *
 * Migrated from: public/crm/includes/PdfGenerator.php
 */

if (!defined('APP_ROOT')) {
    require_once dirname(__DIR__, 2) . '/Core/paths.php';
}

require_once dirname(__DIR__, 2) . '/Core/PdfStore.php';
require_once dirname(__DIR__, 2) . '/Modules/Clients/Services/BillToResolver.php';

class PdfGenerator
{
    private $db;
    private $storagePath;
    private $templatePath;

    private $projectRoot;

    public function __construct()
    {
        $this->db = getDB();
        $this->projectRoot = PROJECT_ROOT;
        $this->storagePath = STORAGE_ROOT . '/pdfs';
        $this->templatePath = CRM_ROOT . '/templates/pdf';

        // Ensure this business's subdirectories exist (per-business folders: PdfStore)
        PdfStore::dir('quotes');
        PdfStore::dir('invoices');
    }

    /**
     * Generate (or regenerate) a quote PDF.
     *
     * @return array{success: bool, path?: string, relative_path?: string, version?: int, filename?: string, error?: string}
     */
    public function generateQuotePdf(int $quoteId): array
    {
        try {
            // Fetch quote through QuoteService so the PDF resolves the customer
            // name from the SAME source as the on-screen view (quote-request
            // contact → company contact → site contact → strata/company "C/O"
            // entity). Previously this used a thin query that only joined the
            // company primary contact, so company/strata quotes printed "Customer".
            require_once APP_ROOT . '/Modules/Quotes/Services/QuoteService.php';
            $svc = new QuoteService($this->db);
            $quote = $svc->getWithContact($quoteId);

            if (!$quote) {
                return ['success' => false, 'error' => 'Quote not found'];
            }

            // Resolve the display name + best contact email/phone for the template.
            $quote['display_name']  = $svc->resolveDisplayName($quote);
            $resolvedContact        = $svc->resolveContact($quote);
            $quote['display_email'] = $resolvedContact['email'];
            $quote['display_phone'] = $resolvedContact['phone'];

            // Fetch line items
            $stmt = $this->db->prepare("SELECT * FROM quote_line_items WHERE quote_id = ? ORDER BY sort_order");
            $stmt->execute([$quoteId]);
            $lineItems = $stmt->fetchAll(PDO::FETCH_ASSOC);
            // Lines the client declined on the quote page are not printed (migration 1315).
            $lineItems = array_values(array_filter($lineItems, fn($li) => empty($li['client_declined'])));

            // Render HTML template
            $html = $this->renderTemplate('quote.php', [
                'quote' => $quote,
                'lineItems' => $lineItems,
                'projectRoot' => $this->projectRoot,
            ]);

            // Generate PDF
            $mpdf = $this->createMpdf();
            $mpdf->WriteHTML($html);

            // Save to disk + update DB
            $quoteNumber = $quote['quote_number'] ?? 'QUOTE';
            return $this->savePdf($mpdf, 'quote', $quoteId, $quoteNumber);

        } catch (\Throwable $e) {
            error_log("PdfGenerator::generateQuotePdf error: " . $e->getMessage());
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Generate (or regenerate) an invoice PDF.
     *
     * @return array{success: bool, path?: string, relative_path?: string, version?: int, filename?: string, error?: string}
     */
    public function generateInvoicePdf(int $invoiceId): array
    {
        try {
            // Fetch invoice with related data.
            //
            // Bill-to address resolution (in priority order):
            //   1. invoices.billing_*    — but ONLY if it differs from invoices.service_*
            //                              (historical invoices were created with
            //                              billing_* defaulted to service_*, which is
            //                              wrong — that's a property, not a payer)
            //   2. companies.billing_*   — via i.company_id, OR if that's NULL,
            //                              via the property's or direct contact's
            //                              company link (cp / cc joins below)
            //   3. invoices.service_*    — last-resort fallback (makes the PDF still
            //                              render something sensible on fully-unlinked
            //                              invoices)
            //   4. properties.address    — final fallback
            //
            // Resolved company name follows the same cascade, so the Bill To heading
            // always matches the address.
            $stmt = $this->db->prepare("
                SELECT
                    i.*,
                    i.bill_to_name as bill_to_name,
                    p.billing_entity_name,
                    -- pm = the property management firm (property_manager_id). For a
                    -- PM-managed strata the firm is the PAYER: the Bill To becomes
                    -- billing_entity_name C/O pm.company_name (e.g. VR1450 C/O Pacific
                    -- Quorum). Without pm in this COALESCE, company_name came back NULL
                    -- and the heading fell back to the on-site contact name.
                    " . BillToResolver::INVOICE_COMPANY_NAME . " as company_name,
                    COALESCE(c.payment_terms, cb.payment_terms, pm.payment_terms, cp.payment_terms, cc.payment_terms) as payment_terms,
                    COALESCE(
                        NULLIF(IF(i.billing_address = i.service_address, '', i.billing_address), ''),
                        NULLIF(c.billing_address, ''),
                        NULLIF(cb.billing_address, ''),
                        NULLIF(pm.billing_address, ''),
                        NULLIF(cp.billing_address, ''),
                        NULLIF(cc.billing_address, ''),
                        NULLIF(i.service_address, ''),
                        NULLIF(p.address, '')
                    ) as billing_address,
                    COALESCE(
                        NULLIF(IF(i.billing_city = i.service_city, '', i.billing_city), ''),
                        NULLIF(c.billing_city, ''),
                        NULLIF(cb.billing_city, ''),
                        NULLIF(pm.billing_city, ''),
                        NULLIF(cp.billing_city, ''),
                        NULLIF(cc.billing_city, ''),
                        NULLIF(i.service_city, ''),
                        NULLIF(p.city, '')
                    ) as billing_city,
                    COALESCE(
                        NULLIF(IF(i.billing_province = i.service_province, '', i.billing_province), ''),
                        NULLIF(c.billing_province, ''),
                        NULLIF(cb.billing_province, ''),
                        NULLIF(pm.billing_province, ''),
                        NULLIF(cp.billing_province, ''),
                        NULLIF(cc.billing_province, ''),
                        NULLIF(i.service_province, '')
                    ) as billing_province,
                    COALESCE(
                        NULLIF(IF(i.billing_postal_code = i.service_postal_code, '', i.billing_postal_code), ''),
                        NULLIF(c.billing_postal_code, ''),
                        NULLIF(cb.billing_postal_code, ''),
                        NULLIF(pm.billing_postal_code, ''),
                        NULLIF(cp.billing_postal_code, ''),
                        NULLIF(cc.billing_postal_code, ''),
                        NULLIF(i.service_postal_code, ''),
                        NULLIF(p.postal_code, '')
                    ) as billing_postal_code,
                    COALESCE(ct.first_name, dc.first_name) as contact_first,
                    COALESCE(ct.last_name,  dc.last_name)  as contact_last,
                    COALESCE(ct.email,      dc.email)      as contact_email,
                    COALESCE(ct.phone,      dc.phone)      as contact_phone,
                    p.property_name,
                    p.address as property_address,
                    p.city as property_city,
                    p.postal_code as property_postal,
                    u.full_name as created_by_name,
                    jp.plan_number, jp.title as job_title
                FROM invoices i
                LEFT JOIN companies c  ON i.company_id = c.id
                LEFT JOIN contacts ct  ON c.primary_contact_id = ct.id
                LEFT JOIN contacts dc  ON i.contact_id = dc.id
                LEFT JOIN properties p ON i.property_id = p.id
                LEFT JOIN companies cb ON p.billing_company_id = cb.id
                LEFT JOIN companies pm ON p.property_manager_id = pm.id
                LEFT JOIN companies cp ON p.company_id = cp.id
                LEFT JOIN companies cc ON dc.company_id = cc.id
                LEFT JOIN users u      ON i.created_by = u.id
                LEFT JOIN job_plans jp ON i.plan_id = jp.id
                LEFT JOIN job_visits jv ON i.visit_id = jv.id
                " . BillToResolver::INVOICE_COMPANY_JOINS . "
                WHERE i.id = ?
            ");
            $stmt->execute([$invoiceId]);
            $invoice = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$invoice) {
                return ['success' => false, 'error' => 'Invoice not found'];
            }

            // Fetch line items — JOIN to job_visits/job_plans so we can show the plan
            // title and fall back to the visit's scheduled_date if service_date wasn't stored.
            $stmt = $this->db->prepare("
                SELECT ili.*,
                       COALESCE(ili.service_date, jv.scheduled_date) AS service_date,
                       jp.title AS plan_title
                FROM invoice_line_items ili
                LEFT JOIN job_visits jv ON jv.id = ili.visit_id
                LEFT JOIN job_plans  jp ON jp.id = jv.plan_id
                WHERE ili.invoice_id = ?
                ORDER BY ili.sort_order
            ");
            $stmt->execute([$invoiceId]);
            $lineItems = $stmt->fetchAll(PDO::FETCH_ASSOC);

            // Load our own business info (Mowology) — for GST number, address, etc. in the PDF header
            $business = [];
            try {
                // Pull everything the invoice template might need, including the
                // quirky slogan (company_tagline) and the four invoice_* messaging fields.
                // Use a defensive column list so the query still works on envs where
                // company_tagline hasn't been migrated yet.
                $hasTagline = false;
                try {
                    $hasTagline = (bool)$this->db->query(
                        "SHOW COLUMNS FROM business_settings LIKE 'company_tagline'"
                    )->fetch();
                } catch (Throwable $e) { /* ignore */ }

                $taglineCol = $hasTagline ? ', company_tagline' : '';
                $bizRow = $this->db->query(
                    "SELECT company_name, company_phone, company_email, company_website,
                            company_address, gst_registration, pst_registration, business_license,
                            invoice_message_header, invoice_terms_text,
                            invoice_payment_instructions, invoice_footer_text
                            {$taglineCol}
                     FROM business_settings WHERE id = 1"
                )->fetch(PDO::FETCH_ASSOC);
                if ($bizRow) {
                    $business = $bizRow;
                }
            } catch (Throwable $e) {
                // business_settings table may not exist on some envs — ignore
            }

            // Weather authorization panel (empty unless a forecast record exists for the visit)
            require_once APP_ROOT . '/Modules/Invoices/Services/InvoiceWeatherEvidence.php';
            require_once APP_ROOT . '/Modules/Invoices/Services/InvoiceSitePresence.php';
            $evCompany = (string)($business['company_name'] ?? 'Mowology Landscaping');
            $weatherEv = InvoiceWeatherEvidence::forInvoice($this->db, $invoice);
            // Site presence only joins invoices that have weather evidence (salt/snow route runs)
            $weatherPanelHtml  = InvoiceWeatherEvidence::html($weatherEv, $evCompany);
            $presenceData      = $weatherEv !== null ? InvoiceSitePresence::forInvoice($this->db, $invoice) : null;
            $presencePanelHtml = InvoiceSitePresence::html($presenceData, $evCompany);
            $presenceWideHtml  = InvoiceSitePresence::htmlWide($presenceData, $evCompany);
            $weatherEvidenceHtml = InvoiceSitePresence::sideBySide($weatherPanelHtml, $presencePanelHtml);

            // Salt/snow route invoice: one-page payment-first layout + the signed snow terms
            require_once APP_ROOT . '/Modules/Invoices/Services/InvoiceSnowTerms.php';
            $snowLayout    = InvoiceSnowTerms::isSnowInvoice($this->db, $invoice);
            $snowTermsHtml = $snowLayout ? InvoiceSnowTerms::html(InvoiceSnowTerms::forInvoice($this->db, $invoice)) : '';

            // Render HTML template
            $html = $this->renderTemplate('invoice.php', [
                'invoice' => $invoice,
                'lineItems' => $lineItems,
                'business' => $business,
                'weatherEvidenceHtml' => $weatherEvidenceHtml,
                'weatherPanelHtml' => $weatherPanelHtml,
                'presencePanelHtml' => $presencePanelHtml,
                'presenceWideHtml' => $presenceWideHtml,
                'snowLayout' => $snowLayout,
                'snowTermsHtml' => $snowTermsHtml,
                'snowTermsInFooter' => $snowTermsHtml !== '',
                'projectRoot' => $this->projectRoot,
            ]);

            // Generate PDF
            $mpdf = $this->createMpdf();
            if ($snowTermsHtml !== '') {
                // The signed snow terms sit in the page footer, at the bottom of the page
                $mpdf->SetHTMLFooter($snowTermsHtml);
            }
            $mpdf->WriteHTML($html);

            // Save to disk + update DB
            $invoiceNumber = $invoice['invoice_number'] ?? 'INVOICE';
            return $this->savePdf($mpdf, 'invoice', $invoiceId, $invoiceNumber);

        } catch (\Throwable $e) {
            error_log("PdfGenerator::generateInvoicePdf error: " . $e->getMessage());
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Get the filesystem path to a stored PDF.
     * Returns null if no cached PDF exists.
     */
    public function getPdfPath(string $type, int $id): ?string
    {
        $table = ($type === 'quote') ? 'quotes' : 'invoices';
        $stmt = $this->db->prepare("SELECT pdf_path FROM {$table} WHERE id = ?");
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row || empty($row['pdf_path'])) {
            return null;
        }

        $relPath = $row['pdf_path'];

        // Per-business folders: another business's file is never served. A non-default business reads only
        // its own t/<key>/ files; the default business keeps the legacy lookup below but refuses any t/ path.
        if (!Tenant::isDefault()) {
            return PdfStore::absoluteFromStored($relPath);
        }
        if (strpos($relPath, 'pdfs/t/') !== false || strpos($relPath, '..') !== false) {
            return null;
        }

        // Historically pdf_path was stored as "storage/pdfs/invoices/foo.pdf" relative
        // to project root, but files are actually written under APP_ROOT/Storage/pdfs.
        // Resolve both layouts so we can find the file in either location.
        $candidates = [];
        if (strpos($relPath, 'app/Storage/') === 0) {
            // New layout: already app/Storage-relative
            $candidates[] = PROJECT_ROOT . '/' . $relPath;
        } elseif (strpos($relPath, 'storage/') === 0) {
            // Legacy layout — the lowercase "storage/" prefix actually lives under APP_ROOT/Storage
            $candidates[] = APP_ROOT . '/' . ucfirst($relPath);           // APP_ROOT/Storage/pdfs/...
            $candidates[] = PROJECT_ROOT . '/' . $relPath;                 // PROJECT_ROOT/storage/pdfs/...
        } else {
            // Absolute or other form — try as-is
            $candidates[] = $relPath;
            $candidates[] = PROJECT_ROOT . '/' . $relPath;
        }

        foreach ($candidates as $path) {
            if ($path && file_exists($path)) {
                return $path;
            }
        }

        return null;
    }

    /**
     * Generate a client Statement of Account PDF from StatementService data.
     *
     * @param array $statement output of StatementService::getStatementData()
     * @return array{success:bool,path:?string,filename:?string,error:?string}
     */
    public function generateStatementPdf(array $statement): array
    {
        try {
            $business = $this->loadBusinessSettings();

            $html = $this->renderTemplate('statement.php', [
                'statement' => $statement,
                'business'  => $business,
            ]);

            $mpdf = $this->createMpdf();
            $mpdf->WriteHTML($html);

            $dir = PdfStore::dir('statements');

            $contact = $statement['contact'] ?? [];
            $who = preg_replace('/[^A-Za-z0-9]+/', '-', trim(($contact['last_name'] ?? '') . '-' . ($contact['first_name'] ?? '')));
            $who = trim($who, '-') ?: ('contact' . (int)($contact['id'] ?? 0));
            $stamp = date('Ymd', strtotime($statement['generated_at'] ?? 'now'));
            $filename = 'Statement_' . $who . '_' . $stamp . '.pdf';
            $fullPath = $dir . '/' . $filename;

            $mpdf->Output($fullPath, \Mpdf\Output\Destination::FILE);

            return ['success' => true, 'path' => $fullPath, 'filename' => $filename, 'error' => null];
        } catch (\Throwable $e) {
            error_log('PdfGenerator::generateStatementPdf error: ' . $e->getMessage());
            return ['success' => false, 'path' => null, 'filename' => null, 'error' => $e->getMessage()];
        }
    }

    /**
     * The cover page for a client's quotes, as PDF bytes (nothing is stored: the owner edits the text in
     * the CRM and downloads it). See QuoteCoverService.
     *
     * @param array{client:string,date:string,intro:string,closing:string,sections:array} $cover
     */
    public function coverPdfBytes(array $cover): string
    {
        $html = $this->renderTemplate('quote-cover.php', ['cover' => $cover, 'projectRoot' => $this->projectRoot]);
        $mpdf = $this->createMpdf();
        $mpdf->WriteHTML($html);
        return $mpdf->Output('', \Mpdf\Output\Destination::STRING_RETURN);
    }

    /** Load Mowology's own business settings for document headers/footers. */
    private function loadBusinessSettings(): array
    {
        $business = [];
        try {
            $hasTagline = false;
            try {
                $hasTagline = (bool)$this->db->query("SHOW COLUMNS FROM business_settings LIKE 'company_tagline'")->fetch();
            } catch (\Throwable $e) { /* ignore */ }
            $taglineCol = $hasTagline ? ', company_tagline' : '';
            $row = $this->db->query(
                "SELECT company_name, company_phone, company_email, company_website,
                        company_address, gst_registration, pst_registration, business_license,
                        invoice_message_header, invoice_terms_text,
                        invoice_payment_instructions, invoice_footer_text
                        {$taglineCol}
                 FROM business_settings WHERE id = 1"
            )->fetch(PDO::FETCH_ASSOC);
            if ($row) { $business = $row; }
        } catch (\Throwable $e) { /* business_settings may not exist — ignore */ }
        return $business;
    }

    /**
     * Stream a PDF to the browser for download.
     */
    public function streamPdf(string $filePath, string $filename, string $disposition = 'attachment'): void
    {
        // Validate file exists and is readable
        if (!file_exists($filePath)) {
            http_response_code(404);
            die('PDF file not found: ' . basename($filePath));
        }

        if (!is_readable($filePath)) {
            http_response_code(403);
            die('PDF file is not readable.');
        }

        // Set headers for PDF download/preview
        $disposition = $disposition === 'inline' ? 'inline' : 'attachment';
        header('Content-Type: application/pdf');
        header('Content-Disposition: ' . $disposition . '; filename="' . basename($filename) . '"');
        header('Content-Length: ' . filesize($filePath));
        header('Cache-Control: private, max-age=0, must-revalidate');
        header('Pragma: public');

        // Stream file to browser
        if (!readfile($filePath)) {
            http_response_code(500);
            die('Error reading PDF file.');
        }
        exit;
    }

    /**
     * Create an mPDF instance with Mowology defaults.
     */
    /**
     * Generate a contract PDF.
     *
     * Serves both purposes from one document: a record of an e-signed contract
     * (with the captured signature rendered in), or a printable copy for wet
     * signing when it has not been signed yet.
     *
     * $versionNumber selects which sealed version's TERMS to print. Defaults to
     * the contract's current version. This matters: reprinting a contract after
     * the template was revised must show the wording that was signed, not
     * today's — which is why the terms come from ContractTermsService rather
     * than a join.
     *
     * @return array{success: bool, path?: string, relative_path?: string, version?: int, filename?: string, error?: string}
     */
    public function generateContractPdf(int $contractId, ?int $versionNumber = null): array
    {
        try {
            $stmt = $this->db->prepare("
                SELECT c.*,
                       p.address AS property_address, p.city AS property_city,
                       ct.first_name, ct.last_name,
                       co.company_name
                FROM contracts c
                LEFT JOIN properties p  ON c.property_id = p.id
                LEFT JOIN contacts   ct ON c.contact_id  = ct.id
                LEFT JOIN companies  co ON co.primary_contact_id = ct.id
                WHERE c.id = ?
            ");
            $stmt->execute([$contractId]);
            $contract = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$contract) {
                return ['success' => false, 'error' => 'Contract not found'];
            }

            $version = $versionNumber ?? (int)($contract['current_version'] ?? 1);

            // Terms as sealed with that version.
            require_once APP_ROOT . '/Modules/Contracts/Services/ContractTermsService.php';
            $terms = (new ContractTermsService($this->db))->termsForVersion($contractId, $version);

            // The signature for that version, if it has been signed.
            $signature = null;
            try {
                $sig = $this->db->prepare("
                    SELECT * FROM contract_signatures
                    WHERE contract_id = ? AND contract_version = ? AND status = 'signed'
                    ORDER BY signed_at DESC LIMIT 1
                ");
                $sig->execute([$contractId, $version]);
                $signature = $sig->fetch(PDO::FETCH_ASSOC) ?: null;
            } catch (\Throwable $e) {
                // contract_signatures absent in this environment — print the
                // wet-signature variant rather than failing.
            }

            // Tenant identity always comes from business_settings, never hardcoded.
            $biz = [];
            try {
                $biz = $this->db->query("SELECT * FROM business_settings WHERE id = 1")
                                ->fetch(PDO::FETCH_ASSOC) ?: [];
            } catch (\Throwable $e) {
            }

            $html = $this->renderTemplate('contract.php', [
                'contract'    => $contract,
                'terms'       => $terms,
                'signature'   => $signature,
                'biz'         => $biz,
                'projectRoot' => $this->projectRoot,
            ]);

            $mpdf = $this->createMpdf();
            $mpdf->WriteHTML($html);

            $number = $contract['contract_number'] ?? ('CONTRACT-' . $contractId);
            return $this->savePdf($mpdf, 'contract', $contractId, $number, $version);

        } catch (\Throwable $e) {
            error_log("PdfGenerator::generateContractPdf error: " . $e->getMessage());
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    private function createMpdf(): \Mpdf\Mpdf
    {
        // Prefer a project-controlled temp dir that we know PHP can write to
        // (same directory tree as the generated PDFs themselves).
        // sys_get_temp_dir() can be /tmp which is restricted on cPanel shared hosting.
        $tmpDir = $this->storagePath . '/tmp';
        if (!is_dir($tmpDir)) {
            @mkdir($tmpDir, 0755, true);
        }
        // Fallback to system temp dir if storage temp isn't writable
        if (!is_writable($tmpDir)) {
            $tmpDir = sys_get_temp_dir() . '/mpdf';
            if (!is_dir($tmpDir)) {
                @mkdir($tmpDir, 0755, true);
            }
        }

        $config = [
            'mode' => 'utf-8',
            'format' => 'Letter',
            'margin_left' => 15,
            'margin_right' => 15,
            'margin_top' => 15,
            'margin_bottom' => 20,
            'margin_header' => 10,
            'margin_footer' => 10,
            'default_font' => 'helvetica',
            'tempDir' => $tmpDir,
        ];

        // Inter (SIL OFL, licence beside the files) for the Ittai-styled invoices. Registered only when the
        // files are present; a document that asks for 'inter' without them falls back to the default font.
        $interDir = __DIR__ . '/fonts';
        if (is_file($interDir . '/inter_regular.ttf') && is_file($interDir . '/inter_semibold.ttf')) {
            $fontDirs  = (new \Mpdf\Config\ConfigVariables())->getDefaults()['fontDir'];
            $fontData  = (new \Mpdf\Config\FontVariables())->getDefaults()['fontdata'];
            $config['fontDir']  = array_merge($fontDirs, [$interDir]);
            $config['fontdata'] = $fontData + ['inter' => [
                'R' => 'inter_regular.ttf', 'B' => 'inter_semibold.ttf',
                'I' => 'inter_regular.ttf', 'BI' => 'inter_semibold.ttf',
            ]];
        }

        return new \Mpdf\Mpdf($config);
    }

    /**
     * Render a PHP template file to HTML string.
     */
    private function renderTemplate(string $templateFile, array $data): string
    {
        // The business's own logo and colours (TenantBrand): every template gets $brand, never Mowology's by default.
        require_once APP_ROOT . '/Modules/Settings/Services/TenantBrand.php';
        if (!isset($data['brand'])) $data['brand'] = TenantBrand::forCurrent($this->db);
        extract($data);
        ob_start();
        include $this->templatePath . '/' . $templateFile;
        return ob_get_clean();
    }

    /**
     * Save PDF to storage and update the database record.
     */
    private function savePdf(\Mpdf\Mpdf $mpdf, string $type, int $id, string $number, ?int $forcedVersion = null): array
    {
        // This business's own folder (the default business keeps the original one)
        $dir = PdfStore::dir($type . 's');

        // Determine next version number. A caller may supply one instead, for
        // document types that have no pdf_version column to read or write —
        // contracts are regenerated deterministically from their sealed
        // version, so there is nothing to track on the row.
        if ($forcedVersion !== null) {
            $newVersion = $forcedVersion;
        } else {
            $table = ($type === 'quote') ? 'quotes' : 'invoices';
            $stmt = $this->db->prepare("SELECT pdf_version FROM {$table} WHERE id = ?");
            $stmt->execute([$id]);
            $current = $stmt->fetch(PDO::FETCH_ASSOC);
            $newVersion = (int)($current['pdf_version'] ?? 0) + 1;
        }

        // Clean filename
        $safeNumber = preg_replace('/[^A-Za-z0-9\-]/', '', $number);
        $filename = $safeNumber . '_v' . $newVersion . '.pdf';
        $fullPath = $dir . '/' . $filename;
        // Store as project-root-relative path that matches the real on-disk layout:
        // files live under APP_ROOT/Storage/pdfs/... which is app/Storage/pdfs/... from PROJECT_ROOT.
        $relativePath = PdfStore::relative($type . 's', $filename, 'app/Storage');

        // Write PDF file
        $mpdf->Output($fullPath, \Mpdf\Output\Destination::FILE);

        // Update database — skipped for types that track nothing on the row.
        if ($forcedVersion === null) {
            $stmt = $this->db->prepare("
                UPDATE {$table}
                SET pdf_path = ?, pdf_version = ?, pdf_generated_at = NOW()
                WHERE id = ?
            ");
            $stmt->execute([$relativePath, $newVersion, $id]);
        }

        return [
            'success' => true,
            'path' => $fullPath,
            'relative_path' => $relativePath,
            'version' => $newVersion,
            'filename' => $filename,
        ];
    }
}
