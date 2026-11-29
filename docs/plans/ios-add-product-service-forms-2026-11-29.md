# iOS Add: type-in Product form and a Service form (Tim, 2026-11-29)

Ask: "Add a product" on iOS is photo-only (Take a photo / Choose from library); there is no way to type a product in. Also add Service, so an owner can quickly fill in a service they sell.

## What exists (checked 2026-11-29)
- iOS: `AddDialItem.product` jumps to Receipts and posts `.mwAddProductOnReceipts`; `ReceiptsView.swift:1210` shows a confirmationDialog with only the two photo choices. After a photo, an alert takes Name and cost. Quote/Invoice/Task open from Schedule via `.mwAddFromBar` and `addForm` (`ScheduleView.swift:215`), because root-level sheets blocked other sheets (2026-10-08).
- Server: `POST /crm/api/product-quick-add.php` (`app/Modules/Products/Services/ProductQuickAddService.php`) already creates a catalogue row: name, price >= 0, category, unit, description, taxable=1, duplicate block, GET returns categories + units. Permissions: billing.edit and products.edit. Used by `public/crm/invoices/create.php`; iOS never calls it.
- Data (live, read-only check): one `products` table holds both; there is NO product/service column. They differ only by category (flat, per business) and unit. 40 active rows. `base_cost`, `base_price`, `unit_type_id`, `taxable`, `track_inventory` exist.

## Unknowns and how each is settled
1. Product vs service flag: none in the schema. Decision: do not add one now (no schema change); the form decides category/unit defaults; Tim can ask for a flag later.
2. Price optional for a product you only use: server requires price >= 0 today. Settled by extending the service with `kind=product` (price may be blank = 0, cost saved to base_cost), unit-tested.
3. Where the sheet presents from: follow the Schedule `addForm` pattern (root sheets are known to block other sheets).
4. Offline: unavailable offline (the server checks for duplicates and saves). Say so on the form; no silent queue.

## Design (Laws of UX, applied up front)
- Fan: add Service (neutral icon, no trade glyph). Product stays. Office fan becomes 7 items: Job, Client, Task, Quote, Invoice, Service, Product (thumb to top). Hick: one column, no sub-menus.
- Service form, 4 fields: Name (required), Price (required), Charged per (units from the server; Per visit/Hour/Per job/Each...), Category and Description optional. Disabled Save always says why (existing FormReasonRules). Duplicate: say "already a service" and show it. (Postel, Tesler, Hick)
- Product form: Name (required), What you charge, What you pay (both optional), Unit, Category. A button at the top "Photograph the label instead" keeps the photo path. (Jakob, Tesler)
- Words: Service, Product, no trade terms; categories and units come from the server per business (house rule: multi-discipline tenants).
- One goal per screen; success returns to where the owner was with a one-line confirmation.

## Steps and proof
1. Server: extend `ProductQuickAddService::create` (`kind`, `cost`), tests in `tests/Unit`. Prove with phpunit, then a `prod-run.sh` preview (rolled back) of a create.
2. iOS: `AddDialItem.service`, `ServiceFormView`, `ProductFormView`, wire through `MainTabView.add` and `ScheduleView` addForm; photo path preserved. Prove with whole-app `swiftc -typecheck` and a simulator build; screenshot both forms.
3. Review: `code-reviewer` agent (Codex first if its note is not stale). Deploy server through `scripts/deploy-safe.sh` one file per op; iOS ships on push via Xcode Cloud.
4. Android parity: recorded in `docs/plans/ittai-backlog.md`; the Android Add fan shows Service and Product (faded when not set up) after this lands.

## Layout and ideas (Tim, 2026-11-29): Jobber's layout is the floor, not the target
Layout pattern (in Ittai's indigo and components, not copied): round X at the top; required fields (Name, Price for a service) open; everything optional as one-line collapsed rows with a visible default underneath ("Charged per: Each"); full-width Save pinned at the bottom, greyed with its reason when invalid.
Built on top, first version: (1) live line preview as it will appear on a quote or invoice; (2) duplicate warning while typing, before Save; (3) Save and add another with an "N added" count, keeping unit and category; (4) one form for photo and typing (the label photo fills the form to confirm).
Later (backlog): one-line quick add ("Hedge trim 60 per visit" fills the fields as chips); default unit from what the business uses most; optional price-from-cost calculator (arithmetic only, no advice); after the first service, suggest a first quote with it pre-filled.
Server finding: the iPhone signs in with a Bearer token, so `product-quick-add.php` needed a JWT branch (done, 730ebe227).
