<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** The phone Money tab's numbers: who may see them, the periods, owed, categories, GST report lines. */
class MoneyOverviewServiceTest extends TestCase
{
    public function test_only_owner_manager_key_pair_may_view(): void
    {
        $this->assertTrue(MoneyOverviewService::mayView(['*']));
        $this->assertTrue(MoneyOverviewService::mayView(['ledger.view', 'billing.edit', 'jobs.view']));
        $this->assertFalse(MoneyOverviewService::mayView(['ledger.view', 'ledger.propose']), 'accountant login');
        $this->assertFalse(MoneyOverviewService::mayView(['billing.view', 'expenses.view', 'jobs.view']), 'crew');
        $this->assertFalse(MoneyOverviewService::mayView(['billing.edit']));
        $this->assertFalse(MoneyOverviewService::mayView([]));
    }

    public function test_mode_picks_one_section_or_all(): void
    {
        $this->assertSame(['owed'], MoneyOverviewService::sectionsFor('Owed'));
        $this->assertSame(MoneyOverviewService::SECTIONS, MoneyOverviewService::sectionsFor('all'));
        $this->assertSame(MoneyOverviewService::SECTIONS, MoneyOverviewService::sectionsFor('nonsense'));
    }

    public function test_periods_use_the_fiscal_year_and_never_start_before_the_closed_date(): void
    {
        $p = MoneyOverviewService::periods('2026-11-28', '12-31', null);
        $this->assertSame('2026-11-01', $p['month']['from']);
        $this->assertSame('2026-01-01', $p['ytd']['from']);
        $this->assertFalse($p['ytd']['clamped']);

        $p = MoneyOverviewService::periods('2026-11-28', '12-31', '2026-03-01');
        $this->assertSame('2026-03-01', $p['ytd']['from']);
        $this->assertTrue($p['ytd']['clamped']);
        $this->assertSame('2026-11-01', $p['month']['from']);

        $p = MoneyOverviewService::periods('2026-02-10', '03-31', null);   // fiscal year starts 2025-04-01
        $this->assertSame('2025-04-01', $p['ytd']['from']);

        $p = MoneyOverviewService::periods('2026-11-28', '12-31', '2027-01-01');   // everything closed: empty, not inverted
        $this->assertSame('2026-11-29', $p['ytd']['from']);
        $this->assertGreaterThan($p['ytd']['to'], $p['ytd']['from']);
    }

    public function test_days_overdue_and_balance(): void
    {
        $this->assertSame(0, MoneyOverviewService::daysOverdue('2026-11-28', '2026-11-28'));
        $this->assertSame(0, MoneyOverviewService::daysOverdue(null, '2026-11-28'));
        $this->assertSame(10, MoneyOverviewService::daysOverdue('2026-11-18 00:00:00', '2026-11-28'));
        $this->assertSame(40.0, MoneyOverviewService::balanceOf(['balance_due' => '40.00', 'total' => 100]));
        $this->assertSame(60.0, MoneyOverviewService::balanceOf(['balance_due' => null, 'total' => 100, 'amount_paid' => 40]));
        $this->assertSame(0.0, MoneyOverviewService::balanceOf(['total' => 100, 'amount_paid' => 140]));
    }

    public function test_sales_are_invoice_subtotals_counted_once(): void
    {
        $t = MoneyOverviewService::salesTotal([
            ['subtotal' => 100.00, 'tax_amount' => 5.00],
            ['subtotal' => 250.50, 'tax_amount' => 12.53],
        ]);
        $this->assertSame(350.5, $t['sales']);
        $this->assertSame(17.53, $t['tax_charged']);
        $this->assertSame(2, $t['invoice_count']);
    }

    public function test_owed_totals_and_five_oldest_overdue(): void
    {
        $today = '2026-11-28';
        $rows = [];
        for ($i = 1; $i <= 7; $i++) {   // 7 overdue, ids 1..7, due i*10 days ago
            $rows[] = ['id' => $i, 'invoice_number' => "INV-$i", 'client_name' => "Client $i", 'total' => 100,
                       'amount_paid' => 0, 'balance_due' => 100, 'due_date' => date('Y-m-d', strtotime("$today -" . ($i * 10) . ' days'))];
        }
        $rows[] = ['id' => 8, 'invoice_number' => 'INV-8', 'client_name' => 'Not due', 'total' => 50, 'amount_paid' => 0,
                   'balance_due' => 50, 'due_date' => '2026-12-15'];
        $rows[] = ['id' => 9, 'invoice_number' => 'INV-9', 'client_name' => 'Settled', 'total' => 70, 'amount_paid' => 70,
                   'balance_due' => 0, 'due_date' => '2026-01-01'];

        $o = MoneyOverviewService::owed($rows, $today, static function (int $id): bool { return $id % 2 === 1; });
        $this->assertSame(750.0, $o['unpaid_total']);
        $this->assertSame(700.0, $o['overdue_total']);
        $this->assertSame(7, $o['overdue_count']);
        $this->assertCount(5, $o['oldest_overdue']);
        $this->assertSame('INV-7', $o['oldest_overdue'][0]['invoice_number']);
        $this->assertSame(70, $o['oldest_overdue'][0]['days_overdue']);
        $this->assertTrue($o['oldest_overdue'][0]['can_send_reminder']);
        $this->assertFalse($o['oldest_overdue'][1]['can_send_reminder']);
        $this->assertSame(['invoice_id', 'invoice_number', 'client_name', 'amount_owing', 'due_date', 'days_overdue', 'can_send_reminder'],
            array_keys($o['oldest_overdue'][0]));
    }

