<?php
/**
 * Snap recorder — read-only numbers on how the receipt camera finds the slip, by condition (Settings area).
 * Owner/manager only (settings.edit, the key Settings uses). No form and no action here, so no CSRF token is needed.
 * Numbers only: the table holds counts, rates and times, never a picture, name, vendor or amount. Every rate shows the
 * number of snaps behind it, and a group under 30 snaps is marked as a small sample.
 * Logic: app/Modules/SnapCases/Services/SnapCaseService.php. Rows older than 180 days are deleted by a nightly cron.
 */
require_once __DIR__ . '/../loginAuth/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once APP_ROOT . '/Modules/SnapCases/Services/SnapCaseService.php';

requireLogin();
$user = getCurrentUser();
requirePermission('settings.edit');

$pageTitle = 'Snap recorder';
$activePage = 'settings';

if (!function_exists('h')) { function h($s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); } }

$groupLabels = ['surface_class' => 'Surface', 'light_class' => 'Light', 'device_class' => 'Device', 'shot_kind' => 'How it was shot', 'outcome' => 'Outcome'];
$valueLabels = ['_all' => 'All snaps', 'dark' => 'Dark', 'light' => 'Light', 'mid' => 'Mid', 'busy' => 'Busy', 'dim' => 'Dim',
    'normal' => 'Normal', 'bright' => 'Bright', 'phone' => 'Phone', 'tablet' => 'Tablet', 'unknown' => 'Not known',
    'auto' => 'Auto', 'shutter' => 'Shutter', 'take_anyway' => 'Take anyway', 'shadow_would' => 'Shutter (camera silent)',
    'kept' => 'Kept', 'deleted' => 'Deleted', 'retaken_10s' => 'Retaken within 10 s', 'filed' => 'Filed'];
$groupBy = (string)($_GET['by'] ?? 'surface_class');
if (!isset($groupLabels[$groupBy])) $groupBy = 'surface_class';
$days = in_array((int)($_GET['days'] ?? 0), [7, 30, 90], true) ? (int)$_GET['days'] : 0;   // 0 = everything kept (180 days)

// "All businesses" is for staff on the original business only: it merges each business's own counts, never rows.
$canPool = Tenant::isDefault();
$scope = ($canPool && (string)($_GET['scope'] ?? '') === 'all') ? 'all' : 'this';
$pooled = null;
$loadError = false; $summary = []; $over = ['total' => 0, 'last_received' => null];
try {
    $svc = new SnapCaseService(getDB());
    $over = $svc->overview();
    $sinceTs = $days > 0 ? gmdate('Y-m-d H:i:s', time() - $days * 86400) : '';
    if ($scope === 'all') {
        $pooled = SnapCaseService::pool(Tenant::registeredKeys() ? array_merge([Tenant::DEFAULT], Tenant::registeredKeys()) : [Tenant::DEFAULT],
            static function (string $key): PDO { return $key === Tenant::DEFAULT ? getDB() : Database::forBusiness($key); }, $groupBy, $sinceTs);
        $summary = $pooled['stats'];
    } else {
        $summary = $svc->summary($groupBy, $sinceTs);
    }
} catch (Throwable $e) {
    error_log('snap-cases page: ' . $e->getMessage());
    $loadError = true;
}

