// Seeds Sam's desk on the REHEARSAL test business so a walker can see every Sam card (2026-11-30).
// Run:  scripts/prod-run.sh scripts/rehearsal/seed-sam-rehearsal.php            (preview: shows what it would add, rolls back)
//       scripts/prod-run.sh scripts/rehearsal/seed-sam-rehearsal.php --commit   (keeps it)
// Guards (refuses otherwise): business key 'rehearsal', registered test:true, its own database (never the main one),
// and an admin owner with the test email. Sends NOTHING: no email, no SMS; only rows in the rehearsal database.
// Fake people use @<name>-rehearsal.invalid addresses (cannot be delivered; a different domain each so Sam does not group them as one organisation) and 555 phone numbers. Re-running is a no-op.
$OWNER = 'mowology@icloud.com';
$MARK = 'rehearsal-sam-seed';
$biz = null;
foreach (Tenant::businesses() as $b) if (($b['key'] ?? '') === 'rehearsal') $biz = $b;
if (!$biz) throw new RuntimeException('refusing: no business with key rehearsal');
if (($biz['test'] ?? false) !== true) throw new RuntimeException('refusing: rehearsal is not registered as a test business');
$d = $biz['db'];
$dbName = $d['name'] ?? $d[0];
if ($dbName === DB_NAME) throw new RuntimeException('refusing: that is the main database');
$r = new PDO('mysql:host=' . DB_HOST . ';dbname=' . $dbName . ';charset=utf8mb4', $d['user'] ?? $d[1], $d['pass'] ?? $d[2],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$own = $r->prepare("SELECT COUNT(*) FROM users WHERE role = 'admin' AND email = ?");
$own->execute([$OWNER]);
if ((int)$own->fetchColumn() !== 1) throw new RuntimeException('refusing: owner email is not the rehearsal admin');
$seen = $r->prepare("SELECT COUNT(*) FROM contacts WHERE notes = ?");
$seen->execute([$MARK]);
if ((int)$seen->fetchColumn() > 0) throw new RuntimeException('already seeded: nothing to do');

$r->beginTransaction();
$out['db'] = $dbName;
$contact = function (string $first, string $last, string $phone) use ($r, $MARK): int {
    $slug = strtolower($first);
    $r->prepare("INSERT INTO contacts (first_name, last_name, email, phone, preferred_contact_method, consent_quote_followup, consent_email_implied_at, prospect_status, notes, is_active)
                 VALUES (?, ?, ?, ?, 'email', 1, NOW(), 'client', ?, 1)")
      ->execute([$first, $last, "hello@{$slug}-rehearsal.invalid", $phone, $MARK]);
    return (int)$r->lastInsertId();
};
$prop = function (string $addr) use ($r): int {
    $r->prepare("INSERT INTO properties (address, city) VALUES (?, 'Vancouver')")->execute([$addr]);
    return (int)$r->lastInsertId();
};
$quote = function (string $no, string $title, int $cid, int $pid, int $sentDaysAgo, int $validInDays, float $sub) use ($r, $MARK): int {
    $tax = round($sub * 0.05, 2);
    $r->prepare("INSERT INTO quotes (property_id, contact_id, quote_number, title, service_type, quote_date, service_types, subtotal, tax_rate, tax_amount, amount, total_amount,
                    valid_until, status, sent_at, sent_via, access_token, notes_internal)
                 VALUES (?, ?, ?, ?, 'landscaping', DATE_SUB(CURDATE(), INTERVAL ? DAY), 'landscaping', ?, 0.05, ?, ?, ?,
                    DATE_ADD(CURDATE(), INTERVAL ? DAY), 'sent', DATE_SUB(NOW(), INTERVAL ? DAY), 'rehearsal-seed', ?, ?)")
      ->execute([$pid, $cid, $no, $title, $sentDaysAgo, $sub, $tax, $sub + $tax, $sub + $tax, $validInDays, $sentDaysAgo, bin2hex(random_bytes(16)), $MARK]);
    return (int)$r->lastInsertId();
};

// 1. A quote sent 8 days ago, nobody replied: the follow-up card (Sam's wait is 5 days).
$pat = $contact('Pat', 'Rehearsal', '6045550171');
$quote('RS-0001', 'Fall cleanup (rehearsal)', $pat, $prop('21 Example Avenue'), 8, 22, 120.00);
// 2. A quote sent 10 days ago and the client wrote back yesterday: the "they replied" card and Replies waiting.
$dana = $contact('Dana', 'Rehearsal', '6045550172');
$dq = $quote('RS-0002', 'Hedge trim (rehearsal)', $dana, $prop('7 Example Crescent'), 10, 20, 240.00);
$r->prepare("INSERT INTO sales_messages (mailbox, message_key, direction, channel, contact_id, quote_id, from_addr, from_name, to_addr, subject, snippet, sent_at, head, head_source)
             VALUES ('office', ?, 'inbound', 'email', ?, ?, 'hello@dana-rehearsal.invalid', 'Dana Rehearsal', 'office@rehearsal.invalid', 'Re: Hedge trim quote',
                     'Thanks for the quote. Can we do it Thursday instead? Let me know.', DATE_SUB(NOW(), INTERVAL 1 DAY), 'sam', 'rule')")
  ->execute(['rehearsal-seed-' . bin2hex(random_bytes(6)), $dana, $dq]);
// 3. A quote that ran out 3 days ago with no answer: one of Sam's questions (Lost / Still alive / They said yes).
$robin = $contact('Robin', 'Rehearsal', '6045550173');
$rq = $quote('RS-0003', 'Gutter clear (rehearsal)', $robin, $prop('3 Example Lane'), 40, -3, 180.00);
$r->prepare("INSERT IGNORE INTO sam_questions (kind, dedupe_key, quote_id, contact_id, amount, status) VALUES ('expired_quote', ?, ?, ?, 189.00, 'open')")
  ->execute(['expired_quote:' . $rq, $rq, $robin]);
// 4. A new request that came in 2 hours ago: the Lead card.
$lee = $contact('Lee', 'Rehearsal', '6045550174');
$lp = $prop('88 Example Road');
$r->prepare("INSERT INTO quote_requests (contact_id, property_id, service_types, urgency, project_description, status, source, created_at)
             VALUES (?, ?, 'landscaping', 'asap', 'Front lawn is overgrown and the hedge needs cutting before a family visit on the weekend. Gate code is on the side.', 'new', 'website', DATE_SUB(NOW(), INTERVAL 2 HOUR))")
  ->execute([$lee, $lp]);

$out['added'] = ['follow_up_card' => 'Pat Rehearsal RS-0001 $126.00, sent 8 days ago',
                 'reply_card' => 'Dana Rehearsal RS-0002 $252.00, replied yesterday',
                 'question' => 'Robin Rehearsal RS-0003 $189.00, ran out 3 days ago',
                 'lead' => 'Lee Rehearsal, asap, landscaping, 88 Example Road'];
// What Sam's desk now shows (read through the same services the phone endpoint uses).
require_once APP_ROOT . '/Modules/Sales/Services/SalesDeskService.php';
$desk = new SalesDeskService($r);
$out['desk_sees'] = ['cards' => array_map(fn($c) => $c['name'] . ' (' . $c['kind'] . ', ' . $c['template'] . ')', $desk->queue()),
                     'leads' => array_map(fn($l) => $l['name'] ?? '', $desk->leads()), 'replies_waiting' => count($desk->unclaimed())];
$r->commit();   // preview vs commit is decided below
if (!$commit) {
    // Undo everything: delete by marker so a preview leaves nothing behind in the rehearsal database.
    $ids = $r->query("SELECT id FROM contacts WHERE notes = " . $r->quote($MARK))->fetchAll(PDO::FETCH_COLUMN);
    if ($ids) {
        $in = implode(',', array_map('intval', $ids));
        $r->exec("DELETE FROM sam_questions WHERE contact_id IN ($in)");
        $r->exec("DELETE FROM sales_messages WHERE contact_id IN ($in)");
        $r->exec("DELETE FROM quote_requests WHERE contact_id IN ($in)");
        $pids = $r->query("SELECT DISTINCT property_id FROM quotes WHERE notes_internal = " . $r->quote($MARK) . " UNION SELECT property_id FROM quote_requests WHERE contact_id IN ($in)")->fetchAll(PDO::FETCH_COLUMN);
        $r->exec("DELETE FROM quotes WHERE notes_internal = " . $r->quote($MARK));
        $r->exec("DELETE FROM contacts WHERE id IN ($in)");
        if ($pids) $r->exec("DELETE FROM properties WHERE id IN (" . implode(',', array_map('intval', $pids)) . ") AND id <> 1");
    }
    $out['preview_note'] = 'seeded then removed again; nothing kept';
}
