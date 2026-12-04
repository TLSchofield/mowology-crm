<?php
declare(strict_types=1);

/**
 * InvoiceWording — the default words on a business's invoice, and the hints that help an owner raise the bar.
 * Plan and copy: docs/reviews/polish-invoice-default-wording-2026-11-30.md (Tim approved the wording 2026-11-30).
 *
 * Four fields, all stored in business_settings so the owner sees real text and can change it:
 *   invoice_message_header, invoice_payment_instructions, invoice_terms_text, invoice_footer_text
 * defaults() and hints() are pure. fillEmpty() writes a default ONLY into a field that is empty, so an owner's own
 * words, and Mowology's, are never overwritten.
 * Rules baked in: plain calm Canadian English, no exclamation marks, no card payment (Ittai takes none), no late fee
 * or interest, no financial or tax advice, no URLs, no crew names.
 * No namespace / no autoloader in production: require_once and call statically.
 */
final class InvoiceWording
{
    public const FIELDS = ['invoice_message_header', 'invoice_payment_instructions', 'invoice_terms_text', 'invoice_footer_text'];

    public static function validEmail(string $v): bool
    {
        $v = trim($v);
        return $v !== '' && strlen($v) <= 255 && filter_var($v, FILTER_VALIDATE_EMAIL) !== false;
    }

    /**
     * @param array<string,mixed> $b company_phone, company_email, etransfer_email (any may be missing or empty)
     * @return array<string,string> the four fields
     */
    public static function defaults(array $b): array
    {
        $phone = trim((string)($b['company_phone'] ?? ''));
        $email = trim((string)($b['company_email'] ?? ''));
        $etransfer = trim((string)($b['etransfer_email'] ?? ''));

        if (self::validEmail($etransfer)) {
            $pay = "Pay by Interac e-Transfer to $etransfer. Put the invoice number in the message.";
        } elseif ($phone !== '') {
            $pay = "Call $phone and we will arrange payment.";
        } else {
            $pay = 'Reply to the email this came with and we will arrange payment.';
        }

        if ($phone !== '' && $email !== '') {
            $foot = "Questions about this invoice? Call $phone or email $email.";
        } elseif ($phone !== '') {
            $foot = "Questions about this invoice? Call $phone.";
        } elseif ($email !== '') {
            $foot = "Questions about this invoice? Email $email.";
        } else {
            $foot = 'Questions about this invoice? Reply to the email it came with.';
        }

        return [
            'invoice_message_header' => 'Your invoice is below. Thank you for your business.',
            'invoice_payment_instructions' => $pay,
            'invoice_terms_text' => "Payment is due on the date shown. If that date won't work, tell us before it passes.",
            'invoice_footer_text' => $foot,
        ];
    }

    /**
     * Hints for one field as the owner edits it. Short, plain, about the customer's benefit.
     * @param array<string,mixed> $ctx company_phone, company_email, charges_gst (bool), gst_registration
     * @return list<string>
     */
    public static function hints(string $field, string $text, array $ctx = []): array
    {
        $t = trim($text);
        $out = [];
        if ($field === 'invoice_payment_instructions'
            && ($t === '' || !preg_match('/e-?transfer|cheque|check|cash|call|reply|pay by|payable/i', $t))) {
            $out[] = 'Tell customers how to pay. It saves them a call.';
        }
        if ($field === 'invoice_footer_text' || $field === 'invoice_payment_instructions') {
            $reach = trim((string)($ctx['company_phone'] ?? '')) !== '' || trim((string)($ctx['company_email'] ?? '')) !== ''
                || preg_match('/\d{3}|@/', $t);
            if (!$reach) { $out[] = 'Add a phone number or email so customers can reach you.'; }
        }
        if ($t !== '' && str_word_count($t) > 60) {
            $out[] = 'Keep this short. Customers look for the amount and due date first.';
        }
        if ($t !== '') {
            $shouting = preg_match('/\b[A-Z]{4,}\b/', $t) === 1;
            if (strpos($t, '!') !== false || $shouting) { $out[] = 'Plain wording reads as more professional.'; }
        }
        if ($field === 'gst_registration' && $t === '' && !empty($ctx['charges_gst'])) {
            $out[] = 'Add your GST number. Business customers need it to claim GST back.';
        }
        return $out;
    }

    /**
     * Writes each default into its field only where the field is empty.
     * @return list<string> the field names written
     */
    public static function fillEmpty(PDO $db): array
    {
        try {
            $row = $db->query('SELECT * FROM business_settings ORDER BY id LIMIT 1')->fetch(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            return [];
        }
        if (!$row || !isset($row['id'])) { return []; }
        // The owner's confirmed address lives in ops_settings (BusinessIdentity's store). Unset = no e-Transfer line.
        try {
            $st = $db->prepare("SELECT setting_value FROM ops_settings WHERE setting_key = 'etransfer_email'");
            $st->execute();
            $row['etransfer_email'] = trim((string)$st->fetchColumn());
        } catch (Throwable $e) {
            $row['etransfer_email'] = '';
        }
        $written = [];
        foreach (self::defaults($row) as $field => $text) {
            if (!array_key_exists($field, $row) || trim((string)$row[$field]) !== '') { continue; }
            try {
                $db->prepare("UPDATE business_settings SET $field = ? WHERE id = ?")->execute([$text, $row['id']]);
                $written[] = $field;
            } catch (Throwable $e) {
                // a column this business does not have yet: leave it
            }
        }
        return $written;
    }
}
