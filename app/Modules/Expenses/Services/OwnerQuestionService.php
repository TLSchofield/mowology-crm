<?php
/**
 * OwnerQuestionService — "Penny asks you a question" (Tim, 2026-11-28).
 *
 * A generic kind for the Penny decision queue: a question with a title, a line of body text, a few choices,
 * an optional multi-select, and ONE answer action. Each question is a definition below (key, when it is due,
 * what answering does). A new question is one entry in definitions(); the apps render the shape unchanged:
 *
 *   {key, title, body, multi, choices: [{key, label}], answer: {mode: 'question_answer', key}}
 *
 * Answered by POST bookkeeper-mobile {mode:'question_answer', key, choices:[choiceKey, ...]} (admins) →
 * {ok, message, next?: 'connect_quickbooks'}. Nothing is stored beyond the setting the question owns.
 * No financial advice in the copy; no promise about syncing.
 *
 * No namespace / no autoloader in production: require_once and `new`.
 */
class OwnerQuestionService
{
    public const ACCOUNTING_SOFTWARE = 'accounting_software';
    public const PAYMENT_METHODS = 'payment_methods';
    public const PAYMENT_USUAL = 'payment_usual';
    public const COMPANY_DETAILS = 'company_details';
    public const CARD_DIGITS = 'card_digits';
    /** Where customers send e-Transfers (printed on invoices). Not optional: a wrong address sends money to the wrong place. */
    public const ETRANSFER_ADDRESS = 'etransfer_address';
    public const KINDS = [self::ACCOUNTING_SOFTWARE, self::PAYMENT_METHODS, self::PAYMENT_USUAL, self::CARD_DIGITS, self::COMPANY_DETAILS, self::ETRANSFER_ADDRESS];
    private const ETRANSFER_DECLINED = 'etransfer_declined';
    private const CARD_ROWS = 3;
    private const CARDS_DONE = 'payment_cards_done';
    /** Set-up questions that can wait: never counted as "needs you" (HeadStateService counts items with yes=true). */
    public const OPTIONAL_KINDS = [self::ACCOUNTING_SOFTWARE, self::PAYMENT_METHODS, self::PAYMENT_USUAL, self::CARD_DIGITS];
    private const SKIPPED_ON = 'payment_methods_skipped_on';
    /** "Not now" on how-you-pay: ask again after this many days. */
    private const SKIP_DAYS = 14;
    /** Shown first; the rest sit under "More". */
    private const COMMON_METHODS = ['credit_card', 'debit', 'cash'];

    /**
     * The choices for "how do you pay", in the order shown (codes from EXPENSE_PAYMENT_METHODS).
     * company_card stays a stored code (an alias of credit_card for matching) but is no longer offered.
     */
    private const PAYMENT_LABELS = [
        'credit_card' => 'Credit card', 'debit' => 'Debit card', 'cash' => 'Cash',
        'etransfer' => 'e-Transfer', 'cheque' => 'Cheque', 'owner_paid' => 'I paid it myself',
    ];
    private const CARD_METHODS = ['credit_card', 'debit', 'company_card'];

    private PDO $db;
    /** @var callable|null fn(string $last4, ?int $holderId, string $label, ?int $byUser): array — default MissingReceiptService::saveCard */
    private $cardSaver;
    /** @var callable|null fn(): bool, true for the original business (Mowology), which is never asked the e-Transfer question */
    private $isOriginal;

    public function __construct(PDO $db, ?callable $cardSaver = null, ?callable $isOriginal = null)
    {
        $this->db = $db;
        $this->cardSaver = $cardSaver;
        $this->isOriginal = $isOriginal;
    }

    /** @return list<array> the questions due now for the owner, in order. Read only. */
    public function open(): array
    {
        $out = [];
        foreach (self::KINDS as $key) {
            if ($this->due($key)) $out[] = self::shape($key, $this->context());
        }
        return $out;
    }

    /** Pure: the question as the apps draw it. `optional` = can wait; it is never part of the urgent needs-you count. */
    public static function shape(string $key, array $ctx = []): array
    {
        $q = self::shapeRaw($key, $ctx);
        if ($q) $q['optional'] = in_array($key, self::OPTIONAL_KINDS, true);
        return $q;
    }

