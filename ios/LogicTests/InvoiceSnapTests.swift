import Foundation

private func expect(_ condition: @autoclosure () -> Bool, _ message: String) {
    guard condition() else { fputs("FAIL: \(message)\n", stderr); exit(1) }
}
private typealias L = InvoiceSnapLogic

// Limits
expect(!L.tooBig([1_000, 2_000]), "small pages fit")
expect(L.tooBig([0]), "empty page too big")
expect(L.tooBig([L.maxBytes + 1]), "one page over 10 MB")
expect(L.tooBig(Array(repeating: 5 * 1024 * 1024, count: 5)), "25 MB in all")

// Outcomes
let ok: [String: Any] = ["success": true, "batch": ["id": 4, "status": "ready"]]
expect(L.outcome(code: 200, json: ok) == .done, "200 success is done")
expect(L.outcome(code: 200, json: ["success": false, "batch": ["id": 4, "status": "failed", "error": "Too blurry."]]) == .readFailed, "failed read, 200")
expect(L.outcome(code: 422, json: ["success": false, "batch": ["id": 4, "status": "failed"]]) == .readFailed, "failed read under a 4xx is a failed read, not a refusal or retry")
expect(L.outcome(code: 500, json: ["success": false, "batch": ["id": 4, "status": "failed"]]) == .readFailed, "failed read under a 5xx")
expect(L.outcome(code: 200, json: nil) == .retry, "200 with no body is a proxy page")
expect(L.outcome(code: 200, json: ["success": false]) == .retry, "200 without success retries")
for c in [401, 408, 409, 425, 429, 503, 0, 502, 500, 302] { expect(L.outcome(code: c, json: nil) == .retry, "\(c) retries") }
for c in [400, 403, 404, 413, 415, 422] { expect(L.outcome(code: c, json: ["success": false]) == .refused, "\(c) is refused") }

// Parsing
let batch = L.parseBatch(["id": 7, "status": "ready", "error": NSNull(),
    "rows": [["id": "a", "name": "Lawn cut", "price": 45.5, "unit": "visit", "times_seen": 3],
             ["id": "b", "name": "", "price": 1], ["name": "No id", "price": 2], ["id": "c", "name": "Mulch", "price": "32.00"]],
    "notes": ["business": ["name": "Green Co"], "invoice": ["number": "INV-1", "date": "2026-01-07"]]])
expect(batch?.rows.count == 2, "rows without id or name are dropped")
expect(batch?.rows.first?.timesSeen == 3, "times seen")
expect(batch?.rows.last?.price == 32.0, "string price parses")
expect(batch?.read == "From Green Co · invoice INV-1 · 2026-01-07", "read line: \(batch?.read ?? "nil")")
expect(batch?.error == nil, "NSNull error is no error")
expect(L.parseBatch(["id": 0]) == nil, "no id, no batch")
expect(L.parseOpen(["batches": [["id": 1, "status": "ready"], ["status": "ready"]]]).count == 1, "open list drops bad ones")
expect(L.readLine(["invoice": ["number": "9"]]) == "invoice 9", "partial read line")
expect(L.readLine(nil) == "", "no notes")

// Edits and confirm
var edits = L.editsFor(batch!.rows)
expect(edits.count == 2 && edits[0].price == "45.50" && edits[0].keep, "edits start kept with two decimals")
edits[0].variesByClient = false   // "Lawn cut" starts as per-client; this check is about a fixed price
edits[1].keep = false
expect(L.keptCount(edits) == 1, "one kept")
edits[0].price = "$1,200.5"
edits[0].name = "  Lawn cut  "
let body = L.confirmBody(batchId: 7, edits: edits)
expect(body["action"] as? String == "confirm" && body["id"] as? Int == 7, "confirm body header")
let keep = body["keep"] as? [[String: Any]] ?? []
expect(keep.count == 1 && keep[0]["name"] as? String == "Lawn cut" && keep[0]["price"] as? Double == 1200.5 && keep[0]["unit"] as? String == "visit", "confirm keeps corrections")
edits[0].price = "abc"
expect(L.keptCount(edits) == 0, "bad price is not kept")
expect(L.priceOrNil("-1") == nil && L.priceOrNil("1000000") == nil && L.priceOrNil("0") == 0, "price bounds")

