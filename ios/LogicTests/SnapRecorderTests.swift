import Foundation

private func expect(_ condition: @autoclosure () -> Bool, _ message: String) {
    guard condition() else { fputs("FAIL: \(message)\n", stderr); exit(1) }
}
private let t0 = Date(timeIntervalSince1970: 1_800_000_000)
private func snap(_ n: Int = 0) -> SnapRecord {
    SnapRecordBuilder.snap(snapId: UUID().uuidString, at: t0.addingTimeInterval(Double(n)), openToShotMs: 3200, auto: n % 2 == 0,
                           retakeWithin10s: false, blurRetakes: 1, outlineFound: true, lightOn: true, sharpness: 420,
                           hint: "hold_still", shotIndex: 1, sincePrevShotMs: nil)
}

// Record content: only numbers, yes/no and listed words.
let s = snap()
expect(s.isClean, "a built snap record is clean")
expect(s.kind == .snap && s.occurredAt == "2027-01-15T08:00:00Z", "time it happened, UTC: \(s.occurredAt)")
expect(s.data["shot_kind"] == .word("auto"), "auto shot kind")
expect(snap(1).data["shot_kind"] == .word("shutter"), "shutter shot kind")
expect(SnapRecordBuilder.snap(snapId: UUID().uuidString, at: t0, openToShotMs: -5, auto: true, retakeWithin10s: true, blurRetakes: 0,
        outlineFound: false, lightOn: false, sharpness: 99_999_999_999, hint: "Hold still please", shotIndex: 0, sincePrevShotMs: 900).data["gate_hint"] == .word("none"),
       "free-text hint becomes none")
let clampedSnap = SnapRecordBuilder.snap(snapId: UUID().uuidString, at: t0, openToShotMs: -5, auto: true, retakeWithin10s: true, blurRetakes: 0,
        outlineFound: false, lightOn: false, sharpness: 99_999_999_999, hint: "none", shotIndex: 0, sincePrevShotMs: nil)
expect(clampedSnap.isClean && clampedSnap.data["open_to_shot_ms"] == .int(0) && clampedSnap.data["sharpness"] == .int(SnapVocabulary.maxNumber), "numbers clamped")
// Anything outside the vocabulary is refused.
let dirty1 = SnapRecord(id: UUID().uuidString, snapId: UUID().uuidString, kind: .snap, occurredAt: "x", data: ["vendor": .word("Home Depot")])
let dirty2 = SnapRecord(id: UUID().uuidString, snapId: UUID().uuidString, kind: .snap, occurredAt: "x", data: ["shot_kind": .word("Home Depot")])
let dirty3 = SnapRecord(id: UUID().uuidString, snapId: UUID().uuidString, kind: .snap, occurredAt: "x", data: ["total": .int(4599)])
let dirty4 = SnapRecord(id: UUID().uuidString, snapId: UUID().uuidString, kind: .reader, occurredAt: "x", data: ["fields": .fields(["total": "$45.99"])])
let dirty5 = SnapRecord(id: "not-a-uuid", snapId: UUID().uuidString, kind: .snap, occurredAt: "x", data: [:])
for (i, d) in [dirty1, dirty2, dirty3, dirty4, dirty5].enumerated() { expect(!d.isClean, "dirty record \(i) refused") }
var q = SnapQueue()
expect(!q.add(dirty1) && q.count == 0, "queue refuses a dirty record")
// Reader record carries verdicts only.
let r = SnapRecordBuilder.reader(snapId: UUID().uuidString, at: t0, engine: "Haiku 5.5!", version: "5.5",
                                 fields: ["total": "edited", "date": "read_accepted", "vendor": "empty", "tax": "read_accepted", "line_count": "edited"])
expect(r.isClean && r.data["engine"] == .word("other"), "odd engine label becomes other: \(String(describing: r.data["engine"]))")
expect(SnapRecordBuilder.reader(snapId: UUID().uuidString, at: t0, engine: "vision", version: nil, fields: [:]).data["engine"] == .word("vision"), "engine label kept")
let wireText = String(data: try! JSONSerialization.data(withJSONObject: r.wire), encoding: .utf8)!
expect(!wireText.contains("attempts"), "local counter never goes up")
expect(wireText.contains("occurred_at") && wireText.contains("snap_id"), "wire names")
let o = SnapRecordBuilder.outcome(snapId: UUID().uuidString, at: t0, "filed")
expect(o.isClean && SnapRecordBuilder.outcome(snapId: UUID().uuidString, at: t0, "kept").isClean, "outcome records clean")
// Reader field verdicts
expect(SnapReaderField.classify(readHadValue: false, same: false) == "empty", "empty")
expect(SnapReaderField.classify(readHadValue: true, same: true) == "read_accepted", "accepted")
expect(SnapReaderField.classify(readHadValue: true, same: false) == "edited", "edited")
expect(SnapReaderField.sameMoney(45.99, 45.994) && !SnapReaderField.sameMoney(45.99, 46.0) && !SnapReaderField.sameMoney(nil, 1), "money compare")
expect(SnapReaderField.sameText(" Home Depot ", "home depot") && !SnapReaderField.sameText("a", "b"), "text compare")

// Queue cap: 200, oldest dropped
for n in 0..<250 { q.add(snap(n)) }
expect(q.count == 200, "cap 200, got \(q.count)")
expect(q.records.first?.occurredAt == SnapRecordBuilder.iso(t0.addingTimeInterval(50)), "oldest 50 dropped")
// Idempotent add
let before = q.count
q.add(q.records[5])
expect(q.count == before, "same record id is not queued twice")

// Batches of 50, sent removes, resend of acknowledged ids is a no-op success
let now = t0
let b1 = q.nextBatch(now: now)
expect(b1.count == 50, "batch of 50")
q.sent(b1.map(\.id))
expect(q.count == 150, "sent removed")
q.sent(b1.map(\.id))
expect(q.count == 150, "resend of the same ids changes nothing")

// Offline: failure keeps everything and backs off, then retries
q.failed(now: now)
expect(q.count == 150 && q.nextBatch(now: now).isEmpty, "backing off after a failure")
expect(q.nextBatch(now: now.addingTimeInterval(31)).count == 50, "retries after the back-off")
q.sent([])
expect(q.nextBatch(now: now).count == 50, "a success resets the back-off")
// Back-off grows and caps
var q2 = SnapQueue(); q2.add(snap())
for _ in 0..<10 { q2.failed(now: now) }
expect(q2.nextBatch(now: now.addingTimeInterval(1_799)).isEmpty && !q2.nextBatch(now: now.addingTimeInterval(1_801)).isEmpty, "back-off caps at 30 minutes")

// Refused by the server: kept for a few tries, then dropped
var q3 = SnapQueue(); let one = snap(); q3.add(one)
for i in 1...4 { q3.refused([one.id], now: now); expect(q3.count == 1, "kept after refusal \(i)") }
q3.refused([one.id], now: now)
expect(q3.count == 0, "dropped after 5 refusals")

// Survives a relaunch (file round trip) without the local counter leaking into the shape
let saved = try! JSONEncoder().encode(q)
let loaded = try! JSONDecoder().decode(SnapQueue.self, from: saved)
expect(loaded == q, "queue round trip")

// Sign-out wipe
q.wipe()
expect(q.count == 0 && q.nextBatch(now: now.addingTimeInterval(9_999)).isEmpty, "wipe empties the queue")
expect(q.add(snap()) && q.count == 1, "queue works after a wipe, back-off cleared")
expect(q.nextBatch(now: now).count == 1, "no back-off after wipe")
print("SnapRecorder logic checks passed")
