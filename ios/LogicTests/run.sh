#!/usr/bin/env bash
# run.sh — compile and run the iOS pure-logic checks on the Mac (no XCTest target exists).
# Each pair below is <app source file> + <checks file>; add a line per new logic file.
set -eu
ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
SRC="$ROOT/ios/MowologyCRM/MowologyCRM"
OUT="$(mktemp -d "${TMPDIR:-/tmp}/mowology-ios-logic-tests.XXXXXX")"
mkdir -p "$OUT"
export CLANG_MODULE_CACHE_PATH="$OUT/module-cache"

run() {
  local name="$1"; shift
  swiftc -suppress-warnings -o "$OUT/$name" "$@"
  "$OUT/$name"
}

python3 -B "$ROOT/ios/LogicTests/test_swift_bridge.py"

# Receipt payment suggestions: only server-supported values may be preselected; unknown stays blank.
cp "$ROOT/ios/LogicTests/ReceiptPaymentMethodTests.swift" "$OUT/main.swift"
run receiptpayment "$SRC/Core/Models/ReceiptIntakeResponse.swift" "$OUT/main.swift"

# iPhone form disabled reasons and validation order (2026-11-26).
cp "$ROOT/ios/LogicTests/FormReasonTests.swift" "$OUT/main.swift"
run formreasons "$SRC/Core/Design/Ittai/FormReasonRules.swift" "$OUT/main.swift"

# Receipt review: aligned values, missing/not-proposed states, and derived selection.
cp "$ROOT/ios/LogicTests/ReceiptCompareTests.swift" "$OUT/main.swift"
run receiptcompare "$SRC/Core/Models/BookkeeperModels.swift" "$OUT/main.swift"

# Snap an invoice (2026-11-30): outcomes, proposals, confirm body and wording.
cp "$ROOT/ios/LogicTests/InvoiceSnapTests.swift" "$OUT/main.swift"
run invoicesnap "$SRC/Features/Invoices/InvoiceSnapLogic.swift" "$OUT/main.swift"

# Receipts list: conservative detection of OCR text that is not a merchant name.
cp "$ROOT/ios/LogicTests/ReceiptRowTests.swift" "$OUT/main.swift"
run receiptrow "$SRC/Features/Receipts/ReceiptRowRules.swift" "$OUT/main.swift"

# Penny receipt card: optional one-question contract, floating-photo corner snap, zoom clamps and session memory.
cp "$ROOT/ios/LogicTests/ReceiptCardTests.swift" "$OUT/main.swift"
run receiptcard "$SRC/Core/Models/BookkeeperModels.swift" "$OUT/main.swift"

# Shared two-line work-screen header: admin visibility, state copy, dismissal, and selection controls.
cp "$ROOT/ios/LogicTests/ScreenHeaderTests.swift" "$OUT/main.swift"
run screenheader -DSCREEN_HEADER_LOGIC_ONLY "$SRC/Features/Team/ScreenHead.swift" "$OUT/main.swift"

# Supplier item lookup: 24-hour expiry, local filtering/ranking, merge and 60-row cap.
cp "$ROOT/ios/LogicTests/VendorItemRulesTests.swift" "$OUT/main.swift"
run vendoritems -DVENDOR_ITEM_RULES_ONLY "$SRC/Core/Offline/VendorItemCache.swift" "$OUT/main.swift"

# Main-thread stall decisions and same-build crash-loop evaluation.
cp "$ROOT/ios/LogicTests/CrashGuardTests.swift" "$OUT/main.swift"
run crashguards -DCRASH_GUARD_LOGIC_ONLY "$SRC/Core/Diagnostics/HangWatchdog.swift" \
  "$SRC/Core/Diagnostics/CrashLoopBreaker.swift" "$SRC/Core/Diagnostics/AppDiagnostics.swift" "$OUT/main.swift"

# swiftc treats the file named main.swift as the entry point — copy the checks to that name.
cp "$ROOT/ios/LogicTests/BatchCameraModelsTests.swift" "$OUT/main.swift"
run batchcamera "$SRC/Features/Camera/BatchCameraModels.swift" "$OUT/main.swift"

