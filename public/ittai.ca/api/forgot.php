<?php
declare(strict_types=1);

/**
 * https://ittai.ca/api/forgot.php — "send me a reset link" for a phone that does not yet know its business (2026-11-29).
 *
 * The directory has no users of its own. It passes the email to every business's /api/auth/forgot.php (each answers
 * for its own people, with its own throttle and its own sender) and says the same thing whatever they answered, so
 * nobody learns which business, if any, has that email. Each request is signed (X-Reset-Forward) so the businesses
 * count the PHONE's address in their hourly limits, not this server's.
 *
 * POST { "email" }  →  200 { "ok": true } for every well-formed address · 400 not an email · 405 not POST.
 */
define('ITTAI_DIRECTORY_MODE', true);

if (!defined('APP_ROOT')) {
    $__dir = __DIR__;
    for ($__i = 0; $__i < 6; $__i++) {
        $__dir = dirname($__dir);
        if (is_file($__dir . '/app/Core/paths.php')) { require_once $__dir . '/app/Core/paths.php'; break; }
    }
    unset($__dir, $__i);
}
require_once APP_ROOT . '/Core/config.php';
require_once APP_ROOT . '/Core/Auth/PhoneSignIn.php';
require_once APP_ROOT . '/Modules/Auth/Services/PasswordResetRequest.php';
require_once APP_ROOT . '/Modules/Auth/Services/ResetForwardThrottle.php';
require_once APP_ROOT . '/Modules/Auth/Services/ResetForwarder.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Method not allowed']);
    exit;
}
$body = json_decode(file_get_contents('php://input') ?: '{}', true);
$email = is_array($body) && isset($body['email']) ? strtolower(trim((string)$body['email'])) : '';
if (!PasswordResetRequest::validEmail($email)) {
    http_response_code(400);
    echo json_encode(['error' => 'Please enter a valid email address.']);
    exit;
}

/** Say "ok" now and do the rest after the reply, so how long it took never shows whether an email has a login. */
function resetReplyThenContinue(): void
{
    ignore_user_abort(true);
    echo json_encode(['ok' => true]);
    header('Content-Length: ' . ob_get_length());
    if (function_exists('fastcgi_finish_request')) { fastcgi_finish_request(); }
    else { while (ob_get_level() > 0) { @ob_end_flush(); } flush(); }
}

$ip = (string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
ob_start();
resetReplyThenContinue();
$master = defined('BLUEMOON_JWT_SECRET') ? (string)BLUEMOON_JWT_SECRET : '';
// The directory's own hourly limit (30 per phone address, 3 per email): over it, the phone still hears "ok" and nothing is forwarded.
$store = ResetForwardThrottle::privateFile($master);
if ($store === null) error_log('Reset forward: no private folder for the limit - nothing forwarded');
$allowed = $store !== null && ResetForwardThrottle::take($store, $ip, $email, time(), ResetForwardThrottle::PER_IP, ResetForwardThrottle::PER_EMAIL, substr(hash_hmac('sha256', 'reset-forward-salt', $master), 0, 32));
if ($allowed && strlen($master) >= 32) {
    $jobs = [];
    foreach (Tenant::businesses() as $b) {
        $url = (string)$b['app_url'];
        if (!preg_match('#^https://[a-z0-9.-]+$#i', $url)) continue;   // https only, a plain host: the registry's own rule
        $ts = time();
        $sig = PasswordResetRequest::forwardSignature(PhoneSignIn::secretFor((string)$b['key'], $master), $ts, $ip, $email);
        $jobs[] = [
            'url' => $url,
            'body' => json_encode(['email' => $email]),
            'headers' => ['Content-Type: application/json', 'X-Reset-Forward: ' . $ts . '.' . $sig, 'X-Reset-Client-Ip: ' . $ip],
        ];
    }
    ResetForwarder::run($jobs);   // parallel, short timeouts, one retry; the answers are deliberately not read
}
