<?php
declare(strict_types=1);

/**
 * /public/api/auth/forgot.php — the phone app's "send me a reset link" (2026-11-29).
 *
 * POST { "email": "..." }
 *   200 { "ok": true }            every well-formed address, whether or not it has a login, and when the hour's limit
 *                                 is used up (the answer never shows which). The reset email's link opens the web page
 *                                 where the new password is set.
 *   400 { "error": "..." }        no email, or one that is not an email address
 *   405 not POST. The reply goes out first and the work follows, so timing and status never show whether a login exists.
 * Behind the ittai.ca directory the request carries X-Reset-Forward: "<unix time>.<hmac>" and X-Reset-Client-Ip, so the
 * hour's limits count the phone's address, not the directory server's (PasswordResetRequest::forwardIsValid).
 * No CORS (phones only). Never logs the email address.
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
require_once APP_ROOT . '/Core/Auth/auth.php';
require_once APP_ROOT . '/Core/Auth/AttemptThrottle.php';
require_once APP_ROOT . '/Core/Auth/JwtAuth.php';   // jwtSecret()
require_once APP_ROOT . '/Services/BusinessIdentity.php';   // used below for the business name: left out, every reset request died here (2026-11-29/30)
require_once APP_ROOT . '/Modules/Auth/Services/PasswordResetRequest.php';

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
$fwd = (string)($_SERVER['HTTP_X_RESET_FORWARD'] ?? '');
$clientIp = (string)($_SERVER['HTTP_X_RESET_CLIENT_IP'] ?? '');
if ($fwd !== '' && $clientIp !== '' && filter_var($clientIp, FILTER_VALIDATE_IP)
    && PasswordResetRequest::forwardIsValid(jwtSecret(), $fwd, $clientIp, $email, time())) {
    $ip = $clientIp;
}

ob_start();
resetReplyThenContinue();
try {
    $db = getDB();
} catch (Throwable $e) {
    error_log('Phone password reset: no database');
    exit;
}

// The address a link may point to is the business's REGISTERED one (never the request's Host header).
$siteUrl = Tenant::isDefault() ? (defined('SITE_URL') ? rtrim((string)SITE_URL, '/') : 'https://mowology.ca') : Tenant::appUrl();
$bizName = ((string)(BusinessIdentity::get()['name'] ?? '') ?: 'Ittai');
try {
    PasswordResetRequest::request($db, $email, $ip, $siteUrl, $bizName);
} catch (Throwable $e) {
    error_log('Phone password reset failed: ' . get_class($e));
}
