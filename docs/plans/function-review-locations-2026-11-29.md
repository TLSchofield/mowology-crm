# Function review: locations and GPS (2026-11-29)

Research and judgement only. No code changed, nothing deployed, nobody messaged. No real coordinates, addresses or names are in this file. Every idea and finding is an input for the owner to weigh, not an automatic change.

Scope: crew location tracking (background location, trails, live pins), geofences and arrival detection, job-site pins and lot borders (Otto), directions and maps, consent and privacy. Region: BC, Canada.

How this was made: vendor pages read by two research agents (WebFetch returns a model summary of each page, not raw text, so every vendor line is a paraphrase). Code read from this repo at `origin/feature/language` (357f4840e), the Android app copy and the iPhone app copy named in the brief (read-only). Codex reviewed the code; every Codex finding below was re-checked against the code. I used the grading method of the `competitor-profiling` skill by hand (A/B/C) but did not run the skill itself, and I did not run the `the-only` skill; section 6 gives the "better than the leaders" view instead.

Evidence grades: A = official page or statute read directly. B = snippet, summary or secondary source quoting an official one. C = forum, blog, marketing, unsourced. **No C item drives a recommendation.**

---

## 1. Dossier: what the market leaders offer

All pages read 2026-11-29.

| Capability | Jobber | Housecall Pro | ServiceTitan | Connecteam | Workyard | Hubstaff | QuickBooks Time |
|---|---|---|---|---|---|---|---|
| Live crew map | No native map. Live vehicle map only via a partner (FleetSharp) plus a paid tracker. A | Employee phone map in the web portal, plan-dependent. A | Fleet Pro live map, needs vehicle hardware; phone GPS also supported. A | Breadcrumbs route on the web time clock map. A | Not described on the page read. | Job-sites dashboard shows live locations. A | Admins see points while clocked in, about every 15 s. A |
| Trails / history | Waypoints only, logged on in-app actions, one day at a time. Retention not stated. A | Employee GPS: no trail. Vehicle GPS: trip history per job. Retention not stated. A | Vehicle history works like a breadcrumb trail. Retention not stated. A | Pings every 5 to 10 min. Retention not stated. A | Pings about every 5 min while clocked in. A | Not found | No trail view described |
| Geofence arrive / depart | "Location timers": about 200 m around the property starts a timer or a reminder; exit can lag 3 min; needs internet. A | Vehicle GPS only (after-hours exit, office and job-site arrival). Not phone tracking. A | Custom boundaries with alerts. A | Geofences limit which jobs show; they do not block clock-in. A | Detects site entry and exit, logs times. A | Auto start/stop on entering/leaving a site. A (marketing page) | Only prompts the employee to clock in or out. A |
| Automatic timesheet from location | Location timers start/stop the visit timer for assigned visits. A | Page says location feeds timesheet entries; mechanism unclear. A (thin) | GPS timekeeping compares timesheets with GPS and suggests corrections; manual approval stays. A | Not found | Time cards built from arrival and departure. A | Implied by geofence timers. A | Not found |
| "On my way" and ETA | Manual: tap, pick minutes, preview text. Live link only with the fleet partner. No computed ETA found. B | Text on dispatch with tech name and photo; map with vehicle GPS. No computed ETA found. B | Dispatch notification; live map link needs native GPS; ETA only "if available". B | n/a | n/a | n/a | n/a |
| Route optimisation | Not found in help | "Optimize by drive time", top plan only. B | No dedicated tool in Fleet Pro docs. A | n/a | n/a | n/a | n/a |
| Mileage | Legacy partner overlay only. A | Not on the vehicle page. A | GPS mileage per travel activity (needs flexible timekeeping). A | Not found | Yes, miles and travel time to the geofenced project. A | Not found | Separate product |
| Break / privacy mode | Not found | Not found; only a business-hours rule | Not found | Not found | No location recorded on break. A | Not found as a mode | Nothing collected on break. A |
| "Off the clock = no tracking" | Not stated explicitly; waypoints only on actions. A | Only the business-hours rule. A | Not found | Yes: location stays on the device, not stored, while clocked out. A | Yes: recording stops at clock-out or break. A | Not confirmed (marketing only). C | Yes for what admins can see. A |
| Employee consent / disclosure | Admin turns on; employee opts in under Preferences and grants the OS permission; no separate disclosure text found. A | Device permission only. A | Not covered. A | No formal flow; "Always" prompt at clock-in; reminders on iPhone around day 3 and 7. A | No formal flow; explains "Always Allow". A | Page tells employers to get consent and write a policy. A | No formal flow; location can be required to clock in. A |
| Battery guidance | Android: set to unrestricted. A | Not found | Not found | Claims large saving versus classic live tracking; standing still uses less. A | Says "Always Allow" does not drain the battery. A | About 2% per hour. A | About 5 MB data a month, battery not covered. A |
| Plan / price | Waypoints on Connect/Grow/Plus; location timers Grow/Plus. A | Employee GPS "if included in plan"; vehicle GPS $20 per vehicle per month. A/B | Fleet Pro add-on, price on request. A | Breadcrumbs on a higher tier. A | Not found | Needs the Locations add-on. A | Tier not found |

