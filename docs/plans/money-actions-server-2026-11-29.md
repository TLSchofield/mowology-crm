# Money actions on the phone: server plan (2026-11-29)

Scope: SERVER endpoints only, for (a) send a payment reminder now, (b) record a payment received, (c) owner approval of timesheets. Android and iPhone screens follow in separate sessions. Nothing here deploys anything. Sources: `docs/plans/crm-desktop-to-apps-gap-review-2026-11-29.md` (branch `claude/fervent-proskuriakova-c690eb`), the `penny-bc-bookkeeping` and `regions` skills, and the code read on `origin/feature/language` (read this session; nothing below is from memory).

## Hard rules carried through

- No card, pay link, Stripe or Tap to Pay path. Payment methods accepted: `cash`, `cheque`, `e_transfer` only (desktop also offers `credit_card`/`other`; the phone does not).
- Income is counted once, on the invoice. A payment is an `invoice_payment_allocations` row; `applyAllocation()` already upserts the single invoice income row. The phone never writes an income line of its own.
- Every money write is idempotent and never double-sends an email. Pattern: `client_request_id` in the body, copied into the `Idempotency-Key` header when the header is absent, then `IdempotencyGuard::begin()` (claim, replay a stored answer, 409 `unconfirmed` after a 5xx, 409 `in_progress`). Refusals release the claim so a retry re-checks state.
- Online only. No offline queue until this path is proven. A lost answer retried with the same `client_request_id` replays the stored answer (success) or answers `unconfirmed` (never re-runs).
- Permission enforced on the server. No raw exception text (`error_log` the detail; answer a plain message plus a machine `code`). No crew names in anything client-facing (the reminder email uses only the business's existing wording).
- Penny gives no advice: these endpoints record and show numbers, nothing more.

## Shared conventions (follow `invoices-mobile.php`, `team-mobile.php`)

`requireJwt()`; role gate `jwtIsAdmin()` (admin or manager) like desktop; money actions also need `jwtUserHasPermission($u,'billing.edit')` (the key desktop `record-payment.php` requires). `?mode=` (never `?action=`, the `/api/` router appends its own). JSON body, errors `{success:false, code, error}` with the HTTP status. Success `{success:true, ...}`.

---

## A. Send a payment reminder now

### Desktop path, read end to end
There is no manual reminder button on desktop. Reminders come only from the cron `app/Modules/Marketing/Cron/invoice_reminders.php` (inline loop, no service). Per invoice it does, in order:
1. Eligible: status in `sent, viewed, overdue, partial`, `balance_due > 0.01`, `reminder_count < 3`, due within 3 days or past, `NOT PaymentOnTheWay::sql(...)` (a pending e-Transfer pauses chasing).
2. Recipients: `resolveReminderRecipients()` (invoice_contacts snapshot, then PM routing, then `contact_id`; LeapAP/Condoworks automated inboxes removed). None resolved: skip without spending a reminder.
3. `ReminderGate::decide()`: `ap_inbox`, `before_grace`, `deposit_candidate`, `recent_payment`, `statement_stale`; mode `ops_settings.reminder_grace_mode` off/shadow/on (shadow sends but records `invoice_reminder_holds`). In mode `on` a mixed list is chased people-only.
4. Cooldown: 3 days before/at due, 7 days once overdue (from `last_reminder_sent_at`).
5. Wording: overdue uses `PayerTone::overdueEmail()` (per payer, from 12 months of history); approaching/due-today use two inline texts.
6. AP rule: a recipient for whom `InvoiceReminderRules::needsPdf()` gets the invoice PDF via `InvoicePdfGate::ensurePdf()`; if the PDF cannot be made, that inbox gets NOTHING and `recordBlocked()` alerts the owner; the count does not advance.
7. Email via `sendCrmEmail()`; SMS via `sendSms()` only with `receive_sms` consent and a phone, no URLs, 160 chars (`PayerTone::overdueSms` for overdue).
8. Side effects: `invoices.reminder_count`+1 (0 when an AP inbox was held), `first_reminder_sent_at`, `last_reminder_sent_at`; `activity_log` row `Payment reminder sent` naming every recipient (user_id NULL); `cron_runs`. No ledger, push or bank-line effect.

### Design
New service `app/Modules/Invoices/Services/InvoiceReminderNowService.php` using the SAME primitives (`resolveReminderRecipients`, `ReminderGate::decide`, `InvoiceReminderRules::needsPdf`, `InvoicePdfGate`, `PayerTone`) so the rules cannot drift; the cron loop itself is left untouched (declined: refactoring a live production cron in this change). Deliberate differences from the cron, each stated:
- Per invoice (not batched per payer): an owner pressing Send on one invoice gets one email about that invoice.
- The owner's tap is a deliberate override of timing holds only. HARD refusals (no override): not payable status, balance <= 0, no recipient, only AP inboxes (`ap_inbox`, Tim's 2026-11-02 rule), a payment on the way (`PaymentOnTheWay`). SOFT holds (`before_grace`, `deposit_candidate`, `recent_payment`, `statement_stale`) answer `held` with a plain reason and send only when the request repeats with `confirm_hold:true`.
- Rate limit, no migration: refuse with 429 `too_soon` + `next_allowed_at` when `invoices.last_reminder_sent_at` (set by cron AND by this) is under 24 h old; and a per-user cap of 20 manual reminders in any rolling 60 minutes (counted from `activity_log`, action `Payment reminder sent (manual)`; a SOFT brake, the hard guarantee is the per-invoice claim). Races between two different request ids: the send first CLAIMS by `UPDATE invoices SET last_reminder_sent_at = NOW() WHERE id=? AND (last_reminder_sent_at IS NULL OR last_reminder_sent_at < NOW() - INTERVAL 24 HOUR)` (rowCount 1 wins); if nobody was mailed the claim is restored.
- `reminder_count` is NOT advanced (the automatic budget of 3 is the cron's); `last_reminder_sent_at` IS set so the cron's 3/7-day cooldown also respects a manual send.
- Audit: `activity_log` row `Payment reminder sent (manual)` with user_id = the owner and every recipient named.
- SMS: OFF unless the request sends `include_sms:true`; then the cron's consent and wording rules, and only to a person whose email just went (the text says "check your email"). The SMS template still carries Mowology's phone number (same as the cron): a tenant gap to fix before another business uses it. (Decision 4.)

### Endpoint: `app/Modules/Invoices/Api/invoice-money-mobile.php`
- `GET ?mode=invoice&invoice_id=N` → `{success, invoice:{id, number, status, total, amount_paid, balance_due, due_date, days_overdue}, reminder:{can_send, hold:{code,message,soft}|null, recipients:[{name, email, will_get_pdf}], last_sent_at, last_sent_kind, next_allowed_at}, payment:{can_record, methods:[...], balance_due, deposit_hint|null}, payments:[{date, amount, method, reference}]}`. 404 `not_found`.
- `POST {mode:'reminder_send', invoice_id, client_request_id, confirm_hold?}` → `{success:true, sent:{emails:[{to,pdf:bool}], sms:n}, last_sent_at, invoice:{...}}` or `{success:false, code:'held', hold:{code,message,soft:true}}` (200-class refusals use 409), `too_soon` 429, `not_payable` 409, `no_recipient` 422, `only_ap_inbox` 409, `payment_on_the_way` 409, `delivery_failed` 502 (nobody mailed; claim restored, safe to retry), `rate_limited` 429.
- Offline: ONLINE ONLY. A lost answer + same `client_request_id` = replayed success; `unconfirmed` = check the invoice's `last_sent_at` before tapping again.

---

## B. Record a payment received

### Desktop path, read end to end
`public/crm/invoices/record-payment.php` (bulk, `billing.edit`, CSRF) and `view.php` `mark_paid`. Both: in a transaction call `InvoiceReconciliationService::applyAllocation()` (locks the invoice `FOR UPDATE`, caps to balance, inserts `invoice_payment_allocations`, updates `amount_paid/balance_due/status/payment_method/payment_reference/paid_at`, clears the cached PDF, upserts the ONE income row `accounting_transactions(reference_type='invoice')`, `PipelineStageService::onEvent`), then set method/reference, `logActivityExtended('Payment recorded')`; on fully paid `AttributionService::onInvoicePaid` and `contacts.consent_email_implied_at = NOW()`. `view.php` also sends the `receipt_sent` email and writes `trackFieldChange`; `record-payment.php` does not email. Ledger journal posting happens later in `LedgerSyncService` (`LedgerService` refuses auto-source postings dated in a closed period); GST is on the invoice income row (`tax_amount`); no bank line is touched. A deposit later imported is paired by `linkRecordedPaymentsToDeposit` (never before 2026-02-25, 3-day window, unique both sides).
Traps read (`traps.md`): `applyAllocation()` with a deposit id does NOT reconcile the deposit; `detach()` un-pays an invoice (the phone never calls it); an overpayment is credit, not income; payments are dated when the money moved.

### Design
New service `app/Modules/Invoices/Services/InvoicePaymentRecordService.php` (`record()`), phone-specific validation in front of the same `applyAllocation()`:
- Input: `invoice_id`, `amount` (exact dollars and cents, up to 2 decimals), `method` in `cash|cheque|e_transfer`, `payment_date` Y-m-d (default today), optional `reference` (<=100), `notes` (<=200).
- Refusals (code, status): `bad_amount` 422 (zero, negative, non-numeric, more than 2 decimals); `over_balance` 422 (amount above balance: refused, never silently capped, never turned into credit); `bad_method` 422 (card or anything else); `bad_date` 422 (not a real date, or in the future); `closed_period` 422 (before `ClosedBooks::before($db)`, the business's closed date, so the ledger sync cannot fail later); `not_found` 404 (id not in THIS business's database, which is also what a different business's id looks like: databases are per business); `not_payable` 409 (draft: send it first; void/cancelled; pending); `already_paid` 409; `deposit_may_match` 409 (an unlinked imported bank deposit equals the balance or total since the issue date (`ReminderGate::unlinkedDepositFor`): recording here would count the money twice until paired; the owner pairs it at the Penny desk. No override in v1); `duplicate_recent` 409 (same invoice, amount, method and date recorded by this user in the last 2 minutes under a DIFFERENT request id).
- Partial payment: allowed, status becomes `partial`, response states the new balance.
- Transaction: lock, re-check status and balance inside the transaction, `applyAllocation`, set method/reference, `logActivityExtended('Payment recorded')` with who and how, attribution and consent refresh when paid (best effort, logged). `pdf_version` reset as desktop does. Receipt email: NOT sent (decision 3; income and email both remain once).
- Response `{success:true, payment:{allocation_id, amount, method, date, reference}, invoice:{id, number, status, total, amount_paid, balance_due, fully_paid}}`.
- Idempotency: `client_request_id` required for this mode (400 `request_id_required` without it), through `IdempotencyGuard`. Plus the in-transaction re-check means two different ids racing still cannot over-apply.
- Offline: ONLINE ONLY at first. The phone must not show the invoice as paid until this answer says so; on a lost answer retry with the SAME `client_request_id`.

---

## C. Owner approval of timesheets

### Desktop path, read end to end
- Week grid: `TimesheetWeekService::forWeek()` (people x Mon-Sun, overtime via `OvertimeCalculator`, flags `timer_past_shift`, `shift_running`, status words open/submitted/approved/rejected).
- Approve: `Team/Api/timesheets.php` -> `TimesheetApprovalService::approve()`: statuses `submitted|pending|rejected` only; never your own week; `TimeEntryGuard::approveRefusal` (no shift or job timer still running that week); totals recalculated; guarded `UPDATE ... WHERE status IN (...)`. Holds the user's clock and job locks. `approveMany()` for several.
- Reject (desktop): sets `rejected` with notes. Reopen: `TimesheetReopenService::reopen()` (admin/manager, never your own week, a reason of 3+ characters, back to `submitted`, reason appended to `reviewer_notes`, `logActivity`).
- Edit: `time-entry-edit.php` (`add|edit|void` a shift) and `job-time-entry-edit.php`: `TimeEntryGuard::refusal` (an approved week is refused: reopen first), no overlap, `TimeclockRules::canEditTimeOf` (only an admin changes their own time), then `recalcWeeks`. The edit trail is the row's `edited_by/edited_at` and status `edited`; reopen/approve go to `activity_log`.
- "Pay period lock": there is no separate payroll lock. A week is locked when its timesheet is `approved` (that is what is paid). Payroll import and remittance checks (`Accounting/Payroll*`) are accountant-side and read hours, they do not lock them.

### Design
New service `app/Modules/Team/Services/TimesheetOwnerMobileService.php` (list, detail shaping, orchestration) and `TimeEntryAdminService.php` (add/edit/void of a shift, the desktop endpoint's rules in one class; the desktop file stays as is, repointing it is a follow-up). Endpoint `app/Modules/Team/Api/timesheets-mobile.php`:
- `GET ?mode=week&week_start=YYYY-MM-DD` -> `{success, week:{start,end}, people:[{timesheet_id,user_id,name,status,status_word,total_min,regular_min,ot_min,flags[],can_approve,approve_blocked_reason|null,locked}], totals:{minutes,ot_minutes,flags,waiting}}`. Hours only: pay amounts (`gross`, `rate`) are NOT returned (privacy; phone does not need them for approval; decision 5). Names are the crew's, shown to the owner only, not client-facing.
- `GET ?mode=detail&timesheet_id=N` -> that person's seven days with shift entries and job timers, notes, reviewer notes.
- `POST {mode:'approve', timesheet_id, notes?, client_request_id}` -> `TimesheetApprovalService::approve`; `{success:true, timesheet:{id,status}}` or refusal `409` with code `own_timesheet|already_status|open_timer|changed|not_found` and the service's plain message. `{mode:'approve_many', timesheet_ids[]}` -> `{approved:n, refused:{id:{code,message}}}`.
- `POST {mode:'reopen', timesheet_id, reason}` -> `TimesheetReopenService::reopen`; refusals `own_timesheet`, `reason_required`, `not_found`; also `closed_period` when the week ends before `ClosedBooks::before()` (new, stricter than desktop; decision 6).
- `POST {mode:'entry_add'|'entry_edit'|'entry_void', ...}` -> the guard rules above; an approved week answers 409 `week_approved` with the message "Reopen it first".
- Permission: admin or manager role (exactly desktop's gate). `approve`/`reopen`/entry edits idempotent: approve and reopen are naturally idempotent (a second approve answers `already approved`, reopen of an open week returns success) and also go through `IdempotencyGuard` with `client_request_id`. Edits (`entry_add`) require the id (an add replay would duplicate a shift otherwise).
- Offline: week list and detail read online; the phone may cache the last week with an "as of" line. Approve/reopen/edit are ONLINE ONLY and never show as done before the answer.

---

## Migrations
None needed. Rate limit uses `invoices.last_reminder_sent_at` and `activity_log`; idempotency uses the existing `idempotency_keys` (migration 993); all other columns exist. (Checked `git ls-tree origin/feature/language database/migrations/`: nothing taken.)

## Build order (each step: tests in `tests/Unit/`, service registered in `tests/bootstrap.php`, Codex review, fix real findings)
1. `InvoiceReminderNowService` + endpoint `reminder_send` / `invoice` read.
2. `InvoicePaymentRecordService` + `payment_record`.
3. `TimesheetOwnerMobileService`, `TimeEntryAdminService` + `timesheets-mobile.php`.
4. Full `vendor/bin/phpunit`, report. No deploy, no `--commit` on production.

## Decisions Tim must make before anything deploys
1. Reminder: is the owner's tap allowed to override the SOFT holds with a confirm (recommended yes), and are AP-inbox-only invoices refused outright (recommended yes, his 2026-11-02 rule)?
2. Reminder rate limit: 24 h per invoice, 20 per hour per user. Right numbers?
3. Payment: no receipt email from the phone in v1 (recommended; desktop `mark_paid` does send one, the bulk recorder does not). Add an explicit `send_receipt` later?
4. Reminder by SMS: built as opt-in per request (`include_sms`), default off, because the SMS template carries Mowology's number. Keep it opt-in until the template reads the business's own number?
5. Timesheets: hours only on the phone, no pay amounts. Right?
6. Timesheets: refuse reopen/edit of any day before the closed-books date (stricter than desktop; a week that straddles the date is refused for the closed days). Recommended yes.
7. Payment: drafts refused on the phone (desktop's bulk recorder would accept them). Recommended yes.
8. Payment: `deposit_may_match` has no override in v1 (owner pairs at the Penny desk). Right?

## Unverified / watch
- Partial payments: `upsertInvoiceIncomeRow` writes the invoice's FULL `tax_amount` as GST on the income row while the amount is only `amount_paid`. Existing behaviour, desktop identical; not changed here. How `GstReportService` treats it for a partial was not verified.
- Not run against real MySQL: unit tests use in-memory SQLite.

## Built, and what the Codex reviews changed (2026-11-29)

Built as planned, no migration. Files: `InvoiceReminderNowService`, `InvoicePaymentRecordService`, `Invoices/Api/invoice-money-mobile.php`; `TimesheetOwnerMobileService`, `TimeEntryAdminService`, `Team/Api/timesheets-mobile.php`; tests in `tests/Unit/Invoices` and `tests/Unit/Team`.
- Reminder/payment review, fixed: duplicate-payment check is invoice-wide (was per user); SMS goes only after that person's email (a failed email can no longer leave a sent text behind a restored claim); the reminder claim also requires a payable status and a balance, and the invoice is re-read after winning the claim; nothing after a committed payment can turn it into a 500. Declined: a dedicated per-user rate-limit table (needs a migration; the 20/hour cap stays a soft brake, the 24 h per-invoice claim is the hard guard).
- Timesheet review, fixed: shift add/edit/void run inside the person's clock lock (the one approval and clock-in hold) with the checks re-read under it; closed-period check is per day, not per whole week; zero-length edit refused; a failed totals recalculation reports `totals_stale` instead of an error; `day_detail` is a named-field whitelist. Declined: "week of the old clock-out must be checked and recalculated": totals count a shift in the week of its clock-in (`recalculateTimesheetTotals`, `TimesheetWeekService`), so the clock-out week is not affected. Declined: a wider DB transaction around the edit plus recalc (the recalc helper uses its own connection handle and checks approval itself; a stale total is recomputed at approval).

## Decisions answered (2026-11-30)

Tim: "Use defaults" — all 8 decisions go with the recommended default shown in each. Nothing deployed or pushed; the walker deploys through the gate scripts.