$tz = new DateTimeZone(date_default_timezone_get());
$when = static function (?string $utc) use ($tz): string {
    if (!$utc) return '';
    try { $d = new DateTime($utc, new DateTimeZone('UTC')); $d->setTimezone($tz); return $d->format('M j, g:i a'); } catch (Throwable $e) { return ''; }
};
$url = static function (array $q) use ($groupBy, $days, $scope): string {
    $q = $q + ['by' => $groupBy, 'days' => $days ?: '', 'scope' => $scope === 'all' ? 'all' : ''];
    return '/crm/snap-cases_appstack.php?' . http_build_query(array_filter($q, static function ($v) { return $v !== '' && $v !== null; }));
};
// "62% (of 140)": the rate and the number behind it, or a dash when nothing is behind it.
$rate = static function (?float $r, int $n): string {
    return $r === null ? '–' : round($r * 100) . '% (of ' . $n . ')';
};
$secs = static function (?float $ms, int $n): string {
    return $ms === null ? '–' : number_format($ms / 1000, 1) . ' s (of ' . $n . ')';
};
$signedSecs = static function (?float $ms, int $n): string {
    return $ms === null ? '–' : ($ms >= 0 ? '+' : '−') . number_format(abs($ms) / 1000, 1) . ' s (of ' . $n . ')';
};
$blockerLabels = ['outline' => 'No outline', 'big_edge' => 'Touching edge', 'big_bar' => 'Touching bar', 'small' => 'Too small', 'move' => 'Moving', 'wait' => 'Waiting', 'rearm' => 'Re-arm', 'full' => 'Full'];
$readerFields = ['total' => 'Total', 'date' => 'Date', 'vendor' => 'Vendor', 'tax' => 'Tax', 'line_count' => 'Lines'];
?>
<?php include 'includes/appstack_head.php'; ?>

          <div class="mw-page-header">
            <div class="mw-page-header-left">
              <h1 class="mw-page-title">Snap recorder</h1>
              <p class="mw-page-subtitle">How well the receipt camera finds the slip, by condition. Numbers only.</p>
            </div>
          </div>

          <p>
            <?php if ($over['last_received']): ?><strong><?= (int)$over['total'] ?></strong> snaps kept. Last one received <strong><?= h($when($over['last_received'])) ?></strong>.
            <?php else: ?>No snap has been received yet.<?php endif; ?>
          </p>

<?php if ($loadError): ?>
          <div class="mw-empty-state"><p>The numbers could not be loaded just now. Try again in a minute.</p></div>
<?php else: ?>
<?php if ($canPool): ?>
          <div class="mw-filter-tabs" aria-label="Which businesses">
            <a class="mw-filter-tab<?= $scope === 'this' ? ' active' : '' ?>" href="<?= h($url(['scope' => ''])) ?>">This business</a>
            <a class="mw-filter-tab<?= $scope === 'all' ? ' active' : '' ?>" href="<?= h($url(['scope' => 'all'])) ?>">All businesses (pooled)</a>
          </div>
<?php endif; ?>
          <div class="mw-filter-tabs" aria-label="Group by">
<?php foreach ($groupLabels as $key => $label): ?>
            <a class="mw-filter-tab<?= $groupBy === $key ? ' active' : '' ?>" href="<?= h($url(['by' => $key])) ?>"<?= $groupBy === $key ? ' aria-current="page"' : '' ?>><?= h($label) ?></a>
<?php endforeach; ?>
          </div>
          <div class="mw-filter-tabs" aria-label="Period">
            <a class="mw-filter-tab<?= $days === 0 ? ' active' : '' ?>" href="<?= h($url(['days' => ''])) ?>">All kept</a>
<?php foreach ([7 => '7 days', 30 => '30 days', 90 => '90 days'] as $d => $label): ?>
            <a class="mw-filter-tab<?= $days === $d ? ' active' : '' ?>" href="<?= h($url(['days' => $d])) ?>"><?= h($label) ?></a>
<?php endforeach; ?>
          </div>

<?php if (!$summary): ?>
          <div class="mw-empty-state"><p>Nothing recorded in this period. When people use the receipt camera, their numbers appear here.</p></div>
<?php else: ?>
          <div class="mw-table-card">
            <div class="table-responsive">
              <table class="mw-table">
                <caption class="sr-only">Snap numbers by <?= h(strtolower($groupLabels[$groupBy])) ?>; each rate shows how many snaps are behind it</caption>
                <thead>
                  <tr>
                    <th scope="col"><?= h($groupLabels[$groupBy]) ?></th>
                    <th scope="col">Snaps</th>
<?php if ($scope === 'all'): ?>
                    <th scope="col">Businesses</th>
<?php endif; ?>
                    <th scope="col">Camera would shoot</th>
                    <th scope="col">Time to shot</th>
                    <th scope="col">Camera vs person</th>
                    <th scope="col">Retaken within 10 s</th>
                    <th scope="col">Shot, no press within 3 s</th>
<?php foreach ($readerFields as $label): ?>
                    <th scope="col"><?= h($label) ?> kept as read</th>
