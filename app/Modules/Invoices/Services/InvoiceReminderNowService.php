<?php
declare(strict_types=1);

require_once __DIR__ . '/ReminderGate.php';
require_once __DIR__ . '/InvoiceReminderRules.php';
require_once __DIR__ . '/PayerTone.php';

/**
 * InvoiceReminderNowService — "send this invoice's payment reminder now", for the phone (2026-11-29).
 *
 * The desktop has no manual reminder: reminders come only from the cron (Marketing/Cron/invoice_reminders.php). This uses
 * the SAME primitives the cron uses so the rules cannot drift — resolveReminderRecipients(), ReminderGate::decide(),
 * InvoiceReminderRules::needsPdf() + InvoicePdfGate (an accounts-payable inbox gets the PDF or nothing), PayerTone wording,
 * PaymentOnTheWay — and differs from it only where stated in docs/plans/money-actions-server-2026-11-29.md:
 *   - one email per invoice (not batched per payer);
 *   - the owner's tap overrides TIMING holds only (before_grace, deposit_candidate, recent_payment, statement_stale), and
 *     only with confirm_hold; never the hard ones (not payable, nobody to mail, only AP inboxes, a payment on the way);
 *   - rate limit with no new table: 24 h per invoice on invoices.last_reminder_sent_at (cron and phone both set it, so the
 *     cron's own cooldown also respects a manual send), 20 per rolling hour per user from activity_log;
 *   - reminder_count is NOT advanced (the automatic budget of three is the cron's);
 *   - SMS only when the owner asks (include_sms), same consent and wording rules as the cron.
 * Two requests with different request ids race for one claim (UPDATE ... WHERE last_reminder_sent_at is old, rowCount 1 wins),
 * so one invoice is never mailed twice at once. The claim is put back when nobody was mailed, so a failed send can be retried.
 *
 * Never returns raw exception text. No namespace / no autoloader: require_once and `new`.
 */
class InvoiceReminderNowService
{
    public const PAYABLE = ['sent', 'viewed', 'overdue', 'partial'];
    public const SOFT_HOLDS = ['before_grace', 'deposit_candidate', 'recent_payment', 'statement_stale'];
    public const INVOICE_COOLDOWN_HOURS = 24;
    public const USER_HOURLY_CAP = 20;
    public const ACTION = 'Payment reminder sent (manual)';

    private const HOLD_TEXT = [
        'before_grace'      => 'This client usually pays a little after the due date, so a reminder may be early.',
        'deposit_candidate' => 'A bank deposit for this amount may already be this payment. Match it before chasing.',
        'recent_payment'    => 'This client paid something in the last two weeks.',
        'statement_stale'   => 'The latest bank statement does not cover this due date yet, so it may already be paid.',
    ];

    private PDO $db;
    /** @var array<string,callable> */
    private array $deps;

    /**
     * @param array $deps optional test seams: recipients(int):array, decide(array,array):array, onTheWay(int):bool,
     *                    pdf(int):?string, blocked(int,string):void, "mail" (to,subject,html,attach):bool,
     *                    sms(string,string):bool, wrap(string,string,?string):string, now():string, siteUrl():string, brand():string
     */
    public function __construct(PDO $db, array $deps = [])
    {
        $this->db = $db;
        $this->deps = $deps;
    }

    // ── Read: what the screen shows ─────────────────────────────────────────────