    private static function shapeRaw(string $key, array $ctx = []): array
    {
        if ($key === self::COMPANY_DETAILS) {
            // Form-style kind: no choices; the app draws form.rows (value, source, edit) and form.fields, and sends
            // {mode:'question_answer', key, values:{fieldKey: text, …}} with only what changed. Button: confirm_label.
            return [
                'key' => $key,
                'title' => 'Check your company details',
                'body' => 'Penny uses these on your invoices and for your accountant. Change anything that is not right.',
                'multi' => false,
                'choices' => [],
                'form' => $ctx['company'] ?? ['rows' => [], 'fields' => []],
                'confirm_label' => 'Looks right',
                'answer' => ['mode' => 'question_answer', 'key' => $key, 'values' => true],
            ];
        }
        if ($key === self::ETRANSFER_ADDRESS) {
            // Form-style kind, one field, one escape: answer {choices:['call_instead']} or values:{etransfer_email}.
            // fields[0].value is the suggested address (the business email); the app shows it large so a typo is easy to see.
            return [
                'key' => $key,
                'title' => 'Where should customers send e-Transfers?',
                'body' => 'This email goes on every invoice. A mistake sends money to the wrong place.',
                'multi' => false,
                'choices' => [['key' => 'call_instead', 'label' => 'Customers will call me instead']],
                'form' => ['rows' => [], 'fields' => [['key' => 'etransfer_email', 'label' => 'e-Transfer email', 'type' => 'text', 'value' => (string)($ctx['etransfer_default'] ?? '')]]],
                'confirm_label' => 'Use this address',
                'answer' => ['mode' => 'question_answer', 'key' => $key, 'values' => true],
            ];
        }
        if ($key === self::CARD_DIGITS) {
            // Form-style kind with a skip path: answer {choices:['skip']} saves nothing else; otherwise values:{card_1_last4, card_1_label, …}.
            $fields = [];
            for ($i = 1; $i <= self::CARD_ROWS; $i++) {
                $fields[] = ['key' => "card_{$i}_last4", 'label' => 'Last four digits', 'type' => 'text'];
                $fields[] = ['key' => "card_{$i}_label", 'label' => 'Name for this card (optional)', 'type' => 'text'];
            }
            return [
                'key' => $key,
                'title' => 'Which cards do you use?',
                'body' => 'Type the last four digits of each card. Penny uses them to match your card statements to your receipts. You can skip this and add them later.',
                'multi' => false,
                'choices' => [['key' => 'skip', 'label' => 'Skip for now']],
                'form' => ['rows' => [], 'fields' => $fields],
                'confirm_label' => 'Save cards',
                'answer' => ['mode' => 'question_answer', 'key' => $key, 'values' => true],
            ];
        }
        if ($key === self::PAYMENT_METHODS) {
            $choices = [];
            foreach (self::PAYMENT_LABELS as $k => $label) {
                $choices[] = ['key' => $k, 'label' => $label, 'common' => in_array($k, self::COMMON_METHODS, true)];
            }
            return [
                'key' => $key,
                'title' => 'How do you pay for the business?',
                'body' => 'Tell Penny once and she fills this in on every receipt. Pick every way you pay.',
                'multi' => true,
                'optional' => true,
                'choices' => $choices,
                'more_label' => 'More',
                'skip' => ['key' => 'skip', 'label' => 'Not now'],
                'answer' => ['mode' => 'question_answer', 'key' => $key],
            ];
        }
        if ($key === self::PAYMENT_USUAL) {
            $choices = [];
            $used = (array)($ctx['used'] ?? []);
            foreach ($used as $k) {
                if ($k === 'company_card') {   // legacy stored code: shown as Credit card, once
                    if (!in_array('credit_card', $used, true)) $choices[] = ['key' => $k, 'label' => self::PAYMENT_LABELS['credit_card']];
                } elseif (isset(self::PAYMENT_LABELS[$k])) {
                    $choices[] = ['key' => $k, 'label' => self::PAYMENT_LABELS[$k]];
                }
            }
            return [
                'key' => $key,
                'title' => 'Which one do you use most?',
                'body' => 'Penny fills this in when a receipt does not say how it was paid. You can always change it on a receipt.',
                'multi' => false,
                'choices' => $choices,
                'answer' => ['mode' => 'question_answer', 'key' => $key],
            ];
        }
        if ($key === self::ACCOUNTING_SOFTWARE) {
            return [
                'key' => $key,
                'title' => 'Which accounting software do you use?',
                'body' => 'Penny keeps your books in Ittai. You can connect QuickBooks later.',
                'multi' => false,
                'choices' => [['key' => 'ittai', 'label' => 'I want to use Ittai'], ['key' => 'quickbooks', 'label' => 'QuickBooks']],
                'answer' => ['mode' => 'question_answer', 'key' => $key],
            ];
        }
        return [];
    }

