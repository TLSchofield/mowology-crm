<?php
/**
 * Unified Messaging Module — Email + SMS Delivery
 *
 * Consolidates all CRM email and SMS delivery into a single reusable module.
 *
 * Email: PHPMailer SMTP (primary) with native mail() fallback
 * SMS:   Canadian carrier email-to-SMS gateways via mail()
 *
 * SMTP credentials loaded from secrets.php (SMTP_HOST, SMTP_PORT, SMTP_USER, SMTP_PASS)
 * From address: no-reply@mowology.ca
 * Reply-To: office@mowology.ca
 *
 * Usage:
 *   require_once APP_ROOT . '/Services/Messaging/MessagingService.php';
 *
 *   $result = sendEmail($to, $subject, $htmlBody);
 *   // $result = ['success' => true, 'method' => 'PHPMailer SMTP', 'error' => null]
 *
 *   $result = sendSms($phone, $message);
 *   // $result = ['success' => true, 'carrier' => 'Bell', 'attempts' => 1, 'errors' => []]
 *
 * Migrated from: public/crm/includes/messaging.php
 */

declare(strict_types=1);

if (!defined('APP_ROOT')) {
    require_once dirname(__DIR__, 2) . '/Core/paths.php';
}

require_once APP_ROOT . '/Services/Messaging/EmailLogger.php';
require_once APP_ROOT . '/Services/Messaging/IdentityMail.php';
require_once APP_ROOT . '/Services/Messaging/SmsTemplates.php';
require_once dirname(__DIR__, 2) . '/Core/Uploads.php';

// ─── Canadian Carrier Email-to-SMS Gateways ─────────────────────────

const CANADIAN_SMS_GATEWAYS = [
    'Bell'      => 'txt.bellmobility.ca',
    'Rogers'    => 'sms.rogers.com',
    'Telus'     => 'msg.telus.com',
    'Koodo'     => 'msg.koodomobile.com',
    'Virgin'    => 'sms.virginmobile.ca',
    'Fido'      => 'sms.fido.ca',
    'Freedom'   => 'sms.freedommobile.ca',
    'PC Mobile' => 'sms.pcmobilecanada.com',
    'Eastlink'  => 'sms.eastlinktelecom.com',
    'SaskTel'   => 'sms.sasktel.com',
];


// ═══════════════════════════════════════════════════════════════════════
// PUBLIC API
// ═══════════════════════════════════════════════════════════════════════

/**
 * Send an HTML email via PHPMailer SMTP with mail() fallback.
 *
 * @param string      $to             Recipient email
 * @param string      $subject        Subject line
 * @param string      $htmlBody       HTML body content
 * @param string|null $attachmentPath Filesystem path to attachment (or null)
 * @param string      $fromName       Display name (default: 'Mowology')
 * @param array       $attachments    Extra attachments: list of filesystem paths, or
 *                                    [path => filename-the-customer-sees]. When given,
 *                                    all of them (plus $attachmentPath) go on one email.
 *                                    Callers that pass nothing use the original path below.
 * @param array       $cc             Optional Cc addresses (email only — never SMS). Invalid
 *                                    addresses and the To address are dropped. Callers that
 *                                    pass nothing use the original path below, unchanged.
 * @param string|null $replyTo        Optional Reply-To address (e.g. a website visitor's email, so Reply
 *                                    goes straight to them). Replaces the default office@mowology.ca.
 *                                    Invalid or injection-shaped values are ignored. Applies to the
 *                                    plain/single-attachment path only — NOT when $attachments or $cc
 *                                    are given (those keep the default Reply-To).
 * @return array      ['success' => bool, 'method' => string, 'error' => string|null]
 */
function sendEmail(
    string $to,
    string $subject,
    string $htmlBody,
    ?string $attachmentPath = null,
    string $fromName = '',
    array $attachments = [],
    array $cc = [],
    ?string $replyTo = null
): array {
    // Validate email
    if (empty($to) || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
        return ['success' => false, 'method' => 'none', 'error' => "Invalid recipient email: {$to}"];
    }

    $cc = _normaliseCcList($cc, $to);
    $replyTo = _normaliseReplyTo($replyTo);

    if ($attachments || $cc) {
        return _sendEmailMultiAttach($to, trim($subject), trim($htmlBody),
            _normaliseAttachmentList($attachmentPath, $attachments), $fromName, $cc);
    }

    // Validate attachment exists
    if ($attachmentPath && !file_exists($attachmentPath)) {
        error_log("sendEmail: attachment not found: {$attachmentPath}, sending without it");
        $attachmentPath = null;
    }

    $subject  = trim($subject);
    $htmlBody = trim($htmlBody);

    // Try PHPMailer SMTP first
    $phpMailerResult = _sendViaPhpMailer($to, $subject, $htmlBody, $attachmentPath, $fromName, $replyTo);

    if ($phpMailerResult !== null) {
        // PHPMailer was available and attempted the send
        return [
            'success' => $phpMailerResult['success'],
            'method'  => 'PHPMailer SMTP',
            'error'   => $phpMailerResult['error'] ?? null,
        ];
    }

    // Fallback: native mail()
    error_log("PHPMailer unavailable — falling back to native mail()");

    if ($attachmentPath) {
        $result = _sendEmailWithAttachment($to, $subject, $htmlBody, $attachmentPath, $fromName);
    } else {
        $result = _sendSimpleHtmlEmail($to, $subject, $htmlBody, $fromName, $replyTo);
    }

    return [
        'success' => $result,
        'method'  => 'native mail()',
        'error'   => $result ? null : 'mail() returned false',
    ];
}

/**
 * A safe Reply-To address, or null (= keep the default). Header-injection safe: anything that is
 * not one plain valid email address is dropped.
 */
function _normaliseReplyTo(?string $replyTo): ?string
{
    $replyTo = trim((string)$replyTo);
    if ($replyTo === '' || preg_match('/[\r\n,;<>]/', $replyTo) || !filter_var($replyTo, FILTER_VALIDATE_EMAIL)) {
        return null;
    }
    return $replyTo;
}

/**
 * [path => display filename] for every attachment that exists on disk. Missing files are
 * logged and dropped — the email still goes, like the single-attachment path.
 *
 * @return array<string, string>
 */
function _normaliseAttachmentList(?string $attachmentPath, array $attachments): array
{
    $out = [];
    if ($attachmentPath) {
        $attachments = [$attachmentPath => basename($attachmentPath)] + $attachments;
    }
    foreach ($attachments as $k => $v) {
        [$path, $name] = is_int($k) ? [(string)$v, basename((string)$v)] : [(string)$k, (string)$v];
        if ($path === '' || !is_file($path)) {
            error_log("sendEmail: attachment not found: {$path}, sending without it");
            continue;
        }
        $name = preg_replace('/[^A-Za-z0-9._-]+/', '-', $name !== '' ? $name : basename($path));
        $out[$path] = $name;
    }
    return $out;
}

/**
 * Valid, de-duplicated Cc addresses, without the To address. Header-injection safe:
 * anything that is not a plain valid email is dropped.
 *
 * @return string[]
 */
function _normaliseCcList(array $cc, string $to): array
{
    $out = [];
    $toKey = strtolower(trim($to));
    foreach ($cc as $addr) {
        $addr = trim((string)$addr);
        if ($addr === '' || preg_match('/[\r\n,;<>]/', $addr) || !filter_var($addr, FILTER_VALIDATE_EMAIL)) {
            continue;
        }
        $key = strtolower($addr);
        if ($key === $toKey || isset($out[$key])) continue;
        $out[$key] = $addr;
    }
    return array_values($out);
}

/**
 * Several attachments (and/or Cc addresses) on one email: PHPMailer SMTP first, native
 * mail() multipart as the fallback — the same order and the same From/Reply-To as the
 * single-attachment path.
 */
