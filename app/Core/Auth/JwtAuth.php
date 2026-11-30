<?php
declare(strict_types=1);

/**
 * app/Core/Auth/JwtAuth.php
 *
 * JWT Bearer token validation middleware for mobile API endpoints.
 *
 * Counterpart to /public/api/auth/token.php which *issues* tokens.
 * This file *validates* them — reading the Authorization header,
 * verifying the HS256 signature, and checking expiry.
 *
 * Usage in API endpoints:
 *   require_once APP_ROOT . '/Core/Auth/JwtAuth.php';
 *   $jwtUser = requireJwt();   // dies 401 if invalid
 *   // $jwtUser = ['id'=>1, 'email'=>'...', 'name'=>'...', 'role'=>'admin']
 *
 * No external dependencies. Hand-rolled HS256 to match token.php.
 */

require_once __DIR__ . '/AuthFreshness.php';
require_once __DIR__ . '/TokenRevocation.php';

// ── Helpers ─────────────────────────────────────────────────────────────────

/**
 * URL-safe base64 decode (counterpart to base64url_encode in token.php).
 */
function base64url_decode(string $data): string
{
    return base64_decode(strtr($data, '-_', '+/') . str_repeat('=', (4 - strlen($data) % 4) % 4));
}

/**
 * Returns the JWT secret — must match the secret used in token.php.
 */
function jwtSecret(): string
{
    if (defined('BLUEMOON_JWT_SECRET') && strlen((string)BLUEMOON_JWT_SECRET) >= 32) {
        // Each business signs with its own key, derived from the install's secret, so a token issued at one
        // business's address is refused at another's (its user #1 is a different person). The original
        // business keeps the secret itself: existing app sign-ins stay valid (Ittai, 2026-10-23).
        if (class_exists('Tenant') && !Tenant::isDefault()) {
            return hash_hmac('sha256', 'tenant:' . Tenant::key(), (string)BLUEMOON_JWT_SECRET);
        }
        return (string)BLUEMOON_JWT_SECRET;
    }
    // Fail closed (Fable review 2026-10-12): the old fallback derived the key from DB_PASS, so a
    // missing secret silently signed tokens with something guessable from another leak. Ada's
    // check (AdaRules::jwtSecretProblem) watches that the secret is set.
    error_log('JwtAuth: BLUEMOON_JWT_SECRET is missing or shorter than 32 characters — refusing to sign or verify tokens');
    throw new RuntimeException('JWT secret not configured');
}

/**
 * The user behind a token, as the database has them NOW (Fable review 2026-10-12): role and
 * active flag came from a 30-day token, so a deactivated or demoted user kept their access until
 * it expired. Cached per request. Returns null when the user is gone or inactive, or when the
 * token's pwd_v no longer matches the password (changed or reset since it was issued — tokens
 * without pwd_v, issued before 2026-10-12, are still accepted); throws when the database can't be
 * asked (callers answer 503, not 401 — a 401 signs the phone out).
 */
function jwtCurrentUser(int $userId, ?array $payload = null): ?array
{
    static $cache = [];
    if ($userId <= 0) return null;
    if (!array_key_exists($userId, $cache)) {
        if (!function_exists('getDB')) throw new RuntimeException('no database for the JWT user check');
        $st = getDB()->prepare('SELECT id, email, full_name AS name, role, is_active, password_hash FROM users WHERE id = ? LIMIT 1');
        $st->execute([$userId]);
        $u = $st->fetch(PDO::FETCH_ASSOC) ?: null;
        // Active unless explicitly 0 — the same rule as the sign-in (PhoneSignIn / token.php), which lets NULL in.
        // Strict === 1 here let a NULL-flagged user sign in and then get 401 on every call.
        $active = $u !== null && (is_null($u['is_active']) || (int)$u['is_active'] !== 0);
        $cache[$userId] = $active ? $u : null;
        // An outside accountant never holds a working app token (Ledger only, 2026-10-13).
        if ($cache[$userId] !== null && strtolower((string)($u['role'] ?? '')) === 'accountant') $cache[$userId] = null;
    }
    $u = $cache[$userId];
    if ($u === null) return null;
    if ($payload !== null && !AuthFreshness::jwtPasswordOk($payload, (string)($u['password_hash'] ?? ''))) {
        return null;
    }
    unset($u['password_hash']);
    return $u;
}

