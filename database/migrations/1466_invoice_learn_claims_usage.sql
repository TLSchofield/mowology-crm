-- Migration 1466 (2026-11-29): Snap an invoice, second review round.
-- claim_token: whoever claims a batch for reading holds this token and only the holder may write the result (a read taken over
--   after it stalled can no longer overwrite a newer answer).
-- invoice_learn_usage: model reads per person per day. The limit is taken with one UPDATE ... WHERE used < limit, so concurrent
--   requests cannot both pass and a retry of an old batch counts today.
-- Statuses now include 'reading' and 'confirming' (a claim in progress; taken over after 5 minutes).
ALTER TABLE invoice_learn_batches ADD COLUMN claim_token VARCHAR(16) NULL;
CREATE TABLE IF NOT EXISTS invoice_learn_usage (
  user_id INT UNSIGNED NOT NULL,
  usage_day DATE NOT NULL,
  used SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (user_id, usage_day)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