function _sendEmailMultiAttach(string $to, string $subject, string $htmlBody, array $files, string $fromName, array $cc = []): array
{
    $mail = _createMailer();
    $sendBegan = false;
    if ($mail) {
        try {
            $mail->setFrom(_idFromEmail(), _idFromName($fromName));
            $mail->addAddress($to);
            foreach ($cc as $ccAddr) {
                $mail->addCC($ccAddr);
            }
            $mail->Subject = $subject;
            $mail->isHTML(true);
            $mail->Body = $htmlBody;
            $mail->AltBody = _plainTextOf($htmlBody);
            foreach ($files as $path => $name) {
                $mail->addAttachment($path, $name);
            }
            $sendBegan = true;
            $ok = _smtpSend($mail);
            logEmailAttempt($to, $subject, $htmlBody, 'PHPMailer SMTP (' . ($mail->Host ?? '') . ', ' . count($files) . ' attachments)', $ok);
            if ($ok) {
                return ['success' => true, 'method' => 'PHPMailer SMTP', 'error' => null];
            }
            error_log('PHPMailer (multi-attach): send failed — ' . $mail->ErrorInfo);
            if (!_mayFallBackToMail(true, (string)$mail->ErrorInfo)) {
                return ['success' => false, 'method' => 'PHPMailer SMTP', 'error' => 'Not confirmed: ' . $mail->ErrorInfo];
            }
        } catch (\Throwable $e) {
            error_log('PHPMailer (multi-attach) error: ' . $e->getMessage());
            logEmailAttempt($to, $subject, $htmlBody, 'PHPMailer SMTP (FAILED)', false);
            if (!_mayFallBackToMail($sendBegan, $e->getMessage())) {   // after DATA: maybe queued, never send a second copy
                return ['success' => false, 'method' => 'PHPMailer SMTP', 'error' => 'Not confirmed: ' . $e->getMessage()];
            }
        }
    }

    $ok = _sendEmailWithAttachments($to, $subject, $htmlBody, $files, $fromName, $cc);
    return ['success' => $ok, 'method' => 'native mail()', 'error' => $ok ? null : 'mail() returned false'];
}

/**
 * Make a text safe from carrier link filters (rule 11): nothing link-like may survive.
 * - scheme:// and www. addresses are removed whole; bare IPv4 addresses lose their dots;
 * - a dot between a letter or digit and a web-ending-shaped word (2-24 lowercase letters, 2-6 capitals, or a known ending in any case) becomes a space:
 *   "Acme.ca", "shop.example.co" and "Acme.CA" are caught; prices ($1,240.50), "J.Smith" and sentence ends stay.
 */
function _smsStripLinkLike(string $message): string
{
    $message = (string)preg_replace('#\b[a-z][a-z0-9+.\-]*://\S*#i', '', $message);
    $message = (string)preg_replace('#\bwww\.\S*#i', '', $message);
    $message = (string)preg_replace_callback('/(?<![\d.])\d{1,3}(?:\.\d{1,3}){3}(?![\d.]*\d)/', static fn($m) => str_replace('.', ' ', $m[0]), $message);
    $message = (string)preg_replace('/(?<=[\p{L}\p{N}])\.(?=(?:(?:[a-z]{2,24}|[A-Z]{2,6}|(?i:ca|com|net|org|info|biz|io|co|app|us|uk|me|shop|store|site|online|xyz|dev|ai|edu|gov))(?![\p{L}\p{N}])|[\p{L}\p{N}-]+\.(?i:ca|com|net|org|info|biz|io|co|app|us|uk|me|shop|store|site|online|xyz|dev|ai|edu|gov)(?![\p{L}\p{N}])))/u', ' ', $message);
    return trim((string)preg_replace('/ {2,}/', ' ', $message));
}

/**
 * Send SMS via Canadian carrier email-to-SMS gateways.
 *
 * Tries carriers in order and stops after the first one accepts the message.
 *
 * @param string $phone      Phone number (any format — digits extracted)
 * @param string $message    SMS text (truncated to 160 chars)
 * @param string $senderName From display name (default: 'Mowology')
 * @return array ['success' => bool, 'carrier' => string|null, 'attempts' => int, 'errors' => string[]]
 */
function sendSms(
    string $phone,
    string $message,
    string $senderName = ''
): array {
    $senderName = _stripHeaderInjection(_idFromName($senderName));

    // Normalize phone: extract digits only
    $cleanPhone = preg_replace('/\D/', '', $phone);

    // Strip leading country code 1
    if (strlen($cleanPhone) === 11 && $cleanPhone[0] === '1') {
        $cleanPhone = substr($cleanPhone, 1);
    }

    if (strlen($cleanPhone) !== 10) {
        return [
            'success' => false,
            'carrier' => null,
            'attempts' => 0,
            'errors' => ['Invalid phone number format. Expected 10 digits (North American).'],
        ];
    }

    if (empty($message)) {
        return [
            'success' => false,
            'carrier' => null,
            'attempts' => 0,
            'errors' => ['Message cannot be empty'],
        ];
    }

    // Carriers silently drop texts with anything link-like (rule 11). A business name such as "Acme.ca" can
    // arrive through any template, so every text is made safe here: a dot between a letter or digit and a
    // letter becomes a space ("Acme.ca" → "Acme ca"); prices ($1,240.50) and sentence ends are untouched.
    $message = _smsStripLinkLike($message);

    // Truncate to SMS limit
    if (strlen($message) > 160) {
        $message = substr($message, 0, 157) . '...';
    }

    $attempts = 0;
    $errors = [];
    $sentCarriers = [];
    $fromEmail = _idFromEmail();

    // This shared service is also loaded from isolated endpoint harnesses that do not contain app/Core:
    // load the tenant policy only when it exists, and treat "no policy" as allowed (as for the default business).
    $smsAllowed = true;
    $coreDir = dirname(__DIR__, 2) . '/Core';
    if (is_file($coreDir . '/Tenant.php')) {
        require_once $coreDir . '/Tenant.php';
        if (is_file($coreDir . '/TenantMailPolicy.php')) {
            require_once $coreDir . '/TenantMailPolicy.php';
            try {
                $smsAllowed = TenantMailPolicy::forCurrentBusiness(getDB())->smsAllowed();
            } catch (Throwable $e) {
                $smsAllowed = Tenant::isDefault();
            }
        } else {
            $smsAllowed = Tenant::isDefault();   // policy file missing on a tenant install: fail closed (Codex 2026-12-02)
        }
    }
    if (!$smsAllowed) {
        logEmailAttempt('[masked]', 'SMS blocked by tenant policy', '', 'SMS gateway (blocked)', false);
        return [
            'success' => false,
            'carrier' => null,
            'attempts' => 0,
            'errors' => ['SMS is disabled for this business'],
        ];
    }

    // Use native mail() for SMS gateways — NOT PHPMailer.
    // PHPMailer adds MIME headers (Content-Type, MIME-Version, Message-ID, etc.)
    // that carrier email-to-SMS gateways reject. Native mail() with minimal
    // headers is exactly what worked in the diagnostics test yesterday.
    // Send to ALL carriers since we can't detect which one the recipient uses.
    foreach (CANADIAN_SMS_GATEWAYS as $carrierName => $smsDomain) {
        $attempts++;
        $smsRecipient = $cleanPhone . '@' . $smsDomain;

        try {
            $headers = "From: {$senderName} <{$fromEmail}>\r\n"
                     . "X-Mailer: " . _idFromName() . " SMS Gateway\r\n";

            $result = @mail($smsRecipient, '', $message, $headers);

            if ($result) {
                $sentCarriers[] = $carrierName;
            } else {
                $errors[] = "{$carrierName}: mail() returned false";
            }
        } catch (\Throwable $e) {
            $errors[] = "{$carrierName}: " . $e->getMessage();
        }
    }

    $success = !empty($sentCarriers);

    if ($success) {
        error_log("SMS: sent to {$phone} via " . implode(', ', $sentCarriers));
    } else {
        error_log("SMS: failed to send to {$phone} — all carriers rejected");
    }

    return [
        'success' => $success,
        'carrier' => $success ? $sentCarriers[0] : null,
        'attempts' => $attempts,
        'errors' => $errors,
    ];
}


// ═══════════════════════════════════════════════════════════════════════
// HELPER FUNCTIONS
// ═══════════════════════════════════════════════════════════════════════

/**
 * Check if a contact has SMS consent.
 *
 * @param int $contactId Contact ID from contacts table
 * @return bool True if customer consented to SMS
 */
function hasSmConsent(int $contactId): bool
{
    try {
        $db = getDB();

        // The consent ledger decides first (Fable review 2026-10-12): a withdrawal or unsubscribe
        // there is a no, whatever the contact's flags say. Only when the ledger has nothing on
        // record for texts do the old contact flags still count (17 contacts on 2026-10-12 had a
        // flag with no ledger proof — backfill them, then this fallback can go).
        $f = dirname(__DIR__, 2) . '/Modules/Consent/Services/ConsentLedgerService.php';
        if ($contactId > 0 && is_file($f)) {
            require_once $f;
            $ledger = new ConsentLedgerService($db);
            if ($ledger->ready()) {
                $r = $ledger->allows($contactId, 'sms');
                if (!empty($r['ok'])) return true;
                if (($r['reason'] ?? '') !== 'no consent on record') return false;
            }
        }
        $stmt = $db->prepare("
            SELECT receive_sms, consent_sms
            FROM contacts
            WHERE id = ?
            LIMIT 1
        ");
        $stmt->execute([$contactId]);
        $contact = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$contact) {
            return false;
        }

        return !empty($contact['receive_sms']) || !empty($contact['consent_sms']);
    } catch (\Throwable $e) {
        error_log("SMS consent check error: " . $e->getMessage());
        return false;
    }
}

