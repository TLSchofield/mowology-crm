//
//  SnapRecorderLogic.swift
//  MowologyCRM
//
//  The snap recorder, numbers layer (Tim, 2026-12-02: shadow mode for everyone, numbers only).
//  Pure logic, Foundation only, checked by `bash ios/LogicTests/run.sh`. SnapRecorder (Core/Offline) holds the file and the send.
//
//  One FLAT record per snap, the shape the server accepts (contract: header of public/api/snaps/submit.php on the server
//  branch): numbers, yes/no and words from fixed lists only, never a picture, a vendor, an amount, a name or typed text.
//  `SnapRecord.isClean` mirrors the server's ranges and lists, so a record that would be rejected is never queued.
//  A record stays OPEN until its outcome (and reader verdicts) are known, then moves to the send queue complete,
//  because the server never changes a stored record.
//

import Foundation

enum SnapVocabulary {
    static let shotKinds: Set<String> = ["auto", "shutter", "take_anyway", "shadow_would"]
    static let hints: Set<String> = ["none", "move_closer", "fit_whole", "dark_surface", "snapped"]
    static let outcomes: Set<String> = ["kept", "deleted", "retaken_10s", "filed", "unknown"]
    static let readResults: Set<String> = ["read_accepted", "edited", "empty"]
    static let readerFields = ["total", "date", "vendor", "tax", "line_count"]
    static let deviceClasses: Set<String> = ["phone", "tablet", "unknown"]
    static let msMax = 3_600_000

    /// A label the server chose or the build carries ("vision", "1.3.140"): letters, digits and . _ + - only.
    static func label(_ raw: String?, max: Int = 40) -> String? {
        guard let raw, !raw.isEmpty, raw.count <= max else { return nil }
        return raw.range(of: "^[A-Za-z0-9._+-]+$", options: .regularExpression) != nil ? raw : nil
    }
}

struct SnapRecord: Codable, Equatable {
    var recordId: String
    var platform = "ios"
    var shotKind: String
    var occurredAtMs: Int64
    var appBuild: String?
    var deviceClass: String?
    var cameraW: Int?
    var cameraH: Int?
    var outlineArea: Double?
    var hintShown: String?
    var outcome: String?
    var gateWouldShootMs: Int?   // auto shots: camera open to shot
    var shutterMs: Int?          // person's shutter: camera open to shot
    var readerEngine: String?
    var readerVersion: String?
    var rdTotal: String?
    var rdDate: String?
    var rdVendor: String?
    var rdTax: String?
    var rdLineCount: String?
    /// Local only, never sent: how often the server refused this record.
    var attempts = 0

    enum CodingKeys: String, CodingKey {
        case recordId = "record_id", platform, shotKind = "shot_kind", occurredAtMs = "occurred_at_ms", appBuild = "app_build",
             deviceClass = "device_class", cameraW = "camera_w", cameraH = "camera_h", outlineArea = "outline_area",
             hintShown = "hint_shown", outcome, gateWouldShootMs = "gate_would_shoot_ms", shutterMs = "shutter_ms",
             readerEngine = "reader_engine", readerVersion = "reader_version", rdTotal = "rd_total", rdDate = "rd_date",
             rdVendor = "rd_vendor", rdTax = "rd_tax", rdLineCount = "rd_line_count", attempts
    }

    /// The body the server reads: no local counters, nil fields left out.
    var wire: [String: Any] {
        guard let data = try? JSONEncoder().encode(self),
              var obj = (try? JSONSerialization.jsonObject(with: data)) as? [String: Any] else { return [:] }
        obj.removeValue(forKey: "attempts")
        return obj
    }

    var readerVerdicts: [String: String?] {
        ["total": rdTotal, "date": rdDate, "vendor": rdVendor, "tax": rdTax, "line_count": rdLineCount]
    }

