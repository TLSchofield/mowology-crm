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

$groupLabels = ['surface_class' => 'Surface', 'light_class' => 'Light', 'device_class' => 'Device'];
$valueLabels = ['_all' => 'All snaps', 'dark' => 'Dark', 'light' => 'Light', 'mid' => 'Mid', 'busy' => 'Busy', 'dim' => 'Dim',
    'normal' => 'Normal', 'bright' => 'Bright', 'phone' => 'Phone', 'tablet' => 'Tablet', 'unknown' => 'Not known'];
$groupBy = (string)($_GET['by'] ?? 'surface_class');
if (!isset($groupLabels[$groupBy])) $groupBy = 'surface_class';
$days = in_array((int)($_GET['days'] ?? 0), [7, 30, 90], true) ? (int)$_GET['days'] : 0;   // 0 = everything kept (180 days)

$loadError = false; $summary = []; $over = ['total' => 0, 'last_received' => null];
try {
    $svc = new SnapCaseService(getDB());
    $over = $svc->overview();
    $summary = $svc->summary($groupBy, $days > 0 ? gmdate('Y-m-d H:i:s', time() - $days * 86400) : '');
} catch (Throwable $e) {
    error_log('snap-cases page: ' . $e->getMessage());
    $loadError = true;
}

$tz = new DateTimeZone(date_default_timezone_get());
$when = static function (?string $utc) use ($tz): string {
    if (!$utc) return '';
    try { $d = new DateTime($utc, new DateTimeZone('UTC')); $d->setTimezone($tz); return $d->format('M j, g:i a'); } catch (Throwable $e) { return ''; }
};
$url = static function (array $q) use ($groupBy, $days): string {
    $q = $q + ['by' => $groupBy, 'days' => $days ?: ''];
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
<?php endif; ?>
<?php endif; ?>

          <p class="text-muted small">Time to shot is the median from the first outline to the shot. Camera vs person: a plus means the camera would have shot that much before the person pressed the shutter. Retaken is of the snaps whose outcome is known. Nothing here is a picture, a name, a vendor or an amount, and rows are deleted after 180 days. A group under 30 snaps is shown but is too small to read as a trend.</p>

<?php include 'includes/appstack_footer.php'; ?>