Samsara: the knowledge-base page returned 403. Only search snippets exist (C): an in-cab privacy button pauses vehicle GPS and a privacy-sessions report exists. Not used for any recommendation.

What the leaders do not do (all grade A absence of evidence on their own pages, so say "not documented", not "do not do"):
- None documents trail retention.
- None documents an employee-facing record of what the office saw.
- None documents a break mode other than Workyard and QuickBooks Time.
- No one documents a consent screen with versioned wording. Jobber and Hubstaff come closest (opt-in toggle; advice to the employer).

Sources (URL, date read 2026-11-29, grade):
- Jobber: help.getjobber.com/en/articles/gps-waypoint-tracking/ (A); .../location-timers-in-the-jobber-app/ (A); .../jobber-and-fleetsharp-gps-tracking-integration/ (A); help.getjobber.com/hc/en-us/articles/7448087796631 on-my-way (B, snippet).
- Housecall Pro: help.housecallpro.com/en/articles/2810583-employee-map-gps (A); .../6060351-vehicle-gps-tracking-overview (A); .../14093813-optimize-by-drive-time (B, snippet).
- ServiceTitan: help.servicetitan.com/v1/docs/use-gps-timekeeping-integration (A); help.servicetitan.com/how-to/fleet-pro-sections (A); help.servicetitan.com/roofing/docs/technician-location-exception-report (A); .../docs/enable-text-and-email-dispatch-notifications (B, snippet).
- Connecteam: help.connecteam.com/en/articles/5675206-breadcrumbs-live-location-tracking (A); .../5912284-breadcrumbs-gps-tracking-faq-for-app-users (A).
- Workyard: help.workyard.com/en/articles/6594905-how-gps-geofencing-mileage-tracking-works-in-workyard (A); .../4797556-why-does-background-location-need-to-be-set-to-always-allow-on-my-phone (A).
- Hubstaff: hubstaff.com/features/geofence_time_clock (A, marketing page).
- QuickBooks Time: quickbooks.intuit.com/time-tracking/resources/gps-tracking-faq/ (A).

---

## 2. What we have

Sources: this repo at 357f4840e; Android and iPhone code read-only. File:line references were produced by reading agents and spot-checked where marked "checked".

### Capability table