# Receipt camera (2026-11-09): when it may shoot, retakes, the switch.
cp "$ROOT/ios/LogicTests/ReceiptSteadyGateTests.swift" "$OUT/main.swift"
run receiptsteady "$SRC/Features/Camera/ReceiptSteadyGate.swift" "$OUT/main.swift"

# Meniscus tab bar: notch shape (cups the bead with the gap, joins the edge horizontally, symmetric), slots, nearest tab.
cp "$ROOT/ios/LogicTests/MiaWhenTests.swift" "$OUT/main.swift"
run miawhen "$SRC/Features/Team/MiaWhen.swift" "$OUT/main.swift"

# Add → Quote totals (2026-11-08).
cp "$ROOT/ios/LogicTests/QuoteMathTests.swift" "$OUT/main.swift"
run quotemath "$SRC/Features/Tasks/QuoteMath.swift" "$OUT/main.swift"

# Offline outbox for what the phone creates (2026-11-08): whose entries, what to send, the status line.
cp "$ROOT/ios/LogicTests/CreateOutboxTests.swift" "$OUT/main.swift"
run createoutbox "$SRC/Core/Offline/CreateOutboxLogic.swift" "$OUT/main.swift"

# Visit work saved without signal: whole-list coalescing, ordered notes, ownership, refusal, removal.
cp "$ROOT/ios/LogicTests/VisitWorkQueueTests.swift" "$OUT/main.swift"
run visitworkqueue "$SRC/Core/Offline/VisitWorkQueueLogic.swift" "$OUT/main.swift"

# Shared phones (2026-11-26): the cached schedule belongs to whoever signed in last.
cp "$ROOT/ios/LogicTests/ScheduleCacheOwnerTests.swift" "$OUT/main.swift"
run schedulecacheowner "$SRC/Core/Offline/ScheduleCacheOwner.swift" "$OUT/main.swift"

# The head's spine (2026-11-07): right-hand counts, open state, role lines.
cp "$ROOT/ios/LogicTests/HeadSpineTests.swift" "$OUT/main.swift"
run headspine "$SRC/Features/Team/HeadSpineLogic.swift" "$OUT/main.swift"

# Penny's one next-decision rule: materials/job receipts first, then deposits, cheques, duplicates, receipts.
cp "$ROOT/ios/LogicTests/PennyDecisionTests.swift" "$OUT/main.swift"
run pennydecision "$SRC/Features/Team/HeadSpineLogic.swift" "$OUT/main.swift"

cp "$ROOT/ios/LogicTests/MeniscusGeometryTests.swift" "$OUT/main.swift"
run meniscus "$SRC/Core/Design/Ittai/ItMeniscusGeometry.swift" "$SRC/Core/Design/Ittai/ItTokens.swift" "$OUT/main.swift"

# Opt-in Bar lab: launch parsing, keyboard overlap/curve, Dynamic Type metrics and dial height.
cp "$ROOT/ios/LogicTests/BarLabTests.swift" "$OUT/main.swift"
run barlab "$SRC/Core/Design/Ittai/ItTokens.swift" "$SRC/Core/Design/Ittai/ItBarLab.swift" "$OUT/main.swift"

# Ittai v1.2 design layer: contrast in light/dark/field, precedence, frozen symbol ladder, hexagon tap areas.
cp "$ROOT/ios/LogicTests/IttaiDesignTests.swift" "$OUT/main.swift"
run ittaidesign -DKNOWLEDGE_GEOMETRY_ONLY "$SRC/Core/Design/Ittai/ItTokens.swift" "$SRC/Core/Design/Ittai/ItTheme.swift" \
  "$SRC/Core/Design/Ittai/ItSymbol.swift" "$SRC/Core/Design/Ittai/ItHexagonGeometry.swift" \
  "$SRC/Features/Splash/CharlieBrainSplash.swift" \
  "$SRC/Core/Design/Ittai/ItKnowledgeGeometry.swift" \
  "$SRC/Core/Design/Ittai/ItIcons.swift" "$SRC/Core/Design/Ittai/ItComponents.swift" \
  "$SRC/Core/Models/KnowledgeModels.swift" "$SRC/Core/Models/BusinessIdentityModels.swift" \
  "$SRC/Core/Design/Ittai/ItKnowledgeBrain.swift" "$SRC/Core/Design/Ittai/ItPennyOnboarding.swift" "$OUT/main.swift"