    /**
     * The reminder block for one invoice. Never throws.
     * @return array{can_send:bool,hold:?array,recipients:array,last_sent_at:?string,last_sent_by:?string,next_allowed_at:?string,rate_limited:bool}
     */
    public function preview(int $invoiceId, int $userId): array
    {
        $out = ['can_send' => false, 'hold' => null, 'recipients' => [], 'last_sent_at' => null,
                'last_sent_kind' => null, 'next_allowed_at' => null, 'rate_limited' => false];
        try {
            $inv = $this->loadInvoice($invoiceId);
            if (!$inv) return $out;
            $last = (string)($inv['last_reminder_sent_at'] ?? '');
            if ($last !== '') {
                $out['last_sent_at'] = $last;
                $out['last_sent_kind'] = $this->lastKind($invoiceId, $last);
                $out['next_allowed_at'] = date('Y-m-d H:i:s', strtotime($last) + self::INVOICE_COOLDOWN_HOURS * 3600);
            }
            $why = $this->hardRefusal($inv);
            if ($why !== null) { $out['hold'] = ['code' => $why['code'], 'message' => $why['error'], 'soft' => false]; return $out; }
            $recipients = $this->recipients($invoiceId);
            if (!$recipients) { $out['hold'] = ['code' => 'no_recipient', 'message' => 'There is nobody on this invoice to send a reminder to.', 'soft' => false]; return $out; }
            $decision = $this->decide($inv, $recipients);
            if (($decision['reason'] ?? '') === 'ap_inbox') {
                $out['hold'] = ['code' => 'only_ap_inbox', 'message' => "This invoice goes to the client's accounts-payable inbox, which is not chased by email.", 'soft' => false];
                return $out;
            }
            foreach ((array)$decision['recipients'] as $r) {
                $out['recipients'][] = ['name' => (string)($r['contact_name'] ?? ''), 'email' => (string)($r['email_address'] ?? ''),
                    'will_get_pdf' => InvoiceReminderRules::needsPdf((string)($r['email_address'] ?? ''), (string)($r['contact_role'] ?? ''))];
            }
            if (in_array($decision['reason'], self::SOFT_HOLDS, true)) {
                $out['hold'] = ['code' => $decision['reason'], 'message' => self::HOLD_TEXT[$decision['reason']], 'soft' => true];
            }
            $out['rate_limited'] = $this->userSentLastHour($userId) >= self::USER_HOURLY_CAP;
            $tooSoon = $out['next_allowed_at'] !== null && $out['next_allowed_at'] > $this->now();
            $out['can_send'] = !$tooSoon && !$out['rate_limited'] && !empty($out['recipients']);
        } catch (Throwable $e) {
            error_log('[InvoiceReminderNow] preview: ' . $e->getMessage());
            $out['can_send'] = false;
        }
        return $out;
    }

    // ── Write ───────────────────────────────────────────────────────────────────

    /**
     * @return array{success:bool,status:int,code?:string,error?:string,hold?:array,sent?:array,last_sent_at?:string,next_allowed_at?:string}
     */
    public function send(int $invoiceId, int $userId, bool $confirmHold = false, bool $includeSms = false): array
    {
        try {
            return $this->sendInner($invoiceId, $userId, $confirmHold, $includeSms);
        } catch (Throwable $e) {
            error_log('[InvoiceReminderNow] send invoice ' . $invoiceId . ': ' . $e->getMessage());
            return self::refuse(500, 'server_error', 'Something went wrong. Check the invoice before sending again.');
        }
    }