| Capability | Desktop CRM (web) | iPhone (MapKit) | Android (no map SDK) | Leaders |
|---|---|---|---|---|
| Background crew location | n/a (the phone is the sensor); web widget pings only on mobile browsers | Yes while clocked in. Baseline 60 s, on-site 15 s; "Always" permission; region monitoring up to 18 fences; relaunch by significant change | Yes while clocked in, foreground service. Baseline 30 s default, balanced 60 s / 50 m with background permission; on-site 5 s; up to 90 fences | Connecteam 5 to 10 min, HCP about 15 min on Android, QBT about 15 s |
| Only while clocked in | Server rule: fix kept only inside a clock entry plus 120 s grace, not during a tapped break, with tracking flag and consent (consent rule currently off) (checked) | Same server policy; stops on server `tracking_allowed=false` | Same | Connecteam, Workyard, QBT state it |
| Offline | Server-first; web has no offline queue | Every fix to disk first, cap 12,000, 72 h, batches of 150, removed only on server ack | Local database, cap 60,000, 72 h, batches of 150, deleted on ack | Not documented |
| Live pins | Latest fix per user within 24 h, polls every 30 s; admin/manager only | Day map pins; stale over 15 min desaturated; refreshed with the 20 s schedule poll | No map; schematic only | Yes (most) |
| Trails | One chosen day from a date picker; no multi-day view; office pings excluded from the day view only | Polyline per crew on the day map | None on phone (schematic, hand-off to maps app) | Yes |
| Geofence / zone editor | Polygon editor for arrival border and work zone; several zones per property; radius only for home base and proximity auto-start | Region monitoring from server fences | Fences from server, radius 60 to 5000 m default 150 | Radius circles mostly; polygons rarer |
| Arrival and departure prompts | Server auto-start of a job timer on arrival | Only the server's "job started automatically" notice; the local arrival monitor's notification actions are never registered | "At place: Start service?" and "Leaving place: Mark done?" prompts, nothing happens until tapped | Jobber timer or reminder |
| Auto timesheet from location | None (location only auto-starts timers and clock-in) | None | None | ServiceTitan suggests; Workyard builds |
| "On my way" + ETA | None found | None found | None found | Manual text (Jobber, HCP); ETA rare |
| Route optimisation | None found | None | None | HCP top plan |
| Mileage from GPS | None; expenses take typed odometer km | None | None | ServiceTitan, Workyard |
| Break mode | Tapped break stops fixes; GPS breaks as backup | Break pauses location sharing | Break pauses tracking | Workyard, QBT |
| Directions | Link out | Driving directions hand-off | `geo:` hand-off to the installed maps app | Standard |
| Otto pin and lot border | Zone editor, auto-placement for every new property, province gate (BC only) | Border sheet shows the server-drawn ring; zoom/pan only; "Looks right" / "Not right, remove it" | Pin needs a 60 m fix; border ring from server; satellite image from an external map-image service | Not a leader feature |
| Consent record | Versioned notice, `tracking_consents`; consent enforcement switch off | Setup flow and Info.plist strings | Setup screen shows server notice, "I agree" | Rare |
| Retention | 90 days raw fixes, 180 days visit points (see findings) | n/a | n/a | Not documented |

Offline summary for the crew-facing parts (works / queues / unavailable):
- Works: fix capture, local arrival record (iPhone), arrival prompts from the stored day (Android), clock punches.
- Queues: fixes until the server acknowledges them; punches and visit starts as pending actions (Android shows "Saved on the phone, waiting to send").
- Unavailable: Otto border and pin server calls, nearby-client lookup, the notice and policy refresh, and (iPhone) the day map, which empties on error with no cache.

### Notes on specific parts
- Truck GPS (separate tracker, polled every minute 06:00 to 20:00 and every 5 min off hours) is a vehicle, not a person; its purge method exists but is not wired to any cron (checked, finding F2).
- Route reconciliation compares truck dwell of 180 s or more at a property with scheduled visits and clock-ins.
- Client route proof shows only fixes on the property inside the visit window, labelled "Crew #NNN", never a name.
- Walk findings 131-132 and 139-145 and the sibling "push plan" notes named in the brief are not in any committed file I could reach (the walk file on this branch ends at item 29; the push-plan file does not exist yet). Nothing from them is folded in beyond what this section already covers; re-check once the walker commits them.

---

## 3. Privacy and platform rules

### 3.1 Platform rules

Google Play (A, support.google.com/googleplay/android-developer/answer/9799150, read 2026-11-29):
- Background location only when central to the core function; foreground preferred; ads or analytics alone do not qualify.
- Declaration in Play Console (App content, Sensitive app permissions, Location permissions) with a video of 30 seconds or less showing the feature in the background, the in-app disclosure and the runtime prompt. A feature change needs a new declaration. Remove background location from every bundle, test tracks included, if not justified.
- Prominent disclosure must appear in normal app flow before the runtime prompt, contain the word "location", say it is used in the background, and name the features that use it. A privacy policy page alone or a settings menu does not count.
- Review time is not stated on the page.
- Our manifest declares fine, coarse and background location, a location foreground service, activity recognition and a battery-optimisation request. A prior audit (`docs/plans/2026-11-14-android-play-data-audit.md`) said the disclosure then was only on a website that was unavailable; I did not re-verify that, so check it before any Play submission.

