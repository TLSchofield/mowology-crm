# Self-update walk, QA business (2026-12-03) - stage 11 of docs/plans/android-walk-order.md
Build 2.2.37 (69) on the Samsung A32 (QA driver, signed in, clocked in) -> 2.2.38 (70) from the QA-only feed (`app-version.qatest.json`, min_build 70). Only the qatest business sees 2.2.38; Heritage (2.2.35) and Mowology (2.2.24) unchanged (checked live).

| Step | Result |
|---|---|
| Feed live: APK hash on the live address equals the feed hash (ef209dea...) | PASS |
| App cold start shows "Update required, Version 2.2.38" | PASS |
| One-time "install updates" permission: Allow updates opens the phone's Install unknown apps list with Ittai highlighted | PASS (granted for Ittai only) |
| Back to app: "Downloading 48 MB" progress | PASS |
| Play Protect: app scan offered, "This app looks safe", Install | PASS (the same prompt Sam and Claudia will see) |
| Installed in place: versionName 2.2.38-ittai, signing key unchanged | PASS |
| Data and sign-in kept; app relaunch goes straight to the QA driver's day, driving question shown | PASS |

## Findings (Laws of UX, polish; none blocks the update)
1. Update screen header: the "Ittai" text sits on top of the logo pieces (clipped, overlapping) at the Samsung's text size. Law: Prägnanz, Aesthetic-Usability. Fix: one wordmark or one text, not both.
2. The app closes at the end of the install and leaves the person on the home screen. Law: Zeigarnik (an open loop). Fix: say "Ittai will close to finish updating, open it again" before Install, or reopen on the new version.
3. "Downloading 48 MB" while the file is 61 MB: show the real size or a bar. Law: Doherty (progress cue), Goal-Gradient.
4. The Play Protect and Unknown-apps steps are three system screens in a row for a required update; the install page for tenants must say so in one sentence (it does for step 2).
Not yet walked: an optional (not required) update with Later; an update with the phone offline; a sha256 mismatch; an interrupted download.
