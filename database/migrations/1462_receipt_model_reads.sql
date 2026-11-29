-- Migration 1462 (2026-11-28): what the live receipt photo reader read, per photo.
-- ReceiptIntakeService stores one row per upload (ReceiptModelReadStore::save) so the nightly scorecard can score
-- the reader that is in use against the owner's approved values (ReceiptParserScoreService). Joined to the expense
-- through expenses.receipt_media_id = receipt_model_reads.media_id. read_json / first_json / rules_json are text;
-- MySQL never parses them (5.7). Safe to run twice. Code is guarded: before this runs, the read happens and is not kept.
CREATE TABLE IF NOT EXISTS receipt_model_reads (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  media_id INT UNSIGNED NOT NULL,
  model VARCHAR(64) NOT NULL DEFAULT '',
  ok TINYINT(1) NOT NULL DEFAULT 0,
  error VARCHAR(80) NULL,
  escalated TINYINT(1) NOT NULL DEFAULT 0,
  arith VARCHAR(12) NOT NULL DEFAULT '',
  flags VARCHAR(255) NOT NULL DEFAULT '',
  read_json MEDIUMTEXT NULL,
  first_json MEDIUMTEXT NULL,
  rules_json TEXT NULL,
  cost_usd DECIMAL(10,6) NOT NULL DEFAULT 0,
  ms INT UNSIGNED NOT NULL DEFAULT 0,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_rmr_media (media_id),
  KEY idx_rmr_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
