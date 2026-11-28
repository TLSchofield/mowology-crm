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
        $this->assertNotContains('card_digits', $this->keys(new OwnerQuestionService($this->db())));
    }

    public function test_not_due_when_only_cash_and_etransfer(): void
    {
        $s = new OwnerQuestionService($this->db());
        $s->answer('payment_methods', ['cash', 'etransfer'], 1);
        $this->assertNotContains('card_digits', $this->keys($s));
    }

    public function test_due_after_a_card_method_with_the_form_shape(): void
    {
        $s = new OwnerQuestionService($this->db());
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
        $db = $this->db(); $s = new OwnerQuestionService($db);
        $s->answer('payment_methods', ['credit_card'], 7);
        $r = $s->answer('card_digits', [], 7, ['card_1_last4' => '12 34', 'card_1_label' => 'Fuel card', 'card_2_last4' => '9876', 'card_3_last4' => '']);
        $this->assertTrue($r['ok']);
        $this->assertSame([['card_last4' => '1234', 'label' => 'Fuel card'], ['card_last4' => '9876', 'label' => 'Card ••9876']], $this->cards($db));
        $this->assertNotContains('card_digits', $this->keys($s));
    }

    public function test_a_bad_entry_refuses_everything(): void
    {
        $db = $this->db(); $s = new OwnerQuestionService($db);
        $s->answer('payment_methods', ['debit'], 7);
        $r = $s->answer('card_digits', [], 7, ['card_1_last4' => '1234', 'card_2_last4' => '12a4']);
        $this->assertFalse($r['ok']);
        $this->assertSame('Card numbers need exactly 4 digits.', $r['message']);
        $this->assertSame([], $this->cards($db));
        $this->assertContains('card_digits', $this->keys($s));
    }

    public function test_skip_saves_skipped_and_nothing_else(): void
    {
        $db = $this->db(); $s = new OwnerQuestionService($db);
        $s->answer('payment_methods', ['credit_card'], 7);
        $this->assertTrue($s->answer('card_digits', ['skip'], 7)['ok']);
        $this->assertSame([], $this->cards($db));
        $this->assertSame('skipped', $db->query("SELECT setting_value FROM ops_settings WHERE setting_key = 'payment_cards_done'")->fetchColumn());
        $this->assertNotContains('card_digits', $this->keys($s));
    }

    public function test_a_repeated_digit_pair_is_saved_once(): void
    {
        $db = $this->db(); $s = new OwnerQuestionService($db);
        $s->answer('payment_methods', ['credit_card'], 7);
        $this->assertTrue($s->answer('card_digits', [], 7, ['card_1_last4' => '4242', 'card_2_last4' => '4242 ', 'card_2_label' => 'Again'])['ok']);
        $this->assertCount(1, $this->cards($db));
    }

    public function test_business_card_is_no_longer_offered(): void
    {
        $s = new OwnerQuestionService($this->db());
        $q = $s->open();
        $this->assertNotContains('company_card', array_column($q[0]['choices'], 'key'));
    }
}