Apple (A, developer.apple.com/app-store/review/guidelines/, read 2026-11-29; the page is long and the fetch was partial, so "Always" wording was not found):
- 2.5.4: background location is allowed for its intended purpose.
- 5.1.1(ii): the purpose string must clearly say how the data is used; users need an easy way to withdraw consent.
- 5.1.1(iii) collect only what the core function needs; 5.1.1(iv) respect the permission choice and offer an alternative where possible; 5.1.2(i) do not require location services for functionality that does not need them; 5.1.5 get consent before collecting location and explain the purpose in the app.
- Not read: Apple's purpose-string documentation and Core Location authorisation docs.

### 3.2 BC and Canadian law (what the sources say; not legal advice)

| Point | What the source says | Source, date read | Grade |
|---|---|---|---|
| Which law | A BC private-sector employer falls under BC PIPA, not federal PIPEDA (PIPEDA covers employee data only for federally regulated employers) | priv.gc.ca/en/privacy-topics/employers-and-employees/02_05_d_18/ (modified 2025-05-29), read 2026-11-29 | A |
| Purpose and notice | Employee personal information may be collected, used and disclosed without consent when reasonably needed to establish, manage or end the employment relationship, but the employer must first notify the employee that it will and why (PIPA ss. 13, 16, 19) | bclaws.gov.bc.ca/civix/document/id/complete/statreg/03063_01, read 2026-11-29 | A- (via a tool summary; re-check section numbers on the live page) |
| Security | Reasonable security arrangements (s. 34) | same | A- |
| Retention | Keep information used to decide something about a person for at least a year; otherwise destroy or de-identify once the purpose is served and no legal or business need remains (s. 35) | same | A- |
| Access | On request the individual gets their information, how it is used and who it was disclosed to (s. 23), with exceptions | same | A- |
| Proportionality | Monitoring should be specific, targeted, proportionate and minimally intrusive; five factors: sensitivity, legitimate need, effectiveness, less invasive alternatives, proportionality. An off-duty recording finding said on-duty only would have been enough | priv.gc.ca/en/privacy-topics/employers-and-employees/02_05_d_17/ (modified 2025-05-29), read 2026-11-29 | A (federal, persuasive in BC, not binding) |
| BC regulator on GPS | Guidance and orders reported as: continuous or off-hours GPS tracking generally not allowed; phone GPS sent only while the employee marked themselves on duty was accepted; vehicle GPS accepted for safety and billing | oipc.bc.ca guidance 2098 (Nov 2017) and orders 1419, 1487 | **B only: the PDFs could not be read. Read them directly before relying on this.** |
| Electronic monitoring disclosure statute | Ontario has one for larger employers; no BC equivalent found (absence by search, not proven) | law-firm summaries | B |
| Working alone (WorkSafeBC) | Written check-in procedure with intervals, a named checker, an end-of-shift check, consultation and yearly review. No GPS requirement. A check-in is not continuous tracking | worksafebc.com OHS Regulation Part 4, ss. 4.20.1 to 4.23, read 2026-11-29 | A (first 100k of 123k characters read) |

No BC statute names a number of days for GPS data. Our own stated numbers (90 and 180 days) therefore become promises we must keep.

### 3.3 Where the apps could be offside

Each is a verified code fact; "risk" is my judgement of how it reads against PIPA notice and the platform rules, not a legal opinion.

