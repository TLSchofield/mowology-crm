# Receipts & Email-In Expense Capture

How vendor receipts/invoices become expenses, and how forwarding by email is handled.

## Capture paths

| Path | Entry point | Notes |
|------|-------------|-------|
| Camera / gallery (web + Android WebView) | `public/crm/expenses_appstack.php` → `app/Modules/Expenses/Api/receipt-intake.php` | OCR on upload, mobile review card, Save / Save & Send, then a Snap Another / Done loop. |
| Android app 1.7.0 (native, app token; switch `android.native_receipts`) | `MwCameraActivity` receipt mode → queue (`mw_receipts.db`) → `/api/expenses/receipt-capture` (`ReceiptCaptureService`) | One call: photo read + ONE `pending_approval` expense. The phone's `client_ref` (`receipt_capture_keys`, migration 1370) makes a resend return the same receipt. Typed total wins; a visit only if the person is on it. Capture-only. |
| iOS app (native, JWT) | `receipt-upload.php` → `expense-save.php` (+ `expense-lookup.php`, `expense-delete.php`, `receipt-actions.php`) | Same review-form data as the web card (see below). Saves as `draft`; `and_send: true` forwards in the same call. |
| **Email** | forward to **receipts@mowology.ca** → `app/Modules/Expenses/Cron/receipt_inbox_poll.php` | This document. |

### Mobile is capture-only

