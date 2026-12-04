<?php
/**
 * Problem reports — read-only list of what people sent from inside the app, grouped by fault (Settings area).
 * Owner/manager only (settings.edit, the key Settings uses). No form and no action here, so no CSRF token is needed;
 * status changes happen during triage, not on this page. Notes and people are never shown: the list is scrubbed
 * technical data. Report text is untrusted: every value is escaped with h() and shown as plain text.
 * Logic: app/Modules/AppReports/Services/AppReportService.php.
 */
require_once __DIR__ . '/../loginAuth/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once APP_ROOT . '/Modules/AppReports/Services/AppReportService.php';   // APP_ROOT is public_html/app on production, app/ in the repo (a relative path only works in the repo)

requireLogin();
$user = getCurrentUser();
requirePermission('settings.edit');

$pageTitle = 'Problem reports';
$activePage = 'settings';

if (!function_exists('h')) { function h($s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); } }

$status = (string)($_GET['status'] ?? 'new');
if (!in_array($status, AppReportService::STATUSES, true)) $status = 'new';
$platform = (string)($_GET['platform'] ?? '');
if (!in_array($platform, AppReportService::PLATFORMS, true)) $platform = '';
$limit = ((int)($_GET['limit'] ?? 50)) >= 200 ? 200 : 50;

$loadError = false; $counts = array_fill_keys(AppReportService::STATUSES, 0); $groups = []; $last = null;
try {
    $svc = new AppReportService(getDB());
    $counts = $svc->statusCounts();
    $last = $svc->lastReceived();
    $groups = $svc->digest($status, $platform, '', $limit + 1);
} catch (Throwable $e) {
    error_log('problem-reports page: ' . $e->getMessage());
    $loadError = true;
}
$more = count($groups) > $limit;
$groups = array_slice($groups, 0, $limit);

// Times are stored in UTC; show them in the business's own time zone.
$tz = new DateTimeZone(date_default_timezone_get());
$when = static function (?string $utc) use ($tz): string {
    if (!$utc) return '';
    try { $d = new DateTime($utc, new DateTimeZone('UTC')); $d->setTimezone($tz); return $d->format('M j, g:i a'); } catch (Throwable $e) { return ''; }
};
$ago = static function (?string $utc): string {
    if (!$utc) return '';
    $s = max(0, time() - (int)strtotime($utc . ' UTC'));
    if ($s < 3600) return max(1, intdiv($s, 60)) . ' min ago';
    if ($s < 86400) return intdiv($s, 3600) . ' h ago';
    $d = intdiv($s, 86400);
    return $d . ($d === 1 ? ' day ago' : ' days ago');
};
$url = static function (array $q) use ($status, $platform): string {
    $q = $q + ['status' => $status, 'platform' => $platform];
    return '/crm/problem-reports_appstack.php?' . http_build_query(array_filter($q, static function ($v) { return $v !== '' && $v !== null; }));
};
$statusLabels = ['new' => 'New', 'triaged' => 'Triaged', 'fixed' => 'Fixed', 'dismissed' => 'Dismissed'];
$platformLabels = ['android' => 'Android', 'ios' => 'iPhone'];
?>
<?php include 'includes/appstack_head.php'; ?>

          <div class="mw-page-header">
            <div class="mw-page-header-left">
              <h1 class="mw-page-title">Problem reports</h1>
              <p class="mw-page-subtitle">What people sent from inside the app, grouped by the fault behind it.</p>
            </div>
          </div>

          <p class="mw-rpt-last">
            <?php if ($last): ?>Last report received: <strong><?= h($when($last)) ?></strong> (<?= h($ago($last)) ?>).
            <?php else: ?>No report has been received yet.<?php endif; ?>
          </p>

<?php if ($loadError): ?>
          <div class="mw-empty-state"><p>The reports could not be loaded just now. Try again in a minute.</p></div>
<?php else: ?>
          <div class="mw-stats-row">
<?php foreach ($statusLabels as $key => $label): ?>
            <a class="mw-stat-link" href="<?= h($url(['status' => $key, 'limit' => ''])) ?>"<?= $key === $status ? ' aria-current="page"' : '' ?>>
              <div class="mw-stat-card<?= $key === $status ? ' mw-rpt-current' : '' ?>">
                <div class="mw-stat-value"><?= (int)$counts[$key] ?></div>
                <div class="mw-stat-label"><?= h($label) ?></div>
              </div>
            </a>
<?php endforeach; ?>
          </div>

          <div class="mw-filter-tabs mw-rpt-tabs" aria-label="Platform">
            <a class="mw-filter-tab<?= $platform === '' ? ' active' : '' ?>" href="<?= h($url(['platform' => '', 'limit' => ''])) ?>">All</a>
<?php foreach ($platformLabels as $key => $label): ?>
            <a class="mw-filter-tab<?= $platform === $key ? ' active' : '' ?>" href="<?= h($url(['platform' => $key, 'limit' => ''])) ?>"><?= h($label) ?></a>
<?php endforeach; ?>
          </div>

<?php if (!$groups): ?>
          <div class="mw-empty-state">
            <p><?= $status === 'new' ? 'No new problem reports. When someone sends one from the app, it appears here.' : 'Nothing here with the status ' . h(strtolower($statusLabels[$status])) . '.' ?></p>
          </div>
<?php else: foreach ($groups as $g): ?>
          <details class="mw-rpt-group">
            <summary>
              <span class="mw-status-badge <?= $g['kind'] === 'crash' ? 'mw-rpt-crash' : 'mw-rpt-problem' ?>"><?= $g['kind'] === 'crash' ? 'Crash' : 'Problem' ?></span>
              <span class="mw-rpt-screen"><?= h($g['screen'] !== '' ? $g['screen'] : 'Screen not named') ?></span>
              <span class="mw-rpt-count"><?= (int)$g['count'] ?> <?= (int)$g['count'] === 1 ? 'report' : 'reports' ?></span>
              <span class="mw-rpt-meta"><?= h($platformLabels[$g['platform']] ?? $g['platform']) ?> · build <?= h(implode(', ', $g['builds']) ?: 'unknown') ?> · last <?= h($when($g['last_seen'])) ?></span>
            </summary>
            <div class="mw-rpt-body">
              <div class="mw-rpt-meta">First seen <?= h($when($g['first_seen'])) ?> · <?= (int)$g['people'] ?> <?= (int)$g['people'] === 1 ? 'person' : 'people' ?> · group <?= h(substr($g['hash'], 0, 10)) ?></div>
<?php if ($g['top_frames']): ?>
              <pre class="mw-rpt-frames"><?= h(implode("\n", $g['top_frames'])) ?></pre>
<?php else: ?>
              <div class="mw-rpt-meta">No stack came with this report.</div>
<?php endif; ?>
            </div>
          </details>
<?php endforeach; endif; ?>
<?php if ($more): ?>
          <p><a class="mw-filter-tab" href="<?= h($url(['limit' => '200'])) ?>">Show more</a></p>
<?php endif; ?>
<?php endif; ?>

          <p class="mw-rpt-note">Shown as plain text, exactly as the app sent it after emails, phone numbers and tokens were removed. Notes stay out of this page. Status is set during triage, not here.</p>

<?php include 'includes/appstack_footer.php'; ?>
