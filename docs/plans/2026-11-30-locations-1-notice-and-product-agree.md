# Plan 1 of 2 — Make the location notice and the product agree

Status: PLAN ONLY, nothing built or deployed. Source: `function-review-locations-2026-11-29.md` (decisions in its section 10: GPS-off rule A, decisions 2-8 yes).
Rule for this plan: no real coordinates, addresses or names in any file. Crew names never reach client-facing output. No trade words in new schema or copy. Copy goes through the copywriting skill, then polish.

## Goal
What the notice (`TrackingConsentService`, version `2026-09-v1`) tells a team member is true in every app, and the server enforces it:
1. They can withdraw consent inside the app, in two taps, and tracking stops at once.
2. They can see their own recorded day.
3. The notice states a rate the server and apps really keep.
4. When their tracking is off, a visit start sends and stores no coordinate (rule A).
5. Consent enforcement (`tracking_consent_required`) is ON, only after 1-4 are live in the apps people use.
6. The Android Play build has a foreground-location disclosure shown before the first location request.

## Unknowns and how each is settled (cheapest first)
| # | Unknown | Settled by |
|---|---|---|
| U1 | Does iPhone have a withdraw button? `APIEndpoints.swift` names the `withdraw` action; no screen found in the review. | `grep -rn "withdraw"` over `ios/`, then open the tracking settings screen in the simulator (see Directions: DEBUG launch flags). |
| U2 | Does Android (separate repo `mowology-android`) have a withdraw button or an own-day screen? | Read that repo's tracking settings screen and its `tracking` API calls; ask `researcher` agent (Haiku) for file:line only. |
| U3 | Does a read endpoint for "my own recorded day" exist? Review confirmed the dossier promise, not the screen. | `grep` `app/Modules/Schedule/Api/` and `Team/Api/` for a per-user trail read; `graphify touches` the trail query. If none, plan it as a new thin read in a service. |
| U4 | What rate do apps really send? iPhone 60 s / 15 s, Android 30 s default, 60 s with background permission, 5 s on-site. | Read the two policy tables and `TrackingIngestService::policy()`. Then word the notice to the truth: "about every 30-60 seconds while you are clocked in, more often on a work site". Do not promise a rate the server cannot enforce. |
| U5 | Which users currently have no current consent row (flipping enforcement stops their tracking)? | Read-only count via `scripts/prod-run.sh` (preview mode, no `--commit`): users with tracking on and no row at `DISCLOSURE_VERSION`. Report counts only, no names. |
| U6 | Is the BC regulator's guidance consistent with the notice wording? | Tim's decision 6: read the OIPC BC PDFs directly (grade B today) BEFORE the notice is re-versioned. |
| U7 | Exact Play requirement for the disclosure text and where it must appear. | Re-read Google's prominent-disclosure policy page (one fetch); check the Play build's manifest. Earlier Codex audit (`2026-11-14-android-play-data-audit.md`) said no native disclosure was found: confirm in the current code. |
| U8 | Do offline-queued starts (`gpsOptional`) still need to work under rule A? | Yes by design: with tracking off no coordinate is required at all; with tracking on the queued flag stays the offline escape hatch. Prove with the offline tests below. |

## Steps (each proven before the next)
**Step 0 — read and settle unknowns.** U1-U7 answered in a short notes file; nothing changes. Proof: notes file lists answers with file:line.

**Step 1 — Server: rule A.** In `startJobTimerLocked` (`app/Modules/Team/Services/TimeclockFunctions.php`, the `require_gps_for_job_start` gate): require a start location only when the user's tracking flag is on (the same flag `TrackingIngestService::policy()` reads). When it is off: no `LocationRequiredException`, and any `lat`/`lng` sent are discarded, not stored on the time entry or the visit. Keep `$autoStarted` and `$gpsOptional` behaviour. New logic lives in a small service method, not the page file (cardinal rule 10); the function calls it. Proof: unit tests (below) fail first, then pass; `vendor/bin/phpunit` green.

**Step 2 — Server: own-day read and consent state.** Add (or reuse, per U3) a read that returns the caller's own recorded fixes for a day, capped to the retention window, for that user only (permission by user id, never by role name). Add the current consent version and `required` flag to the existing tracking status response if not already there. Proof: API tests, including "user B cannot read user A".

