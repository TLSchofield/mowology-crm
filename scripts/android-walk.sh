#!/usr/bin/env bash
# scripts/android-walk.sh — drive an Android test device or emulator BY LABEL, never by stale coordinates.
#
# Why (2026-11-29): a loop of blind taps on remembered coordinates walked off the app onto the launcher and
# Chrome, and four of five "screenshots" were of the wrong screen. Every step here finds the thing by its
# visible text, then checks the app is still in front. docs/plans/ittai-android-test-plan.md says how to use it.
#
# Usage:  scripts/android-walk.sh <command> [args]
#   labels                 list what is on screen: "[tap] Label  x,y" (clickable) or "      Label"
#   tap "Label"            tap the first node whose text or description equals Label (else contains it)
#   tapxy X Y              last resort, then verify with: fg
#   text "some words"      type text (spaces handled)
#   key back|home|enter    key press
#   swipe up|down          scroll the screen
#   snap NAME              screenshot to $WALK_OUT/NAME.png and print the path
#   fg                     print the foreground package; exit 1 when it is not the app under test
#   cold                   force-stop, reset the crash-loop breaker, start, wait for the app in front
#   install DIR            install DIR/android/app/build/outputs/apk/ittai/debug/app-ittai-debug.apk, but only when
#                          DIR/.done says "exit 0" and is newer than DIR/.started (a stale marker is not a build)
#   wait "Label" [secs]    wait until Label is on screen (default 15 s); exit 1 if it never shows
#   offline on|off         airplane mode (a queued action should say so; reconnect should send it once)
#
# Env: ANDROID_SERIAL (default R9PT10Q650H, the Samsung tablet; the emulator is emulator-5554),
#      PKG (default ca.ittai.crew), WALK_OUT (default /tmp/android-walk).
set -uo pipefail

ADB="${ADB:-$HOME/Library/Android/sdk/platform-tools/adb}"
DEV="${ANDROID_SERIAL:-R9PT10Q650H}"
PKG="${PKG:-ca.ittai.crew}"
ACT="${ACT:-ca.mowology.crew.MainActivity}"
OUT="${WALK_OUT:-/tmp/android-walk}"
mkdir -p "$OUT"
a() { "$ADB" -s "$DEV" "$@"; }

dump() {   # prints "clickable<TAB>label<TAB>cx<TAB>cy" per labelled node; retries once (spinners make dumps flaky)
  local n
  for n in 1 2; do
    a shell uiautomator dump /sdcard/walk.xml >/dev/null 2>&1 && break
    sleep 0.6
  done
  a exec-out cat /sdcard/walk.xml 2>/dev/null | python3 -c '
import sys, re
x = sys.stdin.read()
for m in re.finditer(r"<node [^>]*>", x):
    n = m[0]
    t = re.search(r" text=\"([^\"]*)\"", n); d = re.search(r"content-desc=\"([^\"]*)\"", n); b = re.search(r"bounds=\"\[(\d+),(\d+)\]\[(\d+),(\d+)\]\"", n)
    lab = (t and t[1]) or (d and d[1])
    if lab and b:
        x1, y1, x2, y2 = map(int, b.groups())
        print("%s\t%s\t%d\t%d" % ("1" if "clickable=\"true\"" in n else "0", lab.replace("\n", " "), (x1 + x2) // 2, (y1 + y2) // 2))
'
}

fg() {
  local f; f="$(a shell dumpsys window 2>/dev/null | grep -E 'mCurrentFocus|mFocusedApp' | head -2)"
  if echo "$f" | grep -q "$PKG"; then echo "$PKG"; return 0; fi
  echo "NOT THE APP: ${f:-unknown}" >&2; return 1
}

cmd="${1:-}"; shift || true
case "$cmd" in
  labels) dump | awk -F'\t' '{ printf "%s %s  %s,%s\n", ($1=="1"?"[tap]":"     "), $2, $3, $4 }' ;;
  tap)
    want="${1:?label}"
    hit="$(dump | awk -F'\t' -v w="$want" '$2==w {print $3" "$4; exit}')"
    [ -n "$hit" ] || hit="$(dump | awk -F'\t' -v w="$want" 'index($2,w) {print $3" "$4; exit}')"
    [ -n "$hit" ] || { echo "no label '$want' on screen" >&2; exit 1; }
    a shell input tap $hit; sleep 0.8; fg >/dev/null || exit 2 ;;
  tapxy) a shell input tap "$1" "$2"; sleep 0.8 ;;
  text) a shell input text "${1// /%s}" ;;
  key) case "${1:-}" in back) a shell input keyevent 4 ;; home) a shell input keyevent 3 ;; enter) a shell input keyevent 66 ;; *) echo "key back|home|enter" >&2; exit 1 ;; esac ;;
  swipe) case "${1:-}" in up) a shell input swipe 400 900 400 300 300 ;; down) a shell input swipe 400 300 400 900 300 ;; *) echo "swipe up|down" >&2; exit 1 ;; esac ;;
  snap) f="$OUT/${1:?name}.png"; a exec-out screencap -p > "$f"; echo "$f" ;;
  fg) fg ;;
  cold)
    a shell input keyevent 3; sleep 1
    a shell am force-stop "$PKG"; sleep 1
    a shell run-as "$PKG" sh -c 'f=shared_prefs/crash-loop-breaker.xml; [ -f $f ] && sed -i -e "/name=\"strikes\"/d" -e "/name=\"safeUntil\"/d" -e "s/name=\"cleanExit\" value=\"false\"/name=\"cleanExit\" value=\"true\"/" $f' >/dev/null 2>&1 || true
    a shell am start -n "$PKG/$ACT" >/dev/null
    for _ in $(seq 1 30); do sleep 1; fg >/dev/null 2>&1 && break; done
    sleep 6; fg ;;
  install)
    d="${1:?build dir}"
    [ -f "$d/.done" ] && [ "$d/.done" -nt "$d/.started" ] && grep -q '^exit 0' "$d/.done" || { echo "no finished, successful build in $d (.done missing, stale or failed)" >&2; exit 1; }
    a install -r "$d/android/app/build/outputs/apk/ittai/debug/app-ittai-debug.apk" | tail -1 ;;
  wait)
    want="${1:?label}"; secs="${2:-15}"; end=$(( $(date +%s) + secs ))
    while [ "$(date +%s)" -lt "$end" ]; do dump | awk -F'\t' -v w="$want" 'index($2,w){f=1} END{exit !f}' && exit 0; sleep 1; done
    echo "'$want' did not appear in ${secs}s" >&2; exit 1 ;;
  offline) case "${1:-}" in on) a shell cmd connectivity airplane-mode enable ;; off) a shell cmd connectivity airplane-mode disable ;; *) echo "offline on|off" >&2; exit 1 ;; esac ;;
  *) sed -n 2,28p "$0"; exit 1 ;;
esac
