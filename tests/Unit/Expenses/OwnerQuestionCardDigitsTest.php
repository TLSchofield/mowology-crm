<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** "Which cards do you use?" — last four digits, asked once a card way of paying is named. */
class OwnerQuestionCardDigitsTest extends TestCase
{
    private function db(): PDO
    {
        $db = new PDO('sqlite::memory:');
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $db->exec("CREATE TABLE ops_settings (setting_key TEXT, setting_value TEXT, description TEXT)");
        $db->exec("CREATE TABLE invoices (id INTEGER PRIMARY KEY)");
        $db->exec("CREATE TABLE expenses (id INTEGER PRIMARY KEY, status TEXT)");
        $db->exec("INSERT INTO expenses (id, status) VALUES (1, 'approved')");
        $db->exec("CREATE TABLE penny_card_holders (card_last4 TEXT PRIMARY KEY, user_id INTEGER, label TEXT, updated_by INTEGER)");
        $db->exec("CREATE TABLE penny_missing_receipts (id INTEGER PRIMARY KEY, user_id INTEGER, status TEXT, card_last4 TEXT, nudges INTEGER, basis TEXT, basis_note TEXT)");
        return $db;
    }

    /** A stand-in for MissingReceiptService::saveCard (that one is MySQL-only SQL). */
    private function saver(PDO $db): callable
    {
        return static function (string $last4, ?int $holder, string $label, ?int $by) use ($db): array {
            $db->prepare('INSERT OR REPLACE INTO penny_card_holders (card_last4, user_id, label, updated_by) VALUES (?, ?, ?, ?)')->execute([$last4, $holder, $label, $by]);
            return ['ok' => true, 'message' => 'saved'];
        };
    }

    private function svc(PDO $db): OwnerQuestionService
    {
        return new OwnerQuestionService($db, $this->saver($db));
    }

    private function keys(OwnerQuestionService $s): array
    {
        return array_column($s->open(), 'key');
    }

    private function cards(PDO $db): array
    {
        return $db->query('SELECT card_last4, label FROM penny_card_holders ORDER BY card_last4')->fetchAll(PDO::FETCH_ASSOC);
    }

    public function test_not_due_before_payment_methods_are_answered(): void
    {
        $this->assertNotContains('card_digits', $this->keys($this->svc($this->db())));
    }

    public function test_not_due_when_only_cash_and_etransfer(): void
    {
        $s = $this->svc($this->db());
        $s->answer('payment_methods', ['cash', 'etransfer'], 1);
        $this->assertNotContains('card_digits', $this->keys($s));
    }

    public function test_due_after_a_card_method_with_the_form_shape(): void
    {
        $s = $this->svc($this->db());
        $s->answer('payment_methods', ['cash', 'debit'], 1);
        $q = $s->open();
        $this->assertContains('card_digits', array_column($q, 'key'));
        $card = $q[array_search('card_digits', array_column($q, 'key'), true)];
        $this->assertSame('Save cards', $card['confirm_label']);
        $this->assertSame(['mode' => 'question_answer', 'key' => 'card_digits', 'values' => true], $card['answer']);
        $fields = array_column($card['form']['fields'], 'key');
        $this->assertContains('card_1_last4', $fields);
        $this->assertContains('card_3_label', $fields);
        $this->assertNotContains('card_4_last4', $fields);
    }

    public function test_two_valid_cards_are_saved_and_the_question_goes_away(): void
    {
        $db = $this->db(); $s = $this->svc($db);
        $s->answer('payment_methods', ['credit_card'], 7);
        $r = $s->answer('card_digits', [], 7, ['card_1_last4' => '12 34', 'card_1_label' => 'Fuel card', 'card_2_last4' => '9876', 'card_3_last4' => '']);
        $this->assertTrue($r['ok']);
        $this->assertSame([['card_last4' => '1234', 'label' => 'Fuel card'], ['card_last4' => '9876', 'label' => 'Card ••9876']], $this->cards($db));
        $this->assertNotContains('card_digits', $this->keys($s));
    }