1. **The notice says things the apps do not do.** The versioned notice (`TrackingConsentService`, version 2026-09-v1) says: "You can withdraw this consent in the app", "You can see your own route in the app", "about once a minute", and that location history is deleted after 90 days and visit routes after 180. In the app code I can find no button that calls withdraw (the server action exists; the apps only react to a withdrawn status), I could not confirm an own-route screen, the server does not enforce the minute rate, and several location tables are never purged (F2). A notice that is inaccurate defeats the purpose of the notice. Risk: high.
2. **Consent is not enforced.** `tracking_consent_required` is `0` by design until both apps ship consent. The apps now do show a consent screen; flipping the switch is an owner decision (D2) and a dated item, not something to leave off indefinitely.
3. **What the office can see after clock-out.** The live pins show each person's last fix for up to 24 hours, labelled live, even when they are no longer clocked in (F3). The fix itself was taken on shift (plus 120 s grace), so it is not off-clock movement, but a manager looking at 22:00 sees a named dot where someone ended their shift. Regulator guidance reads off-hours visibility unfavourably. Risk: medium.
4. **Outside-shift capture.** One endpoint (geofence sample sync) stores samples with no check for shift, break, tracking flag or consent (F1). Risk: high.
5. **Retention.** Raw fixes purge at 90 days; visit points at 180; the geofence sample table, the geofence event table, the compliance event table and the truck ping table have no purge (F2). Risk: high against s. 35 and against our own notice.
6. **Visit-start coordinates when tracking is off.** A manual visit start without location is refused with a 422 by default, and a start that does carry location stores it, whatever the user's tracking flag says. So a business with GPS off still collects a coordinate at every start, and an employee who refuses permission cannot start work. Risk: medium; see the GPS-off rule below.
7. **Wording drift.** The web settings page says personal devices track "only during active job timers"; the rule and the notice say "while clocked in". The owner reads one thing and staff are told another. Risk: low to medium.
8. **Third-party disclosure.** The Android border screen requests a satellite image for the property outline from an external map-image service (ArcGIS export), which tells that service the area being looked at. A property location is not an employee's, but it should be in the privacy policy and Play data-safety answers. Risk: low.
9. **Role names.** Page gates use permission keys (`team.view`) but several data endpoints check `role in (admin, manager)` and the mobile crew map is admin only; the tracking-health page needs only a login. Owner rule: permission keys, not role names. Risk: low (a consistency gap, plus F-note below).

### 3.4 The open GPS-off rule

Question: a business whose tracking is off cannot start a visit, because the server requires a location on a manual start when the setting `require_gps_for_job_start` is `1` (the default), whatever the user's tracking flag. Options:
- A: the server requires a location only when that user's tracking is on.
- B: the apps mark such starts "queued" so the server accepts them without a location.
- C: ask every employee for location permission regardless.

**Recommendation: A, with a small addition.** Reasons:
- New businesses start with GPS off (owner rule). A rule that blocks work when GPS is off contradicts that default and is what the walk hit.
- The "queued" flag is an offline escape hatch meant for dead zones; the server already notes such starts "No location (offline)". Using it for GPS-off businesses (B) lies in the data, mixes two meanings, and hides real dead-zone starts from the office.
- C collects location from people who have not agreed to tracking, runs against the purpose and minimisation rules in 3.2, and against Apple 5.1.2(i) and 5.1.1(iv) (do not require location for functions that do not need it; offer an alternative).
- Addition: when a user's tracking is off, the app should not send, and the server should not store, a start coordinate at all. A start coordinate is evidence of service (useful, especially for snow and salt), so make it its own business setting ("record where visits start"), off by default, with its own line in the notice. That keeps proof of service available to businesses that want it without turning it into tracking.
- Effort: server rule S; apps stop sending S each; setting and notice line M. Offline: with rule A nothing queues for location because nothing is required.

---

## 4. Code review (Codex, verified)

Codex ran read-only on a sanitised copy of 28 code files (script: `scripts/codex-review.sh`, name `location-gaps`; no usage limit hit). I checked each finding against the code before listing it. All eight hold up, with severity adjusted where noted.

