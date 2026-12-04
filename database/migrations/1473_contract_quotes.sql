-- Migration 1473: contract_quotes — one contract covering several properties (2026-12-03)
-- Purpose: a client with several properties gets one quote per property; the owner ticks which accepted
-- contract quotes belong on ONE contract. Each row is one quote/property on that contract with its own monthly
-- amount. contracts.billing_amount stays the total (the sum of these rows); contracts.property_id stays the
-- primary property, so everything that reads a contract's single property keeps working.
-- A contract with no rows here is an ordinary single-property contract (nothing changes for it).
-- MySQL 5.7, utf8mb4_general_ci, no foreign keys (matches contracts). Safe to run twice. Applied by SchemaUpdater (number >= 1445).
CREATE TABLE IF NOT EXISTS contract_quotes (
  id INT AUTO_INCREMENT PRIMARY KEY,
  contract_id INT NOT NULL,
  quote_id INT NOT NULL,
  property_id INT NOT NULL,
  quote_subtotal DECIMAL(10,2) NOT NULL DEFAULT 0.00 COMMENT 'quote subtotal (before GST) when it was put on the contract',
  monthly_amount DECIMAL(10,2) NOT NULL DEFAULT 0.00 COMMENT 'this property''s share of the contract amount per billing cycle (before GST)',
  sort_order SMALLINT NOT NULL DEFAULT 0,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_contract_quote (contract_id, quote_id),
  KEY idx_quote (quote_id),
  KEY idx_property (property_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
