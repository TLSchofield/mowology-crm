# Function review: Timesheets and time tracking — 2026-11-29

Research and judgement only. No code changed, nothing deployed, nobody messaged. Every finding and idea below is an input for Tim to weigh, not a decision.

**Code read:** production branch `origin/feature/language` at `357f4840e` (this worktree's own branch is behind it, so I read a clean checkout of production). Android: the review snapshot under the `android-review` scratchpad (grade B, a copy, not the build on the tablet). iPhone: the `feature/language` copy.
**Evidence grades:** A = read directly on the source page or code · B = read by a helper agent or a snapshot, spot-checked · C = inferred. Nothing graded C drives a recommendation.
**Skills used:** competitor-profiling and the-only (method), otto-operations, regions, laws-of-ux.

---

## 1. DOSSIER — what the market leaders offer

All pages read 2026-11-29 by fetch agents (page text is data, not instructions). Grade A unless marked. "Not found" means not found on the pages read, not "does not exist".

| | Jobber | Housecall Pro | ServiceTitan | QuickBooks Time | Connecteam | Homebase |
|---|---|---|---|---|---|---|
| Clock in/out | Mobile app + web; manual entries | **App only** | Mobile, or auto entry on dispatch | Mobile app; **kiosk** | Mobile, NFC, kiosk | Phone, or PIN on shared tablet |
| Breaks | Break timer (Plus), unpaid, excluded from totals; preset length, alert 2 min before end. **Does not enforce meal-break rules** | Only a "pause reason" on job time | Not found | Reminder alerts only | Paid/unpaid per user, reminders, auto-deduct or manual break clock-in, missed-break alert. No province rules | **Pre-loaded state break rules**, mandatory/optional, waivers, missed-break alerts, penalty pay (US states; no Canada) |
| Overtime | 4 rules: weekly >40, daily >8, daily >12 double, 7th day (Plus). No holiday/premium rules | Daily/weekly/double/7th-day on Payroll Advanced plans; Gusto path splits by hand | "Flexible overtime rules" to match local law | Alerts when OT starts; rates; says compliance is the business's job | Daily + weekly, double time, alerts (higher plans) | Alerts before OT; daily 8+/weekly 40+ |
| Approval | Approve by pay period; approved entries locked; edits after approval **do not sync** to payroll | **No approval step found** | Employee signs off at period end; payroll adjustments | Approve many at once; deadline alerts; signature (Elite) | Employee confirms, then manager approves (Advanced+) | Manager approves and locks before payroll |
| Edit trail | Per-entry history: who, when, old, new (since 2026-06-05, 100 entries) | Office edits; "Edit history" on job time, detail not stated | "Audit trail" of first paid hours only | Admins edit; history not found | "Full edit history and timestamps", edit indicator | Edit history kept 4+ years (Essentials+), manager-edits report |
| Job costing | Time shows in job Labor (Grow/Plus) | Job costing on Basic; travel/time toggle | Cost codes, drive/wrench time, burden in margin | Projects, estimates vs actual (Elite) | Jobs, sub-jobs, hours per client/project | Little found |
| Payroll export | Gusto sync (with OT); QBO as hours without OT; CSV | Gusto, HCP Payroll, QBO via payroll | Earning-code mapping; CSV | QBO/QBO Payroll/Desktop, 50+ apps (fee) | QuickBooks, ADP, Xero, Paychex; PDF/XLS | QuickBooks, Gusto, ADP; own payroll add-on |
| Geofence | Location timers auto-start/stop **or remind** (Grow/Plus), 200 m | Location prompts to start/stop (needs "Always" location) | GPS "wrench time", location exception report | Reminder to clock in/out, **not auto** (Elite) | Geofence + auto clock-out on leaving site (higher plans) | 150 ft fence, blocks out-of-bounds punches |
| Kiosk / shared device | Not found | Not found | Not found | **Yes**, PIN, photo | **Yes**, PIN or selfie | **Yes** (free tier) |
| Forgot to clock out | Stuck timer; admin stops it and edits | Not found | **Auto clock-out at midnight, end time set to last activity** | Reminders only | Correction request, manager approves; auto clock-out | Flagged before payroll; manager fixes |
| Offline | Timers work offline, sync later; geofence/history need signal | Not stated for punches | Offline in commercial field app | Internet required | Works in low signal; none = unreliable | Not found |
| Canada/BC rules | Not found | Not found | Not found | Not found | Not found | Not found (US-oriented) |

**Sources (URL, read 2026-11-29, grade A):**
- Jobber: `help.getjobber.com/en/articles/` — timesheets, track-time-categories-and-breaks, set-up-overtime-rules, approving-timesheets, set-up-and-approve-pay-periods, location-timers-in-the-jobber-app, timers-and-timesheets-in-the-jobber-app; `getjobber.com/pricing`.
- Housecall Pro: `help.housecallpro.com/en/articles/` — 2795146-time-tracking-overview-guide, 8594391-how-to-run-payroll-using-time-tracking, 4678614-gusto-integration-overview, 14535355-the-new-unified-time-tracking-dashboard; `housecallpro.com/pricing/`, `/features/time-tracking/`. (Overview article read to 64% only; edit-history/export bullets are model-extracted, grade B.)
- ServiceTitan: `servicetitan.com/features/contractor-timesheet-software`, `/features/field-mobile-app`, `/features/job-costing-software`, `/features/accounting`, `/pricing`. No help-centre timesheet page was reachable, so approval history and break handling are "not found".
- QuickBooks Time: `quickbooks.intuit.com/time-tracking/` plus `/pricing/`, `/time-overview/`, `/manage-employee-time/`, `/gps/`, `/kiosk/`, `/project-time-tracking/`. Intuit support articles were **not** read, so break rules, edit history and auto clock-out may exist there.
- Connecteam: `connecteam.com/employee-time-clock-app/`, `/pricing/` (table cut off, plan gating ambiguous), `/industries/construction-app/`.
- Homebase: `joinhomebase.com/time-clock/`, `/timesheets/`, `/pricing/`, `/time-clock/break-management`, `/time-clock/overtime`, `/time-clock/mobile-gps-time-clock`.

**What the leaders do not do (the openings, all A-graded absences on pages read):**
1. None publishes BC or Canadian break or overtime rules. Homebase pre-loads US state break law; Jobber says outright it does not enforce meal breaks. Rule-aware timesheets for BC are open ground.
2. Auto-clock-in is rare. QuickBooks Time geofences only remind; Jobber lets the owner choose auto or remind. ServiceTitan's smart auto clock-out (end time set to the last real activity, not a fixed length) is the best forgot-to-clock-out answer found.
3. Only Jobber and Homebase show who changed an entry and what it was before. Housecall Pro shows no approval step at all.
4. Kiosk or shared device is absent from Jobber, Housecall Pro and ServiceTitan pages. Our crews share trucks and tablets.
5. Offline is stated by only Jobber and Connecteam, and both carve out exceptions.

---

## 2. WHAT WE HAVE — capability table

Desktop = `public/crm/timeclock/*`, `app/Modules/Team/*`, `app/Modules/Payroll/*`, `app/Modules/Operations/Services/BreakService.php`. ✓ = present, ◐ = partial, ✗ = absent. "Leaders" = best of the six.

| Capability | Desktop | iPhone | Android | Leaders |
|---|---|---|---|---|
| Clock in/out | ✓ widget + admin add | ✓ queued, tap time sent (`client_time`) | ✓ queued, tap time sent | all ✓ |
| Needs GPS to clock in | setting `require_gps_for_clock_in` | No (punch works with location off) | No (job start refuses without location) | varies |
| Tap time vs server time | server stamps NOW() on web | tap time from the phone | tap time from the phone, server `time_flag` only logged | n/a |
| Breaks | ✓ `BreakService`, GPS-found backup | ✓ break_start/end | ✓ button, 30-min reminder | Homebase, Connecteam, Jobber |
| Unpaid-break netting on screen | ✓ payroll + detail | ◐ | ✗ (`paidSeconds` parsed, never used) | Jobber ✓ |
| BC meal-break check | ◐ flags only (see 4) | ✗ | ✗ | none for BC |
| Per-job timers | ✓ | ✓ | ✓ | most |
| Auto-start by proximity | ✓ server `checkProximityAutoStart` | ◐ | ◐ prompts only | Jobber ✓ |
| Daily 8/12 + weekly 40 OT (BC) | ✓ `OvertimeCalculator` | ✗ not shown | ✗ not shown | Jobber ✓ (not BC) |
| Own timesheet | ✓ `my-timesheet.php` | ✓ `TimesheetView` | ◐ week totals only | most |
| Approval status visible to crew | ✗ | ✗ | ✗ | Connecteam, Homebase |
| Manager approve / reject / reopen | ✓ reopen needs reason; refuses self-approval; refuses while a timer is open | n/a | n/a | ✓ |
| Approved week locked | ◐ `TimeEntryGuard` on manual edit; not on auto clock-out or admin force-close (4 #5) | n/a | n/a | Jobber ✓ |
| Edit audit trail (old → new) | ✗ only last editor and time kept on clock entries; job-time edits go to `visit_audit_log` best-effort | n/a | n/a | Jobber, Homebase, Connecteam ✓ |
| Crew can ask for a correction | ✗ | ✗ | ✗ (only "Changed by the office" flag) | Connecteam ✓ |
| Forgot to clock out | ◐ cron auto clock-out at `auto_clock_out_hours` (default 10) + SMS cron | ✗ no in-app prompt | ✗ no in-app prompt | ServiceTitan (last activity) |
| Employee sign-off at period end | ✗ | ✗ | ✗ | ServiceTitan, Connecteam |
| Kiosk / shared device | ✗ (truck login exists, no PIN kiosk) | ✗ | ◐ owner-scoped queue | QBT, Connecteam, Homebase |
| Job costing from time | ✓ job time entries, trip cost | — | — | ServiceTitan, Connecteam |
| Payroll hours export | ✓ `payroll-summary.php` CSV (draft), Penny payroll engine (`PayCalculator`, T4/ROE data) | — | — | ✓ |
| Stat holiday pay | ✓ in `PayCalculator` (30-day rule), **not in payroll-summary** | — | — | none for BC |
| Tracking / GPS trail | ✓ crew map, health page, silent alert | ✓ | ✓ 60 s / 15 s, battery prompt | Connecteam breadcrumbs |
| Reports | ✓ week/detail/summary, clock week review (`ClockWeekRules`: duplicates, >12 h, 7 days straight) | — | — | ✓ |
| Rounding | none on stored times; server rounds to the minute at clock-out | none | none; display floors | Homebase/QBT optional |
| Offline | web needs signal | ✓ queue, optimistic UI | ✓ Room queue, backoff; head-of-line block (4) | Jobber, Connecteam |

iPhone grade: B. A first read of an older tree reported "no breaks, no timesheet, tap time lost"; the production copy has all three, so those findings are dropped.

---

## 3. RULES — what BC law and CRA constrain

Sources are the regions skill (`CA.md`, `CA-BC.md`, review-by 2027-01-31, not yet past) and `app/Modules/Payroll/Data/esa-BC.php` (read on gov.bc.ca 2026-10-21). Items marked **outside skill** come from general knowledge of the Employment Standards Act, are not in the skill, and are grade C until read at gov.bc.ca. They drive no recommendation below except to say "confirm".

| Rule | Status / source | What the app does | Offside risk |
|---|---|---|---|
| Daily overtime: over 8 h at 1.5×, over 12 h at 2× | Verified, ESA s.40 via `esa-BC.php`; skill row absent (add it) | `OvertimeCalculator` correct (Codex: no finding) | Auto clock-out and edits change the hours that feed it |
| Weekly overtime: over 40 h at 1.5× (first 8 h per day only); week begins Sunday | Verified, `esa-BC.php` | Pay calc uses Sunday–Saturday; the **timesheet approval week is Monday–Sunday** (`TimeEntryGuard::lockedWeek` takes a Monday) | Two week definitions in one system; a Sunday shift lands in a different week on the approval screen than in pay. Confirm with accountant |
| 30-minute meal break before 5 hours of work | Verified (owner) / Research (ESA wording); `ops_settings.breaks_paid` = 1 | `BreakService::complianceGap` | Check is "any break of 30 min" and skips shifts of 11.5 h or more; see 4 #3, #4 |
| Stat holiday pay: eligible after 30 days employed, wages on 15 of prior 30; worked = 1.5× (2× over 12 h) plus average day | Verified, `esa-BC.php` | In `PayCalculator`; missing from the payroll-summary CSV | A CSV used by hand misses stat pay |
| Vacation pay 4% (6% after 5 years) | Verified, `esa-BC.php` | `PayCalculator` | Seasonal layoff payout "confirm with accountant" (skill row) |
| Record of hours worked each day, kept by the employer; payroll records kept 4 years after employment ends | **Outside skill** (ESA records provision). CRA business records 6 years is in the skill (Research) | Clock entries kept, edited in place | Edits that overwrite the original hours leave no record of what was first recorded |
| Minimum daily hours (2 h, 4 h if shift over 8 h), 8 h rest between shifts, 32 h free per week | **Outside skill** | Not checked anywhere | Unknown; only matters if crews are sent home early or work split shifts |
| Pay on actual time worked; no unrecorded hours | **Outside skill** (general) | Auto clock-out writes a fixed end time | A real 11-hour day recorded as 10 understates wages and overtime |
| Source deductions due the 15th for a regular remitter; ROE within 5 days of end of pay period; T4 by last day of February | Research, `CA.md` | Charlie's calendar `payroll_remit`; ROE/T4 data in Payroll module | Not timesheet-specific; timesheet totals feed them |
| WorkSafeBC: payroll reported and premiums paid quarterly at $1,500+; assessable earnings track T4 boxes 14 and 71 | Research, `CA-BC.md` | Not timesheet-specific | Time totals feed assessable payroll |
| WorkSafeBC working-alone / check-in | **Not in skill** | Silent-phone alert exists (`tracking_silent_alert.php`) | Gap in the skill. Crews work alone on sites; worth a skill row |
| Rounding of paid time | **Not in skill** | None; server rounds to the minute at clock-out | Low |

**Where the app could put a business offside** (each is verified in code, section 4):
1. Auto clock-out fabricates a clock-out of exactly clock-in + 10 h. Real hours beyond that vanish from pay and the overtime split.
2. Clock-entry edits and voids overwrite the old values. The employer cannot show what was recorded first.
3. Meal-break compliance reports "fine" when the only break came after hour 6, and says nothing for shifts of 11.5 h or more.
4. An approved week can be changed by a cron or admin force-close without reopening it.

---

## 4. CODE REVIEW

Codex reviewed 23 web files (timesheet, break, clock, payroll, cron code) and 6 Android files, 2026-11-29 (`scripts/codex-review.sh`, exit 0, code only). I checked each finding against the code.

### Confirmed
| # | Sev. | Finding | Evidence |
|---|---|---|---|
| 1 | High | **Auto clock-out invents the end time.** Any shift open past `auto_clock_out_hours` (default 10) is closed at exactly clock-in + 10 h, with no check for movement, schedule or confirmation. Also fires when the app opens (`clock.php:82` → `TimeclockFunctions.php:150`). A person still working at 11 h loses an hour and the overtime on it. | `auto_clockout.php:65,92` |
| 2 | High | **Clock-entry edits keep no history.** `UPDATE … SET clock_in, clock_out, notes, edited_by, edited_at`; void keeps only the last actor. No `logActivity` in `time-entry-edit.php` or `job-time-entry-edit.php` (counted 0). A reason is not required. | `time-entry-edit.php:173,216` |
| 3 | High | **Meal-break check is too weak.** Passes if any break is 30 min or more, wherever it fell. Shifts of 690 min or more are skipped entirely ("forgot to clock out"), so a real 12 h snow shift with no break is never flagged. | `BreakService.php:77-80` |
| 4 | High | **Approved week can change underneath.** `admin_void` in `time-clock.php` and `auto_clockout.php` do not call `TimeEntryGuard`; recalculation skips approved timesheets (`TimeclockFunctions.php:673`) so stored totals and the payroll summary (which re-sums raw entries) disagree. | `time-clock.php:413`, `auto_clockout.php:89` |
| 5 | Med | **Payroll summary CSV pays unapproved hours and no stat pay.** Codex rated this critical. I rate it Medium: the sheet is a draft that already shows a Status column, and `PayCalculator` (with stat rules) exists elsewhere. The risk is anyone using the CSV as final. | `payroll-summary.php:79,84,172` |
| 6 | Med | **Job-time audit is best effort.** The audit insert is wrapped so a failure is swallowed; the correction still succeeds. | `job-time-entry-edit.php:113,163` |
| 7 | Med | **Break start can double-insert** on a fast double tap or two replays (check then insert, no lock). Already partly covered on the phones by idempotency keys; not shown for the web path. | `BreakService.php:281,301` |
| 8 | High | **Android: one failing queued row blocks every later punch** (head-of-line). A 500 on a deleted visit's job action holds tomorrow's clock-in. Matches the helper's read. | `DayRepository.kt:110-112,241-290` |
| 9 | High | **Android: tracking keeps running after an offline clock-out**; stops only when the clock-out is confirmed. | `DayViewModel.kt:370-383` |
| 10 | High | **Android and iPhone trust the phone's clock** for tap time; the server only flags a skew. | `DayRepository.kt:90-136,301` |
| 11 | Med | Android timesheet: running week "Actual" ignores breaks; overnight scheduled shifts show 0 h; a late response can replace another user's week on a shared tablet. | `TimesheetLogic.kt:41-65`, `DayViewModel.kt:919-935` |
| 12 | Low | Android: unsent punches die with Clear Storage or reinstall. | `DayRepository.kt:101-139` |

### Not real or already fixed
- iPhone "offline punch stamped at drain time", "status fetch wipes the queue", "no breaks", "no timesheet": all from an out-of-date tree. Production sends `client_time` and has breaks and a timesheet. Dropped.
- Codex "critical" rating on payroll-summary: downgraded (above).
- Codex "no finding": overtime math, DST elapsed minutes, prepared statements and CSRF on edit endpoints, forgot-clock-out SMS rules (no URL, ≤160), Android idempotency and ordering. Good.

### Folded in from the onboarding walk (not repeated)
`docs/plans/ittai-onboarding-walk-2026-11-28.md` on production has 28 findings, so the numbers 96–99, 111–115 and 139–145 named in the brief are **not in that file**. I could not read them. Items I did find there that touch time: findings 21 (no-signal banner stays until Refresh) and 28 (banner says nothing about its topic). The queue-freezing, GPS-off start rule and stale-banner themes match my #8, section 4 (Android start refusal) and screen finding S3 below. **Open question for the walker: where are findings 96–145?**

### Verified-by-reading only, not tested
Everything above is from code reading. No tablet was driven. Offline claims are from queue code, not a device test.

---

## 5. SCREEN REVIEW — Android Time Clock and Timesheet (laws-of-ux)

From screenshots in the `android-tabs-stage1-shots` folder (test tenant, light theme): clocked-out, on-break, add sheet, and the admin's week view. I did not drive the tablet.

| # | Screen | What I see | Law | Suggestion |
|---|---|---|---|---|
| S1 | Clocked out | Two Clock in buttons: header pill and full-width. Equal destination, two targets. | Hick; one primary action | Keep the big one; drop the pill or make it a status chip |
| S2 | On break | **Clock out and End break are the same size and weight**, End break is lower. The common action should be primary; Clock out next to it risks a tap that ends the day. | Fitts, von Restorff, error prevention | End break filled and first; Clock out smaller or behind confirm while on break |
| S3 | On break | Header says "On break 0:00" while the card says 0:02:43; "Today: 0 min" under a running break. Two clocks disagree. | Doherty, consistency (Jakob) | One source for the timer; show "Worked today" excluding the break |
| S4 | Both | Footer: "The status above comes from the office system once it has answered. Unsent taps stay listed until accepted." Insider words ("office system"). It reads as a warning without an action. | Tesler, plain language | "Your taps are saved on this phone and will send when you have signal." Show it only when something is waiting |
| S5 | Both | Time sits under Schedule on one screen and under Account on another; the highlighted tab changes. | Jakob, orientation | One home for Time |
| S6 | Add sheet | Clock in is the fifth of five items in the New menu, below Snap a receipt and New quote. The one thing a crew member does twice a day is lowest. | Hick, frequency | Clock in on the main tab only; keep it out of the "New" list or put it first |
| S7 | Week view | Day card says 5 min; the week says Actual 10 min; "Actual 16:05–still on the clock" on a past week; Breaks 0 min while on break. Numbers disagree and "still on the clock" is stale. | Consistency, trust | Show one total per day, flag an open shift from a past day as "needs fixing" with one tap to ask the office |
| S8 | Week view | "Scheduled hours are not supplied for this week" plus "Scheduled —" on every day. Repeated empty state. | Aesthetic-usability, Tesler | Hide scheduled when empty; say it once |
| S9 | Week view | No overtime, no break-compliance hint, no approval status, no way to say "this is wrong". | Peak-end, Zeigarnik, control | See ideas 3, 4, 6 |

Good already: large touch targets, "Clocked out." confirmation with OK, break counter, clear off-the-clock state.

---

## 6. IDEAS, ranked

Ranked by (risk removed + gap to leaders) over effort. Offline behaviour stated for each. All wording would go through the copywriting skill; none mentions a trade.

| Rank | Idea | Law / evidence | Effort | Touches | Offline |
|---|---|---|---|---|---|
| 1 | **Edit history on every time change**: keep old and new values, who, when, required reason; show on the timesheet detail. | Section 3 records rule (outside skill, confirm); Jobber, Homebase, Connecteam all do it (A). | M | Desktop (web) | Office only; unavailable offline, no crew screen |
| 2 | **Smart auto clock-out**: close at the last real activity (last GPS fix or visit action), not clock-in + N hours; ask the person first, put "confirm your hours" on their next open; never fabricate. | ServiceTitan midnight rule with last-activity end (A); finding 1. | M | Desktop cron, iPhone, Android | Prompt queues; punch confirmed when signal returns |
| 3 | **BC-aware break guard**: warn at 4 h 30 min of work with no 30-minute break, count where the break fell, no skip for long shifts. First timesheet product with BC meal-break logic (no leader has it, A). | Findings 3; Zeigarnik, Postel. | M | Desktop, iPhone, Android | Works offline: runs on the phone's own clock and tapped breaks |
| 4 | **Correction request from the phone**: "Fix my time" on a day, crew states what's right, office approves with one tap, original kept. | Connecteam (A); Tesler; finding 2. | M | Desktop, iPhone, Android | Queues like a punch; shows "waiting for the office" |
| 5 | **Show the crew their week the way pay will see it**: overtime hours, breaks netted, approval state ("with the office", "approved"), on iPhone and Android. | Leaders show approval (A); transparency; screen S7, S9. | M | iPhone, Android | Cached last week readable offline; fresh totals when signal returns |
| 6 | **Make the approved lock real**: auto clock-out and force-close go through the same guard; late changes land as a "needs reopening" flag. | Finding 4; Jobber locks (A). | S | Desktop | n/a |
| 7 | **Unstick the Android queue**: park a failing row, let later punches pass, tell the person in plain words. Stop tracking on offline clock-out. | Findings 8, 9; Postel. | S | Android | Core of the offline promise |
| 8 | **Phone-clock check**: compare the phone's clock to the server on open, warn above 2 minutes, store both times on a punch. | Finding 10. | S | iPhone, Android | Skew measured on last contact; punch keeps both |
| 9 | **Shared-device kiosk**: PIN clock-in on a tablet for crews that share a truck. No leader's page for Jobber, Housecall Pro or ServiceTitan (A absence); QBT, Connecteam, Homebase have it. | Differentiation; fewer logins. | L | Android tablet, desktop admin | Queued per person, owner-scoped (already half there) |
| 10 | **Week-end "looks right?" sign-off**: crew confirm hours before approval, so payroll questions get answered while the week is fresh. | ServiceTitan, Connecteam (A); Peak-end. | M | iPhone, Android, desktop | Queues |
| 11 | **Payroll summary = payroll engine**: make the CSV pull from `PayCalculator` (stat pay, approved-only default, unapproved shown separately). | Finding 5. | M | Desktop | n/a |
| 12 | **One clock, one number** on the Android Time screen; End break primary; Clock in not in the "New" list; plain footer. | S1–S8. | S | Android | Unchanged |
| 13 | **Geofence "auto-start or just remind" choice** per business. | Jobber offers both (A); Connecteam auto clock-out. | S | Desktop settings, apps | Geofence fires on-device; reminder shows without signal |
| 14 | **Rest-rule and minimum-daily-hours warnings** (BC): 8 h between shifts, 2/4 h minimum, 32 h weekly rest. Only after the rules are read at gov.bc.ca. | Outside skill; grade C until read. | M | Desktop | n/a |

---

## 7. DECISIONS FOR TIM (max 8, recommendation first)

**Decided 2026-11-30 (Tim): go with the recommendation on all eight.** Decision 6 is revised: use the BC Sunday–Saturday week for pay, overtime and the approval lock (CRA has no say; it works from pay periods). Ask the accountant only to confirm pay-period boundaries. Each build is non-trivial and needs its own plan before code; order: 1, 2, 3 (and the queue block), then 4–6, 8 in parallel, 7 last.

1. **Auto clock-out: stop inventing an end time?** Recommend yes: close at last real activity and ask the person to confirm (idea 2). Today it can understate hours and overtime.
2. **Keep the old values on every time edit?** Recommend yes, with a required reason (idea 1). Needed for a defensible record of hours.
3. **Approved weeks: block the cron and force-close too?** Recommend yes, small change (idea 6).
4. **Build a BC meal-break guard as a selling point?** Recommend yes: no leader has one (idea 3). First confirm the ESA wording at gov.bc.ca.
5. **Let crew ask for a fix and see their week with overtime and approval?** Recommend yes, iPhone and Android together (ideas 4, 5), per your "Android reaches the same job" rule.
6. **Which week is "the week"?** Pay uses Sunday–Saturday, approval uses Monday–Sunday. Recommend asking the accountant, then using one definition everywhere.
7. **Kiosk mode for shared trucks: now or later?** Recommend later, after 1–6; it is the biggest build (idea 9).
8. **Add three skill rows (ESA records and rest rules, WorkSafeBC working alone) to the regions skill after reading the sources?** Recommend yes; today they are grade C and drive nothing.

**Waiting on Tim:** the eight decisions above. Also: the walk findings 96–145 mentioned in the brief are not in the doc on production; point me to the file if you want them folded in.

---

Tests n/a (docs only) · Codex ✓ (web 23 files, Android 6 files, findings verified) · Deployed no · Checked live no (code reading and screenshots only; no tablet driven) · Waiting on Tim: decisions 1–8

---

## Addendum (2026-11-30): time-clock findings from the Android walk

Source: `docs/plans/ittai-onboarding-walk-2026-11-28.md` on branch `claude/laws-of-ux-skill-1f9262` (commit 9cf475d5f), rounds 18–23. Evidence grade B (another session's walk and code review; I did not re-run them). "V" in the walk means the finding was re-read in code. These add to Part 4 (code review) and Part 5 (screen review); none changes the BC rules in Part 3.

### Hour-loss and queue traps (add to Part 4)
| Walk # | Sev | What | Why it matters for timesheets | Offline behaviour today |
|---|---|---|---|---|
| 139 / 156 (V) | High | An empty or non-JSON 4xx, any 5xx, or a 200 with `success:false` counts as "retry", and the queue stops at the first waiting row (`DayLogic.kt:333`, `DayRepository.kt:254,284-290`). | One refused visit action stops the clock-out behind it. Same family as my queue-block finding. | Queues, but a bad row blocks everything after it. |
| 140 (U) | High | Offline Start then Complete queues a second Start (`DayViewModel.kt:271-309`); the server answers "Timer already running" as a 500, which is retried forever. | Job time after that point never reaches the sheet. | As above. |
| 141 (U) | Medium | A clock-in the server declines to record (phone clock more than 7 days off) answers `recorded:false` and stays in the queue forever (`DayRepository.kt:336-350`). | A silently missing shift. | Queues; never clears. |
| 142 (U) | Medium | A replayed offline Start omits `queued_at`, so the special-request gate may not see it as a replay (`timer.php:122`). | Possible wrong refusal of an honest offline start. Not read on the server side. | Queues. |
| 144 (U) | Low | A clock-in tap held behind the location notice is kept only in memory (`DayViewModel.kt:392,408`). | A process kill loses the tap and its time. | Lost. |
| 145 (U) | Low | Punch location is gated only by the OS permission, not `app_tracking_enabled` or recorded consent. | Conflicts with "GPS off by default". Confirm. | n/a |
| 155 | High | A refused trip report blocks every later trip report (`TripReportQueue.kt:52`). | Trip time and cost for the day. | Blocks. |
| 96 | High (trust) | Visit Start/Complete showed "waiting to send" for over 2 minutes on full Wi-Fi; cause not found. | The "when signal returns" wording is wrong if the cause is not signal. | Queues; cause open. |

Verified good in the walk (111): the native Android Time Clock saves a clock-out on the phone first and sent it with no duplicate after airplane mode was turned off.

### Screen and copy findings (add to Part 5)
- 113: a banner shows the server's own sentence ("Not accepted by the office system … Location is required to start a job timer"). Plain-words version with a button. 119: the Time Clock footer is jargon (`DayScreens.kt:1667`).
- 114: banners ("waiting to send", old refusals) stay after the item has sent. Clear on resolve; keep refusals until dismissed, saying which visit.
- 120: Clock out and Start break look identical, stacked (`DayScreens.kt:1648,1664`). Make break quieter. Von Restorff, Fitts.
- 126: the clocked-in dot pulses forever with no reduced-motion check (`TimeChip.kt:144`).
- 175: Clock in moves between screens in landscape.
- 112 / 132: location notice not seen on a GPS-off tenant. 132 (Play policy, medium): location permission can be requested without the prominent disclosure on the tracking setup screen and "Use my location". 115 is the open A/B/C choice on a GPS-off tenant that cannot start a visit.
- 133 (low): a plaintext token fallback for the shift token if the Keystore refuses.
- 157 / 146 (high, privacy): sign-out leaves schedules, names and GPS history on the phone, and the quote/invoice outbox is not keyed by business. Not timesheet-specific, but it covers the same phones.
- 338-340 (infra): the Ittai Android app has no remote push, so break and clock reminders are local only.

### Effect on the ranked ideas and decisions
- Idea "clear the queue block" (Part 6) gains weight: three independent findings (139, 140, 155) now point at head-of-line blocking. Recommend one fix, with refused rows shown and never blocking.
- Decision on GPS-off tenants gets a third voice (115, 145): decide whether a punch location is stored without consent.
- Findings 96–145 from the original brief are now accounted for; the ones not listed above are not about time entry.