| # | Finding | Verified in code | Severity (mine) |
|---|---|---|---|
| F1 | `sync_samples` in the geofence API stores samples after checking only crew-on-visit; no shift, break, tracking flag or consent check. A person assigned to a visit can have location stored after clock-out or during a break | `app/Modules/Geofence/Api/GeofenceApi.php:250-300`; `app/Modules/Geofence/Models/GeofenceModel.php:731-775` (insert with no such checks) | High |
| F2 | Retention misses the geofence sample table, geofence event table, compliance event table, and the truck ping table (its purge method says "not wired up yet") | `PrivacyService.php:282-345` purges only `crew_location_history`, `visit_gps_points`, `visit_audit_log`; `TruckLocationService.php:~157` | High |
| F3 | Live map shows the last fix of everyone seen in 24 hours, named, even when not clocked in; the query only flags `is_clocked_in` | `app/Modules/Team/Api/crew-location.php:47-85` (its own comment says "clocked-in user" but the query does not filter); `app/Modules/Team/Api/crew-map.php:56-80` | Medium (fix is on-shift, but shown as live for up to 24 h) |
| F4 | Shift grace of 120 s on both sides stores a fix up to two minutes outside the shift | `TrackingIngestService.php:29, 93-115` | Low (deliberate for offline clock skew; state it in the notice) |
| F5 | A fix with accuracy worse than the limit is stored as "checked, outside"; event derivation then reads it as a real exit and creates a second entry; no hysteresis or dwell | `GeofenceModel.php:~815-822` (comment says unknown, code writes `in_zone` 0 and `zone_checked` 1), `geofenceDeriveEvents` ~851 | Medium |
| F6 | Route reconciliation computes dwell as last nearby sighting minus first, so a morning pass and an evening pass look like nine hours on site and can raise a false "truck at site, nobody clocked in" | `RouteReconciliationService.php:124-150` | Medium |
| F7 | Polygon save checks only that each vertex is an array of two, not numbers or range | `GeofenceApi.php:~197-215` | Low (office users only) |
| F8 | A failed purge returns `-1` plus an error list, but the cron records "success" and an HTTP success | `PrivacyService.php:290-345`, `Privacy/Cron/data_retention.php:~55-70` | Low (silent failure of a privacy control: signature "retention healthy, old rows remain") |

Not a Codex finding but verified while checking: the web page that tells the owner what personal devices track says "only during active job timers", which is narrower than the rule, F-note in 3.3 item 7. Dead or unused code noted on iPhone: an activity monitor never started, a route store unused, arrival-notification action constants never registered; stale comments (home pings described as "suppressed" but kept and flagged).

Not checked by Codex or me: the production data (row counts, actual oldest rows). A read-only count of rows older than 90 days in each location table would settle how bad F2 is today; I did not query production.

---

## 5. Screen review (Laws of UX)

Strings are as read in code; I did not drive any device. Per element: law, what is wrong, fix.

**Location notice (server text, shown on both apps)**
- Chunking (Miller): six short headed sections (When, What, Why, Who sees it, How long, Your choices) is good. Keep.
- Cognitive load / Tesler: the notice makes the employee judge claims we cannot back (withdraw in the app, see own route, once a minute, 90/180 days). Fix the product or the text, not both loosely. Copy to run through the copywriting skill before it ships.
- Peak-End: the last section is "Your choices" and today ends in "talk to your manager first", a soft discouragement at the moment of decision. End on what the employee gets: a clear pause control, a copy on request, the number to call.
- Postel / Jakob: the Android fallback "The location notice isn't loaded yet. Connect to the internet and tap Re-check all." is a dead end for a first-time offline set-up. Ship the current version's text inside the app as a fallback and show the server version when it arrives (Doherty, Zeigarnik).

**Tracking set-up (Android)**
- Hick: the steps (notice, "I agree", precise location, "Allow all the time", Location Services) are one decision each, in order; good. The "Choose Permissions, Location, Allow all the time" line asks the user to navigate settings; add a button that opens the exact page (Fitts, Tesler).
- Consistency with iPhone: iPhone gives two states ("Sharing location" and "Location sharing is off") plus "Nothing is recorded while you're off the clock", the clearest line in either app. Android's notification says it too. Mirror the iPhone sentence on the Android set-up page (Jakob across your own apps).

