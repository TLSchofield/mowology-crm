-- Migration 1463 (2026-11-28): the nightly scorecard also scores the LIVE reader (the photo model) and the vendor name.
-- Beside the rules-reader columns of 1434 (which keep their meaning so the old trend line continues): vendor_* is the
-- rules parser's vendor name; live_* is the stored photo read (receipt_model_reads) against the owner's approval.
-- Idempotent: the ALTER runs only while live_receipts is missing. MySQL 5.7 compatible.
SET @c = (SELECT COUNT(1) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'receipt_parser_runs' AND COLUMN_NAME = 'live_receipts');
SET @sql = IF(@c = 0, 'ALTER TABLE `receipt_parser_runs`
  ADD COLUMN `vendor_right` INT UNSIGNED NOT NULL DEFAULT 0,
  ADD COLUMN `vendor_of` INT UNSIGNED NOT NULL DEFAULT 0,
  ADD COLUMN `live_receipts` INT UNSIGNED NOT NULL DEFAULT 0,
  ADD COLUMN `live_total_right` INT UNSIGNED NOT NULL DEFAULT 0,
  ADD COLUMN `live_total_of` INT UNSIGNED NOT NULL DEFAULT 0,
  ADD COLUMN `live_subtotal_right` INT UNSIGNED NOT NULL DEFAULT 0,
  ADD COLUMN `live_subtotal_of` INT UNSIGNED NOT NULL DEFAULT 0,
  ADD COLUMN `live_gst_right` INT UNSIGNED NOT NULL DEFAULT 0,
  ADD COLUMN `live_gst_of` INT UNSIGNED NOT NULL DEFAULT 0,
  ADD COLUMN `live_pst_right` INT UNSIGNED NOT NULL DEFAULT 0,
  ADD COLUMN `live_pst_of` INT UNSIGNED NOT NULL DEFAULT 0,
  ADD COLUMN `live_date_right` INT UNSIGNED NOT NULL DEFAULT 0,
  ADD COLUMN `live_date_of` INT UNSIGNED NOT NULL DEFAULT 0,
  ADD COLUMN `live_vendor_right` INT UNSIGNED NOT NULL DEFAULT 0,
  ADD COLUMN `live_vendor_of` INT UNSIGNED NOT NULL DEFAULT 0,
  ADD COLUMN `live_escalated` INT UNSIGNED NOT NULL DEFAULT 0,
  ADD COLUMN `live_failed` INT UNSIGNED NOT NULL DEFAULT 0,
  ADD COLUMN `live_cost_usd` DECIMAL(10,4) NOT NULL DEFAULT 0,
  ADD COLUMN `live_disagreements` TEXT NULL', 'SELECT 1');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
