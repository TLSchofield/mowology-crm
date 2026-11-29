# Ittai Android: living test plan (started 2026-11-29)

Tim, 2026-11-29: "create a testing plan that is continually updated so that it becomes more efficient"; "once tablet is fully tested run full test on emulator"; "the app should be fully native and complete".
This file is the plan, the status board and the efficiency log. **Every walk round ends by updating it** (rules at the bottom). Findings themselves stay in `ittai-onboarding-walk-2026-11-28.md`; this file holds what to test, how, and what is already proven.

## Rules for every walk (learned the hard way)
1. **Drive by label, never by remembered coordinates.** `scripts/android-walk.sh tap "Label"`; it checks the app is still in front after every tap. (2026-11-29: a blind coordinate loop walked off the app onto the launcher; 4 of 5 screenshots were the wrong screen.)
2. **One build, one install, timestamp-checked.** `scripts/android-walk.sh install <review-worktree>` refuses a stale or failed build. "Launcher shell returned" notices are not build completion.
3. **Start every round from a cold start** (`cold`), not from whatever the last round left open.
4. **Look at the screenshot before the next step** when the next step depends on what is on screen. Chain steps only when each is verified by `wait "Label"` or `fg`.
5. **Never press Send, File receipt, Discard, Delete, or Approve on anything that could reach a real person or the live books.** Test tenants only (`samtest`, `rehearsal`); fake data only (fake names, phone 604-555-xxxx, example addresses); no real coordinates written anywhere.
6. **State offline behaviour for every crew/field feature** and test it: request fails, app restarts offline, connection returns (order kept, nothing duplicated).
7. **Laws of UX on every idea, layout and message, including the walker's own** (one finding per element, law named). Polish is in scope. **Feedback is considered, never automatically done** (Tim, 2026-11-29): a finding goes to the builder as a problem plus the law at stake and a suggested fix; the builder weighs it (the law informs, the owner's data decides), and reports "did / did differently / declined, and why". The walker re-checks what was actually built, not what was asked. Copy goes through the copywriting skill and its Chief check before it is built.
8. **Two failed fixes = stop and get data** (outbox log, debug panel), not a third guess.

## Environments
| Device | Serial | App | Notes |
|---|---|---|---|
| Samsung tablet SM-T227U | `R9PT10Q650H` (default) | `ca.ittai.crew` ittai debug | SIM present, location ON in settings, app location permission ungranted (so the real sequence shows). Wi-Fi + cellular. Debug build is slow on cold start (6 to 7 s). |
| Emulator | `emulator-5554` (`ANDROID_SERIAL=emulator-5554`) | same APK | Needs a login (not yet set up). Use after the tablet pass is clean. |
Test business: `samtest` (owner "Sam Rehearsal", tracking OFF, GPS off, native switches from the feed). A tracked user is needed to see the location notice: **Tim (or the Employees web page) must switch tracking on for the samtest user; `prod-run.sh` runs on Mowology's database and must NOT be used for tenant data.**

## Build and install loop (merge branches into the review worktree, then)
```
cd <review-worktree>; git fetch; git merge --no-edit origin/claude/android-receipts origin/claude/android-onboarding origin/claude/android-new-invoice origin/claude/android-native-timeclock   # (+ any new branch)
rm -f .done build.log; touch .started; cd android && (JAVA_HOME=... ANDROID_HOME=... ./gradlew --no-daemon testIttaiDebugUnitTest assembleIttaiDebug -q > ../build.log 2>&1; echo "exit $?" > ../.done) &
# wait on .done newer than .started, then:
scripts/android-walk.sh install <review-worktree> && scripts/android-walk.sh cold
```
Never `./gradlew --stop` (other sessions share the daemon). Memory errors: several sessions compile at once; the build retries in-process and still passes.