/**
 * Check if a contact has CASL consent to receive a marketing message.
 *
 * Consent is valid if ANY of the following are true:
 *  1. Express consent: receive_marketing/receive_sms = 1 AND the express timestamp is set
 *  2. Implied consent: last paid invoice within the past 2 years
 *
 * Also checks marketing_unsubscribes blocklist — if the email is on the blocklist,
 * this always returns false regardless of other consent fields.
 *
 * @param array  $contact  Contact row (must include email, receive_marketing/receive_sms,
 *                         consent_email_express_at/consent_sms_express_at, consent_email_implied_at)
 * @param string $channel  'email' or 'sms'
 * @return bool
 */
function canSendMarketing(array $contact, string $channel = 'email'): bool
{
    $email = strtolower(trim($contact['email'] ?? ''));
    if (empty($email)) {
        return false;
    }

    try {
        $db = getDB();

        // Hard block: email is on the unsubscribe list
        $unsub = $db->prepare("SELECT 1 FROM marketing_unsubscribes WHERE email = ? LIMIT 1");
        $unsub->execute([$email]);
        if ($unsub->fetchColumn()) {
            return false;
        }

        // One consent source (2026-10-11): when the contact is known and the consent ledger
        // exists, its answer is the answer — the same one Mia's sends use. The contact fields
        // below are only the fallback for callers without a contact id or before migration.
        $contactId = (int)($contact['id'] ?? $contact['contact_id'] ?? 0);
        if ($contactId > 0) {
            $f = dirname(__DIR__, 2) . '/Modules/Consent/Services/ConsentLedgerService.php';
            if (is_file($f)) {
                require_once $f;
                $ledger = new ConsentLedgerService($db);
                if ($ledger->ready()) {
                    return (bool)($ledger->allows($contactId, $channel)['ok'] ?? false);
                }
            }
        }

        if ($channel === 'sms') {
            $receiveField = 'receive_sms';
            $expressField = 'consent_sms_express_at';
        } else {
            $receiveField = 'receive_marketing';
            $expressField = 'consent_email_express_at';
        }

        // Express consent: opted in AND timestamp recorded
        if (!empty($contact[$receiveField]) && !empty($contact[$expressField])) {
            return true;
        }

        // Implied consent: last transaction within 2 years
        // (email channel only — SMS requires express consent)
        if ($channel === 'email' && !empty($contact['consent_email_implied_at'])) {
            $expiry = strtotime($contact['consent_email_implied_at'] . ' +2 years');
            if ($expiry && time() < $expiry) {
                return true;
            }
        }

        return false;

    } catch (\Throwable $e) {
        error_log("canSendMarketing error: " . $e->getMessage());
        return false;
    }
}

/**
 * Check if a company prefers PDF attachments on emails.
 *
 * @param int $companyId
 * @return bool
 */
