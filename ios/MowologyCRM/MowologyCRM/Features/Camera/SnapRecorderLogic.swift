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
//  The snap row goes out at once; late facts (outcome, reader verdicts) follow as UPDATE items {"update_of": id, ...} that
//  fill only still-empty fields on the server, so a resend is harmless. The base row never carries `outcome` (the server
//  fills it only while "unknown"), so the first outcome sent (retaken_10s, deleted, filed) is the one that sticks.
//

import Foundation

enum SnapVocabulary {
    static let shotKinds: Set<String> = ["auto", "shutter", "take_anyway", "shadow_would"]
    static let hints: Set<String> = ["none", "move_closer", "fit_whole", "dark_surface", "snapped"]
    static let outcomes: Set<String> = ["kept", "deleted", "retaken_10s", "filed", "unknown"]
    static let readResults: Set<String> = ["read_accepted", "edited", "empty", "added"]
    static let torchBy: Set<String> = ["default", "person"]
    static let torch: Set<String> = ["on", "off"]
    static let sincePrevMax = 600_000
    static let overheadMax = 5_000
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
    var torch: String?           // on | off
    var torchBy: String?         // default | person
    var deviceModel: String?     // hardware label such as iPhone15,2, never free text
    var sincePrevMs: Int?        // since the previous kept shot, 0-600000
    var recorderOverheadMs: Int? // main-thread cost of recording, 0-5000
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
             rdVendor = "rd_vendor", rdTax = "rd_tax", rdLineCount = "rd_line_count", attempts,
             torch, torchBy = "torch_by", deviceModel = "device_model", sincePrevMs = "since_prev_ms",
             recorderOverheadMs = "recorder_overhead_ms"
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
        if let v = torch, !SnapVocabulary.torch.contains(v) { return false }
        if let v = torchBy, !SnapVocabulary.torchBy.contains(v) { return false }
        if let v = deviceModel, v.range(of: "^[A-Za-z0-9._-]{1,24}$", options: .regularExpression) == nil { return false }
        if let v = sincePrevMs, !(0...SnapVocabulary.sincePrevMax).contains(v) { return false }
        if let v = recorderOverheadMs, !(0...SnapVocabulary.overheadMax).contains(v) { return false }
        if let v = readerEngine, SnapVocabulary.label(v) == nil { return false }
        if let v = readerVersion, SnapVocabulary.label(v) == nil { return false }
        for v in readerVerdicts.values { if let v, !SnapVocabulary.readResults.contains(v) { return false } }
        return true
    }
}