## Status board
Legend: ✓ verified on device (commit/date) · ◐ partly · ✗ failing (finding) · – not yet tested · n/a
| Area | What to test | Tablet | Emulator |
|---|---|---|---|
| Cold start | tab bar from first frame; no "Nothing needs you" flash; kept batch does not reopen | ✓ 2026-11-29 (86, 105) ; time to first frame ~6 to 7 s debug, measure on release | – |
| Sign-up and onboarding | every step, skip each step, back, text size 1.3, "guided not forced" | – (samtest already onboarded) | – |
| Add fan | all 9 items in order; greyed items answer a tap with the right head; chain unlocks after client+job | ✓ fan, Sam explainer, Task/Product/Service/Snap-an-invoice dialogs (this round) | – |
| Client + job | New client form (Client+job, Prospect only), keyboard covers fields (98) | ◐ form ✓, 98 open | – |
| Visit | start, complete, photos, skip; queue drains; refusal wording | ✓ queue drained after 6eba60d; ✗ raw refusal text (113), stale banners (114) | – |
| Time clock | clock in/out, break, offline clock-out, reconnect; location notice; GPS-off start | ✓ native screen, offline queue (111); location notice – (needs tracked user) | – |
| Invoice from visit | Finished visits, Create draft, drafts list | ✓ (99); ✗ list not updating (101), date "M11 29" (100), $0 (104) | – |
| Invoice manual | New invoice, line, GST, Save draft | ✓ live server (106) | – |
| Invoice review + Send | review before Send, confirm, PDF, recipient | ✗ no review (103) built by new-invoice session, not yet pushed | – |
| Quote | picker, lines, send | ◐ picker seen | – |
| Receipts | camera, read, failed read, retake, batch, keep for later, file, duplicates | ◐ many seen; ✗ pill squeezed (90), reader totals differ (91) | – |
| Money | empty state, overview, GST, export | ◐ empty state ✓ | – |
| Kaname / Penny / Otto / Sam | questions, answers, explainers, portraits (93) | ◐ | – |
| Product / Service | Product label dialog ✓; Service form (branch built, server files not deployed) | ◐ | – |
| Snap an invoice | reader, learn, review | ✗ greyed "Coming soon" (Android half not built) | – |
| Account / sign-out | native sign-out (today: "Sign out in the web app"), switch business | ✗ | – |
| Offline matrix | each queued action: save, restart, reconnect, order, duplicates | ◐ clock-out ✓, receipts ✓ earlier | – |
| Accessibility | text scale 1.3, TalkBack names, contrast, touch targets 48 dp | – | – |
| Motion | Otto border drawing, fan pulse, opening | – (Otto needs a real BC address) | – |

## Regression checks (each past finding becomes one cheap check; delete a check only when automation covers it)
`cold` lands on Schedule (105) · tab bar present at first frame (86) · Add fan lists 9 items (87) · Invoice screen has "New invoice" (88/95) · queued Start+Complete drains with samtest (96) · finished visit shows under Finished visits (97) · "Draft saved. It gets its number in a moment." (102) · clock-out offline queues once and sends once (111) · explainer for a greyed item names the first missing step (92).

## Efficiency log (what each round saved, and what to automate next)
| Date | Change | Effect |
|---|---|---|
| 2026-11-29 | `scripts/android-walk.sh` (label taps, foreground check, `cold`, `install` with stale-build guard, `offline`) | Replaces scratchpad `tab.sh` and hand-written loops; removes the wrong-screen failure. |
| 2026-11-29 | Findings in one doc, status here | One place to read before a round. |
| next | **Scripted smoke path** (`android-walk.sh smoke`): cold, each tab, open fan, each fan item, back; snaps + labels per step into one folder; fail on first wrong foreground | Cuts a 30 to 40 call walk to one call for the regression checks. |
| next | **UI-state assertions** instead of eyeballing: `wait "Label"` for every expected string; screenshots only for new or changed screens | Fewer images to read. |
| next | Seed a **tracked test user** and a **real BC test address** once; keep their (fake) details here, never real coordinates | Unlocks location notice and Otto border drawing. |
| next | Run the unit suite and the walk from one command; record exit and timing in this table | Round time trend. |

## Update protocol (end of every round, five minutes)
1. Change status cells to what was seen, with the commit or date. Never mark ✓ for something only built or unit-tested.
2. Turn each new finding into either a regression check or a status cell.
3. Add one line to the efficiency log: what took longest this round and the single change that would shorten it; do that change next round.
4. Remove steps that the script now covers; keep the rule they came from.
5. Commit this file with the round's findings.
