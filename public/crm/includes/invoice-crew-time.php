<?php
/**
 * "Crew time on site" panel for an invoice linked to a visit.
 * One copy, used by invoices/create.php, edit.php and view.php.
 *
 * Set before including:
 *   $crewTimeVisitId  int   the visit the invoice is for (0 or unset → nothing is drawn)
 *   $crewTimeClass    string optional extra classes on the panel (default 'mb-3')
 * Needs $db (PDO) and APP_ROOT. The numbers come from InvoiceCrewTime::forVisit().
 * A failed lookup draws nothing rather than breaking the invoice page.
 */
require_once APP_ROOT . '/Modules/Invoices/Services/InvoiceCrewTime.php';

// An invoice made from "unbilled work" has the visit on its LINE, not on the invoice (INV-2026-0547, 2026-12-04):
// when the page gives the invoice id and no visit, use the lines' visit if they all name one and the same visit.
if (empty($crewTimeVisitId) && !empty($crewTimeInvoiceId)) {
    try {
        $lineVisits = $db->prepare("SELECT DISTINCT visit_id FROM invoice_line_items WHERE invoice_id = ? AND visit_id IS NOT NULL AND visit_id > 0 LIMIT 2");
        $lineVisits->execute([(int)$crewTimeInvoiceId]);
        $lineVisitIds = $lineVisits->fetchAll(PDO::FETCH_COLUMN);
        if (count($lineVisitIds) === 1) {
            $crewTimeVisitId = (int)$lineVisitIds[0];
        }
    } catch (Throwable $e) {
        error_log('[invoice-crew-time] line visits for invoice ' . (int)$crewTimeInvoiceId . ': ' . $e->getMessage());
    }
}

$crewTime = null;
if (!empty($crewTimeVisitId)) {
    try {
        $crewTime = (new InvoiceCrewTime($db))->forVisit((int)$crewTimeVisitId);
    } catch (Throwable $e) {
        error_log('[invoice-crew-time] visit ' . (int)$crewTimeVisitId . ': ' . $e->getMessage());
        $crewTime = null;
    }
}
$crewTimeClass = $crewTimeClass ?? 'mb-3';

