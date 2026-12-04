//
//  InvoiceSnapLogic.swift
//  MowologyCRM
//
//  Snap an invoice (Penny): the owner photographs an invoice they already have (a supplier's, or one they sent), Penny
//  reads it and PROPOSES services for the list. Nothing is billed and no income is counted: a photographed invoice is
//  reference data only. Pure rules (Foundation only, no UI) so the Mac logic tests can run them: what an answer from the
//  server means for a queued folder, the proposal rows, what the owner kept, and the words. Mirrors the Android
//  InvoiceSnapLogic.kt. The server is POST/GET /api/expenses/invoice-learn (JWT, billing.edit).
//

import Foundation

enum InvoiceSnapLogic {

    static let maxPages = 6
    static let maxBytes = 10 * 1024 * 1024
    /// All pages of one invoice together (the sender holds them in memory to build the upload).
    static let maxTotalBytes = 24 * 1024 * 1024
    /// How often the open screen looks again while a snap is still sending.
    static let refreshSeconds: UInt64 = 4

    static func tooBig(_ sizes: [Int]) -> Bool {
        sizes.contains { $0 <= 0 || $0 > maxBytes } || sizes.reduce(0, +) > maxTotalBytes
    }

    // MARK: - What one answer means

    enum Outcome: Equatable {
        /// The server has the pages: the folder on the phone can go.
        case done
        /// The server has them but could not read them: the owner decides (a retry is not automatic).
        case readFailed
        /// No answer, busy, not ready, or signed out for now: keep the pages and try again.
        case retry
        /// The server refused this one (4xx): kept, the person decides.
        case refused
    }

    /// `code` is the HTTP status (0 = no answer at all); `json` the decoded body, if any.
    static func outcome(code: Int, json: [String: Any]?) -> Outcome {
        let batchStatus = (json?["batch"] as? [String: Any])?["status"] as? String
        // The server answers a failed read as `success:false` plus the batch and a plain error, whatever the status code: a failed read.
        if batchStatus == "failed" { return .readFailed }
        switch code {
        case 200...299:
            return (json?["success"] as? Bool) == true ? .done : .retry   // a 200 without success: a proxy page, not the API
        case 401, 408, 409, 425, 429, 503:
            return .retry                                                  // 503: the server's table is not there yet
        case 400...499:
            return .refused
        default:
            return .retry                                                  // 0 (no answer), 3xx, 5xx
        }
    }

    // MARK: - Proposals

    struct Row: Equatable {
        let id: String
        let name: String
        let price: Double
        let unit: String
        let timesSeen: Int
    }

    struct Batch: Equatable {
        let id: Int
        let status: String          // reading, ready, nothing, failed
        let error: String?
        let rows: [Row]
        let read: String            // "From Green Co · invoice INV-1 · 2026-01-07"
    }

    private static func int(_ v: Any?) -> Int? {
        if let n = v as? NSNumber { return n.intValue }
        if let s = v as? String { return Int(s) }
        return nil
    }

    private static func double(_ v: Any?) -> Double? {
        if let n = v as? NSNumber { return n.doubleValue }
        if let s = v as? String { return Double(s) }
        return nil
    }

    private static func text(_ v: Any?) -> String {
        guard let s = v as? String else { return "" }
        return s.trimmingCharacters(in: .whitespacesAndNewlines)
    }

    static func parseBatch(_ o: [String: Any]?) -> Batch? {
        guard let o, let id = int(o["id"]), id > 0 else { return nil }
        let rows = (o["rows"] as? [[String: Any]] ?? []).compactMap(parseRow)
        let err = text(o["error"])
        return Batch(id: id, status: text(o["status"]), error: err.isEmpty || err == "null" ? nil : err,
                     rows: rows, read: readLine(o["notes"] as? [String: Any]))
    }

    private static func parseRow(_ r: [String: Any]) -> Row? {
        let id = text(r["id"])
        let name = text(r["name"])
        guard !id.isEmpty, !name.isEmpty else { return nil }
        return Row(id: id, name: name, price: double(r["price"]) ?? 0, unit: text(r["unit"]),
                   timesSeen: max(1, int(r["times_seen"]) ?? 1))
    }

