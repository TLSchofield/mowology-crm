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

$ip = (string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
$master = defined('BLUEMOON_JWT_SECRET') ? (string)BLUEMOON_JWT_SECRET : '';
if (strlen($master) >= 32 && function_exists('curl_init')) {
    foreach (Tenant::businesses() as $b) {
        $url = (string)$b['app_url'];
        if ($url === '') continue;
        $ts = time();
        $sig = PasswordResetRequest::forwardSignature(PhoneSignIn::secretFor((string)$b['key'], $master), $ts, $ip, $email);
        $ch = curl_init($url . '/api/auth/forgot.php');
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode(['email' => $email]),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-Reset-Forward: ' . $ts . '.' . $sig, 'X-Reset-Client-Ip: ' . $ip],
            CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8, CURLOPT_CONNECTTIMEOUT => 4, CURLOPT_FOLLOWLOCATION => false,
        ]);
        curl_exec($ch);   // the answer is deliberately not read: the phone hears the same thing either way
        curl_close($ch);
    }
}
echo json_encode(['ok' => true]);
