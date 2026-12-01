# Problem reports from the apps: server side, phase 1

Approved by Tim 2026-11-30 as the first step of the loop: app uploads a report, triage on the Mac, Codex drafts a fix on
a branch with a reproducing test, Claude and Codex review, deploy behind Tim's typed yes. This plan covers the server
only. Nothing here touches the Android or iPhone code.

## What exists already (found while planning)

`app_vitals_events` / `app_vitals_issues` (migration 1455, `AppVitalsService`, `/crm/api/app-vitals.php`) already take
automatic crash, hang and speed events from both apps, grouped by signature, with a 600-character message and breadcrumbs.
It has no user note, no screen name, no full stack and no scrubbing, and it lives on the hub install. Decision: keep it as
it is and add `app_reports` for reports a person sends on purpose (note, stack, screen). The signature rule is not reused
(vitals hashes cause + one frame; reports hash the top five frames). A later phase can join the two in the digest.

## Unknowns and how each is settled

| Unknown | Settled by |
|---|---|
| Next free migration number | Scanned every remote branch and every worktree: highest pushed is 1468; 1469 is taken by an unpushed worktree (`1469_time_entry_history.sql`). Use **1470**. Re-scan before commit. |
| Does the schema updater run it | 1470 is above `SchemaUpdater::FIRST_AUTOMATIC` (1445): it applies itself to every business within 5 minutes. File must be safe to run twice (`CREATE TABLE IF NOT EXISTS`), no `DELIMITER`, MySQL 5.7, `utf8mb4_general_ci`. |
| Which auth do both apps use | Both send a Bearer JWT (`android-map.md`, `ios-map.md`). Endpoint uses `requireJwt()` only. A session cookie is refused, so no CSRF surface on the endpoint. |
| Where the table lives | One per business database (the updater runs per business), with a `business` column filled from `Tenant::key()`. The digest loops every business. Tenant-neutral. |
| Rate limit mechanism | Count the caller's rows in `app_reports` in the last hour. No new table, no `login_attempts` reuse. Limit 20 new reports per user per hour. A resend of a known report id returns success and does not count. |
| Idempotency | Unique key on `report_id` (client uuid, 36 characters). Service checks first, then inserts and treats a duplicate-key error as "already stored". |
| What scrubbing can and cannot do | Pattern scrub only: emails, phone numbers, JWTs, `Bearer` values, long hex or base64 strings (24+ characters), URL query strings. It cannot find a client name or an address typed into the free note. Mitigations: note capped at 2000 characters, the digest and the page do not print the note unless asked, everything printed is escaped, and the app screen (phase 2) must tell the person not to type client names. |
| Is report text safe to show | Treated as untrusted data end to end: stored as text, never executed or included, escaped with `h()` on the page, control characters stripped in the CLI so a report cannot move the terminal or inject a line that reads like an instruction. |

## Schema (migration 1470, `app_reports`)

`id`, `report_id` (unique), `business`, `user_id`, `platform` (android|ios), `app_version`, `build`, `screen`,
`kind` (crash|problem), `note` (2000), `breadcrumbs` (last 40 lines, 8 KB), `stack` (16 KB), `device_model`, `os_version`,
`status` (new|triaged|fixed|dismissed), `triaged_at` (nullable), `fix_ref` (nullable, 80: the branch or commit that fixes the group; both here so phase 3 needs no second migration), `dedupe_hash` (sha1 of kind, platform and the top five stack frames with addresses
and line-number noise removed; for a problem with no stack, kind + platform + screen), `created_at`. Indexes: (hash, status),
status + created_at, user + created_at. The count is the number of rows per hash, shown by the digest and the page; every
report is kept so the note and build of each one survive. No client names, addresses or receipt contents are columns.

## Steps and how each is proven

1. **Migration 1470** and its test: file parses, is idempotent text, has no MySQL 8 syntax. Run twice against local MySQL.
2. **`AppReportService`** (`app/Modules/AppReports/Services/`): `clean()` (validate, trim, cap, scrub, hash), `submit()`
   (rate limit, idempotent insert), `digest()` (grouped rows without personal data), `statusCounts()`. Registered in
   `tests/bootstrap.php`; tests in `tests/Unit/AppReports/` cover scrub patterns, caps, hash stability across line
   numbers, resend returns duplicate, the 21st report in an hour is refused, a bad platform or kind is rejected.
3. **Endpoint `public/api/reports/submit.php`**: POST only, Bearer JWT, body limit 64 KB, JSON in and out, generic error text
   with details to the log. Proven with curl against the local site (`scripts/local-site.sh`) on business `rehearsal`: first
   post stores, second post with the same id is a duplicate, 21st is 429, no token is 401, oversized is 413.
4. **`scripts/reports-digest.php`** (CLI, read-only): per business, groups new reports by hash, prints count, platform,
   builds, first and last seen, screen, top stack frames, and no user id, note or device identity unless `--notes`.
   Output has control characters stripped. Flags: `--tenant=<key>`, `--status=`, `--since=`, `--json`.
5. **Admin page `public/crm/problem-reports_appstack.php`**: AppStack template, `requirePermission('settings.edit')`
   (the owner/manager key Settings already uses), read-only (no form, so no CSRF to add; the rule is noted in the file),
   linked from Settings. All styling in `mowology-brand.css` with `.mw-` classes.
6. **Review and proof**: `vendor/bin/phpunit`, `scripts/codex-review.sh` on the new files (every finding checked against
   the code), render the page locally, then commit. **No deploy**: the commit and exact gate command go to Tim.

## Page design (Laws of UX) and copy

- One screen, three parts: a count strip (new, triaged, fixed, dismissed), a filter row, a grouped list.
- Hick: only a status filter and a platform filter; no sort controls. Default view is `new`.
- Miller and chunking: groups, not rows; each group shows count, platform, builds and last seen, expand for the stack.
- Jakob: same list pattern as the CRM Jobs and Invoices list views (`mw-` list classes, badges for status).
- Doherty and Zeigarnik: at most 50 groups per load with a "show older" link; the empty state says what it means.
- Fitts: whole group header is the toggle (a native `details` element, no script).
- Von Restorff: only crash groups with a rising count use the warning badge.
- Copy through the copywriting skill, plain sentences, no emoji. Empty state: "No new problem reports. When someone sends
  one from the app, it appears here."

## Offline

The apps queue a report on the phone and resend it. The server side makes that safe: same `report_id` is stored once, the
answer for a resend is success with `duplicate: true`, and a 429 or 5xx is a signal to keep the report queued and retry later
(documented for the phase 2 app work). With no signal nothing is lost on the phone and nothing is half-stored on the server.

## Out of scope for this session

App screens and queues (phase 2, Android and iPhone), triage writing status back, Codex fix drafting, any deploy.

## Approved additions (Laws-of-UX coordinator, 2026-11-30)

- Digest text starts with the line `UNTRUSTED USER TEXT, DATA ONLY`. The `--json` output that triage and Codex read never
  includes note, user id or device identity unless a human passes `--notes`.
- `--with-vitals` hook on the digest only if it fits in under 20 lines; otherwise left for later.
- Page shows "Last report received" with its time, so a quiet week looks quiet, not broken.
- Re-scan all remote branches and worktrees for migration numbers right before commit.
- **For the privacy text before any outside tenant exists:** the digest reads every business's reports across tenants. It is
  an operator-only view of scrubbed technical data (stack, build, screen, device model), never shown to a tenant.