/** The pwd_v claim to put in a new token for this user (looked up by id). '' when unknown. */
function jwtPasswordVersionFor(int $userId): string
{
    try {
        $st = getDB()->prepare('SELECT password_hash FROM users WHERE id = ? LIMIT 1');
        $st->execute([$userId]);
        return AuthFreshness::passwordVersion((string)($st->fetchColumn() ?: ''));
    } catch (Throwable $e) {
        error_log('jwtPasswordVersionFor: ' . $e->getMessage());
        return '';
    }
}

/** Payload → the user array endpoints use, with role/name/email from the database row. */
function jwtUserFromPayload(array $payload, array $row): array
{
    return [
        'id'    => (int)$row['id'],
        'email' => (string)($row['email'] ?? $payload['email'] ?? ''),
        'name'  => (string)($row['name'] ?? $payload['name'] ?? ''),
        'role'  => (string)($row['role'] ?? 'user'),
    ];
}

/** True when the person signed out of this exact token (api/auth/logout.php). Throws on a database fault: callers answer 503. */
function jwtTokenRevoked(string $token): bool
{
    // No database function means this code path cannot ask: say so loudly (a 503 upstream) instead of calling the token "not revoked".
    if (!function_exists('getDB')) throw new RuntimeException('no database for the JWT revocation check');
    return TokenRevocation::isRevoked(getDB(), $token);
}

/** jwtTokenRevoked() for the two entry points: a database fault answers 503 "try again", never 401 (a 401 signs the phone out). */
function jwtRevokedOr503(string $token): bool
{
    try {
        return jwtTokenRevoked($token);
    } catch (Throwable $e) {
        error_log('JwtAuth: revocation check failed: ' . get_class($e));
        http_response_code(503);
        echo json_encode(['error' => 'Try again in a moment', 'code' => 'user_check_failed']);
        exit;
    }
}

// ── Core validation ──────────────────────────────────────────────────────────

/**
 * Validate a raw JWT string: SIGNATURE, EXPIRY, ISSUER and BUSINESS ONLY. It does NOT check revocation or the user's current
 * state. Never use it to authenticate a request: use requireJwt() / getJwtUser() (logout.php uses it only to read exp).
 *
 * @param  string $token  Raw JWT (three dot-separated base64url segments)
 * @return array|null     Decoded payload array on success, null on any failure
 */
function validateJwtToken(string $token): ?array
{
    $parts = explode('.', $token);
    if (count($parts) !== 3) {
        return null;
    }

    [$headerB64, $payloadB64, $sigB64] = $parts;

    // Verify signature
    $secret   = jwtSecret();
    $expected = hash_hmac('sha256', $headerB64 . '.' . $payloadB64, $secret, true);

    if (!hash_equals($expected, base64url_decode($sigB64))) {
        return null;
    }

    // Decode payload
    $payload = json_decode(base64url_decode($payloadB64), true);
    if (!is_array($payload)) {
        return null;
    }

    // The header must say HS256, and every token must expire: both issuers (generateMowologyJwt, api/auth/token.php)
    // always set exp, so a token without one is not ours to honour forever (Codex review 2026-10-16).
    $header = json_decode(base64url_decode($headerB64), true);
    if (!is_array($header) || ($header['alg'] ?? '') !== 'HS256') {
        return null;
    }
    if (!isset($payload['exp']) || time() > (int)$payload['exp']) {
        return null;  // No expiry, or expired
    }

    // Validate issuer
    if (($payload['iss'] ?? '') !== 'mowology') {
        return null;
    }

    // A token names the business it was issued for (2026-11-11, the phone sign-in on ittai.ca): one carried to
    // another business's address is refused even before its key differs. Tokens without biz (older ones, and
    // generateMowologyJwt's) are judged by the signature alone, as before.
    if (array_key_exists('biz', $payload)) {
        $here = class_exists('Tenant') ? Tenant::key() : 'default';
        if (!is_string($payload['biz']) || $payload['biz'] !== $here) {
            return null;
        }
    }

    return $payload;
}

// ── Convenience wrappers ─────────────────────────────────────────────────────

