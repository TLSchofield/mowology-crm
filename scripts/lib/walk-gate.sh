#!/usr/bin/env bash
# scripts/lib/walk-gate.sh — the app release gate (Tim, 2026-12-04: "updates for iOS and Android are fully tested before they are
# deployed"). Sourced by the Android release scripts at the top of `publish`, before anything is uploaded.
#
#   walk_gate <platform> <file being released> <version>
#
# Needs docs/reviews/walk-record-<platform>-<version>.json (format: docs/reviews/walk-record-TEMPLATE.json; checks:
# app/Modules/Release/Services/WalkRecordValidator.php). Refuses: no record, a record for another file (checksum) or version,
# any stage not ok (standard lane), tests not recorded as passed, no review file. Every app release counts as sensitive
# (crew apps are on the CLAUDE.md Codex-review list), so a review file named in the record must exist.
# The commit in the record is a commit of the APP repo (~/Projects/mowology-android): it must exist there.
# Tim's typed yes is a separate human step this gate does NOT replace. No bypass flag exists on purpose; for an emergency use the
# critical lane in the record (docs/plans/release-gate-and-critical-lane-2026-12-04.md), which still names what was not run.
walk_gate() {
  local platform="$1" file="$2" version="$3" rec commit tests review overdue=no
  rec="docs/reviews/walk-record-$platform-$version.json"
  [ -f "$rec" ] || { printf 'REFUSED: no walk record at %s. Walk the build (docs/plans/android-walk-order.md), write the record, then publish.\n' "$rec" >&2; return 1; }
  commit="$(python3 -c 'import json,sys; print(json.load(open(sys.argv[1])).get("commit",""))' "$rec")"
  if [ "$platform" = android ]; then
    git -C "${ANDROID_REPO:-$HOME/Projects/mowology-android}" cat-file -e "${commit}^{commit}" 2>/dev/null \
      || { printf 'REFUSED: commit %s in the record is not in the Android repo\n' "$commit" >&2; return 1; }
  fi
  tests="$(python3 -c 'import json,sys; print("yes" if json.load(open(sys.argv[1])).get("tests_passed") is True else "no")' "$rec")"
  review="$(python3 -c 'import json,sys; print((json.load(open(sys.argv[1])).get("codex") or {}).get("review_file") or "")' "$rec")"
  [ -f "docs/reviews/make-up-overdue" ] && overdue=yes
  php tools/walk-record-check.php "$rec" "$platform" "$version" "$file" "$commit" "$tests" yes "$review" "$overdue" || return 1
}