    /** Due when nothing is answered yet and the first invoice exists. */
    public function due(string $key): bool
    {
        if ($key === self::PAYMENT_METHODS) {
            return $this->paymentHabits()['used'] === [] && $this->hasFiledReceipt() && !$this->skippedRecently();
        }
        if ($key === self::PAYMENT_USUAL) {
            $h = $this->paymentHabits();
            return count($h['used']) > 1 && $h['usual'] === null;
        }
        if ($key === self::CARD_DIGITS) {
            return in_array($this->setting(self::CARDS_DONE, ['saved', 'skipped']), ['saved', 'skipped'], true) ? false
                : array_intersect(self::CARD_METHODS, $this->paymentHabits()['used']) !== [];
        }
        if ($key === self::ETRANSFER_ADDRESS) {
            // Once a business has an invoice and has not said how customers pay. Never for the original business, never when an
            // address is already stored (the one canonical store is ops_settings.etransfer_email, read by BusinessIdentity and
            // the e-Transfer nudges), never after "customers will call me", and never when the business wrote its own payment words.
            if ($this->isOriginalBusiness() || $this->setting(self::ETRANSFER_DECLINED) === 'yes' || !$this->hasInvoice()) return false;
            if ($this->rawSetting('etransfer_email') !== '') return false;
            return trim((string)($this->businessRow()['invoice_payment_instructions'] ?? '')) === '';
        }
        if ($key === self::COMPANY_DETAILS) {
            // After the 3rd filed receipt; backstop: the first invoice exists. GST report and accountant export ask checked() too.
            require_once dirname(__DIR__, 2) . '/Settings/Services/CompanyDetailsService.php';
            $c = new CompanyDetailsService($this->db);
            return !$c->checked() && ($c->filedReceipts() >= 3 || $this->hasInvoice());
        }
        if ($key !== self::ACCOUNTING_SOFTWARE) return false;
        return $this->setting('onboarding_uses_qbo') === null && $this->hasInvoice();
    }

    /** @param list<string> $choices @return array{ok:bool,message:string,next?:string,error?:string} */
    public function answer(string $key, array $choices, int $userId, array $values = []): array
    {
        if (!in_array($key, self::KINDS, true) || !$this->due($key)) return ['ok' => false, 'error' => 'unknown_question', 'message' => 'That question is not open.'];
        if ($key === self::COMPANY_DETAILS) {
            require_once dirname(__DIR__, 2) . '/Settings/Services/CompanyDetailsService.php';
            return (new CompanyDetailsService($this->db))->confirm($values, $userId);
        }
        if ($key === self::CARD_DIGITS) return $this->answerCards($choices, $userId, $values);
        if ($key === self::ETRANSFER_ADDRESS) return $this->answerEtransfer($choices, $userId, $values);
        if ($key === self::PAYMENT_METHODS && $choices === ['skip']) {
            $this->save(self::SKIPPED_ON, date('Y-m-d'), 'Owner pressed Not now on how-you-pay (OwnerQuestionService); asked again after ' . self::SKIP_DAYS . ' days');
            return ['ok' => true, 'message' => 'No problem. Penny will ask again later.'];
        }
        $shape = self::shape($key, $this->context());
        $valid = array_column($shape['choices'], 'key');
        $picked = array_values(array_unique(array_map('strval', $choices)));
        if (!$picked || array_diff($picked, $valid) || (!$shape['multi'] && count($picked) !== 1)) {
            return ['ok' => false, 'error' => 'bad_choice', 'message' => 'Pick one of the choices.'];
        }
        if ($key === self::PAYMENT_METHODS) {
            $before = array_intersect(self::CARD_METHODS, $this->paymentHabits()['used']);
            ReceiptPaymentHabits::saveUsed($this->db, $picked);
            if (array_values($before) !== array_values(array_intersect(self::CARD_METHODS, $picked))) {
                $this->db->prepare('DELETE FROM ops_settings WHERE setting_key = ?')->execute([self::CARDS_DONE]);   // card set changed: ask again
            }
            return ['ok' => true, 'message' => 'Thanks. Penny will use this.'];
        }
        if ($key === self::PAYMENT_USUAL) {
            ReceiptPaymentHabits::saveUsual($this->db, $picked[0]);
            return ['ok' => true, 'message' => 'Thanks. Penny will use this.'];
        }
        if ($key === self::ACCOUNTING_SOFTWARE) {
            $uses = $picked[0] === 'quickbooks';
            $this->save('onboarding_uses_qbo', $uses ? 'yes' : 'no', 'Onboarding: does this business use QuickBooks (OwnerQuestionService)');
            return $uses
                ? ['ok' => true, 'message' => 'Next, connect QuickBooks.', 'next' => 'connect_quickbooks']
                : ['ok' => true, 'message' => 'Penny keeps your books in Ittai.'];
        }
        return ['ok' => false, 'error' => 'unknown_question', 'message' => 'That question is not open.'];
    }

