<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * No source file may carry Mowology's closed date ('2026-01-01' or '2026-01') as a closed-period date: that is
 * ClosedBooks::before() (a setting of each business). The scan reads PHP string literals and inline HTML/JS of every file
 * under app/ and public/ (comments are ignored), so a new guard that copies the date back in fails this test.
 *
 * The files below are the ONLY ones allowed to hold the date, each for a reason that is not "the books are closed before":
 * one business's own history (Jobber cutover, filed-2025 opening), tax-rule effective dates, and an animation epoch.
 * Adding to this list needs a reason a reviewer accepts.
 */
final class ClosedBooksNoLiteralTest extends TestCase
{
    private const ALLOWED = [
        'app/Modules/Accounting/Services/Fy2026OpeningService.php' => "Mowology's own FY2026 opening entry date (the opening balances are filed-2025 figures, one business)",
        'app/Modules/Accounting/Services/JobberImportService.php' => "Mowology's Jobber-era import: payments from this date are 2026 income (one business's history)",
        'app/Modules/Accounting/Services/JobberLedgerService.php' => "Mowology's Jobber-era ledger cutover (invoices before/after this date are booked differently; one business)",
        'app/Modules/Accounting/Services/PaymentMatchService.php' => "Mowology's Jobber-era payment matching window (one business's history)",
        'app/Modules/Accounting/Services/LookbackService.php' => "Mowology's Jan-Feb 2026 Jobber cutover review window (FROM and TO together; one business)",
        'app/Modules/Accounting/Services/BankBalanceCheckService.php' => "statement-vs-books carry-over from the filed-2025 opening and JOBBER_UNTIL (Mowology only); not a guard, posts and refuses nothing",
        'app/Modules/Payroll/Data/esa-BC.php' => 'BC statutory holiday dates for 2026 (a rule table, not a closed period)',
        'app/Modules/Payroll/Data/rules-2026.php' => 'CRA/BC payroll rules effective from 2026 (a rule table, not a closed period)',
        'public/crm/api/income-overlap-report.php' => "Mowology's Jobber-era income overlap report (read-only, one business)",
        'public/crm/app-launch.php' => 'animation epoch for the launch brain (days since a fixed date), nothing to do with the books',
    ];

    /** @return array<string, list<int>> relative path => lines holding the date in a string or inline HTML */
    private function hits(): array
    {
        $root = dirname(__DIR__, 3);
        $found = [];
        foreach (['app', 'public'] as $top) {
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $top, FilesystemIterator::SKIP_DOTS));
            foreach ($it as $f) {
                $path = $f->getPathname();
                if (substr($path, -4) !== '.php') continue;
                $rel = substr($path, strlen($root) + 1);
                if (preg_match('#^public/(ittai\.ca|vendor|crinum|database)/#', $rel)) continue;
                foreach (token_get_all((string)file_get_contents($path)) as $t) {
                    if (!is_array($t)) continue;
                    if (in_array($t[0], [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE, T_INLINE_HTML], true)
                        && preg_match('/2026-01-01|2026-01(?![-\d])/', $t[1])) {
                        $found[$rel][] = $t[2];
                    }
                }
            }
        }
        return $found;
    }

    public function test_no_file_outside_the_resolver_holds_the_closed_date(): void
    {
        $unexpected = array_diff_key($this->hits(), self::ALLOWED);
        $this->assertSame([], $unexpected, "A closed-period date belongs to ClosedBooks::before(), not to a file. Found in: " . json_encode($unexpected));
    }

    public function test_the_resolver_itself_holds_no_date(): void
    {
        $this->assertArrayNotHasKey('app/Modules/Expenses/Services/ClosedBooks.php', $this->hits(), 'the date is a setting, not code');
    }

    public function test_every_allowed_file_still_needs_its_entry(): void
    {
        $stale = array_diff_key(self::ALLOWED, $this->hits());
        $this->assertSame([], $stale, 'These no longer hold the date: remove them from ALLOWED so the list stays honest.');
    }

    public function test_the_old_constants_are_gone(): void
    {
        $root = dirname(__DIR__, 3);
        foreach ([
            'app/Modules/Expenses/Services/ExpenseGate.php' => 'const CLOSED_BEFORE',
            'app/Modules/Accounting/Services/LedgerService.php' => 'const FY_START',
            'app/Modules/Accounting/Services/MonthCloseService.php' => 'const FIRST ',
            'app/Modules/Accounting/Services/StatementCoverageService.php' => 'const OPEN_FROM',
        ] as $file => $needle) {
            $this->assertStringNotContainsString($needle, (string)file_get_contents($root . '/' . $file), "$file still declares the old closed-date constant");
        }
    }
}
