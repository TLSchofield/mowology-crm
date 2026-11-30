# Plan: one stuck queued item must not block the rest (Android day queue)

Status: PLAN, not built. Source: timesheets review (`function-review-timesheets-2026-11-29.md`) and walk findings 139, 140, 141, 142, 155, 156. Tim: "all yes" (via the Laws of UX session, 2026-11-30).
Boundary: the GPS-off start refusal (`LocationRefusal`, rule A) is the time-clock session's work, on `claude/android-native-timeclock`. This plan builds on it and does not touch it. That branch has uncommitted edits to `DayViewModel.kt` and `TrackingSetup*`, so build only after it merges, on top of the merged tree.

## The problem, in code
- `day/DayLogic.kt` `classifyAnswer`: every 5xx, every 2xx with `success:false` and every 4xx with no JSON body is WAITING.
- `day/DayRepository.kt` `drainLocked`: returns at the first WAITING row, so everything behind it, clock-out included, never sends. `bump()` counts attempts, but nothing reads the count.
- Server turns refusals into 500s (`timer.php:329`, "Timer already running", "Job not found") or 200 `success:false` (`timer.php:313`).
- `DayViewModel` queues a second Start after an offline Start then Complete (finding 140), which hits "Timer already running".
- `TripReportQueue.next()` returns refused rows first (finding 155).

## Unknowns and how each is settled (cheapest first)
| Unknown | Source | Settled by |
|---|---|---|
| Which server answers are refusals, not outages | `timer.php`, `TimeclockFunctions.php`, `clock.php` | Read once; list each thrown business message and its HTTP code in a table in the PR |
| Whether `TimerService`/`timer.php` can return 409/422 with JSON instead of 500 | same | Server change is small and separate; Android must still cope with the old 500 (older server, other tenants) |
| Does `SpecialRequestGate` need `queued_at` (finding 142) | `SpecialRequestGate::check()` | Read it; one line of reading |
| Is the "2 minutes waiting on Wi-Fi" (96) this bug | outbox log on the tablet | Not settled by reading. Add the server code and message to the stuck-item row so the next walk shows it. Not a precondition. |

## Design
1. **Classify by what the server said, not by what is easy.** Pure function in `DayLogic.kt`, with tests. WAITING only for: no answer, 401, 408, 429, 502/503/504. REFUSED for every other 4xx (empty or HTML body included) and for 200 with `success:false`. A plain 500 gets a retry budget: 3 attempts spaced by the next drain, then it is STUCK (kept, shown, not blocking). 
2. **A stuck or refused row never blocks later rows.** Drain skips it and carries on, except where a later row depends on it (same `groupKey`: Start then Complete; dependents wait with it and are listed under it). Clock-out and clock-in are independent of visit-timer rows.
3. **The person sees it and can act.** Today's trust line names stuck items ("1 item needs you") and opens a list: what it was, when tapped, the server's plain-words reason, "Try again" and "Discard". Discard asks once. Discarding a clock row says that the hours will be missing and offers to tell the office. Copy through copywriting, one Laws of UX pass.
4. **Never lose a clock row silently.** A clock-in/out row is never auto-discarded; only the person discards it. Server `recorded:false` (finding 141) becomes a refusal with the server's message.
5. **Fix 140 at the source:** "timer running" is derived from a pending `start` row as well as the cached status; `load()` never overwrites `timerVisitId` from a cached status while a start is pending.
6. **142:** replayed Start sends `queued_at` as well as `queued`, if `SpecialRequestGate` needs it.
7. **155:** `TripReportQueue.next()` returns pending/sending rows only; refused rows stay for the UI.
8. **Server (separate, small, needs Tim's yes to deploy):** business refusals in `timer.php` return 409 with the JSON message instead of 500. The phone is correct either way.

## Offline line (crew-facing)
Works: taps are saved on the phone first and send when signal returns, in order. Queues: everything, including after a bad row. Unavailable: nothing new. Changed: a bad row no longer holds the others; it is shown as "needs you".

## Steps and proof
1. Pure classifier and drain-order functions + unit tests for every row of the table above (an empty-body 403, HTML 502, 500 three times, 200 `success:false`, 401, offline). Proven by `./gradlew testIttaiDebugUnitTest` (or the project's test task).
2. Drain loop change, tested with a fake queue: stuck row first, clock-out behind it must send; dependents wait with their parent; discard removes only that row.
3. 140: a test of Start offline, Complete offline, reconnect: one Start, one Complete.
4. UI list + copy. Screenshot on the tablet only by the walker; I do not drive it.
5. Codex builds (`scripts/codex-build.sh`), I review against the real code. If exit 75, `web-builder` agent for PHP, Claude for Kotlin with a fresh read.

## Tests, push, rollback
Full Android unit suite green before every push. Push to my own branch only. Nothing deployed. Rollback: revert the commit; the queue table schema is unchanged (stuck state derived from `attempts` + classification, no migration). If a migration proves needed, it goes behind its own plan.

## Order
After the time-clock branch merges: steps 1–2, then 3, 5–7, then 4, then the server piece last.
