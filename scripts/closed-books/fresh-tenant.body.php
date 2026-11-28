// FRESH-TENANT ACCEPTANCE (closed-books plan, proof c; addendum U1). PREVIEW ONLY on mowology_samtest: its own connection,
// always rolled back in finally. Never reads or writes the original business's database.
// With the NEW code (embedded below as "New"): approve a 2025-04-07 receipt, run the nightly LedgerSyncService::syncExpenses,
// and assert a POSTED entry dated 2025-04-07. Today (old code) the approve is refused and, past the gate, the nightly sync
// silently skips it.
[$name, $user, $pass] = (function () { foreach (Tenant::businesses() as $b) if ($b['key'] === 'samtest') return $b['db']; throw new Exception('no samtest'); })();
if ($name !== 'mowology_samtest') throw new Exception('wrong db ' . $name);
$sdb = new ProdRunPDO(sprintf('mysql:host=%s;dbname=%s;charset=utf8mb4', DB_HOST, $name), $user, $pass,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]);
(new ReflectionProperty('Database', 'pdo'))->setValue(null, $sdb);   // app code now uses samtest
$out['connected_db'] = getDB()->query('SELECT DATABASE()')->fetchColumn();
if ($out['connected_db'] !== 'mowology_samtest') throw new Exception('not samtest');
foreach (['Accounting/Services/LedgerService', 'Accounting/Services/LedgerSyncService', 'Expenses/Services/ExpenseGate', 'Expenses/Services/ExpenseApprovalService'] as $__f) {
    require_once APP_ROOT . '/Modules/' . $__f . '.php';
}
//__EMBED__
$sdb->beginTransaction();
try {
    $out['books_closed_before_setting'] = $sdb->query("SELECT setting_value FROM ops_settings WHERE setting_key = 'books_closed_before'")->fetchColumn();
    $out['resolver_before'] = ClosedBooksNew::before($sdb);
    $cat = $sdb->query("SELECT expense_category_alias FROM chart_of_accounts WHERE expense_category_alias IS NOT NULL AND is_active=1 AND type NOT IN ('revenue','income') ORDER BY code LIMIT 1")->fetchColumn();
    $mk = function (string $date) use ($sdb, $cat): int {
        $sdb->prepare("INSERT INTO expenses (expense_date, vendor_name_raw, total, amount, gst_amount, pst_amount, accounting_category, payment_method, status, created_by)
                       VALUES (?, 'Closed-books preview vendor', 105.00, 100.00, 5.00, 0, ?, 'credit_card', 'pending_approval', 1)")->execute([$date, $cat]);
        return (int)$sdb->lastInsertId();
    };
    $old = $mk('2025-04-07'); $ctl = $mk('2026-03-10');
    // 1. the real approve path (new code) for both
    $approve = new ExpenseApprovalServiceNew($sdb);
    foreach (['old2025' => $old, 'control2026' => $ctl] as $k => $id) {
        try { $out['approve_' . $k] = $approve->approve($id, ['id' => 1]); }
        catch (Throwable $e) { $out['approve_' . $k] = 'REFUSED: ' . substr($e->getMessage(), 0, 160); }
    }
    $out['status_after_approve'] = $sdb->query("SELECT id, status FROM expenses WHERE id IN ($old,$ctl)")->fetchAll();
    // 2. the real nightly path (new code)
    $sync = new LedgerSyncServiceNew($sdb, new LedgerServiceNew($sdb));
    $out['nightly_sync'] = $sync->syncExpenses();
    $e = $sdb->prepare("SELECT id, entry_date, status, period_id, late_for, source_type, source_id,
                               (SELECT SUM(debit) FROM journal_lines jl WHERE jl.entry_id = je.id) dr, (SELECT SUM(credit) FROM journal_lines jl WHERE jl.entry_id = je.id) cr
                        FROM journal_entries je WHERE source_type = 'expense' AND source_id = ?");
    $e->execute([$old]); $row = $e->fetch();
    $out['journal_entry_for_2025_receipt'] = $row;
    $e->execute([$ctl]); $out['journal_entry_for_2026_control'] = $e->fetch();
    $out['ASSERT_posted_entry_dated_2025_04_07'] = (bool)($row && $row['entry_date'] === '2025-04-07' && $row['status'] === 'posted'
        && abs((float)$row['dr'] - (float)$row['cr']) < 0.005 && abs((float)$row['dr'] - 105.00) < 0.005 && $row['late_for'] === null);
} catch (Throwable $ex) {
    $out['_inner_error'] = $ex->getMessage() . ' @ ' . basename($ex->getFile()) . ':' . $ex->getLine();
} finally {
    while ($sdb->inTransaction()) { $sdb->rollBack(); }
    try { $sdb->rollBack(); } catch (Throwable $ex) {}
}
$out['after_rollback'] = ['expenses' => (int)$sdb->query("SELECT COUNT(*) FROM expenses")->fetchColumn(),
                          'journal_entries' => (int)$sdb->query("SELECT COUNT(*) FROM journal_entries")->fetchColumn()];
