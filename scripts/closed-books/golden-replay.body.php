// GOLDEN REPLAY (closed-books plan, proof b). READ-ONLY: runs through prod-run.sh in PREVIEW and writes nothing.
// OLD  = the live production code, with its constants (whatever production runs today).
// NEW  = this branch's code, embedded below under the suffix "New" (build-proof.py), reading the closed date through
//        ClosedBooks with books_closed_before = 2026-01-01 SUPPLIED IN MEMORY (the stored setting is never read or written;
//        the locked-years rule still reads accounting_periods, exactly as it will after the setting is saved).
// Every decision a closed date makes is asked of both for every 2025 expense, every January-2026 expense and every
// journal entry of 2025 and January 2026. The two must be identical for every row.
foreach (['Expenses/Services/ExpenseGate', 'Expenses/Services/ExpenseApprovalService', 'Expenses/Services/ClosedYearReceiptTrace',
          'Expenses/Services/ReceiptInboxService', 'Expenses/Services/ReceiptAmountRules', 'Expenses/Services/PennyReceiptJobAdapter',
          'Expenses/Services/PennyMonthJobAdapter', 'Accounting/Services/LedgerService', 'Accounting/Services/MonthCloseService',
          'Accounting/Services/StatementCoverageService', 'Accounting/Services/ReceiptBankCheck'] as $__f) {
    require_once APP_ROOT . '/Modules/' . $__f . '.php';
}
//__EMBED__

if (!defined('ExpenseGate::CLOSED_BEFORE') || !defined('LedgerService::FY_START') || !defined('MonthCloseService::FIRST')) {
    throw new Exception('production no longer has the old constants: the OLD side of the replay cannot run (code already deployed?)');
}
$out['connected_db'] = $db->query('SELECT DATABASE()')->fetchColumn();
$out['old_constants'] = ['ExpenseGate::CLOSED_BEFORE' => ExpenseGate::CLOSED_BEFORE, 'LedgerService::FY_START' => LedgerService::FY_START,
                         'MonthCloseService::FIRST' => MonthCloseService::FIRST];
$out['stored_setting_untouched'] = $db->query("SELECT setting_value FROM ops_settings WHERE setting_key = 'books_closed_before'")->fetchColumn();

ClosedBooksNew::supplySetting($db, '2026-01-01');
$bf = ClosedBooksNew::before($db);
$out['new_before_with_supplied_setting'] = $bf;
$out['locked_years_rows'] = $db->query("SELECT year, COUNT(DISTINCT month) months FROM accounting_periods WHERE status = 'locked' GROUP BY year")->fetchAll(PDO::FETCH_ASSOC);

$checks = []; $diffs = []; $closedCounts = [];
$cmp = function (string $group, string $check, $id, $old, $new) use (&$checks, &$diffs, &$closedCounts) {
    $k = $group . ' | ' . $check;
    $checks[$k] = ($checks[$k] ?? 0) + 1;
    if ($old) $closedCounts[$k] = ($closedCounts[$k] ?? 0) + 1;
    if ($old !== $new) $diffs[] = ['group' => $group, 'check' => $check, 'id' => $id, 'old' => $old, 'new' => $new];
};

$lnew = new LedgerServiceNew($db);
$monthFirstNew = (new MonthCloseServiceNew($db))->firstMonth();
$auto = LedgerService::AUTO_SOURCES;
if ($auto !== LedgerServiceNew::AUTO_SOURCES) throw new Exception('AUTO_SOURCES differ');

