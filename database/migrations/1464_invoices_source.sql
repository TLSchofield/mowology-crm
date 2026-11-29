-- 1464 — where an invoice came from. 'phone_manual' = a stand-alone draft made on the phone (InvoiceFromPhoneService::createManual);
-- the phone's "Your drafts" lists visit drafts and these only, so a draft someone holds on purpose on the desktop is never one tap from Send.
ALTER TABLE invoices ADD COLUMN source VARCHAR(20) NULL;