// Per-client services (Tim, 2026-11-30: lawn-cut prices vary per client)
expect(L.looksPricedPerClient("BI-WEEKLY LAWN CUT") && L.looksPricedPerClient("14 Day Lawn Cut Service") && !L.looksPricedPerClient("Mulch, 3 yards"), "per-client guess")
var pc = L.editsFor([L.Row(id: "r1", name: "BI-WEEKLY LAWN CUT", price: 162.75, unit: "", timesSeen: 1)])
expect(pc[0].variesByClient && pc[0].readPrice == 162.75, "lawn cut starts on per-client")
let pcKeep = L.confirmBody(batchId: 2, edits: pc)["keep"] as? [[String: Any]] ?? []
expect(pcKeep.count == 1 && pcKeep[0]["price"] as? Double == 0.02, "per-client saves at the placeholder, not one client's price")
pc[0].price = "abc"
expect(L.keptCount(pc) == 1, "per-client needs no price")
pc[0].variesByClient = false
expect(L.keptCount(pc) == 0, "fixed price still needs a price")
expect(L.perClientWords(L.editsFor([L.Row(id: "r1", name: "x", price: 162.75, unit: "", timesSeen: 1)])[0]).contains("$0.02") && L.perClientWords(pc[0]).contains("$162.75"), "per-client words")

// Keys, files
expect(L.newKey(ownerId: 5, nowMs: 100, rand: 35) == "i5-100-z", "key shape")
expect(L.fileExtension(forMime: "IMAGE/JPEG") == "jpg" && L.fileExtension(forMime: "application/pdf") == "pdf" && L.fileExtension(forMime: "text/plain") == nil, "extensions")
expect(L.pageNumber(of: "p10.jpg") == 10 && L.pageNumber(of: "state.json") == nil && L.pageNumber(of: "p2.pdf") == 2, "page numbers sort numerically")
expect(L.pageFileName(index: 0, ext: "pdf") == "p1.pdf", "page file name")

// Words: plain, never HTTP numbers or raw server text
expect(L.isPlain("This one looks like a photo of a table. Try a clearer page."), "plain sentence")
expect(!L.isPlain("HTTP 500 Internal Server Error") && !L.isPlain("PDOException: SQLSTATE[42S02]") && !L.isPlain("{\"error\":1}") && !L.isPlain(nil) && !L.isPlain("  "), "raw server text is not plain")
expect(L.waitingWords(state: "pending", detail: nil, online: false).contains("when you're back online"), "offline words")
expect(L.waitingWords(state: "pending", detail: nil, online: true) == "Saved on your phone. Sending now.", "online words")
expect(L.waitingWords(state: "failed", detail: "HTTP 500", online: true) == "I couldn't read it. Try again.", "raw failure text hidden")
expect(L.waitingWords(state: "failed", detail: "It was too dark.", online: true) == "I couldn't read it. It was too dark. Try again.", "plain failure text kept")
expect(L.waitingWords(state: "refused", detail: "404 Not Found", online: true) == L.refusedFallback, "raw refusal hidden")
expect(L.confirmedWords(added: 2, already: 1) == "Added 2 to your services. 1 already were." && L.confirmedWords(added: 0, already: 0) == "Nothing was added.", "confirm words")
expect(L.pageCountWords(1) == "1 page" && L.pageCountWords(3) == "3 pages", "page count words")
expect(L.seenWords(edits[0]) == "on 3 lines, usual price · per visit" && L.seenWords(L.Edit(id: "x", name: "n", price: "1", unit: "", keep: true, timesSeen: 3)) == "on 3 lines, usual price", "seen words")
expect(!L.reviewNote.lowercased().contains("should"), "no advice words")

// Kaname
expect(L.isKanameRow(kind: "penny:invoice_learn_ready") && L.isKanameRow(kind: "invoice_learn_ready") && !L.isKanameRow(kind: "penny:other"), "kaname kind")

print("InvoiceSnapLogic checks passed")