    private function sendInner(int $invoiceId, int $userId, bool $confirmHold, bool $includeSms): array
    {
        $inv = $this->loadInvoice($invoiceId);
        if (!$inv) return self::refuse(404, 'not_found', 'That invoice was not found.');
        if ($why = $this->hardRefusal($inv)) return $why;

        $recipients = $this->recipients($invoiceId);
        if (!$recipients) return self::refuse(422, 'no_recipient', 'There is nobody on this invoice to send a reminder to.');

        $decision = $this->decide($inv, $recipients);
        $reason = (string)($decision['reason'] ?? 'ok');
        if ($reason === 'ap_inbox') {
            return self::refuse(409, 'only_ap_inbox', "This invoice goes to the client's accounts-payable inbox, which is not chased by email.");
        }
        if (in_array($reason, self::SOFT_HOLDS, true) && !$confirmHold) {
            return ['success' => false, 'status' => 409, 'code' => 'held', 'error' => self::HOLD_TEXT[$reason],
                    'hold' => ['code' => $reason, 'message' => self::HOLD_TEXT[$reason], 'soft' => true]];
        }
        $mailTo = array_values((array)($decision['recipients'] ?? []));
        if (!$mailTo) return self::refuse(422, 'no_recipient', 'There is nobody on this invoice to send a reminder to.');

        // Rate limits: per user first (no claim taken), then the invoice claim.
        if ($this->userSentLastHour($userId) >= self::USER_HOURLY_CAP) {
            return self::refuse(429, 'rate_limited', 'That is a lot of reminders in an hour. Give it a little while.');
        }
        $now = $this->now();
        $previous = $inv['last_reminder_sent_at'] !== null && $inv['last_reminder_sent_at'] !== '' ? (string)$inv['last_reminder_sent_at'] : null;
        $cutoff = date('Y-m-d H:i:s', strtotime($now) - self::INVOICE_COOLDOWN_HOURS * 3600);
        $claim = $this->db->prepare("UPDATE invoices SET last_reminder_sent_at = ?
                                     WHERE id = ? AND status IN ('sent', 'viewed', 'overdue', 'partial') AND balance_due > 0.01
                                       AND (last_reminder_sent_at IS NULL OR last_reminder_sent_at < ?)");
        $claim->execute([$now, $invoiceId, $cutoff]);
        if ($claim->rowCount() !== 1) {
            $cur = $this->loadInvoice($invoiceId);
            if ($cur && ($why = $this->hardRefusal($cur))) return $why;   // paid or changed since we looked
            $next = !empty($cur['last_reminder_sent_at'])
                ? date('Y-m-d H:i:s', strtotime((string)$cur['last_reminder_sent_at']) + self::INVOICE_COOLDOWN_HOURS * 3600) : null;
            return ['success' => false, 'status' => 429, 'code' => 'too_soon',
                    'error' => 'A reminder for this invoice went out in the last day.', 'next_allowed_at' => $next];
        }

        // We hold the claim: look once more, so a payment that landed between the first look and the claim is never chased.
        $fresh = $this->loadInvoice($invoiceId);
        if (!$fresh || ($why = $this->hardRefusal($fresh))) {
            $this->restoreClaim($invoiceId, $previous, $now);
            return $why ?? self::refuse(404, 'not_found', 'That invoice was not found.');
        }
        $inv = $fresh;

        $sent = ['emails' => [], 'sms' => 0];
        $pdfBlocked = false;
        try {
            $sent = $this->deliver($inv, $mailTo, (string)($decision['type'] ?? 'overdue'), (array)($decision['tone'] ?? []), $includeSms, $pdfBlocked);
        } catch (Throwable $e) {
            // Something may already have gone out: keep the claim (a retry must not mail twice) and say so.
            error_log('[InvoiceReminderNow] deliver invoice ' . $invoiceId . ': ' . $e->getMessage());
            return self::refuse(500, 'server_error', 'Something went wrong. Check the invoice before sending again.');
        }

        if (!$sent['emails']) {
            // Nobody was mailed: put the claim back so it can be retried at once.
            $this->restoreClaim($invoiceId, $previous, $now);
            return $pdfBlocked
                ? self::refuse(502, 'pdf_unavailable', "The invoice PDF could not be made, so nothing was sent. Try again in a moment.")
                : self::refuse(502, 'delivery_failed', 'The email could not be sent. Nothing went out; you can try again.');
        }

        try {
            $this->db->prepare("UPDATE invoices SET first_reminder_sent_at = COALESCE(first_reminder_sent_at, ?) WHERE id = ?")->execute([$now, $invoiceId]);
            $names = array_map(static function ($e) { return $e['name'] . ' <' . $e['to'] . '>'; }, $sent['emails']);
            $detail = ucfirst((string)($decision['type'] ?? 'overdue')) . ' payment reminder sent by the owner to ' . implode(', ', $names)
                . ($sent['sms'] > 0 ? ' and ' . $sent['sms'] . ' text' . ($sent['sms'] > 1 ? 's' : '') : '');
            $this->db->prepare("INSERT INTO activity_log (user_id, action, details, invoice_id, created_at) VALUES (?, ?, ?, ?, ?)")
                ->execute([$userId, self::ACTION, $detail, $invoiceId, $now]);
        } catch (Throwable $e) {
            error_log('[InvoiceReminderNow] audit write invoice ' . $invoiceId . ': ' . $e->getMessage());   // the mail went; never look failed
        }

        return ['success' => true, 'status' => 200,
                'sent' => ['emails' => array_map(static function ($e) { return ['to' => $e['to'], 'name' => $e['name'], 'pdf' => $e['pdf']]; }, $sent['emails']), 'sms' => $sent['sms']],
                'last_sent_at' => $now,
                'next_allowed_at' => date('Y-m-d H:i:s', strtotime($now) + self::INVOICE_COOLDOWN_HOURS * 3600),
                'pdf_held' => $pdfBlocked];
    }

    /**
     * @return array{emails:array<int,array{to:string,name:string,pdf:bool}>,sms:int}
     */
    private function deliver(array $inv, array $recipients, string $type, array $toneInfo, bool $includeSms, bool &$pdfBlocked): array
    {
        $invoiceId = (int)$inv['id'];
        $today = substr($this->now(), 0, 10);
        $amount = '$' . number_format((float)$inv['balance_due'], 2);
        $dueDate = (string)$inv['due_date'];
        $dueLabel = date('F j, Y', strtotime($dueDate));
        $num = htmlspecialchars((string)$inv['invoice_number'], ENT_QUOTES, 'UTF-8');
        $viewUrl = !empty($inv['access_token']) ? $this->siteUrl() . '/customer/invoice.php?token=' . urlencode((string)$inv['access_token']) : null;
        $tone = (string)($toneInfo['tone'] ?? PayerTone::NEUTRAL);
        $pdfPath = false;
        $emails = [];
        $sms = 0;

        foreach ($recipients as $rcpt) {
            $addr = (string)($rcpt['email_address'] ?? '');
            if ($addr === '') continue;
            $name = (string)($rcpt['contact_name'] ?? '');
            $first = trim(explode(' ', $name)[0] ?? '') ?: 'there';

            if ($type === 'overdue') {
                $mail = PayerTone::overdueEmail($tone, [$inv + ['url' => $viewUrl ?? '']], $first, $today);
                $subject = $mail['subject']; $body = $mail['html'];
            } elseif ($type === 'due_today') {
                $subject = "Invoice {$inv['invoice_number']} is due today";
                $body = "<p>Hi {$first},</p><p>Invoice <strong>{$num}</strong> for <strong>{$amount}</strong> is due today. The button below takes you to it.</p>"
                      . "<p>If it's already on its way, thank you, and ignore this.</p>";
            } else {
                $subject = "Invoice {$inv['invoice_number']}: {$amount} due {$dueLabel}";
                $body = "<p>Hi {$first},</p><p>A reminder that invoice <strong>{$num}</strong> for <strong>{$amount}</strong> is due on <strong>{$dueLabel}</strong>. You can pay it from the button below.</p>"
                      . "<p>If you've already sent it, thank you, and ignore this.</p>";
            }

            // The cron's AP rule: that inbox gets the PDF, or nothing at all (it would only be rejected).
            $attach = null;
            if (InvoiceReminderRules::needsPdf($addr, (string)($rcpt['contact_role'] ?? ''))) {
                if ($pdfPath === false) $pdfPath = $this->pdf($invoiceId);
                if ($pdfPath === null) {
                    $this->blocked($invoiceId, 'reminder');
                    $pdfBlocked = true;
                    continue;
                }
                $attach = $pdfPath;
                $body .= '<p>The invoice PDF is attached.</p>';
            }

            $html = $this->wrap($body, 'Pay the invoice', $viewUrl);
            if ($this->sendEmail($addr, $subject, $html, $attach)) {
                $emails[] = ['to' => $addr, 'name' => $name, 'pdf' => $attach !== null];
                // The text says "check your email", so it goes only after that person's email did: a failed email never leaves a
                // sent text behind a restored claim (Codex review 2026-11-29).
                if ($includeSms && !empty($rcpt['receive_sms']) && !empty($rcpt['phone'])) {
                    $text = PayerTone::overdueSms([$inv], $this->brand());
                    if ($this->sms((string)$rcpt['phone'], $text)) $sms++;
                }
            }
        }
        return ['emails' => $emails, 'sms' => $sms];
    }

    // ── Rules ───────────────────────────────────────────────────────────────────

    private function restoreClaim(int $invoiceId, ?string $previous, string $claimed): void
    {
        $back = $this->db->prepare("UPDATE invoices SET last_reminder_sent_at = ? WHERE id = ? AND last_reminder_sent_at = ?");
        $back->execute([$previous, $invoiceId, $claimed]);
    }

    /** Refusals no confirmation can override, or null. */
    private function hardRefusal(array $inv): ?array
    {
        $status = (string)$inv['status'];
        if ($status === 'paid' || (float)$inv['balance_due'] <= 0.005 && !in_array($status, ['draft', 'cancelled', 'void'], true)) {
            return self::refuse(409, 'already_paid', 'That invoice is already paid.');
        }
        if (!in_array($status, self::PAYABLE, true) || (float)$inv['balance_due'] <= 0.01) {
            return self::refuse(409, 'not_payable', $status === 'draft'
                ? 'Send the invoice first. A reminder is for an invoice the client already has.'
                : 'This invoice cannot be chased.');
        }
        if ($this->onTheWay((int)$inv['id'])) {
            return self::refuse(409, 'payment_on_the_way', 'A payment for this invoice is already on its way. Nothing is sent while it is.');
        }
        return null;
    }

    private function loadInvoice(int $invoiceId): ?array
    {
        if ($invoiceId <= 0) return null;
        $s = $this->db->prepare("SELECT id, invoice_number, status, total, balance_due, due_date, issue_date, created_at, access_token,
                                        contact_id, company_id, property_id, reminder_count, last_reminder_sent_at
                                   FROM invoices WHERE id = ?");
        $s->execute([$invoiceId]);
        $r = $s->fetch(PDO::FETCH_ASSOC);
        return $r ?: null;
    }

    private function userSentLastHour(int $userId): int
    {
        $since = date('Y-m-d H:i:s', strtotime($this->now()) - 3600);
        $s = $this->db->prepare("SELECT COUNT(*) FROM activity_log WHERE user_id = ? AND action = ? AND created_at >= ?");
        $s->execute([$userId, self::ACTION, $since]);
        return (int)$s->fetchColumn();
    }

    private function lastKind(int $invoiceId, string $last): string
    {
        try {
            $s = $this->db->prepare("SELECT action FROM activity_log WHERE invoice_id = ? AND action IN (?, 'Payment reminder sent') ORDER BY id DESC LIMIT 1");
            $s->execute([$invoiceId, self::ACTION]);
            return (string)$s->fetchColumn() === self::ACTION ? 'manual' : 'automatic';
        } catch (Throwable $e) {
            return 'automatic';
        }
    }

    private static function refuse(int $status, string $code, string $message): array
    {
        return ['success' => false, 'status' => $status, 'code' => $code, 'error' => $message];
    }

    // ── Seams (production defaults) ─────────────────────────────────────────────

    private function now(): string
    {
        if (isset($this->deps['now'])) return (string)($this->deps['now'])();
        try {
            $v = $this->db->query('SELECT NOW()')->fetchColumn();   // the database's clock, as the cron's NOW() writes it
            if ($v) return (string)$v;
        } catch (Throwable $e) { /* fall through */ }
        return date('Y-m-d H:i:s');
    }

    private function recipients(int $invoiceId): array
    {
        if (isset($this->deps['recipients'])) return (array)($this->deps['recipients'])($invoiceId);
        if (!function_exists('resolveReminderRecipients')) require_once __DIR__ . '/InvoiceRouting.php';
        return resolveReminderRecipients($invoiceId, $this->db);
    }

    private function decide(array $inv, array $recipients): array
    {
        if (isset($this->deps['decide'])) return (array)($this->deps['decide'])($inv, $recipients);
        return (new ReminderGate($this->db))->decide($inv, $recipients);
    }

    private function onTheWay(int $invoiceId): bool
    {
        if (isset($this->deps['onTheWay'])) return (bool)($this->deps['onTheWay'])($invoiceId);
        try {
            require_once dirname(__DIR__, 2) . '/Accounting/Services/PaymentOnTheWay.php';
            $s = $this->db->prepare('SELECT 1 FROM invoices i WHERE i.id = ? AND ' . PaymentOnTheWay::sql('i', PaymentOnTheWay::hintsReady($this->db)));
            $s->execute([$invoiceId]);
            return (bool)$s->fetchColumn();
        } catch (Throwable $e) {
            error_log('[InvoiceReminderNow] on-the-way check: ' . $e->getMessage());
            return true;   // cannot tell: do not chase
        }
    }

    private function pdf(int $invoiceId): ?string
    {
        if (isset($this->deps['pdf'])) return ($this->deps['pdf'])($invoiceId);
        require_once __DIR__ . '/InvoicePdfGate.php';
        return (new InvoicePdfGate($this->db))->ensurePdf($invoiceId);
    }

    private function blocked(int $invoiceId, string $context): void
    {
        if (isset($this->deps['blocked'])) { ($this->deps['blocked'])($invoiceId, $context); return; }
        require_once __DIR__ . '/InvoicePdfGate.php';
        (new InvoicePdfGate($this->db))->recordBlocked($invoiceId, $context);
    }

    private function sendEmail(string $to, string $subject, string $html, ?string $attach): bool
    {
        if (isset($this->deps['mail'])) return (bool)($this->deps['mail'])($to, $subject, $html, $attach);
        return (bool)sendCrmEmail($to, $subject, $html, $attach);
    }

    private function sms(string $phone, string $text): bool
    {
        if (isset($this->deps['sms'])) return (bool)($this->deps['sms'])($phone, $text);
        $r = sendSms($phone, $text, '');
        return !empty($r['success']);
    }

    private function wrap(string $body, string $cta, ?string $url): string
    {
        if (isset($this->deps['wrap'])) return (string)($this->deps['wrap'])($body, $cta, $url);
        require_once dirname(__DIR__, 3) . '/Services/Messaging/EmailWrapper.php';
        return EmailWrapper::wrap($body, $cta, $url, EmailWrapper::getCompanyInfo());
    }

    private function siteUrl(): string
    {
        if (isset($this->deps['siteUrl'])) return (string)($this->deps['siteUrl'])();
        return function_exists('_idSiteUrl') ? _idSiteUrl() : '';
    }

    private function brand(): string
    {
        if (isset($this->deps['brand'])) return (string)($this->deps['brand'])();
        return 'Mowology';   // the cron's default too; the SMS template still carries Mowology's number (known tenant gap, plan "Unverified")
    }
}
