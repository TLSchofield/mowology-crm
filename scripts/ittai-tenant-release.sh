#!/usr/bin/env bash
# ittai-tenant-release.sh — move every real tenant (Heritage, Fern Tree, and any later one) to the newest Ittai Android build.
# Why (Tim, 2026-12-03): "ensure that the tenant package is also updated so that they always get the latest version". Tenant feeds
# (public/crm/downloads/app-version.<business>.json) pin their own release, so a Mowology release never reaches them; before this
# script the files were edited by hand and Sam and Claudia sat on 2.2.35. The install page reads the live feed, so it follows.
#
#   scripts/ittai-tenant-release.sh status                               # each tenant feed, live and in git, against the newest APK on disk
#   scripts/ittai-tenant-release.sh prepare <ittai.apk> "<notes>" [--optional] [--with-tests]
#                                                                        # check the APK, copy it into downloads, update the feeds (files only)
#   scripts/ittai-tenant-release.sh publish                              # deploy: APK, then the feeds (each through deploy-safe.sh)
#
# prepare refuses: a wrong package, a wrong signing key, a build not higher than every selected feed, or a missing/dummy google-services.
# By default the update is REQUIRED (min_build = build, like Mowology's releases): the app asks until it is installed. --optional leaves
# min_build alone. force_update stays false (it once blocked every install). Only the release fields change; every switch is kept.
# Test businesses (rehearsal2) are included only with --with-tests. Nothing is sent to anyone: tenants are asked by the app, not by email.
set -euo pipefail
cd "$(git rev-parse --show-toplevel)"
export ANDROID_HOME="${ANDROID_HOME:-$HOME/Library/Android/sdk}"
export JAVA_HOME="${JAVA_HOME:-$HOME/.jdks/jdk-17.0.18+8/Contents/Home}"
BT="$ANDROID_HOME/build-tools/34.0.0"
DEBUG_CERT="472fd50fe306fbfb90a3cbce2caa191f61fcaf26986b5565b591933f0379ba03"   # the key every installed copy carries
DL="public/crm/downloads"
TENANTS=(heritage ferntree)          # real, paying tenants
TEST_TENANTS=(rehearsal2)            # included with --with-tests
STATE="${TMPDIR:-/tmp}/ittai-tenant-release.env"
say() { printf '%s\n' "$*"; }
die() { printf 'STOP  %s\n' "$*" >&2; exit 1; }
badge() { "$BT/aapt" dump badging "$1" 2>/dev/null | sed -n "s/^package: name='\([^']*\)' versionCode='\([^']*\)' versionName='\([^']*\)'.*/\1 \2 \3/p"; }
feed_of() { echo "$DL/app-version.$1.json"; }

cmd_status() {
  local newest; newest="$(ls "$DL"/ittai-crew-*.apk 2>/dev/null | sort -V | tail -1 || true)"
  say "newest Ittai APK on disk: ${newest:-none}"
  for t in ittai "${TENANTS[@]}" "${TEST_TENANTS[@]}"; do
    python3 - "$t" "$(feed_of "$t")" "${newest:-}" <<'PY'
import json, sys, urllib.request, os
t, path, newest = sys.argv[1:4]
git = json.load(open(path))["android"] if os.path.exists(path) else {}
try:
    if t == "ittai": raise RuntimeError("git only")   # the shared Ittai release file: what a NEW business is told; no address of its own
    live = json.load(urllib.request.urlopen("https://%s.ittai.ca/crm/api/app-version.php" % t, timeout=20))["android"]
    liveTxt = "live %s (%s) min %s" % (live.get("version"), live.get("build"), live.get("min_build"))
except Exception as e:
    live, liveTxt = None, ("new businesses are told this release" if t == "ittai" else "live: unreachable (%s)" % type(e).__name__)
newestVer = os.path.basename(newest)[len("ittai-crew-"):-len(".apk")] if newest else ""
flag = ""
if live and (live.get("build") != git.get("build")): flag += "  <-- LIVE DIFFERS FROM GIT"
if newestVer and git.get("version") != newestVer: flag += "  <-- BEHIND the newest APK on disk (%s)" % newestVer
print("  %-10s git %s (%s) min %s | %s%s" % (t, git.get("version"), git.get("build"), git.get("min_build"), liveTxt, flag))
PY
  done
}