    static func parseOpen(_ json: [String: Any]?) -> [Batch] {
        (json?["batches"] as? [[String: Any]] ?? []).compactMap(parseBatch)
    }

    /// One quiet line of what Penny read, never advice: "From Green Co · invoice INV-1 · 2026-01-07".
    static func readLine(_ notes: [String: Any]?) -> String {
        guard let notes else { return "" }
        let business = text((notes["business"] as? [String: Any])?["name"])
        let inv = notes["invoice"] as? [String: Any]
        let number = text(inv?["number"])
        let date = text(inv?["date"])
        return [business.isEmpty ? nil : "From \(business)", number.isEmpty ? nil : "invoice \(number)", date.isEmpty ? nil : date]
            .compactMap { $0 }.joined(separator: " · ")
    }

    // MARK: - What the owner corrects and keeps

    struct Edit: Equatable, Identifiable {
        let id: String
        var name: String
        var price: String
        var unit: String
        var keep: Bool
        /// How many lines Penny saw this service on (the usual price is shown when more than one).
        var timesSeen: Int = 1
        /// The price on the invoice is one client's, not the list price (lawn cuts are priced per client): the service is
        /// saved at the placeholder price and the invoice's price stays here only as a note.
        var variesByClient: Bool = false
        /// The price Penny read, kept as the note when `variesByClient` is on.
        var readPrice: Double = 0
    }

    /// The placeholder price a per-client service carries in the services list (the same $0.02 as "14 Day Lawn Cut Service").
    static let perClientPlaceholder = 0.02

    /// Recurring cuts are priced per client, so the switch starts on for them; the owner decides.
    static func looksPricedPerClient(_ name: String) -> Bool {
        let n = name.lowercased()
        return ["lawn cut", "lawn mow", "mowing", "weekly", "bi-weekly", "biweekly", "14 day", "7 day"].contains { n.contains($0) }
    }

    static func editsFor(_ rows: [Row]) -> [Edit] {
        rows.map {
            Edit(id: $0.id, name: $0.name, price: String(format: "%.2f", $0.price), unit: $0.unit, keep: true, timesSeen: $0.timesSeen,
                 variesByClient: looksPricedPerClient($0.name), readPrice: $0.price)
        }
    }

    static func priceOrNil(_ s: String) -> Double? {
        var t = s.trimmingCharacters(in: .whitespaces)
        if t.hasPrefix("$") { t.removeFirst() }
        t = t.replacingOccurrences(of: ",", with: "")
        guard let v = Double(t), v >= 0, v < 1_000_000 else { return nil }
        return v
    }

    private static func usable(_ e: Edit) -> Bool {
        e.keep && !e.name.trimmingCharacters(in: .whitespaces).isEmpty && (e.variesByClient || priceOrNil(e.price) != nil)
    }

    static func keptCount(_ edits: [Edit]) -> Int { edits.filter(usable).count }

    /// Confirm body: only kept rows with a usable name and price; the owner's corrections ride along.
    static func confirmBody(batchId: Int, edits: [Edit]) -> [String: Any] {
        let keep: [[String: Any]] = edits.filter(usable).map {
            ["id": $0.id, "name": $0.name.trimmingCharacters(in: .whitespaces),
             "price": $0.variesByClient ? perClientPlaceholder : (priceOrNil($0.price) ?? 0), "unit": $0.unit.trimmingCharacters(in: .whitespaces)]
        }
        return ["action": "confirm", "id": batchId, "keep": keep]
    }

    // MARK: - The phone's queue

    /// The phone's own id for one invoice: the server turns a retry with the same key into the same batch.
    static func newKey(ownerId: Int, nowMs: Int64, rand: UInt64) -> String {
        "i\(ownerId)-\(nowMs)-\(String(rand, radix: 36))"
    }

    static func fileExtension(forMime mime: String?) -> String? {
        switch mime?.lowercased() {
        case "image/jpeg", "image/jpg": return "jpg"
        case "image/png": return "png"
        case "application/pdf": return "pdf"
        default: return nil
        }
    }

    static func mimeType(forExtension ext: String) -> String {
        switch ext.lowercased() {
        case "png": return "image/png"
        case "pdf": return "application/pdf"
        default: return "image/jpeg"
        }
    }