# Business setup: real models, URLs and view model against a fake transport, in TestFlight Release mode.
run businessidentity -O -parse-as-library "$SRC/Core/Models/KnowledgeModels.swift" \
  "$SRC/Core/Models/BusinessIdentityModels.swift" "$SRC/Core/Network/APIEndpoints.swift" "$SRC/Core/Network/Server.swift" \
  "$SRC/Core/Network/APIError.swift" "$SRC/Core/Diagnostics/AppDiagnostics.swift" \
  "$SRC/Core/Diagnostics/ErrorDetails.swift" "$SRC/Core/Network/KnowledgeAPI.swift" \
  "$SRC/Features/Team/BusinessIdentityViewModel.swift" "$ROOT/ios/LogicTests/MorningBriefStoreStub.swift" "$ROOT/ios/LogicTests/BusinessIdentityTests.swift"

# Persisted diagnostics, rotation/redaction and exact HTTP/transport/decoding errors.
run diagnostics -parse-as-library "$SRC/Core/Diagnostics/AppDiagnostics.swift" \
  "$SRC/Core/Diagnostics/ErrorDetails.swift" "$SRC/Core/Network/APIError.swift" \
  "$ROOT/ios/LogicTests/DiagnosticsTests.swift"

# Schedule interrupts only for a recorded, readable pending Otto decision.
run ottoattention -parse-as-library "$SRC/Core/Models/BookkeeperModels.swift" \
  "$SRC/Core/Models/TeamHeadModels.swift" "$SRC/Features/Team/MiaWhen.swift" "$ROOT/ios/LogicTests/OttoAttentionTests.swift"

# Schedule timeline (Tim, 2026-11-05): stop states, one-line windows, timer text, next pick, left-site memory, switch.
cp "$ROOT/ios/LogicTests/ScheduleTimelineTests.swift" "$OUT/main.swift"
run scheduletimeline "$SRC/Core/Design/MWTheme.swift" "$SRC/Core/Models/ServiceHistory.swift" "$SRC/Core/Models/Visit.swift" \
  "$SRC/Core/Models/Stop.swift" "$SRC/Features/Schedule/ScheduleTimelineRules.swift" "$OUT/main.swift"

# Display-only schedule names and the 04:00-local first-open assembly gate.
cp "$ROOT/ios/LogicTests/SchedulePresentationTests.swift" "$OUT/main.swift"
run schedulepresentation "$SRC/Core/Design/MWTheme.swift" "$SRC/Core/Models/ServiceHistory.swift" "$SRC/Core/Models/Visit.swift" \
  "$SRC/Core/Models/Stop.swift" "$SRC/Features/Schedule/ScheduleTimelineRules.swift" "$SRC/Core/Design/Ittai/ItTokens.swift" \
  "$SRC/Core/Design/Ittai/ItTheme.swift" "$SRC/Core/Design/Ittai/ItSymbol.swift" \
  "$SRC/Core/Design/Ittai/ItSymbolAssembly.swift" "$OUT/main.swift"

# Day carousel (2026-11-08): the strip's window, the day on the line, when it has landed, today after midnight.
cp "$ROOT/ios/LogicTests/DayCarouselTests.swift" "$OUT/main.swift"
run daycarousel "$SRC/Core/Models/ScheduleDay.swift" "$SRC/Features/Schedule/DayCarouselRules.swift" "$OUT/main.swift"

cp "$ROOT/ios/LogicTests/ScheduleFilterTests.swift" "$OUT/main.swift"
run schedulefilter "$SRC/Features/Schedule/ScheduleFilterRules.swift" "$OUT/main.swift"

# Server address (2026-11-09): the one place the app's server lives; paths become absolute URLs.
cp "$ROOT/ios/LogicTests/ServerTests.swift" "$OUT/main.swift"
run server "$SRC/Core/Network/Server.swift" "$OUT/main.swift"

# Runtime business host, directory routing and tenant separation (one-app step 7).
run serverhost -parse-as-library "$SRC/Core/Network/Server.swift" "$ROOT/ios/LogicTests/ServerHostTests.swift"