**Tracking status and prompts**
- Von Restorff: iPhone desaturates stale pins, good. Keep one visual treatment for "not sharing" everywhere.
- Doherty: iPhone day map shows nothing when offline (no cache). Show the last map with a "last updated" label.
- Arrival prompts (Android): "At place / Start service?" and "Leaving place / Mark service done?" with `[Start]` and `[Done] [Not done]` are one question each and do nothing until tapped; good (Hick). "Not done" is ambiguous (not finished, or skipped?); say what happens next ("Keep working" or "Come back later"). iPhone has no equivalent prompt: parity gap with the Android design (owner rule: design decisions reach every app).
- Zeigarnik: nothing shows an unfinished stop after the prompt is dismissed; the day list should keep it.

**Otto pin and border screens**
- Tesler: iPhone "Not right, remove it" sends the crew member to the office zone editor, which is a dead end on site. Offer "Tell the office" (queues, offline-safe) and keep the pin hidden until fixed.
- Fitts / Jakob: "Use my location" renders like plain text (walk finding 18). Make it a button; Android requires a 60 m fix and says nothing while waiting (Doherty): show accuracy as it improves.
- Offline: the border and pin calls fail with an error. State "needs signal" and queue the request.
- Cognitive load: the satellite image on Android is a separate external fetch; on slow signal show the outline first, image after.

**Web zone editor and crew map (office)**
- Chunking: the live map and one-day trail are enough; the 24 h "live" list should be "on shift now" first, with "last seen after shift" in a folded section or gone (see F3).
- Common region: office pings and job-site pings share one colour; separate them.

---

## 6. Ideas, ranked (better than the leaders)

Each: why, law or evidence, effort (S/M/L), apps touched, offline behaviour. Inputs for the owner to weigh.

1. **Make the notice true before anything else** (withdraw/pause button in both apps, an "own day" screen, purge every location table, say the real rate). S to M. Apps: iPhone, Android, web, server. Evidence: PIPA notice duty (A-); leaders skip this entirely, so doing it well is a trust advantage. Offline: pause works offline (the app stops capture and queues the withdrawal).
2. **"What the office saw today" for each employee** (their own route, times, who looked is out of scope). Nobody documents it. Law: Peak-End, Tesler; evidence: Connecteam and Workyard promise "off the clock" but show nothing. M. Apps: iPhone, Android. Offline: shows what the phone holds; labels unsent fixes.
3. **Live map shows "on shift now" only; last position after clock-out is hidden after a few minutes.** S. Web, server. Evidence: F3; regulator guidance B. Offline: n/a.
4. **Retention page the owner can read and a real purge** (all tables, failure raises an Ada alert, retention shown in the notice from the live setting). M. Server, web. Evidence: s. 35 (A-); no leader documents retention. Offline: n/a.
5. **Geofence hysteresis and dwell** (ignore low-accuracy fixes, require N fixes and a minimum dwell before an arrival or departure, merge fragmented visits). S to M. Server. Evidence: F5, F6; Jobber admits a 3-min exit lag (A). Offline: derives from queued fixes in order.
6. **Arrival and departure suggestions for the timesheet, never automatic.** ServiceTitan suggests and keeps manual approval (A); Workyard builds automatically (A). Ours: suggest, owner taps. Fits "Otto suggests". M. Server, web, iPhone. Offline: suggestion appears when synced.
7. **"On my way" client text with a computed arrival window**, no crew names, within the SMS rules (plain text, 160 characters, no links, "check your email", office phone). Leaders: manual minutes (Jobber, HCP B) or a map link only with extra hardware. M. Server, apps. Offline: the tap queues; drop it if older than ten minutes so a stale ETA never goes out.
8. **GPS mileage from the truck tracker and crew trails** (km per trip, tied to trip cost and CRA-style log). ServiceTitan and Workyard have it (A); the trip cost code already exists. L. Server, web. Offline: n/a (server-side from stored fixes).
9. **A start-of-visit coordinate as its own setting** (see 3.4). S to M. Server, apps. Offline: nothing queues for location.
10. **Working-alone check-in (optional), not tracking.** A written check-in with a checker satisfies Part 4 (A) and needs no continuous location; offer a timed "I'm fine" tap for solo crews. M. Apps, server. Offline: queues; a missed check-in escalates to the office by SMS using the existing rules. Confirm with the owner whether it applies to any crew.
11. **Per-day battery readout on the tracking status screen**, using the battery samples already sent. Connecteam and Hubstaff publish battery claims (A); a measured number is better. S. Apps. Offline: works.
12. **Android map decision** (keep the schematic and maps hand-off, or add a map SDK). Leaders all have maps. L. Android. Offline: a map SDK needs tile caching; the schematic works offline already. See D7.
13. **Start-of-day "tracking is on" confirmation** (one line, one tap) so consent stays alive and current (Workyard and Connecteam show reminders only in the OS). S. Apps. Offline: works.
14. **Business-hours window per business** (Housecall Pro has one, A): a second guard behind clock state. S. Server. Offline: n/a.

