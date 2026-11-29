-- Migration 1465 (2026-11-29): "Snap an invoice" — Penny reads an invoice the owner already has (a supplier's or one they issued).
-- One row per photographed/uploaded invoice (1-6 pages). It is REFERENCE DATA ONLY: nothing here is an invoice, a payment or income,
-- and it never touches the ledger. result_json holds what the reader found (services/products, identity, clients seen, taxes);
-- kept_json holds what the owner kept when they confirmed (and the counts, so a retried confirm gets the same answer). Photos are deleted once read, or after 7 days unread. client_key makes a retried upload (no signal, then signal) one row.
-- Safe to run twice.
CREATE TABLE IF NOT EXISTS invoice_learn_batches (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id INT UNSIGNED NOT NULL,
  client_key VARCHAR(64) NOT NULL DEFAULT '',
  status VARCHAR(16) NOT NULL DEFAULT 'pending' COMMENT 'pending|reading|ready|nothing|failed|confirmed|discarded',
  page_count TINYINT UNSIGNED NOT NULL DEFAULT 0,
  pages_json TEXT NULL COMMENT 'file names under uploads/invoice-learn (deny-all folder)',
  result_json MEDIUMTEXT NULL,
  kept_json TEXT NULL,
  error VARCHAR(80) NULL,
  read_count TINYINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'model reads of this batch (the per-person daily limit counts these)',
  model VARCHAR(64) NOT NULL DEFAULT '',
  cost_usd DECIMAL(10,6) NOT NULL DEFAULT 0,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  confirmed_at TIMESTAMP NULL DEFAULT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_ilb_user_key (user_id, client_key),
  KEY idx_ilb_user_status (user_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
