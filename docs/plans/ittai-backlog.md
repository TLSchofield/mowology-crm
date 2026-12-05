# Ittai backlog — features to carry from Mowology to every tenant

The running list of what Ittai tenants need. Add to it as Mowology proves things. Each item names
what is **shared** across all tenants (knowledge, formats, rules about the world) and what stays
**private** to a tenant (their people, prices, accounts and decisions). That split is the standing
rule.

Direction (council, 2026-10-12): keep the data discipline-neutral, and build and sell to field-service
trades first. The AI back office is the edge.

## Reference: Symphony's agent home (Tim's screenshots, 2026-11-13) — patterns for the AI Office
Tim shared screenshots of Symphony (an agent app, free plan, "The Maestro" plus agents Taylor, Casey and Jamie on a "Garden services" space). Patterns
worth weighing for Ittai's AI Office and Charlie's brief (copy the pattern, never their wording or look):
- One count pill at the top, "4 Waiting on you", that opens a list of only the decisions that need the owner.
- A morning headline written as an outcome ("No new garden enquiries; two drafts ready") with "Your 3 agents met this morning", a full-briefing link and a read-aloud button.
- Decision cards with two plain answers ("Go ahead" / "Drop it"), or the real choices as buttons (which Facebook Page, which Instagram account), plus a reply box.
- Goals ("A steady stream of new garden clients") that break into agent tasks with a status, an owner agent and "Your notes" the agent reads while it works.
- "While you were away" with "I did it" / "Stop watching", and every draft marked "Draft only. Nothing is printed, posted or sent."
Ittai already has Charlie's brief, the heads' cards and Yui's send-on-Tim's-click rule; this is a reference for how they read on a phone, not a new feature.