<?php endforeach; ?>
                  </tr>
                </thead>
                <tbody>
<?php foreach ($summary as $key => $g): ?>
                  <tr>
                    <th scope="row"><?= h($valueLabels[$key] ?? $key) ?><?php if ($g['small']): ?> <span class="text-muted">(small sample)</span><?php endif; ?></th>
                    <td><?= (int)$g['n'] ?></td>
<?php if ($scope === 'all'): ?>
                    <td><?= (int)($g['businesses'] ?? 0) ?></td>
<?php endif; ?>
                    <td><?= h($rate($g['gate_rate'], $g['n'])) ?></td>
                    <td><?= h($secs($g['median_to_shot_ms'], $g['n_to_shot'])) ?></td>
                    <td><?= h($signedSecs($g['median_earlier_ms'], $g['n_earlier'])) ?></td>
                    <td><?= h($rate($g['retake_rate'], $g['n_outcome'])) ?></td>
                    <td><?= h($rate($g['false_fire_rate'], $g['n'])) ?></td>
<?php foreach ($readerFields as $f => $label): ?>
                    <td><?= h($rate($g['reader'][$f]['accept_rate'], $g['reader'][$f]['n'])) ?></td>
<?php endforeach; ?>
                  </tr>
<?php endforeach; ?>
                </tbody>
              </table>
            </div>
          </div>

          <h2 class="h5 mt-4">How often each blocker was seen</h2>
          <div class="mw-table-card">
            <div class="table-responsive">
              <table class="mw-table">
                <caption class="sr-only">Share of snaps in which each blocker was seen at least once</caption>
                <thead>
                  <tr>
                    <th scope="col"><?= h($groupLabels[$groupBy]) ?></th>
<?php foreach ($blockerLabels as $label): ?>
                    <th scope="col"><?= h($label) ?></th>
<?php endforeach; ?>
                  </tr>
                </thead>
                <tbody>
<?php foreach ($summary as $key => $g): ?>
                  <tr>
                    <th scope="row"><?= h($valueLabels[$key] ?? $key) ?></th>
<?php foreach ($blockerLabels as $b => $label): ?>
                    <td><?= h($rate($g['blockers'][$b]['rate'], $g['n'])) ?></td>
<?php endforeach; ?>
                  </tr>
<?php endforeach; ?>
                </tbody>
              </table>
            </div>
          </div>
<?php endif; ?>
<?php if ($pooled): ?>
          <p class="text-muted small">
            Pooled from <?= (int)$pooled['businesses'] ?> <?= (int)$pooled['businesses'] === 1 ? 'business' : 'businesses' ?>, each counted in its own database (no rows are copied).
<?php if ($pooled['by_business']): ?>
            Snaps by business: <?php $parts = []; foreach ($pooled['by_business'] as $b) $parts[] = h($b['business']) . ' ' . (int)$b['n']; echo implode(', ', $parts); ?>.
<?php endif; ?>
<?php if ($pooled['other']['businesses'] > 0): ?>
            Other (<?= (int)$pooled['other']['businesses'] ?> <?= (int)$pooled['other']['businesses'] === 1 ? 'business' : 'businesses' ?> with fewer than <?= (int)SnapCaseService::SMALL_BUSINESS ?> snaps)<?= $pooled['other']['n'] !== null ? ': ' . (int)$pooled['other']['n'] : '' ?>.
<?php endif; ?>
<?php if ($pooled['skipped'] > 0): ?>
            <?= (int)$pooled['skipped'] ?> could not be read.
<?php endif; ?>
          </p>
<?php endif; ?>
<?php endif; ?>

          <p class="text-muted small">Time to shot is the median from the first outline to the shot, to the nearest 0.1 s. Camera vs person: a plus means the camera would have shot that much before the person pressed the shutter. Retaken is of the snaps whose outcome is known. Nothing here is a picture, a name, a vendor or an amount, and rows are deleted after 180 days. A group under 30 snaps is shown but is too small to read as a trend. In the pooled view, a condition that only one business (or only the small ones together) has data for is left out.</p>

<?php include 'includes/appstack_footer.php'; ?>
