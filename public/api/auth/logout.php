<?php
declare(strict_types=1);

/**
 * POST /api/auth/logout.php — end THIS sign-in for good (2026-11-29, Fable audit finding 131).
 * Authorization: Bearer <token>. 200 {"ok":true} once the token is refused from now on; 401 when it was already
 * invalid (nothing to end); 503 when the revoke could not be recorded (the phone signs out locally anyway).
 * Only the calling token ends; other phones and the web are untouched. Logs nothing about the token or person.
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
require_once APP_ROOT . '/Core/Auth/JwtAuth.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Method not allowed']);
    exit;
}
$jwtUser = requireJwt();   // 401 when missing, invalid, expired or already signed out
$token = extractBearerToken();
$payload = validateJwtToken($token) ?? [];
if (!TokenRevocation::revoke(getDB(), $token, (int)$jwtUser['id'], (int)($payload['exp'] ?? 0), time())) {
    http_response_code(503);
    echo json_encode(['error' => 'Try again in a moment']);
    exit;
}
echo json_encode(['ok' => true]);
