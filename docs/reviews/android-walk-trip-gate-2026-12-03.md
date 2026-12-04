# Android walk, stages 3 and 4 (clock + trip gate + offline), 2026-12-03
Build 2.2.38 (70) = 2.2.37 code, Samsung A32, QA business (qatest), QA driver. Server rows read with prod-run (read-only).

## Passed
- Upgrade over 2.2.35 keeps data; the old queue (clock-in behind two doubled-path recorder rows) drained in one go.
- Driving question: Yes opens the trip form; it does not loop.
- Self-update path (see self-update-walk-2026-12-03.md).

## Failed or open (priority order: trapped user first)
1. **TRAPPED USER, offline: the trip gate has no vehicle list offline.** Answer "Yes" with no signal: the screen says "Status has not been loaded" and shows no vehicles, so "Choose a vehicle" can never be satisfied; the only ways out are leaving the app or "I'm not driving". Vehicles must be cached on the phone, and the declaration queued with the time it was given (offline rule: works as normal / queues). Regression row for stage 3 and 4.
2. **The gate's only exits are Queue report, Manager override and "I'm not driving".** A driver who cannot finish the report uses "I'm not driving" to get on with the day: exactly Nigel's 2026-12-03 07:53:05 (driving) then 07:53:21 (not driving) with no trip report saved, and the same pattern on 26 and 27 Nov. The wrong answer is the easiest door. Needs: a visible, honest way to continue the day that does not record "not driving" (e.g. "Do this later" with the gate returning), and the real reason shown ("no vehicle list", "no signal").
3. **Stale status text:** "Declaration: Sent" (green) is shown while a new declaration failed ("Choose a vehicle") or while offline. Say "Saved on this phone, waiting for signal" or nothing. (Truthful labels; Laws: Doherty feedback.)
4. **Layout glitch:** on the trip screen the cards overlap and clip text mid-line ("Offline. Queued reports" cut at the card edge) at the Samsung's large text size.
5. **Back from the trip gate leaves the app** (lands on the home screen) instead of staying or asking.
6. **Server and phone labels:** the Android app sends declarations with `source: "ios"` (Nigel's rows and the QA driver's say "ios"). Wrong platform label; it makes diagnosis misleading. Fix at the source.
7. **A shift was closed on the server with no note** (QA entry 4, clock_out 18:03 phone time, 121 minutes, edited_by empty, no auto-complete note). The auto_clockout cron only closes at the exact threshold with a note, so something else did it (another device signed in as the QA driver?). Not found yet; check the tablet. The app handled it correctly (shows Clock in again).

## Not yet walked
Pre-trip report completion (needs a vehicle online), post-trip, clock-out online; airplane-mode queue for punch/break/receipt with restart (the declaration part found item 1 first); text size 2.0; 15 minutes of use; Mowology flavour and Nigel's 2.2.24 upgrade.
