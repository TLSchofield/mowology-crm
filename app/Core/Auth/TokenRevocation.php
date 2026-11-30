<?php
declare(strict_types=1);

/**
 * app/Core/Auth/TokenRevocation.php — signing out really ends the token (2026-11-29, Fable audit finding 131).
 *
 * Mobile tokens live 30 days and carry no server-side state, so "sign out" only forgot the token on the phone.
 * POST /api/auth/logout.php now records the token's SHA-256 here, and requireJwt/getJwtUser refuse it from then on.
 * Only THAT token ends: the person's other phones, and their next sign-in, are untouched.
 * Fails open only for a missing table (the migration may not have run yet). Any other database fault is thrown so the
 * caller answers 503 (never 401, which would sign the phone out).
 */
final class TokenRevocation
{
    public static function hashOf(string $token): string
    {
        return hash('sha256', $token);
    }

    public static function isRevoked(PDO $db, string $token): bool
    {
        try {
            $st = $db->prepare('SELECT 1 FROM jwt_revoked_tokens WHERE token_hash = ? LIMIT 1');
            $st->execute([self::hashOf($token)]);
            return $st->fetchColumn() !== false;
        } catch (PDOException $e) {
            // Deliberate: a missing table fails OPEN during rollout (the migration may not have run on every business yet);
            // the deploy checks the table first. Pinned by TokenRevocationTest. Only a missing table (migration not run yet) counts as "none revoked". Any other fault is thrown, so the
            // caller answers 503 (try again) instead of letting a signed-out token through while the database struggles.
            if (($e->errorInfo[0] ?? '') === '42S02' || stripos($e->getMessage(), 'no such table') !== false) return false;
            throw $e;
        }
    }

    /** Expired rows are pruned here, on logout. If the table ever grows large, move the prune to the nightly job. */
    /** Record the sign-out. Returns false only when the database could not be written. */
    public static function revoke(PDO $db, string $token, int $userId, int $expiresAt, int $now): bool
    {
        try {
            $hash = self::hashOf($token);
            $db->prepare('DELETE FROM jwt_revoked_tokens WHERE expires_at < ?')->execute([$now]);   // expired tokens are dead anyway
            $st = $db->prepare('SELECT 1 FROM jwt_revoked_tokens WHERE token_hash = ? LIMIT 1');
            $st->execute([$hash]);
            if ($st->fetchColumn() === false) {
                $db->prepare('INSERT INTO jwt_revoked_tokens (token_hash, user_id, expires_at) VALUES (?, ?, ?)')
                   ->execute([$hash, $userId, $expiresAt]);
            }
            return true;
        } catch (Throwable $e) {
            error_log('TokenRevocation::revoke: ' . get_class($e));
            return false;
        }
    }
}
