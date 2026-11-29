# Plan: learn the business from a photographed (or uploaded) old invoice (Tim, 2026-11-29)

Idea: "Photographing invoices would give us lots of info." Tim wants Ittai to be better and more innovative than Jobber, whose catalogue and client setup is typing. One old invoice, or a few, set up most of a new business, and a switching owner already has them.

## What one invoice carries
- **Services and products with their real prices and units** (the catalogue), and over several invoices how often each is used and the usual price.
- **Business identity**: name, address, phone, email, tax number, payment instructions (e-transfer address), terms and numbering style.
- **Brand**: the logo and the header colour. This is a second route to the branding plan when the business has no website (see `2026-11-26-tenant-branding-from-website.md`; a PDF has a sharper logo than a photo, so ask for the PDF when there is one, and the resolution check still applies).
- **Clients and properties** they bill, with dates and amounts, for the client list.
- **Tax rates in use**, to check against the business's settings.

## Rules that must not be broken
1. **A photographed old invoice never creates an invoice, a payment or income.** It is reference data only. Income is counted once, on the live invoice (Penny skill rule 2; the Jobber double-count traps). The preview says so in plain words.
2. **Everything read is a proposal the owner confirms** (Penny proposes, confirmation teaches). The reader makes small mistakes (a 49.28 for a 49.25), so each line shows what was read next to the photo.
3. **Clients on the invoice are other people's data.** Propose them, never create them silently; keep them out of the shared knowledge layer. Only generic service and product names may reach the shared layer, never a price or a client from one business.
4. **Tenant-neutral**: no trade words in code or copy; the reader works on any invoice.
5. **Closed years and the books are untouched.**

## Unknowns and how each is settled (cheapest first)
1. Can today's photo reader (the receipt reader and label capture) read an invoice page: header, client block, table of lines, totals? Run 5 of Mowology's own invoice PDFs (rendered to images) and 3 photographed paper invoices through a read-only copy of the reader prompt; record field-by-field accuracy.
2. Multi-page and multi-invoice uploads: how many pages the reader takes per call; cap and batch.
3. PDF upload as well as camera: the app already takes files for receipts; confirm the picker allows PDF and screenshots.
4. Where proposals land: one "From your invoices" review screen (services and products, clients, identity, brand) with Keep / Skip per row; the owner never faces a long form.
5. Penny's reading cost: negligible per Tim, so use the stronger model for invoices.

## Steps (each proven before the next)
1. **Reader accuracy test** on the 8 invoices above; fix the prompt until services, prices, units and totals read right; record results in the plan.
2. **Server `InvoiceLearnService`**: takes images or a PDF, returns proposals (services/products with price and unit, identity, brand colours and logo candidate, clients, tax rates, numbering style) and the count of times each service appeared; writes nothing but a pending-proposal row. Unit tests with fixture readings.
3. **Proposals review screen** (iPhone first, Android after): rows with the photo thumbnail beside them, Keep/Skip, one Confirm; confirming writes only the kept rows through the existing quick-add, settings and branding paths.
4. **Entry points**: onboarding step ("Photograph an old invoice and we'll set up your services"), the empty-state of the Add fan's Service and Product forms ("Or photograph a price list or an old invoice"), and the Settings branding screen ("No website? Photograph or upload an invoice").
5. **Batch**: several invoices at once; frequency and typical price (median) computed across them, shown as "used 12 times, usually $45".
6. Codex review before deploy (reads client data), then Mowology's own invoices first, then a rehearsal tenant.

## Offline
Needs signal (the reader is server-side). The photos queue on the device and send when the signal returns; the review screen needs the result. Say so on the screen.

## Decisions for Tim
1. First test set: Mowology's own old invoices (reference only, nothing written), plus any paper invoice from a switching business.
2. Whether the proposals screen ships on iPhone first (recommended) or both phones together.

## Addition (Tim, 2026-11-29): email them to us as well, and use Mowology's old PDF invoices to test
**Decision 1 answered:** the first test set is Mowology's own old PDF invoices (Jobber-era ones before 2026-02-25 and 2026 ones the CRM rendered), reference only, nothing written. One real sample is on this Mac (`~/Downloads/Jobber-Invoice-January 07, 2026.pdf`); the rest are pulled read-only on the server.

**Email route (as well as camera and file upload).** An owner forwards or sends old invoices as PDF or image attachments and they land on the same "From your invoices" review screen, never applied automatically.
- Exists today: `ReceiptInboxService` and the `receipt_inbox_poll` cron already take emailed receipts and PDFs (a PDF that cannot be rasterised is never "clean"). The poller is read-only on the mailbox (Yui rule).
- Unknown to settle: that path has no tenant routing (no tenant code in the service), so it is Mowology-only today. Settle by reading the poller and `ImapReader`, then choose: one address per business (plus-addressing, `invoices+<business key>@`) or a shared address that matches the SENDER to a business's owner and staff emails. Recommend the sender match, with the per-business address as the fallback. Unmatched senders go to a held list, never guessed.
- Reply: one plain acknowledgement to the sender through `sendCrmEmail` ("We read 3 invoices. Review what we found in the app"), no attachments, no links to client data, never to any other address.
- Safety: attachments are virus-checked by type and size like receipts; only PDF and common image types; same caps; one pending-proposal row per message; the original is stored under the business's own uploads folder only.
- Offline: not applicable (email); the review screen needs signal.
