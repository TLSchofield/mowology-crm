# Closed books per business: step 0 addendum (read-only research)

Plan read: `docs/plans/closed-books-per-business-plan.md` at commit `006c7e804` (branch `claude/laws-of-ux-skill-1f9262`). Code read at the same commit with `git grep` / `git show` (this worktree's base is older and lacks the code). Written 2026-11-27 with the `penny-bc-bookkeeping` skill loaded. Nothing was changed or committed on any database: every production run was `prod-run.sh` without `--commit`, run from an extracted copy of the commit's `scripts/prod-run.sh` + `lib/ftp.sh`.

## Read this first: U1 changes the plan

**Approving a 2025 receipt on a business with no history does NOT book it today, for any business.** There are two refusals, not one:

1. The receipt gate (`ExpenseGate::CLOSED_BEFORE`), which the plan covers.
2. **The ledger itself** (`LedgerService::FY_START = '2026-01-01'`, `LedgerService.php:25, :201-203`), which the plan does not mention. It throws `Closed year: …` for every automatic posting dated before 2026 in every business. Posting happens in the nightly `LedgerSyncService::syncExpenses` (`:631-654`), which counts that throw as an *expected skip*, not an error (`isExpectedSkip`, `:566-570`). So if only step 1 of the plan were built, a late filer's 2025 receipt would show "approved" and never reach the books, with `errors: 0` and no alert.

Plan consequence: step 1 must also route `LedgerService::FY_START` (and the other same-date constants in U5) through `ClosedBooks::before()`, or decision 1 ("a late filer can book old receipts") is false. The ledger change touches `LedgerService`, which plan §5 says is not to be changed; that line has to be lifted for this one guard, with its own proof (U1 evidence below shows the posting itself is clean).

## U5: hard-coded closed-period dates

The plan's "7 places + `OPEN_FROM`" misses the decisive ones. Every reader of the date at `006c7e804`:

| Group | Where | Notes |
|---|---|---|
| `ExpenseGate::CLOSED_BEFORE` (`ExpenseGate.php:78`) | gate `:147` (via `closedYearProblem`, called `:240`), `:434`; `ExpenseApprovalService.php:117,131`; `ClosedYearReceiptTrace.php:56,66`; `PennyReceiptJobAdapter.php:90` | the 7 in the plan |
| `StatementCoverageService::OPEN_FROM` | `:46, :350, :875` | `openFrom()` already lifts it when a year is fully locked |
| **`LedgerService::FY_START`** | `LedgerService.php:25, :201, :648, :704`; `ReceiptBankCheck.php:100,122` | the ledger refusal; `:648/:704` also skip pre-2026 rows in cleanup paths |
| **`MonthCloseService::FIRST = '2026-01'`** | `MonthCloseService.php:31,105,164,229,248`; `PennyMonthJobAdapter.php:263,478` (`inClosedYear`); `AccountantQuestionService.php:99`; `MonthCloseListService.php:158`; `BankLineEvidence` firstMonth | the ledger's first month; month-close list starts here |
| Other same-date literals | `PennyFocusService.php:98`; `MissingReceiptService::FROM_DEFAULT :38`; `TwinCheckService::SINCE :13`; `LookbackService::FROM :45`; `BankBalanceCheckService::FY_START :57` | each means "ignore before the open year" |
| Web client | `public/crm/expenses_appstack.php:3964` (literal `< '2026-01-01'` shows the "file it" button), `:3229-3231` | needs a server flag instead |
| iPhone | `ReceiptReviewView.swift:898` (text "already in the closed books"; keyed on `filed`, no date) | wording only |
| Android (`~/Projects/mowology-android`) | no hit for the date, `Filed:` or the refusal text outside tests | nothing to change; it only sends `reject` + reason |
| Charts / reports | none found by grep (`2026-01-01`, `2025-12-31`) in `app`, `public` | |
| Mowology history, not closed-books | `2026-02-25` cutovers (`IncomeCleanupService`, `InvoiceReconciliationService`, `DepositBackfillService`, `LookbackService`), `JobberLedgerService`, `JobberImportService`, `Fy2026OpeningService`, `PaymentMatchService::FY_START/FY_END`, `JOBBER_UNTIL` | Jobber-era facts about one business; leave them, but a new tenant running these services would inherit 2026 dates (see U6) |

Wording hard-coded "2025": `ExpenseGate.php:151`, `ExpenseApprovalService.php:127-128`, `PennyFocusService.php:99`. The comment at `ExpenseGate.php:77` says a test keeps `CLOSED_BEFORE` equal to `FY_START`; I found no such test (`git grep` in `tests/`), so that guard does not exist.

**Plan change:** step 1's list becomes: the 7 gate readers + `OPEN_FROM` + `LedgerService::FY_START` (+ `ReceiptBankCheck`) + `MonthCloseService::FIRST` readers + the web literal `:3964`. Add a test that no source file contains the literal date outside the one resolver. Decide per row whether "open year" for a new business means "no limit" (gate, ledger refusal) or "start of its own ledger" (month close, coverage).

## U3: `rejected` + `Filed:` readers, and the marker

`status = 'rejected'` is read as "set aside, excluded from everything" in dozens of places (`git grep "'rejected'"`; the main ones), including `GstReportService.php:349` (tax report), `TripCostService.php:131`, `EquipmentService.php:440,555,574`, `StopEvidenceService.php:443,640`, `MissingReceiptService.php:770,833,862`, `BankLineReceipts.php:194,252`, `ReceiptBankCheck.php:296,307`, `TwinCheckService.php:92`, `DuplicateReceiptService.php:360,419,485,534`, `CharlieFactAnswerer.php:381`, `ReceiptCatalogService.php:393,464`, `ReceiptFactsService.php:577,593,773`. The gate treats only `approved`/`forwarded` as posted (`POSTED`, `ExpenseGate.php:76`), and `ExpenseApprovalService.php:73-75` refuses to approve a `rejected` receipt.

Readers of the `Filed:` prefix (five, all prose): `expense-save.php:181` (returns `filed` to the phones), `ExpenseCreateGuard.php:82` (a repeat save must not make a second receipt), `ClosedYearReceiptTrace.php:161` (undo), `expenses_appstack.php:3231,3301` (the "filed" badge).

Readers that treat a filed receipt as a rejection and would say the wrong thing: `RiskExplainer.php:134-135` ("You rejected this"), `TwinFinder.php:155-156` and `TwinCheckService.php:180` ("linked receipt is rejected").

**What breaks if a receipt filed for the record had any other status:**
- `approved`/`forwarded`: the nightly sync posts it (that is the thing to avoid), it counts in the tax report, trip/equipment cost, catalogue and price history, and the archive purge picks it up.
- `draft`/`pending_approval`: it stays in the approval queue and Penny's chase lists forever; `ClosedYearReceiptTrace::applies()` (open status only) would keep re-trying it.
- A new status value: every `status NOT IN ('rejected', …)` / `<> 'rejected'` reader above would count it.

**Recommendation (agrees with decision 5, with a constraint):** add `expenses.filed_mode` ('traced' / 'record'), but **keep `status = 'rejected'` for both**. `filed_mode` is for telling them apart (year view, wording, Android/iPhone), not for exclusion. Fix the three wrong-wording readers to say "filed" when `filed_mode` is set. Backfill: the 10 existing Mowology `Filed:%` rows (counted in U2) get `'traced'`; do it by `prod-run.sh` preview then `--commit` (migrations apply to every business). The `Filed:` prefix stays as the human reason; code stops parsing it (replace the five prefix readers with `filed_mode IS NOT NULL`).

## U4: originals and the 90-day purge

- `ReceiptArchiveService::selectArchivable` selects only `e.status IN ('approved','forwarded')` (`:179`); the purge deletes the original and keeps a thumbnail (`:428`); `serve-receipt.php:73-80` then serves the thumbnail or says "archived off-server… see MANIFEST.csv".
- **A filed-for-the-record receipt is `rejected`, so it is never selected: the purge already skips it, with no change.** Its photo stays full resolution. Keeping `status = 'rejected'` (U3) is what makes decision 7 true for free.
- Caveats: (1) the purge works per `media_assets` row; if a filed copy shares its photo with an approved receipt (a merge or duplicate), the approved one's purge removes the original under both. Exempt in the select: `AND NOT EXISTS (SELECT 1 FROM expenses x WHERE x.receipt_media_id = m.id AND x.filed_mode IS NOT NULL)`. (2) Archive is **off on Mowology** today: `receipt_archive_enabled = 0` (query below). A new tenant's default is unverified (not read this session).
- Year view: for any archived row (`archived_at` set, `original_removed`), show "original emailed in the archive on <archived_at>" and the thumbnail; for filed receipts show the original.

**Decision 7: yes, exempt filed-for-the-record receipts, and the cheapest correct form is the `filed_mode` guard in `selectArchivable` above** (belt and braces; today's status filter already does it).

### U4 addition (Tim 2026-11-27): purge only after backup, zip, send AND acknowledgement

Tim's rule: an original may be purged only when it is (1) backed up, (2) zipped, (3) the zip sent to the client, and (4) the client has **acknowledged** receipt. Mowology's backup target is a hard drive on Tim's Mac, which the server cannot reach, so for Mowology the acknowledging party is a Mac-side job.

**What the code does today (`ReceiptArchiveService.php`, read at `006c7e804`):**
- `run()` (`:517-617`) builds the ZIPs in `Storage/receipt-archive/_tmp` (`buildArchive`, `:214-278`), emails them (`emailArchive`, `:332-342`: success = the mail function accepted it for every recipient), and **in the same run** purges (`archiveAndPurge`, `:376-437`: thumbnail, `media_assets` pointer update, then `unlink` of the original at `:428`). Then it deletes the ZIPs from the server (`$cleanup()`, `:604`).
- So today: purge follows a **send**, not an acknowledgement, with no wait; "sent" means the mail server accepted it, not that anyone received or checked it. After the run **the only copy of the originals is the emailed attachment**: the server keeps no ZIP and no checksum (no `sha1/sha256/md5_file/hash_file` anywhere in the file; `receipt_archive_batches` has no hash column).
- Tables that exist: `receipt_archive_batches` (`1067`: `email_status` sent/failed/skipped, `purge_status` done/partial/skipped, `recipients`, counts, no acknowledgement column) and `media_assets.archived_at / archive_path / archive_batch_id / original_removed / thumb_path` (`1066`). There is no state for "sent, waiting".
- Note for Mowology: `receipt_archive_enabled = 0` (U2), so nothing has been purged there; the rule can be built before anything is at risk.

**Smallest design that meets the rule (one rule for every business; two ways to acknowledge):**
1. **Split `run()` into two phases.** Phase A (nightly): select, build the ZIP, **write it to a kept folder** (`Storage/receipt-archive/batches/<batch id>/`) with a `SHA-256` per ZIP and per original, store the hashes and a random one-time `ack_token` (hashed) on the batch, send the email (with the ZIP for people who want it), set `email_status`. Phase A purges nothing. Phase B (nightly, separate step): purge originals of batches that have an acknowledgement; skip all others.
2. **New columns, nothing else:** `receipt_archive_batches.zip_manifest` (JSON: file name, bytes, sha256), `ack_token_hash`, `acknowledged_at`, `acknowledged_by` (text: `mac-backup:<host>`, or the signed-in user, or the emailed recipient's address), `ack_method` ('mac_pull' / 'emailed_link'), `purge_status` gains `'waiting'`. Migration for new columns; Mowology keeps `receipt_archive_enabled = 0` until Tim turns it on.
3. **One acknowledgement endpoint** `POST /crm/api/receipt-archive-ack.php` (no session; the one-time token is the credential): `{batch_id, token, files:[{name, sha256}]}`. The server recomputes the SHA-256 of the files it still holds and records the acknowledgement **only if every hash matches** the manifest (and, for the Mac job, only if the client's reported hashes match too); otherwise 409 and nothing is recorded. Idempotent; a second call changes nothing. Logs who/what/when. Never deletes; deleting stays in phase B.
4. **Mowology (Mac pull):** a script on Tim's Mac (a new `scripts/receipt-backup-pull.sh`, not written) pulls `Storage/receipt-archive/batches/*` and the originals of waiting batches to the attached drive, computes SHA-256 locally, compares with the manifest, and only then calls the endpoint with the token it read from the batch's `ack.json` (served only over FTP, same trust as the files).
   - **Reuse, no new credential path:** `scripts/prod-pull.sh` already downloads production files with `mw_lftp` from `scripts/lib/ftp.sh` (TLS verified, password from Keychain service `mowology-ftp`, then `git config git-ftp.password`; `prod-pull.sh:16-17, :39`; `ftp.sh:20-35`). It is FTP only and read-only, and `remote_of` treats non-`public/` paths as under the account root, so `app/Storage/...` is reachable the same way. The Mac job sources the same `ftp.sh` and adds no new login; the endpoint token travels inside the FTP-fetched manifest.
   - **Drive not attached, Mac asleep, network down, or any hash mismatch:** the script checks the drive path first (a configured mount point must exist and be writable, plus a marker file on it so a missing volume cannot be mistaken for an empty folder on the boot disk), prints the reason and **exits non-zero without calling the endpoint**. A partial download is deleted, never acknowledged. Run it from the user's own schedule (launchd); a missed night simply leaves batches waiting. (I do not know the volume name; it is a setting, not hard-coded.)
5. **Other businesses (Ittai tenants) cannot use Tim's drive.** For them the acknowledgement comes from their own recipient: the email carries a one-time link to the same endpoint (GET shows "Confirm you have saved this archive", POST records `acknowledged_by` = the address the link was sent to). Same table, same purge rule. If they never click, originals wait. Optional later: an owner-initiated "I have downloaded it" in settings.
6. **While a batch waits:** the originals stay at full resolution on the web disk (and so does the kept ZIP, so roughly 2x the receipts' size until acknowledged). Cost to state in the settings screen: used space for waiting batches; Penny states the number ("3 archives are waiting for you to confirm; they hold 412 MB on the server") and never deletes by timeout. A batch unacknowledged after N days raises one quiet reminder (and an Ada health line), never a purge.
7. **Edge cases to cover in tests:** a hash mismatch records nothing; a missing file blocks acknowledgement; an acknowledged batch that is later changed (a re-run for the same range) needs a new batch and acknowledgement; originals shared with an unacknowledged or filed receipt are never purged (the `filed_mode` guard above); `keep_thumb` thumbnails are made in phase B, right before the unlink.

**Does the same rule apply to filed-for-the-record receipts? Yes, in the stricter form: they are not purged at all by default.** They are `rejected`, so phase B never selects them, and the accountant's by-year view needs the original. If a business later wants to free their space, the same backup + acknowledgement rule applies, as a separate switch per business (`filed originals may be archived`, off by default), never automatic.

**Plan change:** decision 7 becomes "filed receipts are exempt from the purge; every other receipt is purged only after the batch is acknowledged (Mac pull for Mowology, emailed one-time link for others), originals stay until then". This is a separate small plan from the closed-books work (it touches `ReceiptArchiveService`, one migration and one endpoint); build order: acknowledgement first, then enable archive for any business. Not built, no code changed.

## U2: where Mowology's "closed" comes from

Query `u2.php` on production (preview, `mowology_landscape_crm`, 2026-11-27):

- `accounting_periods`: exactly 12 rows, **year 2025, all `locked`** (months 1-12). No 2026 rows. So today the lock and the constants agree.
- `journal_entries`: first entry 2025-01-01, last 2026-11-24, 6517 rows, **947 dated before 2026** (the ledger does hold 2025). One `fy_opening` entry dated 2026-01-01 (id 3472); January 2026 also holds `fy2026_opening_split`, `fy2026_opening_adj`.
- `ops_settings`: no `books_closed_before` or similar key; `closed_year_autofile` not set (default `propose`); `receipt_archive_enabled = 0`.
- 2025-dated expenses: approved 17, rejected 17 (10 of them `Filed:%`), draft 12, pending_approval 14, blank status 1. Total `Filed:%` rows: 10.
- `LedgerSyncService` does **not** decide a first month: it posts whatever `LedgerService` allows. The first month is the `FY_START` / `MonthCloseService::FIRST` constants (U5). A lock decides only through `LedgerService::isLocked` (`:923-929`): an automatic posting into a locked month is re-dated to today ("late entry", `:209-213`); a manual one is refused (`assertPeriodPostable`).

**Plan change:** step 2 (Mowology keeps its date explicitly) is safe: setting `books_closed_before = 2026-01-01` for Mowology reproduces today. Also derive closed years from locks the way `openFrom()` does only where the ledger's `isLocked` agrees: note `openFrom()` needs all 12 months locked; Mowology's 2025 is. The golden replay in step 1 should include the 17 approved + 14 pending 2025 receipts.

## U1: preview on `mowology_samtest` (rolled back)

Method: `u1.php` through `prod-run.sh` (no `--commit`), a separate transaction on a new connection to `mowology_samtest` (asserted by `SELECT DATABASE()`), app `Database::pdo()` pointed at it, always rolled back in `finally`. Mowology's database was not read or written. samtest at the time: no `accounting_periods` rows, 0 journal entries, 68 chart accounts, 0 expenses, one admin user (`can_approve_own_expenses = 1`). (My first read of samtest, a few minutes earlier, found 0 accounts and no `users` table: another session may have reprovisioned it. The run below used the second state.)

| Step | Result |
|---|---|
| Real `ExpenseApprovalService::approve` on a 2025-04-07 receipt | refused: "This receipt is dated 2025-04-07 — in a year that is already filed…" (the Mowology rule on a new business, as on the tablet) |
| Same on a 2026-03-10 receipt (control) | approved |
| Nightly `LedgerSyncService::syncExpenses` after forcing the 2025 one to `approved` | `expenses_posted: 1, skipped: 1, errors: 0`: the 2025 one is silently skipped (`Closed year:`), the 2026 one posts (entry dated 2026-03-10, `period_id` null, 105.00 = 105.00) |
| Same sync with the ledger's closed-year check off (`allowingClosedYear()`) | `posted: 2, skipped: 0, errors: 0`: entry dated **2025-04-07**, `period_id` null (no period rows exist), status posted, balanced 105.00/105.00; lines 5100 Dr 100.00, 2210 ITC Dr 5.00, 2400 Cr 105.00; April 2025 totals 105.00/105.00 |
| After rollback | 0 expenses, 0 journal entries in samtest |

So: **posting a past-year receipt for a business with no locked periods and no earlier ledger months works cleanly** once the ledger refusal is lifted. No re-dating (no lock), no failure, no period row needed. It posts into the real 2025 month with `period_id` NULL.

Not covered by this preview (flag, do not assume): the month-close list and coverage reports start at 2026-01 (`MonthCloseService::FIRST`), so a 2025 entry would not appear in them; the 2025 entry has no opening balances behind it (a new business has none); trap 2026-11-10 (linking a bank line to a receipt dated before the ledger's first month moves the month off the bank) applies to any business whose first month is later than the receipt, so the "first month" must come from the business (`MIN(entry_date)` or its own setting), not a constant. The plan's rule "a new tenant that books history should be asked, not silently allowed" (§3 U1 last paragraph) fits: booking old receipts is possible but not self-evidently right; Penny states what happened and says to confirm with the accountant.

## Recommended changes to the plan

1. Step 1 scope as in U5, **including `LedgerService::FY_START`** (lift the §5 "no change to the ledger" line for that one guard, with unit tests and a golden replay of the 2025 + January-2026 postings on Mowology: identical results).
2. Step 4 / marker: `filed_mode` column, **status stays `rejected`** (U3); retire the five `Filed:` prefix readers; fix the three "rejected" wordings.
3. Decision 7: yes, exempt via `filed_mode` guard in `selectArchivable` + year view note for purged originals (U4).
4. New acceptance test for step 1: on a fresh tenant, approve a 2025 receipt, run the nightly sync, and assert a posted entry dated 2025 (the exact thing this addendum showed fails today).
5. Add to the by-year view the 2025 expenses that are approved on Mowology (17), booked before the gate existed: they are "booked", not "filed".

Queries and snippets are the scratchpad files `u2.php`, `u1a.php`, `u1b.php`, `u1.php` (not in the repo; they are preview-only and the plan's step 1 should keep them as its golden-replay starting point if wanted).
