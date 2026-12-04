**SAM'S AND CLAUDIA'S EMAILS HELD (Tim, 2026-12-03):** neither the install email (`docs/drafts/ittai-install-email-sam.html`) nor the receipt-snap email goes out until 2.2.37 passes the walks and Tim gives the typed yes to publish it, so Sam's first install is the fixed build. Claudia's install draft (`docs/drafts/ittai-install-email-claudia.html`, Fern Tree Gardens) is held the same way. Nothing has been sent to either; neither account shows a sign-in.

# For Tim (updated 2026-12-02, afternoon)
**BUG FOUND 2026-12-03, FIXED ON A BRANCH (not released): the recorder blocks the queue.** On builds 33 to 36 (Sam's and Claudia's current build is 2.2.35) the receipt-snap recorder posts to `/api/api/snaps/submit.php` (404 for ever), and a waiting item stops the whole send run, so a clock-in, start or finish queued behind it never leaves the phone. Seen on the Samsung: a clock-in stuck 'waiting to send' behind 6 recorder items. Fix `8710f73` on `claude/tabbar-large-text` (path corrected, recorder never blocks, old rows corrected, 4 tests), verified: the stuck clock-in reached the server and the driving question appeared. Sam and Claudia should get a new build before they claim. Mowology's 2.2.24 is built on 2.2.23 and does not have the recorder.
**THE TABLET (R9PT10Q650H) IS NOT ON ADB (checked 2026-12-02 evening):** please check the cable and that it is awake and unlocked with USB debugging allowed. It was last seen signed in as the QA driver on the fixed Ittai build. The emulator is fine.
**SAM HAS NOT SIGNED UP:** production check 2026-12-02: heritage and ferntree each still have the one unclaimed owner row, no sign-in ever, no phone registered. Claudia: same. First email to Sam (receipt snap) is final in `docs/drafts/sam-first-email.html`; waiting on your yes on the text and on uploading its two pictures; the right-hand picture is the web screen, not the Android one (needs a signed-in tablet).
**NIGEL (Mowology, Android 2.2.23, native on, off sick until now):** flips between Trip inspection and Day when he tries to clock in. Likely cause found in the Android code: the last shift's "are you driving?" answer gated the new shift. Fix on branch `claude/nigel-stale-declaration` (c3c8871), unit tests pass, NOT built, NOT on a device, NOT released. Office clock-in works today (never gated).
**THE TABLET:** it was on adb at 08:20 but is signed out of the app; I cannot sign in for you.
## Decisions and yeses needed
- Approve Sam's email text and the two picture uploads (then I send, you on bcc).
- Build the Nigel fix as an APK and test on the emulator? (nothing ships without your yes.)
- Mowology onto the one Ittai app: `$ITTAI_DEFAULT_APP_URL = 'https://mowology.ca'` in tenants.php (production change), a Mowology test crew login, and which signing key the Ittai build uses (the current build is debug-signed).
- Benchmarks: your rule is no deploy until all benchmarks pass on development. I have not written the benchmark list yet; the design-pass changes to the invoices card and tooltip CSS are committed but not deployed; the sidebar change was deployed before the rule.
- Hold: receipt capture and the snap recorder (waiting on device data); Android branches walk14, push, receipts-explainer, device-text-scan stay unmerged.
## Running now
- Feature mailers session (14 drafts, nothing sent): branch `claude/feature-mailers-bcdd5e`.
- Local site up at http://localhost:8000 (reset today, logins in `scripts/local/.credentials.local`).

---

## Backlog you decided (not today)
Tasks (repeating, when near, equipment upkeep), Switch business, statement import by email (CSV/Excel first, PDF last), receipts filter, Otto Kaname row, iPhone fixes after Android is green, morning email redesign and Claude triage, Add a product offline queue.

---
## Older items (from earlier sessions, check before acting)
- Token revocation is shipped (deploy and migration 1468 done): I still owe the real sign-in, sign-out and token-refused round trip
- Open question for you, only if you care: should a customer ever see "Not accepted by the office system"? I say no and the wording is being replaced with plain words
- Type "deploy" in the Snap an invoice web session ([From your invoices], fe17c8eea, tested and Codex-reviewed) and the Snap iPhone session when you want them live; they refuse a relayed yes
- Type "deploy" in the timesheets chat (relaxed-kepler / review-timesheets): approvals piece, migration 1469 first, one new table, nothing altered, existing approved weeks untouched. It refuses a relayed yes
- Push: app and server built and live on Mowology's database. On `rehearsal` the status of migration 1467 is unchecked (a preview run of the push test snippet settles it) and the real FCM send has not run. Sign-out unregister waits on that send and on your OK to sign `rehearsal` out (its password is app-generated, so you could not sign back in yourself)
- Android consent button (7fef6d3) and the timesheets approvals need your look before deploy; I will show the button on a screen first
- Your Mac Mail puts no-reply@ittai.ca in Junk: mark one as Not Junk; a customer's first code can land in Junk too, so the plain-text part and headers in b81ea3f60 matter
- Local production copy is up at http://localhost:8000 on feature/language 6bdf50070 with fake logins in scripts/local/.credentials.local in the local-prod-copy checkout
- Open https://mowology.ca/crm/problem-reports_appstack.php once as owner (server for problem reports is live; I only saw the signed-out redirect)
- Password generator on the reset page (884c0bdff): you said deploy; my merge was interrupted and is NOT confirmed live; I am re-checking it, then you test one reset link on your phone
- Windows PC and Mac mini: tell me when found; heavy builds run one at a time on this Mac meanwhile

- **Android updating test added to the gate** (row "Android updates itself", not run): older build on the emulator updates itself from a test business feed; same proof once for Nigel at release.
- **Sam installs today, Tuesday about 17:00 (everything ready by 16:30).** I need from you: a yes to publish Sam's Android install path (his feed + APK) once the build is walked, and the message to Sam (you send it). Fallback decision at 16:00.
- **Needs your typed yes (password reset, web):** branch `claude/reset-mail-once` commit 8ea6cb2bd: one tap sends one reset email (row-locked reservation, no retry after an answer), web reset mail uses the business's own name and address, dead-link and silent-swallow cases fixed. Independently reviewed (3 defects found, all fixed). Not deployed; deploy goes through scripts/deploy-safe.sh gates after your yes. Not urgent for Sam's install.
- **Build 24 crash found (HIGH):** typing "Test Newco" in the quote client search crashes the tablet app. Fix requested from the invoice builder; the next build waits for it. Sam's 17:00 install depends on this and the reader date fix decision.