# Phone contacts onboarding (2026-11-11): display name, search, select-all-shown, batches of 100, resume point, result tally, wire payload, and the real onboarding map decoding.
cp "$ROOT/ios/LogicTests/PhoneContactsLogicTests.swift" "$OUT/main.swift"
run phonecontacts "$SRC/Features/Onboarding/PhoneContactsLogic.swift" "$SRC/Core/Models/PhoneContactsModels.swift" "$ROOT/ios/LogicTests/GoogleContactsLogicChecks.swift" "$OUT/main.swift"

# MetricKit (2026-11-13): one readable line per Apple diagnostic (real crash + CPU-exception payloads) and the daily metrics row.
cp "$ROOT/ios/LogicTests/MetricKitSummaryTests.swift" "$OUT/main.swift"
swiftc -suppress-warnings -o "$OUT/metrickit" "$SRC/Core/Diagnostics/MetricKitSummary.swift" "$OUT/main.swift"
"$OUT/metrickit" "$ROOT/ios/LogicTests/Fixtures"

# App vitals upload (2026-11-15): log line -> server event (real MetricKit lines + HangWatchdog wording), the offline outbox, back-off.
cp "$ROOT/ios/LogicTests/VitalsEventsTests.swift" "$OUT/main.swift"
swiftc -suppress-warnings -o "$OUT/vitals" "$SRC/Core/Diagnostics/VitalsEvents.swift" "$SRC/Core/Diagnostics/MetricKitSummary.swift" "$OUT/main.swift"
"$OUT/vitals" "$ROOT/ios/LogicTests/Fixtures"
# Receipts empty-screen wording and the one-time Kaname welcome (2026-11-13).
cp "$ROOT/ios/LogicTests/KanameWelcomeTests.swift" "$OUT/main.swift"
run kanamewelcome "$SRC/Features/Receipts/ReceiptsEmptyWording.swift" "$SRC/Features/Splash/KanameWelcome.swift" "$OUT/main.swift"

# Ittai opening motion (2026-11-13): the Android ItOpeningMotionTest sample times, ported — Swift frames equal Android's.
cp "$ROOT/ios/LogicTests/OpeningMotionTests.swift" "$OUT/main.swift"
run openingmotion "$SRC/Core/Design/Ittai/ItOpeningMotion.swift" "$OUT/main.swift"

# Phone sign-up + new-business onboarding (2026-11-13): validation, bodies, code rules, step order, what each step posts.
cp "$ROOT/ios/LogicTests/SignUpLogicTests.swift" "$OUT/main.swift"
run signuplogic "$SRC/Features/Onboarding/SignUpLogic.swift" "$SRC/Features/Onboarding/BusinessOnboardingLogic.swift" "$OUT/main.swift"

# Sign-up directory host: strict tenant URLs, lookup response mapping, and owner-facing messages.
run signuphost -parse-as-library "$SRC/Features/Onboarding/SignUpTransport.swift" \
  "$SRC/Features/Onboarding/SignUpLogic.swift" "$ROOT/ios/LogicTests/SignUpHostTests.swift"

# Onboarding bottom bar (2026-11-13): Kaname alone, no bar before the account exists, open on Kaname afterwards.
cp "$ROOT/ios/LogicTests/OnboardingBarTests.swift" "$OUT/main.swift"
run onboardingbar "$SRC/Features/Onboarding/OnboardingBarLogic.swift" "$OUT/main.swift"

# Kaname's onboarding-spine brain: persisted done count, completion face, motion phases and screenshot demo states.
cp "$ROOT/ios/LogicTests/BrainOnSpineTests.swift" "$OUT/main.swift"
run brainonspine "$SRC/Features/Onboarding/BusinessOnboardingLogic.swift" "$OUT/main.swift"

# Snap recorder, numbers layer (2026-12-02): record content (no text, values or pictures), queue cap 200, batches of 50, offline back-off, resend, sign-out wipe.
cp "$ROOT/ios/LogicTests/SnapRecorderTests.swift" "$OUT/main.swift"
run snaprecorder "$SRC/Features/Camera/SnapRecorderLogic.swift" "$OUT/main.swift"
