import Foundation

private func expect(_ condition: @autoclosure () -> Bool, _ message: String) {
    guard condition() else { fputs("FAIL: \(message)\n", stderr); exit(1) }
}
private let t0 = Date(timeIntervalSince1970: 1_800_000_000)
private func snap(_ n: Int = 0, auto: Bool = true, at: Date? = nil) -> SnapRecord {
    SnapRecordBuilder.snap(at: at ?? t0.addingTimeInterval(Double(n)), auto: auto, openToShotMs: 3200, build: "1.3.140", tablet: false,
                           camera: (w: 1920, h: 1440), outlineArea: 0.42, hint: "none")
}
private func fields(_ r: String = "read_accepted") -> [String: String] {
    ["total": r, "date": "edited", "vendor": "empty", "tax": r, "line_count": "edited"]
}

// Record content: the server's flat shape, numbers / yes-no / listed words only.
let s = snap()
expect(s.isClean && s.platform == "ios" && s.occurredAtMs == 1_800_000_000_000, "built snap is clean, epoch ms")
expect(s.shotKind == "auto" && s.gateWouldShootMs == 3200 && s.shutterMs == nil, "auto shot time goes in gate_would_shoot_ms")
let h = snap(auto: false)
expect(h.shotKind == "shutter" && h.shutterMs == 3200 && h.gateWouldShootMs == nil, "shutter time goes in shutter_ms")
expect(s.deviceClass == "phone" && s.outcome == "kept" && s.hintShown == "none", "phone, kept, no hint")
let wire = s.wire
expect(wire["record_id"] as? String == s.recordId && wire["occurred_at_ms"] != nil && wire["shot_kind"] as? String == "auto", "wire names")
expect(wire["attempts"] == nil && wire["rd_total"] == nil && wire["outline_area"] as? Double == 0.42, "no local counter, no nil fields")
let allowedKeys: Set<String> = ["record_id", "platform", "shot_kind", "occurred_at_ms", "app_build", "device_class", "camera_w", "camera_h",
    "outline_area", "hint_shown", "outcome", "gate_would_shoot_ms", "shutter_ms", "reader_engine", "reader_version",
    "rd_total", "rd_date", "rd_vendor", "rd_tax", "rd_line_count"]
var done = s
SnapRecordBuilder.setReader(&done, engine: "vision", version: "1.2", fields: fields())
expect(Set(done.wire.keys).isSubset(of: allowedKeys), "only keys the server knows (no install id, model id, sharpness, light_on)")
for (k, v) in done.wire { expect(v is String || v is NSNumber, "value for \(k) is a number or a word, not nested") }
expect(done.isClean && done.rdDate == "edited" && done.rdVendor == "empty", "reader verdicts")
expect(SnapRecordBuilder.snap(at: t0, auto: true, openToShotMs: 99_999_999, build: "1.3 (140)!", tablet: true, camera: (w: 0, h: 5),
        outlineArea: 7, hint: "Hold still please").shutterMs == nil, "kind decides the field")
let odd = SnapRecordBuilder.snap(at: t0, auto: true, openToShotMs: 99_999_999, build: "1.3 (140)!", tablet: true, camera: (w: 0, h: 5),
        outlineArea: 7, hint: "Hold still please")
expect(odd.isClean && odd.gateWouldShootMs == SnapVocabulary.msMax && odd.appBuild == nil && odd.cameraW == nil
       && odd.outlineArea == 1 && odd.hintShown == "none" && odd.deviceClass == "tablet", "clamped, odd labels and free text dropped")
// Free text, values or model ids are refused outright.
var bad = s; bad.readerEngine = "Home Depot"; expect(!bad.isClean, "label with spaces refused")
bad = s; bad.rdTotal = "$45.99"; expect(!bad.isClean, "a value is not a verdict")
bad = s; bad.deviceClass = "iPhone15,2"; expect(!bad.isClean, "model id refused")
bad = s; bad.shotKind = "volley"; expect(!bad.isClean, "unknown shot kind")
bad = s; bad.recordId = "short"; expect(!bad.isClean, "bad record id")
bad = s; bad.outcome = "approved"; expect(!bad.isClean, "unknown outcome")
bad = s; bad.shutterMs = -1; expect(!bad.isClean, "negative ms")
expect(abs((SnapRecordBuilder.area(of: [(0.25, 0.1), (0.75, 0.1), (0.75, 0.9), (0.25, 0.9)]) ?? 0) - 0.4) < 1e-9, "outline area")
expect(SnapRecordBuilder.area(of: []) == nil, "no outline, no area")
// Reader field verdicts
expect(SnapReaderField.classify(readHadValue: false, same: false) == "empty", "empty")
expect(SnapReaderField.classify(readHadValue: true, same: true) == "read_accepted", "accepted")
expect(SnapReaderField.classify(readHadValue: true, same: false) == "edited", "edited")
expect(SnapReaderField.sameMoney(45.99, 45.994) && !SnapReaderField.sameMoney(45.99, 46.0) && !SnapReaderField.sameMoney(nil, 1), "money compare")
expect(SnapReaderField.sameText(" Home Depot ", "home depot") && !SnapReaderField.sameText("a", "b"), "text compare")

