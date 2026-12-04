-- Migration 1474: quote_covers + quote_cover_sends — saved cover pages for a client's quotes, and who they were emailed to (2026-12-03)
-- Purpose: the cover page (quotes/cover.php) used to be preview-and-download only. Now "Save" keeps each version (the
-- wording, which properties and quotes it covered, and the PDF file name) and "Email" sends the cover plus the ticked
-- quotes' PDFs, logging every send. A cover belongs to a contact OR a company, the same two ways the page is opened.
-- pdf_file is only the file name inside this business's pdfs/covers folder (PdfStore), never a path.
-- MySQL 5.7, utf8mb4_general_ci, no foreign keys, no JSON column. Safe to run twice. Applied by SchemaUpdater (number >= 1445).
CREATE TABLE IF NOT EXISTS quote_covers (
  id INT AUTO_INCREMENT PRIMARY KEY,
  contact_id INT NULL,
  company_id INT NULL,
  client_name VARCHAR(255) NOT NULL DEFAULT '',
  version INT NOT NULL DEFAULT 1,
  intro TEXT NULL,
  closing TEXT NULL,
  sections_text MEDIUMTEXT NULL COMMENT 'JSON text: [{property_id, quote_id, notes}] for the properties on this cover',
  pdf_file VARCHAR(255) NOT NULL DEFAULT '',
  created_by INT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_contact (contact_id),
  KEY idx_company (company_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS quote_cover_sends (
  id INT AUTO_INCREMENT PRIMARY KEY,
  cover_id INT NOT NULL,
  to_email VARCHAR(255) NOT NULL,
  cc_emails VARCHAR(1000) NOT NULL DEFAULT '',
  subject VARCHAR(255) NOT NULL DEFAULT '',
  quote_ids VARCHAR(500) NOT NULL DEFAULT '' COMMENT 'comma-separated ids of the quotes whose PDFs went with it',
  sent_by INT NULL,
  sent_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_cover (cover_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
