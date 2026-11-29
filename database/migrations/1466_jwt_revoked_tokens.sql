-- Migration 1466: tokens a person signed out of on purpose (2026-11-29, Fable audit finding 131).
-- Only the SHA-256 of the token is kept, never the token. A row is useless after expires_at (the token's own
-- expiry) and is purged then. Safe to run before the code ships; the code treats a missing table as "none revoked".
CREATE TABLE IF NOT EXISTS jwt_revoked_tokens (
    token_hash CHAR(64) NOT NULL PRIMARY KEY,
    user_id INT NOT NULL,
    expires_at BIGINT NOT NULL,
    revoked_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_jwt_revoked_expires (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
