//
//  SnapRecorderLogic.swift
//  MowologyCRM
//
//  The snap recorder, numbers layer (Tim, 2026-12-02: shadow mode for everyone, numbers only).
//  Pure logic, Foundation only, checked by `bash ios/LogicTests/run.sh`. SnapRecorder (Core/Offline) holds the file and the send.
//
//  What a record may carry: whole numbers, yes/no, and words from a fixed list. Never a picture, a vendor, an amount,
//  a name or any text the person typed. `SnapRecord.isClean` enforces that, and the queue refuses a record that fails it.
//  The shape is the one proposed to the server builder; the Android recorder uses the same kinds and field names.
//

import Foundation

/// One field of a record: a number, a yes/no, or a word from `SnapVocabulary`.
enum SnapValue: Codable, Equatable {
    case int(Int)
    case bool(Bool)
    case word(String)
    case fields([String: String])   // reader field -> outcome word

    init(from decoder: Decoder) throws {
        let c = try decoder.singleValueContainer()
        if let b = try? c.decode(Bool.self) { self = .bool(b) }
        else if let i = try? c.decode(Int.self) { self = .int(i) }
        else if let s = try? c.decode(String.self) { self = .word(s) }
        else { self = .fields(try c.decode([String: String].self)) }
    }

    func encode(to encoder: Encoder) throws {
        var c = encoder.singleValueContainer()
        switch self {
        case .int(let i): try c.encode(i)
        case .bool(let b): try c.encode(b)
        case .word(let s): try c.encode(s)
        case .fields(let f): try c.encode(f)
        }
    }
}

enum SnapKind: String, Codable { case snap, outcome, reader }

/// Every word a record may contain. Anything else is refused.
enum SnapVocabulary {
    static let shotKinds: Set<String> = ["auto", "shutter"]
    static let outcomes: Set<String> = ["kept", "deleted", "filed"]
    static let hints: Set<String> = ["hold_still", "focusing", "finding_receipt", "move_closer", "move_to_next", "none"]
    static let readerOutcomes: Set<String> = ["read_accepted", "edited", "empty"]
    static let readerFields: Set<String> = ["total", "date", "vendor", "tax", "line_count"]
    static let numberKeys: Set<String> = ["open_to_shot_ms", "sharpness", "blur_retakes", "shot_index", "since_prev_shot_ms"]
    static let boolKeys: Set<String> = ["retake_within_10s", "outline_found", "light_on"]
    static let wordKeys: Set<String> = ["shot_kind", "gate_hint", "outcome", "engine", "version"]
    static let maxNumber = 10_000_000

    /// An engine or version label the server chose ("vision", "haiku-5.5"): short, lower-case, no spaces.
    static func label(_ raw: String?) -> String? {
        guard let raw, !raw.isEmpty else { return nil }
        let s = raw.lowercased()
        let ok = s.count <= 24 && s.range(of: "^[a-z0-9_.-]+$", options: .regularExpression) != nil
        return ok ? s : "other"
    }
}

struct SnapRecord: Codable, Equatable {
    let id: String          // client record id: resend of the same id is success on the server
    let snapId: String      // joins a shot to its outcome and reader records
    let kind: SnapKind
    let occurredAt: String  // ISO 8601 UTC, the time it happened (not the time it was sent)
    let data: [String: SnapValue]
    var attempts: Int = 0   // refused-by-server count; local only, never sent

    enum CodingKeys: String, CodingKey { case id, snapId = "snap_id", kind, occurredAt = "occurred_at", data, attempts }

    /// What goes to the server (no local counters).
    var wire: [String: Any] {
        let enc = JSONEncoder()
        let d = (try? JSONSerialization.jsonObject(with: enc.encode(data))) ?? [:]
        return ["id": id, "snap_id": snapId, "kind": kind.rawValue, "occurred_at": occurredAt, "data": d]
    }

    /// True when every key and value is on the allowed lists and bounded.
    var isClean: Bool {
        guard UUID(uuidString: id) != nil, UUID(uuidString: snapId) != nil else { return false }
        for (key, value) in data {
            switch value {
            case .int(let i):
                guard SnapVocabulary.numberKeys.contains(key), i >= 0, i <= SnapVocabulary.maxNumber else { return false }
            case .bool:
                guard SnapVocabulary.boolKeys.contains(key) else { return false }
            case .word(let w):
                guard SnapVocabulary.wordKeys.contains(key) else { return false }
                switch key {
                case "shot_kind": if !SnapVocabulary.shotKinds.contains(w) { return false }
                case "gate_hint": if !SnapVocabulary.hints.contains(w) { return false }
                case "outcome":   if !SnapVocabulary.outcomes.contains(w) { return false }
                default:          if SnapVocabulary.label(w) != w { return false }   // engine, version
                }
            case .fields(let f):
                guard key == "fields" else { return false }
                for (name, outcome) in f where !SnapVocabulary.readerFields.contains(name) || !SnapVocabulary.readerOutcomes.contains(outcome) { return false }
            }
        }
        return true
    }
}

