-- Migration 1472: catalogue product -> the business's own product (2026-12-02)
-- Purpose: a receipt line matched to a supplier-catalogue product links itself to the business's OWN product when that is
-- clear (LineProductLinkService). catalog_own_product_links remembers the answer (source 'exact' = same name, 'confirmed' =
-- a person said so) so the next line with that catalogue product links by itself. expense_line_own_choices notes every line
-- whose own-product link a person set or cleared by hand, so nothing ever overwrites that choice.
-- MySQL 5.7, utf8mb4_general_ci. Safe to run twice. Applied by SchemaUpdater (number >= 1445).
CREATE TABLE IF NOT EXISTS catalog_own_product_links (
  id INT AUTO_INCREMENT PRIMARY KEY,
  catalog_product_id INT NOT NULL,
  product_id INT NOT NULL,
  source VARCHAR(16) NOT NULL COMMENT 'confirmed | exact',
  created_by INT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_catalog_own_product (catalog_product_id),
  KEY idx_catalog_own_product (product_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS expense_line_own_choices (
  line_item_id INT NOT NULL PRIMARY KEY,
  product_id INT NULL COMMENT 'NULL = a person cleared the link',
  chosen_by INT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
