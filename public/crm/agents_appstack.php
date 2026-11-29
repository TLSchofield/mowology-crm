<?php
/**
 * Agent Studio — the AI office at a glance. Admin only, read-only.
 *
 * One row per head (who they are, what they have waiting, what they cost, when they last acted), and for the head you
 * pick: identity, skills, the crons that wake it, what it may do on its own, its open tasks, what it did and who
 * approved it, how it scores on the eval cases, and what it cost. Thin page: every number comes from
 * AgentStudioService, which only reads. Nothing here changes a head; switches live in Settings (ops_settings keys
 * agents_kill_all / agents_kill_<head> / agents_policy_enforce).
 */
require_once __DIR__ . '/../loginAuth/auth.php';
requireLogin();
$user = getCurrentUser();
if (($user['role'] ?? '') !== 'admin') {
    http_response_code(403);
    exit('Admins only.');
}

$e = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$error = null;
$ready = $switches = $overview = $evals = [];
$progress = $history = $readerTrend = [];
$detail = null;
$view = (string)($_GET['view'] ?? '') === 'progress' ? 'progress' : 'heads';
try {
    if ($view === 'progress') {
        require_once APP_ROOT . '/Modules/Agents/Services/HeadProgressService.php';
        $progressService = new HeadProgressService(getDB());
        try { $progressService->snapshot(); } catch (Throwable $ignored) { /* progress still reads without it */ }
        $progress = $progressService->weekly(12);
        $history = $progressService->history(28);
        require_once APP_ROOT . '/Modules/Agents/Services/ReceiptReaderTrend.php';
        $readerTrend = ReceiptReaderTrend::series(ReceiptReaderTrend::load(getDB(), 120));
    } else {
        require_once APP_ROOT . '/Modules/Agents/Services/AgentStudioService.php';
        $studio = new AgentStudioService(getDB());
        $ready = $studio->readiness();
        $switches = $studio->switches();
        $overview = $studio->overview();
        $evals = $studio->evals();
        $pick = strtolower((string)($_GET['head'] ?? ''));
        if ($pick !== '' && isset($overview[$pick])) {
            $detail = $overview[$pick] + [
                'skill_rows' => SkillRegistry::forHead($pick),
                'triggers'   => $studio->triggers($pick),
                'autonomy'   => $studio->autonomy($pick),
                'tasks'      => $studio->openTasks($pick),
                'activity'   => $studio->activity($pick),
                'cost'       => $studio->cost($pick),
            ];
        }
    }
} catch (Throwable $ex) {
    error_log('Agent Studio: ' . $ex->getMessage());
    $error = 'The Studio could not load. The error is in the server log.';
}
$missing = array_keys(array_filter($ready, static fn($ok) => !$ok));
$usd = static fn($v): string => $v > 0 ? '$' . number_format((float)$v, $v < 1 ? 3 : 2) : '—';
// Progress tab: a computed zero is a real $0.00; only "not recorded" is a dash.
$money = static fn($v): string => $v === null ? '—' : '$' . number_format((float)$v, (float)$v > 0 && (float)$v < 1 ? 3 : 2);
$when = static fn($t): string => $t ? date('M j, g:i a', strtotime((string)$t)) : '—';

$pageTitle = 'Agent Studio';
$activePage = 'agents';
?>
<?php include 'includes/appstack_head.php'; ?>