    public function test_reminder_check_failure_means_no_reminder_not_an_error(): void
    {
        $o = MoneyOverviewService::owed([['id' => 1, 'invoice_number' => 'A', 'total' => 10, 'balance_due' => 10, 'due_date' => '2026-01-01']],
            '2026-11-28', static function (int $id): bool { throw new RuntimeException('x'); });
        $this->assertFalse($o['oldest_overdue'][0]['can_send_reminder']);
        $o = MoneyOverviewService::owed([['id' => 1, 'invoice_number' => 'A', 'total' => 10, 'balance_due' => 10, 'due_date' => '2026-01-01']], '2026-11-28', null);
        $this->assertFalse($o['oldest_overdue'][0]['can_send_reminder']);
    }

    public function test_expense_categories_top_six_then_other(): void
    {
        $rows = [];
        foreach (['A' => 80, 'B' => 70, 'C' => 60, 'D' => 50, 'E' => 40, 'F' => 30, 'G' => 20, 'H' => 10] as $c => $a) {
            $rows[] = ['category' => $c, 'amount' => $a];
        }
        $rows[] = ['category' => '', 'amount' => 5];
        $r = MoneyOverviewService::byCategory($rows);
        $this->assertSame(365.0, $r['total']);
        $this->assertCount(7, $r['categories']);
        $this->assertSame('A', $r['categories'][0]['category']);
        $this->assertSame('Other', $r['categories'][6]['category']);
        $this->assertSame(35.0, $r['categories'][6]['amount']);   // G20 + H10 + Uncategorized 5
        $this->assertSame($r['total'], round(array_sum(array_column($r['categories'], 'amount')), 2));
    }

    public function test_few_categories_have_no_other_row(): void
    {
        $r = MoneyOverviewService::byCategory([['category' => 'Fuel', 'amount' => 10], ['category' => 'Fuel', 'amount' => 5.5]]);
        $this->assertSame([['category' => 'Fuel', 'amount' => 15.5]], $r['categories']);
        $this->assertSame(['total' => 0.0, 'categories' => []], MoneyOverviewService::byCategory([]));
    }

    public function test_expense_lines_split_by_share_and_personal_left_out(): void
    {
        $rows = [
            ['id' => 1, 'category' => 'Fuel', 'amount' => 100],
            ['id' => 2, 'category' => 'Meals', 'amount' => 40],
            ['id' => 3, 'category' => 'Personal', 'amount' => 25],
        ];
        $splits = [2 => [
            ['net_amount' => 30, 'accounting_category' => 'Fuel'],
            ['net_amount' => 10, 'accounting_category' => 'Personal'],
        ]];
        $lines = MoneyOverviewService::expenseLines($rows, $splits);
        $this->assertSame([['category' => 'Fuel', 'amount' => 100.0], ['category' => 'Fuel', 'amount' => 30.0]], $lines);
    }

    public function test_gst_lines_are_report_only_without_advice_wording(): void
    {
        $g = MoneyOverviewService::gstLines([
            'period_label' => 'Q4 2026', 'date_from' => '2026-10-01', 'date_to' => '2026-11-28',
            'line_103' => 1200.456, 'line_106' => 300.1, 'line_109' => 900.356, 'meals_limit_label' => 'Meals ITC limited to 50%: −$4.00',
        ]);
        $this->assertSame(1200.46, $g['gst_collected']);
        $this->assertSame(300.1, $g['gst_paid_on_expenses']);
        $this->assertFalse($g['net_is_refund']);
        $this->assertTrue(MoneyOverviewService::gstLines(['period_label' => 'x', 'date_from' => 'a', 'date_to' => 'b',
            'line_103' => 10, 'line_106' => 30, 'line_109' => -20])['net_is_refund']);
        $text = strtolower(json_encode($g));
        foreach (['should', 'recommend', 'advise', 'you owe', 'remit'] as $word) {
            $this->assertStringNotContainsString($word, $text);
        }
    }

    public function test_service_source_has_no_crew_fields_or_bank_deposit_income(): void
    {
        $src = (string)file_get_contents(__DIR__ . '/../../../app/Modules/Money/Services/MoneyOverviewService.php');
        $code = preg_replace('#/\*.*?\*/#s', '', $src);
        $this->assertStringNotContainsString('accounting_transactions', $code, 'income is counted on the invoice, never from bank deposits');
        $this->assertStringNotContainsString('created_by', $code);
        $this->assertStringNotContainsString('assigned', $code);
    }

    public function test_empty_state_is_truthful_about_receipts_waiting_for_approval(): void
    {
        $off = ['sales' => false, 'owed' => false, 'invoices' => false, 'expenses' => false, 'gst' => false, 'export' => false];
        $e = MoneyOverviewService::emptyState($off, 2);
        $this->assertSame('receipts_waiting', $e['reason']);
        $this->assertSame(2, $e['receipts_waiting']);
        $this->assertStringContainsString('2 receipts are waiting for your approval', $e['message']);
        $this->assertStringContainsString('1 receipt is waiting', MoneyOverviewService::emptyState($off, 1)['message']);
        $n = MoneyOverviewService::emptyState($off, 0);
        $this->assertSame('nothing_yet', $n['reason']);
        $this->assertStringNotContainsString('waiting', $n['message']);
        $this->assertNull(MoneyOverviewService::emptyState(['expenses' => true] + $off, 3), 'any figure on: no empty state');
        $this->assertStringNotContainsString('once you have invoices or receipts', $n['message'] . $e['message']);
    }
}
