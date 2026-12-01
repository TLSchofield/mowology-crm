-- Migration 1470: app_reports — problem and crash reports a person sends from inside the app (2026-11-30)
-- Purpose: phase 1 of the report loop (app uploads, triage on the Mac, fix on a branch, review, deploy on Tim's yes).
-- One table per business database. Text is scrubbed before it is stored (emails, phones, tokens); it is still
-- untrusted user text and is never executed. No client names, addresses or receipt contents are columns.
-- MySQL 5.7, utf8mb4_general_ci. Safe to run twice. Applied by SchemaUpdater (number >= 1445).
CREATE TABLE IF NOT EXISTS app_reports (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  report_id VARCHAR(40) NOT NULL COMMENT 'uuid made by the app; makes a resend harmless',
  business VARCHAR(64) NOT NULL DEFAULT '',
  user_id INT NOT NULL DEFAULT 0,
  platform VARCHAR(12) NOT NULL COMMENT 'android | ios',
  app_version VARCHAR(24) NOT NULL DEFAULT '',
  build VARCHAR(24) NOT NULL DEFAULT '',
  screen VARCHAR(80) NOT NULL DEFAULT '',
  kind VARCHAR(12) NOT NULL COMMENT 'crash | problem',
  note VARCHAR(2000) NOT NULL DEFAULT '',
  breadcrumbs TEXT NULL COMMENT 'last 40 lines, max 8 KB',
  stack TEXT NULL COMMENT 'max 16 KB',
  device_model VARCHAR(64) NOT NULL DEFAULT '',
  os_version VARCHAR(32) NOT NULL DEFAULT '',
  status VARCHAR(12) NOT NULL DEFAULT 'new' COMMENT 'new | triaged | fixed | dismissed',
  triaged_at DATETIME NULL,
  fix_ref VARCHAR(80) NULL COMMENT 'branch or commit that fixes the group',
  dedupe_hash CHAR(40) NOT NULL COMMENT 'sha1 of kind, platform and the top stack frames',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_app_report_id (report_id),
  KEY idx_app_reports_hash_status (dedupe_hash, status),
  KEY idx_app_reports_status_created (status, created_at),
  KEY idx_app_reports_user_created (user_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