enum SnapRecordBuilder {
    /// A new record for a kept shot. `timeMs`: for an auto shot, camera open to shot (gate_would_shoot_ms); for the person's
    /// shutter, press to saved (shutter_ms). No `outcome`: it follows as an update once known.
    static func snap(recordId: String = UUID().uuidString, at: Date, auto: Bool, timeMs: Int, build: String?, tablet: Bool,
                     camera: (w: Int, h: Int)?, outlineArea: Double?, hint: String, torchOn: Bool? = nil, torchByPerson: Bool = false,
                     deviceModel: String? = nil, sincePrevMs: Int? = nil, overheadMs: Int? = nil) -> SnapRecord {
        let ms = min(max(timeMs, 0), SnapVocabulary.msMax)
        var r = SnapRecord(recordId: recordId, shotKind: auto ? "auto" : "shutter",
                           occurredAtMs: Int64(at.timeIntervalSince1970 * 1000))
        r.appBuild = SnapVocabulary.label(build, max: 24)
        r.deviceClass = tablet ? "tablet" : "phone"
        if let c = camera, (1...20000).contains(c.w), (1...20000).contains(c.h) { r.cameraW = c.w; r.cameraH = c.h }
        if let a = outlineArea { r.outlineArea = min(max((a * 1000).rounded() / 1000, 0), 1) }
        r.hintShown = SnapVocabulary.hints.contains(hint) ? hint : "none"
        if auto { r.gateWouldShootMs = ms } else { r.shutterMs = ms }
        if let t = torchOn { r.torch = t ? "on" : "off"; r.torchBy = torchByPerson ? "person" : "default" }
        // The server pattern has no comma: hw.machine "iPhone15,2" goes as "iPhone15.2".
        if let m = deviceModel?.replacingOccurrences(of: ",", with: "."), m.range(of: "^[A-Za-z0-9._-]{1,24}$", options: .regularExpression) != nil { r.deviceModel = m }
        if let p = sincePrevMs, (0...SnapVocabulary.sincePrevMax).contains(p) { r.sincePrevMs = p }
        if let o = overheadMs { r.recorderOverheadMs = min(max(o, 0), SnapVocabulary.overheadMax) }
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
    /// empty = reader found nothing and the person left it blank; added = reader found nothing, the person typed it.
    static func classify(readHadValue: Bool, same: Bool, finalHasValue: Bool = false) -> String {
        guard readHadValue else { return finalHasValue ? "added" : "empty" }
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

/// A late fact about a row already sent (or queued): fills only still-empty fields on the server.
struct SnapUpdate: Codable, Equatable {
    static let keys: Set<String> = ["outcome", "rd_total", "rd_date", "rd_vendor", "rd_tax", "rd_line_count", "read_ms", "shutter_ms",
                                    "reader_engine", "reader_version", "hint_shown", "snapped_within_5s"]
    var uid: String
    var recordId: String
    var createdMs: Int64
    var outcome: String?
    var rdTotal: String?
    var rdDate: String?
    var rdVendor: String?
    var rdTax: String?
    var rdLineCount: String?
    var readerEngine: String?
    var readerVersion: String?
    var attempts = 0
    /// A "not_found" answer (its row is not stored yet): wait before trying again.
    var retryAt: Date?

    static func make(recordId: String, at: Date, outcome: String? = nil, engine: String? = nil, version: String? = nil,
                     fields: [String: String] = [:]) -> SnapUpdate {
        var u = SnapUpdate(uid: UUID().uuidString, recordId: recordId, createdMs: Int64(at.timeIntervalSince1970 * 1000))
        u.outcome = outcome
        u.readerEngine = SnapVocabulary.label(engine)
        u.readerVersion = SnapVocabulary.label(version)
        u.rdTotal = fields["total"]; u.rdDate = fields["date"]; u.rdVendor = fields["vendor"]
        u.rdTax = fields["tax"]; u.rdLineCount = fields["line_count"]
        return u
    }

    var wire: [String: Any] {
        var o: [String: Any] = ["update_of": recordId]
        let pairs: [(String, String?)] = [("outcome", outcome), ("rd_total", rdTotal), ("rd_date", rdDate), ("rd_vendor", rdVendor),
            ("rd_tax", rdTax), ("rd_line_count", rdLineCount), ("reader_engine", readerEngine), ("reader_version", readerVersion)]
        for (k, v) in pairs { if let v { o[k] = v } }
        return o
    }

    var isClean: Bool {
        guard recordId.range(of: "^[A-Za-z0-9-]{8,40}$", options: .regularExpression) != nil else { return false }
        if let v = outcome, !SnapVocabulary.outcomes.contains(v) { return false }
        for v in [rdTotal, rdDate, rdVendor, rdTax, rdLineCount] { if let v, !SnapVocabulary.readResults.contains(v) { return false } }
        if let v = readerEngine, SnapVocabulary.label(v) == nil { return false }
        if let v = readerVersion, SnapVocabulary.label(v) == nil { return false }
        return Set(wire.keys).subtracting(["update_of"]).isSubset(of: Self.keys)
    }
}

/// One thing to send: a new row or an update.
enum SnapItem: Equatable {
    case row(SnapRecord)
    case update(SnapUpdate)
    var wire: [String: Any] {
        switch self { case .row(let r): return r.wire; case .update(let u): return u.wire }
    }
}

/// The server's per-item answer.
struct SnapResult: Equatable {
    var status: String
    var error: String?
}

struct SnapLink: Codable, Equatable {
    var queueId: String
    var recordId: String
    var atMs: Int64
}

/// Rows and updates waiting to be sent. Cap 200 in all (oldest dropped), batches of 50 (rows first, so a row precedes
/// its updates), back-off after a failed send, nothing is dropped for a missing answer.
struct SnapQueue: Codable, Equatable {
    static let cap = 200
    static let batchSize = 50
    static let backoff: [TimeInterval] = [30, 120, 600, 1800]
    /// An update whose row is not stored yet: try again after this, give up after `notFoundGiveUp`.
    static let notFoundRetry: TimeInterval = 10 * 60
    static let notFoundGiveUp: TimeInterval = 24 * 3600

    private(set) var rows: [SnapRecord] = []
    private(set) var updates: [SnapUpdate] = []
    private(set) var links: [SnapLink] = []
    private(set) var failures = 0
    private(set) var retryAfter: Date?

    var count: Int { rows.count + updates.count }

    init() {}
    init(from decoder: Decoder) throws {
        let c = try decoder.container(keyedBy: CodingKeys.self)
        rows = (try? c.decode([SnapRecord].self, forKey: .rows)) ?? []
        updates = (try? c.decode([SnapUpdate].self, forKey: .updates)) ?? []
        links = (try? c.decode([SnapLink].self, forKey: .links)) ?? []
        failures = (try? c.decode(Int.self, forKey: .failures)) ?? 0
        retryAfter = try? c.decode(Date.self, forKey: .retryAfter)
    }
    enum CodingKeys: String, CodingKey { case rows, updates, links, failures, retryAfter }

    /// A new row. False when it is not clean (never queued).
    @discardableResult
    mutating func addRow(_ r: SnapRecord) -> Bool {
        guard r.isClean else { return false }
        guard !rows.contains(where: { $0.recordId == r.recordId }) else { return true }
        rows.append(r)
        trim()
        return true
    }

    @discardableResult
    mutating func addUpdate(_ u: SnapUpdate) -> Bool {
        guard u.isClean else { return false }
        updates.append(u)
        trim()
        return true
    }

    /// The oldest by the time it happened, row or update.
    private mutating func trim() {
        while count > Self.cap {
            let r = rows.enumerated().min { $0.element.occurredAtMs < $1.element.occurredAtMs }
            let u = updates.enumerated().min { $0.element.createdMs < $1.element.createdMs }
            switch (r, u) {
            case let (r?, u?): if r.element.occurredAtMs <= u.element.createdMs { rows.remove(at: r.offset) } else { updates.remove(at: u.offset) }
            case let (r?, nil): rows.remove(at: r.offset)
            case let (nil, u?): updates.remove(at: u.offset)
            default: return
            }
        }
    }

    /// Receipt-queue id -> record id, kept with the queue so a receipt filed after a relaunch still finds its record.
    mutating func link(queueId: String, recordId: String, atMs: Int64) {
        links.removeAll { $0.queueId == queueId }
        links.append(SnapLink(queueId: queueId, recordId: recordId, atMs: atMs))
        while links.count > Self.cap, let i = links.indices.min(by: { links[$0].atMs < links[$1].atMs }) { links.remove(at: i) }
    }
    mutating func takeLink(queueId: String) -> String? {
        guard let i = links.firstIndex(where: { $0.queueId == queueId }) else { return nil }
        return links.remove(at: i).recordId
    }

    /// Updates that waited over a day for a row that never arrived are dropped.
    mutating func prune(now: Date) {
        let cutoff = Int64((now.timeIntervalSince1970 - Self.notFoundGiveUp) * 1000)
        updates.removeAll { $0.retryAt != nil && $0.createdMs < cutoff }
    }

    func nextBatch(now: Date) -> [SnapItem] {
        if let t = retryAfter, now < t { return [] }
        var out: [SnapItem] = rows.prefix(Self.batchSize).map { .row($0) }
        for u in updates where out.count < Self.batchSize && (u.retryAt.map { $0 <= now } ?? true) { out.append(.update(u)) }
        return out
    }

    /// Seconds until something can be sent: nil when the queue is empty, 0 when it can go now.
    func waitSeconds(now: Date) -> TimeInterval? {
        guard count > 0 else { return nil }
        var wait = retryAfter.map { max(0, $0.timeIntervalSince(now)) } ?? 0
        if rows.isEmpty {
            let soonest = updates.map { $0.retryAt.map { max(0, $0.timeIntervalSince(now)) } ?? 0 }.min() ?? 0
            wait = max(wait, soonest)
        }
        return wait
    }

    private mutating func remove(_ item: SnapItem) {
        switch item {
        case .row(let r): rows.removeAll { $0.recordId == r.recordId }
        case .update(let u): updates.removeAll { $0.uid == u.uid }
        }
    }

    /// Apply the server's answers, in the order the batch was sent.
    /// stored|updated|duplicate: done. rejected+not_found (updates): keep, retry later. Any other rejected: drop.
    /// rate_limited or a missing answer: keep, back off.
    mutating func apply(_ results: [SnapResult], to batch: [SnapItem], now: Date) {
        var backOff = false
        for (i, item) in batch.enumerated() {
            guard i < results.count else { backOff = true; continue }
            let res = results[i]
            switch res.status {
            case "stored", "updated", "duplicate": remove(item)
            case "rejected":
                if case .update(let u) = item, res.error == "not_found" {
                    let give = Int64((now.timeIntervalSince1970 - Self.notFoundGiveUp) * 1000)
                    if u.createdMs < give { remove(item) } else if let j = updates.firstIndex(where: { $0.uid == u.uid }) {
                        updates[j].retryAt = now.addingTimeInterval(Self.notFoundRetry)
                    }
                } else { remove(item) }
            default: backOff = true   // rate_limited, anything unknown
            }
        }
        if backOff { failed(now: now) } else { failures = 0; retryAfter = nil }
    }

    /// Offline, signed out, 5xx, 429: keep everything, wait longer each time.
    mutating func failed(now: Date) {
        retryAfter = now.addingTimeInterval(Self.backoff[min(failures, Self.backoff.count - 1)])
        failures += 1
    }

    /// No usable answer (429, 5xx, unreadable body): keep everything and back off. Items the server can never take are
    /// rejected one by one in a good answer, so nothing is dropped here; the cap of 200 bounds the queue.
    mutating func refused(_ batch: [SnapItem], now: Date) { failed(now: now) }

    /// Sign-out: the next person on this phone owns none of this.
    mutating func wipe() {
        rows = []; updates = []; links = []; failures = 0; retryAfter = nil
    }
}