$rows = $db->query("SELECT id, status, expense_date, total, gst_amount, pst_amount, payment_method, vendor_id, receipt_media_id, accounting_category
                    FROM expenses WHERE expense_date >= '2025-01-01' AND expense_date < '2026-02-01' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
$groups = [];
foreach ($rows as $r) {
    $g = (string)$r['expense_date'] < '2026-01-01' ? 'expenses 2025' : 'expenses 2026-01';
    $groups[$g] = ($groups[$g] ?? 0) + 1;
    $d = substr((string)$r['expense_date'], 0, 10); $id = (int)$r['id'];
    // 1. the receipt gate: approve it; edit a posted one; create it as approved (the three paths closedYearProblem guards)
    $posted = $r; $posted['status'] = 'approved';
    $cmp($g, 'gate: approve', $id,
         ExpenseGate::closedYearProblem($r, ['status' => 'approved'], ['status' => 'approved'], false, false) !== null,
         ExpenseGateNew::closedYearProblem($bf, $r, ['status' => 'approved'], ['status' => 'approved'], false, false) !== null);
    $cmp($g, 'gate: edit a posted receipt\'s money', $id,
         ExpenseGate::closedYearProblem($posted, ['total' => 1], ['total' => 1], false, false) !== null,
         ExpenseGateNew::closedYearProblem($bf, $posted, ['total' => 1], ['total' => 1], false, false) !== null);
    $cmp($g, 'gate: create approved', $id,
         ExpenseGate::closedYearProblem([], ['status' => 'approved', 'expense_date' => $d], ['status' => 'approved'], true, false) !== null,
         ExpenseGateNew::closedYearProblem($bf, [], ['status' => 'approved', 'expense_date' => $d], ['status' => 'approved'], true, false) !== null);
    // 2. ExpenseApprovalService::fileAsBooked pre-check ("only for a receipt in a closed period") and its only_if
    $cmp($g, 'approval: may be filed (date check)', $id, !($d === '' || $d >= ExpenseGate::CLOSED_BEFORE), !($d === '' || !ClosedBooksNew::isClosed($bf, $d)));
    // 3. Penny's trace and her Approve strip
    $tr = array_merge($r, ['status' => 'draft', 'total' => max(1.0, (float)$r['total']), 'payment_method' => 'debit']);
    $cmp($g, 'trace: applies', $id, ClosedYearReceiptTrace::applies($tr), ClosedYearReceiptTraceNew::applies($tr, $bf));
    $line = [['transaction_id' => 1, 'amount' => (float)$tr['total'], 'date' => $d]];
    $cmp($g, 'trace: pick a line in the closed period', $id, ClosedYearReceiptTrace::pick($line, (float)$tr['total'], $d) !== null,
         ClosedYearReceiptTraceNew::pick($line, (float)$tr['total'], $d, $bf) !== null);
    $pr = array_merge($r, ['vendor_id' => 1, 'receipt_media_id' => 1, 'total' => max(1.05, (float)$r['total']), 'gst_amount' => 0, 'pst_amount' => 0, 'accounting_category' => 'Materials']);
    $cmp($g, 'penny: strip proposes Approve', $id, PennyReceiptJobAdapter::proposes($pr, 'Materials'), PennyReceiptJobAdapterNew::proposes($pr, 'Materials', $bf));
    // 4. month close / Penny's month adapter
    $cmp($g, 'month: date before the first ledger month', $id, PennyMonthJobAdapter::inClosedYear($d), PennyMonthJobAdapterNew::inClosedYear($d, $monthFirstNew));
    // 5. the ledger's refusal (automatic 'expense' posting) and the receipt bank check floor
    $cmp($g, 'ledger: refuses an automatic posting', $id, in_array('expense', $auto, true) && $d < LedgerService::FY_START,
         in_array('expense', LedgerServiceNew::AUTO_SOURCES, true) && ClosedBooksNew::isClosed($lnew->closedBefore(), $d));
    $cmp($g, 'bank check: receipt is looked at', $id, $d >= LedgerService::FY_START, $d >= ClosedBooksNew::floor($db));
}

$je = $db->query("SELECT id, entry_date, source_type FROM journal_entries WHERE entry_date >= '2025-01-01' AND entry_date <= '2026-01-31' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
foreach ($je as $e) {
    $g = (string)$e['entry_date'] < '2026-01-01' ? 'journal 2025' : 'journal 2026-01';
    $groups[$g] = ($groups[$g] ?? 0) + 1;
    $d = substr((string)$e['entry_date'], 0, 10); $st = (string)$e['source_type'];
    $cmp($g, 'ledger: refuses an automatic posting of this source', (int)$e['id'],
         in_array($st, $auto, true) && $d < LedgerService::FY_START, in_array($st, LedgerServiceNew::AUTO_SOURCES, true) && ClosedBooksNew::isClosed($lnew->closedBefore(), $d));
    $cmp($g, 'month: date before the first ledger month', (int)$e['id'], PennyMonthJobAdapter::inClosedYear($d), PennyMonthJobAdapterNew::inClosedYear($d, $monthFirstNew));
}

// Whole-business values
$cov = new ReflectionMethod('StatementCoverageService', 'openFrom'); $cov->setAccessible(true);
$covNew = new ReflectionMethod('StatementCoverageServiceNew', 'openFrom'); $covNew->setAccessible(true);
$single = [
    'month close first month' => [MonthCloseService::FIRST, $monthFirstNew],
    'statement coverage open_from' => [$cov->invoke(new StatementCoverageService($db)), $covNew->invoke(new StatementCoverageServiceNew($db))],
    'ledger refusal date' => [LedgerService::FY_START, $lnew->closedBefore()],
    'receipt gate date' => [ExpenseGate::CLOSED_BEFORE, $bf],
    'bank check floor' => [LedgerService::FY_START, ClosedBooksNew::floor($db)],
];
foreach ($single as $k => [$o, $n]) { $cmp('whole business', $k, 0, $o, $n); }
$out['whole_business_values'] = $single;

ksort($checks);
$out['rows_by_group'] = $groups;
$out['checks_run_total'] = array_sum($checks);
$out['checks_by_name'] = $checks;
$out['decided_closed_by_old_side'] = $closedCounts;
$out['DIFFERENCES'] = count($diffs);
$out['difference_rows'] = array_slice($diffs, 0, 40);
$out['RESULT'] = $diffs ? 'DIFFERENT — stop and report' : 'IDENTICAL for every row';