    /** @return array{ok:bool,message:string,error?:string} skip, or save each good row as a card; one bad row saves nothing. */
    private function answerCards(array $choices, int $userId, array $values): array
    {
        $why = 'Onboarding: card last four digits asked (OwnerQuestionService)';
        if (in_array('skip', array_map('strval', $choices), true)) {
            $this->save(self::CARDS_DONE, 'skipped', $why);
            return ['ok' => true, 'message' => 'Skipped. You can add cards later.'];
        }
        $cards = [];
        for ($i = 1; $i <= self::CARD_ROWS; $i++) {
            $digits = preg_replace('/\s+/', '', (string)($values["card_{$i}_last4"] ?? ''));
            if ($digits === '') continue;
            if (!preg_match('/^\d{4}$/', $digits)) return ['ok' => false, 'error' => 'bad_digits', 'message' => 'Card numbers need exactly 4 digits.'];
            if (isset($cards[$digits])) continue;
            $label = trim((string)($values["card_{$i}_label"] ?? ''));
            $cards[$digits] = $label !== '' ? $label : 'Card ••' . $digits;
        }
        if (!$cards) return ['ok' => false, 'error' => 'no_cards', 'message' => 'Type the last four digits, or skip.'];
        $saver = $this->cardSaver;
        if ($saver === null) {
            if (!class_exists('MissingReceiptService')) require_once __DIR__ . '/MissingReceiptService.php';
            $saver = [new MissingReceiptService($this->db), 'saveCard'];
        }
        foreach ($cards as $digits => $label) {
            if ($this->cardHeldByAnother((string)$digits, $userId)) continue;   // already someone else's card: leave it alone
            $r = $saver((string)$digits, $userId > 0 ? $userId : null, $label, $userId > 0 ? $userId : null);
            if (empty($r['ok'])) return ['ok' => false, 'error' => 'save_failed', 'message' => 'Could not save the cards.'];
        }
        $this->save(self::CARDS_DONE, 'saved', $why);
        return ['ok' => true, 'message' => 'Thanks. Penny will use these to match your statements.'];
    }

    /** @return array{ok:bool,message:string,error?:string} saves the address (or "customers will call"), then fills the empty invoice wording. */
    private function answerEtransfer(array $choices, int $userId, array $values): array
    {
        require_once dirname(__DIR__, 2) . '/Settings/Services/InvoiceWording.php';
        if (in_array('call_instead', array_map('strval', $choices), true)) {
            $this->save(self::ETRANSFER_DECLINED, 'yes', 'Owner said customers will call instead of e-Transfer (OwnerQuestionService)');
            InvoiceWording::fillEmpty($this->db);
            return ['ok' => true, 'message' => 'No problem. Invoices will ask customers to call you.'];
        }
        // The address customers pay: the owner only (the API also lets managers through, so check the role here).
        if (!$this->isAdminUser($userId)) {
            return ['ok' => false, 'error' => 'owner_only', 'message' => 'Only the owner can set where customers send e-Transfers.'];
        }
        $email = strtolower(trim((string)($values['etransfer_email'] ?? '')));
        if (!InvoiceWording::validEmail($email)) {
            return ['ok' => false, 'error' => 'bad_email', 'message' => 'That email does not look right. Check it and try again.'];
        }
        if (!$this->due(self::ETRANSFER_ADDRESS)) {   // re-check just before writing: a second device may have answered
            return ['ok' => false, 'error' => 'unknown_question', 'message' => 'That question is not open.'];
        }
        $this->save('etransfer_email', $email, 'Where customers send e-Transfers, printed on invoices (OwnerQuestionService, asked of the owner)');
        InvoiceWording::fillEmpty($this->db);
        return ['ok' => true, 'message' => 'Thanks. Invoices will ask customers to e-Transfer to ' . $email . '.'];
    }

    private function isOriginalBusiness(): bool
    {
        if ($this->isOriginal !== null) return (bool)($this->isOriginal)();
        try {
            if (!class_exists('Tenant', false)) {
                $f = dirname(__DIR__, 2) . '/../Core/Tenant.php';
                if (!is_file($f)) return false;
                require_once $f;
            }
            return Tenant::isDefault();
        } catch (Throwable $e) {
            return false;
        }
    }