## The promise: one app instead of many, at a fair price (Tim, 2026-11-13) — copy direction
Tim: "the main selling point for me is that i'm tired paying for so many different apps, ittai's goal is to offer everything, at a fair price, thats our promise."
Lead the gardener page (ittai.ca/g/…), the calculators' next-step line and the website with it: the scheduling app, the receipts app, the quoting
app, the crew time app and the books typing all become one Ittai. Honest limits stay: QuickBooks is kept, and "fair price" needs a price before it is
a claim (today's FAQ says no price is set). Draft in the gardener-page notes (`selling-copy.md`); Tim approves the headline.

## Heritage Tree Service (Sam Chapman, arborist) — willing to sign up for his year end (Tim, 2026-11-13) — queued
- Sam keeps everything in a spreadsheet, uses no software, hands it to an accountant. First tree-care business, first
  year-end-only customer: what he needs is books the accountant can use, not the whole field app.
- Open: import his spreadsheet (income, expenses, receipts) into Penny's ledger; accountant export in the CRA way
  ([[feedback_standard_bookkeeping_accountant_traceable]]); arborist wording for jobs and services (multi-discipline
  tenants: [[feedback_design_for_multi_discipline_tenants]]). Needs: his accountant's name, year-end date, a sample sheet.
- **Update 2026-11-13:** the open list above is superseded by `2026-11-13-heritage-trees-year-end-plan.md` (approved; Stage 1, the locked-PDF fix, is building).
- Kaname (Tim, 2026-11-13): "unnecessary here" and "no longer needs to be displayed every log in". For books-only businesses Kaname is off entirely (no card after sign-in, no tab). Open question for Tim: should Kaname also stop showing on every open for ALL businesses (e.g. once a day, or only when something is urgent)? That would change the "brief every open" decision ([[project_brief_every_open]]) and Mowology's own app, so it needs its own plan; not done.

## Penny's bank-match card: a "Wrong" button that teaches (Tim, 2026-11-13, iPhone screenshot) — queued
- Seen on the iPhone card: a $0.01 bank line "CREDITINTEREST / INTEREST CREDITED TO ACCOUNT" proposed against a $0.01 invoice (INV-2026-0485), buttons Record / Not now.
  It is interest, not a payment. `IncomeCleanupService` already knows INTEREST = bank interest (other income), but the invoice matcher proposed it anyway on the exact amount.
- Wanted: (1) a deterministic rule first: a line whose memo says interest is never proposed against an invoice; it goes to bank interest income. (2) A **Wrong** button beside Record / Not now:
  one question, "What is this?" (Interest / Fee / Transfer / Refund / Other), Penny files it and **teaches a rule for that memo text** (`BankRuleLearning` exists), per business. (3) For unknown memos, the AI reads the line and
  proposes the class and the rule; Tim's tap confirms. The AI adjusts learned rules (data), never the parser code itself. Same card serves Sam's "one question" flow ([[project_heritage_tree_year_end]]).

## One "What Penny knows" shape instead of two (Tim, 2026-11-13, two iPhone screenshots) — queued
- The head card shows two shapes: "What Penny knows" (blue facets, 47 vendors, Recognized / Identified / Understood / Mastered) and "What Penny has learned" (gold-bronze blob, 513 things, White / Gold / Silver / Bronze / Black / Obsidian). Two counts answer one question and disagree in the eye.
- Tim prefers the gold one's look (materials, lighting) with correct colours, but its form is a lumpy rock, not an impressive geometric shape.
- The flow is already decided (Tim, 2026-11-13: "it starts with one triangle"): the brain ladder, shape N has exactly N triangles, 1 to 500, recipes from the Shape Lab (`scripts/brain/brain-ladder.sh`, `head-brain.js`, test `tests/js/brain-ladder-test.js`; see [[project_ios_brain_ladder_held]]). The gold card is that ladder at shape 500; do NOT replace it with a fixed base of empty facets.
- Direction: keep the ladder as the one card and drop the blue one (the vendor knowledge triangles can live in "Show as list" or on the vendor). Two real jobs: (1) correct colours: the tier materials (White / Gold / Silver / Bronze / Black / Obsidian) from the Ittai v1.2 tokens, not the current brown; (2) better form at high N: the recipes for large shapes grow into a lump, so change the growth rule in the Shape Lab so big shapes keep a clear geometric silhouette (symmetry, convexity) while every shape still has exactly N triangles. Check first: which tier is highest, why 52 are Obsidian. The frozen symbol must not be echoed. Build with the design studio (Claude directs, Codex designs).

## Materials price pool, seeded by Mowology (Tim consented 2026-11-13) — queued
Tim: "I consent for mowology's product purchases [prices] to be shared in the data pool … that gives seed data to all."
Turns the "later: anonymised materials price index" line under *Supplier price lists* into a seed: Mowology's own purchase lines (receipts and
supplier invoices: item, size, supplier, date, unit price) feed a shared index every tenant can read. Shared: item, size, supplier, region, date,
price. Private: who bought it, for which client or job, quantities and margins. Open: per-supplier opt-out if a supplier's terms forbid publishing
their prices; minimum group size before a price shows as "typical" (the calculators use 10); how other tenants opt in. Needs its own plan; builds on
`app/Modules/Knowledge/` (vendor knowledge commons) and the supplier price-list import.
Plan (2026-11-13, waiting for Tim's approval): `docs/plans/2026-11-13-materials-price-pool.md`.

## Quote and availability requests to every supplier (Tim, 2026-11-13) — queued
Tim: "a quote and availability request service that goes out to all vendors in a well written format that is very human" (e.g. Art's Nursery's
wholesale address, from their website or Tim's Mac Mail). From a quote's plant list, Ittai drafts one short, human request per supplier (what,
sizes, quantities, needed-by date, delivery or pick-up), Tim reads and sends; replies are read back into price and stock per line. Rules: Yui's
send-on-Tim's-click rule and office@ for supplier mail (yui-comms); supplier addresses go into the supplier directory with their source.
Feeds "Best price, in stock" (tagged Next on the gardener page) and the price pool above. Needs its own plan.
Plan approved 2026-11-13: `docs/plans/2026-11-13-supplier-quote-requests.md`. Step 1 (supplier contacts) live 2026-11-14.
Related (2026-11-15, waiting for Tim's approval): Kaname's ask box looks in the supplier lists — `docs/plans/2026-11-15-kaname-supplier-search.md`.

## Plant report for the client (Tim, 2026-11-11) — queued

Tim: the Work Record's plant lines "could become a client report that either sits on the portal or is emailed". Today the crew's Work Record shows
each plant's own photo and a "now is a good time to divide or move it" note (`PlantLineInfoService`, read-only, from approved care cards). The client
version reuses it: per plant, its photo, what was done on which visit (`plant_work_log`, already read by the visit report and the portal), and what is in season next.
Open: portal-only or emailed too (email goes through `sendCrmEmail`, with a PDF if it is the invoice-style send); which notes a client may see (care-card tips are
internal until Tim approves wording); photos of client properties on the portal need the same token rules as the visit photos. Needs its own plan before code.

## Subcontracting — what is left after the web version (live 2026-11-10)
- Native iPhone card (timeline, Accept), schedule card label, Otto line when a job is close and not yet accepted.
- Their photos onto the visit record on Accept; their invoice attached to the expense in Penny.
- Plan-level profit: stop adding estimated labour on a subcontracted visit.
- Hold WorkSafeBC clearance and insurance per subcontractor.
- A subcontractor who is also on Ittai: the job lands in their schedule and their invoice arrives as the bill (separate databases, needs a handshake between businesses).

## How a business starts and gets paid (Tim, 2026-11-10) — before the first real business
Ittai no longer depends on invoicing as its centre: clients, the schedule and the crew's day are the core, and the invoice is
the handoff at the end. Without QuickBooks a business can still invoice, show How to Pay and keep its books, but has no Pay
button and nothing marks an invoice paid. Each item needs its own plan.
**Order (Tim, 2026-11-10):** Ittai is business operations and organising the owner, measured by making the owner money. Invoicing is a
bonus, not the primary, so setup comes first and the two payment items follow it.
1. **Two setup paths, not one with a fork.** Measured 2026-11-10 on a fresh local business: 14 screens plus connecting QuickBooks,
   never asks what work they do, ends on an empty day. Symphony by Wix started in two tapped answers and about 3 minutes, but 45 minutes
   later still lacked the business name, phone and email, and its quotes and regulars stayed empty until a Wix site and calendar were connected.
   - **Has something:** fetch it, then "Are these your clients?" (keep or skip). Order: QuickBooks, phone contacts, Google Business
     (fills name, address, phone), Outlook, Gmail once Google's yearly assessment is priced, Facebook/Instagram messages, WhatsApp.
   - **Has nothing:** "Who's your next job for, and when?" A client and a schedule entry from one real job; the price can wait.
   - **Both end on the schedule** (Tim started on Jobber with scheduling). Check how many steps one new job takes today.
   - **Ask when it matters:** business name before the first thing goes to a client, GST at the first invoice, payroll at the first
     employee, accountant when there is something to show, quiet hours before the first notification. Terms stay up front.
   - **Empty cards sell the next step:** each says what will appear there and has one button to fill it (seen in Symphony).
   - **Owed first:** a business creating itself (today Tim provisions it and adds its Intuit address by hand), iPhone sign-up.
2. **Pasted payment link** — the business pastes its own Stripe, Square or PayPal page; it becomes the Pay button on the customer
   invoice page when `Tenant::takesCards()` is false and there is no QuickBooks link. The money goes straight to the business,
   and Ittai only sends the client there. Ask the lawyer first (Bank of Canada examples treat a redirect to someone else's
   checkout as not a payment provider). **Guided Stripe (Tim 2026-11-10):** the owner opens their own account with our step-by-step
   help; Ittai never enters their details. **Knowing it's paid:** add the invoice number to the link (`client_reference_id`), the owner
   pastes a read-only restricted key once, and a 15-minute job reads completed payments (same shape as `QboClientPayService::pullPaid`).
   One "customer chooses amount" link serves every invoice: Ittai adds `prefilled_amount` and `prefilled_email`, no write key. The client can
   still edit the amount, so record what was actually paid and flag a difference. **The client's view:** the invoice page comes first, Pay opens
   Stripe with the amount filled and the owner's logo, and the link's redirect (`{CHECKOUT_SESSION_ID}`, UTM codes) returns them to the invoice
   showing it paid. Stripe's page cannot show the invoice number. Not yet tried in Stripe's test mode. **Shared:** the rule and the button. **Private:** each business's link and key.
3. **e-Transfer matching for every business** — exists for Mowology only; each business needs its own mailbox and poller
   (`project_etransfer_inbox_poller`). **Shared:** the matching rules. **Private:** the mailbox and payers.

## Build queue (Tim, 2026-11-05: "Queue all other items") — in order, one at a time after the payment thank-you
1. ~~e-Transfer memos naming invoices without the year~~ — DONE (b13a1aa95, seen 2026-11-06).
2. ~~Duplicate receipts on the phone~~ — BUILT 2026-11-06: Merge / Different square buttons, Penny's verdict + per-vendor record, facts side by side, Undo, Split off (iOS 1.3.89, web card, `expense_merges` migration 1442 — to run). Left: synchronised zoom across the two photos; web "Also on this purchase"; Penny asking per vendor for level 3 once her record is long.
3. **Button and icon sizes, styles and positions** — inventory, then rules into v1.2 for Tim's approval, then fix screens (entry below).
4. **Android Kaname tab** — `docs/plans/kaname-tab-and-screen-heads-spec.md` Android steps (Codex writes, Claude reviews).
5. **Web: Kaname as a fixed name** — remove the `chief_name` override in `app/Services/HeadIdentity.php` after checking no business set it.
6. **Streamline services and how the system reads them** (entry below), then widen the thank-you ask beyond fall cleanup.

## Queued from Tim, 2026-11-05 (after Sam step 2)
- **Competitor checklist, reviewed quarterly** (Tim, 2026-11-08: "BuildOps has some strong features"): `docs/marketing/competitor-checklist.md` — BuildOps, ServiceTitan/Aspire, Jobber, Housecall Pro, LeanScaper, Hootsuite. Ideas from the first pass: Sam finds work noted on a visit but never quoted (BuildOps Revenue Agent), a stalled-jobs list in Kaname's brief, job costing, an AI receptionist for Yui, morning-huddle capture for Otto.
- **Who is the contact now — one roster every head uses, kept true by payments and mail** (fundamental, Tim 2026-11-07) (Tim, 2026-11-07: Mia thanked a strata rep who had
  left the strata; someone else paid). Payer on the payment record ≠ the invoice recipient, or a bounce / "no longer
  with" reply → Mia holds the thank-you and Yui asks "Make <payer> the contact?". Plan, waiting for Tim's OK:
  `docs/plans/2026-11-07-contact-left-the-building.md`.
- **One search box for the owner — phase 1 BUILT 2026-11-06** (iPhone Search tab + web global search on
  `UniversalSearchService`; `ClientFactAnswerer` answers quote sent? / owes? / next visit? / last message? with
  Open/Call/Text/Email; Ask Kaname row; client page; picks learned in `search_picks`, migration 1441). **Phase 2 BUILT
  2026-11-06:** client chip ("Only Linda" swipe → "Linda ×" + "unpaid"), filter words (overdue, unpaid, draft, open,
  accepted + group words), commands (call/text/email/nudge/remind/open), Nudge/Remind open the owner's own Messages/Mail
  with the text written (nothing sent by the server), voice search, "you picked before" for a word that found nothing.
  Still open: a native company page; "invoice linda" (create an invoice by voice); the shared per-trade word pool.
- **Ask Kaname buttons:** (Open / Call / Text / Email shipped with the owner search, 2026-11-06; Nudge / Send reminder
  still to do) every answer gets up to 3 rule-chosen actions for the record it is about (quote sent, not
  accepted → "Nudge <name>" opening Sam's follow-up + "Open quote"; overdue invoice → "Send reminder" via Penny + "Open
  invoice"; client only → "Open client"). Nothing sent from Ask. Server `CharlieAskService` + iOS `KanameAskBox`; TestFlight.
- **Ittai loading animation:** replace Apple's spinner app-wide with one `.progressViewStyle` at the root (64 uses,
  32 files; pull-to-refresh stays system). Design round first (ittai-design-studio): quiet, ink not gold, not the
  frozen symbol, not Chaos-to-Unity or the knowledge glyph; Reduce Motion = still. Then web + Android to match.
- **GST 0 can't be set:** `TaxEngine::gstRate()` treats 0 as unset and falls back to 5% — a business not registered
  for GST (Claudia?) gets GST on Sam's drafts and anything else that uses it.

## Word pools + recognise → suggest → confirm → learn, for every head (all trades) — Tim 2026-11-05
Goal (Tim): a system that improves with every tenant, and slowly for Mowology alone if nobody buys it.
**All heads, one engine on `HeadLessons` (migration 1348)** — each head plugs in its vocabulary: Sam services,
Yui topics (today `InboundTopicClassifier` + `InboundRouteService` "Move to…"), Penny categories/accounts (today
`PennyLessons`, `BankRuleLearning`; receipts "read without AI" 0%), Mia photo tags (AI every time, ~25% failing),
Otto issue kinds. Order: Sam first (the case below), then Yui routing, Penny receipts, Mia tags; each measured on
Agent Studio › Progress (right first time, AI requests down). **Revised after ChatGPT's review
(`docs/plans/2026-11-05-head-learning-engine-review-verdict.md`):** the loop is Recognise → Remember → Prepare →
Approve → Learn; first deliverable is Sam's whole fall-cleanup draft quote (business memory: the property's last
same-service job, price as a dated precedent), plus only the shared pieces it needs: proposal + per-field outcome
log (HeadLessons records corrections only), evidence + source on each proposal, negation check, coverage metric.
Autonomy stays in `AgentPolicy`. Cross-business promotion: design now, build at 3–5 businesses. Mia's failures are a
bug to fix first. Penny's part builds on `claude/penny-line-items` (three no-AI line-item paths, `LineItemFit`).
Sam's part (original):
- **Word pool per service, as data:** each service on a business's books carries its phrases ("fall cleanup",
  "leaf removal"); phrases weigh more than single words; negative words (fell, injury). Replaces the hard-coded,
  landscaping-only `EmailLeadService::SERVICES` list.
- **Sam's three steps, same pattern as Penny's bank lines:** (1) rules — request-for-work topic
  (`InboundTopicClassifier`) + service words + known client → "Fall Cleanup at <property>, last year's price",
  levels sure / likely / not sure from which rules matched (no invented %); (2) "Ask Sam" AI only on click when
  rules can't decide, cached and capped; (3) owner confirms or corrects, two confirmations add the phrase.
- **Shared:** a starter pool per trade + phrases promoted when several businesses confirm the same mapping
  (phrase → service only; region-tagged); vendor knowledge commons pattern (`app/Modules/Knowledge/`).
- **Private:** the email, client, price, and the business's own words (which override shared ones).
- Log every request + decision; Progress tab measures right-first-time.
- Trigger case: Meghan's "can we book you guys in for a fall cleanup" (routed to Penny until 2026-11-04).

## Inbox tidy for every tenant (Yui) — added 2026-10-13
- **Mowology today:** Yui sorts the iCloud inbox into folders using the CRM's own clients, suppliers
  and payment senders. It is preview-first, moves only, never deletes, and every batch can be undone.
  "Keep it tidy" files new mail automatically once switched on.
- **Tenant model (Tim, 2026-10-13): the tenant teaches, Yui applies.**
  - Each message or sender gets simple buttons: **"Is work"**, **"Not work"** and "Always put in…".
    A click creates a rule for that tenant only, and Yui applies it from then on.
  - Yui may *suggest* a folder, but she only moves on rules the tenant confirmed (plus the
    tenant's CRM contacts).
  - Safer than guessing: nothing moves on a hunch, and every rule traces back to a click.
- **Shared:** sender rules for well-known services (Amazon/Home Depot → receipts, Interac → money,
  Twitter/X → promos, etc.). Fixes found by any tenant go into the shared list, e.g. the Twitter/"Bill"
  misfile on 2026-10-13.
- **Private:**
  - "Is work" rules, contacts and suppliers;
  - the folder plan, fitted to the trade;
  - mailbox credentials, encrypted per tenant.
- **Needs:**
  - per-tenant mailbox connection, with iCloud/IMAP app passwords plus Google and Microsoft OAuth;
  - site_id on the mail_tidy tables;
  - a settings page with the "Is work" buttons on Yui's inbox card and in the tidy preview.

## Receipt reading — what the outside world does better (research 2026-11-06)
Sources: open-source (Donut, LayoutLMv3/LiLT, PaddleOCR, docTR, invoice2data) and commercial (Dext, Hubdoc, AutoEntry,
Veryfi, Taggun, Mindee, Azure Document Intelligence, AWS Textract AnalyzeExpense). Checked against our code the same day.
1. **Bake-off first:** ~100 stored receipts (gas station, supplier, scanned PDF, invoice table) through AWS Textract
   AnalyzeExpense and/or Azure prebuilt-receipt (~$8–10 per 1,000 pages, so ~$1.50/month at our volume; Veryfi has
   100 free/month), scored per field against owner-approved data with the existing parser scorecard. Decides buy vs build
   for line items. Unknown: whether either splits BC GST from PST. Needs Tim to open an AWS or Azure account (keys in
   secrets.php). Crop client names before sending.
2. **AI step sees the photo:** `extractLineItemsWithLlm()` sends OCR text only. Send the cropped image too, keep the
   "items must add up / be printed" checks. Fixes column-split and invoice-table receipts where the text order is the fault.
3. **Column-aware rows for the Vision read:** cluster word x-positions into a name column and a price column, pair by y.
   Also: `reconstructLinesFromVisionResponse()` joins with one space, which `extractLineItems()` does not read as an item
   (the phone-box builder uses two). Coordinate with the receipt-layout work in ReceiptParser.php.
4. Not gaps (already here): per-vendor learned layouts (`ReceiptLearning`), per-field confidence, Penny's per-vendor
   autonomy. Low value: supplier-portal fetch (Dext Fetch, reviewed as weak); self-hosted models (need Python + GPU).
   Shared: which API wins per receipt type. Private: the receipts themselves.

## Receipts as the way in (Penny) — council 2026-10-12
- A free or cheap receipts-only entry tier *inside* Ittai, not a separate app. The upgrade moment is
  "put this receipt on a job" or "bill this cost".
- Penny's edge: knows the jobs, the province's taxes and the trade's rules; checks against supplier
  price lists.
- Canada first: Jobber's bookkeeping is US-only.
- Shared: receipt layouts, vendor names, bank-wording patterns. Private: amounts, payers, rules.

## Penny proves her own books + head learning (all heads) — plan 2026-10-13
- `docs/plans/2026-10-13-penny-upgrade-and-head-learning.md`: lessons record, rules in shadow mode,
  mistakes as tests, scorecards, and Charlie's weekly report card on every head.
- Shared: the learning machinery and scorecard format. Private: each tenant's lessons and rules.

## Supplier price lists and the shared catalogue (Otto/Penny) — built 2026-10-12
- Import formats are data (Inline Nurseries first).
- A shared category tree for every trade family (plants, plumbing, electrical, salon supplies…).
- Botanical and part-number matching; a review queue for fuzzy matches.
- Shared: formats, catalogue, aliases, size equivalents. Private: price lists, prices, which suppliers
  a tenant uses.
- Later: an anonymised materials price index, once there are enough tenants and with consent.

## Staff permissions page — Tim 2026-10-12
- A role × permission tick grid, per tenant. Admins and managers edit; only anything touching an
  admin needs users.manage.

## Switch from Jobber tool — `docs/plans/2026-10-12-ittai-switch-from-jobber.md`
- Lessons from Mowology's own migration: accountant's year-end first, bank first, payer interview,
  remittance reading, and Jobber's late "marked paid" dates.

## Security and health watch (Ada) — built 2026-10-13
- Nightly security-posture checks: blocked paths, stray data files, DB privileges, Stripe webhook
  events, payment-mail signatures, backups heartbeat, audit export, certificates, dependencies, drift,
  page render health, migrations, error spikes, mail DNS.
- Each tenant site gets the same checks.
- Before any outside tenant: real tenant isolation, a data-only DB user, tested backups, nonce CSP,
  and an independent penetration test (audit report 2026-10-12).

## "Personal" on receipts and bank lines (Penny) — plan 2026-10-13
- `docs/plans/2026-10-13-move-to-personal.md`: one button covers three cases (personal on own card →
  out of the books; business on own card → owed to the owner; personal on the business card →
  shareholder account). A personal list with T1 tags exports for the accountant. Not a second ledger.
- Shared: the seed list of usually-personal vendor types. Private: each owner's own personal vendors.

## Receipt catch-up, vendor by vendor, teaching Penny as you go (STANDARD) — built 2026-10-14
- Tim: "This should be a standard. Other tenants may join with 100's of receipts." Every tenant's
  receipt review works this way, including the onboarding backlog.
- Penny's card groups waiting receipts by vendor, biggest group first. Approving unchanged counts toward
  her track record. A fix is a lesson; a reject keeps its reason.
- When the owner corrects a vendor the same way twice, she redoes that vendor's other waiting reads
  with the lesson: 10 at once, the rest by the background preparer first in line, within the daily cap.
- Private per tenant: the lessons (head_lessons.site_id) and track record. Shared: nothing yet.
  Candidate for the shared layer: vendor category/tax hints once 2+ tenants agree (the vendor
  knowledge commons already does this for confirmed receipts).
- Before 100s-of-receipts tenants: the daily cap (bookkeeper_daily_cap, default 40) needs an
  onboarding allowance, and the cost per receipt should be shown up front.
- BLOCKER before a second tenant: there is no "current tenant" lookup yet. Lessons are written and
  read as site_id 1 (HeadLessons default; PennyLessons::forVendor's $siteId). Once tenancy exists,
  every caller passes the tenant's site_id (Codex review 2026-10-14).

## Design studio (2026-10-25)
- Built: skill `.claude/skills/ittai-design-studio`, `/design`, `scripts/codex-design.sh`, `scripts/ittai-design/` (token build + `review-shots.mjs`). Proven on a smoke brief, two rounds.
- Web tokens AAA: done 2026-10-25 by porting snow-contracts `032151de` (tokens.json, tenant.config.json, tenants.generated.json, contrast test) onto this branch; regenerating `ItTokens.swift` is a no-op and `ittai-swift-tokens.mjs --check` + `IttaiSwiftTokensInSyncTest` guard against drift (iOS 1.3.58 had hand-edited the generated Swift while the source stayed behind).
- Codex raster image generation: Codex says it has an image tool; unverified. Ask Tim before using it for assets.

## Penny harvest from the small-business plugin (queued by Tim 2026-11-03)
- Source map: `docs/plans/2026-11-03-small-business-skills-harvest.md` (pieces 3, 7 and the cash-forecast half of 10). Sam's piece 1 shipped the same day as the pattern to copy (`LeadScore` + plan doc + Codex review + prod-run dry run).
- **Reminder tone under ReminderGate:** last 12 months, ≥3 invoices: ≥75% on time → gentle; 25–50% late (or <3 invoices) → neutral; >50% late → firm; one email per client, one call to action; skip anyone paid in the last 14 days. The grace / AP / deposit / statement gates stay on top — the plugin has no day ladder.
- **Bill and receipt controls:** duplicate = same vendor + invoice no., or same total within 5 days, or same total staged in 90 days (Penny twin check has part of this); recurring bill moved >10% → flag; expense >$25 with no receipt → flag; auto-code only after N agreeing bills (decide 2 vs 3 against the lessons threshold).
- **Cash-forecast bands:** band = stddev/mean of payment lag capped 50%; <3 payments → 30%; mean lag ≤1 day → 5%; fixed cost = same vendor 3+ consecutive months within 10% (`CashFlowForecastService`).
- Canada-only reminder: nothing in the plugin covers GST/HST/PST or CRA; Penny's BC rules are ours.
## Consumables and price history from receipts (Penny/Otto) — Tim 2026-10-29
- Goal: tools, equipment and consumables bought on receipts are stored so prices can be compared across vendors (chainsaw chain, DEF, bar oil, trimmer line, diesel).
- Checked live 2026-10-29: line items keep name, qty, unit price and total, but the line stays `open` (not linked to the shared catalogue) until a person taps "Add to catalogue"; price memory has 24 rows against ~700 lines and matches exact uppercase names only; `comparePricesAcrossVendors()` has no caller; no screen shows a comparison; no "consumables" family.
- Real DEF lines: Chevron "AIR 1 DEF 9.46L" $29.99 (size in the name); Shell "B SHELL ROTELLA DEF" $36.99 with no unit price, misread once as "ROELLA"; a repeated $4.72 "EHC AUTO DEF 9.46L" line on both Shell receipts that looks like a second line of one purchase, not a second jug (check before trusting). Pump diesel is a $200.00 lump, or litres and $/L inside the name, never in qty/unit price.
- Build, in this order: (1) a "Consumables" catalogue family next to "tools" (accounting category on the receipt stays as it is); (2) a unit size on the catalogue product so every price shows per litre or per piece; (3) match on supplier code / mfr part number plus a cleaned-up name, a person confirms the first match and the learned match carries over; (4) save a price for every receipt line, linked to the catalogue product; (5) one price-history-by-vendor view and a "last paid / cheapest" hint on the receipt; (6) read pump litres and $/L into qty and unit price (also fixes fuel comparison).
- Product scan (Tim 2026-10-29): when a line has no catalogue match or no unit size, offer "Scan the product" once per new product (barcode first for UPC / part number, label photo as fallback, read like a receipt). Optional; skipping keeps the line unlinked. A scan is the confirmation: it creates the catalogue product directly (no separate "Add to catalogue" tap) and links the line, after first looking up the barcode / part number so it never duplicates. New products start tenant-private and move to the shared layer when a second tenant scans the same barcode or an admin approves. Receipt text alone (no scan) still stays `open` until confirmed. Later purchases link without asking. Unchecked: whether the catalogue stores product photos, whether the phone apps can scan barcodes in the receipt flow.
- Open: whether catalogue families are a code list or a table; whether the iPhone Review Receipt screen has a catalogue step (web only per surfaces.md, Swift not read); why only 24 of ~700 lines wrote a price row.
- Tenant-neutral: no trade words in the schema or copy; the unit-size and family fields are shared, the prices stay private per tenant.

## Mia harvest from the plugins (queued by Tim 2026-11-03, after Sam)
- From the small-business map (`docs/plans/2026-11-03-small-business-skills-harvest.md`, piece 9 and the marketing rows):
  social content mix 40% useful / 30% proof / 20% offer / 10% people; posts per week by team size (solo 2, with office help
  3–4, with marketing help 5); caption = hook, benefit, CTA, 3–5 hashtags; email subject under 50 characters, 100–250 words;
  staged times must be in the future; voice profile learned from 15–30 sent emails (greeting, sign-off, sentence length,
  never-uses) and the banned-opener slop test; ad diagnostics (pause only after 30 days or 50 results, judge a new campaign
  after 7 days, raise budget 20–30% at a time, dollar impact never percentages alone); review replies under 60 words;
  content-strategy brief of 200–400 words (push / hold / reposition / seasonal / offers).
- Not yet surveyed: the sibling `marketing` plugin (campaign-plan, content-creation, performance-report, brand-review,
  competitive-brief) — survey like today's, then diff against `MiaCalendar`, `MiaSequenceService`, `MiaSocialService`,
  `MiaWording`, `ReviewReplyDrafter`.

## Otto follow-ups (2026-11-03, after the harvest shipped)
- **Plan lengths that cannot be right:** job plan #99 WEEKLY LAWN CUT = 8,009 min, #59 WILLOW FRONT BEDS = 1,319 min for one
  person. `DwellTimeService::updatePlanDwellAverage()` writes `estimated_duration_minutes` from GPS dwell; cap it at a
  crew-day there, and let Otto's duration suggestion (VisitDurationRules) be the only writer. Owner: Otto / schedule.
- **Vendor "Mowology INVOICE"** ($1,235 in 90 days) is one of our own invoices filed as an expense — Penny re-files.
- **No hourly rates on users** (`users.hourly_rate` empty for the crew) — the clock review says "cost unknown"; Tim can
  fill them in Settings → Users and Penny's payroll checks gain the same.
- **Restock velocity** stays n/a until stock is counted somewhere (no table today).

## Kaname follow-ups (2026-11-03)
- **Penalty dates first?** Tim's rule (2026-10-11) vs the learned ranking: give forced-red lines (`BriefStatus::forcedRed`) a floor in `CharlieRankService::rank()` if he says so.
- **Group runs of one kind** (Sam 19 campaign replies, Otto 20 job timers, Penny 5 "same purchase?") into one line with a count: each head's own session, it needs a noun per kind.
- **195 of 200 lines are status sentences, not decisions** ("Send 28 invoices? Tap"): head by head.
- **Penny's routed mail:** "Meghan wrote about billing: can we book you for a fall cleanup" is a booking request filed as billing (InboundTopicClassifier).
- **Sam marks 25 of 31 lines urgent** (19 are replies to Mia's fall email): fix the priority at the source; Yui marks all 9 approvals urgent.
- **Show the status chip in the NEW dashboard layout** ("Three things need you today"): the JSON already has `status`, `trend`, `urgency_notes`; only the classic card draws them.
- **Charlie status thresholds** (`charlie_status_money_red`, `charlie_status_deadline_days`) are defaults until Dec 1; review then.

## Yui and Otto-leads follow-ups (2026-11-03)
- **Urgent email for a held message** (payment-detail change, wire, password ask): `CharlieUrgentService` is ahead on production; add a Yui source
  there (key `urgent:yui:hold:<hash>`) once it is pulled into the branch. Today a hold is priority 1 in Yui's card and Charlie's brief only.
- **Cold pitches in Sam's replies:** "A customer replied 'Hello' — Tree Service App" is a vendor pitch with a contact record; inbox-manager files pitches
  silently. A pitch rule (sender describes their product, not a problem) belongs with `UnclaimedReplyService::isAutomated()`.
- **A client who leaves rude-to-Tim** (contact #218, Nov 2: "exceptionally rude", switching company) is in no queue; a lost-client note should reach Tim.
- **Yard for Otto's route days:** `ops_settings` closer_depot_lat / closer_depot_lng are empty.
- **A suite failure that did not reproduce** (once in four full runs on 2026-11-03); if it returns, capture the name.
- **`git push` to `feature/language` is refused by the permission layer** in this session; 20+ local commits wait on the worktree branch.

## Ada follow-ups (2026-11-03, after the register shipped)
- **Drift: 88 files on production differ from `feature/language`** (`app/Core/Auth/JwtAuth.php`, `session_config.php`, Accounting services, schedule pages, `appstack_*.php`, `public/.htaccess`…) — other sessions' deploys from other branches. Ada's drift row is now truthful and Critical. A session should walk the list: `scripts/prod-pull.sh --into-repo` each, decide branch vs live, commit what is wanted, redeploy through a manifest-recording script. Until then the red stands, correctly.
- **`ReviewRequestService`: Unknown column `c.review_request_sent_at`** (live error log 13:38, visit #2378) — a migration shipped and never run, or a column renamed; one of the "116 never run". Owner: Mia / visits.
- **"116 migrations never run"**: mark the hand-applied and renamed ones (done-/todo-) so the amber means something; 1390 failed on "column already exists" (already applied by hand).
- **Pulse `head_cards` fail 14× / `queues` warn 288× in 24 h** — the AI Office cards take 12.7 s to build; Pulse's own code (another session).

## Head harvest queue (Tim, 2026-11-03): complete each head entirely, in this order
1. **Sam** — in progress 2026-11-03 (client rhythm, comparables pricing, Penny→Sam payer terms, Sam→Penny pipeline line,
   signals digest, renewal radar, tiering, lead response times, quote hygiene, objection replies).
2. **Mia** — DONE 2026-11-03 (`docs/plans/2026-11-03-mia-harvest.md`); left: ads wiring when an account exists, content-strategy brief after margin-by-service, page-level SEO checks. Was: small-business pieces above + survey the sibling `marketing` plugin; diff against MiaCalendar / MiaSequenceService /
   MiaSocialService / MiaWording / ReviewReplyDrafter / MiaCampaignService.
3. **Ada** — DONE 2026-11-03 (`docs/plans/2026-11-03-ada-harvest.md`) — `operations` plugin (runbook, risk-assessment, compliance-tracking, status-report, process-doc) and finance
   `audit-support`/`sox-testing` evidence standards; diff against AdaSecurityRules / AdaSecurityWatch / BooksWatchService.
4. **Otto** — DONE 2026-11-03 (`docs/plans/2026-11-03-otto-harvest.md`) — `operations` plugin (capacity-plan, vendor-review, change-request) + small-business inventory/restock
   (velocity, stockout, reorder maths, buffer = min(30, max(7, lead/2))), payroll-prep punch rules weekly on time_entries;
   diff against OttoRules / OttoActionService / RecurringBillService / supplier lists.
5. **Yui** — DONE 2026-11-03 (`docs/plans/2026-11-03-yui-harvest.md`) — inbox-manager (needs-you / drafted / handled; >5 "needs you" means the threshold is wrong; archive never delete),
   voice profile + slop test, outreach cadences (0/+4/+11/+21; never two sends in 48 h; trades 6–8 am or after 5 pm),
   customer-support `ticket-triage` / `draft-response`; diff against YuiRules / YuiDraftService / IcloudInboxRouter.
6. **Kaname (Charlie)** — DONE 2026-11-03 (`docs/plans/2026-11-03-kaname-harvest.md`) — monday-brief ("merge, don't staple"; "the one thing" closes it; skip missing reports silently; ask
   before posting bad news), business-pulse rollup (worst section; forced red on named client + amount + deadline ≤ 7 d),
   report-builder sanity checks (partial period, totals tie, "n/a — source" never an estimate), report-pack cadence;
   diff against CharlieBriefService / CharlieRankService / CharlieUrgentService / HouseBriefAdapter.
Pattern for each: survey → plan doc → pure classes + tests → wire → prod-run dry run → Codex → deploy → verify → vault + skill.

## Sam: record why quotes are lost (2026-11-03)
- Add `lost_reason` (competitor / budget / timing / no decision / other) when a quote is declined or expires, so the plugin's win-loss review (win rate by source, size band and service; where losses die; median cycle) can run in a year. Today 34 accepted and 0 declined are recorded in 12 months — losses are not being marked.

## Earned autonomy — the Ittai Trust Ladder (Tim, 2026-11-04) — DECIDED: not for Sam
- **Tim, 2026-11-04: "Sam stays on a click."** No autonomy level for client-facing sends; Sam drafts, Tim sends. The notes below are kept for the other heads if the question ever comes up for them; nothing is to be built for Sam.
- Tim's direction: Sam (and every head) starts by recommending; the more Tim approves unchanged, the more Sam may do, until Sam himself asks "you've approved my last 20 quote follow-ups without changes — do you trust me to send these automatically?" Tim grants; nothing ever self-promotes.
- Five levels per head **per task type** (observe → assist → approve → trusted → autonomous). Trust belongs to the task, not the head: routine reminders may be trusted while discounts, price changes and scheduling promises always need Tim.
- Charlie runs a Trust Engine across the seven heads: approvals, edits, reversals, outcomes, complaints, exceptions. Approval earns confidence; outcomes validate it (20 unedited sends ≠ 20 good decisions). Reversible actions can be delegated; irreversible ones (changing an accepted quote, committing a price) stay with Tim.
- Granting needs: named action categories, spending limits, escalation rules, a complete log, one-tap revoke, and a weekly "your team handled N tasks, I needed you for M" line from Charlie.
- **Blocker to decide first:** this reverses Sam's rule 1 ("nothing goes to a client without Tim's yes"; nine automatic nudge rules disabled 2026-10-05 and must stay off). The ladder is a deliberate, logged exception granted by Tim per task type — a council decision before any build. Not part of the 2026-11-04 Sam dashboard hierarchy work.
## Ideas from the Aspire 2026 Commercial Landscape Industry Report — added 2026-10-27
Source: Aspire (ServiceTitan) survey of 1,015 US commercial landscape owners, May 2025, published
July 2025. It is a vendor's survey of commercial firms, so treat the numbers as direction, not as
Mowology's market (Mowology is mostly residential and strata). Each idea names what is shared and
what stays private.
- **Get paid on time (biggest signal).** 76% invoice within 4 days but only 39% are paid on terms;
  60% are paid a week or more late, 7% two to three months late. Ittai already sends the invoice with
  its PDF; the gap is the chase and the payment route.
  - Automatic, polite reminder ladder per invoice (email first; SMS only the short no-link form).
  - "Pay by e-transfer / card / ACH" on every invoice and reminder; late-payment cost shown to the
    owner, not only the client.
  - Shared: reminder wording and timing defaults. Private: each tenant's terms, clients, amounts.
- **Job-cost forecasting.** 37% expect equipment and material costs up 10%+; 58% expect 2-3 week lead
  times; "forecasting job costs and margins" is a named worry. Penny/Otto can warn when a quoted
  price no longer clears the margin given recent receipts and supplier price lists.
  - Shared: price-index hints from the supplier lists. Private: the tenant's margins and prices.
- **Wage-aware pricing.** 70% plan raises (44% by 4%+); maintenance crews mostly $17-$30/hr in the
  survey. Prompt "your labour cost moved, re-check recurring prices" at renewal time.
- **Recurring maintenance is the money** (59% earn most revenue there; 35% of revenue is repeat
  business, 26% referrals). Make renewal, upsell and referral nudges first-class (Sam's pipeline).
- **One system, not seven.** 90% use 4+ tools, 62% use 7+, 29% use 10+. Top reasons to switch:
  automate workflows (58%), efficiency (51%), feature gaps (44%), scale (36%), margins (30%). Top
  switch worries: features, price, all-in-one, integrations, support/training. The pitch and
  onboarding should say "replaces your N tools" and show the list (accounting, payroll, GPS,
  marketing, estimating, invoicing).
- **Features tenants say they want in 2025:** process automation, customer notifications, smart
  routing, employee training and certification. Ittai has or is building all four (heads, notices,
  route planner, quiz); name them in the product copy in the survey's own words.
- **Client-retention reporting.** Retention is the top risk to goals; give the owner a retention and
  repeat-revenue view (churned, at-risk, renewal dates).
- **Quality validation** ("validating quality of work" is a listed risk): before/after photos and
  visit proof attached to the invoice, already in the selling points.

## Platform Terms of Service — built 2026-10-25 (gate OFF)
- Draft at /terms.php, acceptance tables (migration 1381), sign-in gate for admin/manager.
- **Owed before the gate goes on:** a lawyer settles the [bracketed] items (entity name, liability cap,
  governing law and venue, export window); then insert a terms_versions row (is_current=1) whose
  version matches TERMS_VERSION in public/terms.php.
- **Later:** clean /terms URL (needs the live .htaccess merged), add-on schedules for Payments and
  Accounting (Wave-style), acceptance in the native apps, and a send-to-owner email when the terms change.

- (2026-11-04) Receipts roadmap: faster capture, learning from every read, self-filling vendor directory, Otto lot borders for stores — docs/plans/receipt-roadmap-2026-11-04.md. Firecrawl-style page fetch for supplier availability: PageFetchService (curl + cleaner, Firecrawl API per supplier behind a flag), with supplier availability. Bank statements Claude fallback: StatementLlmExtractor gated by opening + lines = closing, learned per-bank preset.
## Android crew app as a founding business sees it — first local run 2026-10-26
Seen on the emulator against `claudia.ittai.ca` on the local test site (`scripts/local-android.sh up`;
docs/LOCAL_SITE.md "Android emulator"). The server side is right: Host → tenant database, Ittai sign-in page,
native sign-in, the tenant's own schedule. The APP still says Mowology. In the order Tim called them:
1. **Splash shows the Mowology logo** (launcher icon + splash in `android/app/src/main/res`, shared by both
   flavors). A founding business must never see it.
2. **Sign-in screen reads "Mowology / Field Manager" and "Access is restricted to Mowology staff."** — hardcoded
   in the app, not from the server (the server's own sign-in page already says the business's name).
3. **Sign-in (and every native screen) uses Mowology green** (button, "Show", tabs, pills). Tim: "the sign in
   page should only be ittai design brand colors" — Ittai Design System v1.2 tokens, nothing of Mowology's.
4. **Initiation should start from a sign-up screen** (Tim). Today the app only signs in to a business someone
   already provisioned (TenantProvisioner, owner-run). The first screen for a new business must be sign-up:
   create the business, then the owner's login — i.e. self-serve provisioning from the phone.
5. Bottom tab bar on the day screen has 8 tabs with labels wrapped letter by letter ("To da y", "Se arc h") —
   unreadable on a Pixel-6-width screen.
6. Crew gets 403 on `team-mobile?mode=brief/brains` at every open (expected for crew, but the app asks anyway).
7. **Android day screen must match the iOS Schedule screen** (Tim, with the iPhone screenshot 2026-10-26: "they are
   meant to be similar/same"). iOS: five icon tabs — Schedule · Time Clock · Search · Receipts · AI Office; week
   strip with MON/TUE day names; each job card shows est. arrival time + distance, the service tag pill, "First
   visit" / "Last done N days ago", the client and the crew names, "n visit(s)", a ··· menu. Android today: eight
   text tabs, no arrival estimate, plainer cards, a "Display" link and a "Web app" button in the header.
   Map mode too (iOS screenshot 2026-10-26): the list/map toggle in the header, numbered pins with the address
   label, the current-position dot, a collapsible stop card (time, distance, "1/3", name, address, last-visit
   line) with **Directions** (filled) and **Move** (tonal) buttons, locate-me button — Android's map icon must
   open the same thing.
   **Sign-up must flow into the EXISTING onboarding path** (Tim, 2026-10-26): `app/Modules/Onboarding/Services/
   OnboardingService.php` — Name → Company → QuickBooks → Your books → Accountant → Done (`/crm/onboarding/`,
   each step owned by a head; order/skips in ops_settings), plus the planned Penny-first unlock
   (`docs/plans/2026-10-24-claudia-onboarding-penny-first.md`). Sign-up = create the business + owner login, then
   the same steps, on the phone — not a second onboarding.
   **Built 2026-10-26 (both halves, local only).** App: `codex/native` 9776382…efcf6a9 (Codex builds 24/24b, behind
   `android.native_signup`). Server: `public/api/auth/signup.php` (claims a pre-provisioned, unclaimed business — owner
   email must match, claimed = `ops_settings tenant_claimed_at` or the owner has signed in; 2–60-char name),
   `public/api/onboarding/map.php` + `step.php` (JWT; `SignUpService`, `OnboardingStepService`,
   `OnboardingApiPresenter`; spec `docs/plans/2026-10-26-signup-onboarding-api-codex-spec.md`). Walked end to end
   against an unclaimed local tenant (`fern`). **Deployed 2026-10-27 (Tim's go):** the three endpoints, the three
   services, `JwtService::generateMobileJwt`, the transaction-joining `BusinessIdentityService::upsert`, and the feed
   keys `native_signup` / `native_crew_schedule` both OFF in `public/crm/downloads/app-version.json`. Checked live:
   mowology.ca → 404 not_available; testcompany.ittai.ca → 400 field messages, 409 taken, 405, 401 without a token.
   OPcache reset still owed (admin click) before the first real sign-up — the two edited helpers are only reached on a
   successful claim. **Owed:** `user.business_name` in `token.php`; run the real app through sign-up on the emulator
   (rebuild with `-PtenantTestHost=<fresh unclaimed key>.ittai.ca`); Tim's open calls — crew fifth tab, search scope,
   map tiles.
   **Superseded 2026-10-27 — sign-up v2 (Tim: "you would just need your full name, cell phone number, email address, and
   create a password, verification should be done then go to screen one").** Sign-up asks only for the person; a 6-digit
   code by email (SMS best effort); then every existing onboarding step on the phone (About you → Company lookup/confirm →
   QuickBooks connect from the app via a Custom Tab, or Your books → Invite accountant → You're set up). Server: spec
   `docs/plans/2026-10-27-phone-signup-v2-codex-spec.md`, Codex build signup-v2, commits 5d3af841b + 2222998af
   (`signup.php` request code, `signup-confirm.php`, map/step `data`, `quickbooks-start.php`, phone path in
   `quickbooks-callback.php`, QuickBooks redirect URI follows the business host). App: `codex/native` fde10c6 + 6154d9d
   (Android session spec `docs/plans/2026-10-27-android-phone-signup-v2-codex-spec.md`), walked end to end on the emulator
   against `sage.ittai.ca`. Tests 3613 web / 516 per Android flavor. **Deployed 2026-11-02 (Tim's go, switch still OFF):**
   the 12 server files via `scripts/deploy-safe.sh`; checked live on testcompany.ittai.ca (v2 four-field 400s, 409 taken,
   405, 401 on map/step/quickbooks-start, callback with a bad phone state falls through to the login redirect) and
   mowology.ca (404 not_available); OPcache revalidated on its own. **2026-11-03:** Ittai-flavour test APK with the two-people
   icon, "Ittai" label and Ittai splash at `/crm/downloads/ittai-testcompany-signup-v2-test.apk` (codex/native d28a824 + a3f1083,
   not pushed). Per-business feed override live: `/crm/api/app-version.php` merges `app-version.<key>.json` over the shared file on
   a business's own address (`AppVersionFeed`); `app-version.testcompany.json` turns on native_auth, native_signup,
   native_crew_schedule; mowology.ca feed unchanged (checked). Intuit redirect URI for testcompany added by Tim; the phone
   connect round trip still needs Tim's Intuit sign-in. **Owed:** add each further business's callback URL to the Intuit app
   (testcompany first) and prove the Intuit tab round trip on production; SMS leg unproven; Tim's call: after "Yes, I use
   QuickBooks" + Skip, the map marks "Your books" Not needed (existing web rule) — keep, or ask again?
   **Rehearsal walk 2026-11-03 (Tim's phone, rehearsal.ittai.ca, final APK):** step 1 proven — fresh install opens native
   "Create your login". Two first-impression findings for the Android session, Tim to decide after the walk: (a) no visible
   splash or welcome — the Ittai splash exists (`tenanttest/res/values/styles.xml`, hexagon icon) but MainActivity is a UI-less
   dispatcher that finishes at once and nothing calls `installSplashScreen()`, so the Android 12 splash is a sub-100 ms flash;
   no welcome composable exists; (b) the brown "TEST TENANT: <host>" banner is gated by the flavour (`BuildConfig.IS_TEST_TENANT`,
   `app/build.gradle:70-76`), so a build for Claudia would show "TEST TENANT: claudia.ittai.ca" — dropping it needs a non-test
   Ittai flavour (and the default-on native switches keyed off a separate `IS_ITTAI` field, not `isTestTenant`). Also: "Back"
   on the first screen. **Walk completed to the day screen 19:23** (two server fixes deployed mid-walk: sign-up
   duplicate-key 500, registry false warning). Blockers + full findings list in
   `docs/plans/2026-11-03-claudia-rehearsal-runbook.md` → "The walk": QuickBooks import off on production (Accept
   refuses, Continue loops), TEST TENANT banner, Claudia's Intuit URI; plus ~12 first-impression app fixes
   (incl. "Charlie" → Kaname on Android).
   **Migrations per business (found 2026-11-03):** a migration run on Mowology after a business is provisioned never
   reaches that business (walk-1 rehearsal lacked `snow_runs`). Needs a per-business migration runner before more
   founding businesses; until then provision Claudia's after the latest migrations.

- **Crons per business: phase 1 LIVE 2026-11-04.** `app/Core/Cron/business_crons.php` (started from pulse_check every 5 min) runs the 17 crons in `BusinessCrons::REGISTRY` for every business. qbo_sync and contract_billing fan out inside their own crons (another session, G1–G9). Still Mowology-only, from Codex's audit of all 58 crons (2026-11-04):
  - **Phase 2, after the outbound gate (`Tenant::isTest`, G9) is live:** client/crew sending and billing — campaign_sender, automation_runner (subject defaults to "Message from Mowology"), invoice_reminders (hardcodes "Mowology" and (778) 846-9273), contract_billing (done by G9), sync_ledger, auto_clockout, forgot_clockout_sms (hardcoded phone), tracking_silent_alert, quote_request_reminder (texts a global admin number), seasonal_triggers (queues campaign mail), and generate_visits' snow statements and approved-quote sweep. Fix each hardcoded identity first (business_settings).
  - **Phase 3, needs per-business settings:** weather_guard and seasonal_outlook (Vancouver station/forecast fixed), penny_prepare / process_ocr_queue (Mowology's Anthropic / Google Vision keys: who pays?), push_drain (one APNs app), social_publisher + mia_* (per-business Google/Meta accounts), autopay (Stripe Connect), trackimo_poll (per-business tracker).
  - **Never per business:** the mailbox pollers (office@, receipts@, iCloud, e-Transfer, Yardi), CMS/website crons, security_posture, schema_snapshot.
  - Live-only crons not audited (source not in the repo): mia_events_drain, penny_chase, agent_detect, agent_eval, audit_export.
  - The server timezone is America/Vancouver for every business (config.php). Business runs follow the registry times in Pacific; Mowology's real crontab fires in server time and does not always match the registry.
- **QuickBooks import drops the property's province (found 2026-11-03).** `QboOnboardingService::applyClients()` passes `property_address/city/postal_code` but no province, so every imported property is stored as the default 'BC'. Fine for Claudia. For a business outside BC, Otto would wrongly treat its properties as BC. Pass `ShipAddr.CountrySubDivisionCode`.
- **Lot maps outside BC:** `OttoAutoPlaceService::LOT_MAPS` has BC only. Other provinces show "no public lot map for <province> yet — draw the border". Add a source per province when a business there signs up (Alberta: municipal open data, e.g. Calgary parcels; research needed).
- **Local harness:** `scripts/local-site.sh php …` does not set the dead proxy that `start` does, so a CLI run reaches real outside services. Export the proxy variables in `php_run` too.
- **Button sizes, styles and positions are inconsistent (Tim, 2026-11-05: "We should review styles sizes and positioning rules").** v1.2 has only touch-target sizes and "one dominant action" (`.claude/skills/ittai-design-studio/references/v1.2-rules.md`), no button ladder or placement rules, so every screen invents its own. Seen 2026-11-05: web e-Transfer card, a small "Record payment" with a tiny "×" beside it and eight unlabelled stacked fields; the iPhone visit screen, "Skip Visit" as big as "Start Job", "Last"/"This" wrapping to "Las t"/"Thi s", the centre bead covering the Photo proof tiles and list rows (content not inset above the bar); the Penny duplicate card, small buttons too close together. Icon sizes vary too (Tim, same day): e.g. 22 pt tab icons beside 24 pt and 1.35× ones, mixed SF Symbol weights and sizes in rows and tiles. Do: inventory every button, icon and action placement on iOS, web and Android (Codex, code only); write the rules into v1.2 (button sizes per role, an icon size scale per context (bar, row, button, tile), square decision tiles, gaps, where actions sit, destructive kept apart, content inset above the bar); then fix screens worst first.
- **Streamline services and how the system reads them (Tim, 2026-11-05).** Service names live in several places (`job_plans.service_type`, quote/invoice line items, Jobber `subject`/`line_items`, products) with no single list, so Mia can't reliably tell a fall cleanup from a regular visit. The payment thank-you ask (`docs/plans/2026-11-05-payment-thank-you-seasonal-ask.md`) is limited to fall cleanup until this is done. Do: one service list per business (tenant-neutral), each history source mapped to it, then widen the thank-you ask and `MiaFinder::seasonal()` to every seasonal service.
- 2026-11-05 iOS top bar to complement the meniscus tab bar: quiet flat bar, avatar · day title (tap = date picker) · one navy +; map becomes a List/Map toggle by Mine/All crews, refresh = pull-down; "Today" chip only off-today. Needs a design-studio round.
- 2026-11-05 Visit length from GPS on site (phones + truck), timer only when it agrees; one writer (Otto). Plan in chat 2026-11-05.
- 2026-11-05 Add a client, job and quote from inside the iPhone app (Tim: "We should be able to add a client/job/quote within the app"). Today the bar's Add dial has Job and Client, both through FieldJobView (`Features/Schedule/FieldJobView.swift`), and Client always creates a job too. Missing: a client on its own, and a new quote (the app can only list quotes, `GET /api/schedule/quotes`). Needs a plan: which quote fields on a phone, the create endpoint, Sam's rules. Then Quote joins `AddDialItem` (`App/AddDial.swift`).

**Claudia keeps QuickBooks (2026-11-04):** sending to QuickBooks is built but runs for Mowology only; per-business
run, imported-customer links, her own items, phone switch, payment bank-match test, Production keys; shadow
ledger (`books_mode`, monthly compare with her QuickBooks reports) when she considers switching.
Plan: `2026-11-04-claudia-quickbooks-sending-plan.md`.

**Walk 2 web view of rehearsal2 (Tim's screenshot, 2026-11-04, /crm/jobs/schedule.php):** a business that is not
Mowology still shows "mowology" as the sidebar logo, "mowology CRM © 2026" in the footer and "Vancouver, BC" (not
from business settings); the sidebar head is "Charlie" (should be Kaname); the visit-complete panel ("Job Complete!",
"Add small job or extras", "Complete & Create Invoice", "Complete — No Invoice") renders unstyled and visible under
the week grid; dashboard targets show Mowology's ($6,000 week target). All first-impression items for Claudia.

**QuickBooks import field check on rehearsal2 (2026-11-04, `scripts/qbo-import-check.snippet.php`):** 60 clients,
23 services, 44 suppliers, 13 account mappings, business GST. Names, emails, phones, mobiles, companies, service
prices and QuickBooks item links all match; a second Accept added nothing (idempotent). Two real gaps:
1. **Billing address of a person client is dropped** (44 of 60): ContactService stores billing only on `companies`;
   a QuickBooks customer with no company keeps its service address (property) but loses a different mailing address.
2. **Two clients at the same street address:** `addPropertyToContact`/createContact reuse the first property with that
   address, so the second client gets no property of its own (36 here, because the sandbox shares 24 public addresses;
   in real data: couples entered as two customers, landlord + tenant, duplicate QuickBooks customers).
Also seen: the QuickBooks page subtitle still says "nothing is sent to QuickBooks yet"; a new business's chart of
accounts is Mowology's (Lawn Care, Hedge & Shrub, Snow Removal, Landscape Design).

**From Otto's session (2026-11-04):** generate_visits, run per business, skips snow statements and the approved-quote
sweep behind `Tenant::isDefault()`. Gate them on `Tenant::isTest()` instead (G9 added it), so real Ittai businesses
get them after phase 2.

### Status 2026-10-26 (evening) — Codex builds 24 + 24b on `codex/native` (9776382, 9bfaa3c), checked on the emulator
Done in the tenanttest flavor: Ittai symbol launcher + splash; sign-in shows the business name, "Crew app", neutral note, brand-indigo button; per-flavor
generated tokens (`ittai` neutral tenant, no Mowology green); five icon tabs (Schedule · Time Clock · Search · Receipts · AI Office/Account); crew never
requests team-mobile; iPhone-style stop cards (est. arrival · distance, service pill, history line, status, client, crew names for admins, n visits, ⋮ menu);
week-strip chips; map with numbered pins, address chips, position dot, My location, collapsible carousel with Directions / Move (tonal); sign-up screen and
onboarding map behind `android.native_signup` (server contract named in docs/plans/2026-10-26-android-ittai-crew-app-codex-spec.md §4 — NOT built).
Left over (small, from the emulator run):
- The job-22 header week strip still shows ONE-letter day names (M T W); Tim asked for MON/TUE. One-line change in the native header strip when `native_crew_schedule` is on.
- Map: address chips overlap neighbouring pins on dense fake data; "My location" is a text button, not an icon; no map tiles (no SDK/key in the offline build — Tim: Google Maps key or osmdroid?).
- "⋮" / "⌄" are text glyphs (render fine in Inter on the emulator); could become drawables like the tab icons.
- Seeded `crew`/`manager`/`admin` passwords in `scripts/local/.credentials.local` no longer matched the DB (401); the crew one was re-hashed locally to the recorded value. Re-check after the next `seed.php` run.
- Server side still owed: `POST /api/auth/signup.php` (claim an unclaimed pre-provisioned tenant), `GET/POST /api/onboarding/map.php`, `POST /api/onboarding/step.php`, `user.business_name` in token.php — second spec.
- 2026-10-26 evening, after Tim's look: (a) the "Schedule / Mon 26 Oct" title bar is gone on the Schedule tab (ac3688f); (b) sign-in now shows the approved v1.3 gold-beam "ittai" wordmark drawn from the SVG masters (efcf6a9; masters copied to the Android repo `docs/design/ittai-v1.2/wordmark/`; rules + boards recorded in the Ittai design skill `.claude/skills/ittai-design-studio/references/wordmark-v1.3.md` on branch claude/ittai-design-studio-skill-889089); (c) fifth tab = AI Office for admin/manager, Account for crew (iPhone rule) — Tim: "account is meant to be AI Office" → decide whether crew get AI Office too (the server refuses office data to crew today, so it would need a crew-shaped office); (d) Search "practically anything" incl. vendors — scope decision pending (crew vs office, money); (e) the owner's AI Office overlay still says "Charlie" — the Kaname rename has not reached Android.
- 2026-10-27 — **the three missing New rows built** (Tim: "New client, New quote and Add a note. Build that"). Server (commit a3134ec4, deployed): `POST /api/schedule/field-job {action: create_client}` (client + one property, no job; shares the contact step with create_client_job) and new `POST /api/schedule/client-note {property_id, content}` (clients.view, idempotent); 5 tests, suite 3599 green. Android (codex/native, Codex 82828c1 + Claude fixes): the sheet is now Snap a receipt · New job · New client · New quote · Add a note · Clock in. New client = a client-only mode of the add-job flow (address prefilled from GPS, "Save client", then "Add a job for them" / Done). New quote = pick today's stop or a searched property → the recommendation flow from its visit; a property with no visit today gets "New job here" first (there is no blank-quote route, by design). Add a note = same picker → a visit note (today's stops, durable queue) or a client note (searched property, new endpoint). Codex review findings on the server: one real (JSON array cast to property 1) fixed; three pre-existing (idempotency keys not scoped per endpoint; check/store race; create_client_job can orphan a contact when the address is already attached elsewhere) — follow-ups, not new. OPcache reset still needs Tim's tap for create_client to be live. iOS still owed for all of navigation + these rows. Seen: production claudia.ittai.ca 404s every /api/* path (token.php, schedule/day) while /crm/api/app-version.php answers — the tenant host does not serve the JWT API.
- 2026-10-27 — **iOS showed last week's photos on today's visit (Tisdall)** → not a photo bug: the stop reschedule carried a photographed, never-completed `job_visits` row onto this week's stop. Built `VisitCarryGuard` (commit 1953cd4b, deployed): a visit with an After photo or completed_at is completed where it is (completed_at = photo time) and a fresh visit goes on the new date; wired into `StopRescheduleService`, `VisitLifecycleService::moveVisit`, `UnscheduledWorkService::moveVisitDate`. Codex: 2 real (single-visit paths now atomic; duplicate sequence retried), 1 narrowed (stop-level settling = scheduled only), 1 not real. Suite 3610. **Today's Tisdall data is NOT repaired** (last week's visit still carries this week's stop; Tim asked only for the guard) — repair snippet is a prod-run away if wanted. Also seen: `/crm/api/reschedule-visit.php` answers HTTP 500 to an anonymous request (siblings 302) — identical to repo, untouched by this change, cause unknown (error_log not at public/error_log).
- 2026-10-27 — **Ask first went to the caretaker, not the property manager** (Tim on site at Tisdall: "trying to send this with ask first to the property manager"). `FieldAskService::recipients()` never looked at `properties.property_manager_id` while invoices already route there. Now (commit 49905f88, deployed): the manager firm's billing/primary contact wins Ask first and is the quote recipient; an unsent draft follows the live rule when opened; the firm's contacts count as B2B for consent; iOS label "property manager" in the next build. Codex: 3 real fixed, 1 documented (email-only routing still needs a contact row), 1 **pre-existing follow-up: `companyManaged()` grants the B2B consent basis to ANY contact once the property has a `company_properties` row** — tighten to contacts related to that company. Unverified: whether 6015 Tisdall actually has a property manager set (production reads blocked in this session).
- 2026-10-27 — **Mowology Android flavor in the Ittai design** (Tim: "review the mowology app and brand it with ittai design") → review in `docs/plans/2026-10-27-android-mowology-ittai-branding.md`: the Ittai screens are already in the flavor behind the live `android.native_*` switches (OFF; 1.6.0 crews see the WebView); needs Tim's go on the switch flip (safe for 1.6.0, which ignores the new keys), the icon/name call, and a phone trial of a Mowology-flavor test APK with his login.
- 2026-10-26 night — **navigation adopted** (Tim: "Yes adopt" on the round-2 mock, canvas KCesZ3bUE654SMPDopFzzV): Ittai symbol 40 px centred in the top bar opens AI Office (admin/manager) or Account (crew) full-screen; the bottom bar is Schedule · Time · **+ New** · Search · Receipts, New opening a full-height sheet (Snap a receipt · New job · Clock in — New client / New quote / Add a note omitted until a native route exists); month "Oct 2026" beside Today. Android: Codex round 3 spec `docs/plans/2026-10-26-android-ittai-crew-app-codex-spec-round3.md`. **BUILT on codex/native** — Codex a4a9f88 + Claude review fixes (compact Today, aligned New slot, MON/TUE strip); emulator-checked on claudia.ittai.ca; tests 503/503 per flavor; nothing released. **Owed: iOS to match** (MainTabView: symbol entry, + New, "Time" label). Seen in passing, not fixed: the opening brief shows "as of M10 26 9:32 pm" (a date-format slip in the overlay, Kaname rename also still pending).

## 2026-10-27 — Android phone sign-up v2 (Task 28, codex/native fde10c6 + 6154d9d, NOT released)
- Built from `docs/plans/2026-10-27-android-phone-signup-v2-codex-spec.md`; walked end to end on the emulator against sage.ittai.ca (now claimed). Behind `android.native_signup` (forced on for the test-tenant flavor only).
- Owed: the Intuit round trip from the phone on production (testcompany); the SMS leg; the owner-facing wording of the server's 409 `not_set_up` (today it names secrets.php); a phone trial by Tim.

## 2026-11-04 — from Tim's tablet walk and two design references (not built)
- **Sign in with Google (Android)** — Tim: "Sign in with google is useful on android"; Google project must be **Ittai** ("Then it has to be ittai"), owned by ittai@mowology.ca for now ("we will change later"). Spec: side-session notes `2026-11-04-sign-in-with-google-spec.md`. Server half: parent Android session; app half: Codex task 33. Blocked on Tim signing ittai@mowology.ca into Chrome (or creating the project himself).
- **Wide-screen sign-in** — two panels (navy brand panel + form) sliding between sign in and sign up, for web at desktop width and tablet landscape only; phones keep today's flow. From a "interactive login page" reel Tim shared.
- **"Meniscus" bottom bar** — the active tab lifts out of the bar as a bead in a notch and slides between tabs. Fits the adopted bar (Schedule · Time · + New · Search · Receipts) if done in v1.2 terms: ONE accent (tenant colour, not a colour per tab), no glow, no drag-the-bead, still under reduce-motion, ≥48 dp targets for gloved hands. Needs a design-studio round before any build.

## 2026-11-04 — Tim's rehearsal2 tablet walk: findings (Android, codex/native)
- **Meniscus bar BUILT** (codex 3d5b627 + Claude a3410cc, + this fix): Ittai builds only; bead replaces the raised + New. **iOS to match** — Tim: "Can we do it on ios as well?" (iPhone bar today: Schedule · Time Clock · Search · Receipts · AI Office).
- **Phone permissions step** — Tim: "the app needs to setup location permissions, camera usage, always in etc". Onboarding should ask for location (Allow all the time, for tracking), camera and notifications, each with a plain why. Not built.
- **Onboarding axis on tablets** — Tim: "On the tablet the number is very small… alot of space not used"; wants better styling and axis animation. Needs a tablet layout (larger step number, wider content, use of width) and motion on the axis.
- **Kaname brief clips on the tablet** — "Start the day" button cut off at the right edge (fits on a phone).
- **Finish screen axis dots** don't line up with the rows.
- **New client form** says the address was "filled in from where you're standing" while the street field is empty (only City filled).
- **QuickBooks "Back to Ittai"** does nothing in the Chrome Custom Tab on the tablet (`ittai://return` resolves when sent directly). Proposed: `intent://return#Intent;scheme=ittai;end` / auto-redirect. Server: parent session.
- **QuickBooks Read/Accept skipped** — Tim reached Done without reading QuickBooks; Done should require or offer the read. Sandbox customers need real Vancouver (public-place) addresses — Tim: "We need vanciuver addresses in there". Imported data must match our tables — Tim: "We need to ensure the data pulled from quickbooks matches our databases".
## Area tool ideas from AreaMap Pro (App Store, 2026-11-02)
Tim asked which AreaMap features fit `crm/products/area-measurement.php`. Already have: polygon/polyline, satellite/hybrid, perimeter, groups, undo/redo, save-to-property, PDF/JSON/screenshot, per-sq-ft pricing, plant focus.
- **Material estimates from the shape** (their main paid feature): area × depth → mulch/soil/gravel yards, sod rolls, seed lbs; polyline length ÷ post spacing → fence posts/rails. Feeds quote line items directly. Logic in a `MaterialEstimateService` with a test.
- **Street View peek** before driving out: Google Street View is already licensed with our Maps key; one panel on the measurement page.
- **Metric toggle** (m², ha, m): cheap; matters once Ittai has tenants who think metric.
- **Feature pin with coordinates** (a tree, a valve box) saved on the property: builds on the 2026-11-02 photo pins; same `media_assets` position columns or a small `property_markers` table.
- Skip: GPS boundary walking (city lots trace faster from satellite; background tracking is heavy in the WebView), KML/GPX/GeoJSON export (no buyer).
- **Otto's icon (Tim, 2026-11-06):** "Otto is a hex icon now I thought". Check which icon Otto (operations head) shows in the iPhone app against the current head icons and match it. Own chat.
- **Add a job: repeat options (Tim, 2026-11-06, iPhone "New client" step):** the Week / 2 weeks / Month segmented control is hard to tap; wants a day picker, Annual and Custom repeat, and "best day to service regularly". Bring the iPhone sheet up to the web's repeat options. Own chat.
## Market research per product: find local suppliers, fetch their prices, ask for delivery quotes (Tim, 2026-11-03)
Tim: "in general our CRM should take a product our client sells and then search for local suppliers and fetch their prices and/or email them requesting delivery prices etc."
What exists (verified 2026-11-03): `MarketPriceService` reads published Shopify feeds weekly (My Garden Bag, live, shared regional layer, migration 1375); Otto's supplier directory and finder; `SupplierPriceListService` (a tenant's own trade lists, private); `SupplierFormService` (Otto fills a supplier's form, sends only on Tim's yes, from office@); the vendor knowledge commons for shared facts. Not yet: nothing starts from a PRODUCT and goes looking, nothing asks a supplier for a delivery price, nothing connects the market table to a product's price outside the mulch fact (being wired 2026-11-03: `MulchPriceBand`).
Shape to plan (own chat, plan first): (1) per product, find candidates (the directory, the web, Tim's names), (2) read published prices where a feed exists (reader per site type; Shopify done), (3) where none exists, draft a "delivery price for <product>, <quantity>, <postcode>" email to the supplier, sent only on Tim's yes from office@mowology.ca, replies read by the existing supplier inbox reader and turned into a price row with the source and date, (4) shared facts (a public price) go to the regional layer, a private quote stays with the tenant, (5) every price carries its source, date and "GST stated or not", never a guess, (6) a read that finds nothing says so. Multi-discipline tenants: no trade words in the schema; the product, not "mulch", is the key. Open for Tim: how many suppliers per product, how often to re-ask, who may be emailed.

## Phone receipt capture: word positions + camera hints (Tim, 2026-11-06, "build all")
- **Word positions:** the iPhone (Vision `VNRecognizeTextRequest`) and Android (ML Kit) send each recognised line with its bounding box beside the plain text; the server builds rows from them the way `reconstructLinesFromVisionResponse()` does for Google Vision. Why: phone plain text puts Chevron item names in one block and prices in another (most of Chevron's 71 unread receipts, replay 2026-11-06). Keep the upload backwards compatible.
- **Camera hints:** edge detection with crop or straighten (iOS `VNDetectDocumentSegmentationRequest` / VisionKit; Android ML Kit Document Scanner) and a "hold flat, fill the frame" hint on blurry or skewed photos. Capture-only stays.
- Needs its own chat started from the desktop app (owns `ios/` + the Android repo + one server row-builder). Could not be started over Remote Control.

## Phone day carousel: the line chooses the day (Tim, 2026-11-06) — BUILT in iPhone 1.3.101
- On phones, swap the working-week strip for a continuous day carousel that snaps the chosen day onto the Schedule
  bead's axis (`ItTabSlot`), so the centre line runs straight from the day → its stops → the Schedule bead (SPEC §13).
  The day on the line is the day shown; swipe or tap snaps a day onto it; "Nov" follows it. No week walls.
- iPad / desktop (≥ 768 pt) keep the week grid (the week at a glance matters for office planning).
- Trade-off: past days sit off the left edge (one swipe; "Today" returns). Mine / All crews already moved above the
  days in 1.3.100 for this. Simulator check before TestFlight (snapping, selection sync).

## Schedule bead cycles its views (Tim, 2026-11-07: "What if the schedule button can switch the view from map to numbered to cards?")
- **BUILT 2026-11-07 (iPhone):** tap the Schedule bead = next view (numbered → cards → time → map), long press = pick, bead shows the current view, top-bar map button gone, remembered per phone; new hour-grid Time view (`DayTimeGridView`). **Left:** first tap scrolls to top when the list is scrolled; Android to match.
- Tapping the raised Schedule bead while on Schedule cycles numbered timeline → map → cards; the first tap scrolls to the top when the list is scrolled down.
- The bead's icon shows the current view; a long press opens a menu of the three; the top-bar map button goes; the last view is remembered per person; VoiceOver says the view and what a tap does.
- Same pattern as Receipts (tap the selected bead = camera, iOS 1.3.81). Android to match later. Needs its own chat (iPhone `ios/` only).

## iPhone smoothness: bottom bar, calendar strip, rolling + (Tim, 2026-11-07: "The main bottom navbar is still not smooth. Also the calendar.")
- **BUILT 2026-11-08 (iPhone), bar moved to Core Animation** (Tim: "ensure smoothness of movement of the bar is AAA, perhaps page load should happen after the bead lands?"). Measured in the simulator with the app blocked for 150 ms just after each slide starts (`-mwBarDemo stall` + `ios/tools/bar-smoothness.py`): the old bar froze for up to 150 ms, the new one never more than two frames. The bead leaves on the tap and the screen changes one turn later (not after the landing: that would add 0.4 s to every tab change). Also: 120 Hz key in Info.plist, long-press-then-hold no longer opens the dial too, a tap on the bead mid-slide no longer falls through to the page, VoiceOver reads "Tab n of 5", Large Content Viewer on the labels, Reduce Motion cross-fades. **To check on Tim's iPhone:** the feel at 120 Hz; a long touch at the large accessibility text sizes (Large Content Viewer beside the long press on Add and Schedule).
- **Android native to match (Tim, 2026-11-08: "once completed do same for android native").** Same review and the same pass on the Compose bar (`ui/ittai/MeniscusGeometry.kt` and its bar): one sampled spring, motion off the main thread's critical path, bead first then the screen, the long-press and mid-slide tap fixes, TalkBack tab position. Codex writes Android and is out until 2026-11-11.
- **Navigation, next (from the 2026-11-08 review, none built):** a light haptic tick on every tab change; tapping the selected tab returns to its top (pop to root, scroll to top, Search focuses its field; Kaname already does); warm each tab's first render shortly after launch so the first visit is not the slow one; the bar leaves with the keyboard's own curve instead of vanishing.
- **BUILT 2026-11-07, iOS 1.3.112:** bar split into still buttons + moving notch/collar/bead (only the bead's glyph per frame); Add's + spins one turn per slot travelled (1 from Receipts, 4 from Schedule), faster the further; calendar chips built once and Equatable. **Left:** the fixed selection ring on the centre axis (a design change), deferring the new tab's first render.
- **Bottom bar** (`ItMeniscusBar.swift`): `ItMeniscusBarBody` is Animatable, so the whole bar (five Buttons with gestures, labels, icon fades) is rebuilt every frame of the bead's slide. Split it: the buttons/labels a static layer, only the bead + collar + notch animated (offset + the notch Shape's `animatableData`). Start the new tab's heavy first render as the bead lands, not mid-slide.
- **Calendar strip** (`WeekStripView.swift`): 181 non-lazy chips (kept non-lazy after the 1.3.101 blank-space bug) are all rebuilt whenever `centred` changes during a swipe, each re-formatting its date in `summary()`, plus a `matchedGeometryEffect` pill. Fix: compute the 181 chip models once (refresh when a week's dots arrive); make `DayChip` skip redraws when unchanged; replace the sliding pill with a fixed selection ring on the centre axis that the days scroll under (same idea as the duplicate number row on the Kaname line).
- **Add's + rotation** (`ItBeadSpin`): Tim asked for more and faster turns the further the bead travels (Schedule furthest). Agreed form: the + rolls like a wheel along the bar, turn = distance travelled ÷ radius, in step with the slide, then settles into the × as now. Reduce Motion skips it.
- iPhone only; render in the simulator before a build. Needs its own chat.
- **Day carousel rebuilt 2026-11-08, iOS 1.3.132** (`DayCarouselView.swift`, rules in `DayCarouselRules.swift`): the pill is fixed on the line and the days pass under it (text turns white exactly at the pill's edge); the day loads only once the strip has come to rest on it, then the list fades in; the day either side is preloaded; fixed stale dots after Mine / All crews, dates beyond the strip's window, "today" after midnight, "Nov" lagging the line. **Left:** how far a flick carries (judge on the phone; one line, `scrollTargetBehavior`); a pause of a tenth of a second exactly on a day mid-drag loads that day early; VoiceOver focus moving along the strip still changes the day (as before).
- **Android to match (Tim, 2026-11-08):** the native branch (`codex/native`, `SchedulePlusScreens.kt`) has no day carousel: three week strips (`NewWeekStrip`, `CrewWeekStrip`, `WeekStrip`) that swipe a whole week and are disabled while a day loads. Build the iPhone's carousel there (fixed pill on the Schedule axis, land-then-load, neighbour preload) from `DayCarouselRules`. Needs its own plan; Codex writes Android and is out until 2026-11-11.

## Android meniscus bar: implement the redesign (Tim, 2026-11-09: "The android meniscus bar has been redesigned and needs to be implemented")
- Next Android build after 2.2.10 (the self-update build), so it reaches the phone and tablet by itself as 2.2.11. Existing Android bar: `ui/ittai/MeniscusGeometry.kt` (task 34, codex/native `3d5b627`, `a3410cc`, `55b2f23`). The iPhone's bar was rebuilt 2026-11-08 (bead on Core Animation, one sampled spring, bead first then the screen; `ItMeniscusBar.swift`, `ItMeniscusMotion.swift`, iOS 1.3.130). **Open:** which design to follow — the iPhone's current bar, or a new mock from Tim.

## One Android app for every business (Tim, 2026-11-09: "resolve the 'mowology flavour' and ittai edition permanently. Having two deployments is wasteful.")
- Today a flavour is a separate build, not a theme: `mowology` (package `ca.mowology.crew`, mowology.ca baked in, native switches off until the feed says true), `ittai` / `tenanttest` (package `ca.mowology.crew.test`, one business's address baked in per APK, native switches on by default). Mowology's crew also still have the older 1.8.0 web-shell line.
- Wanted: one installed app; the business is found at sign-in (address chosen at run time instead of `BuildConfig.SERVER_HOST` in `config/ServerConfig.kt`); look, name inside the app and switches come from the business's own feed and settings (`AppVersionFeed` already answers per business). Mowology becomes an ordinary business on it.
- To settle in the plan: one package id (a one-time reinstall on the phone and the tablet), launcher name and icon (one for everyone), app links, the web-shell config, the test-business banner and the "never talk to production" guard, push config, moving off the debug signing key, and when the 1.8.0 line can be retired (after the native field test on mowology.ca, started 2026-11-09). iPhone: one app already, but `APIEndpoints.swift` hard-codes mowology.ca.
- **Decided (Tim, 2026-11-09):** the design is one app per platform, one database per business, sign-in sends the person to their business. An email that belongs to more than one business sees a "which business?" list after sign-in. Database changes are to run automatically for every business (today: 147 hand-run runner pages, two migration folders that have drifted, a new business copies Mowology's layout). Plan, in order: (1) one updater over every registered business with `migrations_log`, one migrations folder; (2) a state page and a check after each deploy; (3) new businesses brought up to date by the updater; (4) a small central directory (email → business → address, no client data); (5) shared sign-in that returns the business's address with a token checked against that business; (6) Android one app; (7) iPhone reads the address from sign-in (16 files name mowology.ca); (8) retire Android 1.8.0 after the native field test. Plan approval and order still open.
- **State (2026-11-11):** (1) LIVE 2026-11-09 — `SchemaUpdater`, every 5 min for every business. iPhone groundwork for (7) LIVE: `Server.swift`, 1.3.136. (4)+(5) LIVE 2026-11-11 — `https://ittai.ca/api/sign-in.php` (BusinessDirectory + PhoneSignIn, tokens carry `biz`); Mowology joins once `$ITTAI_DEFAULT_APP_URL` is in tenants.php; positive proof with test users owed. (2), (3), (6), (7), (8) not started; (6)+(7) wait for Codex's app refactor to land.

## Clock-in on the Dynamic Island / Lock Screen (Tim, 2026-11-07: "Jobber shows itself clocked in at the very top even though the app is backgrounded. I like that")
- A Live Activity while clocked in: the running timer in the Dynamic Island and on the Lock Screen (job name or "On break"), started on Clock in, ended on Clock out, updated on break start/end.
- Needs a Widget Extension target with ActivityKit (iOS 16.1+; Xcode 15.2 can build it), `NSSupportsLiveActivities` in Info.plist, and push updates (APNs live-activity token) so it stays right when the server changes the clock (auto clock-out, office edits). Android: an ongoing notification with a chronometer.
- Needs its own chat; Xcode Cloud signing for a second target (bundle id, capability) checked first.
## Penny's onboarding asks the book questions, one by one (Tim 2026-11-06)
- **Terms near the start:** right after "About you", Penny shows the terms and privacy policy and the owner accepts (records the version in `terms_versions`/acceptance — the sign-in gate, migration 1381, is off today).
- **GST:** registered? number, and how often they file. Not registered → GST rate 0, so contract billing and invoices add none (Claudia, G9–G11).
- **Year-end:** who does it — an accountant (→ the existing invite step) or "I do it myself" (Penny says plainly the terms ask for a review before filing, and offers the accountant login).
- **Payroll:** how they run it today (e.g. Wave) — Ittai doesn't, so Penny knows not to expect it.
- One question per screen on web, iPhone and Android; iPhone hard-codes the company step (`ItPennyOnboarding.swift`), Android to check — parity is part of the job.

## iPhone receipt capture takes blurred photos (Tim 2026-11-06) — being handled in another session
- The edge-detect scanner on iPhone auto-captured while the phone was moving: a motion-blurred receipt, "No text found".
  Wanted: auto-capture only when the frame is steady and sharp (or turn auto-capture off / add a manual shutter), and a
  "too blurry — retake" check before upload. Screenshot in the 2026-11-06 Claudia chat. iPhone receipts area.

## Timesheets to payroll — QuickBooks and Wave (Tim 2026-11-06) — Tim: the QuickBooks TimeActivity part "is useful" (wanted)
- **QuickBooks:** the Accounting API's `TimeActivity` (hours per employee, per customer/job) fits the connection Ittai already has.
  Hours tied to a pay type (regular/overtime) for QuickBooks Payroll need Intuit's Premium "Payroll Compensation" API, which has no
  sandbox. Unsettled: whether QuickBooks Payroll **Canada** turns TimeActivity into paycheques — ask Intuit / test on Tim's company.
- **Wave:** no payroll or hours in Wave's public API (third-party report, unconfirmed by Wave docs). Realistic path: a weekly hours
  export in whatever file Wave Payroll imports (check Wave's import format first), or Wave's own timesheet entry by hand.
- Start: the onboarding payroll answer (`onboarding_payroll`, `onboarding_payroll_app`) says which one a business needs.

## Penny warns a non-registered business nearing the $30,000 GST limit (Tim 2026-11-06)
- For a business that answered "not registered" (`ops_settings.gst_registered = 'no'`), Penny sums taxable sales (invoices) over
  each rolling four calendar quarters and warns as it nears the small-supplier limit ($30,000 in Canada) — e.g. at 80% and on
  crossing, saying it must register and charge GST from the supply that takes it over (check the exact CRA timing rule in the
  `regions` skill / with Sit Lim before wording it). Shows on Penny's card and the brief; never changes the setting itself.

## Intuit's official "Connect to QuickBooks" button (Tim 2026-11-06)
- Ours is plain text "Connect QuickBooks" (`public/crm/accounting/quickbooks.php:179`, `public/crm/onboarding/step.php:261`, and the
  phone apps). Intuit's technical requirements ask for their supplied button (text-only since 2021, refreshed artwork 2024; English and
  French, png/svg, base + hover), shown only while not connected, replaced by Disconnect once connected. Download the current pack
  from developer.intuit.com (sign in) and swap on web, iPhone and Android before the app assessment / Marketplace listing.
- Brand rules to keep: never "QuickBooks"/"QB"/"Intuit" in Ittai's name, app card or logo; Ittai's name/logo bigger than any Intuit mark
  and at the top of ittai.ca; plain factual text ("connects to QuickBooks Online") is fine; no QuickBooks logo elsewhere without approval.

## One shared QuickBooks return address for every business (2026-11-06)
- Today each business returns from Intuit to its own `https://<business>.ittai.ca/crm/accounting/quickbooks-callback.php`
  (`QboConnectionService::redirectForThisBusiness()`), and every one must be listed in the Intuit app's Redirect URIs. Fine for a
  handful; before many businesses join, use one address (e.g. `https://ittai.ca/quickbooks/callback/`) that reads the signed `state`
  to find the business and hands the code to it. Check Intuit's limit on how many redirect URIs one app may list.
- Intuit listing URLs in use: launch + connect/reconnect `https://ittai.ca/quickbooks/`, disconnect `https://ittai.ca/quickbooks/disconnected/`,
  EULA `https://ittai.ca/terms/`, privacy `https://ittai.ca/privacy/`.

## Save Intuit's `intuit_tid` with every QuickBooks error (Intuit app review, 2026-11-06)
- `QboClient` keeps the error message but not the `intuit_tid` response header Intuit support asks for. Store it with each failed
  call (qbo_links message / connection last_error) and show it in the held-item reason. Also: read the OAuth endpoints from Intuit's
  discovery document instead of the fixed URLs in `QboOAuth` (the review asked about both; answered No).

## Two-step sign-in (MFA) for owners and office staff (Intuit app review, 2026-11-06)
- Ittai sign-in is email + password (web) or PIN (crew phones), no second step. Intuit's assessment asks (answered No). Owners and
  anyone with books/QuickBooks access should get a second step (authenticator app or emailed code) before Ittai holds many
  businesses' QuickBooks data. Third-party notes say store-level security applies past 500 connections — check Intuit's current rule.

## Business keys: enforce lowercase letters, digits, dashes (security review follow-up, 2026-11-06)
- `PdfStore`/`StoredPdfPath` require `[a-z0-9-]+` business keys; `Tenant::valid()` doesn't enforce it. A key with `_` or a capital
  would make every PDF write fail. Add the check to `Tenant::valid()` (or a registry test). All current keys pass.

## Trackimo per business (security review follow-up, 2026-11-06)
- `TrackimoService` signs in with Mowology's own TRACKIMO_* constants for every business. Files are now per business (#8), but a
  second business turning tracking on would read Mowology's trucks. Before then: per-business Trackimo credentials (encrypted,
  like the QuickBooks keys) and refuse tracking where none are set.

## Found when live code came back into git (security audit fix 3, 2026-11-09)
- **LookbackService calls the model directly** (`app/Modules/Accounting/Services/LookbackService.php:977`), skipping LlmGateway's retry, kill switch and cost log. `NoDirectAnthropicCallsTest` carries a dated exception for it; route the call through `LlmGateway::send()` and remove the exception.
- **Old tests not adopted:** `EtransferNudgeServiceTest` and `InvoiceServiceTest` on the old branches are older than the live services and fail against them (nudge copy now reads the address from settings; `ensurePaymentIntent` has a lock). Both services have no current test.
- **Left server-only, for the delete list:** `/customer/invoice-v2.php`, `/crm/api/test-invoice-create.php` (`invoice-v2.php` sends no CSP). `/crm/api/salt-manual-trigger.php` turned out to be the live backend of `/crm/salt/trigger.php` (admin-only, CSRF), so it came into git as the server runs it (B3); it returns exception messages in its JSON to the admin — tidy when the salt page is next touched.
- **Test-tenant outbound gate never deployed** (B2, branch `claude/test-tenant`, now on GitHub): `app/Core/OutboundGuard.php`, `TenantIdentity.php` and the gate calls in 36 senders, crons and Stripe files. Only its `IdempotencyGuard` was live, and that came in through `claude/server-idempotency`. The rest was not adopted (not live; its scan test would fail without the wiring). Merge it on its own when a test tenant is wanted.
- **MiaLlmGateway calls the model directly** (`app/Modules/Marketing/Services/MiaLlmGateway.php`), like LookbackService; dated exception in `NoDirectAnthropicCallsTest`. Route it through `LlmGateway::send()` and remove the exception.
- **B2 branch tests older than the live code, not adopted** (each service now lacks that check): `ReceiptAiHardeningTest` (whole file: tests `ReceiptBookkeeperService::sanitize()`, which the live service does not have — the live prompt-injection hardening took another shape); `ReceiptProfileTest` ×3 (exact prompt wording; `tax_unchecked` for a province without rates — the live `ReceiptProfile` never sets it, worth a look); `MiaRecommendationWriterTest` ×2 (expected the monthly cap to be checked before the model call; live code reports the model error first — worth a look); `MiaWorkspacePageTest` ×2 (CSS token guards against a later page than the one deployed); `VisitCompletionLaborTest` ×1 (asserted the source of an older `VisitCompletionService`).
- **`claude/mia-autonomous-marketing-913456` is now the only copy of Mia's website work history** (52 commits); the 46 live files are in `feature/language`. The branch's docs (`docs/marketing/*`) came with it.


## Otto warns the owner about weather and public holidays, per business (Tim, 2026-11-09)
- Tim was not told by Otto (app or push) that heavy rain was forecast for Tue 2026-11-10 with Wed 2026-11-11 a public holiday, so Tuesday's jobs had to move to Thursday. "Otto should be the one telling me."
- Wanted: Otto looks a few days ahead and tells the owner on his card, in the brief and by push when a scheduled day has weather over the business's threshold or is a public holiday in its region, and proposes the move (skipping holidays and non-working days); the owner confirms.
- Per business: "Not all Ittai tenants may want this service (maybe they work indoors)" — one onboarding question plus Otto's settings; location from the business (today `weather_guard` uses Vancouver and is left out of the per-business crons); holidays from the region rules.
- Needs its own chat and a plan first. Brief saved 2026-11-09 (carousel chat); Part 1 (why nothing was said) traced there.

## Android receipt camera: wait for steady, light on (Tim 2026-11-09)
iPhone 1.3.133 won't shoot a receipt until the phone, the receipt and the focus are steady, and keeps the light on
(`ReceiptCameraView`, `ReceiptSteadyGate`). Android still shoots whenever tapped. Wait until the iPhone's steadiness
numbers are tuned on real receipts, then copy them. **Shared:** the rule and the numbers. **Private:** nothing.

## Add Job: last-charged price on Android and web (Tim 2026-11-09)
iPhone 1.3.135 offers "Last charged $X" under the price box (`FieldJobService::lastPrice`, `?mode=last_price`). The server
side is shared; Android and the web overlay (`public/crm/js/field-job.js`) still need the button. **Shared:** the matching
rule. **Private:** each business's own prices.

## Getting paid without cards: what is left (Tim 2026-11-09)
- A pasted payment link: moved up to "How a business starts and gets paid" at the top of this file (2026-11-10).
- Intuit's official Connect button still needs the artwork pack from Tim's developer sign-in (see above).
- The pay link has only been seen with online payment off (the test company has no QuickBooks Payments). Prove the real page on a live QuickBooks once Production keys arrive.


## iPhone photo links that expire while the screen is open (2026-11-10)
- Penny's card now re-issues its 15-minute photo links (1.3.137). The Receipts tab, a receipt's detail screen and the full-screen pager hold the same kind of link and do not. Answered duplicate cards keep their old links too. No 403 from those yet; check the access log before building anything.

- **Yui decision carousel (Tim, 2026-11-10):** like Penny's expenses carousel: one decision at a time, "Who is this?", statement requests and unanswered client replies as cards. Web and iPhone. Plan to bring to Tim once the statement job is live.

## iOS meniscus bar: Codex audit 2026-11-11 (read-only; refactor is behaviour-preserving, these stay here)
Audit by Codex (`scripts/codex-ios-build.sh audit`), judged by Claude against `Architecture/iOS-Swift-Standards-Checklist.md` in the vault. The refactor takes only what changes no behaviour (tests, tokens, slot identity, force unwrap, main-actor, smoothness tool). **Deferred, each needs Tim's call or a device check:**
- **Bar labels are fixed 11 pt, scaled down to 8.8 pt** (`ItMeniscusBar.swift:184-187`); below the 12 pt token minimum and they do not follow Dynamic Type. Large Content Viewer is there (the system tab bar's own answer), so this is a design decision: scaled caption with an accessibility-size layout, or keep.
- **Add dial cannot scroll** in landscape / Split View / accessibility sizes (`AddDial.swift`, about 328 pt of rows).
- **Keyboard:** the bar vanishes on show/hide booleans, not the keyboard's frame, duration and curve (`MainTabView.swift:204`); already in the "bar leaves with the keyboard's curve" backlog item.
- **Tenant colour contrast** is trusted, not enforced, for the 11 pt selected label and the bead glyph; enforce in token generation, add Increase Contrast treatment.
- **Haptics** only on Schedule reselect; decide the rule on a device.
- **RTL:** slot geometry assumes physical-left for index 0; the app ships `en` only today, so a future item (logical-to-physical slot mapping is in the refactor as a pure, tested function).
- **Frame-rate range** requests 80 to 120 Hz minimum on 60 Hz devices (`ItMeniscusMotion.swift:285`): harmless, verify on both display classes.
- **Human checks still Tim's:** spring feel at 60/120 Hz, whether the one-turn-later screen switch feels immediate under load, the 0.25-slot reselect threshold, VoiceOver order, Large Content Viewer, Full Keyboard Access, Display Zoom, landscape/iPad reach of the Add dial.
- **Refactor round 1 DONE 2026-11-11 (committed locally, not pushed, no TestFlight):** Codex wrote it (`codex-ios-build.sh`), Claude reviewed. Identity vs slot mapping (`slotIndex(forID:in:)`), RTL slot mapping (`physicalSlotIndex`), Kaname force unwrap removed, drawn fallback when a system symbol is missing, geometry tests for 3 to 6 tabs and spring/threshold edges. **Proved against the simulator:** the four demo screens (admin, add, crew, receipts) are pixel-identical to the pre-refactor build outside the status-bar clock; the stall demo's longest freeze is 16 ms in both. **Caught in review (Codex would have shipped them):** it swapped vector `Image(systemName:)` for a rasterised `UIImage` (icon edges moved), and it rewrote `bar-smoothness.py` to read the nominal frame rate, which misreads the simulator's variable-rate recordings ("STALLED" on a smooth video): reverted. **Left for later:** a frame-rate-aware smoothness tool (must be proven on real `simctl` recordings, which drop frames), `@MainActor` on the motion types (Codex could not verify call sites without the project), tokens for the bar's numbers (next step with the design spec).
- **Meniscus design spec + tokens DONE 2026-11-11 (committed locally, not pushed):** `SPEC-v1.2.md` section 14; `tokens.json` → `meniscus` (23 numbers) generated into `ItMeniscusToken`; iPhone geometry, bar and motion read the tokens (same numbers; simulator screens pixel-identical once the Add dial has settled, stall demo longest freeze 16 ms); `MeniscusTokensTest` fails if iPhone re-hardcodes a number or Android's `MeniscusGeometry.kt` drifts (equal today). **Next:** Android audit and refactor (Codex via `codex-build.sh`, `codex/native`), moving Android to generated Kotlin tokens (`ittai-kotlin-tokens.mjs` lives in the Android repo), confirming each behaviour in section 14 or listing the gap. Not tokenised yet: the Add dial's own numbers, the label minimum scale, the Reduce Motion dissolve, the Add roll turns per slot (not verified on Android).
- **Bar lab on the iPhone BUILT 2026-11-11 (Tim: "test enhancements of the meniscus bar on the iPhone"; all five, off by default):** Account → Appearance → "Bar lab (testing)": haptic tick on tab change; tap the selected Search / Account tab = back to top (Search also puts the cursor in the field; Receipts, Schedule, Kaname keep their own reselect); bar follows the keyboard's frame and curve; labels follow Dynamic Type (capped at accessibility 1, bar grows to fit); Add dial scrolls when the screen is too short (a plain column when it fits). Keys `ittai.bar.*` (`ItBarLab.swift`); DEBUG launch argument `-mwBarLab a,b,c`. Codex wrote it; Claude fixed three defects Codex's tests missed (iOS 18-only `.searchFocused`, a pop-to-root that could not work, a dial that floated mid-screen when scrolling was on). **Proved:** all off = pixel-identical to the pre-bar-lab build except a 1-level shadow rounding in the dial column; labels on at default size = identical; dial on = identical when it fits; larger text screenshots look right. **Not provable here:** the haptic and keyboard-curve feel, landscape dial scrolling (the simulator would not rotate). **2026-11-11 Tim tried it: "haptic on the navbar was nice" (verdict on the other four still open; adopting haptics = on by default, spec section 14, Android haptic parity).** **Tim decides after trying it:** which stay, which go; if any is adopted it moves to the spec (section 14) and the Android side.
- **Schedule day headers: holidays, weather, stats on the calendar itself (2026-11-11, from the Otto flow-line chat; Tim chose "on the calendar itself", named no stats):** plan with Tim before coding; data that exists and a suggested shape are in the handoff note `~/Library/Application Support/Claude/side-session-notes/local_5117bf0f-046f-4f9a-a57f-585db1715650/schedule-day-headers-handoff.md`. Not started; belongs in its own chat.
- **Kaname screen: one decision at a time (Tim, 2026-11-11):** Kaname does not need to show everything that needs doing, only the single most important decision, always actionable. The flow line that offers decisions needing unifying holds about 6 items, shown one at a time. Not started; design with Tim in its own chat (the flow-line chats own the flow line; Charlie/Kaname brief ranking is in the `charlie-chief-of-staff` skill).

## Otto: a fixed-commitment day (Tim, 2026-11-11, from the Schedule page)
Tim: "can Otto figure out there's an important Thursday job that means the crew HAVE to be at a location for a large delivery?" Today Otto knows delivery only as an order-by date (`MaterialDeliveryService`, 21-day look-ahead); nothing marks a day or visit as "crew must be on site", so the overbooked and weather cards treat it like any other stop. Idea: a "fixed" flag on a visit (set from a placed delivery, a client appointment or by hand), shown on the calendar, and Otto then (a) never offers to move it for weather without saying why, (b) checks the crew's other stops that day against it, (c) warns when a crew is double-booked across the fixed time. Needs a plan (data source: delivery orders vs hand flag vs both) before code. Belongs to the Otto head, schedule area.

## Otto: material ordered but the job was never placed (Tim, 2026-11-11)
Tim ordered mulch (through the CRM) for a job with the soil days ago; the mulch-install visit was not on the schedule and nobody alerted him. Cause found in code: `MaterialDeliveryService::briefItems()` only looks at visits that are already placed (`jv.status='scheduled' AND jv.stop_id IS NOT NULL`, next 21 days) and tells him to order by a date. It never records that the order was made, and an approved job with no visit at all gives it nothing to start from. So the two halves (order made / job placed) are never compared. Plan to write: an "ordered, nothing scheduled" Otto item (priority 2) keyed on the order record, plus a mark on the delivery item once ordered. Open: what record the CRM keeps when the order is made.

- **Bar lab on the iPhone BUILT 2026-11-11 (Tim: "test enhancements of the meniscus bar on the iPhone"; all five, off by default):** Account → Appearance → "Bar lab (testing)": haptic tick on tab change; tap the selected Search / Account tab = back to top (Search also puts the cursor in the field; Receipts, Schedule, Kaname keep their own reselect); bar follows the keyboard's frame and curve; labels follow Dynamic Type (capped at accessibility 1, bar grows to fit); Add dial scrolls when the screen is too short (a plain column when it fits). Keys `ittai.bar.*` (`ItBarLab.swift`); DEBUG launch argument `-mwBarLab a,b,c`. Codex wrote it; Claude fixed three defects Codex's tests missed (iOS 18-only `.searchFocused`, a pop-to-root that could not work, a dial that floated mid-screen when scrolling was on). **Proved:** all off = pixel-identical to the pre-bar-lab build except a 1-level shadow rounding in the dial column; labels on at default size = identical; dial on = identical when it fits; larger text screenshots look right. **Not provable here:** the haptic and keyboard-curve feel, landscape dial scrolling (the simulator would not rotate). **Tim decides after trying it:** which stay, which go; if any is adopted it moves to the spec (section 14) and the Android side.
- **Crash guards for iPhone + Android (Tim asked 2026-11-12):** (1) in-app main-thread hang watchdog on both platforms (iOS ping every 250 ms, Android ANR/ApplicationExitInfo) logging stalls over 2 s with the last nav breadcrumbs; (2) crash-loop breaker: two watchdog kills within N launches after an update turns experimental switches off, plus remote feature switches; (3) UI smoke test that visits every tab and the Add dial and fails on a RenderRate alarm or hang (XCUITest on iOS: no UI test target exists yet; instrumented test on Android); (4) optional symbolicating crash service (Crashlytics/Sentry), Tim decides on privacy. Not started.
- **Search results: tapping a person row (or an email/text row) does nothing (Tim, 2026-11-12, iPhone TestFlight):** typed "emma" in Search; the PEOPLE rows (Emma Murray, Deepa Dhillon, …) and the EMAILS & TEXTS row show a chevron but tapping opens nothing. Find which row views lack a NavigationLink/destination, check Android parity. Not started; belongs in its own chat (Search), not the onboarding one.

- **Schedule: unfinished visits roll over (Tim, 2026-11-12, after a day where only 2 of the day's jobs got done):** at clock-out / end of day, list "Unfinished today" and have Otto propose a new slot per visit (route cluster, weather, bylaw hours, crew, recurring cadence); Tim approves with one tap, all or one by one. Never move silently: customers may already have been told the date, so offer the customer a heads-up; some jobs (fixed-date strata, snow runs) must not move; moving one visit must not shift the whole recurring series. Reverse case later: finished early, offer to pull a nearby job forward. The new List view's `needs_attention` flag (`ScheduleListService`) is the hook. Same session: calendar cards get crushed when many jobs overlap (web week grid and iPhone calendar) — widen or scroll, or a name-only mode past ~4 overlaps; web gets Route and Map views like the iPhone's four.


## 2026-11-13 — Offline hardening as a selling point (Tim: "it's a feature")
Copy + proof table: `docs/plans/ittai-offline-selling-point.md`. Publish only after the airplane-mode run on iPhone and Android and a check of how long a phone stays signed in offline; true limits listed there (office side online-only, schedule is today + tomorrow).

- **Plan page: show Total Revenue in red until it is paid (Tim, 2026-11-12, looking at PLN-2026-0145: visit invoiced $1,125 but Total Revenue reads $0.00):** colour the revenue figure red (or "invoiced, unpaid" amber/red with the amount) until the invoice is paid, so invoiced-not-paid work is visible instead of reading as nothing earned, and job costing (margin, labour %, risk score) can run on invoiced revenue before payment lands. Open: does the Risk Analysis "Revenue $1,125" use invoiced or paid? (it showed $1,125 while the tile showed $0.00, so the two already disagree). Not started.

- **Otto flowline: after a job, ask for what the plan page is missing (Tim, 2026-11-12, PLN-2026-0145):** once a visit is completed, the flowline should ask for anything relevant to bring the plan page up to date, e.g. the receipt for the mulch/bulbs/soil bought, the job photos Tim took, the invoice, a payment. Each ask resolves itself when the thing arrives (receipt filed to the job, photos on the visit). Not started; Otto flowline files are being edited by other sessions, so build after they land.

- **Plan time estimate from the quote's yardage (Tim, 2026-11-12, PLN-2026-0145):** plans made from a quote default to `estimated_duration_minutes` 60 and `default_crew_size` 1 whatever the work, so a 4-yard mulch + 1-yard soil job reads as 128% over on the risk page. Tim's rule: about 1 hour of work per yard (mulch and soil). The system's own `mulch_spread_min_per_yard` setting is 45 person-minutes ("default setting, not measured"), not Tim's 60. Proposal: when a plan is made from a quote, set the estimate from the yard quantities on the approved lines x minutes per yard, divided by the crew, and take the crew size from who is assigned; reconcile Tim's 60 with the 45 setting (set it to 60 or measure it from timed visits, as VisitDurationService does for recurring plans). Not started.
  - **Sam must know (Tim, 2026-11-12):** the 1 hour per yard rule belongs to Sam's quoting, not only the plan page. `MulchPricingService` (Sam's mulch price) reads `mulch_spread_min_per_yard`, currently 45 on production, so every mulch quote prices labour at 45 min a yard against Tim's 60 (about a third less labour). Raising it to 60 changes mulch quote prices, so it needs Tim's yes; and Sam should learn the rule for soil too (1 yard of soil is also about an hour), which the mulch setting does not cover.
  - **Otto must know too (Tim, 2026-11-12):** the plan length is what Otto's day capacity reads (`StopRescheduleService::capacityWarning`, the schedule's job minutes, `VisitDurationService` which only learns recurring plans). A one-time 5-yard job sitting at 60 minutes makes a day look lighter than it is, and nothing corrects it because one-time plans are never timed into a proposal. Otto should size a quote-made plan from its yards (same rule as Sam) and, after the visit, compare the real on-site time with the rule and offer to adjust the minutes-per-yard setting.
  - **Correction (Tim, 2026-11-12):** 45 minutes is fine for spreading one yard of mulch or soil, so `mulch_spread_min_per_yard` stays at 45 and nothing changes in Sam's mulch quote prices. The "1 hour per yard" Tim first gave is the whole-job figure (it includes more than spreading). The open piece is a time rule for bulbs (and soil as its own line), plus sizing quote-made plans from their lines, for Sam and Otto.

- **Penny bank-match card: the "1/3" step counter needs refining (Tim, 2026-11-14, iPhone Penny spine screenshot).** Today the deposit-match card shows a big "1/3" fraction in the spine and the invoice number (INV-2026-0485) to its right, above the card. Wanted: the **invoice number on the left**; the **three possible matches on the right, one beneath the other**; the match/link Penny is not suggesting **faded**, the one in focus in **indigo**. The three are not the dominant information, so the list stays compact and **the whole decision (Record / Not now) stays in the viewport**. Applies to the iPhone first (`Features/Team/PennyCardView.swift`, `PennyChequeCard.swift`, spine in `HeadSpine.swift`); the same card on Android (`office/PennyScreens.kt`) and web follows. Not built. Related: the Wrong button and the "What Penny knows" ladder entries above.
- **Spine line does not meet the icons (Tim, 2026-11-14, with the Penny screenshot).** On the iPhone head spine the centred line stops short of, or runs past, the node circles and the 1/3 / triangle nodes, so the line and the icons do not join. One fix in the shared line (`SpineLine` / `SpineMetrics` in `Features/Team/HeadSpine.swift`; Android `ItCentreSpine`) so every node sits ON the line with no gap, checked on the Penny card, Missing receipts and onboarding. Part of the Penny-card job.
- **Receipt review sheet: Current vs Penny's suggestion two-column comparison (Tim, 2026-11-14, three iPhone screenshots).** Plan and the server dependency (apply must be a draft, never approve, original recoverable) in `docs/plans/2026-11-14-receipt-review-comparison.md`. Not built.
- **Receipts must stay correctable after they reach the ledger (Tim, 2026-11-14: "receipts shouldn't be locked once they've entered the ledger, users make errors").** Two separate locks today: (1) `ExpenseGate` refuses any money, line, split or delete change once an expense is `forwarded` / `forwarded_to_accounting = 1` ("sent to accounting and can no longer be edited"); (2) the period lock (`accounting_periods.status = 'locked'`, FY2025 filed): `LedgerService` refuses manual posts into a locked month, sends automatic ones to the current month as "Late entry", and `ExpenseGate::closedYearProblem` blocks receipts dated in a filed year. Direction: never edit history, correct forward. An approved receipt in an open month already edits and re-posts (`ExpenseGate::BOOKS`); a forwarded receipt or one in a locked month gets a "Correct" path that books reversal + corrected entry in the current period with a required reason, keeps the original values, and lists the correction for the accountant. GST on a filed return is corrected in the period of the correction, wording to be confirmed with the accountant (Sit Lim) and the `regions` skill. Plan not yet written; ask Tim first what "sent to accounting" means for his flow.
- **Spine: "How this works" becomes an info icon node, and the spine is never broken on a head's decision page (Tim, 2026-11-14, Penny screenshot).** Today "How this works ⌄" is a plain text row below the "Waiting now" node, and the "1 deposit matched…" / "Look-back…" rows sit outside the spine too, so the centred line stops after "Waiting now" and starts again at the bank node. Wanted: (0) the icon sits **directly below the head**, first node on the line, before "Waiting now" (Tim, 2026-11-14), in the same place on every head; (1) an instantly recognisable information icon (the circled "i"; not the lightbulb, which "What Penny knows" already uses) as a spine node; (2) its text sits inside a card hanging from the node, wrapped by the line exactly like the onboarding card (circle on the card's top edge, line in and out); (3) once read (opened, then scrolled out of view or closed) it collapses to just its icon node, tappable to reopen, remembered per head; (4) rule: on every head's decision page the line runs unbroken from the head to the last node, so the rows between nodes (matched-deposit summary, Look-back) become nodes or sit inside a card on a node. One shared component (`HeadSpine.swift`, Android `ItCentreSpine`), not a copy per head. Belongs with the Penny card job (1/3 refinement, line meeting the icons). Not built.
- **Kaname row names a different item from the one Penny's spine opens on (Tim, 2026-11-14).** Row: "LAWNBOY to review" (first receipt); spine: deposit match first. One shared "next decision" order for the row, the count and the spine; materials purchases (usually for a job) first. See item 0 in `docs/plans/2026-11-14-penny-codex-plan.md`.
- **Supplier line items as a lookup, kept on the phone (Tim, 2026-11-14, iPhone "Add missed item" dialog: free text "Bark mulch" + "Line total").** For a receipt whose vendor is known (e.g. LAWNBOY), "Add missed item" and renaming a line offer that vendor's usual items to pick from (tap fills name, SKU and the last price); typing a new item still works and teaches the catalogue. Server already has the memory: `vendor_product_skus` (per-vendor SKU → product, `item_name`, `times_seen`, migration 1115), `vendor_products` (505), `catalog_aliases` (shared learned links), `ReceiptCatalogService` (auto-match; the catalogue only grows on a person's "Add to catalogue", because raw OCR names are noisy). Lookup list = items a person confirmed or linked for that vendor, most used first, not raw OCR text. Local copy: the iPhone already persists small stores (Core/Offline, Core/Location); a per-vendor list of a few hundred rows is tens of KB, fetched in the background for vendors used in the last 90 days with a delta by `updated_at`, so it works offline in the field. Android: same, in its own store. Needs a small server endpoint (vendor id → confirmed items + last price + updated_at); to check whether `expense-lookup.php` / `ExpenseLookupService` already returns it. Not built.

## Saved-receipt review sheet: photo on top, plain two-column table (Tim, 2026-11-14)
"The table should be simple, what was read on the left, Penny read on the right. Reasons don't need to be given, she's either right or wrong. The receipt is meant to be seeable at the top full width, a user should be able to drag and zoom straight away."
- iPhone: Codex job `receipt-sheet` (task `codex-receipt-sheet-task.md`): pinned zoomable photo (ReceiptZoomView) at the top, `Read | Penny` table, no reasons/summary/disclosures, `Keep` / `Use Penny's` buttons.
- Android twin (same job, not a follow-up): same layout on the native receipt review once the iPhone version is seen on screen.

## Vendor commons: AAA architecture slices still to build (Codex review 2026-11-14)
Full text: side-session-notes/local_a4a02384…/kb-commons-aaa-architecture-codex-2026-11-14.md. Done: GST-only create-and-link with trust gates, junk gate on new commons entities. Open, in order:
1. `vendor_kb_links` (automatic/confirmed/rejected) + owner unlink/reject; 2. conflict-aware resolve returning candidates (GST vs phone disagreement = conflict); 3. contextual multi-value category/tax facts (fuel vs store), stop reading `[0]`, `GST INCLUDED` is layout not `gst_exempt`; 4. layout variants read in SHADOW mode with arithmetic validation, then guarded apply (only empty fields); 5. SKU suggestions only; 6. promotion hardening (layout/sku/kind need 2 tenants; per-fact curation; demotion; confirmations idempotent); 7. cache TTLs (0.75 s hub timeout, negative cache 1-4 h, stale-if-error), contribution outbox, signed requests; 8. shared-knowledge panel for the owner. Known and left: check-then-insert duplicate race in the three vendor auto-creation paths; fuzzy gate may match a commons name to an unrelated local vendor.

## Visit screen: trucks get a truck icon (Tim, 2026-11-18)
The Crew list on the visit screen shows a person icon for every name, including the truck login (e.g. "DODGE RAM"). The schedule day API (`app/Modules/Schedule/Api/day.php`, `crew_names`) sends names only; `users.device_type = 'truck'` exists server-side (used by `crew-trails.php`). Needs: `crew_kinds` (or objects) from day.php + the crew-assign response, a field on `Stop`/`CrewAssignment`, then `truck.box.fill` vs `person.circle.fill` in `VisitDetailView.crewSection` (and the crew-assign sheet rows, StopCardView initials). Do not guess by name.

## iOS: clocked-in Live Activity (Dynamic Island + Lock Screen) — Tim, 2026-11-18
Jobber shows a green logo and a running timer in the Dynamic Island whenever you are clocked in, even with the app backgrounded. We have none (no ActivityKit anywhere in `ios/`). Needs: a widget-extension target (new bundle id, provisioning and the Xcode Cloud cert cap, see `project_ios_testflight_cert_limit`), `NSSupportsLiveActivities`, start on clock-in and end on clock-out (and on break: swap to a paused state), `Text(timerInterval:)` so the clock ticks without waking the app, and an end when the server says the shift is over. Must use the Ittai tokens and the clocked-in dot. Own chat: it touches the project file and signing.

## Photos filed against the wrong property: detect + one-tap move with undo (Tim, 2026-11-19)
Measured read-only on prod: 31 of 618 GPS-tagged visit photos (60 days) sit >500 m from their property; 19 are real (EXIF, inside another property's arrival border), 12 are the pre-2026-11-02 stale-browser-fix noise. Nothing in the CRM compares a photo to its property or can re-file one. Plan, numbers and open questions: side-session note `wrong-property-photos-plan.md`. Side find: `photo-queue.js` posts `gps_accuracy` but `visit-photo-upload.php` reads `gps_accuracy_m`.

## Schedule "Filters" don't filter on the Samsung tablet (Tim, 2026-11-19; corrected 2026-11-20)
Screenshot from Nigel's tablet (native Crew app, schedule-plus view, Thu Nov 19 = today): Filters badge shows 1 and the chip "Salt Application" is active, yet the list still shows 14-day / 7-day Lawn Cut visits. This is the NATIVE schedule (week strip, Filters chip, Search/Kaname/Receipts bar), not `public/crm/jobs/schedule.php`. Code: `day/SchedulePlusViewModel.kt` + `day/SchedulePlusLogic.kt` in `~/Projects/mowology-android-codex` (branch `codex/native`). Lead: `refilter()` reloads the week and other days itself but its comment says "Today reloads through DayViewModel (the caller)" — check that today's list actually receives the job-type filter (`SchedulePlusLogic.dayPath` / `filterQuery`), and whether a cached today feed (`ScheduleCacheLogic`, `SchedulePlusStore`) ignores `filtersKey`. Reproduce on today's date first, then on another day.

## Android permission guidance: what is still open after the 2026-11-19 web fix
Native Compose day screens (`day/`, switch `native_day`) show no permission or quiet-tracker guidance at all; `last_fix_time` in `MwTrackingService` is never cleared on clock-in (web works around it with `mw_track_seen_since`); a deep link straight to Samsung's "Never sleeping apps" screen needs a plugin method and an APK. Check Nigel's `device_tracking_health` and fix count after his next shift.

## Driver declaration asks for a "Vehicle ID" number — the native app drops the truck (Tim, 2026-11-20)
Root cause (checked on prod 2026-11-20): the vehicle list is NOT empty. The server offers the one truck as the string `RAM3500-PF8865` (125 trip reports, 37 declarations use it), but `trip/TripReportLogic.kt` `vehicles()` reads `id` with `nullableInt` (`optInt` of a non-numeric string is 0 → null), throws the truck away, and `TripReportScreen` falls back to a numeric "Vehicle ID" box that refuses to send blank ("Choose a vehicle", l.246). Not a data problem. Workaround that records the RIGHT truck today: `trip-report.php` `pickVehicle()` returns the only offered vehicle when the sent id is not in the list, so typing any number (e.g. 1) saves RAM3500-PF8865. Fix: vehicle ids are strings end to end in the native app (`TripVehicle.id`, `TripDraft.vehicleId`, the JSON put/parse l.268/287/329/350, draft keys l.189/193), accept the old Int in saved drafts, and skip the question when exactly one vehicle is offered. Needs a new APK; ship with the tracking-guidance build (2.2.18).

## Otto draws the arrival border when a client address is added (Tim, 2026-11-20)
When a new client address is saved, show Otto at work on screen: he asks for the arrival border coordinates, then the border is drawn on a map in front of the user. Tim: "this visual confirmation is very powerful". The border logic already exists (`OttoAutoPlaceService`, `PropertyBorderRules`, `GeofenceModel`; pins and lot borders live 2026-11-03), so this is a presentation job: a short live sequence (finding the lot, fetching the coordinates, tracing the border, "looks right?" confirm or adjust) on the add-address screen, web first. Open questions: what Otto shows when no lot border is found (fall back to a circle around the pin and say so), whether the same moment is built on iPhone and Android (design decisions reach native Android too), and keeping the sequence short so it never slows adding an address. Needs its own plan; deliberately not part of the net-version simplify/speed work.

**Update 2026-11-20 — built native, live on the server:** iPhone `OttoBorderSheet` + Android equivalent (commit 5ab2588 on `codex/native`, APK build started) draw after a client is saved; Looks right = `border_source 'kept'`; an unapproved border still counts for arrival (failsafe). Still open: web add-client page gets the same card (same endpoint); auto-approve borders per area once most proposals are accepted; native ArrivalMonitor takes one point, not the polygon; Android map is a plain canvas (no satellite tiles); test on `testcompany` with a normal lot and a City-Hall-sized one ("too_big").

## Native Trip report is buried under the Kaname screen (Tim, 2026-11-20)
Nigel had to open the Trip report from the Kaname tab (More-type page, `day/DayScreens.kt` `secondaryTools` → `morePage = "Trip"`) to do his pre-trip and repeat declarations. Only the first "Are you driving today?" prompt is automatic (`DriverDeclarationLogic.shouldPrompt`, once per shift, native clock-in only); after "Yes" nothing leads to the pre-trip. 2026-11-20 data: declarations at 07:48 (gate), 08:03, 08:21, 10:46 and a pre-trip at 08:24, all the same truck — he pressed Queue report several times because 2.2.17 gave no feedback (fixed in 2.2.18). Idea: after a "Yes", go straight to the pre-trip; keep a "Trip report" entry on the Today screen while driving and no pre-trip is done; post-trip at clock-out already gates (`needsPostTripReport`).

- **Premium smooth transitions in the sidebar (Tim, 2026-11-20):** moving between menu items and between heads jumps (card swap, accordion, live line). Make it smooth: card glides to the new head, line redraws without a snap, accordion eases. Both menus (heads and first-week short menu).

- **Skeletons, motion and halo blooms for data and graphs (Tim, 2026-11-23):** use skeleton placeholders and animation where data and graphs load, so the visuals feel stronger. Ideas he named: circular halo blooms (a soft ring that blooms out from a figure or status when it arrives or changes). Start from the existing `mw-skeleton.css` (check `COMPONENTS.md` first) and the Ittai motion rules in `docs/design/ittai-v1.2`; respect `prefers-reduced-motion`; no new hex values. First candidates: dashboard figures, the clients and quotes figure strips, charts on reports. Same job on iPhone and Android (design decisions reach native too).

## Measure → materials → quote line (Tim's AreaMap screenshots, 2026-11-23)
Measure a shape once, get what to order (mulch yd³/bags, gravel tons, fertilizer bags by N per 1,000 ft², seed, lime, sod, fence), add it to the quote with one tap, and show the measured shape on the quote PDF. Rates per product are **private** to a tenant; the maths and the one-screen phone UI are **shared**. Full plan and audit: `docs/plans/2026-11-23-measure-to-materials.md`. AreaMap's US county property-line overlay has no BC source, so it is skipped.

## Invoice insight panels on iPhone and Android (Tim, 2026-11-24)
Web Invoices page now has four insight panels (predicted cash, who holds your money, money in vs last year, days to get paid; `InvoiceInsightsService`). Same panels owed on native iPhone and Android. Also possible: cache `CashFlowForecastService::forecast()` for the page (adds ~300 ms), and the slowest-payer call-out dropped from this round.

## Image gate: every image the CRM takes in is resized and weighed (Tim, 2026-11-25)
Trigger: the portfolio page served two 6 MB phone photos (media #501/#502, no web copy, no uuid) and a 4 MB gallery upload; Guardian measured 17 MB. Fixing one pair does not stop the next. Plan awaiting approval in chat: one `ImageGate` service every upload path calls (resize to web widths, recompress, name by media id when uuid is empty, record variants), a publish-time check (page weight, alt text, dimensions, format, SEO basics) and a nightly sweep of existing media. 852 `media_assets` rows have an empty uuid, so files named `{uuid}_{w}w.jpg` collide.

## Driver: manager-PIN lockout and trip-sequence races (found by Codex review, 2026-11-25)
Both existed before the driver rework and are not new. (1) `PreTripBypassService::attempt` checks the lockout, verifies the PIN, then records a failure, so many parallel guesses can all pass the check before any is counted; the throttle is also keyed per user while the PIN is one global value, so guesses can be spread over several driver accounts. Fix: record the attempt first and key the lockout per IP as well. (2) `TripReportService::savePreTrip` and `bypassPreTrip` read `MAX(trip_sequence)+1` then insert; two simultaneous inserts can collide on the unique key and return a 500. Fix: retry once on a duplicate-key error.

- **Unsubscribe page is down on production (found 2026-11-25).** `public/unsubscribe.php` returns a blank 500: PHP fatal "Undefined constant APP_ROOT" at line 33, because the bootstrap loop cannot find `app/Core/paths.php` from `/home/mowology/public_html`. Not caused by the M1/M2 change (the fault is in the first 33 lines; the edit was a CSS line near line 194). It is the CASL unsubscribe link, so check that mail links to it. Needs its own plan.

- **Idea (Tim, 2026-11-26): kanso analog clock for the time clock.** Minimal thin-armed analog face with a digital readout (reel screenshot). Not a replacement for the digital time or the clocked-in state. Possible use: a shift ring/arc for elapsed time on the Time tab, or an opening moment. Needs AAA contrast and an outdoor-glare check first: hairline arms and grey ticks on dark do not pass at phone size. Decide after the parity programme.

- **Android driver clock-out: "server is the authority on an open trip" (found 2026-11-26, not built).** Codex wrote this unasked inside the Add task build (reverted in `f444143` on `codex/native`; the code is still in `08b9d29`). Idea: when the server answers clock-out with the post-trip route marker (manager PIN waiver, or a 409), remember an open trip so the gate asks for the post-trip report even if the phone has no pre-trip row; clear it on clock-out and on the next clock-in. Needs its own plan, the trip-sequence rules (`TripReportLogic`) read first, and tests, because it changes a driver compliance gate.

- **Android offline queue: one bad save blocks the rest (found 2026-11-26) — FIXED 2026-11-26.** Server: `FieldJobService::tooLong` refuses text over its column with a 422 naming the field (live). Android (`codex/native` b4393a7, f83217d) and iPhone (`CreateOutbox`): server faults (5xx) are counted per save; after 5 over an hour it moves to "needs attention" with the real error and the saves behind it are not held up; lost-signal tries are not counted. Unit-tested only; not run against a real 500 on a phone (the local test site serves another checkout). Original note: `FieldCreateOutboxWorker` returns retry on any 5xx and stops at that row, so a save the server can never accept (for example a postal code longer than the 10-character column, which `field-job` answers with a 500 instead of a 422) is retried forever and holds up every save behind it. Fix in two parts: server validates lengths and answers 422 with a message; app moves a row to "needs attention" after repeated 5xx and carries on. iPhone `CreateOutbox` should be checked for the same. Needs its own plan.


## Proof-backed brand and SOP system: claims the business's own data can prove (Tim, 2026-11-26) — idea, not planned
Trigger: a long Mowology session ran Pip Decks brand cards and the Laws of UX over the whole business (positioning, site copy, SOPs, uniforms, signs). It worked, but only because a person re-read rival pages, checked every claim against the live site and code, and kept a workbook. Ittai could do the part nobody else can: check claims against the tenant's OWN records.
- **Claims ledger.** Every public claim ("a photo report after every visit", "same crew each visit", "reply within one business day") is stored with the metric that proves it (share of visits with a report, share with the same crew, median reply time). Page copy and quotes are flagged when the metric fails. Mowology already hit this: the site says "100% of visits photo-reported" and nobody could say if it was true.
- **SOPs from promises.** Each promise becomes a short checklist in the crew app that leaves the proof as a by-product (photo set, arrival notice, last-visit card), with drift alerts when it is skipped. Works offline.
- **Touchpoint map per tenant.** Every touchpoint (uniform, truck, quote, message, report) matched to the promise it carries, its SOP and its status. First version: `Mowology-CRM/Touchpoint-SOP-Map.md` in the vault.
- **Outsider tests.** Several brand cards need real people (what do you think we do? what would you expect?). Ittai could send a plain two-question note to a tenant's clients and collect answers. Email only; SMS rules apply (160 characters, no links).
- **Shared vs private (standing rule).** Shared: the questions, the claim-checking, the SOP shapes. Private: each tenant's facts, rivals, clients and decisions. Never write one tenant's story into another's.
- **Hard constraint: content licences.** Do NOT ship Pip Decks card text or notes (copyrighted; the Archetypes deck forbids AI use outright) or Laws of UX text (CC BY-NC-ND, non-commercial, no derivatives). Ittai needs its own original questions and rules, or a licence or partnership (ask Pip Decks, ask Jon Yablonski).
- **Open unknowns.** Can the CRM compute the proof metrics today (reports per visit, arrival times, crew per visit)? Which head owns it (Mia brand, Otto operations, Sam quotes)? Do tenants want it (Claudia first)? Settle cheaply: one read-only production query for visits versus reports; ask Claudia; email Pip Decks.
- **Cheapest first step.** Run the claims ledger for Mowology only (a table plus a nightly check), before any tenant feature.
- **Direction (Tim, 2026-11-26): it should inform the design of the CRM, the copy, and the practices a business adopts.** So build it as a single foundation, "the Ittai principles", written once in Ittai's own words (no Pip Decks or Laws of UX wording), that three things read: (1) design review of every crew and client screen, (2) copy and claims (the claims ledger, voice rules), (3) the SOP templates tenants adopt. Ittai then follows the same principles itself. First deliverables, cheapest first: principles v0 (about ten, each with what it means in design, copy and practice, and how it is checked); the review gate (Codex and `/ux-review` read the principles); the Mowology claims ledger; SOP templates in the crew app.
- **Heads can use it (Tim asked 2026-11-26).** Three ways, weakest to strongest: (1) short rules added to a head's prompt (Yui reply drafts, Mia copy, Sam follow-ups, Charlie's briefing voice); (2) a deterministic rules module in the style of `AdaRules` ("rules, not AI") that every head's draft passes before it reaches the owner: unproven claim, urgency or scare wording, crew name, SMS over 160 characters or with a link, plain-language lint; (3) cases in `AgentEvals` so any change to a head is tested against the principles, with `AgentPolicy` keeping the owner's approval on anything that sends or changes the world. Shared rules, private facts: a head only ever sees its own tenant's facts. Start with (2) for Yui and Mia.

## Consent-first messages with a "time back" explainer (Tim, 2026-11-26) — idea, spec written
Ask "do you want this?" the first time each kind of message would be sent, in the simple-options format, saying what it gives back; replace the onboarding "When should I keep quiet?" step; show our own explainer before Android's one-shot notification permission; quiet times become a later setting. Vault spec: `Mowology-CRM/Onboarding-Question-Messages.md`. Shared: the pattern, the explainer rules. Private: each owner's consent per kind. Check: what bypasses quiet times for an owner; every time-saved figure must be true.

## Trade voice: speak to each owner in their own words (Tim, 2026-11-26) — idea, example written
Read how an owner describes themselves (their website, with their OK) and tune what the heads say to their trade: Sam Chapman, arborist, says "Leave it clean" and "Work above. Care below"; a welcome that says "You leave every yard spotless. Ittai leaves your books the same" speaks his language. Shared: the pattern and the rules (public words only, owner approves, never reuse one tenant's lines for another). Private: each tenant's phrases. Example and ideas (a "tree file" per job, a weekly "deadwood" list, an arborist receipt profile): vault `Sam-Voice-From-His-Site.md`. Test every line with the owner himself.

## One ledger account per card, required payment account (Tim, 2026-11-26)
Decided: each registered card (credit, fuel charge, prepaid fuel, supplier account, bank account) gets its own ledger account; every receipt needs the payment account chosen with one tap before it can post; no silent default to credit card or chequing (`fundingCodeFor` sends blank and unknown methods to 1010 today). Bar: meet or exceed QuickBooks (per-card reconcile, card payment transaction, last-4 statement matching without manual mapping). Needs: onboarding "which cards" question, Review Receipt chips, migration plan for expenses now on shared 2400, Sit Lim check on prepaid-as-asset. Spec in the vault: `Mowology-CRM/Onboarding-Walk-Checklist.md` finding 47.

## Search lives on Kaname's screen; a bar slot goes to Books (Tim, 2026-11-26)
Idea: the Search tab becomes a search box at the top of Kaname's screen (Kaname is the chief of staff: ask or find anything there), which frees a bottom-bar slot for **Books** (Penny's desk: what is filed, what needs a look, receipts not yet matched to a bank line, statements). Kaname stays the CENTRE tab (Tim: "Kaname has to stay central"), so every bar has an odd number of tabs: for a receipts-first owner Receipts, Kaname, Books (Account moves to the avatar or More); with the crew schedule on: Schedule, Receipts, Kaname, Books, Add. Check before building: what "Search" covers today (the one-box owner search, phases 1 and 2), whether it works offline (state it), a visible search field on Kaname so it is not hidden (Jakob, Hick), what the Books tab contains on day one (it needs real content from the receipt-flow plan: the bank-line recheck list), parity on iPhone and web, and the Receipts glow staying on Receipts. Not started; for a later chat.

## Kaname's centre button = "the desk": search + the heads + what needs you (Tim, 2026-11-26)
Tim: "I want a button that taps me into the heads and search; that's Kaname. What's a useful button for an operator?" Proposal to design and mock before building: the centre button opens one screen, the owner's desk. Top: one search box ("Ask or find anything"). Then **Needs you ({n})**: the decisions waiting, one line each, newest first, tap to act (the needs-you count the desktop already has; the count must equal the list, the known mismatch). Then the heads as a row of cards, each with its own small count (Penny books, Otto operations, Sam sales, Mia marketing, Yui comms, Ada technology; only heads the business has switched on, named only after introduced). Quiet by design: a number, never a pop-up. Works offline for what is cached; says so for the rest. Frees the Search and Books tab slots. Parity iPhone, Android, web. Needs a mock first.

## The "Books" slot is really the Paperwork tab (Tim, 2026-11-26)
Tim: "it's really the paperwork tab: ledger, catalogue, products, services, etc." Rename the planned Books tab to **Paperwork** (the owner's own word, and the brand's: the paperwork kept quietly). Split of roles: **Kaname = the desk** (search, what needs you now, the heads); **Paperwork = the records** (what the business has on file). Rows, shown only for what the business has switched on (a receipts-first owner starts with just the first two): Books (ledger, statements, receipts not yet matched to a bank line), Catalogue (products and services with prices), Quotes and invoices, Documents (licence, insurance, forms), Suppliers. Tenant-neutral words only. Search on Kaname searches all of it. Bar: Receipts, Kaname, Paperwork (Kaname centre; order still open). Check first: which of these screens already exist natively on Android, iPhone and web (office documents, product add, vendor items, Otto's supplier list), what each shows with no signal, and what the day-one content is for a receipts-first owner.

## Roles settled (Tim, 2026-11-26): "Kaname does simple decisions, the paper tab gives access to everything else"
- **Kaname = simple decisions.** Its screen is the owner's decision queue: one decision per card, answered with one tap (approve, skip, yes, no, later), newest first, the count equals the list. No browsing, no records. This supersedes the "desk with heads row" sketch above.
- **Paperwork tab = everything else**: books, catalogue, products, services, quotes and invoices, documents, suppliers, and the heads' own pages. Anything an owner goes looking for lives here.
- Open: where search sits. Options: a small search box at the top of Kaname (finding a thing to decide on) or search inside Paperwork (finding a record). Decide when the mock exists. Kaname stays the centre tab; the order of the others is still open.

## Android receipts on the tablet walk (Tim, 2026-11-27)
- **Owner/admin still verifies the details, as per normal.** The tablet showed the capture-only "Your receipt" sheet (optional total and note, no scan result). Tim: it normally scans the receipt and then shows the editable form; an owner or admin must still check the details. Crew receipts stay capture-only and need owner approval; the owner's own receipt files in one step after they verify. Switches `native_receipt_review`, `native_receipt_intake` and `receipt_doc_scanner` are all true in `app-version.samtest.json`, so find out why the build (77bf2dc) used the capture sheet: switch cached off after clearing data, or not read yet when the camera opened.
- **Top "Receipts" title is unnecessary.** The Receipts tab shows "Receipts" in the header and again in the row with Clock in. Remove the header one.
- **Stuck receipt after Send.** The receipt stayed "1 pending on this phone" with 0 attempts and no error until the app was force-stopped; then it sent (server expenses 0 to 1). Suspected: `ReceiptHold` not released after Send. Not proven.
- Other tablet notes: no Retake or Cancel on the sheet, no example text in "What was it for?", no line saying what happens after Send, sheets and sign-up fields stretch full width on a tablet, terms checkbox tight against its text, "Already have a login? Sign in" clipped at the bottom of the sign-up screen.
- **Android Review Receipt is still the old layout (Tim, 2026-11-27: "this screen was cleaned up but now it's still the same").** The cleaned-up design is the mock `Polish/receipt-review-redesign-mock.html` (2026-11-26: label-in-outline fields, money fields in a two-column grid, sticky bottom bar with a real primary button) plus the iPhone receipts work (pinned footer, totals banner, Paid with row). Nothing in the Android repo implements the mock. Port it to `receipts/ReviewScreens.kt` after the first-run switch fix. Other fixes on that screen: uneven Total width, Vendor and Date touching, Submit as grey top-corner text.

## Onboarding walk 2 on the tablet (2026-11-27, Tim + wife)
- Password helper ("generate password") not noticed by a second person: make it a visible button beside the field, not a link.
- Keyboard stays up after the last sign-up field is done: dismiss it when the last item is complete (and on Done).
- Kaname tab shows the same first-run message after the first receipt is filed: it must move on once a receipt exists.
- Receipts tab with an empty list showed a "Take a photo" button; capture belongs to the bottom camera bead (fixed on Android 05c0b46). Open: why the list was empty right after the first receipt (still pending on the phone, or list not refreshed after send)?
- Floating hint on the navbar (Tim: "somehow"): a one-time pointer at the camera bead / Receipts tab for a brand-new owner. Needs a plan (what it says, when it goes away, Android and iPhone).
- Camera edge finder weak on the tablet: `ReceiptEdgeFinder` is a brightness blob (Otsu) with no learning, so a light desk or low contrast defeats it. Needs real tablet frames before tuning.
- Welcome line changed to "Every i dotted. Every t crossed." (Android 47529f6); iPhone wording to check.

## Sign-up form changes after the 2026-11-27 walk (GPT critique + Tim)
- Cell number STAYS on sign-up (Tim, 2026-11-27, after first saying it was not needed: the server sign-up requires it; do not drop it). Nothing to build.
- Keyboard must close when the form turns complete and on Done (failed on build with 2f767f5: email field kept focus after the terms box was ticked).
- Form scrolls so the footer and messages stay reachable with the keyboard open ("Already have a login? Sign in" was clipped).
- Continue always tappable; on tap, focus the first missing item and show its message; keep the live "what's missing" line.
- Space between the terms checkbox and Continue; missing-consent message directly under the box.
- Cap the form width on tablets (560 dp like Review Receipt); soften the label cut-outs.
- Held: wordmark on the sign-up screen, rename "login" to "account", phone display formatting.
- Password screen (Tim, 2026-11-27): add a security reassurance under the password buttons: "We take your account's security seriously. Your password is stored scrambled, so nobody at Ittai can read it." (second sentence is the checked claim already on the code screen; add nothing unchecked). Also: Show/Copy buttons larger; use the empty lower half.
- Two-button decisions (Tim, 2026-11-27): primary indigo button on the RIGHT, the other on the LEFT, side by side, as in the Kaname flow decisions; harder to hit the wrong one. Start with the password screen ("Choose my own instead" left, "Use this password" right); then audit every other two-button decision in onboarding and sign-up for the same order. Short labels so they fit side by side on a phone.
- Password screen, 2nd GPT critique (2026-11-27), verdicts: TAKE Show to Hide when visible, "Copied" feedback, quieter Show/Copy with 48 dp targets beside the masked password, same background/back control/tablet width as the first screen, a line saying what the button does next ("We'll email you a code next."). KEEP our heading "Here's a strong password" and Tim's security line (GPT's copy drops the reassurance). VERIFY on the device before keeping "when your phone asks": the save prompt must appear after "Use this password" and the saved login must work on the next sign-in; otherwise reword to what is on screen.
- Code step, 3rd GPT critique (2026-11-27), verdicts: TAKE heading "Verify your email" + "Enter the 6-digit code we sent to <email>."; "Change email" as a text link beside the address, not a full-width button; one underlying input that accepts a pasted 6-digit code (test copy from the email then paste); primary "Verify email" navy once six digits are in, keyboard Done triggers it; errors directly under the input; "Resend in 18 seconds" in the same spot where "Resend code" becomes tappable (replaces button + countdown); MOVE the database/password-storage paragraph off this step (it goes on the password page per Tim); email subject "Verify your Ittai email address" and "Enter this code in Ittai to verify your email. It expires in 15 minutes." (server email text: Tim approves wording before it ships). NOTE: the Samsung "Autofill code from messages" bar appears although the code came by email: do not promise autofill.
- Save-password prompt arrives after the code step, not on the password page: tell the owner on the password page ("Your phone will offer to save it in a moment.").
- Save prompt, 4th GPT critique (2026-11-27): TAKE the conditional wording on the password page: "If your device offers to save this password, you can use it to sign in next time." (replaces any promise that the phone will ask). TEST: Save and Cancel both leave the owner on the same next screen; after Save, a fresh sign-in fills the saved login. Check that "Setting up your business." is true at that moment (is the workspace being created, or is the next screen loading?).
- Quiet hours step (walk 2026-11-27 + 5th GPT critique): FIX "Next: Company" clipped behind the Kaname bar (give the scroll area bottom clearance so the whole button shows; do NOT hide the bar, the ticked spine and bead are Tim's 2026-11-13 design). Escape "I will choose the times" becomes a visible fourth row "I'll choose the times". Custom sheet: opens at the suggested 8 pm to 7 am (not 10 pm), has Cancel (left) and "Use these times" (right), time fields look tappable (icon), weekend switch says what it does ("On: quiet all weekend"). Line under the question must say what really goes quiet: CHECK what quiet hours actually pause (notifications held? messages delayed?) before choosing the wording. HOLD: collapsing the spine, renaming presets to bare schedules, "Continue to company setup" (the "Next: <step>" pattern was decided).
- Company step (walk 2026-11-27 + 6th GPT critique): TAKE heading "What's your business called?" (drop "I'll look it up."); helper "I'll check the business registry for a matching registered name." naming the actual registry from the owner's region (BC today; never hard-code BC, regions skill); lookup button "Search business registry"; no-match line "No matching name found. Try the name exactly as registered, or continue with the name you entered."; after picking a result show the registered name to confirm. KEEP our escape label with the typed name (Tim's finding 9), not "Continue with this name". DECIDE (Tim): which button is primary for a new business, and whether the two sit side by side (primary right).
- Company confirmed card (walk 2026-11-27 + 7th GPT critique): TAKE honest status under the name: "Matched in <registry>" when a registry result was picked, "Name entered manually" when the typed name was used (a green "Confirmed" must not imply a registry check that did not happen); small "Edit business name" link on the card; show the answer ("Heritage Rehearsal") beside the Company tick on the spine (Terms and About you already show theirs); "You can connect QuickBooks now or later." ONLY if QuickBooks, Your books and Your accountant can truly be skipped (check). KEEP "Your business is Heritage Rehearsal." as the heading sentence.
- QuickBooks step (walk 2026-11-27 + 8th GPT critique): TAKE remove "Suggested" from Yes (most owners are No; Tim's finding 12) and give Yes/No equal visual weight (both outlined, or equal fill); order per Tim's rule (decision pair, primary on the right, if one is primary); replace "That's fine. Ittai keeps your books." with what happens next ("Next: your books"); CHECK whether No and "Skip this step" lead to the same state, and if so keep only one. Labels "Yes, I use QuickBooks" / "No, I don't" are optional.
- Your books step (walk 2026-11-27 + 9th GPT critique): TAKE remove "Skip this step" (screen asks nothing; finding 19b); heading "Meet Penny, your bookkeeper" with her portrait (/crm/img/heads/penny.jpg); body in regular weight (heading and button carry the weight); keep "She is an AI, so she can be wrong." once, plainly; replace "When you correct her, she learns" with the specific, true example ONLY after checking what is remembered (vendor lessons? e.g. "Penny remembers how you file receipts from the same supplier") ; when QuickBooks was answered No, keep a QuickBooks row on the spine with "No" (finding 69a). KEEP button "Next: Your accountant" (decided pattern).
- Accountant step (walk 2026-11-27 + 10th GPT critique): TAKE heading "Want to invite your accountant?" (replaces "Who does your taxes?"); keep "Invite them to see your books." unless the accountant's real access is checked (do not write "edit" or "access" claims unverified); both buttons stay visible; if "Invite my accountant" opens a form, show the recipient and what they can see before Send; say where they can be invited later so "Not now" is a real choice; spine shows the result: "Invitation sent" after a send, "Not now" after Not now (not "Penny" on the Your books row: use an answer such as "Penny keeps them"). Pair order per Tim's rule (primary on the right) if shortened labels allow side by side.
- Accountant invite form (walk 2026-11-27 + 11th GPT critique): TAKE heading "Invite your accountant" (form), one persistent label per field ("Accountant's name", "Accountant's email address", drop the separate Name/Email headings); one sentence above the button with the accountant's REAL permissions (check the accountant role first); button named for what it does ("Send invitation" if it emails at once; check what "Create the invitation" does); a visible "Not now" on the form (there is no exit today); error when the owner types their own address: "That's your own email. Use your accountant's address." (not "CRM user"); decide how to treat an address that already belongs to a user (invite as accountant? refuse?).
- Accountant invite RESULT (walk 2026-11-27): "Create the invitation" does NOT email; it makes a link ("Invitation ready for jack. Share it with them yourself. Ittai doesn't send it." with Share and Copy). So: button label "Create invite link" (GPT option 3); heading on the result "Invite link for <name>"; say why the email is asked if Ittai does not send it (it ties the link to that address; say so); "Next: You're set up" is grey and looks disabled although it is the way on: make it the primary navy button and Share/Copy quieter; say the link gives access so share it privately (check what the link allows).
- Accountant form errors (12th/13th GPT critique, 2026-11-27): TAKE error directly under the email field, not under the button (it was clipped with the keyboard open); own-email text "This is the email you use to sign in to Ittai. Enter your accountant's email address."; other refusals "This address can't be invited as an accountant. Try a different email address."; clear the error when the address changes (it did); keep "Not now" visible after an error; the result screen shows the full recipient address (it showed only "jack") with an "Edit" link, so a typo like mowo.ogy.ca is caught; share message says who invited and what for: "<Owner name> has invited you to see the books for <Business>. Open this link and choose a password." (token expiry: check before stating a time).
- Accountant link, 14th/15th GPT critique (2026-11-27): TAKE the landing page for the invite link leads with "You've been invited to see the books for <Business>", shows the invited email, what they can see, and an "Accept invitation" button (today the link is reset_password.php and reads like a password reset; consider a short branded invite URL that routes there); spine row for the step reads "Invite link created" after creation and "Accountant connected" once accepted (not a bare tick); enable "Next: You're set up" as soon as the link exists (do not wait for Share/Copy); keep Share/Copy available. TEST NEXT: open a FRESH link as the accountant and confirm redemption and the access they get (the link in Tim's text is spent for screenshots: do not reuse). Also: location pin appeared in the status bar mid-walk (3:00 pm): check what started location on a new tenant (GPS should be off).
- Review screen (walk 2026-11-27 + 16th GPT critique): TAKE list every answered step with its real answer: Terms "Accepted" + "View terms" link; About you "Tim" + "Quiet hours: 10:00 pm to 7:00 am"; Company with "Matched in <registry>" or "Name entered manually"; QuickBooks "Not used" (with Edit) when answered No (it vanishes today); Your books "Penny is your bookkeeper"; Your accountant "Jack, invite link created" / "Accountant connected" once accepted. Remove the dotted "Read only" symbol (looks like a spinner) or use a padlock. ONE return button (top and bottom both say "Back to Your accountant"); if Review is a side trip keep "Back to setup" to the step they came from; Edit on a row returns to Review (check).
- Review + edit name (17th to 19th GPT critique, 2026-11-27): TAKE Review return button goes back to where the owner CAME FROM (Your accountant / Finish), not the row they edited; ONE return control ("Back to setup"); edit heading "Edit your name"; drop the stray grey "Tim" above the form; helper under Preferred name: "Kaname will call you <preferred or first>. Leave this blank to use your first name." updating as they type; Preferred name must not be auto-filled with the first name unless the owner chose it (check: it was pre-filled "Tim"); Review shows both names when they differ ("Tom, called Tim"); discard prompt on Back when there are unsaved changes; verify the first-name edit really saved (Review still showed "Tim").
- Finish / Kaname welcome (walk 2026-11-27 + 20th GPT critique): TAKE a primary "Capture a receipt" button on the welcome card (one tap from welcome to the first task; today the card only says "Tap Receipts" with a faint "Later"); "You're set up, <name>." as the opening; fix "Ittai leaves your books the same." (reads as "unchanged"); hint bubble: avoid saying the same thing as the card, so show the bubble only when the welcome card is gone (after Later) or reword it; add the pointer tail to the bubble; verify where a returning owner resumes after Later. DECIDE (Tim): the trade line "You leave every yard spotless." is samtest's own voice (commit 3f3f59686); GPT would keep trade wording for tenants whose trade Ittai knows.
- First photo on the fresh install (walk 2026-11-27, 3:08 pm): the NEW Review Receipt path was reached (fix worked). Faults: (1) auto-shoot kept a frame of the room, not the receipt: camera banner said "Looking for the receipt" and the counter read 1/10, so a capture fired with no receipt in view (only capture when a receipt quad is detected and steady; never keep a frame the finder did not see a receipt in); (2) the saved photo shows sideways/rotated versus the camera preview (check EXIF/rotation); (3) "Penny read this. If anything is wrong, fix it and she learns." shown with every field blank: say "Penny could not read this photo. Retake it, or type the total" when nothing was read; (4) Vendor was pre-filled "TAKE 1" from a bottle label in a non-receipt photo: do not prefill a vendor from a photo that is not a receipt; (5) loading screen has no skeleton of the form and no cancel; (6) camera stays open after the first photo (finding 50).
- Camera and receipt review (GPT critiques 21 to 24, 2026-11-27): TAKE guidance that responds to the frame: "Fit the whole receipt in the frame" when an edge is missing, "Hold still" only when all four edges are found; counter "0 of 10 receipts"; keep ONE exit (Close and Cancel both exit today); after a shot show "Receipt photo captured" then "Add another receipt or tap Done"; thumbnail opens a full-size preview with Retake and Remove; rename Done to "Review receipt" / "Review 3 receipts"; show the photo while Penny reads ("Penny is reading your receipt..."); when nothing is read: "Penny couldn't find a total in this photo. Check that the whole receipt is visible, then take another photo." with Retake photo and Enter details manually, Retake beside the photo (replaces only that shot in a batch); leave unknown fields blank, label a defaulted date "Today, check the receipt date"; missing-field message on the Total row, not the footer. VERIFY: the photo shown in review is the frame captured at the shutter (the tablet showed a room, the shutter may have fired after the tablet moved); crop outline reached into the shutter controls and a wide strip of desk.
- Review Receipt populated (GPT critique 25, 2026-11-27; real Shell receipt read correctly, 142.86 + 7.14 = 150.00 "Adds up"): TAKE show the receipt upright with tap-to-zoom, Rotate and Retake photo beside it (preview shows the receipt sideways; check the saved copy is upright); mark an amount "Calculated" when it was derived (the receipt prints no subtotal: 142.86 was derived; check where) and keep blank PST distinct from an explicit $0.00; explain or remove the unexplained dot in the Total field and the empty circle by "Penny read this"; scroll clearance so the Job section is fully reachable above the pinned bar; button name by role: owner who can approve own receipts "File receipt", crew "Send for approval" (Tim's 2026-11-26 rule), not a bare "Submit".
- Review Receipt lower half (GPT critique 26, 2026-11-27): line item showed "82.92 x $1.81" beside $142.86. Cause: the unit price printed on the receipt is 1.809 (GST included) and the app rounds it to 1.81 (82.92 x 1.809 = 150.00, x 1.81 = 150.09), while the line amount 142.86 is before GST. Fix: keep the printed precision ($1.809), label "GST included" on the unit price, or hide the multiplication; flag a real mismatch for review. Also: "Suggested" beside the value it describes; "Job (optional)" with "No job assigned"; Remove item / Add item wording and say that a corrected name teaches Penny for this vendor (only if true); Category and Paid with on one row (finding 45); scroll clearance above the pinned bar.
- Paid with (GPT critique 27, 2026-11-27): TAKE picker aligned to its field (full width or a bottom sheet) with a tick on the current choice; short helper under "Paid personally (owner)". NEEDS A PLAN (money): GPT would split "how it was paid" (cash, debit, credit, e-Transfer, cheque) from "paid from" (business, personal, unsure). The current options probably drive ledger accounts (Company Card, Paid personally become reimbursement/owner-owed); load penny-bc-bookkeeping, read the expense-save and ledger mapping, keep iPhone/Android/web parity, and do not change the ledger meaning without Tim's yes.
- Add missed item dialog (GPT critique 28, 2026-11-27): TAKE "View receipt" action that shows the photo and keeps what was typed; helper "Enter the name as printed on the receipt."; label "Line total before tax" (items reconcile to the pre-tax subtotal, which is what caused the 82.92 x 1.81 confusion); decimal keypad with the label kept visible while typing; after Add, highlight the new row and recompute the message with the difference ("Items are $5.00 over the subtotal."), leaving the receipt total as entered; Add button state/hint when a field is empty.
- Added item result (GPT critique 29, 2026-11-27): adding $19.80 recomputed "Items total $162.66 != subtotal $142.86 - a line may be missing or mis-read" and Submit stayed enabled. TAKE state the difference: "Items are $19.80 over the receipt subtotal. Check the item amounts or the subtotal."; header "2 line items" (not "2 items detected"), source tag per row ("Read by Penny" / "Added manually"); tap a row to edit its amount in place (no delete and re-add); highlight the new row. DECIDE (Tim): should a line-item mismatch block Submit or only warn (finding 52c wanted Penny's checks blocking)? Today it only warns.

## Receipt items into the product catalogue (Tim, 2026-11-27, mid-walk)
Tim: "items must go into the catalogue as well, improves OCR and product costing. Some are consumables like gas, some are sold to customers e.g. manure."
- Already built (read from memory/code, verify before relying): vendor_product_skus + line-item learning (ReceiptLearning), VendorProductMatch pre-links expense_line_items.product_id from confident catalogue matches, ExpenseLineItemService link/update writes lessons, Knowledge module (shared vendor knowledge commons + tenant-private layer).
- To decide in a plan: (a) a per-item "what is it" choice: consumable (used up: fuel, supplies), resold to a customer (stock or pass-through: manure), asset/equipment; (b) where resold items get their cost into product costing and quotes (average or latest cost, unit and pack size, GST-inclusive vs not); (c) new catalogue entries from a receipt line: auto-create as draft with the vendor's printed name, owner confirms; (d) the learning split: shared layer (vendor identity, product name, SKU) vs tenant-private (price, margin); (e) no trade words in the schema (multi-discipline rule), (f) ledger effect (inventory vs expense) needs the Penny bookkeeping skill and Tim's yes; (g) iPhone/Android/web parity and offline (queue the choice).
- Filed receipt in the list (walk 2026-11-27 + GPT critiques 30 to 32): list row shows "Pending" + a lone brown "Check" (not aligned, not obviously a button) and the whole card did not react where "Check" sits: make the entire card (including the Check strip) one tap target; for a flagged card a tap opens the check sheet. The "Check receipt" sheet (ReviewScreens.kt:817-825) is hard-coded: "Penny flagged this as unusual" + amount + date, it NEVER says why. Fix: show the real reason (e.g. "This receipt is dated last year" / "Possible duplicate" / "Line items are $19.80 over the subtotal"), read it from the risk data, "View line items" action; "Close" sits behind the Android nav bar (add bottom inset padding). Status words by role: owner who files their own receipt sees "Filed" (no "Submitted for review. The office can now check this receipt."); crew see "Awaiting office review" with the reason, and "Needs your correction" only when sent back with what to fix. Thumbnail in the list row was blank grey (check receiptUrl/loading). A submit with a line-item mismatch was allowed: decide blocking vs warning (see earlier item).
- Welcome line per business (Tim, 2026-11-27): keep samtest's "You leave every yard spotless." for now, but make the welcome line DYNAMIC: derived from the business itself, with Claudia's website as the first trigger/source to look at (Tim will look at it with Claude). Design questions for that plan: where the line comes from (the owner's own site text, a tenant setting, or a short question in onboarding), how it is checked before it shows (no unverified claims, no trade words hard-coded in the generic code: the wording lives in tenant data), what the fallback is when there is no source (a neutral line), and who approves it (the owner sees and can edit it). Current samtest line came from commit 3f3f59686 (tenant-specific, written by hand).
- Giving Sam the app link (Tim, 2026-11-27): page is `ittai.ca/get/` (`?for=samsung` puts the Samsung boxes first; build info in `public/ittai.ca/get/app.json`); only the page exists, no sender found in the repo (one grep): decide how the link is sent (by hand, or from sign-up). EMAIL: if Sam will not give Ittai access to his mailbox, he sets up a forwarding rule in his own email to an Ittai receipts address; needs a per-business inbound address (not the shared mowology receipts@ mailbox) and a short how-to for his provider; Ittai never reads the rest of his mail. Check how `receipt_inbox_poll` identifies the business before promising this.
- Rename "login" to "account" HELD again (Tim, 2026-11-27) after a count: about 14 user-visible strings on Android (sign-up and password screens, errors, Welcome "I already have a login", Sign-in helper and button) and about 10 on iPhone (SignedOutViews, SignUpViewModel, SignUpLogic, LoginView). Do it everywhere at once, Android and iPhone together, or not at all; "the login your business gave you" (crew) may need other wording.
- Code step input (Tim, 2026-11-27, seeing the real email beside the tablet): the six-digit code input should look like the email's six navy digit blocks. Android: one hidden numeric field under six blocks (paste, backspace, Done, TalkBack as one field); sent to android-onboarding. iPhone parity owed. Also CHECK before keeping "we will never ask you for it by phone, text or email" (it is in the app AND the email): confirm no flow asks for the code by phone, text or email.
- Tablet text is too small (Tim, 2026-11-27, Samsung tablet, 800x1340 at 213 dpi, about 600 dp wide, system text size 1.0): the app uses phone type sizes (body 14 to 18 sp, captions 11 to 12 sp). With the tablet's system text size set to 1.3 Tim said "better". PLAN FIRST (touches every screen; iPad parity): a type scale for wide screens (about 1.25x from 600 dp up), a floor of 14 sp for captions, then re-check the tight screens (sign-up form, receipt review, camera, code blocks, spine) at that size. Tim's tablet is currently left at 1.3 for the walk; reset to 1.0 with `adb shell settings put system font_scale 1.0` when done.
- Wide-screen rows (Tim, 2026-11-27): label-and-value rows stretch across the whole 600 dp tablet (Review receipt totals: label far left, amount far right, about 400 px apart; boxes cramped against the card border). Fix on Review receipt first (cap the block near 360 dp, row dividers, tabular right-aligned digits, 16 dp padding); then audit every other screen for full-width label/value rows as part of the tablet type and width plan. Also: Review receipt photo does not render inline (only in the Zoom viewer), Rotate shows no effect; both with android-receipts.
- Link Product dead end (Tim's tablet walk, 2026-11-27, Android receipt detail): the "Link Product" dialog shows the item, its part number and a search box prefilled with the item name, then "No products match" with only Cancel. A new tenant has an empty catalogue, so every item dead-ends. Belongs to the receipt-items-catalogue build (docs/plans/receipt-items-catalogue-plan.md): the dialog needs "Add as a new product" (with the use kind: used up / for resale / long-lived) as well as linking. Also: the detail screen says "AI extracted — please verify each line" while every other screen says Penny; use one name. "Show supporting details +" is a collapsed section with no hint of its contents.
- Server findings from the tablet walk (2026-11-27, verified in code, NOT fixed): (1) `ExpenseGate::CLOSED_BEFORE = '2026-01-01'` (app/Modules/Expenses/.../ExpenseGate.php:73) is one global constant, and the refusal text says "your 2025 books". A new tenant with no 2025 books (samtest) cannot approve a 2025-dated receipt: Tim's Approve on a 2025 Lordco receipt was refused. Closed-year dates must be a per-business setting, with neutral wording (multi-discipline rule); Mowology keeps 2026-01-01. Needs a plan: load the penny-bc-bookkeeping skill, preview through prod-run first, LedgerRepostService untouched. (2) `expense-save.php` (lines 61-63, 142) forces every phone receipt to `pending_approval` and never reads `can_approve_own_expenses`, so Tim's 2026-11-26 rule (an owner who can approve their own receipts files in ONE step) is not built on the server. Both are server changes; the Android session was asked to show the server's real refusal reason and stop queueing refused actions.

- GST number and confirmation (Tim, 2026-11-28): NOT automated. No registry lookup, no third-party validator, no "verified" claim. The owner enters whether they charge GST and their number; the app may only check the shape (nine digits plus RT0001) and never says it is confirmed. When to ask: not at sign-up; at the first customer-facing document or GST report, with the other Penny decisions. Other regions go through the regions skill. Research notes: the CRA GST/HST Registry is a manual check only (no official API found); QST has its own Revenu Québec API.
- Accounting software question (Tim, 2026-11-28): leaves onboarding; becomes a Penny decision ("I want to use Ittai" / "QuickBooks"), Penny's ledger runs from the first receipt either way, one place creates each invoice (no double income). Build sent to the android-onboarding session.

- How the owner pays (Tim, 2026-11-28): after the FIRST receipt is filed, Penny asks which payment methods the owner uses (for example business card, debit, credit card, cash, e-transfer; pick several; which one is the usual). It is the second item kind in the Penny decision queue, built on the same "Penny asks you a question" kind as the accounting-software question. Purpose: inform the receipt reader (preselect the usual method on Review, read the card line on a receipt such as the last four digits against the methods the owner named, ask less). Rules: an owner-stated fact is a confirmed fact for Penny's learning; never ask for or store full card or bank numbers (last four only, and only when it is printed on the receipt); no financial advice; offline: the answer is saved on the phone and sent later (state it); no trade words. To settle first: where payment method is stored today (`Choose how you paid` on the review screen), what the reader already does with the card line, and the one setting the answers live in.

- Company details for the accountant/bookkeeper (Tim, 2026-11-28): beyond what business_identity already holds (legal and operating name, registration number and type, legal structure, jurisdiction, CRA business number), collect: whether they charge GST and the number (manual, not looked up), year-end date, business address, phone, email, website address, and the accountant or bookkeeper's name and email. Not asked at sign-up. Asked one small Penny question at a time when needed (first customer-facing document or GST report; first export for the accountant). Website address also feeds the per-business welcome line (see "Welcome line per business"). Plan before any build; reuse the "Penny asks you a question" kind.
- Company details card (Tim, 2026-11-28): one Penny card "Check your company details": sourced rows (legal name, operating name, registration number, legal structure, jurisdiction) each with its source and Edit; gaps as plain fields (website, email, address, phone, year-end; GST number typed, never looked up); "Looks right" (indigo, right) sets owner_confirmed_at. Trigger: after the owner's 3rd receipt (Tim: that means the tenant is really using the app), count filed receipts server-side; backstop: ask anyway at the first customer-facing document, GST report or accountant export if it has not been answered. Staggered with the other questions: 1st filed receipt = how you pay; 3rd = company details; first invoice = accounting software. A form-style card, so a second kind next to the choice kind.
- Invoices: a PM-managed property with no resolved billing recipient falls back to the site contact (visit path and the phone's stand-alone invoice both do) — decide whether send should refuse instead.

- Onboarding: business registry look-up (Tim, 2026-11-30): propose legal name, status and registered address from BC Registries (Registry Search API, needs an API key + account, search fees apply) once the owner gives a business name or number; sole proprietors may not appear or may show different address fields (check a real sample first). Confirm a GST/HST number with CRA's free GST/HST Registry (needs the 9-digit number + name + date; cannot search by name; no commercial reproduction of results). Same rule as the website reader: propose, owner approves, nothing saved unseen. Pairs with "Company details card" above and step 3 of 2026-11-26-tenant-branding-from-website.md.

- Invoice wording defaults (Tim, 2026-11-30): ask the owner which email receives their e-Transfers (pre-filled with the business email, editable); store as its own setting; no address means no e-Transfer line. Wording, cards and polish report: docs/reviews/polish-invoice-default-wording-2026-11-30.md.
- e-Transfer address question (Tim, 2026-11-30: "a big deal, one-screen question", "it could slide up"): a sheet that slides up from the bottom, one question, one input pre-filled with the business email, "Use this address" / "Customers will call me instead". Later changes need owner confirmation, are logged, and email the old address. All three platforms in one job. Design in docs/reviews/polish-invoice-default-wording-2026-11-30.md.

- Contract Pathway: add a one-click switch on the quote page itself (not only in the edit form), and a way to switch a contract-flagged quote back off while it is still unsent (Tim, 2026-12-03: asked where the toggle is; a contract-flagged quote's services are locked, so a mistaken tick is stuck today).
- Cover page email: send the same email to the property manager as a visible recipient option, and let the cover carry accepted quotes too (today only open quotes: draft, sent, viewed) (2026-12-03).

- (2026-12-04) `UnbilledWorkFinder` line text "(crew on site HH:MM–HH:MM)" comes from the timer; when `SitePresence` shows far more time than the timer, use the GPS window (or drop the clause) so a 13-second timer never reaches the customer. Also: Ada check for a truck tablet silent more than 2 days.

- (2026-12-04) Buttons, from the Laws of UX review of docs/design/buttons/BUTTONS.md and the design-rules walker baseline (`scripts/design-rules/baseline.json` lists these as existing violations; fix each, then `check-buttons.mjs --tighten`):
  1. Dashboard action boards: 17 filled "Open" row buttons in one block, and 4 filled in another ("All receipts →" etc.). Row actions become outline or ghost; one filled next action per block (Von Restorff, Hick).
  2. Settings page: "Save Settings" has "Cancel" to its right; swap so the filled button is last.
  3. "Not driving" is a decision tile on Android and a plain toolbar text button on iOS (`DriverTripViews.swift`); decide one pattern and bring the other platform in line (iPhone is the design reference).
  4. Loading and disabled-says-why need button JavaScript (BUTTONS.md rules 4 and 5), not just CSS: a shared helper that locks width, names the work ("Saving quote…") and shows the reason beside a disabled button.
  5. Walker check to add: at least 8px between adjacent dense buttons (Fitts); the walker does not measure spacing yet.
  6. iOS `ItButtonStyle` and Android: brand colour, pressed by fill, disabled by sunk fill plus reason (opacity .8 / .55 today fail AAA).
  7. The walker only measures `.btn`. The Reports page renders 25 `<button>` elements with custom classes and no `.btn`, so it has no measured buttons at all; the Reports page is therefore not in the walked list. Buttons that bypass `.btn` escape the button language entirely (the dashboard's `.mw-ab-go` and `mw-*` button classes are the same family). Next: count visible `<button>` without `.btn` per page as an "off-system" metric in the ratchet, then migrate them page by page.