cmd_prepare() {
  local apk="${1:-}" notes="${2:-}"; shift 2 || true
  [ -f "$apk" ] && [ -n "$notes" ] || die "usage: prepare <ittai.apk> \"<notes>\" [--optional] [--with-tests]"
  local optional=0 withtests=0
  for a in "$@"; do case "$a" in --optional) optional=1;; --with-tests) withtests=1;; *) die "unknown option $a";; esac; done
  read -r pkg build version <<<"$(badge "$apk")"
  [ "$pkg" = "ca.ittai.crew" ] || die "the APK is package '$pkg', not ca.ittai.crew"
  version="${version%-ittai}"            # the flavour adds "-ittai" to the name; the feeds and file names never carried it (2.2.35)
  "$BT/apksigner" verify --print-certs "$apk" | grep -q "$DEBUG_CERT" || die "the APK does not carry the debug key installed copies expect (an update would be refused)"
  local list=(ittai "${TENANTS[@]}"); [ "$withtests" = 1 ] && list+=("${TEST_TENANTS[@]}")
  for t in "${list[@]}"; do
    python3 - "$(feed_of "$t")" "$build" "$t" <<'PY' || die "build $build is not higher than $t's feed (an app only ever updates upwards)"
import json, sys
import os
cur = json.load(open(sys.argv[1]))["android"].get("build", 0) if os.path.exists(sys.argv[1]) else 0
sys.exit(0 if int(sys.argv[2]) > int(cur) else 1)
PY
  done
  local name="ittai-crew-$version.apk" sha; sha="$(shasum -a 256 "$apk" | cut -c1-64)"
  [ "$(cd "$(dirname "$apk")" && pwd)/$(basename "$apk")" = "$(pwd)/$DL/$name" ] || cp "$apk" "$DL/$name"
  for t in "${list[@]}"; do
    python3 - "$(feed_of "$t")" "$version" "$build" "$sha" "/crm/downloads/$name" "$notes" "$optional" <<'PY'
import json, sys, datetime
path, version, build, sha, url, notes, optional = sys.argv[1:8]
import os
feed = json.load(open(path)) if os.path.exists(path) else {"_comment": "What a NEW business is told (AppVersionFeed::newBusiness): Ittai's release only; the switches come from the code's new-business defaults (quiz and driver functions off).", "android": {}}
a = feed["android"]
a.update({"version": version, "build": int(build), "apk_url": url, "apk_sha256": sha,
          "released": datetime.date.today().isoformat(), "release_notes": notes, "force_update": False})
if optional != "1":
    a["min_version"] = version; a["min_build"] = int(build)
open(path, "w").write(json.dumps(feed, indent=2, ensure_ascii=False) + "\n")
PY
  done
  printf 'APK=%s\nVERSION=%s\nBUILD=%s\nSHA=%s\nTENANTS="%s"\n' "$DL/$name" "$version" "$build" "$sha" "${list[*]}" > "$STATE"
  say "prepared $name (version $version, build $build, sha256 $sha) for: ${list[*]}  [$([ "$optional" = 1 ] && echo optional || echo required) update]"
  say "next:  git add $DL/$name $(for t in "${list[@]}"; do printf '%s ' "$(feed_of "$t")"; done)&& git commit, then scripts/ittai-tenant-release.sh publish   (needs Tim's yes)"
}

cmd_publish() {
  [ -f "$STATE" ] || die "run prepare first"; . "$STATE"
  . scripts/lib/walk-gate.sh; walk_gate android "$APK" "$VERSION" || die "release gate: the build has no green walk record (nothing was uploaded)"
  [ -z "$(git status --porcelain -- "$APK" $(for t in $TENANTS; do feed_of "$t"; done))" ] || die "commit the APK and the feeds first"
  scripts/prod-pull.sh "$APK" >/dev/null 2>&1 || true          # records that the APK is new on the server
  scripts/deploy-safe.sh "$APK"                                # the file first ...
  local first=""; for t in $TENANTS; do [ "$t" != ittai ] && { first="$t"; break; }; done   # the APK is checked on a real tenant's address
  [ "$(curl -s -m 900 "https://$first.ittai.ca/crm/downloads/$(basename "$APK")" | shasum -a 256 | cut -c1-64)" = "$SHA" ] || die "the served APK's checksum is not $SHA — feeds NOT deployed"
  for t in $TENANTS; do scripts/prod-pull.sh "$(feed_of "$t")" >/dev/null 2>&1 || true; scripts/deploy-safe.sh "$(feed_of "$t")"; done   # ... the feeds last: they are what tells installed apps to update
  cmd_status
}

case "${1:-status}" in
  status) cmd_status ;;
  prepare) shift; cmd_prepare "$@" ;;
  publish) cmd_publish ;;
  *) die "usage: status | prepare <apk> \"<notes>\" [--optional] [--with-tests] | publish" ;;
esac