**Step 3 — Notice text.** Draft the new notice through the copywriting skill, check with the laws-of-ux skill and plain-language guide, then polish. Truthful points only: what is collected (only while clocked in, outside a tapped break), how often (per U4), who sees it, retention (90 days fixes, 180 days visit points, per plan 2), how to withdraw, how to see your own day, and the phone number as contact. Bump `DISCLOSURE_VERSION` only AFTER the apps below ship, because a bump asks everyone to re-consent. Proof: copy review by Tim; test asserts the text has no rate or retention number that differs from the settings that drive it (build the numbers from settings, as `disclosure()` already takes retention days).

**Step 4 — iPhone.** Withdraw button on the tracking settings screen, with a plain confirm line and the effect stated ("Tracking stops now. You can turn it back on any time."). Own-day screen. When tracking is off, the visit-start call sends no coordinate. Proof: simulator render with the synthetic-data launch flag; type-check; offline test.

**Step 5 — Android (repo `mowology-android`, native screens).** Same three items. Plus the Play foreground-location disclosure: a dialog shown before the first location request in the Play build (nearby properties, new client at current location, geotagged photos), text per U7, Allow / Not now. Background location stays out of the Play build. Built through `scripts/codex-build.sh` per the project rule, Claude reviews. Proof: local tenant harness; denied-permission case; AAB manifest check (the Play audit's open item).

**Step 6 — Web settings page.** Fix the wording "only during active job timers" to "while you are clocked in". Same withdraw action on the web for people without a phone app.

**Step 7 — Turn enforcement on.** Only when steps 1-6 are live and U5 shows the count of users without consent is understood. Set `tracking_consent_required` = 1 in `time_clock_settings`, with the date written in the decision log. Before flipping, send each affected team member the consent prompt in-app (not by SMS with links). Proof: after the flip, one test user without consent records no fixes; one with consent records fixes; counts of silent phones in `TrackingHealthService::sweep()` explained.

## Offline behaviour (one line each)
- Withdraw consent: **queues and sends later** (the app stops collecting at once, locally; the server is told when signal returns; the server also discards any fix that arrives dated after the withdrawal).
- Own-day view: **works as normal for the local copy; the server copy is unavailable offline** (say so on screen).
- Visit start under rule A: **works as normal** (tracking off: no coordinate needed; tracking on: queued start keeps `gpsOptional`).
- Disclosure dialog: **works as normal** (local, shown before the first request).
- Consent record: **queues and sends later**; until acknowledged the app treats the user as not consented.

## Tests
- Unit (`tests/Unit/...`, register new service in `tests/bootstrap.php`): start with tracking off and no coordinate = allowed, nothing stored; start with tracking off and a coordinate = coordinate discarded; start with tracking on and no coordinate = `location_required`; auto-start unchanged; queued start unchanged; consent withdrawn then fix arrives = rejected; consent enforcement off = unchanged behaviour; own-day read is self only.
- Notice test: numbers in the text come from settings.
- Apps: withdraw tap, restart offline, reconnect (order kept, nothing duplicated), queue caps unchanged.
- Codex review (`scripts/codex-review.sh`) before deploy: this touches crew apps, auth and consent. Exit 75 = `code-reviewer` agent.

## Rollback
- Step 1: gate change is one small method; revert the commit. Setting `require_gps_for_job_start` stays as the lever.
- Step 7: set `tracking_consent_required` back to `0` (instant, no deploy).
- Notice version: keep the old text in git; a bumped version can be re-pointed, but consents already given to the new version stay recorded.
- Apps: ship behind a server switch (`location_withdraw_ui`) so the button can be hidden without a store release. Android Play build is the slowest to roll back, so ship the server steps first.

## Needs Tim's yes (before each, not now)
1. The final notice wording (step 3).
2. The date to turn enforcement on (step 7), and that people without consent stop being tracked from that moment.
3. Release of the iPhone and Android builds (TestFlight is automatic on push; Play needs a manual upload).
4. Whether the separate "record where visits start" setting (off by default) is built now or later (this plan leaves it out).
5. Reading the BC regulator PDFs first (decision 6): this plan blocks step 3 on it.

## Order and dependencies
Steps 1-2 server first (safe, invisible). Step 3 waits on U6. Steps 4-5 can run in parallel in separate worktrees (iOS touches only `ios/`, Android only its repo). Step 7 last. Plan 2 (retention and the live map) is independent and can run beside steps 1-2, but its notice numbers (90 / 180 days) must match step 3.