    public function test_a_bad_entry_refuses_everything(): void
    {
        $db = $this->db(); $s = $this->svc($db);
        $s->answer('payment_methods', ['debit'], 7);
        $r = $s->answer('card_digits', [], 7, ['card_1_last4' => '1234', 'card_2_last4' => '12a4']);
        $this->assertFalse($r['ok']);
        $this->assertSame('Card numbers need exactly 4 digits.', $r['message']);
        $this->assertSame([], $this->cards($db));
        $this->assertContains('card_digits', $this->keys($s));
    }

    public function test_skip_saves_skipped_and_nothing_else(): void
    {
        $db = $this->db(); $s = $this->svc($db);
        $s->answer('payment_methods', ['credit_card'], 7);
        $this->assertTrue($s->answer('card_digits', ['skip'], 7)['ok']);
        $this->assertSame([], $this->cards($db));
        $this->assertSame('skipped', $db->query("SELECT setting_value FROM ops_settings WHERE setting_key = 'payment_cards_done'")->fetchColumn());
        $this->assertNotContains('card_digits', $this->keys($s));
    }

    public function test_a_repeated_digit_pair_is_saved_once(): void
    {
        $db = $this->db(); $s = $this->svc($db);
        $s->answer('payment_methods', ['credit_card'], 7);
        $this->assertTrue($s->answer('card_digits', [], 7, ['card_1_last4' => '4242', 'card_2_last4' => '4242 ', 'card_2_label' => 'Again'])['ok']);
        $this->assertCount(1, $this->cards($db));
    }

    public function test_business_card_is_no_longer_offered(): void
    {
        $s = $this->svc($this->db());
        $q = $s->open();
        $this->assertNotContains('company_card', array_column($q[0]['choices'], 'key'));
    }

    public function test_changing_the_card_methods_asks_again_after_a_skip(): void
    {
        $db = $this->db(); $s = $this->svc($db);
        $s->answer('payment_methods', ['credit_card'], 7);
        $s->answer('card_digits', ['skip'], 7);
        $this->assertNotContains('card_digits', $this->keys($s));
        $db->exec("DELETE FROM ops_settings WHERE setting_key = 'payment_methods_used'");   // owner re-answers
        $s->answer('payment_methods', ['credit_card', 'debit'], 7);
        $this->assertContains('card_digits', $this->keys($s));
    }

    public function test_a_stored_company_card_shows_as_credit_card_in_the_usual_question(): void
    {
        $db = $this->db(); $s = $this->svc($db);
        ReceiptPaymentHabits::save($db, ['company_card', 'cash'], '');
        $q = $s->open();
        $usual = $q[array_search('payment_usual', array_column($q, 'key'), true)];
        $this->assertSame([['key' => 'company_card', 'label' => 'Credit card'], ['key' => 'cash', 'label' => 'Cash']], $usual['choices']);
        ReceiptPaymentHabits::save($db, ['company_card', 'credit_card'], '');
        $usual = $s->open()[0];
        $this->assertSame(['credit_card'], array_column($usual['choices'], 'key'));
    }

    public function test_a_card_held_by_someone_else_is_left_alone(): void
    {
        $db = $this->db(); $s = $this->svc($db);
        $db->exec("INSERT INTO penny_card_holders VALUES ('1111', 5, 'Crew card', 5)");
        $s->answer('payment_methods', ['credit_card'], 7);
        $this->assertTrue($s->answer('card_digits', [], 7, ['card_1_last4' => '1111', 'card_1_label' => 'Mine', 'card_2_last4' => '2222'])['ok']);
        $this->assertSame([['card_last4' => '1111', 'label' => 'Crew card'], ['card_last4' => '2222', 'label' => 'Card ••2222']], $this->cards($db));
        $this->assertSame('5', (string)$db->query("SELECT user_id FROM penny_card_holders WHERE card_last4 = '1111'")->fetchColumn());
    }

    public function test_the_default_saver_is_the_missing_receipt_service(): void
    {
        $db = $this->db();   // sqlite cannot run its MySQL upsert, so the call reaching it is the proof
        $s = new OwnerQuestionService($db);
        $s->answer('payment_methods', ['credit_card'], 7);
        try {
            $s->answer('card_digits', [], 7, ['card_1_last4' => '3333']);
            $this->fail('expected the MySQL-only upsert to fail on sqlite');
        } catch (PDOException $e) {
            $this->assertStringContainsString('DUPLICATE', strtoupper($e->getMessage()));
        }
    }
}