    static func pageFileName(index: Int, ext: String) -> String { "p\(index + 1).\(ext)" }

    /// The page number out of "p3.jpg" (sorting folders by name would put p10 before p2).
    static func pageNumber(of fileName: String) -> Int? {
        guard fileName.hasPrefix("p"), let dot = fileName.firstIndex(of: ".") else { return nil }
        return Int(fileName[fileName.index(after: fileName.startIndex)..<dot])
    }

    static let statePending = "pending"
    static let stateFailed = "failed"
    static let stateRefused = "refused"

    /// Server text is shown only when it is plain words: never an HTTP number, a code or a stack of symbols.
    static func isPlain(_ s: String?) -> Bool {
        guard let s = s?.trimmingCharacters(in: .whitespacesAndNewlines), !s.isEmpty, s.count <= 160 else { return false }
        let lower = s.lowercased()
        for bad in ["http", "exception", "sql", "stack", "undefined", "null", "<", "{", "}", "error:", "fatal", "warning", ".php"] where lower.contains(bad) { return false }
        // A plain sentence may name "6 pages" or "10 MB"; a run of three digits is a status code or a trace.
        var run = 0
        for ch in s { run = ch.isNumber ? run + 1 : 0; if run >= 3 { return false } }
        return true
    }

    // MARK: - The words

    static let intro = "Photograph an invoice you already have, from a supplier or one you sent. I'll read it and suggest services for your list."
    static let reviewNote = "Untick any you don't want. Fix a name or price if I misread it. Nothing is billed and nothing counts as income."
    static let tooManyPages = "An invoice can have up to \(maxPages) pages."
    static let tooBigWords = "Too big: 10 MB a page and 24 MB in all. Throw it away and send fewer or smaller pages."
    static let refusedFallback = "This one needs a look. Try again or throw it away."

    static func waitingWords(state: String, detail: String?, online: Bool) -> String {
        switch state {
        case statePending:
            return online ? "Saved on your phone. Sending now." : "Saved on your phone. I'll send it when you're back online."
        case stateFailed:
            if let d = detail, isPlain(d) { return "I couldn't read it. \(d) Try again." }
            return "I couldn't read it. Try again."
        case stateRefused:
            if let d = detail, isPlain(d) { return d }
            return refusedFallback
        default:
            return ""
        }
    }

    static func pageCountWords(_ n: Int) -> String { "\(n) page\(n == 1 ? "" : "s")" }

    static func foundWords(_ b: Batch) -> String {
        if b.status == "nothing" { return "I couldn't find anything to add on this one." }
        let n = b.rows.count
        return "\(n) service\(n == 1 ? "" : "s") found" + (b.read.isEmpty ? "" : ". \(b.read)")
    }

    /// What a per-client service will be saved as, with the invoice's price kept as a note.
    static func perClientWords(_ e: Edit) -> String {
        let note = e.readPrice > 0 ? " (this invoice: " + String(format: "$%.2f", e.readPrice) + ")" : ""
        return "Saved at " + String(format: "$%.2f", perClientPlaceholder) + ": the price is set for each client" + note + "."
    }

    static func seenWords(_ e: Edit) -> String? {
        let parts = [e.timesSeen > 1 ? "on \(e.timesSeen) lines, usual price" : nil,
                     e.unit.trimmingCharacters(in: .whitespaces).isEmpty ? nil : "per \(e.unit.trimmingCharacters(in: .whitespaces))"].compactMap { $0 }
        return parts.isEmpty ? nil : parts.joined(separator: " · ")
    }

    static func confirmedWords(added: Int, already: Int) -> String {
        if added > 0 && already > 0 { return "Added \(added) to your services. \(already) already were." }
        if added > 0 { return "Added \(added) to your services." }
        if already > 0 { return "Those were already in your services." }
        return "Nothing was added."
    }

    // MARK: - Kaname

    /// Kaname's "Penny read an invoice" row (server kind penny:invoice_learn_ready): its button opens this screen, not the web.
    static func isKanameRow(kind: String) -> Bool {
        kind == "invoice_learn_ready" || kind.hasSuffix(":invoice_learn_ready")
    }
}