    /// True when the server would take it: every word on its list, every number in range.
    var isClean: Bool {
        guard recordId.range(of: "^[A-Za-z0-9-]{8,40}$", options: .regularExpression) != nil, platform == "ios",
              SnapVocabulary.shotKinds.contains(shotKind), occurredAtMs > 0 else { return false }
        if let v = appBuild, SnapVocabulary.label(v, max: 24) == nil { return false }
        if let v = deviceClass, !SnapVocabulary.deviceClasses.contains(v) { return false }
        for v in [cameraW, cameraH] { if let v, !(1...20000).contains(v) { return false } }
        if let v = outlineArea, !(v >= 0 && v <= 1) { return false }
        if let v = hintShown, !SnapVocabulary.hints.contains(v) { return false }
        if let v = outcome, !SnapVocabulary.outcomes.contains(v) { return false }
        for v in [gateWouldShootMs, shutterMs] { if let v, !(0...SnapVocabulary.msMax).contains(v) { return false } }
        if let v = readerEngine, SnapVocabulary.label(v) == nil { return false }
        if let v = readerVersion, SnapVocabulary.label(v) == nil { return false }
        for v in readerVerdicts.values { if let v, !SnapVocabulary.readResults.contains(v) { return false } }
        return true
    }
}

enum SnapRecordBuilder {
    /// A new record for a kept shot. `openToShotMs` runs from camera open (not from first outline).
    static func snap(recordId: String = UUID().uuidString, at: Date, auto: Bool, openToShotMs: Int, build: String?, tablet: Bool,
                     camera: (w: Int, h: Int)?, outlineArea: Double?, hint: String) -> SnapRecord {
        let ms = min(max(openToShotMs, 0), SnapVocabulary.msMax)
        var r = SnapRecord(recordId: recordId, shotKind: auto ? "auto" : "shutter",
                           occurredAtMs: Int64(at.timeIntervalSince1970 * 1000))
        r.appBuild = SnapVocabulary.label(build, max: 24)
        r.deviceClass = tablet ? "tablet" : "phone"
        if let c = camera, (1...20000).contains(c.w), (1...20000).contains(c.h) { r.cameraW = c.w; r.cameraH = c.h }
        if let a = outlineArea { r.outlineArea = min(max((a * 1000).rounded() / 1000, 0), 1) }
        r.hintShown = SnapVocabulary.hints.contains(hint) ? hint : "none"
        r.outcome = "kept"
        if auto { r.gateWouldShootMs = ms } else { r.shutterMs = ms }
        return r
    }

    /// Share of the frame (0-1) a four-corner outline covers (shoelace formula).
    static func area(of corners: [(x: Double, y: Double)]) -> Double? {
        guard corners.count == 4 else { return nil }
        var sum = 0.0
        for i in 0..<4 {
            let a = corners[i], b = corners[(i + 1) % 4]
            sum += a.x * b.y - b.x * a.y
        }
        return min(abs(sum) / 2, 1)
    }

    static func setReader(_ r: inout SnapRecord, engine: String?, version: String?, fields: [String: String]) {
        r.readerEngine = SnapVocabulary.label(engine)
        r.readerVersion = SnapVocabulary.label(version)
        r.rdTotal = fields["total"]; r.rdDate = fields["date"]; r.rdVendor = fields["vendor"]
        r.rdTax = fields["tax"]; r.rdLineCount = fields["line_count"]
    }
}

/// What happened to one field the reader filled in. Only the verdict leaves the phone, never either value.
enum SnapReaderField {
    static func classify(readHadValue: Bool, same: Bool) -> String {
        guard readHadValue else { return "empty" }
        return same ? "read_accepted" : "edited"
    }

    static func sameMoney(_ a: Double?, _ b: Double?) -> Bool {
        guard let a, let b else { return false }
        return abs(a - b) < 0.005
    }

    static func sameText(_ a: String?, _ b: String?) -> Bool {
        func norm(_ s: String?) -> String { (s ?? "").trimmingCharacters(in: .whitespacesAndNewlines).lowercased() }
        return norm(a) == norm(b)
    }
}

/// Open records wait for their outcome; closed ones queue for sending. Cap 200 in all (oldest dropped), batches of 50,
/// back-off after a failed send, a record the server keeps refusing is dropped.
struct SnapQueue: Codable, Equatable {
    static let cap = 200
    static let batchSize = 50
    static let maxRefusals = 5
    static let backoff: [TimeInterval] = [30, 120, 600, 1800]
    /// An open record nobody finished (app killed, receipt abandoned) is sent as it stands after this long.
    static let staleAfter: TimeInterval = 30 * 60

    private(set) var open: [SnapRecord] = []
    private(set) var ready: [SnapRecord] = []
    private(set) var failures = 0
    private(set) var retryAfter: Date?

    var count: Int { open.count + ready.count }
    var readyCount: Int { ready.count }

