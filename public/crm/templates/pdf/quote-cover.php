<?php
if (!function_exists('_idFromName') && defined('APP_ROOT')) { require_once APP_ROOT . '/Services/Messaging/IdentityMail.php'; }
/**
 * Cover page for a client's quotes — rendered by PdfGenerator::coverPdfBytes().
 * Variables: $cover (['client'=>string,'date'=>string,'intro','closing','sections'=>[...]]), $brand, $projectRoot.
 * Outputs HTML for mPDF — NOT an AppStack page.
 */
$esc = static fn($s) => htmlspecialchars((string)($s ?? ''), ENT_QUOTES, 'UTF-8');
$para = static fn($s) => nl2br(htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'));
$money = static fn($n) => '$' . number_format((float)$n, 2);

// Logo: the business's own (TenantBrand), the Mowology file only for the default brand. mPDF needs file paths.
$logoFile = '';
if (!empty($brand['useDefaultLogo'])) {
    $root = $projectRoot ?? dirname(__DIR__, 3);
    foreach ([$root . '/public/assets/img/logo/mowology-logo.jpg', $root . '/assets/img/logo/mowology-logo.jpg', dirname(__DIR__, 3) . '/public/assets/img/logo/mowology-logo.jpg'] as $__p) {
        if (file_exists($__p)) { $logoFile = $__p; break; }
    }
} elseif (!empty($brand['logoFile'])) {
    $logoFile = (string)$brand['logoFile'];
}
$__idb = BusinessIdentity::get();
$contactLines = array_filter([$__idb['phone'] ?? '', $__idb['email'] ?? '', preg_replace('#^https?://#', '', _idSiteUrl())]);
?>
<style>
    body { font-family: Helvetica, Arial, sans-serif; color:#1a1a1a; font-size:10.5pt; line-height:1.55; }
    .brand-name { font-size:16pt; font-weight:bold; color:#2D8659; }
    .brand-info { font-size:8.5pt; color:#64748b; line-height:1.6; }
    .doc-title { font-size:20pt; font-weight:bold; color:#0D3B2E; margin-top:26px; }
    .meta { font-size:9.5pt; color:#64748b; margin-bottom:14px; }
    .intro { margin:10px 0 18px; }
    .prop { margin-top:14px; border-top:2px solid #2D8659; padding-top:8px; page-break-inside:avoid; }
    .prop-head { font-size:12pt; font-weight:bold; color:#0D3B2E; }
    .prop-quote { font-size:9.5pt; color:#64748b; margin:2px 0 6px; }
    .notes { font-size:10pt; margin-top:4px; }
    .nonotes { font-size:9.5pt; color:#94a3b8; font-style:italic; }
    .closing { margin-top:24px; }
<?php if (!empty($brand['primary'])) { echo TenantBrand::css($brand, 'quote'); } ?>
</style>

<table width="100%" cellpadding="0" cellspacing="0"><tr><td valign="top">
    <?php if ($logoFile): ?>
        <img src="<?= $esc($logoFile) ?>" alt="<?= $esc(_idFromName()) ?>" style="max-height:60px; margin-bottom:8px;">
    <?php endif; ?>
    <div class="brand-name"><?= $esc(strtoupper(_idFromName())) ?></div>
    <div class="brand-info"><?= $esc(implode('  ·  ', $contactLines)) ?></div>
</td></tr></table>

<div class="doc-title">Quotes for <?= $esc($cover['client']) ?></div>
<div class="meta"><?= $esc($cover['date']) ?></div>

<?php if ($cover['intro'] !== ''): ?><div class="intro"><?= $para($cover['intro']) ?></div><?php endif; ?>

<?php foreach ($cover['sections'] as $s): ?>
<div class="prop">
    <div class="prop-head"><?= $esc($s['heading']) ?></div>
    <?php if (!empty($s['quote_number'])): ?>
        <div class="prop-quote">Quote <?= $esc($s['quote_number']) ?><?= $s['quote_title'] !== '' ? ' &middot; ' . $esc($s['quote_title']) : '' ?><?= $s['total'] !== null ? ' &middot; Total ' . $esc($money($s['total'])) : '' ?></div>
    <?php endif; ?>
    <?php if ($s['notes'] !== ''): ?>
        <div class="notes"><?= $para($s['notes']) ?></div>
    <?php else: ?>
        <div class="nonotes">No notes for this property.</div>
    <?php endif; ?>
</div>
<?php endforeach; ?>

<?php if ($cover['closing'] !== ''): ?><div class="closing"><?= $para($cover['closing']) ?></div><?php endif; ?>