Phones (iOS native, Android/Capacitor WebView) **submit** receipts — status
`pending_approval`, button "Submit for Review" / "Submit" — and never send to accounting.
The admin corrects the expense in the desktop edit modal (those corrections are the
parser's learning signal) and sends from there. `expense-save.php` accepts only
`draft`/`pending_approval` (default `pending_approval`); offline replays land as
`pending_approval` too. iOS keeps approve/reject triage; "Send to Accounting" and
"Save & Send" exist on the desktop only. Once forwarded, the desktop modal locks the
header (Save disabled + lock note) but line items can still be linked to products.

### The account owner files their own receipt in one step (2026-11-29)

The one exception to "capture-only" (Tim, 2026-11-26 and 2026-11-29: "whoever claims ownership of the account, they are also the one
paying"). A phone save may carry `file_own: true` (a real JSON boolean; `1` and `"true"` do nothing). The SERVER decides
(`ReceiptSelfFiling::decide`, first failing rule wins, reason code returned as `self_file_reason`):

1. requested (`not_requested`), 2. saved as `pending_approval` (`not_pending`: a draft stays a draft), 3. the user holds
`expenses.approve` (`no_permission`), 4. the user is the account owner OR holds `users.can_approve_own_expenses`
(`not_owner`), 5. a payment method is set (`needs_payment`), 6. the receipt date is in an open period (`closed_period`: a filed
year keeps its own "already filed" path and is never booked again).

Account owner = `AccountOwner::userId()`: the `owner_user_id` business setting written when the business is claimed through the
sign-up (`SignUpService`), when that user is active; else the single active admin; else nobody (then only the per-user flag works).
On yes, `ExpenseApprovalService::approve()` runs with `owner_self_file` (skips ONLY its self-approval rule; nothing else may set it)
and audit source `self_file`, so the gate, the audit row and the learning are the desk's. Posting to the ledger is unchanged: the
nightly sync posts approved receipts, and `ReceiptBankCheck` stays the recheck (it reopens a debit/card receipt whose statement has
no line). Anything that fails leaves the receipt `pending_approval` and never fails the request; after a hook throws the database is
the truth. A replay of the same photo (offline queue, lost answer) returns the real `status`/`self_filed` and finishes a filing that
was asked for.

Response adds `self_filed`, `self_file_reason`, `approver_name` (the account owner's first name when someone else will check it).
`filed` still means "booked into a closed year". Requests without `file_own` behave as before (iPhone and web are unchanged).
The Android app words its dialog from `self_filed`, never from the role. Tests: `ReceiptSelfFilingTest`, `AccountOwnerTest`,
`ExpenseApprovalServiceTest` (owner_self_file).

### Web ↔ iOS review-form parity

Both review forms read the same lookups through `ExpenseLookupService`
(`app/Modules/Expenses/Services/ExpenseLookupService.php`): vendor autocomplete,
job search (rows include `property_id`/`contact_id`), the canonical category /
payment-method lists, and the amount/date duplicate check. Session clients hit
`vendors.php?action=search|categories` and `expenses.php?action=search_jobs|check_duplicates`;
iOS hits `GET /api/expenses/expense-lookup?type=vendors|jobs|categories|duplicates`
(`type=`, never `action=` — the `/api/` router's rewrite appends its own `action`).
Both save payloads carry `raw_ocr_json` + `ocr_parsed` (feeds `ReceiptLearning`),
`receipt_lat/lng`, `job_id`/`property_id`/`contact_id`, and `pst_amount`.

Delete goes through `ExpenseService::delete()` on both clients: owner-or-admin, and
anything already forwarded to accounting is refused (web `update` has the same guard).

**Offline replays create a draft.** When a queued capture is replayed (iOS
`ReceiptQueue`, web `offline-receipts.js`, or the service worker's Background Sync),
the intake result is immediately saved as a draft expense with the description
"Auto-saved from offline queue — please review". Before this, replays only re-ran
intake, leaving an orphaned `media_assets` row with no expense.

All paths store the file in `media_assets` (`context_type='expense'`, served via
`public/crm/api/serve-receipt.php?id=<media_id>`) and create a row in `expenses`.
Approved/forwarded expenses post to the ledger via
`AccountingService::syncFromExpenses()` (run by the `sync-ledger` cron).

## Photo reader — a vision model reads the photo first (2026-11-28, migrations 1462, 1463)

Why: on 317 owner-approved receipts the rules reader got the total right 74% and the vendor name 56%; Haiku 5.5 reading the **photo** got 96% and 91% for about $0.0007 a receipt (`docs/plans/receipt-reader-bakeoff-2026-11-28.md`). No shadow mode: when switched on it is live, behind the kill switches. 

- **Flow** (`ReceiptIntakeService::photoRead`): after the rules parse, `ReceiptPhotoReader` sends only the photo to the first-read model (`ops_settings.receipt_reader_model`: `claude-sonnet-5-5` default, `claude-haiku-5-5` or `claude-opus-5-5` allowed; accuracy over cost, about 1–1.5 cents a receipt) through `LlmGateway` (head `penny`, skill `receipt_photo_read`; kill switch `agents_kill_penny` / `agents_kill_all`; daily cap `llm_daily_cap_receipt_photo_read`, default 2000: a runaway guard, not a budget). Its header fields and items are laid over the rules parse; a field it leaves empty keeps the rules value. The rules parse is kept as `parsed.rules_read`. Printed name / GST number / phone go to the vendor matcher as extra text (never into the stored OCR text, which the rules replay uses). Nothing else is sent: no GPS, no client names.
- **Cross-check** (`ReceiptReadCrossCheck`): subtotal + GST + PST = total (±3 cents). If the sums fail, or cannot be tested and the rules total disagrees, one `claude-opus-5-5` photo read (about $0.02) replaces Haiku's only if it passes the sums. Skipped when the first read already took over 15 s (the upload is waiting; iPhone gives up at 45 s).
- **Switch:** ON for every business by default (Tim, 2026-11-28, "switch on for all"). `ops_settings.receipt_reader_engine = 'rules'` turns it off for that business (old reader only, nothing sent to the provider) — instant revert. Kill switches `agents_kill_penny` / `agents_kill_all` also stop it. Any failure (cap, kill switch, timeout, HEIC with no image block, bad JSON) keeps the rules parse and is stored as a failed read; the owner sees no error.
- **Stored per photo:** `receipt_model_reads` (media_id, model, escalated, arith, flags, read_json, rules_json, cost, ms). Joined to the expense by `receipt_media_id`.
- **Scorecard:** the nightly run (`ReceiptParserScoreService::run`, from `penny_prepare`) still re-parses stored OCR text (the rules reader's trend continues, plus vendor name) and now also scores the **stored live reads** against owner approvals into `receipt_parser_runs.live_*`. Penny's brief line shows the live reader's totals and vendor names against the old reader's fixed baseline (74.1% total, 56.5% vendor, 2026-11-28) once ten receipts have been read. Bias to remember: the owner sees the model's values on the review screen, so accepting without looking flatters the live score. The unbiased number is the fixed-corpus proof run: `php scripts/receipt-reader-candidates.php <corpus-v2.json> --label live-proof --mode live --model claude-haiku-5-5 --all --cap-usd 2`, then `scripts/receipt-reader-scoreboard.php <corpus> --candidate ~/.mowology-corpus/cand-live-proof.json` (spends real money; ask first).
- **Capture time:** every upload path accepts `captured_at` (epoch s/ms or ISO-8601; `ReceiptIntakeRules::normalizeCapturedAt`) and stores it in `media_assets.captured_at`, so the at-purchase location test can use the shutter time instead of the upload time. Web sends the camera file's `lastModified`; iPhone sends the queue's shutter time; Android: owed.
- **One snap:** iPhone receipts use only the own camera (steady gate, auto-shoot) or, when it is off, one plain system photo; Apple's document scanner step is gone for receipts. Long, narrow slips keep more length (3200 px, 3 MB) and a thin one is asked for again closer.
- **Not done yet:** tiling a tall slip into overlapping crops for the model (untested); a retry read for a receipt whose first read timed out; learning a vendor's location from an at-purchase snap.

## Email-in flow

1. **Forward** a vendor receipt/invoice (PDF or image attachment) to
   `receipts@mowology.ca`. Both self-forwarded and vendor-direct emails work.
2. The **`receipt_inbox_poll` cron** (every 15 min) reads the mailbox over IMAP,
   walks the MIME tree, and extracts each PDF/image attachment.
3. `ReceiptInboxService::ingestAttachment()` stores the file, runs the shared OCR
   pipeline (`ReceiptOCR` → `ReceiptParser` → `ReceiptSmartMatch`; PDFs are
   rasterised page-1 via Imagick), and creates the expense.
4. **Confidence gate** (`ReceiptInboxService::isCleanMatch()` → `inboxStatus()`).
   Nothing is approved automatically (since 2026-10-07). A clean match — all of:
   - vendor matched in the vendor directory (`vendor_id`),
   - a positive total parsed,
   - a valid date parsed,
   - the matched vendor has a `default_accounting_category` —
   is created `status='pending_approval'`, flagged high-confidence (inbox note
   "clean match — high confidence"). Penny prepares `pending_approval` receipts
   first; the owner approves. PDFs that couldn't be OCR'd are never clean.
   Everything else is `status='draft'`.
5. **Review**: emailed receipts (`source='email_inbox'`, draft or pending_approval)
   appear in the "Receipts from email — pending review" panel on the Expenses page
   and on Penny's card. Edit vendor/date/total/GST/PST/category, then **Approve**
   (→ `approved`) or **Dismiss** (→ `cancelled`). API: `public/crm/api/receipt-inbox-confirm.php`.
6. **Notify**: each poll run that processed anything emails a summary to
   `mowology@icloud.com` (clean matches awaiting approval vs needs-review).
7. **Penny prepares in the background**: `app/Modules/Expenses/Cron/penny_prepare.php`
   (every 15 min, `5,20,35,50 * * * *`) prepares up to 5 receipts per run within the
   daily cap (`ops_settings bookkeeper_daily_cap`, default 40), holding back possible
   duplicates. `--dry-run` lists what it would prepare without calling the AI.

### Dedup
`receipt_inbox_messages.dedup_key` = `message-id:sha256` (or `sha:sha256` when the
message has no id). Same email re-polled, or the same file seen twice, collapses to
one expense; two different attachments on one email are ingested separately.
Since 2026-10-07 the same file under a *different* Message-ID (forwarded from office@ to
iCloud, a vendor's resend) is also refused (`shaSeenElsewhere`, note "same file as an
earlier email"), and the expense INSERT goes through `ExpenseCreateGuard`.

### Mailboxes (2026-10-07)
Hosts, users and secrets.php constants live in `app/Services/Mail/MailboxConfig.php`;
every mailbox is opened read-only through `app/Services/Mail/ImapReader.php`
(OP_READONLY + FT_PEEK). This cron reads receipts@ (everything) and office@ (receipt-looking
mail only). Tim's iCloud is **not** read here any more: `IcloudInboxRouter`
(`app/Modules/Comms/Cron/icloud_inbox_poll.php`) reads it once and hands receipt mail to
the same `ingestAttachment()` / `ingestEmailBody()` — only mail dated after its first run.

## Activation checklist (one-time)

1. Create the `receipts@mowology.ca` mailbox in cPanel.
2. Add `define('RECEIPTS_IMAP_PASS', '...');` to `public/app_config/secrets.php`.
3. Run migration `database/migrations/1100_receipt_inbox.sql`.
4. Add the cPanel cron:
   `*/15 * * * * /usr/local/bin/php /home/mowology/public_html/app/Modules/Expenses/Cron/receipt_inbox_poll.php`
5. Confirm Imagick is present (`php -m | grep imagick`) so PDFs can be OCR'd;
   without it PDFs are stored and routed to manual review only.

Test by browsing `/crm/cron/receipt_inbox_poll.php` as an admin (prints a log).

## Archival & export (reclaim disk)

Receipt images in `/uploads/receipts/` grow disk indefinitely. `ReceiptArchiveService`
bundles **confirmed** receipts (`status IN ('approved','forwarded')`) into ZIP(s), emails
them to the configured recipients, then — only after a confirmed send to **every**
recipient — deletes the full-res original and replaces it with a thumbnail. The retained
copy is the emailed ZIP (off-server); on single-disk shared hosting "moving" the file
reclaims nothing, so deleting + keeping a thumbnail is what actually frees space. If no
recipients are set or any send fails, **nothing is deleted**.

- **Manual:** "Export / Archive receipts" button + date-range modal on the Expenses page →
  `public/crm/api/receipt-export.php` (manual runs ignore the age gate).
- **Cron:** `app/Modules/Expenses/Cron/receipt_archive.php` — bundles everything older than
  `receipt_archive_after_days`. cPanel: `0 3 2 * *` (3 AM, 2nd of each month). *Not scheduled by default.*
- **Serving:** archived receipts serve their kept thumbnail via the existing
  `serve-receipt.php?id=<media_id>` link (410 if no thumb); full-res lives in the emailed ZIP.
- **Audit:** one row per run in `receipt_archive_batches`.

### Config (ops_settings, `receipt_*` keys)
`receipt_archive_enabled` (default OFF: a business turns it on by setting this row to 1; there is no settings screen for it yet) · `receipt_archive_after_days` (90) ·
`receipt_archive_keep_thumb` (1) · `receipt_archive_max_zip_mb` (25) ·
`receipt_export_email_owner` · `receipt_export_email_accountant` ·
`receipt_accounting_email` (existing bookkeeping/QuickBooks inbox, reused as a recipient).

### Activation checklist (one-time)
1. Run migration via admin endpoint `/crm/api/run-migration-1066-receipt-archive.php`
   (adds `media_assets` archive columns + `receipt_archive_batches`; idempotent).
   Migrations `1066_receipt_archive_media.sql` + `1067_receipt_archive_batches.sql`.
2. Set the recipient emails in `ops_settings` (above). With none set, nothing is deleted.
3. (Optional) add the monthly cPanel cron above to automate.

## Receipts from a filed year

A receipt dated before `ExpenseGate::CLOSED_BEFORE` is never booked again; it is filed with its photo and linked to its bank line
(`ClosedYearReceiptTrace`). The line must be the only one at the exact amount, dated in the closed year, within 3 days; cash and
owner-paid receipts never qualify. `ops_settings closed_year_autofile`: `propose` (default) asks "File it there?" on Penny's card;
`auto` files when nothing casts doubt (crew photo, supplier stop on the upload day, another year on the paper) and leaves a notice with Undo.

## Approval

`ExpenseApprovalService::approve()` blocks self-approval (the creator of an
expense can't approve their own) — deliberate, since a past bug let any
edit-permission user bypass it. Exception: `users.can_approve_own_expenses`
(migration 1108, off by default), toggled per employee in Team management —
for someone with no one else to approve their purchases (e.g. an owner who
also submits a lot of his own receipts). Checked fresh from the DB inside
`approve()`, not trusted from the session/JWT payload.

## Header learning (migration 1123)

Header fields (total, GST, subtotal, date, vendor) and the accounting category are
learned **once per receipt, when it is confirmed** — approved
(`ExpenseApprovalService`, `ReceiptInboxService::approve` for emailed receipts) or
sent to accounting (`sendReceiptToAccounting`, since "Save & Send" skips approve) —
by `learnFromConfirmedExpense()` in `ReceiptLearning.php`.

- **Baseline** = what the user was shown at capture: the client echoes intake's
  `parsed` back as `ocr_parsed`, stored once in `expenses.ocr_parsed_json`
  (`storeCaptureBaseline()`, never overwritten). Intake adds
  `parsed.suggested_accounting_category` so mobile/offline saves carry the category
  suggestion too. Emailed receipts use the row as loaded before the approver's edits.
- **Idempotent** via `expenses.learning_recorded_at` — re-saves and a later send don't
  re-count. Receipts with no baseline (pre-1123, never OCR'd) are skipped, not diffed
  against a re-parse (the old behaviour, which wasn't what the user saw).
- Category is a lesson only when something was suggested and the user changed it.
- **Line items too, for receipts with a baseline:** at confirmation the captured
  items (`ocr_parsed_json.line_items`) are diffed against the kept rows
  (`lineItemCorrections()`): renamed → `line_item_name`, dropped → `line_item_noise`,
  hand-added → `line_item_missed`, one stats update. Save-time paths and
  `ExpenseLineItemService` edits then update SKU memory only, so re-saves don't
  re-count. Receipts without a baseline keep the per-save lessons below.
- `approve()` refuses a `forwarded` expense (a bulk approve used to un-send it).
- Store details: `extractVendorLocationFromOcr()` / `extractPhoneNumbers()`
  (ReceiptParser) back-fill vendor phone/website/location at intake; the vendor
  phone match compares normalised 10-digit numbers.
- Before 1123 runs, header lessons pause; nothing errors.

## Recognition by time and place (migration 1124)

- **Purchase time:** `extractPurchaseTime()` reads the printed time of day (80% of
  live receipts print one; store-hours ranges are skipped) → `parsed.time`.
- **Job:** `suggestJobFromSchedule($user, $lat, $lng, $date, $time)` matches the
  receipt's own date against that day's stops for all crews — bought during a visit
  +30, the purchaser's next stop within 3h +20 (supplies are bought on the way),
  same day +10 (needs a second signal). No receipt date → today/tomorrow vs upload time.
- **Store locations:** at confirmation `learnStoreLocation()` attaches the capture
  point to the vendor's nearest spot within 150 m (running centroid) or starts a
  `source='learned'` spot; a learned spot is used after 2 receipts. A spot carrying
  3+ different vendors is home/office/truck and is never learned or used. When the
  text names no vendor, `nearestKnownStore()` (≤300 m) does.
- **Capture:** web/Android await a fresh fix (≤4 s) and send no location from
  non-touch (desktop) devices; iOS uses the shared one-shot fix; intake reads EXIF GPS
  before stripping when the client sent none.

## AI bookkeeper (migration 1125)

`ReceiptBookkeeperService` prepares each receipt for the owner: category, asset tag
(`expenses.asset_tag` truck | equipment — one Fuel category, split for the GGOB cost
drill-down), job, subtotal/GST/PST/total and line items, each with a reason and a
confidence. Inputs: text (+ photo), captured values, the vendor's recent approved
receipts, `ReceiptBookkeeperRules` hits (owner's rules: diesel → truck, gas ≤ $50 →
equipment, EGO → equipment (soft)), the category list and time/place job candidates.
Claude Opus 5.5 over HTTP (structured JSON, effort medium, `fallbacks: "default"`),
key `ANTHROPIC_API_KEY` in secrets.php. Hard checks after the model: sums, GST 5% /
PST ≤ 7%, category list, **firm owner rules override the model**, fuel must be tagged,
the job must be a schedule candidate. Stored in `expense_suggestions`; nothing changes
an expense until the owner decides. `/crm/api/bookkeeper.php`: `?mode=status`,
`?mode=report`, POST `mode=backtest` (final values hidden, scored per field) —
`expenses.approve` only.

## Penny's desk — dashboard card + carousel

`BookkeeperDeskService` (via `/crm/api/bookkeeper.php` `?mode=stats|queue`, POST
`decide|prepare`) drives the department-heads deck on the dashboard
(`public/crm/includes/dept-heads-deck.php`, `public/crm/js/bookkeeper-card.js`,
styles in `mowology-brand.css` "DEPARTMENT HEADS DECK"; headshots `/crm/img/heads/`).
- **Decide:** writes category, `asset_tag`, job (+ property), subtotal/GST/PST/total;
  records per-field accepted/overridden in `expense_suggestions.outcome_json`
  (scorecard + worked examples); then `ExpenseApprovalService::approve()` — the
  self-approval rule still applies, and approval teaches the reader. Line items are
  shown, not changed, in this version.
- **Vendor:** Penny reads the business off the receipt (`vendor` in her schema); the
  carousel's Vendor box searches `/crm/api/vendors.php?action=search` (name/alias), or
  takes a typed new name. `decide` changes `expenses.vendor_id`/`vendor_name_raw` only
  when it is a different business (`sameVendorName` — "HOME DEPOT #7054" stays Home
  Depot); an unknown name becomes a new vendor on approval, never on a saved draft.
- **Prepare:** text-only first, photo retry only when the amounts don't add up; up to 3
  rounds of 2 per visible page view while < 5 are ready; daily cap
  `ops_settings.bookkeeper_daily_cap` (default 40).
- **Numbers:** right-first-time from real decisions (backtest until 5 exist); net
  saving only from real decisions × the Owner Freedom rate − AI cost.

### Penny's card — what's on it (2026-10-05)

- **Duplicates first:** `DuplicateReceiptService` reuses `ExpenseLookupService::findDuplicates`
  (same total to the cent, ±3 days, same vendor — the receipts page's rule) over the next
  60 waiting receipts, groups linked pairs, and holds every waiting member out of the
  approval queue and out of Penny's AI read. Removing a copy calls `expenses.php
  action=merge` (approved/sent keepers are merged with `fields: {receipt: 'keep'}` so
  they don't change). "Not duplicates" → `expense_duplicate_dismissals` (migration 1127).
  Expenses sharing one `receipt_media_id` are always paired, whatever their OCR'd dates.
- **Phone: "Keep this one"** (iOS 1.3.4, `bookkeeper-mobile.php` `mode=remove_dupes
  {keep_id, remove_ids[]}` → `DuplicateReceiptService::removeCopies`): every other waiting
  copy in the group is rejected "Duplicate of receipt #keep" (soft, never a DELETE), after
  its job/category/tag/notes/line items/photo fill whatever the kept one has empty. One
  group only, waiting copies only, all-or-nothing. When a member is already approved, only
  that one can be kept.
- **Merge with a way back (2026-11-06, iOS 1.3.89, migration 1442):** the card opens on Penny's
  verdict ("Same receipt: auth 433970 is on both." / "Same total and date. Nothing printed proves
  it either way."), her record with the vendor, the printed facts side by side (tick = match,
  highlight = differs) and the receipt she keeps (in the books, else bank-linked, else sent in
  first; "Keep the other instead" swaps). Two square buttons: **Merge** (`merge` / web
  `dupe_merge` → `removeCopies`) and **Different** (`not_dupe`). Each merged copy gets an
  `expense_merges` row; **Undo** (6 s) and **Split off** (iPhone receipt "Also on this purchase")
  call `DuplicateReceiptService::unmerge()`, which puts the copy back to its waiting status and
  takes back what the kept receipt took from it while that still waits. Penny never merges on her
  own (`AgentPolicy` `penny.merge_duplicate` = 2). Plan: `docs/plans/2026-11-05-duplicate-receipts-on-the-phone.md`.

### One photo, one expense (2026-10-07)
`ExpenseCreateGuard` in `expenses.php action=create` and iOS `expense-save.php`: a create
whose `receipt_media_id` already has a non-rejected expense returns that expense
(`deduplicated: true`) instead of inserting — a MySQL `GET_LOCK` on the media id covers
same-second repeats. Splitting one photo into several expenses on purpose will need its
own path.
- **Fields:** vendor (search + new), receipt date (MwDatePicker), category, tag, totals,
  job; line items edited in place via `expenses.php` `add/update/delete_line_item`
  (saved immediately; same learning as the receipts page), "Use Penny's items".
- **Re-check:** `?mode=recheck` — Penny re-reads one receipt with the photo; old
  suggestion becomes `superseded`. Different from the receipts page Rescan (OCR).
- **Rotate:** view only, like the receipts page lightbox (↻, R key).
- **Self-approval:** checked before anything is written; blocked → edits kept as a
  draft and the reason shown. Owner exemption: Team → Approvals.
- **Vendor strength:** `PennyBadgeService::vendorStrength` — per vendor run toward
  trusted (5 unchanged in a row), % unchanged, receipts seen; shown as "Vendors I know"
  and under each receipt's Vendor field.

### Penny's brain

`PennyBrainService::learned()` counts trusted vendors, earned badges, learned store
locations (`vendor_locations.source='learned'`), learned vendor categories
(`vendor_parse_profiles`) and `receipt_parse_lessons`. `public/crm/js/penny-brain.js`
draws shape N = units + 1 of 500 (deterministic: tetrahedron, double / twisted double
pyramids up to 90, then folded geodesic spheres of the tetra/octa/icosahedron, each
with its own seeded folds and orientation; shape N has ≥ N + 3 triangles), lights one
triangle per unit, pulses the newest and glows with right-first-time. Canvas 2D, no
library, reduced-motion aware. Also on the card: Reject with a reason, anomaly rules +
bank match in the checks, product search on item names (`link_product`).

### Penny's badges

`PennyBadgeService` (chips under her photo, from `dept-heads-deck.php`). Earned only
from real decisions (`expense_suggestions` live, accepted/edited), and lost again
when she slips, since the streaks count her most recent decisions: vendor trust (last
5 from one vendor unchanged, max 3 shown), Fuel pro (last 10 fuel calls kept), Job
finder (5 kept job picks), Tax ace (last 20 with total/GST/PST kept), 10 in a row,
and $ found to bill (`penny_questions` answered `invoice`). The closest unearned
badge shows dimmed with its progress.

## Where the truck went (job from the trail) and Penny's questions (migration 1126)

- **Trail:** `ReceiptTrailService::candidates($purchaseAt, $userId)` — materials are used
  the same day, so the job is where the crew actually went after the purchase: visits
  started (`job_visits.started_at`), truck stops (`vehicle_location_pings`, Trackimo) and
  the purchaser's phone stops (`crew_location_history`, `is_office` excluded). Stop =
  ≥5 min within 120 m → nearest property within 200 m → its job plan. These lead Penny's
  job candidates (`source: where the truck/crew went`) ahead of the schedule.
- **Questions:** `PennyQuestionService` — approved Materials / Disposal/Dump /
  Subcontractors receipts on a job, 3–60 days old, with no invoice line for that
  job/property mentioning them (−7/+45 days) become `penny_questions`; asked on Penny's
  card. Answers: `invoice` (opens `invoices/create.php?plan_id=`, counts to "found to
  bill"), `contract` / `not_billable` (never ask again for that job or contract + vendor).

## Line-item learning (migration 1115)

The parser's self-learning loop covers line items, not just header fields. Signals
and where they come from:

| Signal | Recorded by | Applied on the next scan by |
|---|---|---|
| Rename (`line_item_name`), "not an item" (`line_item_noise`), manual add (`line_item_missed`) | Review card save on every client (`ocr_name` / `removed` / `manual` flags per item → `recordLineItemCorrectionsFromPayload()`), and post-save edits via `ExpenseLineItemService` (web modal + iOS `expense-line-items.php`) | `applyLineItemLearning()` — drops noise, renames misreads (≥2 sightings); `deriveLineItemPatterns()` fills `vendor_parse_profiles.noise_patterns` / `barcode_length` which `extractLineItems()` reads |
| SKU → product (`vendor_product_skus`) | Every save records SKU→name; a product link records SKU→product | `applyLineItemLearning()` auto-links `product_id` by SKU, then by `vendor_products` name/alias; `matchVendorProducts()` step 5 links by confident catalog match |
| Purchase history (`expense_line_items` names per vendor) | — | `extractLineItems()` queues a bare line matching a known name; the LLM tier gets the list as its dictionary |
| Layout taught by Penny (`line_item_layout`, 2026-10-13): printed anchor line key → item name + where its amount sits (`learned_pattern` `{"off","idx"}`) | An approved receipt whose items came from Penny (`line_items_source = 'penny'`) and differ from the reader's → `teachReaderFromPenny()` (from `ExpenseGateHooks::learnConfirmed`) → `recordLineLayoutLessons()`; one owner approval teaches it | `parseReceiptText()` via `getVendorLineItemProfile()['layout']` → `applyLineLayout()` / `mergeLayoutItems()` — used when it adds up to the subtotal, before the quality gate (so no Vision/LLM escalation) |
| Items-sum vs subtotal (`line_items_quality`) | `assessLineItemQuality()` in `parseReceiptText()` | `ReceiptLineItemIntelligence.php`: Tesseract→Vision re-OCR, then the LLM tier, only when items don't add up; `line_item_accuracy` feeds `getVendorTesseractThreshold()` |

**LLM tier** (`app/Services/Receipts/ReceiptLlmExtractor.php`): line items only, never
header fields; runs only after Vision still doesn't add up; output accepted only if rows
sum to the regex subtotal and every name is present in the OCR text. Needs
`ANTHROPIC_API_KEY` in `secrets.php` (optional `RECEIPT_LLM_MODEL`; kill switch
`ops_settings.receipt_llm_extraction = '0'`). Results are tagged
`expenses.line_items_source = 'llm'` and flagged "AI extracted — please verify" on every card.

**No-AI recovery (2026-11-05).** Three paths fill items without OCR or a model call, and only
when the items add up to the receipt's subtotal *or* total (`LineItemFit::addsUp`, ±0.05; fuel
prints tax-in prices):

| Path | Where | `line_items_source` |
|---|---|---|
| Emailed receipts keep the items the reader parsed (they used to be dropped) | `ReceiptInboxService::fittedLineItemChanges()` on create | `inbox` |
| Penny's pending item read lands on a draft whose items are missing or wrong | `BookkeeperDeskService::autoApplyPennyItems()`, each `penny_prepare` run, even when the model is down | `penny` |
| Stored OCR text re-parsed for receipts with no items | `LineItemBackfillService`; admin `/crm/api/line-item-backfill.php` (GET dry run, POST + CSRF + `commit=1`) | `reread` |

Never on forwarded, split or product-linked receipts; money fields never change. Each write
re-checks its rule on a locked snapshot (`ExpenseGate` `locked_if`). Replay on 406 receipts:
43% → 55% adding up. Because auto-applied Penny items carry `penny`, approving the receipt
still teaches the reader the vendor's layout (`teachReaderFromPenny`).
Codex review (2026-11-05, deployed): Penny's auto-apply compares the stored lines' name, quantity, unit price and
total (`BookkeeperDeskService::lineFingerprint`, from `ExpenseGate`'s locked snapshot), so a person's edit to an
existing line is never overwritten; `LineItemFit::addsUp` fails a set with any non-numeric line amount. Live dry run
that day: Penny's path would fill 25 receipts (37 skipped as not adding up); the re-read path 34 of 119 (admin-run only).

**Reader layouts and fallbacks (2026-11-06).** Replay of the free reader on the same 406 stored receipts: 101 → 158
read right (fit now also accepts total − GST − PST when the stored subtotal is 0), none broken.

| Change | Where | Gain |
|---|---|---|
| Weigh tickets: the material line takes the printed Total Fee (the city rounds weight × rate) | `extractLineItems()` material pattern | landfill +26 |
| `TOTAL FUEL` is a fuel-pump amount; TOTAL FEE/FUEL/SALE(S), EXTRA FEE, TOTAL TENDERED and a `Deposit:` label are not items | `extractFuelPumpItem()`, `isTaxOrSummaryLabel()` | Shell +11 |
| A printed item is read once; `N Deposit ($0.20)` is an item; names and amounts printed in separate blocks are paired in order (kept only when they add up); a lone `PRODUCT` heading is not an item | `extractLineItems()`, `pairSeparatedColumns()`, `isColumnHeading()` | Chevron +15 |
| Emailed PDF invoices: `name qty [CA$]unit [tax%] [CA$]amount` rows under a DESCRIPTION/QTY/AMOUNT heading | `parseReceiptText()` invoice-table pass | web host +3, Anthropic +2 |
| Fit check falls back to total − GST − PST when the subtotal is 0 | `LineItemFit::addsUp($items, $amount, $total, $tol, $gst, $pst)` and its three callers | — |

Also: a create or money edit with a total but no subtotal saves amount = total − GST − PST
(`ExpenseGate::withDerivedSubtotal`; 77 stored receipts had 0.00, left as they are). A scanned emailed PDF
(no text layer; the cron has no Imagick) is read by Google Vision `files:annotate` (`extractTextFromPdf`).
A product picked from the vendor's list in the desktop edit modal fills what the items don't cover
(`ExpenseLineItemService::add` `fill_remainder`, `remainderLine()`: subtotal − lines, quantity from the list
price); the modal shows "Pick from <vendor>'s list" when items are missing or short. Handwritten receipts
(Lawnboy, Champion) stay unread by the reader: the pick, or the model tier.

Both review cards (web mobile + iOS) let the user rename / mark "not an item" / add a
missed item before saving; the desktop review panel does the same inline. After save,
the desktop edit modal and the iOS detail sheet edit, delete, add and link items through
the same service. `raw_ocr_json` may be a JSON Vision blob after a rescan —
`ocrTextFromStored()` recovers the text before any re-parse.

### Penny's read on the receipt screens (2026-10-13)

When Penny has a pending suggestion for a receipt, the iPhone detail and the web/Android
expense modal show it where it differs from the receipt — each field with her reason, her
items beside the receipt's, her notes — with **Use Penny's version** (through
`BookkeeperDeskService::decide()`, her items replace the reader's; approvers also approve,
crew on their own open receipt leave it for the office) and **Keep mine** (approvers; her
suggestion is closed as `kept` and not prepared again). `PennyReadService`; JWT
`bookkeeper-mobile` `mode=suggestion|penny_apply|penny_keep`, web `expenses.php`
`penny_read|penny_apply|penny_keep`. Why: Chevron #424 — the reader kept two "CRF 0.07"
lines and guessed Fuel, and her correct read was only on the desktop card.

When she has no read of a receipt yet (she prepares only some each day), the modal offers
**Ask Penny**: `expenses.php` `penny_ask` → `PennyReadService::ask()` →
`BookkeeperDeskService::askOne()` (same daily cap as her rounds, plus `LlmDailyCap`). A
**Rescan** re-reads her open read too (`ExpenseRescanService` → `recheck()`), and replaces
stored amounts that cannot be true (negative subtotal, tax at or over the total) when the new
read agrees on the total (`ExpenseRescanService::amountRepair()`). Chevron #355, 2026-10-13.

### The "Add Item" picker (2026-10-13)

`ExpenseLookupService::vendorItemSuggestions()` — this vendor's usual items first (past
receipt lines and SKU memory, ranked by how often and how lately, tax lines and header words
left out), then the vendor's catalogue (`vendor_products`), and other CRM products only on a
typed search. Web `expenses.php?action=item_suggestions`; JWT `expense-lookup?type=vendor_items`
(not used by the iPhone yet). Why: a Chevron coffee was offered Crusher Dust and Road Base.

## Line items

`ReceiptParser::extractLineItems()` parses each OCR'd product line and persists them
to `expense_line_items` (`ExpenseLineItems.php`'s `saveLineItems()`). Discount/markdown
lines (`RSN:`/`DISCOUNT`/`MARKDOWN`/`MKDN`, or a standalone negative amount) are **netted
into the most recently committed product line** rather than becoming their own item —
e.g. "Topsoil x4 $59.96" + "Discount -$14.99" persists as one $44.97 line, with
`original_unit_price` retaining the pre-discount price for a struck-through display in
the Edit Expense modal. A discount only falls back to a standalone row (flagged
`is_adjustment=1`, no CRM Product link affordance) when there's genuinely no preceding
product to net into — an order-level coupon, or the discount line is first in the
receipt. `DEPOSIT` lines always stay standalone (`is_adjustment=1`) — a container/bottle
deposit is a real separate charge, not a price reduction. Migration `1111` added the two
columns; run via admin endpoint `/crm/run-migration-1111.php`.

Note: a bare product-name line with no barcode/SKU prefix and no price on the same OCR
line is never captured as a pending item at all (a separate, pre-existing parser gap) —
if that happens, a following discount line still falls back to a standalone
`is_adjustment` row rather than netting into a product that was never captured.

**Editing a stored line item**: the Edit (pencil) button in the Line Items table calls
`ExpenseLineItemService::update()` via `action: 'update_line_item'` in
`app/Modules/Expenses/Api/expenses.php` — corrects name/quantity/unit_price/line_total
in place (re-syncing `products.current_stock` if quantity changes on a linked product).
This does **not** touch the expense header's Subtotal/Total — those stay independently
staff-verified fields, same as `add_line_item`/`delete_line_item`.

## Bank-transaction matching

`BankImportService::findExpenseMatch()` auto-matches a bank statement row to an
expense once, inline during import `commit()` — amount ±$0.01, date ±3 days,
`approved`/`forwarded` expenses only. There's no rescan afterward, so anything
that misses that single pass (receipt still `draft` at import time, amount/date
drift) stays unmatched forever unless someone attaches it by hand.

Manual attach: `BankImportService::candidateTransactionsForExpense()` /
`candidateExpensesForTransaction()` (±14 day window, includes draft/pending
expenses — a human confirms) + `attachExpenseMatch()` / `detachExpenseMatch()`.
Reachable from the Edit Expense modal's "Matched Transaction" section and from
unmatched rows on `public/crm/accounting/transactions.php` ("Find Expense
Match"). API: `app/Modules/Accounting/Api/reconciliation.php`
(`expense_candidates`/`transaction_expense_candidates`/`attach_expense`/`detach_expense`).

### Every approved debit/card receipt has its statement line (2026-10-15)

`ReceiptBankCheck` (nightly, sync-ledger cron; plan `docs/plans/2026-10-15-receipt-bank-line-check.md`). For an approved
receipt paid by debit / no method (chequing) or credit card, 2026 on, not sent to the accountant, with no line linked:
- the statement for its account doesn't cover its date + 5 days yet (PDF sections or CSV imports, joined end to end) → **waits**;
- another live receipt has the same photo → Penny notes the **duplicate** (rejecting is the owner's call);
- one free purchase line on its own account, exact amount, −3/+5 days, vendor on the statement, no rival receipt → **linked**
  (link + the line's own posting retired + activity log, one transaction) — logged as a matcher miss;
- a line exists but not clearly (name differs, another account, a transfer, already another receipt's) → Penny **notes** it;
- nothing anywhere → **back to draft** through the gate's narrow `reopen` transition (approved → draft, status + note only; its
  entry reversed in the same transaction) with a note to check card, cash, cheque or personal payment.
Penny's notes use her payment-source card (`penny_questions` kind `payment_source`, category `notice`), said once, never re-opened nightly.
First run 2026-10-15: 3 same-photo copies rejected (#372, #341, #342), 18 back to draft, 1 linked, 2 noted.

### Vendor details from receipts (2026-10-15)

`VendorDetailsService::fillFromReceipt()` runs on every approval (`ExpenseGateHooks::learnConfirmed`): the
receipt's header gives the vendor's phone, website and GST number — written only when the vendor's field is
empty — and its store (store number when the receipt says "Store", street, city, phone), matched to a known
store or added (source `receipt`; geocoded by `SupplierStopService::geocodePending`). A website is taken only
when its domain carries a word of the vendor's name (not loyalty, fuel-app or till-maker sites). The vendor
form has a GST number field. Backfill 2026-10-15: 72 approved receipts → 9 phones, 3 websites, 7 GST numbers,
13 stores added, 18 updated.

## Key files

- `app/Modules/Expenses/Services/ReceiptArchiveService.php` (+ `tests/Unit/Expenses/ReceiptArchiveServiceTest.php`)
- `app/Modules/Expenses/Cron/receipt_archive.php`, `public/crm/api/receipt-export.php`
- `app/Modules/Expenses/Services/ReceiptInboxService.php`
- `app/Modules/Expenses/Services/ExpenseLookupService.php` (+ `tests/Unit/Expenses/ExpenseLookupServiceTest.php`) — vendor/job/category/duplicate lookups shared by web + iOS
- `app/Modules/Expenses/Services/ExpenseService.php` (`update()` + `delete()`, + `tests/Unit/Expenses/ExpenseServiceTest.php`)
- iOS JWT endpoints: `app/Modules/Expenses/Api/receipt-upload.php`, `expense-save.php`, `expense-lookup.php`, `expense-delete.php`, `expense-update.php`, `expense-list.php`, `receipt-actions.php`
- iOS client: `ios/MowologyCRM/MowologyCRM/Features/Receipts/*.swift`, `Core/Models/ReceiptIntakeResponse.swift`, `Core/Offline/ReceiptQueue.swift`
- Offline replay (web): `public/crm/js/offline-receipts.js`, `public/service-worker.js` (`syncPendingReceipts`)
- `app/Services/Receipts/ReceiptParser.php` (line-item discount netting), `app/Services/Receipts/ExpenseLineItems.php` (persistence)
- `app/Modules/Expenses/Services/ExpenseLineItemService.php` (+ `tests/Unit/Expenses/ExpenseLineItemServiceTest.php`, `tests/Unit/Expenses/ReceiptParserDiscountTest.php`)
- `app/Modules/Expenses/Cron/receipt_inbox_poll.php` (+ shim `public/crm/cron/receipt_inbox_poll.php`)
- `public/crm/api/receipt-inbox-confirm.php`
- Review panel + JS in `public/crm/expenses_appstack.php`; styles `.mw-receipt-inbox` in `mowology-brand.css`
- `app/Modules/Accounting/Services/BankImportService.php` (manual matching methods, + `tests/Unit/Accounting/BankImportServiceTest.php`), `app/Modules/Accounting/Api/reconciliation.php`
- `tests/Unit/Expenses/ReceiptInboxServiceTest.php`

## Trip receipts tagged to jobs (migration 1218)

`TripAttributionService` (run nightly by `trip_runs_daily`) links the receipts on a dump or supply run to the job visited from that property that day. It sets `expenses.job_id` only when the receipt has a single purpose, and only when `job_id` is still empty. It never overwrites a job that is already there.

A mixed supplier receipt is split by its line items into `ops_trip_job_costs`. For example, mulch that is on the job's quote goes to the job, and grass seed bought for the shop stays as job-less stock on 5200. A receipt with no line items is left untagged. See `heads-shared-facts.md`.

## Receipt facts (migration 1227)

`ReceiptFactsService` keeps what is printed on a receipt in `receipt_facts`, one row per expense: the printed date, the till time (or a scale ticket's Time In and Time Out), the ticket, invoice or transaction number, the card's last 4 and brand, the terminal and the store number. The facts are parsed whenever OCR text is saved. The `penny_prepare` cron also runs a backfill batch every time it runs. The batch parses up to 40 receipts. It queues receipts that were never OCR'd but have a photo for the OCR worker, with at most 40 a day. When a queued job finishes, its text is copied onto the receipt. An approved receipt gets only the text. A waiting receipt also gets its empty total, date and vendor filled in. You can run a batch on demand at `/crm/api/receipt-facts.php` (admin only).

The facts are used in four places:
- **Duplicates.** Two receipts from the same vendor with the same ticket number are the same receipt. A different ticket number or a printed time 2 or more minutes apart means two receipts, and the pair is remembered as not a duplicate.
- **Bank matching.** A matching card last 4, printed date or printed time raises the candidate's confidence and adds a reason. Nothing is matched automatically from them.
- **Otto's stop evidence.** The stored times are read first.
- **Penny's card and the receipts page.** These show a short facts line.

Job attribution (`ReceiptTrailService::forReceipt`) uses the evidence in this order:
1. The printed time, then where the truck went next that day.
2. The photo's GPS, within 150 m of a client property.
3. The truck's next client stop within 3 h of the photo, on the same day.

It never guesses from the start of the day. Times outside 06:00–21:00 are flagged.

## Statements check (migration 1231)

`StatementCoverageService` answers "is every bank and card statement in?". It walks each account's running balance, which is kept on every imported line (`raw_line` in `bank_import_rows.raw_row`: the last CSV column after the amount, or the second of two trailing amounts on a PDF line). Each balance must equal the one before plus or minus the line. A balance that does not follow is a gap, reported with its dates and the missing amount ("TD chequing: 12–19 Feb, $1,240 missing between balances"). A line that follows a balance of its own is another account printed on the same statement, not a gap. An account whose lines carry no balance falls back to weaker signs: 14 or more days with no lines, or a month with less than half the usual count ("possible gap").

`bank_statement_accounts` lists the statements expected every month. It is seeded from every account that has had an import, plus the credit card accounts, which are expected even if never imported. The owner can rename a row, switch it off, or set the statement closing day on the bank import page.

The `penny_prepare` cron computes the check at most once a day and caches it in `ops_settings` (`penny_statements_check`). An import or an undo drops the cache. Penny's card shows a Statements strip. From the 3rd of the month, each expected account whose last-month statement is not in becomes a Penny brief item on the Action Board. Lines that the import preview found already in the CRM, and that were left unticked, are now counted in the session's `duplicate_count`.

## Label photos and receipts → products (migration 1225)
- **Label mode** of the capture (web/Android "Label" chip → `label-capture.js` → `/crm/api/label-products.php?mode=capture`; iOS Receipt|Label toggle → `/api/expenses/label-upload`): same upload + OCR as a receipt, flagged `media_assets.context_type='label'` + `label_captures`. **Never an expense.**
- `LabelReaderService` reads the text for free; `ProductProposalService` makes a card: Penny for products (match by SKU, then name; same-day ±1 receipt line gives cost, qty → stock, vendor), Otto for machines (equipment by serial/model; purchase receipt by model on a same-day line).
- **Every receipt source feeds products**: `saveLineItems()`, `ExpenseLineItemService::add/update`, the email inbox (parsed lines in `raw_ocr_json`) and a backfill (120 days, 10 receipts per `penny_prepare` run; admin `mode=backfill`). Unlinked lines → link to a product (+ cost update, + stock on tracked products via `ExpenseLineItemService::link`) or a new product when it carries a SKU or was bought on ≥ 2 receipts from the vendor. Fuel, meals, fees, taxes, deposits, delivery and cheap one-off tools are skipped. One card per product-to-be; each line is proposed once (`product_proposal_lines.line_ref`); "Not now" sticks.
- Add writes through explicit column lists — never `api-products.php` save-product (prod's copy is behind the repo). Label photos go to `products.label_media_id`; `image_url` is set only when the product had no picture, with `photo_marketing_ok = 0` (Mia may not use it until Tim ticks it).
- Care: storage / safety lines are copied from the label only (`products.care_notes`); nothing is invented. Otto's card lists them with SDS links (Tim pastes the link). Service intervals stay Tim's numbers — "Ask Otto to read the manual" (`OttoManualService`, Claude on click, `otto_manual_daily_cap`) only proposes, quoting the page; each is confirmed before it's written.

## One gate for every expense change (migration 1233)

Every write that changes an expense goes through `ExpenseGate::apply($expenseId, $changes, $actor, $source, $opts)` (`app/Modules/Expenses/Services/ExpenseGate.php`): the desktop modal and receipts page (`expenses.php`: create, update, reassign job, merge, re-scan, line items, approve / reject, delete), Penny's card (`BookkeeperDeskService::decide`), the iOS endpoints (`expense-save.php`, `expense-update.php`, `expense-delete.php`, `expense-line-items.php`, `receipt-actions.php`, and `bookkeeper-mobile.php`, which wraps the card's services and keeps its request / response shapes), the receipts@ inbox (create, approve, dismiss), the bank desk (category alignment), trip attribution (tagging a single-purpose receipt), duplicate clean-up, receipt facts (finished OCR) and send-to-accounting. The gate:

1. validates: the date, the amounts; a status can only close (approved, rejected, forwarded, cancelled) through the audited transition that owns it; a receipt sent to accounting keeps its money;
2. writes only the fields that changed (plus line items, one line, or a split by line);
3. records `expense_change_log`: who (`actor_user_id`, `actor_kind` user / penny / system), where from (`source`), which fields, before and after;
4. re-reads the printed facts and re-runs the duplicate check;
5. teaches Penny once per change (`ExpenseGateHooks`): capture baseline and line-item lessons on a save, a single line's rename / add / remove lesson, header lessons on approve or send (`learnFromConfirmedExpense`), the owner's split (`expense_split_lessons`), and a bank rule when a person re-categorises a receipt that a bank line carries (never from the bank desk itself);
6. keeps the books append-only: a posted receipt whose books fields change is reversed and posted again; one rejected, cancelled or deleted after posting is reversed. The re-post or reversal runs in the same transaction as the change, strictly: if the books can't follow, nothing is saved (2026-10-13 inside a caller's transaction; 2026-11-05 always — there is no repost runner for amounts or status). Line edits follow the header rule (`ExpenseService::editBlockReason`: an approved receipt is the office's), and a review-panel rescan only reads a photo the user may open.

Writes deliberately outside the gate (none touches money): `saveLineItems()` (called only by the gate), the learning bookkeeping columns in `ReceiptLearning.php`, a line's product link (`ExpenseLineItemService::link`), `overhead_item_id` (`api-cost-factors.php`) and `purchase_task_id` (`tasks.php`). `ExpenseGateCallersTest::test_no_expense_write_outside_the_gate` fails when a new one appears.

## Split a receipt by line (migration 1233)

A mixed receipt (Lawnboy #412: seed for shop stock, mulch for Oakridge Gardens) is split in `expense_line_allocations`, one row per line: job (`job_plans.id`), category, For tag, stock flag, and its share of the money — net (the line; a difference from the receipt's net is spread by size), GST (by net), PST (only on the taxable lines: the owner's tick, else the one set of lines whose net × 7% is the printed PST, else spread). The shares always add up to the receipt.

- **Penny pre-fills** (`ExpenseSplitService::propose`): what the owner did with that vendor's line before; diesel → Fuel for the truck, gas ≤ $50 → Fuel for the equipment; food or drink → Meals; a line on a candidate job's quote → that job (the receipt's job, Penny's, the trip it was bought on, that day's visits); a product that tracks stock → shop stock; else the receipt's own category and job. Her card shows the split switched on when the lines go to different places; the edit modal shows it off until switched on.
- **Books:** `LedgerService::postExpense` picks the split up by itself (the nightly sync and the repost runner need no change): one debit per share with its job, GST ITC for what can be claimed (a Meals share at the GST report's ITC rate, the rest is cost), PST in cost, the total to the funding account.
- **Job costing:** a share's job cost is net + PST + GST not claimable — Oakridge carries $80.00 of mulch (its $4 GST is an ITC), stock carries $128.40 of seed. `AccountingService::getJobProfitability` swaps the whole receipt for the job's shares; `TripAttributionService` uses the shares instead of guessing from the quote and never tags a split receipt whole; the GST report counts a split by its shares.
- **UI:** `MwExpenseSplit` (`public/crm/js/expense-split.js`, see `COMPONENTS.md`) on Penny's card and in the edit modal; `GET /crm/api/expenses.php?action=split&id=N`.

## Paid personally (owner) — 2026-10-13
Payment method `owner_paid` ("Paid personally (owner)"): a business purchase paid with the owner's own card or
cash. The receipt's entry is funded by 1300 (shareholder loan) — it reduces what the owner owes the company — and
keeps its GST credit. Example: Amazon business orders on Tim's personal Visa …1023 / TD cards.
Also on the iPhone pickers (2026-10-14). Month-close names open receipts on no bank or card line and points here.

## Personal (shareholder) — 2026-10-19
The opposite of "Paid personally": a PERSONAL purchase on a business card or account (lunch for the family,
groceries). The receipt window's **Personal (Tim Schofield)** button, with other shareholders in its menu
(`payroll_shareholders`: Tim = 1300, Katrenna = 1302), sets category Personal + `expenses.shareholder_account`
(migration 1376) through `ExpensePersonalService` → ExpenseGate, closes the window, then opens Penny's approve window.
Books: the WHOLE receipt goes to the shareholder's account, no GST claimed back (`LedgerService::isShareholderAccount`,
1300–1309, also per split share); a Personal receipt never takes the category map's account
(`LedgerSyncService::personalAccount`). Left off the GST return and Penny's desk GST count
(`GstReportService::withoutPersonal`). An approved receipt marked Personal is reversed and posted again.

## Receipt images in lists — thumbnails (2026-10-14)
The list used to load each full phone photo (median 1.6 MB) for a 32 px box. `serve-receipt.php?id=N&thumb=1`
serves a 320 px JPEG made once by `ReceiptThumb::ensure()` (GD) and cached in `/uploads/receipts/thumbs/` (denied to
direct HTTP, like the originals); the list API returns `receipt_thumb` and `receipt_kind` (image | pdf | email) and
loads thumbnails lazily. The lightbox still opens the full photo.

## Emailed receipts (the email itself) — 2026-10-14
`ReceiptInboxService::ingestEmailBody()` now registers the saved email as the receipt (`media_assets`, `text/html`).
Before, the file was written but never linked, so the receipt showed no image. It is served sandboxed
(`Content-Security-Policy: sandbox`) and shown in a sandboxed iframe in the modal; the list shows a mail icon.

## "Use Penny's version" never approves — 2026-10-14
It puts her read on the receipt as a draft; a person checks it and presses Approve (Tim: "sometimes not all of it is
correct"). `PennyReadService::apply()` always calls `BookkeeperDeskService::decide(..., approve: false)`.

## Penny learns from your corrections (2026-10-14)

- When Penny prepares a receipt she now sees your past corrections for that vendor (category, For
  tag, job, and why you rejected one) and her own track record for it ("category 5 of 6 right").
  Bulk clean-ups and misread vendor names are never shown to her.
- **Vendor by vendor:** her card groups waiting receipts by vendor, biggest group first. Fix one and
  she redoes that vendor's other waiting receipts. A single fix is applied only to receipts like the
  one you fixed (a coffee at Chevron is Meals; the fill-ups stay Fuel). The same fix twice is how
  you book that vendor.
- Rejecting a receipt on her card teaches her: the reason you give is kept as a lesson.
- A part-number name (SKU → item name) is trusted after two approvals of the same name.

## The reader relearns a vendor (2026-10-15)

When Penny's line items are accepted over the reader's and the receipt is approved, the reader learns the
vendor's layout (`teachReaderFromPenny`). It now also queues that vendor (`ReaderRelearnService`): the
`penny_prepare` cron (every 15 min) rescans 3 of its waiting receipts per run — draft / pending approval,
with a photo, whose items are missing or don't add up, never ones a person edited — once per lesson, writing
only while the receipt is still waiting and never repairing amounts. When none are left, Penny re-reads the
vendor's receipts. Column headings read as items ("QTY PRICE AMOUNT") are dropped by the parser.
Penny's card shows **Items read**: this week's photographed receipts whose items add up, beside last week.
Handwritten receipts (Lawnboy's date) can't be learned this way — see the date check backlog.

## Handwritten dates (2026-10-15)

`ReceiptDateCheck` runs after a receipt is created or its date / total changes (gate hook) and nightly for
flagged receipts (`sync-ledger`). A waiting receipt dated more than 30 days before its upload, or more than a
day after it, is doubted. If exactly one unmatched bank purchase names the vendor at that amount, dated 3 days
before to 6 days after the upload, and no other waiting receipt of the vendor has that amount, the receipt takes
the line's date. Otherwise a fresh single upload is flagged `DATE_UNREADABLE` (Penny explains it); batch scans
(5+ by one person within the hour) are old on purpose and never flagged. The scanner's fallback for an
unreadable handwritten date is visible as a cluster: ten Lawnboy receipts dated Apr 2.

## Teaching and the phone's own text read (2026-10-28)

- **Who teaches:** an owner's or manager's phone/web save of a scanned receipt (`pending_approval`) teaches the reader at once (`learn_now` → `learnFromConfirmedExpense(..., allowPending)`); the desk's approval then confirms it or overturns the fields it changed (`amendPhoneLessons`, migration 1406 `expenses.learning_snapshot`). Crew captures never teach.
- **Header ladder** (`runHeaderLadder`) runs in intake, the queue, rescan and the email inbox: rules → learned vendor layout → AI for missing/inconsistent total, date, tax.
- **Phone text scan:** the apps send `client_ocr_text` / `client_ocr_engine` (`apple_vision`, `mlkit`) with the photo. `ops_settings.receipt_device_ocr` = `off` | `shadow` (default; Vision reads, agreement logged to `receipt_ocr_compare`, migration 1407) | `on` (a device text that parses to a complete header replaces Vision; 25% spot-checked against Vision). Report: `scripts/prod-run.sh scripts/ocr-compare-report.snippet.php`. Code: `app/Services/Receipts/DeviceOcrCompare.php`.
- **Line boxes + edge crop (2026-11-06, iPhone 1.3.85, Android 2.2.9):** the apps also send `client_ocr_lines` — JSON `{"v":1,"image":{"w","h"},"lines":[{"text","x","y","w","h","deg"}]}` (0–1 fractions, top-left origin, `deg` positive when the right end is lower). `cleanDeviceOcrLines()` validates them; `parseReceiptText()` given `['device_lines' => …]` (`deviceOcrRaw()`) builds rows with `reconstructLinesFromDeviceBoxes()` for line items, so a Chevron slip read as a block of names then a block of prices still pairs them. Headers (total, GST…) still come from the plain text. Before upload the iPhone crops and straightens the photo to the receipt's edges (`ReceiptPhotoPrep.swift`, Apple's document segmentation) and shows "Hold flat, fill the frame" (Retake / Use this photo) when it is blurry, at a steep angle or small in frame; Android uses the ML Kit Document Scanner (switch `android.receipt_doc_scanner`, default off) and the same blur check.
- **AI line-item step with the photo (2026-11-06, switch `ops_settings.receipt_llm_image`, OFF):** `extractLineItemsWithLlm()` can attach the receipt photo/PDF (`receiptLlmFileBlock()`: upright, ≤1568 px, memory-guarded; a 4xx retries text-only). Backtest on 21 failing receipts: identical verdicts with and without the photo at 2–5× the tokens, so it stays off. The real blocker is the gate's reference subtotal (misread by the rules on 6 of 12 rejections, where the AI's items match the approved amount) — see `docs/plans/2026-11-06-receipt-ai-sees-photo.md`.
- **Round 2 (2026-11-06, live):** a receipt that names no tax anywhere reads GST 0.00, subtotal = total, `gst_source` 'exempt' (`receiptPrintsNoTax()`; was a 5% guess — City of Vancouver landfill). The AI line-item step also accepts items whose sum is printed under a SUBTOTAL label (`receiptLlmSumPrinted()`) and turns printed bottle deposits into one Deposit row (`receiptLlmPrintedDeposits()`). Replay: GST 61% → 70%; AI backtest 10 → 15 of 22. Plan: `docs/plans/2026-11-06-receipt-reading-fixes-round-2.md`.
- **iPhone 1.3.87 (2026-11-06):** receipts use Apple's document camera (`DocumentCameraPicker`: live edge outline, move-closer / hold-still, auto-capture, cropped page; labels and unsupported phones keep the system camera). Review pins the receipt at the top (`ReceiptZoomView`: opens at the receipt's width, pinch / drag / double-tap; shrinks while the keyboard is up); swipe-to-dismiss is off on Review (Cancel only). Plan: `docs/plans/2026-11-06-receipt-camera-live-guides-and-viewer.md`.
- **The system does what was fixed by hand (2026-11-06, live):** (1) a receipt dated in a closed year files itself and traces to its one exact-amount bank line (`ClosedYearReceiptTrace`, run by the gate after a save or new text read; link + file in one transaction; Penny's filing teaches nothing; no line or several → waits). (2) A guessed GST on a receipt that prints a PST line the rules missed → the AI header step reads subtotal/GST/PST under their labels, kept only if they add up; the AI item step then re-reads against that subtotal. "Goods Total" is a subtotal label. (3) A commons phone / web-domain match counts only when the paper names the vendor (`VendorIdentity::namedOnPaper`: name, alias, or its first two real words); `publishLesson` learns phone / domain / GST number only from a paper that names the vendor. Proof: #533–#538 re-read by the system match the hand fixes. Plan: `docs/plans/2026-11-06-receipts-system-handles-what-was-fixed-by-hand.md`.
## Receipt lines ↔ the shared catalogue — 2026-10-19
Each saved line of a Materials / Tools/Equipment / Repairs receipt is matched to the SHARED product catalogue by
itself (`ReceiptCatalogService`, migration 1378, runs after every save via `ExpenseGateHooks::catalog`):
a learned link (this vendor's SKU, then its wording: `catalog_aliases` `rcpt:<vendor key>:sku:` / `:n:`) → an exact
barcode (12–14 digits only — store SKUs are not barcodes) or name key → the same words as one product → a clear
most-alike product is ASKED ("Is this …? Yes / No / another one") → else "Add to catalogue". Sizes are words
("20in", "4x8"): another size halves the score, a size on one side only is asked, never linked.
Fees, totals, labour and generic nursery lines ("Annuals 6 Pack") are `skip`. The catalogue only grows on the
office's "Add to catalogue" tap — never from OCR by itself. Every answer is taught (shared across tenants, prices
stay private): Yes/another one/Add teach the SKU + wording; "No" is remembered for that wording (`_not` aliases);
a correction to another family moves the key. Corrections are Penny lessons (`catalog_product`). Renaming a line
resets its link. Office only (crew see links read-only). Backfill 2026: 54 receipts, 1 linked, 12 asked, 57 to add.

## GST that can't be right; PDFs; foreign currency — 2026-10-19
- `ExpenseGate::taxCheck`: GST above the total, or above 15% (highest HST) of the pre-tax amount, is impossible —
  a person's edit is refused; a NEW receipt (phone / email / desktop capture) is kept as a `GST_WRONG` draft so a
  capture is never lost; approving / sending it is refused for everyone. Above the company's own rate
  (`TaxEngine::gstRate`) but possible (out-of-province HST) → `GST_CHECK`, saved. RiskExplainer explains both.
- Scans from the cron: `ReceiptOCR` calls Google over curl (`receiptOcrHttpPost`) — the CLI had no https stream
  wrapper, so every scheduled scan read nothing (Oct 7–19).
- Penny reads a PDF bill as a document (scanned PDFs have no text layer and were never read).
- `ReceiptFactsService::fillFromOcr` never copies a total from a foreign-currency bill (USD / GBP / EUR, or a US/UK
  seller not saying CAD): those are booked in CAD from the bank / card line.

## Approving links the bank line (reconciliation) — 2026-10-20
On approval the gate links the receipt to its ONE unlinked statement line with the exact amount (`ExpenseGateHooks::linkBank`);
the nightly posting books the receipt and retires the line's own entry, so the purchase counts once. Owner-paid receipts
expect no line. Anything less certain stays a suggestion in the receipt window. Without this, approved receipts and their
unlinked lines were both booked: chequing was $973 under the bank at Sept month-end; linked, $10.

## Review receipts — the review layer (2026-10-20)
`/crm/receipts-review_appstack.php` (button "Review receipts" on Expenses; expenses.approve). Every waiting receipt with
its evidence — Penny's read of the PRINTED total vs the saved total, the bank line (linked / one exact match / none),
Penny's category, GST (taxCheck), photo — grouped by vendor, biggest first; only flags that need a look. The person ticks
each receipt they checked; **Approve checked** approves only those (ExpenseApprovalService + Penny's decision, as on
her card), never a receipt no longer waiting and never a suspected copy. Suspected duplicates: the keeper — approved and
bank-linked > approved > linked > has a photo > oldest (ReceiptReviewService::keeperOf) — on a green background above its
copies; **Merge into #keeper** = DuplicateReceiptService::removeCopies (refused unless one duplicate group now); **Not a
duplicate** dismisses every pair the copy is in. Ittai v1.2: ittai-review.css (tokens only) via $extraHead, receipt-review.js.


## Desktop job strip (Ittai design, 2026-11-10)

With the `it_design` cookie on, Penny's pages (Invoices, Payroll, Accounting, Expenses, …) show a job strip across the
top of the content when two waiting receipts look like one purchase: the facts along a horizontal rail with the iPhone's
discs (same / differs / missing), the two receipts, **Merge into #kept** (filled), **Different, keep both** (outline),
the Ledger anchor, "1 of N" and Skip. Shown only to the owner with `expenses.approve`, only when there is something to
do. `app/Modules/Expenses/Services/PennyJobAdapter.php` shapes `DuplicateReceiptService::presentGroups()` into a generic
job; `public/crm/includes/ittai-job.php` prints it; `public/crm/js/ittai-job.js` posts the same `bookkeeper.php`
requests as the web Penny card (`dupe_merge`, `not_dupe`, `unmerge` with kind `undo`), with Undo for 6 s after a merge.
Skip writes nothing. The cheap gate is two waiting receipts with the same total within three days — not Penny's
"possible twin" questions, which cover approved receipts only.

**2026-11-10 later:** the strip's comparison is the phone's table kept vertical (kept left, waiting right, the spine down the
middle with each disc on the line at its row, the gold confidence triangle at the top where the line from Penny's card
arrives). Beside the decision, `ExpensePulseService` draws the one picture a solo operator needs: six months of approved
spend with this month marked, and the quarter's GST on receipts to claim. Above both, on every shell page, Kaname's space
(`includes/ittai-kaname-space.php`): her count, her line, the way to her brief.

**2026-11-10, after Tim's appraisal:** the approval triangle is as whole as Penny's record with the vendor
(`PennyJobAdapter::sure()` from `presentGroup()`'s `record`): a broken outline until she has called the vendor once,
a closed outline while the record is short or blemished, solid gold once she has been right four or more times and
never wrong. The frame opens on its right and funnels back onto the rail before the Ledger (the split becomes one
line again); rail, frame and feeder are a step darker than the hairline; the matching value below the rail is dimmed
so the one difference reads first. The head card is the row enlarged: face, name, role, nothing else. Yui's statement
greeting follows the chosen address (`ittai-job-yui.js` `greet()`), after a draft greeted Candace while addressed to Sandra.

**2026-11-10, Kaname's band:** her space moved from a card at the top of the page into the fixed top bar
(`includes/ittai-kaname-band.php`, `KanameBandService`): her face and count, then ONE subject at a time — the newest
of the last 24 h of `charlie_alerts` (what `CharlieUrgentService` already decided was worth an interruption), else her
line — a "+N" for further alerts, and a face chip for each head whose ready state is approval or blocked. The one
search is top right beside Clock In and Receipt; the sidebar search box is gone. A head click opens her first page
(Penny → Invoices) with her job strip ready; her card is pinned there.

## Snap an invoice (2026-11-29)
Penny reads an invoice the owner already has (a supplier's, or one they issued) and proposes services for the Services list.
`InvoiceReader` (Sonnet; `ops_settings.invoice_reader_model` to change) reads 1-6 photo/PDF pages; `InvoiceLearnService` stores one
pending row in `invoice_learn_batches` (migration 1465; pages in the deny-all `uploads/invoice-learn` folder; `client_key` makes a
retried upload one row) and, on confirm, adds only the kept rows through `ProductQuickAddService`. It never creates an invoice, a
payment or income. API `POST/GET /api/expenses/invoice-learn` (JWT, `billing.edit`). Android: Add > Snap an invoice. Owed: iPhone,
a web "From your invoices" page, the emailed-invoice route, unit inference, and a check on photographed paper invoices.

**Snap an invoice, how it holds together (2026-11-30, commits `d344547c9`, `088a227b4`, `6e3d8ff1d`; migrations 1465, 1466; live):**
- **One reader at a time.** A batch is claimed with `claim_token` (`pending/failed` -> `reading`); only the holder writes the result. A stalled read is taken over after 300 s and the old one can no longer overwrite it. Confirm claims the same way (`ready` -> `confirming` -> `confirmed`) and re-checks its claim before each service written; a repeat confirm returns the first answer.
- **Limits.** 6 pages (a PDF counts every page; `pdfPages()` unpacks compressed object streams, and a PDF it cannot count is refused), 10 MB a page, 24 MB in all, 20 reads per person per day (`invoice_learn_usage`, one `UPDATE ... WHERE used < limit`; retries of old batches count).
- **Photos.** Deleted once read, confirmed or discarded; unread or failed ones after 7 days, unconfirmed proposals after 30. Expiry has no cron: it runs on every upload and every open.
- **A failed read** answers `success:false` with the batch and a plain error (`plainError()`); the phone treats it as a failed read, not a retry.
- **Kaname.** While any batch is `ready`, Penny's brief carries one quiet item (`penny:invoice_learn_ready`, `PennyBriefAdapter` via `InvoiceLearnService::briefItems()`); Android's button opens the screen in the app.
- **Offline.** Android queues the photos on the phone (WorkManager, linear 30 s retry, a new snap replaces a request waiting out its delay) and sends when there is signal; reading and review need signal.
- **Trap.** A business whose database lacks an older hand-run migration stalls at the first failing file and never gets later ones: 1434 was adopted into `SchemaUpdater::ADOPTED` for exactly this (2026-11-30).
