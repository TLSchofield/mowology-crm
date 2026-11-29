<?php
declare(strict_types=1);

/**
 * /public/api/legal.php?doc=terms|privacy — the legal texts as data, for the phone app's in-app reader (2026-11-29).
 * Public and read-only: the same words the websites show, no account data. 200 {title, version, effective, sections[]}.
 * 400 any other doc · 405 not GET.
 */
if (!defined('APP_ROOT')) {
    $__dir = __DIR__;
    for ($__i = 0; $__i < 6; $__i++) {
        $__dir = dirname($__dir);
        if (is_file($__dir . '/app/Core/paths.php')) { require_once $__dir . '/app/Core/paths.php'; break; }
    }
    unset($__dir, $__i);
}
require_once APP_ROOT . '/Core/config.php';
require_once APP_ROOT . '/Core/LegalDoc.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: public, max-age=300');
header('X-Content-Type-Options: nosniff');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') { http_response_code(405); echo json_encode(['error' => 'Method not allowed']); exit; }
$doc = (string)($_GET['doc'] ?? '');
if (!in_array($doc, ['terms', 'privacy'], true)) { http_response_code(400); echo json_encode(['error' => 'Unknown document']); exit; }

$legalDir = (defined('PUBLIC_ROOT') ? PUBLIC_ROOT : dirname(__DIR__)) . '/includes/legal';
require_once $legalDir . '/ittai-legal.php';
$ittaiPrivacyHref = '/ittai-privacy.php';
ob_start();
require $legalDir . ($doc === 'terms' ? '/ittai-terms-body.php' : '/ittai-privacy-body.php');
$html = (string)ob_get_clean();

echo json_encode(LegalDoc::fromHtml(
    $html,
    $doc === 'terms' ? 'Terms of Service' : 'Privacy Policy',
    $doc === 'terms' ? TERMS_VERSION : '',   // the privacy text is dated, not versioned
    html_entity_decode($doc === 'terms' ? TERMS_EFFECTIVE : ITTAI_PRIVACY_EFFECTIVE, ENT_QUOTES, 'UTF-8')
), JSON_UNESCAPED_UNICODE);