// Open records are not sent until closed (outcome known): the server never changes a stored record
var q = SnapQueue()
let a = snap(1)
expect(q.begin(a) && q.count == 1, "begin")
expect(q.nextBatch(now: t0).isEmpty, "an open record is not sent")
q.update(a.recordId) { $0.outcome = "filed"; SnapRecordBuilder.setReader(&$0, engine: "vision", version: nil, fields: fields()) }
q.close(a.recordId)
let b1 = q.nextBatch(now: t0)
expect(b1.count == 1 && b1[0].outcome == "filed" && b1[0].rdTotal == "read_accepted", "closed record goes out complete")
expect(!q.begin(bad), "queue refuses a dirty record")
// retaken_10s sticks over a later kept/filed
let r1 = snap(2); q.begin(r1)
q.update(r1.recordId) { $0.outcome = "retaken_10s" }
q.update(r1.recordId) { $0.outcome = "filed" }
q.close(r1.recordId)
expect(q.nextBatch(now: t0).first { $0.recordId == r1.recordId }?.outcome == "retaken_10s", "retaken_10s is not undone")
q.sent([a.recordId, r1.recordId])
// Stale open records go out as they stand (app killed, receipt abandoned)
let old = snap(at: t0.addingTimeInterval(-40 * 60)); let fresh = snap(at: t0)
q.begin(old); q.begin(fresh)
q.closeStale(now: t0)
expect(q.nextBatch(now: t0).map(\.recordId) == [old.recordId], "only the stale record closes")

// Cap 200 over open and ready, oldest dropped
var c = SnapQueue()
for n in 0..<250 { let r = snap(n); c.begin(r); if n % 2 == 0 { c.close(r.recordId) } }
expect(c.count == 200, "cap 200, got \(c.count)")
expect(c.begin(snap(300)) && c.count == 200, "still 200 after one more")
let dup = c.nextBatch(now: t0)[0]
let before = c.count
c.begin(dup)
expect(c.count == before, "same record id is not queued twice")
// Batches of 50, sent removes, resend is a no-op
expect(c.nextBatch(now: t0).count == 50, "batch of 50")
let ids = c.nextBatch(now: t0).map(\.recordId)
let total = c.count
c.sent(ids)
expect(c.count == total - 50, "sent removed")
c.sent(ids)
expect(c.count == total - 50, "resend of the same ids changes nothing")
// Offline: failure keeps everything and backs off, then retries
c.failed(now: t0)
expect(c.nextBatch(now: t0).isEmpty, "backing off after a failure")
expect(!c.nextBatch(now: t0.addingTimeInterval(31)).isEmpty, "retries after the back-off")
c.sent([])
expect(!c.nextBatch(now: t0).isEmpty, "a success resets the back-off")
var c2 = SnapQueue(); let x = snap(); c2.begin(x); c2.close(x.recordId)
for _ in 0..<10 { c2.failed(now: t0) }
expect(c2.nextBatch(now: t0.addingTimeInterval(1_799)).isEmpty && !c2.nextBatch(now: t0.addingTimeInterval(1_801)).isEmpty, "back-off caps at 30 minutes")
// Server verdicts: rejected is dropped; refusals are dropped after 5
var c3 = SnapQueue(); let y = snap(); c3.begin(y); c3.close(y.recordId)
c3.rejected([y.recordId]); expect(c3.count == 0, "rejected record dropped")
let z = snap(); c3.begin(z); c3.close(z.recordId)
for i in 1...4 { c3.refused([z.recordId], now: t0); expect(c3.count == 1, "kept after refusal \(i)") }
c3.refused([z.recordId], now: t0)
expect(c3.count == 0, "dropped after 5 refusals")
// Cap drops the OLDEST record, open or ready
var c4 = SnapQueue()
let abandoned = snap(at: t0.addingTimeInterval(-3_600)); c4.begin(abandoned)
for n in 0..<199 { let r = snap(n); c4.begin(r); c4.close(r.recordId) }
c4.begin(snap(500))
expect(c4.count == 200 && !c4.nextBatch(now: t0).isEmpty && c4.open.count == 1 && c4.open[0].recordId != abandoned.recordId, "oldest (the abandoned open one) dropped, complete records kept")
// Receipt-queue links survive a relaunch and are single-use
var c5 = SnapQueue(); let l = snap(); c5.begin(l); c5.link(queueId: "q-1", recordId: l.recordId); c5.link(queueId: "q-x", recordId: "unknown")
let reloaded = try! JSONDecoder().decode(SnapQueue.self, from: try! JSONEncoder().encode(c5))
expect(reloaded.links == ["q-1": l.recordId], "link to an open record kept, link to nothing refused")
var c6 = reloaded
expect(c6.takeLink(queueId: "q-1") == l.recordId && c6.takeLink(queueId: "q-1") == nil, "link is single-use")
expect(c5.readyCount == 0, "open records are not ready")
// Survives a relaunch
let loaded = try! JSONDecoder().decode(SnapQueue.self, from: try! JSONEncoder().encode(c))
expect(loaded == c, "queue round trip")
// Sign-out wipe
c.wipe()
expect(c.count == 0 && c.nextBatch(now: t0.addingTimeInterval(9_999)).isEmpty, "wipe empties open and ready")
let after = snap(); expect(c.begin(after) && c.count == 1, "queue works after a wipe")
c.close(after.recordId)
expect(c.nextBatch(now: t0).count == 1, "no back-off after wipe")
print("SnapRecorder logic checks passed")