function companyPrefersAttachment(int $companyId): bool
{
    if (!$companyId) {
        return true;
    }

    try {
        $db = getDB();
        $stmt = $db->prepare("SELECT pref_attach_pdf FROM companies WHERE id = ?");
        $stmt->execute([$companyId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return (bool)($row['pref_attach_pdf'] ?? 1);
    } catch (\PDOException $e) {
        return true;
    }
}

/**
 * Send a quote notification SMS.
 *
 * NO URLs or domains in the message body — carrier email-to-SMS gateways silently
 * drop them. Directs the customer to their email instead.
 *
 * @param string $phoneNumber
 * @param string $quoteNumber
 * @param string $quoteUrl     Unused — kept so existing callers don't break
 * @param string $companyName
 * @return array Result from sendSms()
 */
function sendQuoteNotificationSms(
    string $phoneNumber,
    string $quoteNumber,
    string $quoteUrl,
    string $companyName = ''
): array {
    $message = buildQuoteNotificationSmsText($quoteNumber, $companyName);

    return sendSms($phoneNumber, $message, $companyName);
}

/**
 * Send an invoice notification SMS.
 *
 * NO URLs in the message body — carrier email-to-SMS gateways silently drop
 * messages containing links. Direct the customer to check their email instead.
 *
 * @param string $phoneNumber
 * @param string $invoiceNumber  e.g. INV-2026-0001
 * @param float  $balanceDue
 * @return array Result from sendSms()
 */
function sendInvoiceNotificationSms(
    string $phoneNumber,
    string $invoiceNumber,
    float  $balanceDue
): array {
    $amount  = '$' . number_format($balanceDue, 2);
    $name    = _idFromName();
    $call    = _idSmsTail('Call');
    $message = "{$name}: Invoice {$invoiceNumber} for {$amount} is ready. Check your email to view and pay." . ($call !== '' ? " Questions?{$call}" : '');

    if (strlen($message) > 160) {
        $message = "{$name}: Invoice {$invoiceNumber} ({$amount} due). Check your email to pay.{$call}";
    }

    return sendSms($phoneNumber, $message, $name);
}

/**
 * Send a fertilizer application completion notification to the customer.
 *
 * Fires automatically when a visit on a prepaid bundle plan is marked complete.
 * Sends both SMS (plain text, no URLs) and a rich HTML email with:
 *  - Product icon, application details, auto-calculated materials
 *  - Visit photos (before/after)
 *  - GPS arrival/departure timestamps
 *  - Bundle progress indicator
 *  - Link to customer proof-of-work portal
 *
 * Guards against double-send via job_visits.notification_sent_at.
 *
 * @param int $visitId
 * @return bool True if both SMS and email were sent
 */
function sendFertilizerCompletionNotification(int $visitId): bool
{
    $db = getDB();

    // ── Load visit + plan + contact + product ────────────────────
    $stmt = $db->prepare("
        SELECT v.*,
               jp.plan_number, jp.title AS plan_title, jp.quote_id,
               jp.is_prepaid_bundle, jp.source_bundle_id,
               jp.bundle_applications_used, jp.property_id,
               p.address AS property_address, p.city AS property_city,
               p.province AS property_province,
               COALESCE(ct.first_name, '') AS contact_first,
               COALESCE(ct.last_name, '')  AS contact_last,
               COALESCE(ct.email, '')       AS contact_email,
               COALESCE(ct.phone, COALESCE(ct.mobile, '')) AS contact_phone,
               q.access_token,
               pr.name AS product_name, pr.application_notes,
               pr.icon_base_path, pr.is_sold AS product_is_sold
        FROM job_visits v
        JOIN job_plans jp ON v.plan_id = jp.id
        LEFT JOIN properties p ON jp.property_id = p.id
        LEFT JOIN contacts ct ON p.site_contact_id = ct.id
        LEFT JOIN quotes q ON jp.quote_id = q.id
        LEFT JOIN plan_line_items pli ON pli.plan_id = jp.id
            AND pli.product_id IS NOT NULL
        LEFT JOIN products pr ON pli.product_id = pr.id
        WHERE v.id = ?
        LIMIT 1
    ");
    $stmt->execute([$visitId]);
    $visit = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$visit) return false;

    // Guard: already sent
    if (!empty($visit['notification_sent_at'])) return false;

    // Guard: no contact email
    if (empty($visit['contact_email'])) return false;

    // ── Load photos ───────────────────────────────────────────────
    $photoStmt = $db->prepare("
        SELECT filename, photo_type, caption
        FROM visit_photos
        WHERE visit_id = ?
          AND photo_type IN ('before', 'after', 'during', 'label')
        ORDER BY FIELD(photo_type,'before','label','during','after'), id ASC
        LIMIT 6
    ");
    $photoStmt->execute([$visitId]);
    $photos = $photoStmt->fetchAll(PDO::FETCH_ASSOC);

    // ── Load all visits in this plan for progress indicator ───────
    $allVisitsStmt = $db->prepare("
        SELECT id, scheduled_date, status, sequence_index
        FROM job_visits
        WHERE plan_id = ?
        ORDER BY sequence_index ASC, scheduled_date ASC
    ");
    $allVisitsStmt->execute([$visit['plan_id']]);
    $allVisits = $allVisitsStmt->fetchAll(PDO::FETCH_ASSOC);

    // ── Parse materials ───────────────────────────────────────────
    $materials = [];
    if (!empty($visit['materials_json'])) {
        $materials = json_decode($visit['materials_json'], true) ?: [];
    }

    // ── Build visit label ─────────────────────────────────────────
    $visitLabel = $visit['plan_title'] ?: 'Fertilizer Application';
    if (!empty($visit['sequence_index'])) {
        $visitLabel .= ' — Application ' . $visit['sequence_index'];
    }

    // ── What may this client see? (Settings → Client Portal) ──────
    // Contract clients don't get the visit length — duration or the arrive/depart pair it can
    // be worked out from — unless the office has switched it on.
    $showVisitLength = true;
    try {
        require_once APP_ROOT . '/Modules/Jobs/Services/ClientVisibilityService.php';
        $showVisitLength = (new ClientVisibilityService(getDB()))->forVisit((int)$visitId)['length'];
    } catch (Throwable $e) {
        error_log('completion email: visibility check failed: ' . $e->getMessage());
    }

    // ── Format GPS timestamps ─────────────────────────────────────
    $arrivalTime   = '';
    $departureTime = '';
    if ($showVisitLength && !empty($visit['started_at'])) {
        $arrivalTime = date('g:ia', strtotime($visit['started_at']));
    }
    if ($showVisitLength && !empty($visit['completed_at'])) {
        $departureTime = date('g:ia', strtotime($visit['completed_at']));
    }

    // Duration
    $durationStr = '';
    if ($showVisitLength && !empty($visit['actual_duration_minutes']) && $visit['actual_duration_minutes'] > 0) {
        $mins = (int)$visit['actual_duration_minutes'];
        $durationStr = $mins >= 60
            ? floor($mins / 60) . 'h ' . ($mins % 60) . 'm'
            : $mins . 'min';
    }

    // ── Build portal URL ──────────────────────────────────────────
    $portalUrl  = '';
    $siteUrl    = defined('SITE_URL') ? rtrim(SITE_URL, '/') : _idSiteUrl();
    if (!empty($visit['access_token'])) {
        $portalUrl = $siteUrl . '/customer/pow.php?token=' . urlencode($visit['access_token']) . '&visit_id=' . $visitId;
    }

    // ── Build bundle progress dots ────────────────────────────────
    $totalApps    = count($allVisits);
    $completedApp = (int)($visit['bundle_applications_used'] ?? 0); // will be incremented AFTER this call
    $progressDots = '';
    for ($i = 0; $i < $totalApps; $i++) {
        $progressDots .= $i < $completedApp ? '●' : '○';
    }
    // Next application
    $nextAppLabel = '';
    foreach ($allVisits as $av) {
        if ($av['status'] === 'scheduled') {
            $nextAppLabel = date('F', strtotime($av['scheduled_date']));
            break;
        }
    }

    // ── Product icon URL ──────────────────────────────────────────
    $iconHtml = '';
    if (!empty($visit['icon_base_path'])) {
        $isSold    = !empty($visit['product_is_sold']);
        $iconFile  = $isSold ? 'icon-full.png' : 'icon-grey.png';
        $iconPath  = rtrim($visit['icon_base_path'], '/') . '/' . $iconFile;
        $iconUrl   = $siteUrl . '/' . ltrim($iconPath, '/');
        $iconHtml  = '<img src="' . htmlspecialchars($iconUrl) . '" alt="" style="width:64px;height:64px;object-fit:contain;" onerror="this.style.display=\'none\'">';
    }

    // ── Build photos HTML ─────────────────────────────────────────
    $photosHtml = '';
    if (!empty($photos)) {
        $photosHtml = '<tr><td colspan="2" style="padding:16px 0 8px;"><strong style="color:#1A5F4A;">Photos</strong></td></tr>
        <tr><td colspan="2" style="padding-bottom:16px;">
          <div style="display:flex;gap:8px;flex-wrap:wrap;">';
        foreach ($photos as $photo) {
            $photoUrl = $siteUrl . uploadsUrl('photos') . '/' . rawurlencode($photo['filename']);
            $photosHtml .= '<img src="' . htmlspecialchars($photoUrl) . '" alt="' . htmlspecialchars($photo['photo_type']) . '" style="width:120px;height:90px;object-fit:cover;border-radius:6px;" onerror="this.style.display=\'none\'">';
        }
        $photosHtml .= '</div></td></tr>';
    }

    // ── Build materials HTML ──────────────────────────────────────
    $materialsHtml = '';
    if (!empty($materials)) {
        $materialsHtml = '<tr><td colspan="2" style="padding:16px 0 8px;"><strong style="color:#1A5F4A;">What We Applied</strong></td></tr>';
        foreach ($materials as $mat) {
            $materialsHtml .= '<tr>
              <td style="padding:4px 0;color:#555;">' . htmlspecialchars($mat['product_name'] ?? '') . '</td>
              <td style="padding:4px 0;text-align:right;color:#333;"><strong>'
                . htmlspecialchars($mat['qty'] . ' ' . ($mat['unit'] ?? 'bags'))
                . '</strong>'
                . (!empty($mat['area_sqft']) ? '<br><small style="color:#888;">' . number_format($mat['area_sqft']) . ' sq ft</small>' : '')
              . '</td>
            </tr>';
        }
    } elseif (!empty($visit['product_name'])) {
        $materialsHtml = '<tr><td colspan="2" style="padding:16px 0 8px;"><strong style="color:#1A5F4A;">What We Applied</strong></td></tr>
        <tr><td style="padding:4px 0;color:#555;">' . htmlspecialchars($visit['product_name']) . '</td><td></td></tr>';
    }

    // ── Progress section ──────────────────────────────────────────
    $progressHtml = '';
    if ($totalApps > 1) {
        $progressHtml = '<tr><td colspan="2" style="padding:16px 0 0;">
          <div style="background:#f0f7f4;border-radius:8px;padding:12px 16px;">
            <div style="font-size:11px;text-transform:uppercase;letter-spacing:0.5px;color:#666;margin-bottom:4px;">Your Program</div>
            <div style="font-size:22px;letter-spacing:4px;color:#2D8659;">' . $progressDots . '</div>
            <div style="font-size:13px;color:#555;margin-top:4px;">Application ' . $completedApp . ' of ' . $totalApps . ' complete'
                . ($nextAppLabel ? ' · Next: ' . $nextAppLabel : '') . '</div>
          </div>
        </td></tr>';
    }

    // ── GPS / time section ────────────────────────────────────────
    $gpsHtml = '';
    if ($arrivalTime || $departureTime) {
        $gpsHtml = '<tr><td colspan="2" style="padding:16px 0 8px;"><strong style="color:#1A5F4A;">We Were There ✓</strong></td></tr>
        <tr><td colspan="2" style="padding:4px 0;color:#555;font-size:13px;">';
        if ($arrivalTime)   $gpsHtml .= 'Arrived <strong>' . $arrivalTime . '</strong>';
        if ($arrivalTime && $departureTime) $gpsHtml .= ' &middot; ';
        if ($departureTime) $gpsHtml .= 'Departed <strong>' . $departureTime . '</strong>';
        if ($durationStr)   $gpsHtml .= ' <span style="color:#888;">(' . $durationStr . ')</span>';
        if (!empty($visit['property_address'])) {
            $gpsHtml .= '<br>' . htmlspecialchars($visit['property_address'] . ', ' . ($visit['property_city'] ?? ''));
        }
        $gpsHtml .= '</td></tr>';
    }

    // ── Ensure EmailWrapper is available ──────────────────────────
    if (!class_exists('EmailWrapper')) {
        $wrapperPath = __DIR__ . '/EmailWrapper.php';
        if (is_file($wrapperPath)) require_once $wrapperPath;
    }
    $companyInfo = class_exists('EmailWrapper') ? EmailWrapper::getCompanyInfo() : _idCompanyInfo();

    // ── Visit summary card (replaces old custom dark header) ─────
    $visitDate    = date('l, F j, Y');
    $propertyLine = trim(($visit['property_address'] ?? '') . ($visit['property_city'] ? ', ' . $visit['property_city'] : ''));
    $iconInCard   = $iconHtml ? '<div style="margin-bottom:10px;">' . $iconHtml . '</div>' : '';

    $summaryCard = '<table width="100%" cellpadding="0" cellspacing="0" style="margin-bottom:20px;">
      <tr><td style="background:#E8F3F0;border-left:4px solid #2D8659;border-radius:4px;padding:14px 18px;">
        ' . $iconInCard . '
        <p style="margin:0;font-size:16px;font-weight:700;color:#1A5F4A;font-family:\'Helvetica Neue\',Arial,sans-serif;">' . htmlspecialchars($visitLabel) . '</p>
        <p style="margin:4px 0 0;font-size:13px;color:#555;font-family:\'Helvetica Neue\',Arial,sans-serif;">'
          . $visitDate
          . ($propertyLine ? ' &middot; ' . htmlspecialchars($propertyLine) : '')
        . '</p>
      </td></tr>
    </table>';

    // ── Compose body content (materials, photos, GPS, progress) ──
    $greeting = '<p style="margin:0 0 8px;color:#555;font-family:\'Helvetica Neue\',Arial,sans-serif;">Hi ' . htmlspecialchars($visit['contact_first']) . ',</p>'
              . '<p style="margin:0 0 20px;color:#555;font-family:\'Helvetica Neue\',Arial,sans-serif;">Our crew finished today\'s application. Here\'s what was done, and the photos they took before they left.</p>';

    $detailTable = '<table width="100%" cellpadding="0" cellspacing="0" style="border-top:1px solid #eee;">'
        . $materialsHtml
        . $photosHtml
        . $gpsHtml
        . $progressHtml
        . '</table>';

    $customBody = $summaryCard . $greeting . $detailTable;

    // ── Wrap in EmailWrapper (consistent branded shell) ───────────
    $htmlBody = class_exists('EmailWrapper')
        ? EmailWrapper::wrap($customBody, 'See the photos', $portalUrl ?: _idSiteUrl(), $companyInfo)
        : $customBody; // fallback: bare content (should never happen in production)

    // ── Send email ────────────────────────────────────────────────
    $emailResult = sendEmail(
        $visit['contact_email'],
        'Your ' . $visitLabel . ' is done',
        $htmlBody
    );

    // ── Send SMS (no URL, 160 chars) ──────────────────────────────
    $smsResult = ['success' => false];
    if (!empty($visit['contact_phone'])) {
        $smsName  = _idFromName();
        $smsPhone = _idPhone();
        $smsMsg = $smsName . ': Your ' . ($visit['plan_title'] ?: 'fertilizer application') . ' is done! Check your email for photos and details.' . ($smsPhone !== '' ? ' Questions? ' . $smsPhone : '');
        if (strlen($smsMsg) > 160) {
            $smsMsg = $smsName . ': Lawn application complete! Check your email for the report.' . ($smsPhone !== '' ? ' ' . $smsPhone : '');
        }
        $smsResult = sendSms($visit['contact_phone'], $smsMsg);
    }

    // ── Mark notification sent ────────────────────────────────────
    if ($emailResult['success'] || $smsResult['success']) {
        $db->prepare("UPDATE job_visits SET notification_sent_at = NOW() WHERE id = ?")
           ->execute([$visitId]);
    }

    return $emailResult['success'];
}

/**
 * Send a job-completion notification for a non-fertilizer (general) service visit.
 *
 * Fires for every non-prepaid-bundle visit marked complete.
 * Fertilizer (prepaid-bundle) completions are handled by sendFertilizerCompletionNotification().
 *
 * @param int $visitId
 * @return bool True if the email was sent successfully
 */
if (!function_exists('sendJobCompleteNotification')) {
    function sendJobCompleteNotification(int $visitId): bool
    {
        $db = getDB();

        // Load visit + plan + property + contact in one query
        $stmt = $db->prepare("
            SELECT jv.id, jv.plan_id, jv.customer_token, jv.notification_sent_at,
                   jv.completed_at, jv.scheduled_date,
                   jp.service_type, jp.title AS plan_title, jp.is_prepaid_bundle,
                   p.address AS property_address, p.city AS property_city,
                   c.email    AS contact_email,
                   c.first_name AS contact_first,
                   c.last_name  AS contact_last
            FROM job_visits jv
            JOIN job_plans jp ON jv.plan_id = jp.id
            LEFT JOIN properties p  ON jp.property_id = p.id
            LEFT JOIN contacts   c  ON p.site_contact_id = c.id
            WHERE jv.id = ?
            LIMIT 1
        ");
        $stmt->execute([$visitId]);
        $visit = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$visit) return false;

        // Guard: only for non-prepaid-bundle plans (fertilizer handles those)
        if (!empty($visit['is_prepaid_bundle'])) return false;

        // Guard: already sent
        if (!empty($visit['notification_sent_at'])) return false;

        // Guard: no contact email — no-op, not an error
        if (empty($visit['contact_email'])) return false;

        // Ensure EmailWrapper is available
        if (!class_exists('EmailWrapper')) {
            $wrapperPath = __DIR__ . '/EmailWrapper.php';
            if (is_file($wrapperPath)) require_once $wrapperPath;
        }

        // Build display values
        $completedAt     = !empty($visit['completed_at']) ? $visit['completed_at'] : ($visit['scheduled_date'] ?? 'now');
        $jobDate         = date('F j, Y', strtotime($completedAt));
        $serviceType     = $visit['service_type'] ?: ($visit['plan_title'] ?: 'Service');
        $propertyAddress = trim(($visit['property_address'] ?? '') . ($visit['property_city'] ? ', ' . $visit['property_city'] : ''));

        $companyInfo = class_exists('EmailWrapper') ? EmailWrapper::getCompanyInfo() : _idCompanyInfo();

        $tplVars = [
            '{{customer_first_name}}' => $visit['contact_first'] ?: 'there',
            '{{customer_name}}'       => trim(($visit['contact_first'] ?? '') . ' ' . ($visit['contact_last'] ?? '')) ?: 'Valued Customer',
            '{{service_type}}'        => $serviceType,
            '{{job_date}}'            => $jobDate,
            '{{property_address}}'    => $propertyAddress ?: 'your property',
            '{{company_name}}'        => $companyInfo['company_name'],
            '{{company_phone}}'       => $companyInfo['company_phone'],
        ];

        $tpl = loadEmailTemplate('job_complete', $tplVars);

        // Build portal URL
        $siteUrl    = defined('SITE_URL') ? rtrim(SITE_URL, '/') : _idSiteUrl();
        $portalUrl  = !empty($visit['customer_token'])
            ? $siteUrl . '/customer/pow.php?token=' . urlencode($visit['customer_token'])
            : $siteUrl;

        $emailBody = class_exists('EmailWrapper')
            ? EmailWrapper::wrap($tpl['body_html'], 'See the photos', $portalUrl, $companyInfo)
            : $tpl['body_html'];

        $result = sendEmail($visit['contact_email'], $tpl['subject'], $emailBody);

        // Mark notification sent
        if ($result['success']) {
            $db->prepare("UPDATE job_visits SET notification_sent_at = NOW() WHERE id = ?")
               ->execute([$visitId]);
        }

        return $result['success'];
    }
}

/**
 * Test email configuration — sends a test email.
 */
function testEmailConfig(string $testEmail): array
{
    $subject = _idFromName() . " CRM Email Test";
    $body = "
        <html>
        <body style='font-family: Arial, sans-serif;'>
            <h2>Email Configuration Test</h2>
            <p>If you received this email, the email system is working correctly.</p>
            <p><strong>Method:</strong> " . (_loadPhpMailer() ? 'PHPMailer SMTP' : 'Native mail()') . "</p>
            <p><strong>Timestamp:</strong> " . date('Y-m-d H:i:s') . "</p>
            <p><strong>Server:</strong> " . gethostname() . "</p>
        </body>
        </html>
    ";

    $result = sendEmail($testEmail, $subject, $body);

    return [
        'success'   => $result['success'],
        'method'    => $result['method'],
        'timestamp' => date('Y-m-d H:i:s'),
        'recipient' => $testEmail,
        'message'   => $result['success'] ? 'Test email sent successfully' : ('Test email failed: ' . ($result['error'] ?? 'unknown')),
    ];
}

/**
 * Test SMS gateway to a specific carrier.
 */
function testSmsGateway(string $phoneNumber, string $carrierName = 'all'): array
{
    $message = "Test SMS from " . _idFromName() . " at " . date('H:i:s');

    if ($carrierName !== 'all' && isset(CANADIAN_SMS_GATEWAYS[$carrierName])) {
        $cleanPhone = preg_replace('/\D/', '', $phoneNumber);
        if (strlen($cleanPhone) === 11 && $cleanPhone[0] === '1') {
            $cleanPhone = substr($cleanPhone, 1);
        }

        $domain = CANADIAN_SMS_GATEWAYS[$carrierName];
        $smsRecipient = $cleanPhone . '@' . $domain;

        $result = mail($smsRecipient, "Test", $message, "From: " . _idFromName() . " <" . _idFromEmail() . ">\r\n");

        return [
            'success' => $result,
            'carrier' => $carrierName,
            'recipient' => $smsRecipient,
            'message' => $result ? "Test sent successfully" : "Test failed",
        ];
    }

    return sendSms($phoneNumber, $message);
}


// ═══════════════════════════════════════════════════════════════════════
// EMAIL TEMPLATE SYSTEM
// ═══════════════════════════════════════════════════════════════════════

/**
 * Load an email template from the database, substitute {{placeholders}},
 * and return the subject + rendered HTML body ready to pass to sendEmail().
 *
 * Falls back to hardcoded defaults if the DB lookup fails — sending must
 * never break because of a missing template.
 *
 * @param string $key   Template key: 'quote_sent', 'invoice_sent', 'receipt_sent', 'job_complete'
 * @param array  $vars  Placeholder map, e.g. ['{{customer_first_name}}' => 'Alex', ...]
 * @return array        ['subject' => string, 'body_html' => string]
 */
if (!function_exists('loadEmailTemplate')) {
    function loadEmailTemplate(string $key, array $vars): array
    {
        // Ensure EmailWrapper is available
        if (!class_exists('EmailWrapper')) {
            $wrapperPath = __DIR__ . '/EmailWrapper.php';
            if (is_file($wrapperPath)) {
                require_once $wrapperPath;
            }
        }

        // Default text (used if DB is unreachable or the row doesn't exist yet).
        // One copy for the fallback, the Settings UI and the seed: EmailTemplateDefaults.php.
        require_once __DIR__ . '/EmailTemplateDefaults.php';
        $fallbacks = emailTemplateDefaults();

        $subject  = $fallbacks[$key]['subject'] ?? 'Message from ' . _idFromName();
        $bodyText = $fallbacks[$key]['body']    ?? 'A message from ' . _idFromName() . '.';

        // Attempt DB lookup
        try {
            $db   = getDB();
            $stmt = $db->prepare(
                "SELECT subject, body_text FROM email_templates WHERE template_key = ? AND is_active = 1 LIMIT 1"
            );
            $stmt->execute([$key]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                $subject  = $row['subject'];
                $bodyText = $row['body_text'];
            }
        } catch (Throwable $e) {
            // DB error — use fallback silently
        }

        // Substitute {{placeholders}} in both subject and body
        $subject  = str_replace(array_keys($vars), array_values($vars), $subject);
        $bodyText = str_replace(array_keys($vars), array_values($vars), $bodyText);

        // Convert plain text to HTML paragraphs
        $bodyHtml = class_exists('EmailWrapper')
            ? EmailWrapper::textToHtml($bodyText)
            : '<p>' . nl2br(htmlspecialchars($bodyText, ENT_QUOTES, 'UTF-8')) . '</p>';

        return [
            'subject'   => $subject,
            'body_html' => $bodyHtml,
        ];
    }
}


// ═══════════════════════════════════════════════════════════════════════
// BACKWARD COMPATIBILITY ALIASES
// ═══════════════════════════════════════════════════════════════════════

if (!function_exists('sendCrmEmail')) {
    /**
     * Backward-compatible alias for sendEmail().
     * Returns bool to match the original signature.
     */
    function sendCrmEmail(
        string $to,
        string $subject,
        string $htmlBody,
        ?string $attachmentPath = null,
        string $from = ''
    ): bool {
        $result = sendEmail($to, $subject, $htmlBody, $attachmentPath, $from);
        return $result['success'];
    }
}

if (!function_exists('sendEmailViaSMTP')) {
    /**
     * Backward-compatible alias for sendEmail().
     * Returns bool to match the original signature.
     */
    function sendEmailViaSMTP(
        string $to,
        string $subject,
        string $htmlBody,
        ?string $attachmentPath = null,
        string $from = ''
    ): bool {
        $result = sendEmail($to, $subject, $htmlBody, $attachmentPath, $from);
        return $result['success'];
    }
}

if (!function_exists('sendSmsViaMail')) {
    /**
     * Backward-compatible alias for sendSms().
     * Returns the same array shape as the original sms_gateway.php.
     */
    function sendSmsViaMail(
        string $phoneNumber,
        string $message,
        string $senderName = ''
    ): array {
        $result = sendSms($phoneNumber, $message, $senderName);

        // Map to original return shape
        return [
            'success' => $result['success'],
            'attempts' => $result['attempts'],
            'delivered_carriers' => $result['carrier'] ? [$result['carrier']] : [],
            'errors' => $result['errors'],
        ];
    }
}


// ═══════════════════════════════════════════════════════════════════════
// INTERNAL: PHPMailer SMTP
// ═══════════════════════════════════════════════════════════════════════

/**
 * Load PHPMailer vendor files.
 * @return bool True if PHPMailer is available
 */
function _loadPhpMailer(): bool
{
    static $loaded = null;

    if ($loaded !== null) {
        return $loaded;
    }

    // Already loaded (e.g. by Composer's autoloader) — never require a second copy.
    if (class_exists(\PHPMailer\PHPMailer\PHPMailer::class, false)) {
        $loaded = true;
        return true;
    }

    $possibleBases = [
        // Composer-managed copy first, so `composer audit` covers the PHPMailer actually in use
        // (security audit 2026-10-12, dependencies). The older hand-copied folders stay as fallbacks.
        PUBLIC_ROOT . '/vendor/phpmailer/phpmailer/src',
        PUBLIC_ROOT . '/crm/vendor/phpmailer/src',
        PUBLIC_ROOT . '/vendor/phpmailer/src',
        ($_SERVER['DOCUMENT_ROOT'] ?? '') . '/vendor/phpmailer/src',
        dirname($_SERVER['DOCUMENT_ROOT'] ?? '') . '/vendor/phpmailer/src',
    ];

    foreach ($possibleBases as $base) {
        if (file_exists($base . '/PHPMailer.php')) {
            require_once $base . '/Exception.php';
            require_once $base . '/PHPMailer.php';
            require_once $base . '/SMTP.php';
            $loaded = true;
            return true;
        }
    }

    $loaded = false;
    return false;
}

/**
 * Create a pre-configured PHPMailer instance.
 *
 * @return \PHPMailer\PHPMailer\PHPMailer|null
 */
function _createMailer(): ?\PHPMailer\PHPMailer\PHPMailer
{
    if (!_loadPhpMailer()) {
        return null;
    }

    $smtpHost = defined('SMTP_HOST') ? SMTP_HOST : null;
    $smtpPort = defined('SMTP_PORT') ? (int)SMTP_PORT : null;
    $smtpUser = defined('SMTP_USER') ? SMTP_USER : null;
    $smtpPass = defined('SMTP_PASS') ? SMTP_PASS : null;

    if (!$smtpHost || !$smtpUser || !$smtpPass) {
        return null;
    }

    try {
        $mail = new \PHPMailer\PHPMailer\PHPMailer(true);
        $mail->isSMTP();
        $mail->Host       = (string)$smtpHost;
        $mail->Port       = $smtpPort ?: 465;
        $mail->SMTPAuth   = true;
        $mail->Username   = (string)$smtpUser;
        $mail->Password   = (string)$smtpPass;
        $mail->SMTPSecure = ($mail->Port === 465)
            ? \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_SMTPS
            : \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
        $mail->CharSet    = 'UTF-8';
        $mail->Encoding   = '8bit';
        $mail->XMailer    = _idFromName() . ' CRM';
        // PHPMailer waits 300 seconds by default: a stuck mail server froze the sign-up request for five minutes.
        $mail->Timeout    = 6;   // per socket operation, not a total: _smtpSend() watches the total

        $mail->setFrom(_idFromEmail(), _idFromName());
        $mail->addReplyTo(_idReplyTo(), _idFromName());

        return $mail;
    } catch (\Throwable $e) {
        error_log("_createMailer error: " . $e->getMessage());
        return null;
    }
}

/** True when an element's own attributes hide it from a reader (display:none, hidden, aria-hidden, zero size or opacity). */
function _htmlElementHidden(\DOMElement $el): bool
{
    if ($el->hasAttribute('hidden') || strtolower($el->getAttribute('aria-hidden')) === 'true') return true;
    $style = strtolower((string)preg_replace('/\s+/', '', $el->getAttribute('style')));
    return (bool)preg_match('/display:none|visibility:hidden|opacity:0(?![.\d])|max-height:0(?![.\d])|font-size:0(?![.\d])/', $style);
}

/**
 * Readable plain text from an HTML email: block ends become line breaks; tags, style/script/head and visually hidden
 * elements are dropped. One deliberate preheader survives: the FIRST hidden element when no visible text came
 * before it (it is the preview line the HTML mail itself shows in an inbox list).
 */
function _plainTextOf(string $html): string
{
    if (!class_exists('DOMDocument')) {
        $t = preg_replace('#<(style|script|head)\b[^>]*>.*?</\1>#is', '', $html);
        // no DOM extension: drop hidden elements (no preheader is kept; the HTML part still shows it)
        $t = preg_replace('#<(\w+)\b[^>]*(?:display\s*:\s*none|visibility\s*:\s*hidden|aria-hidden\s*=\s*["\']true["\']|\shidden\b)[^>]*>.*?</\1>#is', '', (string)$t);
        $t = preg_replace('#<\s*br\s*/?>|</(p|div|tr|h[1-6]|li)>#i', "\n", (string)$t);
        $text = html_entity_decode(strip_tags((string)$t), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    } else {
        $doc = new \DOMDocument();
        $prev = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="UTF-8">' . $html);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        $state = ['seen' => false, 'preheader' => false];
        $text = _plainTextWalk($doc->documentElement, $state);
    }
    $text = preg_replace("/[ \t\xC2\xA0]+/", ' ', (string)$text);
    $text = preg_replace("/ *\n */", "\n", (string)$text);
    return trim((string)preg_replace("/\n{3,}/", "\n\n", (string)$text));
}

function _plainTextWalk(?\DOMNode $node, array &$state): string
{
    if ($node === null) return '';
    $out = '';
    foreach ($node->childNodes as $c) {
        if ($c instanceof \DOMText) {
            $out .= $c->nodeValue;
            if (trim((string)$c->nodeValue) !== '') $state['seen'] = true;
        } elseif ($c instanceof \DOMElement) {
            $tag = strtolower($c->nodeName);
            if (in_array($tag, ['style', 'script', 'head', 'title'], true)) continue;
            if (_htmlElementHidden($c)) {
                if ($state['seen'] || $state['preheader']) continue;
                $inner = trim(_plainTextWalk($c, $state));
                if ($inner === '') continue;   // a hidden spacer or pixel is not the preheader
                $state['preheader'] = true;    // the deliberate preview line
                $out .= $inner . "\n\n";
                continue;
            }
            $inner = _plainTextWalk($c, $state);
            $out .= in_array($tag, ['p', 'div', 'tr', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'li', 'table', 'br'], true) ? $inner . "\n" : $inner;
        }
    }
    return $out;
}

/** True when a PHPMailer error means the connection or login failed before any message was accepted: a safe time for one fast retry. */
function _smtpConnectFailed(string $message): bool
{
    return stripos($message, 'SMTP connect() failed') !== false
        || stripos($message, 'Could not connect to SMTP host') !== false;   // not 'timed out': that can come after DATA was accepted
}

/**
 * True when the mail server certainly did NOT accept the message (connect, TLS, login, sender or recipient refused,
 * ; "data not accepted" and "recipients failed" are NOT listed: PHPMailer says both after DATA too, e.g. one Cc refused
 * while the rest were queued), so the native mail() fallback cannot send a second copy. Anything else (a timeout or dropped
 * connection after DATA, an unknown error) may have been accepted: report "not confirmed" and do not resend.
 */
function _smtpNotAccepted(string $message): bool
{
    return _smtpConnectFailed($message)
        || stripos($message, 'Could not authenticate') !== false
        || stripos($message, 'SMTP Error: The following from address failed') !== false
        || stripos($message, 'Invalid address') !== false
        || stripos($message, 'You must provide at least one recipient') !== false
        || stripos($message, 'Extension missing') !== false;
}

/** May the native mail() fallback run? Yes when PHPMailer never started sending, or the server certainly refused. */
function _mayFallBackToMail(bool $sendBegan, string $errorMessage): bool
{
    return !$sendBegan || _smtpNotAccepted($errorMessage);
}

/**
 * Send with PHPMailer: one fast retry only when the connection itself failed (nothing was accepted yet, so no double
 * send), and only while the hand-off is inside MW_SMTP_BUDGET_SECONDS. PHPMailer's Timeout is per socket operation, so
 * the budget is enforced here between attempts and by capping the command time limit to the same value. Inside one
 * attempt only the per-operation limits apply, so the 20 s is a target, not a hard ceiling.
 */
function _smtpSend(\PHPMailer\PHPMailer\PHPMailer $mail): bool
{
    $started = microtime(true);
    $smtp = method_exists($mail, 'getSMTPInstance') ? $mail->getSMTPInstance() : null;
    if ($smtp && property_exists($smtp, 'Timelimit')) $smtp->Timelimit = (int)$mail->Timeout;
    try {
        return $mail->send();
    } catch (\PHPMailer\PHPMailer\Exception $first) {
        if (!_smtpConnectFailed($first->getMessage()) || MW_SMTP_BUDGET_SECONDS - (microtime(true) - $started) < 4) throw $first;
        error_log('PHPMailer: connect failed, retrying once - ' . $first->getMessage());
        usleep(500000);
        $left = MW_SMTP_BUDGET_SECONDS - (microtime(true) - $started);
        $mail->Timeout = (int)max(2, min(6, floor($left)));
        if ($smtp && property_exists($smtp, 'Timelimit')) $smtp->Timelimit = $mail->Timeout;
        return $mail->send();
    }
}

/** Seconds in which the whole SMTP hand-off (first try, pause, retry) must finish, so a 30 s PHP or proxy limit never kills a send half-way. */
const MW_SMTP_BUDGET_SECONDS = 20;

/**
 * Send via PHPMailer SMTP.
 *
 * @return array|null ['success' => bool, 'error' => string|null] or null if PHPMailer unavailable
 */
function _sendViaPhpMailer(
    string $to,
    string $subject,
    string $htmlBody,
    ?string $attachmentPath,
    string $fromName,
    ?string $replyTo = null
): ?array {
    $mail = _createMailer();
    if (!$mail) {
        return null; // PHPMailer not available
    }

    $sendBegan = false;
    try {
        $mail->setFrom(_idFromEmail(), _idFromName($fromName));
        if ($replyTo !== null) {
            $mail->clearReplyTos(); // _createMailer() adds office@mowology.ca by default
            $mail->addReplyTo($replyTo);
        }
        $mail->addAddress($to);
        $mail->Subject = $subject;
        $mail->isHTML(true);
        $mail->Body = $htmlBody;
        // A plain-text part beside the HTML: mail with HTML only is a common junk-filter signal (2026-11-30).
        $mail->AltBody = _plainTextOf($htmlBody);

        if ($attachmentPath) {
            $mail->addAttachment($attachmentPath, basename($attachmentPath));
        }

        $sendBegan = true;
        $result = _smtpSend($mail);

        $handoff = isset($_SERVER['REQUEST_TIME_FLOAT']) ? max(0.0, microtime(true) - (float)$_SERVER['REQUEST_TIME_FLOAT']) : null;
        $queueRef = '';
        if ($result && method_exists($mail, 'getSMTPInstance')) {
            $smtp = $mail->getSMTPInstance();
            $queueRef = ($smtp && method_exists($smtp, 'getLastTransactionID')) ? (string)$smtp->getLastTransactionID() : '';
        }
        logEmailAttempt($to, $subject, $htmlBody, 'PHPMailer SMTP (' . ($mail->Host ?? '') . ')', $result, $handoff, $queueRef);

        if ($result) {
            error_log("PHPMailer: sent to {$to}");
        } else {
            error_log("PHPMailer: send failed — " . $mail->ErrorInfo);
        }

        return ['success' => $result, 'error' => $result ? null : $mail->ErrorInfo];

    } catch (\Throwable $e) {
        $isMailer = $e instanceof \PHPMailer\PHPMailer\Exception;
        error_log(($isMailer ? 'PHPMailer Exception: ' : 'PHPMailer unexpected error: ') . $e->getMessage());
        logEmailAttempt($to, $subject, $htmlBody, $isMailer ? 'PHPMailer SMTP (FAILED)' : 'PHPMailer (ERROR)', false);

        // The native mail() fallback only when the mail server certainly did not take the message. After DATA a
        // timeout or dropped line may still mean "queued": a second copy would be a duplicate code or invoice.
        if (!_mayFallBackToMail($sendBegan, $e->getMessage())) {
            error_log('PHPMailer: delivery not confirmed after the message was sent to the server - not resending');
            return ['success' => false, 'error' => 'Not confirmed: ' . $e->getMessage()];
        }
        error_log('Falling back to native mail() after PHPMailer error');
        if ($attachmentPath) {
            $fallbackResult = _sendEmailWithAttachment($to, $subject, $htmlBody, $attachmentPath, $fromName);
        } else {
            $fallbackResult = _sendSimpleHtmlEmail($to, $subject, $htmlBody, $fromName, $replyTo);
        }

        return [
            'success' => $fallbackResult,
            'error' => $fallbackResult ? null : ('PHPMailer failed: ' . $e->getMessage() . '; mail() fallback also failed'),
        ];
    }
}


// ═══════════════════════════════════════════════════════════════════════
// INTERNAL: Native mail() Fallback
// ═══════════════════════════════════════════════════════════════════════

/**
 * Strip CR/LF (and other control characters) from a value before it's
 * interpolated into a raw mail() header or the subject line, so a request-derived
 * string (contact name, e-signature name, etc.) can't inject extra headers
 * (e.g. an extra "Bcc:" line) into the native-mail() fallback path.
 */
function _stripHeaderInjection(string $value): string
{
    return trim(preg_replace('/[\r\n\x00-\x1F]+/', ' ', $value));
}

/**
 * Send simple HTML email via native mail().
 */
function _sendSimpleHtmlEmail(
    string $to,
    string $subject,
    string $htmlBody,
    string $fromName = '',
    ?string $replyTo = null
): bool {
    try {
        $fromEmail = _idFromEmail();
        $fromName  = _stripHeaderInjection(_idFromName($fromName));
        $subject   = _stripHeaderInjection($subject);

        $headers = "From: {$fromName} <{$fromEmail}>\r\n";
        $replyTo  = $replyTo !== null ? (filter_var(trim((string)preg_replace('/[\x00-\x1F\x7F]/', '', $replyTo)), FILTER_VALIDATE_EMAIL) ?: null) : null;
        $headers .= 'Reply-To: ' . ($replyTo ?? _idReplyTo()) . "\r\n";   // validated: no header injection (Codex 2026-10-23)
        $headers .= "MIME-Version: 1.0\r\n";
        $headers .= "Content-Type: text/html; charset=UTF-8\r\n";
        $headers .= "Content-Transfer-Encoding: 8bit\r\n";
        $headers .= "X-Mailer: " . _idFromName() . " CRM\r\n";

        $result = @mail($to, trim($subject), trim($htmlBody), $headers);

        logEmailAttempt($to, $subject, $htmlBody, $headers, $result);

        if (!$result) {
            error_log("Fallback mail(): FAILED for {$to}");
        }

        return $result;
    } catch (\Throwable $e) {
        error_log("_sendSimpleHtmlEmail error: " . $e->getMessage());
        return false;
    }
}

/**
 * Native mail() with several attachments in one multipart/mixed message.
 *
 * @param array<string, string> $files path => filename the customer sees
 */
function _sendEmailWithAttachments(string $to, string $subject, string $htmlBody, array $files, string $fromName = '', array $cc = []): bool
{
    try {
        $fromName = _stripHeaderInjection(_idFromName($fromName));
        $subject  = _stripHeaderInjection($subject);
        $boundary = '==BOUNDARY_' . md5((string)microtime(true) . $to . (string)mt_rand()) . '==';

        $body  = "This is a MIME encoded message.\r\n\r\n";
        $body .= "--{$boundary}\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: 8bit\r\n\r\n";
        $body .= $htmlBody . "\r\n\r\n";
        foreach ($files as $path => $name) {
            $content = @file_get_contents($path);
            if ($content === false) {
                error_log("_sendEmailWithAttachments: failed to read {$path}");
                continue;
            }
            $name = _stripHeaderInjection(str_replace('"', '', $name));
            $ext  = strtolower(pathinfo($name, PATHINFO_EXTENSION));
            $mime = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'pdf' => 'application/pdf', 'zip' => 'application/zip'][$ext]
                    ?? 'application/octet-stream';
            $body .= "--{$boundary}\r\nContent-Type: {$mime}; name=\"{$name}\"\r\n";
            $body .= "Content-Disposition: attachment; filename=\"{$name}\"\r\nContent-Transfer-Encoding: base64\r\n\r\n";
            $body .= chunk_split(base64_encode($content), 76, "\r\n") . "\r\n";
        }
        $body .= "--{$boundary}--\r\n";

        $headers  = "From: " . _idFromName($fromName) . " <" . _idFromEmail() . ">\r\n";
        $headers .= "Reply-To: " . _idReplyTo() . "\r\n";
        $headers .= "Return-Path: " . _idReplyTo() . "\r\n";
        $headers .= "MIME-Version: 1.0\r\n";
        $headers .= "Content-Type: multipart/mixed; boundary=\"{$boundary}\"\r\n";
        $headers .= "X-Mailer: " . _idFromName() . " CRM\r\n";
        $headers .= _ccHeaderLine($cc);

        $ok = mail($to, trim($subject), $body, $headers);
        if (!$ok) {
            error_log("Fallback mail() with attachments: FAILED for {$to}");
        }
        return $ok;
    } catch (\Throwable $e) {
        error_log('_sendEmailWithAttachments error: ' . $e->getMessage());
        return false;
    }
}

/** "Cc: a, b\r\n" for the native mail() fallback, or '' when there is nobody to copy. */
function _ccHeaderLine(array $cc): string
{
    $cc = array_map('_stripHeaderInjection', $cc);
    $cc = array_values(array_filter($cc, static fn($a) => filter_var($a, FILTER_VALIDATE_EMAIL)));
    return $cc ? 'Cc: ' . implode(', ', $cc) . "\r\n" : '';
}

/**
 * Send email with MIME attachment via native mail().
 */
function _sendEmailWithAttachment(
    string $to,
    string $subject,
    string $htmlBody,
    string $attachmentPath,
    string $fromName = ''
): bool {
    try {
        $fromName = _stripHeaderInjection(_idFromName($fromName));
        $subject  = _stripHeaderInjection($subject);
        $filename = basename($attachmentPath);

        $fileContent = file_get_contents($attachmentPath);
        if ($fileContent === false) {
            error_log("_sendEmailWithAttachment: failed to read {$attachmentPath}");
            return false;
        }

        $encodedFile = chunk_split(base64_encode($fileContent), 76, "\r\n");
        $boundary = '==BOUNDARY_' . md5((string)time() . $to . (string)rand()) . '==';

        $body = "This is a MIME encoded message.\r\n\r\n";
        $body .= "--{$boundary}\r\n";
        $body .= "Content-Type: text/html; charset=UTF-8\r\n";
        $body .= "Content-Transfer-Encoding: 8bit\r\n\r\n";
        $body .= $htmlBody . "\r\n\r\n";

        // Derive the attachment MIME type from the extension. Previously hardcoded
        // application/pdf, which mislabeled non-PDF attachments (e.g. ZIP receipt bundles)
        // so some clients refused to open them. PHPMailer auto-detects; this fallback must too.
        $attExt  = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        $attMime = $attExt === 'zip' ? 'application/zip'
                 : ($attExt === 'pdf' ? 'application/pdf' : 'application/octet-stream');

        $body .= "--{$boundary}\r\n";
        $body .= "Content-Type: {$attMime}; name=\"{$filename}\"\r\n";
        $body .= "Content-Disposition: attachment; filename=\"{$filename}\"\r\n";
        $body .= "Content-Transfer-Encoding: base64\r\n\r\n";
        $body .= $encodedFile . "\r\n";
        $body .= "--{$boundary}--\r\n";

        $headers = "From: " . _idFromName($fromName) . " <" . _idFromEmail() . ">\r\n";
        $headers .= "Reply-To: " . _idReplyTo() . "\r\n";
        $headers .= "Return-Path: " . _idReplyTo() . "\r\n";
        $headers .= "MIME-Version: 1.0\r\n";
        $headers .= "Content-Type: multipart/mixed; boundary=\"{$boundary}\"\r\n";
        $headers .= "X-Mailer: " . _idFromName() . " CRM\r\n";

        $result = mail($to, trim($subject), $body, $headers);

        if (!$result) {
            error_log("Fallback mail() with attachment: FAILED for {$to}");
        }

        return $result;
    } catch (\Throwable $e) {
        error_log("_sendEmailWithAttachment error: " . $e->getMessage());
        return false;
    }
}
