#!/usr/bin/env bash
# =============================================================================
# scripts/codex-screen-review.sh — a second pair of eyes on app screenshots (Tim, 2026-11-28).
# =============================================================================
# Sends screenshots of a THROWAWAY test tenant (samtest) to Codex (ChatGPT plan) with the Ittai v1.2 rules and the polish
# rules, and writes one short critique per screen. It catches basic design problems (spacing, button order, clipping, wording,
# hierarchy). It cannot judge motion, touch feel or what is not in the picture.
#
# Usage: scripts/codex-screen-review.sh <name> <stage=image.png[@x,y,w,h;x,y,w,h]> [<stage=image.png> ...]
#   stage   a short label ("signup", "password", "code-entry"); letters, digits, - and _
#   @x,y,w,h  boxes to paint over BEFORE sending, in the image's own pixels (use for an email, a name, a phone number).
# Every image is cropped (top 32 px status bar, bottom 66 px Android nav bar) and the boxes are painted out locally first.
# NEVER pass screenshots of Mowology's real data or any real client. Samtest ("Heritage Rehearsal") only.
# Env: CROP_TOP (32), CROP_BOTTOM (66), SCREEN_REVIEW_FOCUS (extra instruction for the prompt).
# Exit: 0 done · 3 setup/safety stop · 75 Codex usage limit (hand the same images + prompt to a Claude agent that reads them).
# Output: ~/.mowology-codex/screen-review/<name>/<stage>.md and all.md  (the sent images are kept in sent/ for audit)
# =============================================================================
set -uo pipefail
REPO="$(git rev-parse --show-toplevel)"; cd "$REPO"
# shellcheck source=lib/codex-run.sh
. "$REPO/scripts/lib/codex-run.sh"

NAME="${1:-}"; [ $# -ge 2 ] || { echo "usage: codex-screen-review.sh <name> <stage=image.png[@x,y,w,h;…]> …" >&2; exit 3; }
shift
case "$NAME" in *[!A-Za-z0-9._-]*|""|.|..|.*) echo "name: letters, digits . _ - only" >&2; exit 3 ;; esac
command -v codex >/dev/null || { echo "codex CLI not installed" >&2; exit 3; }
command -v swift >/dev/null || { echo "swift not installed (needed to crop and blank regions)" >&2; exit 3; }

DS="$REPO/docs/design/ittai-v1.2/spec/SPEC-v1.2.md"
[ -f "$DS" ] || { echo "missing $DS — wrong branch?" >&2; exit 3; }
BASE="${SCREEN_REVIEW_HOME:-$HOME/.mowology-codex/screen-review}/$NAME"
rm -rf "$BASE"; mkdir -p "$BASE/sent"
TOP="${CROP_TOP:-32}"; BOT="${CROP_BOTTOM:-66}"

STAGES=(); IMGS=()
for arg in "$@"; do
  stage="${arg%%=*}"; rest="${arg#*=}"; src="${rest%%@*}"; boxes=""
  [ "$rest" != "$src" ] && boxes="${rest#*@}"
  case "$stage" in *[!A-Za-z0-9_-]*|"") echo "bad stage label: $stage" >&2; exit 3 ;; esac
  [ -f "$src" ] || { echo "no such image: $src" >&2; exit 3; }
  out="$BASE/sent/$stage.png"
  BX=(); [ -n "$boxes" ] && IFS=';' read -r -a BX <<< "$boxes"
  swift "$REPO/scripts/lib/blank-regions.swift" "$src" "$out" "$TOP" "$BOT" ${BX[@]+"${BX[@]}"} || { echo "could not prepare $src" >&2; exit 3; }
  STAGES+=("$stage"); IMGS+=("$out")
done

PROMPT="$BASE/prompt.md"
{
  echo "You are a senior product designer reviewing screenshots of an Android app (tablet, text scale 1.3). Each image is one stage, in this order:"
  i=1; for s in "${STAGES[@]}"; do echo "  image $i = $s"; i=$((i+1)); done
  echo
  echo "The design system (Ittai v1.2) is below. House rules on top of it: a pair of decision buttons sits side by side with the main action in indigo on the RIGHT;"
  echo "never two filled primaries; 48 px minimum touch targets; at least 12 px between buttons; labels near their values; copy is plain, short, no trade-specific"
  echo "words, no advice, no filler; one clear next action per screen; nothing clipped, truncated or cut off at text scale 1.3; no screen should look different from"
  echo "its siblings without a reason."
  echo
  echo "For EACH image write a section headed with its stage name and list only real findings, each as: [DEFECT|SUGGESTION] what is wrong, where on the screen, a concrete fix."
  echo "If a screen is fine, write 'Fine.' Do not praise, do not rewrite the product, do not invent features. At the end, list the 3 most important fixes across all screens."
  echo "You can only see what is in the pictures: say 'cannot tell from a still' rather than guess about motion or touch."
  [ -n "${SCREEN_REVIEW_FOCUS:-}" ] && { echo; echo "Extra focus: $SCREEN_REVIEW_FOCUS"; }
  echo; echo "=== SPEC v1.2 ==="; cat "$DS"
} > "$PROMPT"

IMGARGS=(); for f in "${IMGS[@]}"; do IMGARGS+=(--image "$f"); done
OUT="$BASE/all.md"; rc=0
CODEX_CALLER="codex-screen-review.sh $NAME" codex_run "$BASE/codex.log" --sandbox read-only --skip-git-repo-check --ephemeral -C "$BASE" -o "$OUT" "${IMGARGS[@]}" -- "$(cat "$PROMPT")" || rc=$?
if [ "$rc" = "$CODEX_LIMIT_RC" ]; then echo "CODEX LIMIT — hand $BASE/sent/*.png and $PROMPT to a Claude agent that reads images"; exit "$rc"; fi
[ "$rc" = 0 ] || { echo "codex failed (rc=$rc) — see $BASE/codex.log" >&2; exit "$rc"; }
echo "critique: $OUT"
echo "images sent (audit): $BASE/sent/"
