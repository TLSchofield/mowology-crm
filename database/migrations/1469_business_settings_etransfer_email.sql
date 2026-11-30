-- The email address customers send e-Transfers to, printed on invoices (Tim, 2026-11-30).
-- Asked, never assumed: see OwnerQuestionService::ETRANSFER_ADDRESS. NULL = not answered yet.
ALTER TABLE business_settings ADD COLUMN etransfer_email VARCHAR(255) NULL;