// Where the GPS pings say people were (already recorded; never feeds the timer or pay). A failed lookup draws nothing.
require_once APP_ROOT . '/Modules/Invoices/Services/SitePresence.php';
$sitePresence = null;
if (!empty($crewTimeVisitId)) {
    try {
        $sitePresence = (new SitePresence($db))->forVisit((int)$crewTimeVisitId);
    } catch (Throwable $e) {
        error_log('[invoice-site-presence] visit ' . (int)$crewTimeVisitId . ': ' . $e->getMessage());
        $sitePresence = null;
    }
}
?>
<?php if ($crewTime !== null): ?>
<?php $crewTimeShort = $crewTime !== null && $crewTime['has_time'] && $crewTime['on_site_minutes'] !== null && (int)$crewTime['on_site_minutes'] < 5 && empty($crewTime['running']); ?>
<div class="mw-crew-time<?php echo $crewTimeShort ? ' mw-crew-time-short' : ''; ?> <?php echo htmlspecialchars($crewTimeClass); ?>">
    <div class="mw-crew-time-label">Crew time on site</div>
    <?php if ($crewTime['has_time']): ?>
        <?php
        $crewTimeParts = [];
        if ($crewTime['arrived'] && $crewTime['left']) {
            $crewTimeParts[] = date('g:i a', strtotime($crewTime['arrived'])) . ' – ' . date('g:i a', strtotime($crewTime['left']));
        } elseif ($crewTime['running'] && $crewTime['arrived']) {
            $crewTimeParts[] = 'since ' . date('g:i a', strtotime($crewTime['arrived']));
        }
        if ($crewTime['on_site_minutes'] !== null) {
            $crewTimeParts[] = InvoiceCrewTime::formatMinutes((int)$crewTime['on_site_minutes']) . ' on site';
        }
        if ($crewTime['crew_count'] > 0) {
            $crewTimeParts[] = (int)$crewTime['crew_count'] . ' crew';
        }
        $crewTimeParts[] = InvoiceCrewTime::formatMinutes((int)$crewTime['crew_minutes']) . ' crew-time';
        $crewPeople = [];
        foreach ($crewTime['people'] as $person) {
            $crewPeople[] = $person['name'] . ' ' . InvoiceCrewTime::formatMinutes((int)$person['minutes']);
        }
        ?>
        <div class="mw-crew-time-main"><?php echo htmlspecialchars(implode(' · ', $crewTimeParts)); ?></div>
        <?php if (count($crewTime['people']) > 1): ?>
        <div class="mw-crew-time-people"><?php echo htmlspecialchars(implode(' · ', $crewPeople)); ?></div>
        <?php endif; ?>
        <?php if ($crewTimeShort): ?><span class="mw-crew-time-flag mw-crew-time-warn">Under 5 minutes recorded: the timer may not have been used, so don&rsquo;t price from time</span><?php endif; ?>
        <?php if ($crewTime['running']): ?><span class="mw-crew-time-flag">Timer still running</span><?php endif; ?>
        <?php if ($crewTime['estimated']): ?><span class="mw-crew-time-flag">Includes estimated time</span><?php endif; ?>
        <?php if ($crewTime['source'] === 'visit'): ?><span class="mw-crew-time-flag">From the visit record, no timers</span><?php endif; ?>
    <?php else: ?>
        <div class="mw-crew-time-main mw-crew-time-none">No crew time recorded for this visit.</div>
    <?php endif; ?>
    <?php if ($sitePresence !== null && ($sitePresence['has_presence'] || (int)$sitePresence['photos']['count'] > 0)): ?>
    <div class="mw-crew-time-presence">
        <?php if ($sitePresence['has_presence']): ?>
            <div class="mw-crew-time-main">On the property by GPS <?php echo htmlspecialchars(date('g:i a', strtotime($sitePresence['arrived'])) . ' – ' . date('g:i a', strtotime($sitePresence['left'])) . ' · ' . InvoiceCrewTime::formatMinutes((int)$sitePresence['span_minutes'])); ?></div>
            <div class="mw-crew-time-people"><?php
                $presencePeople = [];
                foreach ($sitePresence['people'] as $person) {
                    $presencePeople[] = $person['name'] . ' ' . InvoiceCrewTime::formatMinutes((int)$person['minutes']);
                }
                echo htmlspecialchars(implode(' · ', $presencePeople));
            ?></div>
        <?php endif; ?>
        <?php if ((int)$sitePresence['photos']['count'] > 0): ?>
            <div class="mw-crew-time-people"><?php
                echo htmlspecialchars((int)$sitePresence['photos']['count'] > 1
                    ? 'Before/after photos saved ' . date('g:i a', strtotime($sitePresence['photos']['first'])) . ' – ' . date('g:i a', strtotime($sitePresence['photos']['last']))
                    : 'Photo saved ' . date('g:i a', strtotime($sitePresence['photos']['first'])));
            ?></div>
        <?php endif; ?>
        <?php
        $presenceTimerMin = $crewTime['has_time'] ? (int)($crewTime['on_site_minutes'] ?? 0) : 0;
        if ($sitePresence['has_presence'] && empty($crewTime['running']) && SitePresence::timerFallsShort((int)$sitePresence['span_minutes'], $presenceTimerMin)): ?>
            <span class="mw-crew-time-flag mw-crew-time-warn">GPS puts people at the property much longer than the timer shows. Check before pricing from time</span>
        <?php endif; ?>
        <?php if ($sitePresence['has_presence'] && $sitePresence['method'] === 'radius'): ?>
            <span class="mw-crew-time-flag">Approximate: no arrival border, counted within <?php echo (int)$sitePresence['radius_m']; ?> m</span>
        <?php endif; ?>
    </div>
    <?php endif; ?>
</div>
<?php endif; ?>