    /** Fails closed: anything but a found admin row is "not the owner". */
    private function isAdminUser(int $userId): bool
    {
        try {
            $st = $this->db->prepare('SELECT role FROM users WHERE id = ?');
            $st->execute([$userId]);
            return $st->fetchColumn() === 'admin';
        } catch (Throwable $e) {
            return false;
        }
    }

    /** A stored setting's text, trimmed; '' when missing. */
    private function rawSetting(string $key): string
    {
        try {
            $st = $this->db->prepare('SELECT setting_value FROM ops_settings WHERE setting_key = ?');
            $st->execute([$key]);
            return trim((string)$st->fetchColumn());
        } catch (Throwable $e) {
            return '';
        }
    }

    /** The one business_settings row the invoice words and e-Transfer address live on. Missing table or column = empty. */
    private function businessRow(): array
    {
        try {
            return $this->db->query('SELECT * FROM business_settings ORDER BY id LIMIT 1')->fetch(PDO::FETCH_ASSOC) ?: [];
        } catch (Throwable $e) {
            return [];
        }
    }

    private function cardHeldByAnother(string $last4, int $userId): bool
    {
        try {
            $st = $this->db->prepare('SELECT user_id FROM penny_card_holders WHERE card_last4 = ?');
            $st->execute([$last4]);
            $holder = $st->fetchColumn();
            return $holder !== false && $holder !== null && (int)$holder !== 0 && (int)$holder !== $userId;
        } catch (Throwable $e) {
            return false;
        }
    }

    /** What a question's shape may depend on. */
    private function context(): array
    {
        $ctx = ['used' => $this->paymentHabits()['used']];
        if ($this->due(self::ETRANSFER_ADDRESS)) {
            $ctx['etransfer_default'] = trim((string)($this->businessRow()['company_email'] ?? ''));   // suggestion only; never stored unless the owner confirms
        }
        if ($this->due(self::COMPANY_DETAILS)) {
            require_once dirname(__DIR__, 2) . '/Settings/Services/CompanyDetailsService.php';
            $ctx['company'] = (new CompanyDetailsService($this->db))->form();
        }
        return $ctx;
    }

    private function paymentHabits(): array
    {
        require_once __DIR__ . '/ReceiptPaymentHabits.php';
        return ReceiptPaymentHabits::load($this->db);
    }

    /** True when the owner pressed "Not now" on how-you-pay within the last SKIP_DAYS days. */
    private function skippedRecently(): bool
    {
        try {
            $st = $this->db->prepare('SELECT setting_value FROM ops_settings WHERE setting_key = ?');
            $st->execute([self::SKIPPED_ON]);
            $v = (string)$st->fetchColumn();
        } catch (Throwable $e) {
            return false;
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) return false;
        return strtotime($v . ' +' . self::SKIP_DAYS . ' days') > strtotime(date('Y-m-d'));
    }

    /** "Filed" = handed in by the owner: waiting for approval, approved or forwarded. */
    private function hasFiledReceipt(): bool
    {
        try {
            return $this->db->query("SELECT 1 FROM expenses WHERE status IN ('pending_approval', 'approved', 'forwarded') LIMIT 1")->fetchColumn() !== false;
        } catch (Throwable $e) {
            return false;
        }
    }

    private function hasInvoice(): bool
    {
        try {
            return $this->db->query('SELECT 1 FROM invoices LIMIT 1')->fetchColumn() !== false;
        } catch (Throwable $e) {
            return false;
        }
    }

    /** @param list<string> $allowed the stored values that count (anything else reads as null) */
    private function setting(string $key, array $allowed = ['yes', 'no']): ?string
    {
        try {
            $st = $this->db->prepare('SELECT setting_value FROM ops_settings WHERE setting_key = ?');
            $st->execute([$key]);
            $v = $st->fetchColumn();
            return in_array($v, $allowed, true) ? (string)$v : null;
        } catch (Throwable $e) {
            return null;
        }
    }

    private function save(string $key, string $value, string $why): void
    {
        $u = $this->db->prepare('UPDATE ops_settings SET setting_value = ? WHERE setting_key = ?');
        $u->execute([$value, $key]);
        if ($u->rowCount() === 0) {
            $st = $this->db->prepare('SELECT COUNT(*) FROM ops_settings WHERE setting_key = ?');
            $st->execute([$key]);
            if ((int)$st->fetchColumn() === 0) {
                $this->db->prepare('INSERT INTO ops_settings (setting_key, setting_value, description) VALUES (?, ?, ?)')->execute([$key, $value, $why]);
            }
        }
    }
}
