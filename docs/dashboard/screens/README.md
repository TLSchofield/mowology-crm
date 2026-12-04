# Screens gallery

The dashboard's section 5 shows these images, one row per screen, **iPhone first, Android beside it**
(the iPhone is the design reference; Tim uses it daily).

## Save a screenshot from a walk

Path: `docs/dashboard/screens/<area>/<screen>-ios.png` or `<screen>-android.png`
(lower-case, hyphens only; areas and screens are listed in `docs/dashboard/screens.json`).

- Android: `adb -s <serial> exec-out screencap -p > docs/dashboard/screens/trip-gate/driving-question-android.png`
  (or the `snap` helper in `scripts/android-walk.sh`, then move the file here).
- iPhone: the walker `ios/UITests/walk.sh`, or `xcrun devicectl`/Xcode screenshot, saved the same way.
- Use a business that is not a real client (QA, rehearsal). No client names, emails or amounts on screen.
- Replace a file to refresh it; the page picks it up within 30 seconds. A missing file shows a dashed placeholder.
- A screen not in `screens.json` yet: add a `["key", "Title"]` to its area there first.
