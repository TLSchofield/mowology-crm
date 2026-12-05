# Android walk: the fixed order (Tim, 2026-12-03: "build and maintain a logical order to always go through so nothing is missed")

This is the one sequence every Android walk follows, top to bottom, on every release candidate. It sits on top of `docs/plans/ittai-android-test-plan.md` (status board, rules, efficiency log) and uses `scripts/android-walk.sh` (`tap "Label"`, `wait`, `fg`, `snap`, `offline on|off`, `cold`, `install`). The walker is a person or me: the order does not change.

## How to use it
1. Pick the build (version in `app/build.gradle`), the device (Samsung `RFCT703BPCK`, tablet `R9PT10Q650H`, emulator) and the **business** (QA business on `qa.ittai.ca`/`qatest.ittai.ca` for Ittai; `rehearsal`/`rehearsal2` otherwise; never a real client; never Nigel's or any real user's account).
2. Walk stages 0 to 12 in order. A stage fails the walk if any row fails; fix, then restart from the **failed stage's start**, not the last row.
3. Record each stage in the round's result line in `docs/reviews/` as `stage: ✓ / ✗ finding / – skipped (why)`. A skipped stage means the walk is NOT green.
4. **Maintaining it:** every bug found adds one regression row to the stage it belongs to (with the version it was found in). Every new feature adds its stage rows before it ships. Every row that has never failed in 10 rounds may move to the quick pass, never be deleted. Update this file in the same commit as the fix.

Priority when two rows fail: data and money > a trapped user > function > design > Laws of UX > UI polish.

## Stages

### 0. Build and install (stale builds waste a day)
- Full `testIttaiDebugUnitTest` passes; build timestamp newer than the last merge; `versionName` printed from `dumpsys package` matches the file.
- **Upgrade install over the previous version, data kept** (not only a clean install): signed in, queue rows and drafts survive.
- Clean install on a second device once per release.

### 1. Cold start and sign-in
- Tab bar from first frame; no "Nothing needs you" flash; kept batch does not reopen.
- Sign in by email: right business is chosen; wrong password gives a clear error; 401 never loops.
- Sign out, sign in again as another business: no data from the first (tenant wipe).

### 2. Onboarding (new business only, QA business)
- Every step, Back on each, skip each skippable step, autofill, the password helper, the Create button explains what is missing, terms spacing, escape on the company step, consent-first messages. Text size 1.0 then 2.0.

### 3. Time clock and shift gates (money and law: do before anything cosmetic)
- Clock in online: sent, server shows the shift. Break start/end. Clock out.
- **Driving question** (Yes / No) then the pre-trip form: Yes opens the form (never loops back to the question); No continues; a stuck gate has an exit that does not lie (no "not driving" as the only way past).
- Pre-trip complete and sent; post-trip; clock-out with the vehicle open.
- Quiz gate (when switched on): pass, fail then Try again, Continue to Schedule.
- **Clock-in while an older item is in the queue** (the 2.2.35 head-of-line block): clock-in must go out within one drain, never wait behind uploads.
- **Regression (2.2.38 walk, 2026-12-03):** with airplane mode ON, answer the driving question Yes: a vehicle must be choosable (cached list) and the declaration queues; the only door must never be "I'm not driving". Declarations must carry `source: "android"`. "Declaration: Sent" must never show while offline or after a failed save.

### 4. Offline and the send queue (every action that can be queued)
- Airplane on: clock in, break, clock out, a receipt, a visit action, a note each save on the phone, say "waiting to send", and are ordered.
- Restart the app and reboot the phone offline: queue survives. Airplane off: drains in order, nothing duplicated, a refused item is named and does not block the rest (lane rule, `docs/plans/android-send-queue-lanes-2026-12-03.md`).
- Queue counter and banners tell the truth (no stale "1 waiting").

### 5. Schedule and visits
- Day carousel, week strip, no jobs state, a visit: start, photos, complete, skip; refusal wording is plain.

### 6. Receipts (capture only until the device data lands; Tim: leave capture alone)
- Camera permission in context; torch label and that it goes off when the camera closes; auto-shoot waits for a steady frame; duplicate warning; Keep for later; owner one-step file; crew goes to approval. Offline save and single send.

### 7. Add menu, client, job, quote, invoice
- All Add items in order; greyed items answer with the right head; client then job; quote lines and send to Tim's own address only; invoice draft, GST, review before Send; PDF attached.

### 8. Kaname, Penny, Otto, Sam, Mia, Yui, Ada
- Each head opens, answers, explains; no financial advice wording from Penny; Otto visit window.

### 9. Money and accounting
- Overview, GST, accountant step (Not now emails nobody), export.

### 10. Account, settings, notifications
- Sign-out, switch business, notification permission asked in context, push registered and unregistered on sign-out.

### 11. Self-update
- Phone sees a newer version in its feed, offers it, downloads, installs in place, keeps data and queue, shows the new version. A feed with `force_update` blocks; without it allows Later. A tenant sees its own feed (Ittai release for new businesses).

### 12. Accessibility and layout (last, because it repeats stages 3 to 7)
- Text size 2.0 on the tab bar, Add menu, clock, trip gate, receipts, quiz; TalkBack names; contrast; touch targets 48 dp; timezone not the phone's own assumption (phone TZ differs from Vancouver).
- **Design rules (Tim, 2026-12-04: "the walker always checks design rules are enforced"):** `scripts/local-site.sh smoke` runs `scripts/design-rules/check-buttons.mjs` (every office page, desktop and phone width; a ratchet: counts may only go down) and `scripts/guardian/rules.py` runs in phpunit. On the phone, look at every button against `docs/design/buttons/BUTTONS.md`: the filled button is last (bottom of a stack), a decision tile says its result, a disabled button says why when tapped, a loading button keeps its width. Add a regression row here for every button bug.

## Result line format
`Round <date> · build <version> · device · business · 0 ✓ 1 ✓ 2 – 3 ✗(finding) … · green only if every stage ✓`

## What has failed before (these are the first rows to recheck)
- 2.2.24: clock-in flip and trip gate; fixed, extra cases found. 2.2.35: recorder rows with doubled `/api/api` path blocked the whole queue (stage 3 and 4). Large text: tab bar and Add menu (stage 12).
