# Plan 2 of 2 — Purge every location table, and hide named last positions after clock-out

Status: PLAN ONLY, nothing built or deployed. Source: `function-review-locations-2026-11-29.md` findings F2, F3, F8 and decisions 4 and 5 (yes).
Rules: no real coordinates, addresses or names in any file. Crew names never reach client-facing output. Neutral wording (no trade words) in new schema and copy.

## Goal
1. Every table that holds a precise location is deleted on a schedule that matches the notice (90 days for fixes, 180 days for visit points; confirm per table below).
2. A failed purge is reported as a failure, never as success.
3. The live map shows a person's position only while they are clocked in; after clock-out the name and last position are gone from the live view (history for the office stays inside retention).

## Unknowns and how each is settled
| # | Unknown | Settled by |
|---|---|---|
| U1 | Exact list of tables with coordinates. Found: `crew_location_history` (purged), `visit_gps_points` (purged), `job_location_samples`, `job_geofence_events`, `compliance_events`, `vehicle_location_pings` (purge method exists, unwired). | `grep` migrations and schema for `lat`/`lng`/`latitude`; `scripts/prod-run.sh` read-only `SHOW TABLES`/column check; `/schema` command. Report names of tables only. |
| U2 | Does any feature need data older than the window? e.g. client route proof (`RouteProofService`) reads fixes for a visit; geofence events back visit timing and billing disputes. | `graphify touches` each table; read readers. Where a reader needs older data, keep the DERIVED fact (arrival time, duration) and drop the coordinate (see Steps). |
| U3 | Retention number per table. Notice says 90 (fixes) and 180 (visit points). Truck pings are vehicle, not people, but still location. | Tim's decision 4 says confirm 90 / 180 and cover all tables. Default for samples/events = 90 days for raw samples, 180 days for geofence events (they are visit-level), vehicle pings 90 days. Tim confirms in the "needs your yes" list. |
| U4 | Row counts and oldest rows (how big is the first purge?). | Read-only `prod-run.sh` counts. Big first delete must be batched (LIMIT loops) to avoid long locks on shared hosting. |
| U5 | Which cron runs the purge and how it records outcome. `Privacy/Cron/data_retention.php` writes `success` even when a sub-purge returns -1 (F8). | Read the cron and `cron_runs` writer; fix the status logic. |
| U6 | Which screens call the live query: `crew-location.php` GET `live`, `crew-map.php`, `crew-trails.php` (24 h windows). | `graphify touches` the three; check web, iPhone Team tab, Android. |
| U7 | Is "after clock-out" judged by an open clock entry? | Use the same notion as `TrackingIngestService::shifts()` (open clock entry, break excluded). Prove on test data. |
| U8 | Privacy law need: must the office still see where a person was at the time of a safety check-in (working alone)? | Keep that as a separate, explicit, time-boxed rule if Tim wants it; this plan does NOT include it. Flag to Tim; no change without his yes. |

## Steps (each proven before the next)
**Step 0 — settle U1-U7.** Notes file with table list, readers, counts. No code. Proof: table list reviewed against the schema.

**Step 1 — Retention service.** Extend `PrivacyService::purgeExpiredLocationData()` to cover each table in U1, using retention days from settings (the same values `TrackingConsentService::disclosure()` prints, so notice and purge cannot drift). Delete in batches. Where a reader needs a derived fact past the window (U2), compute and keep the fact first (event time, dwell minutes), then delete the coordinates. Wire `TruckLocationService::purgeOlderThan()` into the same run. New logic in the service, not the cron page. Proof: unit tests with seeded old and new rows in each table: old gone, new kept, derived facts kept.

**Step 2 — Honest status.** The cron fails (non-success status, named cause, per the "cron failures name the cause" rule) when any sub-purge returns -1 or throws; the result lists per-table counts. Proof: a test that forces one purge to fail and asserts the run is recorded as failed and names the table.

**Step 3 — Dry run on production.** Run the purge in preview mode (counts only) via `scripts/prod-run.sh`; Tim sees the per-table counts BEFORE anything is deleted. Then a first real run, batched, with Tim's yes. Proof: counts before and after match; a spot check that the notice's 90 and 180 days are true.

**Step 4 — Live map: only while clocked in.** In the three live queries, require an open clock entry (not on a tapped break if Tim wants breaks hidden too: recommendation yes) and drop the 24-hour "last seen" window for named display. After clock-out the person shows as "off the clock" with no position. Office history views keep working inside retention but are labelled "history", never "live". Fix at the query layer in one service used by all three, so web, iPhone and Android get it together (parity). Proof: tests with a person clocked out 4 hours ago (not returned), clocked in (returned), on break (per decision), plus a render check of the live map on web; iPhone Team tab render in simulator.

**Step 5 — Adjacent findings that share the files (recommended, each separate commit).** F4 (the plus or minus 120 s grace stores fixes outside the shift: confirm it is wanted for clock-in sync, otherwise cut it to 0 for storage and keep it for arrival matching) and the geofence sample sync gap F1 (add shift, break, tracking and consent checks to `sync_samples`). Both belong to the same promise as the notice; both need Tim's yes before starting because they change what is recorded.

## Offline behaviour (one line each)
- Purge and live-map changes are server-only: **unavailable offline by nature** (no crew-facing action; crew apps unchanged).
- Live map on a phone with no signal: **shows the last downloaded view marked "as of <time>"**, and never shows a named position older than the clocked-in window the server returned.
- Offline queued fixes that arrive after the retention window: **rejected by the server** (older than the window), and the app drops them after the server's answer.

## Tests
- Unit tests per table (old / new / derived fact kept), batching, failing sub-purge recorded as failed, cron names the cause.
- Live queries: clocked in, clocked out, on break, never clocked in; self and other-business isolation.
- Docs test (`tests/Unit/Docs/HeadSkillsTest.php`): update the Otto skill (`references/crew-and-gps.md`, `traps.md`) in the same commit when names change.
- Codex review before deploy (location data, crew apps, consent). Exit 75 = `code-reviewer`.
- `vendor/bin/phpunit` full run before each commit.

## Rollback
- Deleted rows cannot be restored: that is the reason for Step 3 (counts first, Tim's yes, batched, one table at a time with a recent database backup confirmed by Tim before the first real run).
- Cron change: revert the commit; the cron registry entry can be paused in the Database Manager.
- Live map: revert the query change; or set a switch `live_map_clocked_in_only` = 0 (add in Step 4) to return to the old behaviour instantly.

## Needs Tim's yes (before each, not now)
1. Retention number per table (U3), especially geofence samples, events, compliance events and truck pings.
2. The first real purge, after seeing the dry-run counts; and a confirmed backup.
3. Whether people on a tapped break disappear from the live map (recommendation: yes).
4. Whether the F1 and F4 changes (Step 5) go in with this plan.
5. U8: whether the office needs any safety check-in view of a person after clock-out (separate, explicit rule, not in this plan).

## Order and dependencies
Steps 0-2 are invisible to users and can start first. Step 3 needs Tim. Step 4 is independent of 1-3. This plan's retention numbers feed plan 1's notice text (step 3 there): the notice must be re-versioned from the same settings after this plan's numbers are confirmed.