---

## 7. Decisions for the owner (max 8)

1. **GPS-off rule:** choose A (server requires location only when the user's tracking is on, apps send no start coordinate when tracking is off), plus a separate "record where visits start" setting. Recommendation: yes.
2. **Turn consent enforcement on** (`tracking_consent_required`) once the apps show the corrected notice. Recommendation: yes, with a date; do not leave it off indefinitely.
3. **Notice text:** fix the product (withdraw/pause button, own-day screen, purge every table) or trim the text to what is true now. Recommendation: do both, products first, then re-version the notice.
4. **Retention:** confirm 90 days raw and 180 days visit points, and extend the purge to the geofence sample and event tables, compliance events and the truck pings. Recommendation: yes; ask the accountant or a privacy adviser for the years that tax rules require, if any apply to visit evidence.
5. **Live map after clock-out:** hide last position after clock-out (or after a few minutes). Recommendation: yes.
6. **Read the OIPC BC guidance and orders directly** (the regulator's PDFs were not readable here) before the notice is re-versioned. Recommendation: yes; I can do it next.
7. **Android map:** keep the schematic and maps hand-off for now, or invest in a map SDK. Recommendation: keep for now; revisit after the notice and consent work.
8. **"On my way" texts and timesheet suggestions:** build these next after the privacy fixes? Recommendation: yes, suggestions only, no crew names, SMS rules as written.

---

## 8. Open items and limits

- Not verified: production data (row counts, oldest rows), the walk findings 131 to 145 and the push-plan notes, and the Play listing text. OIPC BC guidance is grade B.
- Vendor claims come from page summaries; pricing pages mostly not read.
- No change was made to any code, setting or notice; nothing was deployed or sent.

## 9. Late addendum (found after the first commit)

- **Play build and location.** `docs/plans/2026-11-14-android-play-data-audit.md` and `2026-11-14-play-store-answers.md` say the Play build is meant to drop background tracking and keep only foreground location (nearby properties, new client at current location, geotagged photos). They also say no native just-in-time location disclosure was found; the only one lives in the tracking setup screen the Play build removes. If that is still true, it is an offside item for Google Play's prominent-disclosure rule. Not re-verified against the current code in this review. Grade B (a Codex audit, not read in the code by me).
- **Onboarding walk lines 17 and 18.** Line 18 notes the "Use my location" control on the new-client form looks like plain text (a Fitts/Von Restorff point). Line 17 notes the camera permission prompt comes with no warm-up line. The walk's findings 131-145 are still not in any committed file I could reach.

## 10. Decisions taken

- **2026-11-30, Tim: GPS-off visit-start rule = option A.** The server requires a start location only when that user's tracking is on. When it is off, apps send no start coordinate and the server stores none. A separate "record where visits start" setting (off by default) stays a later, optional step. Not built yet; this is a decision, not a change.
- **2026-11-30, Tim: decisions 2-8 in section 7, all YES (with the recommendation as written in each).** That is: turn consent enforcement on once the notice is true; fix the product and the notice together; confirm 90/180 days and purge every location table; hide named last positions after clock-out; read the BC regulator's PDFs before re-versioning the notice; keep the Android schematic map for now; build "on my way" texts and timesheet suggestions as suggestions only. Approval of the goals, not a build go-ahead: each piece still needs its own plan, tests, Codex review and Tim's deploy.