    init() {}
    init(from decoder: Decoder) throws {
        let c = try decoder.container(keyedBy: CodingKeys.self)
        open = try c.decodeIfPresent([SnapRecord].self, forKey: .open) ?? []
        ready = try c.decodeIfPresent([SnapRecord].self, forKey: .ready) ?? []
        links = try c.decodeIfPresent([String: String].self, forKey: .links) ?? [:]
        failures = try c.decodeIfPresent(Int.self, forKey: .failures) ?? 0
        retryAfter = try c.decodeIfPresent(Date.self, forKey: .retryAfter)
    }
    enum CodingKeys: String, CodingKey { case open, ready, links, failures, retryAfter }

    private func has(_ id: String) -> Bool { open.contains { $0.recordId == id } || ready.contains { $0.recordId == id } }

    /// A new shot. False when the record is not clean (never queued).
    @discardableResult
    mutating func begin(_ record: SnapRecord) -> Bool {
        guard record.isClean else { return false }
        guard !has(record.recordId) else { return true }
        open.append(record)
        while count > Self.cap { dropOldest() }
        return true
    }

    /// The oldest record by the time it happened, open or ready.
    private mutating func dropOldest() {
        let o = open.enumerated().min { $0.element.occurredAtMs < $1.element.occurredAtMs }
        let r = ready.enumerated().min { $0.element.occurredAtMs < $1.element.occurredAtMs }
        switch (o, r) {
        case let (o?, r?): if o.element.occurredAtMs <= r.element.occurredAtMs { open.remove(at: o.offset) } else { ready.remove(at: r.offset) }
        case let (o?, nil): open.remove(at: o.offset)
        case let (nil, r?): ready.remove(at: r.offset)
        default: break
        }
        links = links.filter { _, id in open.contains { $0.recordId == id } }
    }

    /// Receipt-queue id -> record id, kept with the queue so a receipt filed after a relaunch still finds its record.
    private(set) var links: [String: String] = [:]
    mutating func link(queueId: String, recordId: String) {
        guard open.contains(where: { $0.recordId == recordId }) else { return }
        links[queueId] = recordId
    }
    mutating func takeLink(queueId: String) -> String? { links.removeValue(forKey: queueId) }

    /// Change an open record (outcome, reader verdicts). A change that makes it unclean is ignored.
    /// `retaken_10s` sticks: a later kept/filed does not undo the bad-shot signal.
    mutating func update(_ id: String, _ change: (inout SnapRecord) -> Void) {
        guard let i = open.firstIndex(where: { $0.recordId == id }) else { return }
        var r = open[i]
        let before = r.outcome
        change(&r)
        if before == "retaken_10s", r.outcome == "kept" || r.outcome == "filed" { r.outcome = before }
        if r.isClean { open[i] = r }
    }

    /// Finished: ready to send, complete.
    mutating func close(_ id: String) {
        guard let i = open.firstIndex(where: { $0.recordId == id }) else { return }
        ready.append(open.remove(at: i))
    }

    /// Open records older than `staleAfter` go out as they stand.
    mutating func closeStale(now: Date) {
        let cutoff = Int64((now.timeIntervalSince1970 - Self.staleAfter) * 1000)
        for r in open where r.occurredAtMs < cutoff { close(r.recordId) }
    }

    func nextBatch(now: Date) -> [SnapRecord] {
        if let t = retryAfter, now < t { return [] }
        return Array(ready.prefix(Self.batchSize))
    }

    /// The server took them (stored or duplicate).
    mutating func sent(_ ids: [String]) {
        ready.removeAll { ids.contains($0.recordId) }
        failures = 0
        retryAfter = nil
    }

    /// Offline, signed out, 5xx, 429: keep everything, wait longer each time.
    mutating func failed(now: Date) {
        retryAfter = now.addingTimeInterval(Self.backoff[min(failures, Self.backoff.count - 1)])
        failures += 1
    }

    /// Dropped by the server's own verdict (rejected: resending repeats the refusal).
    mutating func rejected(_ ids: [String]) {
        ready.removeAll { ids.contains($0.recordId) }
    }

    /// The whole batch was refused (an unreadable answer): keep for a few tries, then give up on the record.
    mutating func refused(_ ids: [String], now: Date) {
        ready = ready.compactMap { r in
            guard ids.contains(r.recordId) else { return r }
            var c = r
            c.attempts += 1
            return c.attempts >= Self.maxRefusals ? nil : c
        }
        failed(now: now)
    }

    /// Sign-out: the next person on this phone owns none of this.
    mutating func wipe() {
        open = []; ready = []; links = [:]; failures = 0; retryAfter = nil
    }
}