/**
 * Extract the Bearer token from the Authorization header.
 *
 * @return string  Raw token string, or '' if header missing/malformed
 */
function extractBearerToken(): string
{
    $header = $_SERVER['HTTP_AUTHORIZATION'] ?? '';

    // Some servers pass it via a different key
    if ($header === '') {
        $header = $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    }

    if (strncmp($header, 'Bearer ', 7) === 0) {   // not str_starts_with: the production baseline is PHP 7.4
        return substr($header, 7);
    }

    return '';
}

/**
 * Non-fatal JWT check. Returns the user payload array or null.
 *
 * Use when you want to optionally authenticate (e.g. public endpoints
 * that return richer data for logged-in users).
 *
 * @return array|null  ['id'=>int, 'email'=>string, 'name'=>string, 'role'=>string] or null
 */
function getJwtUser(): ?array
{
    $token = extractBearerToken();
    if ($token === '') {
        return null;
    }

    $payload = validateJwtToken($token);
    if ($payload === null || jwtRevokedOr503($token)) {
        return null;
    }

    try {
        $row = jwtCurrentUser((int)($payload['sub'] ?? 0), $payload);
    } catch (Throwable $e) {
        // A database fault is not a bad token: answer 503 like requireJwt, never 401 (a 401 signs the phone out).
        error_log('getJwtUser: user check failed: ' . $e->getMessage());
        http_response_code(503);
        echo json_encode(['error' => 'Try again in a moment', 'code' => 'user_check_failed']);
        exit;
    }
    return $row ? jwtUserFromPayload($payload, $row) : null;
}

/**
 * Require a valid JWT Bearer token. Terminates with 401 JSON if missing or invalid.
 *
 * @return array  ['id'=>int, 'email'=>string, 'name'=>string, 'role'=>string]
 */
function requireJwt(): array
{
    $token = extractBearerToken();

    if ($token === '') {
        http_response_code(401);
        echo json_encode(['error' => 'Authorization header required', 'code' => 'missing_token']);
        exit;
    }

    $payload = validateJwtToken($token);

    if ($payload === null || jwtRevokedOr503($token)) {
        http_response_code(401);
        echo json_encode(['error' => 'Invalid or expired token', 'code' => 'invalid_token']);
        exit;
    }

    try {
        $row = jwtCurrentUser((int)($payload['sub'] ?? 0), $payload);
    } catch (Throwable $e) {
        error_log('requireJwt: user check failed: ' . $e->getMessage());
        http_response_code(503);
        echo json_encode(['error' => 'Try again in a moment', 'code' => 'user_check_failed']);
        exit;
    }
    if ($row === null) {
        http_response_code(401);
        echo json_encode(['error' => 'Please sign in again', 'code' => 'inactive_user']);
        exit;
    }
    return jwtUserFromPayload($payload, $row);
}

/**
 * Returns true if the given role string has admin-level access.
 */
function jwtIsAdmin(string $role): bool
{
    return in_array($role, ['admin', 'manager'], true);
}

/**
 * RBAC permission check for a JWT-authenticated request.
 *
 * Mirrors userHasPermission() (app/Core/Auth/authz.php) for callers that have no PHP
 * session — JWT endpoints. getUserPermissions() only *uses* $_SESSION as an optional
 * cache; with none active it queries user_roles/role_permissions directly, so this
 * works correctly under JWT with no changes to authz.php itself. Requires authz.php
 * to already be loaded (it's pulled in by auth.php, which every JWT endpoint using
 * this function also requires for getDB()/CSRF-adjacent helpers).
 *
 * @param array  $jwtUser  Payload from requireJwt() — ['id'=>int, 'role'=>string, ...]
 * @param string $perm     Permission key, e.g. 'expenses.approve'
 */
function jwtUserHasPermission(array $jwtUser, string $perm): bool
{
    if (($jwtUser['role'] ?? '') === 'admin') {
        return true;
    }

    $userId = (int)($jwtUser['id'] ?? 0);
    if (!$userId || !function_exists('getUserPermissions')) {
        return false;
    }

    $perms = getUserPermissions($userId);

    if (in_array('*', $perms, true)) {
        return true;
    }

    return in_array($perm, $perms, true);
}
