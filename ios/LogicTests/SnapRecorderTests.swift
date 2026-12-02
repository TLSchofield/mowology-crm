import Foundation

private func expect(_ condition: @autoclosure () -> Bool, _ message: String) {
    guard condition() else { fputs("FAIL: \(message)\n", stderr); exit(1) }
}
private let t0 = Date(timeIntervalSince1970: 1_800_000_000)
private func snap(_ n: Int = 0, auto: Bool = true, at: Date? = nil) -> SnapRecord {
    SnapRecordBuilder.snap(at: at ?? t0.addingTimeInterval(Double(n)), auto: auto, timeMs: 3200, build: "1.3.140", tablet: false,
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
expect(s.deviceClass == "phone" && s.outcome == nil && s.hintShown == "none", "phone, no outcome yet (the server fills it only while unknown), no hint")
let wire = s.wire
expect(wire["record_id"] as? String == s.recordId && wire["occurred_at_ms"] != nil && wire["shot_kind"] as? String == "auto", "wire names")
expect(wire["attempts"] == nil && wire["rd_total"] == nil && wire["outline_area"] as? Double == 0.42, "no local counter, no nil fields")
let allowedKeys: Set<String> = ["record_id", "platform", "shot_kind", "occurred_at_ms", "app_build", "device_class", "camera_w", "camera_h",
    "outline_area", "hint_shown", "outcome", "gate_would_shoot_ms", "shutter_ms", "reader_engine", "reader_version",
    "rd_total", "rd_date", "rd_vendor", "rd_tax", "rd_line_count",
    "torch", "torch_by", "device_model", "since_prev_ms", "recorder_overhead_ms"]
var done = s
SnapRecordBuilder.setReader(&done, engine: "vision", version: "1.2", fields: fields())
expect(Set(done.wire.keys).isSubset(of: allowedKeys), "only keys the server knows (no install id, model id, sharpness, light_on)")
for (k, v) in done.wire { expect(v is String || v is NSNumber, "value for \(k) is a number or a word, not nested") }
expect(done.isClean && done.rdDate == "edited" && done.rdVendor == "empty", "reader verdicts")
expect(SnapRecordBuilder.snap(at: t0, auto: true, timeMs: 99_999_999, build: "1.3 (140)!", tablet: true, camera: (w: 0, h: 5),
        outlineArea: 7, hint: "Hold still please").shutterMs == nil, "kind decides the field")
let odd = SnapRecordBuilder.snap(at: t0, auto: true, timeMs: 99_999_999, build: "1.3 (140)!", tablet: true, camera: (w: 0, h: 5),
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
// New optional keys
let rich = SnapRecordBuilder.snap(at: t0, auto: false, timeMs: 800, build: "1.3.140", tablet: false, camera: nil, outlineArea: nil, hint: "none",
    torchOn: true, torchByPerson: true, deviceModel: "iPhone15,2", sincePrevMs: 4200, overheadMs: 3)
expect(rich.isClean && rich.torch == "on" && rich.torchBy == "person" && rich.deviceModel == "iPhone15.2" && rich.sincePrevMs == 4200
       && rich.recorderOverheadMs == 3, "torch, device model, since previous, overhead")
expect(Set(rich.wire.keys).isSubset(of: allowedKeys), "new keys are on the server's list")
let plain = SnapRecordBuilder.snap(at: t0, auto: true, timeMs: 1, build: nil, tablet: false, camera: nil, outlineArea: nil, hint: "none",
    torchOn: false, deviceModel: "My iPhone!", sincePrevMs: 700_000, overheadMs: 99_999)
expect(plain.torch == "off" && plain.torchBy == "default" && plain.deviceModel == nil && plain.sincePrevMs == nil && plain.recorderOverheadMs == 5000,
       "torch off by default, a name with spaces is not a model, out-of-range gap dropped, overhead clamped")
bad = s; bad.deviceModel = "Tim's iPhone"; expect(!bad.isClean, "device name refused")
bad = s; bad.torch = "maybe"; expect(!bad.isClean, "torch word")
bad = s; bad.sincePrevMs = 600_001; expect(!bad.isClean, "since_prev range")
// Reader field verdicts
expect(SnapReaderField.classify(readHadValue: false, same: false) == "empty", "empty")
expect(SnapReaderField.classify(readHadValue: false, same: false, finalHasValue: true) == "added", "added: reader empty, person typed it")
expect(SnapReaderField.classify(readHadValue: true, same: true) == "read_accepted", "accepted")
expect(SnapReaderField.classify(readHadValue: true, same: false) == "edited", "edited")
expect(SnapReaderField.sameMoney(45.99, 45.994) && !SnapReaderField.sameMoney(45.99, 46.0) && !SnapReaderField.sameMoney(nil, 1), "money compare")
expect(SnapReaderField.sameText(" Home Depot ", "home depot") && !SnapReaderField.sameText("a", "b"), "text compare")


// ---- queue: rows go at once, updates follow ----
let server = Set(["outcome", "rd_total", "rd_date", "rd_vendor", "rd_tax", "rd_line_count", "read_ms", "shutter_ms", "reader_engine",
                  "reader_version", "hint_shown", "snapped_within_5s"])   // copy of SnapCaseService::UPDATE_KEYS
expect(SnapUpdate.keys == server, "update keys equal the server's UPDATE_KEYS")
var q = SnapQueue()
let a = snap(1)
expect(q.addRow(a) && q.count == 1, "row queued")
expect(q.nextBatch(now: t0).count == 1, "the row is sent at once, not held")
expect(!q.addRow(bad), "queue refuses a dirty row")
let f = SnapUpdate.make(recordId: a.recordId, at: t0, outcome: "filed", engine: "vision", version: "1.2", fields: fields("added"))
expect(f.isClean && f.wire["update_of"] as? String == a.recordId && f.wire["outcome"] as? String == "filed", "update wire")
expect(Set(f.wire.keys).subtracting(["update_of"]).isSubset(of: server), "update carries only update keys")
expect(f.wire["rd_total"] as? String == "added", "added is a verdict")
var dirty = f; dirty.rdTotal = "$4.50"; expect(!dirty.isClean, "a value is not a verdict")
dirty = f; dirty.recordId = "x"; expect(!dirty.isClean, "update needs a real record id")
expect(!q.addUpdate(dirty), "dirty update refused")
expect(q.addUpdate(f) && q.count == 2, "update queued")
var items = q.nextBatch(now: t0)
expect(items.count == 2, "row and update in one batch")
if case .row = items[0] {} else { expect(false, "row first, so it precedes its update") }
// stored / updated: both done
q.apply([SnapResult(status: "stored"), SnapResult(status: "updated")], to: items, now: t0)
expect(q.count == 0, "stored and updated are deleted")
// duplicate = success; resend of an item no longer queued changes nothing
q.apply([SnapResult(status: "duplicate"), SnapResult(status: "duplicate")], to: items, now: t0)
expect(q.count == 0 && q.nextBatch(now: t0).isEmpty, "resend is a no-op")
// not_found: kept, retried after 10 minutes, dropped after 24 hours
let u1 = SnapUpdate.make(recordId: a.recordId, at: t0, outcome: "deleted")
q.addUpdate(u1)
items = q.nextBatch(now: t0)
q.apply([SnapResult(status: "rejected", error: "not_found")], to: items, now: t0)
expect(q.count == 1 && q.nextBatch(now: t0.addingTimeInterval(599)).isEmpty, "not_found waits")
expect(q.nextBatch(now: t0.addingTimeInterval(601)).count == 1, "not_found retried after 10 minutes")
expect((q.waitSeconds(now: t0) ?? 0) > 590, "wake-up is scheduled for the retry")
items = q.nextBatch(now: t0.addingTimeInterval(601))
q.apply([SnapResult(status: "rejected", error: "not_found")], to: items, now: t0.addingTimeInterval(25 * 3600))
expect(q.count == 0, "not_found after 24 h is dropped")
// any other rejection drops; rate_limited keeps and backs off; a missing answer keeps
let r2 = snap(2); q.addRow(r2)
q.apply([SnapResult(status: "rejected", error: "bad_shutter_ms")], to: q.nextBatch(now: t0), now: t0)
expect(q.count == 0, "other rejections are dropped")
q.addRow(r2)
q.apply([SnapResult(status: "rate_limited")], to: q.nextBatch(now: t0), now: t0)
expect(q.count == 1 && q.nextBatch(now: t0).isEmpty && !q.nextBatch(now: t0.addingTimeInterval(31)).isEmpty, "rate_limited kept, backs off")
q.apply([], to: q.nextBatch(now: t0.addingTimeInterval(31)), now: t0.addingTimeInterval(31))
expect(q.count == 1, "no answer for an item keeps it")
let ok = q.nextBatch(now: t0.addingTimeInterval(10_000)); q.apply([SnapResult(status: "stored")], to: ok, now: t0.addingTimeInterval(10_000))
expect(q.count == 0 && q.nextBatch(now: t0).isEmpty, "stored clears the back-off")
// Two updates for the same record are told apart by position
var q2 = SnapQueue(); let m = snap(3); q2.addRow(m)
q2.addUpdate(.make(recordId: m.recordId, at: t0, outcome: "retaken_10s")); q2.addUpdate(.make(recordId: m.recordId, at: t0, outcome: "filed"))
let b2 = q2.nextBatch(now: t0)
q2.apply([SnapResult(status: "stored"), SnapResult(status: "rejected", error: "not_found"), SnapResult(status: "updated")], to: b2, now: t0)
expect(q2.updates.count == 1 && q2.updates[0].outcome == "retaken_10s", "results are matched to items by order")
// Cap 200 over rows and updates, oldest dropped
var c = SnapQueue()
for n in 0..<250 { c.addRow(snap(n)); if n % 3 == 0 { c.addUpdate(.make(recordId: snap(n).recordId, at: t0.addingTimeInterval(Double(n)), outcome: "deleted")) } }
expect(c.count == 200, "cap 200, got \(c.count)")
expect(c.rows.map(\.occurredAtMs).min()! > 1_800_000_000_000, "oldest dropped")
let dup = c.rows[0]; let before = c.count
c.addRow(dup); expect(c.count == before, "same record id is not queued twice")
// Batches of 50
expect(c.nextBatch(now: t0).count == 50, "batch of 50")
let all = c.nextBatch(now: t0)
c.apply(all.map { _ in SnapResult(status: "stored") }, to: all, now: t0)
expect(c.count == before - 50, "sent removed")
// Offline: failure backs off, success resets, back-off caps at 30 min
c.failed(now: t0); expect(c.nextBatch(now: t0).isEmpty, "backing off")
expect(!c.nextBatch(now: t0.addingTimeInterval(31)).isEmpty, "retries after the back-off")
var c2 = SnapQueue(); c2.addRow(snap())
for _ in 0..<10 { c2.failed(now: t0) }
expect(c2.nextBatch(now: t0.addingTimeInterval(1_799)).isEmpty && !c2.nextBatch(now: t0.addingTimeInterval(1_801)).isEmpty, "caps at 30 minutes")
// Unreadable answer or 429: kept for ever (the cap bounds it), backing off
var c3 = SnapQueue(); c3.addRow(snap())
for _ in 0..<8 { c3.refused(c3.nextBatch(now: t0.addingTimeInterval(99_999)), now: t0) }
expect(c3.count == 1 && c3.nextBatch(now: t0).isEmpty, "never dropped for a missing answer, backing off")
// Links survive a relaunch, single-use, capped
var c5 = SnapQueue(); let l = snap(); c5.link(queueId: "q-1", recordId: l.recordId, atMs: 1)
let reloaded = try! JSONDecoder().decode(SnapQueue.self, from: try! JSONEncoder().encode(c5))
expect(reloaded.links.first?.recordId == l.recordId, "link kept across relaunch")
var c6 = reloaded
expect(c6.takeLink(queueId: "q-1") == l.recordId && c6.takeLink(queueId: "q-1") == nil, "link is single-use")
for n in 0..<260 { c6.link(queueId: "q\(n)", recordId: l.recordId, atMs: Int64(n)) }
expect(c6.links.count == 200 && c6.takeLink(queueId: "q0") == nil && c6.takeLink(queueId: "q259") != nil, "links capped, oldest dropped")
// Round trip (rows, updates, retry time)
var c7 = SnapQueue(); c7.addRow(snap(1)); c7.addUpdate(.make(recordId: snap(1).recordId, at: t0, outcome: "deleted"))
c7.apply([SnapResult(status: "rate_limited"), SnapResult(status: "rejected", error: "not_found")], to: c7.nextBatch(now: t0), now: t0)
expect(try! JSONDecoder().decode(SnapQueue.self, from: try! JSONEncoder().encode(c7)) == c7, "queue round trip")
// Sign-out wipe
c7.wipe()
expect(c7.count == 0 && c7.links.isEmpty && c7.nextBatch(now: t0.addingTimeInterval(9_999)).isEmpty, "wipe empties everything")
expect(c7.addRow(snap()) && c7.nextBatch(now: t0).count == 1, "queue works after a wipe, no back-off")
// A record never holds text, values or pictures: every wire value is a word from a list, a number or a yes/no
for it in [SnapItem.row(rich), .update(f)] { for (k, v) in it.wire { expect(!(v is [Any]) && !(v is [String: Any]), "\(k) is flat") } }
print("SnapRecorder logic checks passed")
