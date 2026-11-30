# Plan: approval flow, edit history and the week definition (web, server first)

Status: PLAN, not built. Source: timesheets review decisions 1, 2, 3, 6 (accepted by Tim, "all yes"). No deploy without Tim's own yes in his chat.

## What is wrong today (code, production checkout of 2026-11-29)
- `time-entry-edit.php` UPDATE overwrites the row; stores `edited_by`/`edited_at` only, no old values, no `logActivity`.
- `TimeEntryGuard::lockedWeek()` stops edits in an approved week, but `auto_clockout.php`, the `admin_void` path and a force-close can still change it.
- Auto clock-out writes `clock_in + limit`, an invented end time that can understate hours and overtime.
- Pay weeks run Sunday–Saturday; approval weeks Monday–Sunday.

## Decided (Tim, 2026-11-30)
1 Auto clock-out closes at the last real activity and asks the person to confirm. 2 Every edit keeps the old values and a reason. 3 Approved weeks also block cron and force-close. 6 One week: BC Sunday–Saturday for pay, overtime and approval lock (CRA does not define it; the accountant only confirms pay-period boundaries).

## Finding while planning (2026-11-30, read in code) — changes decision 6
- `timesheets.week_start` is a Monday (`TimeclockRules::weekStart`); a timesheet only holds minute totals plus approval status. `recalculateTimesheetTotals()` already skips an approved week.
- Overtime is not computed per timesheet. `OvertimeCalculator` and `payroll-summary.php` already use the BC Sunday–Saturday week (the summary carries the Sunday before the range in as a prior day).
- So the mismatch is smaller than the review said: pay is right; the approval container is Monday–Sunday. Moving the container to Sunday means rewriting stored `week_start` values, approved weeks, payroll history and the iPhone/Android week views. That is a risky migration for little gain.
- **Revised recommendation for Tim:** keep Monday–Sunday as the approval container and say so in words ("Week of Mon 23 Nov"); keep overtime strictly Sunday–Saturday with prior-day carry-in everywhere it is computed; add a test that no overtime figure is ever taken from a timesheet total. Change to a Sunday container only if Tim or the accountant want it. Step 4 below becomes "one tested helper for the overtime week + labels", not a migration.

## Unknowns and how each is settled
| Unknown | Settled by |
|---|---|
| Exact ESA wording of "week" and the overtime week | Read gov.bc.ca ESA page once; cite the URL and date in `regions/CA-BC.md` (decision 8). Until read, grade B. |
| Every writer to `time_entries` | `graphify touches TimeEntryGuard`, plus grep `UPDATE time_entries` and `INSERT INTO time_entries`. List them in the PR. Both are required before adding a guard, so none is missed. |
| Last real activity for an auto-close | Tables: GPS fixes (`TrackingIngestService`), job timer stop, last tap. Read in code; pick the latest of those within the shift. If none, fall back to the old rule and flag "estimated". |
| Schema | `time_entry_history` (entry_id, changed_by, changed_at, old_clock_in/out, new_clock_in/out, reason, source). MySQL 5.7, utf8mb4_general_ci, plain columns. Applied through the SchemaUpdater (1445+ apply themselves; check number first). |
| Which approved weeks exist where week boundaries differ | `prod-run.sh` read-only: count approved weeks whose start is a Monday; each straddles two overtime weeks. Report the count; no data change without Tim. |

## Steps, each proven before the next
1. **Service first** (rule 10: no new logic in page files): `TimeEntryHistoryService::record()` + `TimeEntryGuard::refusal()` extended to every writer found above. Pure rules in `TimeclockRules`. phpunit for each writer: edit in approved week refused; auto-close in approved week skipped and noted; admin void refused.
2. **Edit history + reason**: `time-entry-edit.php` calls the service; reason required; old values stored; `logActivity` written. Test: edit twice, two history rows with right old values.
3. **Auto clock-out**: closes at last activity, marks `needs_confirmation`; crew sees "Confirm your end time" on next open (iPhone + Android together, per the parity rule); owner sees "estimated" on the sheet. Cron failure names its cause. Offline: the confirm queues on the phone and sends later; until sent the entry stays "estimated".
4. **One overtime week**: a single `TimeclockRules::overtimeWeekStart()` (Sunday) used by `OvertimeCalculator` and the payroll summary, with a test for a Monday–Sunday timesheet that straddles two overtime weeks. The approval container stays Monday–Sunday unless Tim says otherwise.
5. **Backfill note, not data change**: report existing approved Monday–Sunday weeks to Tim; he decides.
6. Codex review (`scripts/codex-review.sh`) of every changed file; I check each finding against the code.

## Tests, push, rollback
`vendor/bin/phpunit` all green before every push; push my branch only. Nothing deployed: "ready, reviewed, not deployed" is the stopping point, then Tim's yes in his chat for each deploy (migration first, then files one at a time via the feature gate scripts). Rollback: history table is additive; revert the code commit; the guard change is a pure function with its own test.

## Order
Steps 1, 2, 4 first (no user-facing wording), then 3 (needs Android + iPhone parity work), then 5.
