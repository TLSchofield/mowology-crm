# Plan: "books closed before" per business, file-for-the-record, and an accountant's year view

Status: APPROVED by Tim 2026-11-27 for decisions 1-6 (decision 7 waits for step 0, U4). Step 0 (read-only research) goes first; nothing else is built until its addendum is read. Written with the `penny-bc-bookkeeping` skill loaded.
Trigger: on the tablet walk, Tim approved a receipt dated 2025-04-07 on the rehearsal tenant (samtest) and the server refused it
("dated 2025-04-07, in a year that is already filed ... your 2025 books"). That rule belongs to Mowology, not to every business.
Tim's direction (2026-11-27): "closed for Mowology, maybe not for a late-filing new tenant" and "they may want to backtrack their
receipts logged in case of audit for their accountant".

> **Step 0 done 2026-11-27: read `docs/plans/closed-books-step0-addendum.md` before this plan.** It changes step 1 (the LEDGER also refuses pre-2026 postings with a second constant, `LedgerService::FY_START`, silently skipped by the nightly sync), keeps `status = rejected` for filed receipts with a new `filed_mode` marker, answers decision 7, and splits the purge acknowledgement into its own small plan. **Tim approved all three on 2026-11-27:** (1) `LedgerService::FY_START` and the other same-date readers move to the one resolver, lifting §5's "no ledger change" line for that guard only, proven by unit tests and a golden replay of Mowology's 2025 and January 2026 postings; (2) the `filed_mode` marker with `status` staying `rejected`; (3) the purge acknowledgement is its own small plan (`docs/plans/receipt-archive-acknowledgement-plan.md`, to be written). Build order: steps 1-3 first (resolver, Mowology's explicit date, neutral wording), each proven identical on Mowology before step 4.

## 1. What is true today (checked in code this session)

| Fact | Where |
|---|---|
| One global constant `ExpenseGate::CLOSED_BEFORE = '2026-01-01'` | `app/Modules/Expenses/Services/ExpenseGate.php:78` |
| Used in 7 places: the gate refusal (`closedYearProblem`, :142-147; the apply guard, :239-240; :434), `ExpenseApprovalService::fileAsBooked` (:105-131), `ClosedYearReceiptTrace` (:56, :66), `PennyReceiptJobAdapter` (:90) | grep `CLOSED_BEFORE` |
| A SECOND constant with the same date: `StatementCoverageService::OPEN_FROM = '2026-01-01'`; its `openFrom()` already moves later when the ledger has locked all 12 months of a year (`accounting_periods`, status 'locked') | `StatementCoverageService.php:46, :343-358` |
| The refusal text and the filing reasons hard-code "already in the 2025 books" | `ExpenseGate.php:141`, `ExpenseApprovalService.php:128-129` |
| "File it, nothing booked" already exists: `fileAsBooked()` sets the receipt aside (`status = rejected`, reason `Filed: ...`), keeps the photo, teaches the parser, posts NOTHING; Penny's `ClosedYearReceiptTrace` files only when exactly ONE bank line matches (3-day window), default `closed_year_autofile = propose` | `ExpenseApprovalService.php:100-140`, `ClosedYearReceiptTrace.php` |
| Penny's one-tap question `file_closed_year` exists on the web card only; iPhone and Android are "not built" | `references/surfaces.md:37`, `PennyQuestionService.php:364` |
| Phone receipts never auto-file for the owner: `expense-save.php` forces `pending_approval` and never reads `can_approve_own_expenses` (approval is separate) | `app/Modules/Expenses/Api/expense-save.php:61-63, 142` |
| The mobile Approve goes to `receipt-actions.php` and refuses 4xx with a reason; the Android app hid that reason and queued the refused action | tablet walk, `receipt-actions.php:215-216` (the app fix is with the android-receipts session, not part of this plan) |
| The archive job emails a ZIP of confirmed receipts and DELETES the originals after `receipt_archive_after_days` (90), keeping a thumbnail | `ReceiptArchiveService`, memory `project_receipt_archival_export` |

Known traps this plan must respect (traps.md, Decision-Log):
- 2026-11-06: a 2025 receipt is filed and traced to its bank line, never approved as a new expense, never called a duplicate unchecked.
- 2026-11-08: filing removes an expense from the books with nobody looking, so Penny asks first (`propose`), then earns `auto`.
- 2026-11-10: linking a bank line to a receipt dated before the ledger's first month moves the month off the bank; never do it.
- Jobber lesson: no re-recorded income.

## 2. The change, in plain words

1. **"Books closed before" becomes a setting of each business** with ONE reader (`ClosedBooks::before()`), instead of a constant in 7 places plus `OPEN_FROM`.
   - Mowology: 2026-01-01, exactly as today. Nothing changes for Mowology.
   - A new business: **empty = nothing is closed**. A late filer can approve a receipt from any year and it books normally.
   - If the ledger has fully locked a year (`accounting_periods`), that also closes it, as `openFrom()` already does.
2. **Two ways to deal with a receipt from a closed period** (when a close date is set):
   - **Book it** (only when the owner or accountant has not closed that period; the normal approve path).
   - **File for the record**: keep the receipt and photo, post nothing, say so honestly. `fileAsBooked()` already does the filing; what is new is that a person can choose it from the phone/web with no bank line, and that the wording says what happened: "Filed for the record. Nothing was booked." (not "already in your 2025 books", which is only true when a bank line was traced).
3. **A by-year view for the accountant**: receipts grouped by year with photo, vendor, totals, tax and how each was dealt with (booked / filed for the record / traced to a bank line), exportable.

Penny states what happened. She gives no advice about whether a business should book a prior year (that is the accountant's call: "confirm with the accountant" in the wording where it matters).

## 3. Unknowns, and how each is settled (cheapest first)

| # | Unknown | Settled by | Before building? |
|---|---|---|---|
| U1 | Does posting a receipt dated in a past year, in a business with NO locked periods and no ledger months before today, work? (trap 2026-11-10: dates before the ledger's first month) | A rolled-back preview on samtest through `scripts/prod-run.sh` (post a 2025 receipt, read the journal rows, roll back). No commit. | YES, step 0 |
| U2 | Where does Mowology's "closed" really come from: setting, or locked `accounting_periods`? What do its `accounting_periods` rows say? | Read-only query on production (`prod-run.sh`), and read `LedgerSyncService` / lock code. | YES, step 0 |
| U3 | Marker for "filed for the record": reuse `status = rejected` with a `Filed:` reason (the current hack: rejected means "set aside"), or add `expenses.filed_mode` ('traced'/'record')? Many readers filter on status and reason text (known failure 2026-11-08: a receipt went to rejected with "Filed:" right after its save). | `graphify touches ExpenseGate::apply` and a grep of every reader of `rejection_reason LIKE 'Filed%'`; decide from what breaks. Recommend the column (query-friendly; reasons stay prose). | YES, step 0 |
| U4 | Do originals survive for the accountant's year view? The archive job deletes originals about 90 days after confirmation (a thumbnail stays, the ZIP was emailed). | Read `ReceiptArchiveService` and `serve-receipt.php`; decide whether filed-for-the-record receipts are exempt from the purge, or the view shows the thumbnail and says "original emailed on <date>". | YES, step 0 |
| U5 | How many other places hard-code 2025/2026 (chart, reports, `OPEN_FROM` consumers, importer for new tenants, `PennyReceiptJobAdapter`)? | `graphify touches` for each constant and `grep -rn "2026-01-01\|2025" app public/crm`. | YES, step 0 |
| U6 | New tenants that import history (QuickBooks, Jobber-style): can book twice. Does the importer know a close date? | Read the importer entry points; plan a warning or a prompt "set the date your imported books end", not a block. | Plan only, build later |
| U7 | Should a business without a close date see Penny's `file_closed_year` question at all? | Follows from the design: no close date means no closed receipt, so no question. | No |
| U8 | iPhone behaviour for a refused approve and for the new "File for the record" action | `ios/` receipts code, parity table in `surfaces.md`. | Step 4 |

If U1 shows that old-year posting misbehaves for a business with no history, the default for new tenants must stay "ask" (offer file-for-the-record) instead of "book", and this plan changes before anything ships.

## 4. Steps and how each is proven

0. **Read-only research** (U1-U5). Output: a one-page addendum to this file. Nothing changes.
1. **`ClosedBooks::before(PDO)`**, one function: setting `books_closed_before` (ops_settings), locked years from `accounting_periods`, empty means open. Route all 7 `CLOSED_BEFORE` uses and `OPEN_FROM` through it. Per-request cache. *Proof:* unit tests on the pure function; a GOLDEN REPLAY on production data (read-only): run the last 90 days of receipts and every 2025 receipt through the gate before and after the change on Mowology; the outcome must be identical for every row.
2. **Mowology keeps its date explicitly**: set `books_closed_before = 2026-01-01` for Mowology only, through `prod-run.sh` (preview, then `--commit`), NOT in a migration (migrations apply to every business). New tenants get no value. *Proof:* a fresh `TenantProvisioner` tenant has none and approves a 2025 receipt in the rolled-back preview.
3. **Neutral wording**: the gate refusal and filing reasons come from one place and say what is true ("dated in a period that is closed", "Filed for the record. Nothing was booked." vs "Filed: traced to its bank line"). No trade words, region-aware date format (regions skill). *Proof:* tests on the strings; copy review with Tim.
4. **File for the record, person-initiated**, from the phone and the web: server action beside `receipt-actions.php` (`file_record`), the app offers it ONLY when the server's refusal says the period is closed (the server returns a machine code, not just prose), the dialog says what will and will not happen. Android and iPhone in the same release. *Proof:* a test per action; a recorded response from samtest (preview) for each path; a device walk.
5. **Accountant's by-year view and export** under Penny's books: grouped by year, with photo or thumbnail, how each was dealt with, CSV/Excel first (the earlier "Excel export" item), photos as a ZIP later. Read-only for the accountant role. *Proof:* a real set of receipts on samtest; export opened by Tim.
6. **A setting screen** where the owner or accountant sets or clears "books closed before", with a plain warning ("Receipts dated before this can't be booked, only filed for the record. Your accountant should agree this date.") and a log entry. *Proof:* tests; Tim reads the wording.
7. **Write-back**: `references/traps.md`, `one-place.md`, `surfaces.md`, Decision-Log, Accounting-Ledger note in the vault; `HeadSkillsTest` green.

Each step ships on its own behind its own check; step 1 and 2 are the only ones that touch Mowology's behaviour, and they are proven identical before anything else starts.

## 5. Verification and release rules

- Every write to live books is previewed through `scripts/prod-run.sh` first; no `--commit` without Tim's yes.
- No change to the ledger, `LedgerRepostService`, `LedgerSyncService` or to Mowology's receipts.
- Deploy only through the scripts (feature gate). Tests green. Checked on production with the qa.crawler recipe or Tim.
- Reviews: Codex is out until 2026-11-30; use the `code-reviewer` agent for steps 1-4 (money), and Claude does the final read.

## 6. Decisions for Tim (my recommendation first)

1. A new business starts with nothing closed (a late filer can book old receipts). **Yes.**
2. Mowology keeps 2026-01-01, set explicitly. **Yes.**
3. Existing test tenants (samtest, testcompany, the Claudia rehearsal tenant) also start open. **Yes** (they are throwaway; none has real 2025 books).
4. "File for the record" is a person's choice, never automatic for a new tenant (Penny's `auto` mode stays Mowology-only and off by default). **Yes.**
5. Marker: add `expenses.filed_mode` instead of reading prose reasons. **Yes**, unless step 0 finds a reason not to.
6. Who may set or clear the close date: owner and admin, and the accountant role read-only. **Yes.**
7. Photos for filed-for-the-record receipts are exempt from the 90-day purge (or the view says where the original went). **Decide after U4.**
   **Tim's rule (2026-11-27):** an original may be purged ONLY once it is backed up, zipped, sent to the client AND the client has acknowledged receipt. Today the job deletes after a confirmed send (no acknowledgement); step 0 proposes the smallest way to add the acknowledgement.
   **Mowology's backup target (Tim, 2026-11-27): a hard drive attached to his Mac.** The server cannot reach it, so the design is a Mac-side pull: a script fetches the zips and originals, verifies each against a server checksum, then calls an authenticated acknowledgement endpoint; the purge skips any batch without it (Mac off or drive missing means the originals wait). Other tenants cannot use Tim's drive: their acknowledgement comes from their own recipient (for example an emailed one-time link); same purge rule.

## 7. Not in this plan

- Showing the server's real refusal reason in the apps and not queueing refused actions (with the android-receipts session).
- Making the owner's own phone receipt file in one step (`expense-save.php` auto-approval for `can_approve_own_expenses`): a separate server change, needs its own small plan; it interacts with this one only through the close date.
- Importing prior-year history into a new business (U6).