enum SnapRecordBuilder {
    static func iso(_ date: Date) -> String {
        let f = ISO8601DateFormatter()
        f.formatOptions = [.withInternetDateTime]
        f.timeZone = TimeZone(identifier: "UTC")
        return f.string(from: date)
    }

    static func snap(snapId: String, at: Date, openToShotMs: Int, auto: Bool, retakeWithin10s: Bool, blurRetakes: Int,
                     outlineFound: Bool, lightOn: Bool, sharpness: Int, hint: String, shotIndex: Int, sincePrevShotMs: Int?,
                     id: String = UUID().uuidString) -> SnapRecord {
        var d: [String: SnapValue] = [
            "open_to_shot_ms": .int(clamp(openToShotMs)),
            "shot_kind": .word(auto ? "auto" : "shutter"),
            "retake_within_10s": .bool(retakeWithin10s),
            "blur_retakes": .int(clamp(blurRetakes)),
            "outline_found": .bool(outlineFound),
            "light_on": .bool(lightOn),
            "sharpness": .int(clamp(sharpness)),
            "gate_hint": .word(SnapVocabulary.hints.contains(hint) ? hint : "none"),
            "shot_index": .int(clamp(shotIndex)),
        ]
        if let s = sincePrevShotMs { d["since_prev_shot_ms"] = .int(clamp(s)) }
        return SnapRecord(id: id, snapId: snapId, kind: .snap, occurredAt: iso(at), data: d)
    }

    static func outcome(snapId: String, at: Date, _ outcome: String, id: String = UUID().uuidString) -> SnapRecord {
        SnapRecord(id: id, snapId: snapId, kind: .outcome, occurredAt: iso(at), data: ["outcome": .word(outcome)])
    }

    static func reader(snapId: String, at: Date, engine: String?, version: String?, fields: [String: String],
                       id: String = UUID().uuidString) -> SnapRecord {
        var d: [String: SnapValue] = ["engine": .word(SnapVocabulary.label(engine) ?? "unknown"), "fields": .fields(fields)]
        if let v = SnapVocabulary.label(version) { d["version"] = .word(v) }
        return SnapRecord(id: id, snapId: snapId, kind: .reader, occurredAt: iso(at), data: d)
    }

    private static func clamp(_ n: Int) -> Int { min(max(n, 0), SnapVocabulary.maxNumber) }
}

/// What happened to one field the reader filled in. Only the verdict leaves the phone, never either value.
enum SnapReaderField {
    /// `readHadValue`: the reader gave something. `same`: the saved value equals it.
    static func classify(readHadValue: Bool, same: Bool) -> String {
        guard readHadValue else { return "empty" }
        return same ? "read_accepted" : "edited"
    }

    static func sameMoney(_ a: Double?, _ b: Double?) -> Bool {
        guard let a, let b else { return false }
        return abs(a - b) < 0.005
    }

    static func sameText(_ a: String?, _ b: String?) -> Bool {
        func norm(_ s: String?) -> String {
            (s ?? "").trimmingCharacters(in: .whitespacesAndNewlines).lowercased()
        }
        return norm(a) == norm(b)
    }
}

/// Offline queue: cap 200 (oldest dropped), batches of 50, back-off after a failed send, a record the server keeps refusing is dropped.
struct SnapQueue: Codable, Equatable {
    static let cap = 200
    static let batchSize = 50
    static let maxRefusals = 5
    static let backoff: [TimeInterval] = [30, 120, 600, 1800]

    private(set) var records: [SnapRecord] = []
    private(set) var failures = 0
    private(set) var retryAfter: Date?

    var count: Int { records.count }

    /// False when the record is not clean (never queued).
    @discardableResult
    mutating func add(_ record: SnapRecord) -> Bool {
        guard record.isClean else { return false }
        guard !records.contains(where: { $0.id == record.id }) else { return true }
        records.append(record)
        if records.count > Self.cap { records.removeFirst(records.count - Self.cap) }
        return true
    }

    func nextBatch(now: Date) -> [SnapRecord] {
        if let t = retryAfter, now < t { return [] }
        return Array(records.prefix(Self.batchSize))
    }

    /// The server took them (a resend of a known id is also success).
    mutating func sent(_ ids: [String]) {
        records.removeAll { ids.contains($0.id) }
        failures = 0
        retryAfter = nil
    }

    /// Offline, signed out, 5xx: keep everything, wait longer each time.
    mutating func failed(now: Date) {
        retryAfter = now.addingTimeInterval(Self.backoff[min(failures, Self.backoff.count - 1)])
        failures += 1
    }

    /// The server answered no for this batch: try again later, but give up on a record refused too often.
    mutating func refused(_ ids: [String], now: Date) {
        records = records.compactMap { r in
            guard ids.contains(r.id) else { return r }
            var c = r
            c.attempts += 1
            return c.attempts >= Self.maxRefusals ? nil : c
        }
        failed(now: now)
    }

    /// Sign-out: the next person on this phone owns none of this.
    mutating func wipe() {
        records = []
        failures = 0
        retryAfter = nil
    }
}
