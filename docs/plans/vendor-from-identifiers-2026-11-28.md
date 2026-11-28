# Plan: pick the vendor from what the receipt prints, not from its first line

Status: DRAFT for Tim's approval. No code written. 2026-11-28. Read from `origin/feature/language`. Did not read the actual OCR text of the samtest slip (store 49016, a 604 phone, a GST number, a rewards footer): facts below come from the code.

## Cause
- `extractVendorHint` (`app/Services/Receipts/ReceiptParser.php:1769`, called at :58) takes the first 3 lines with letters and skips a short boilerplate list. The skip pattern is anchored at line start (`^TRANSACTION\s+RECORD`). OCR gave "1 ANSACTION RECORD", so nothing matched and it became the hint. No check for a leading digit or mostly-digit line.
- The hint then goes to `gateVendorAutoCreation` (`ReceiptSmartMatch.php:1004`) via `process_ocr_queue.php:~436`, `receipt-intake.php:191`, `ReceiptIntakeService.php:463`; under 50% similarity it creates a vendor with that text.
- Identifiers never decided: `matchVendorFromOcr` (`ReceiptSmartMatch.php:282`) uses the GST number only through the commons for an already-linked vendor (`kbResolveVendorFromOcr`). Locally it matches name/alias, then phone only when `VendorIdentity::namedOnPaper` finds the vendor's name on the paper (added after the 2026-11-06 Lordco/Costco misfile). No local GST match (`vendors.gst_number` exists). Store number is only recorded (`ReceiptFactsService.php:283`, `VendorDetailsService::read`), never matched.
- A loyalty site is not the vendor: `VendorDetailsService::ownSite` already treats fuel-app domains (it names journie.ca) as not the vendor's own.

## Matching order (trade-neutral)
1. GST/business number: local `vendors.gst_number`, then the commons. Decisive alone; two different numbers = two businesses (`gstConflicts`).
2. Phone: learned for a vendor; believed with the name check, or when the phone was learned from an owner confirmation.
3. Store number: only with a phone or GST (numbers repeat across chains); never alone.
4. Footer/loyalty phrase: a hint that raises confidence beside one other identifier; never decides alone.
5. Name/alias (today's logic), with junk names rejected first.

## Reject junk names (A)
Shared pure `VendorIdentity::plausibleName()`: whole-word stop list (TRANSACTION RECORD, RECEIPT, INVOICE, CUSTOMER COPY...); normalise first (strip leading digits/symbols); fuzzy match stop words (edit distance <= 2, so "ANSACTION RECORD" is caught); reject mostly-digit lines; scan about 8 header lines, not 3; return null if none plausible. `gateVendorAutoCreation` and `kbPickCreationName` refuse an implausible hint; the receipt shows "needs a vendor" instead of creating one.

## Learn on confirm or correct (C)
Only on an owner action (vendor confirmed or changed on the expense): attach GST number, phone, store number, footer/domain to that vendor. Tenant-private: footer phrases and store numbers. Cross to the commons only GST, phone, domain, name, through `contribute()` with its thresholds. Correcting a vendor removes identifiers learned under the wrong one.

## Repair (D)
Preview-first `scripts/prod-run.sh` pass listing vendors whose names fail `plausibleName()`; owner merges or renames.

## Files
`ReceiptParser.php`; `ReceiptSmartMatch.php`; `app/Modules/Knowledge/Services/VendorIdentity.php`, `VendorKnowledgeService.php`, `LocalVendorKnowledgeStore.php`; `app/Modules/Expenses/Services/VendorDetailsService.php`, `ReceiptFactsService.php`, `ReceiptIntakeService.php`; `Cron/process_ocr_queue.php`; `Api/receipt-intake.php`; `docs/architecture/vendor-knowledge-commons.md`; tests under `tests/Unit/Knowledge/`.

## Smallest first step
Step A alone: `plausibleName()` + use in `extractVendorHint` and the gate. Fixes "1 ANSACTION RECORD" with no schema change and no matching change. Tests: that string, "RECEIPT", digit-only lines, a real name still passes.

## Could not verify / decisions
- Real OCR of the slip; whether its GST printed in a readable form; whether the vendor already existed.
- Footer phrase: learn it, or hint only? Recommend hint only.
- Per-vendor store number / footer storage may need a migration (or existing `vendor_locations` suffices): not checked.