<div class="mw-ag-page">
  <div class="mw-ag-head">
    <h1 class="h3 mb-1">Agent Studio</h1>
    <div class="text-muted">Your AI office: who they are, what they may do on their own, what they are working on and what they cost. Read-only.</div>
  </div>

  <nav class="mw-ag-tabs" aria-label="Agent Studio views">
    <a class="<?= $view === 'heads' ? 'is-active' : '' ?>" href="?">Heads</a>
    <a class="<?= $view === 'progress' ? 'is-active' : '' ?>" href="?view=progress">Progress</a>
  </nav>

  <?php if ($error): ?><div class="alert alert-danger"><?= $e($error) ?></div><?php endif; ?>

  <?php if ($view === 'progress'): if ($progress): ?>
    <p class="text-muted">How each head is getting on, week by week. Weeks start Monday; this week is not finished yet. Numbers come straight from what each head recorded — a blank means nothing was recorded.</p>
    <div class="mw-hp-grid">
      <?php foreach ($progress['heads'] as $slug => $head):
        $headline = HeadProgressService::headline($slug, $head['metrics']);
        $headlineKeys = ['penny' => 'right_first_time', 'sam' => 'won', 'otto' => 'answered', 'mia' => 'sent', 'yui' => 'sent', 'charlie' => 'ai_calls', 'ada' => 'ai_calls'];
        $mainValues = $head['metrics'][$headlineKeys[$slug]]['values'];
        $points = HeadProgressService::sparkline($mainValues);
        $lastWeekIndex = count($progress['weeks']) - 1;
        $calls = (int)($head['metrics']['ai_calls']['values'][$lastWeekIndex] ?? 0);
        $cost = (float)($head['metrics']['ai_cost']['values'][$lastWeekIndex] ?? 0);
      ?>
        <a class="mw-hp-card" href="#hp-<?= $e($slug) ?>">
          <div class="mw-hp-person"><img src="/crm/img/heads/<?= $e($slug) ?>.jpg" alt="" width="40" height="40"><span><strong><?= $e($head['name']) ?></strong><small><?= $e($head['role']) ?></small></span></div>
          <div class="mw-hp-big"><?= $e($headline['value'] ?? '—') ?></div>
          <p><?= $e($headline['sentence']) ?></p>
          <?php if ($points !== ''): ?><svg class="mw-hp-spark" viewBox="0 0 120 28" aria-hidden="true"><polyline points="<?= $e($points) ?>"></polyline></svg><?php endif; ?>
          <small class="text-muted">AI this week: <?= $e(number_format($calls)) ?> requests, <?= $e($money($cost)) ?></small>
        </a>
      <?php endforeach; ?>
    </div>

    <?php foreach ($progress['heads'] as $slug => $head): ?>
      <section class="card mw-hp-section" id="hp-<?= $e($slug) ?>">
        <div class="card-header mw-hp-person"><img src="/crm/img/heads/<?= $e($slug) ?>.jpg" alt="" width="40" height="40"><span><strong><?= $e($head['name']) ?></strong><small><?= $e($head['role']) ?></small></span></div>
        <?php if ($slug === 'penny' && $readerTrend): $rt = $readerTrend; $W = 320; $H = 120; ?>
        <div class="mw-rr">
          <div class="mw-rr-head"><strong>Receipt reader accuracy</strong>
            <small class="text-muted">Photo reader against the old reader, night by night, on receipts you approved. The dashed lines are where the old reader started (<?= $e(ReceiptReaderTrend::BASELINE_RECEIPTS) ?> receipts, <?= $e(date('M j', strtotime(ReceiptReaderTrend::BASELINE_DATE))) ?>).</small></div>
          <?php if (count($rt['dates']) >= 1): ?>
          <div class="mw-rr-charts">
            <?php foreach ([['Totals right', 'rules_total', 'photo_total', ReceiptReaderTrend::BASELINE_TOTAL_PCT], ['Vendor names right', 'rules_vendor', 'photo_vendor', ReceiptReaderTrend::BASELINE_VENDOR_PCT]] as [$label, $rk, $pk, $base]): ?>
            <figure class="mw-rr-fig">
              <figcaption><?= $e($label) ?></figcaption>
              <svg class="mw-rr-svg" viewBox="0 0 <?= $W ?> <?= $H ?>" role="img" aria-label="<?= $e($label) ?>, old reader and photo reader over time">
                <line class="mw-rr-grid" x1="0" y1="<?= ReceiptReaderTrend::y(100, $H) ?>" x2="<?= $W ?>" y2="<?= ReceiptReaderTrend::y(100, $H) ?>"></line>
                <line class="mw-rr-grid" x1="0" y1="<?= ReceiptReaderTrend::y(50, $H) ?>" x2="<?= $W ?>" y2="<?= ReceiptReaderTrend::y(50, $H) ?>"></line>
                <line class="mw-rr-base" x1="0" y1="<?= ReceiptReaderTrend::y($base, $H) ?>" x2="<?= $W ?>" y2="<?= ReceiptReaderTrend::y($base, $H) ?>"></line>
                <?php foreach (ReceiptReaderTrend::segments($rt[$rk], $W, $H) as $seg): ?><polyline class="mw-rr-line mw-rr-line--rules" points="<?= $e($seg) ?>"></polyline><?php endforeach; ?>
                <?php foreach (ReceiptReaderTrend::segments($rt[$pk], $W, $H) as $seg): ?><polyline class="mw-rr-line mw-rr-line--photo" points="<?= $e($seg) ?>"></polyline><?php endforeach; ?>
              </svg>
              <?php $lastRules = null; $lastPhoto = null; foreach ($rt[$rk] as $v) if ($v !== null) $lastRules = $v; foreach ($rt[$pk] as $v) if ($v !== null) $lastPhoto = $v; ?>
              <div class="mw-rr-legend"><span class="mw-rr-key mw-rr-key--photo"></span>Photo reader <?= $lastPhoto === null ? '—' : $e(number_format($lastPhoto, 1)) . '%' ?>
                <span class="mw-rr-key mw-rr-key--rules"></span>Old reader <?= $lastRules === null ? '—' : $e(number_format($lastRules, 1)) . '%' ?></div>
            </figure>
            <?php endforeach; ?>
          </div>
          <div class="mw-rr-facts text-muted">
            <?php if ($rt['photo_receipts'] > 0): ?>
              Photo reader has read <?= $e(number_format($rt['photo_receipts'])) ?> approved receipts.
              Cost per receipt <?= $e($rt['cost_per_receipt'] === null ? '—' : '$' . number_format((float)$rt['cost_per_receipt'], 4)) ?>.
              Second look by the stronger model: <?= $e($rt['escalated_pct'] === null ? '—' : number_format((float)$rt['escalated_pct'], 1) . '%') ?> of receipts.
              <?php if ($rt['failed'] > 0): ?>Reads that failed: <?= $e((string)$rt['failed']) ?>.<?php endif; ?>
              <?php if ($rt['disagreements']): ?><br>Where the old reader disagreed: <?= $e(implode('; ', array_map(static fn($k, $n) => $k . ' (' . $n . ')', array_keys($rt['disagreements']), $rt['disagreements']))) ?>.<?php endif; ?>
            <?php else: ?>
              The photo reader has not read an approved receipt yet. Its line starts the night after the first one is approved. It is shown as soon as there is data; the old reader's line is its nightly score on all approved receipts.
            <?php endif; ?>
          </div>
          <?php else: ?><div class="mw-hp-empty text-muted">No nightly scores yet.</div><?php endif; ?>
        </div>
        <?php endif; ?>
        <?php
          // Weeks before this head's records begin are left out rather than shown as 0 (firstActiveWeek).
          $from = HeadProgressService::firstActiveWeek($head['metrics']);
          $lastWeek = count($progress['weeks']) - 1;
          $emptyLabels = []; $rows = [];
          foreach ($head['metrics'] as $metric) {
              if (array_sum(array_map(static fn($v) => abs((float)($v ?? 0)), $metric['values'])) > 0) { $rows[] = $metric; } else { $emptyLabels[] = $metric['label']; }
          }
        ?>
        <?php if ($rows): ?>
        <div class="table-responsive"><table class="table table-sm mb-0 mw-hp-table"><thead><tr><th>Week starting</th>
          <?php foreach ($progress['weeks'] as $i => $week): if ($i < $from) continue; ?><th class="text-right <?= $i === $lastWeek ? 'mw-hp-partial' : '' ?>"><?= $i === $lastWeek ? 'This week' : $e(date('M j', strtotime($week))) ?></th><?php endforeach; ?>
        </tr></thead><tbody>
        <?php foreach ($rows as $metric): ?>
          <tr><th><span><?= $e($metric['label']) ?></span><small><?= $e($metric['how']) ?></small></th>
          <?php foreach ($metric['values'] as $i => $value):
            if ($i < $from) continue;
            $shown = '—';
            if ($value !== null) {
                if ($metric['format'] === 'usd') { $shown = $money((float)$value); }
                elseif ($metric['format'] === 'pct') { $shown = number_format((float)$value) . '%'; }
                else { $shown = number_format((float)$value); }
            }
          ?><td class="text-right <?= $i === $lastWeek ? 'mw-hp-partial' : '' ?>"><?= $e($shown) ?></td><?php endforeach; ?></tr>
        <?php endforeach; ?>
        </tbody></table></div>
        <?php if ($from > 0): ?><div class="mw-hp-empty text-muted">Records begin the week of <?= $e(date('M j', strtotime($progress['weeks'][$from]))) ?>; earlier weeks are left out.</div><?php endif; ?>
        <?php endif; ?>
        <?php if ($emptyLabels): ?><div class="mw-hp-empty text-muted">Nothing recorded yet: <?= $e(implode(', ', $emptyLabels)) ?>.</div><?php endif; ?>

        <?php $dates = array_slice($history['dates'] ?? [], -14); $snapshots = $history['heads'][$slug] ?? []; ?>
        <?php if (count($dates) >= 2): ?>
          <div class="table-responsive"><table class="table table-sm mb-0 mw-hp-table mw-hp-daily"><thead><tr><th>Daily count</th><?php foreach ($dates as $date): ?><th class="text-right"><?= $e(date('M j', strtotime($date))) ?></th><?php endforeach; ?></tr></thead><tbody>
          <?php foreach ($snapshots as $key => $byDate): ?><tr><th><?= $e(HeadProgressService::snapshotLabel($key)) ?></th><?php foreach ($dates as $date): $value = $byDate[$date] ?? null; ?><td class="text-right"><?= $value === null ? '—' : $e($key === 'quotes_out_amount' ? $money($value) : number_format($value)) ?></td><?php endforeach; ?></tr><?php endforeach; ?>
          </tbody></table></div>
        <?php else: ?><div class="mw-hp-empty text-muted">Daily counts start <?= $e(date('M j', strtotime((string)($history['first'] ?? date('Y-m-d'))))) ?> and build up from there.</div><?php endif; ?>
      </section>
    <?php endforeach; ?>
  <?php endif; ?>
  <?php else: ?>

  <?php if ($missing): ?>
    <div class="alert alert-warning">Not set up yet: <?= $e(implode(', ', $missing)) ?>. Run those migrations in Database &rsaquo; Migrations and the matching sections fill in.</div>
  <?php endif; ?>

  <?php if ($switches): ?>
  <div class="mw-ada-tally">
    <span class="mw-ada-chip is-<?= $switches['kill_all'] ? 'red' : 'green' ?>"><span class="mw-ada-dot"></span><?= $switches['kill_all'] ? 'All heads switched off' : 'All heads on' ?></span>
    <?php foreach ($switches['killed_heads'] as $h): ?>
      <span class="mw-ada-chip is-red"><span class="mw-ada-dot"></span><?= $e(ucfirst($h)) ?> switched off</span>
    <?php endforeach; ?>
    <span class="mw-ada-chip is-<?= $switches['enforcing'] ? 'green' : 'amber' ?>"><span class="mw-ada-dot"></span><?= $switches['enforcing'] ? 'Autonomy limits enforced' : 'Autonomy limits recorded only (shadow)' ?></span>
  </div>
  <?php endif; ?>

  <div class="card">
    <div class="table-responsive">
      <table class="table table-sm mb-0 mw-ag-table">
        <thead><tr><th>Head</th><th class="text-right">Skills</th><th class="text-right">Open tasks</th><th class="text-right">Needs you</th><th class="text-right">30-day AI calls</th><th class="text-right">30-day cost</th><th>Last action</th></tr></thead>
        <tbody>
        <?php foreach ($overview as $slug => $o): ?>
          <tr class="<?= $detail && $detail['slug'] === $slug ? 'mw-ag-picked' : '' ?>">
            <td>
              <a class="mw-ag-who" href="?head=<?= $e($slug) ?>">
                <img src="/crm/img/heads/<?= $e($slug) ?>.jpg" alt="" width="32" height="32">
                <span><strong><?= $e($o['name']) ?></strong><small><?= $e($o['role']) ?></small></span>
              </a>
            </td>
            <td class="text-right"><?= (int)$o['skills'] ?></td>
            <td class="text-right"><?= (int)$o['open_tasks'] ?></td>
            <td class="text-right"><?= (int)$o['waiting'] + (int)$o['failed'] ?: '—' ?></td>
            <td class="text-right"><?= (int)$o['calls'] ?: '—' ?></td>
            <td class="text-right"><?= $e($usd($o['cost_usd'])) ?></td>
            <td><?= $e($when($o['last_action'])) ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>

  <?php if ($detail): $d = $detail; ?>
  <div class="mw-ag-detail">
    <div class="mw-ada-page-head">
      <img src="/crm/img/heads/<?= $e($d['slug']) ?>.jpg" alt="<?= $e($d['name']) ?>" width="64" height="64">
      <div><h2 class="h4 mb-1"><?= $e($d['name']) ?></h2><div class="text-muted"><?= $e($d['role']) ?></div></div>
    </div>

    <div class="card"><div class="card-header"><h5 class="card-title mb-0">Responsible for</h5></div>
      <ul class="mw-ag-list"><?php foreach ($d['responsibilities'] as $r): ?><li><?= $e($r) ?></li><?php endforeach; ?></ul></div>

    <div class="card"><div class="card-header"><h5 class="card-title mb-0">Skills</h5></div>
      <div class="table-responsive"><table class="table table-sm mb-0 mw-ag-table">
        <thead><tr><th>Skill</th><th>What it does</th><th>How</th><th>Gated by</th><th>Eval</th></tr></thead><tbody>
        <?php foreach ($d['skill_rows'] as $k): $ev = $k['eval'] ? ($evals[$k['eval']] ?? null) : null; ?>
          <tr><td><?= $e($k['name']) ?> <small class="text-muted">v<?= (int)$k['version'] ?></small></td><td><?= $e($k['purpose']) ?></td>
              <td><?= $k['deterministic'] ? 'Rules' : 'AI draft' ?></td><td><?= $e($k['action'] ?? '—') ?></td>
              <td><?= $ev ? $e(rtrim(rtrim(number_format($ev['score'], 1), '0'), '.')) . '% of ' . (int)$ev['cases'] : ($k['eval'] ? 'not run yet' : '—') ?></td></tr>
        <?php endforeach; ?>
        </tbody></table></div></div>

    <div class="card"><div class="card-header"><h5 class="card-title mb-0">What may it do on its own?</h5></div>
      <?php if ($d['autonomy']): ?>
      <div class="table-responsive"><table class="table table-sm mb-0 mw-ag-table"><thead><tr><th>Action</th><th>Level</th><th></th></tr></thead><tbody>
        <?php foreach ($d['autonomy'] as $a): ?>
          <tr><td><?= $e($a['action']) ?></td><td><span class="mw-ag-level is-<?= (int)$a['level'] ?>"><?= (int)$a['level'] ?></span> <?= $e($a['label']) ?></td><td class="text-muted"><?= $a['default'] ? 'default' : 'set by you' ?></td></tr>
        <?php endforeach; ?></tbody></table></div>
      <?php else: ?><div class="card-body text-muted">Nothing here changes anything. <?= $e($d['name']) ?> reads and reports.</div><?php endif; ?></div>

    <div class="card"><div class="card-header"><h5 class="card-title mb-0">Wakes up on</h5></div>
      <div class="table-responsive"><table class="table table-sm mb-0 mw-ag-table"><thead><tr><th>Scheduled job</th><th>Last run</th><th>Result</th></tr></thead><tbody>
        <?php foreach ($d['triggers'] as $t): ?>
          <tr><td><?= $e($t['key']) ?></td><td><?= $e($when($t['ran_at'])) ?></td><td><?= $e($t['status'] ? $t['status'] . ($t['summary'] ? ' — ' . mb_substr((string)$t['summary'], 0, 90) : '') : 'no run recorded') ?></td></tr>
        <?php endforeach; ?></tbody></table></div></div>

    <div class="card"><div class="card-header"><h5 class="card-title mb-0">Working on</h5></div>
      <?php if ($d['tasks']): ?><div class="table-responsive"><table class="table table-sm mb-0 mw-ag-table"><thead><tr><th>Task</th><th>State</th><th>Priority</th><th>Due</th></tr></thead><tbody>
        <?php foreach ($d['tasks'] as $t): ?>
          <tr><td><?= $e($t['title'] ?: $t['kind']) ?></td><td><?= $e(str_replace('_', ' ', $t['state'])) ?></td><td><?= $e($t['priority']) ?></td><td><?= $e($when($t['due_at'])) ?></td></tr>
        <?php endforeach; ?></tbody></table></div>
      <?php else: ?><div class="card-body text-muted">Nothing open.</div><?php endif; ?></div>

    <div class="card"><div class="card-header"><h5 class="card-title mb-0">Recent actions</h5></div>
      <?php if ($d['activity']): ?><div class="table-responsive"><table class="table table-sm mb-0 mw-ag-table"><thead><tr><th>When</th><th>Action</th><th>Result</th><th>Approved by</th></tr></thead><tbody>
        <?php foreach ($d['activity'] as $a): ?>
          <tr><td><?= $e($when($a['created_at'])) ?></td><td><?= $e($a['action_key']) ?> <small class="text-muted"><?= $e($a['entity_type'] . ' ' . $a['entity_id']) ?></small></td>
              <td><?= $e($a['decision']) ?><?= $a['result'] ? ' — ' . $e(mb_substr((string)$a['result'], 0, 90)) : '' ?></td><td><?= $e($a['approver'] ?? '—') ?></td></tr>
        <?php endforeach; ?></tbody></table></div>
      <?php else: ?><div class="card-body text-muted">No actions recorded yet.</div><?php endif; ?></div>

    <div class="card"><div class="card-header"><h5 class="card-title mb-0">AI cost, last 30 days</h5></div>
      <?php if ($d['cost']): ?><div class="table-responsive"><table class="table table-sm mb-0 mw-ag-table"><thead><tr><th>Skill</th><th>Model</th><th class="text-right">Calls</th><th class="text-right">Problems</th><th class="text-right">Cost</th></tr></thead><tbody>
        <?php foreach ($d['cost'] as $c): ?>
          <tr><td><?= $e($c['skill']) ?></td><td><?= $e($c['model']) ?></td><td class="text-right"><?= (int)$c['calls'] ?></td><td class="text-right"><?= (int)$c['problems'] ?: '—' ?></td><td class="text-right"><?= $e($usd((float)$c['usd'])) ?></td></tr>
        <?php endforeach; ?></tbody></table></div>
      <?php else: ?><div class="card-body text-muted">No AI calls recorded.</div><?php endif; ?></div>
  </div>
  <?php endif; ?>
  <?php endif; ?>
</div>

<?php include 'includes/appstack_footer.php'; ?>
