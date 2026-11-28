// Mowology ONLY: write its closed date as an explicit setting (closed-books plan, step 2; 2026-11-27).
//   scripts/prod-run.sh scripts/snippets/set-books-closed-before-mowology.php            # preview: shows before/after, rolls back
//   scripts/prod-run.sh scripts/snippets/set-books-closed-before-mowology.php --commit   # ONLY with Tim's yes, after the golden replay was identical
// Why a snippet and not a migration: migrations apply to every business, and a new business must start with NOTHING closed.
// Behaviour is identical before and after for Mowology: its 2025 is also fully locked in accounting_periods, which closes the
// same date. The setting makes it explicit, so unlocking a year later cannot silently reopen 2025 for the receipt gate.
$date = '2026-01-01';
$db_name = (string)$db->query('SELECT DATABASE()')->fetchColumn();
if (!defined('DB_NAME') || $db_name !== (string)DB_NAME || $db_name !== 'mowology_landscape_crm') {
    throw new Exception("refusing: this snippet is for Mowology's own database (mowology_landscape_crm), connected to '$db_name'");
}
$read = fn() => $db->query("SELECT setting_key, setting_value, description FROM ops_settings WHERE setting_key = 'books_closed_before'")->fetchAll(PDO::FETCH_ASSOC);
$out['database'] = $db_name;
$out['before'] = $read();
$db->prepare("INSERT INTO ops_settings (setting_key, setting_value, description) VALUES ('books_closed_before', ?, ?)
              ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")
   ->execute([$date, 'Books are closed before this date (Y-m-d): receipts dated earlier are filed for the record, not booked. Empty = nothing closed.']);
$out['after'] = $read();
$out['note'] = $commit ? 'COMMITTED: books_closed_before is now ' . $date : 'preview only: nothing was written';
