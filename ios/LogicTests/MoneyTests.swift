import Foundation

func check(_ ok: Bool, _ label: String) { if !ok { fatalError("FAIL: \(label)") } }
func eq<T: Equatable>(_ a: T, _ b: T, _ label: String) { if a != b { fatalError("FAIL \(label): expected \(b), got \(a)") } }

let doc = #"""
{"success":true,"as_of":"2026-11-28","books_closed_before":"2026-01-01",
 "features":{"sales":true,"owed":true,"invoices":true,"expenses":true,"gst":true,"export":true},
 "receipts_waiting":2,"empty_state":null,
 "sales":{"this_month":{"label":"This month","from":"2026-11-01","to":"2026-11-28","clamped_to_closed_books":false,"sales":30838.21,"tax_charged":1541.93,"invoice_count":52},
          "year_to_date":{"label":"Year to date","from":"2026-01-01","to":"2026-11-28","clamped_to_closed_books":true,"sales":311405.58,"tax_charged":15570.40,"invoice_count":748},
          "basis":"invoices, before tax"},
 "owed":{"unpaid_total":31835.07,"overdue_total":5491.89,"overdue_count":23,"oldest_overdue":[
   {"invoice_id":1,"invoice_number":"INV-A","client_name":"A","amount_owing":10.5,"due_date":"2026-10-01","days_overdue":10,"can_send_reminder":true},
   {"invoice_id":2,"invoice_number":"INV-B","client_name":"B","amount_owing":399.00,"due_date":"2026-05-31","days_overdue":181,"can_send_reminder":false},
   {"invoice_id":3,"invoice_number":"INV-C","client_name":"C","amount_owing":1,"due_date":"2026-05-31","days_overdue":1,"can_send_reminder":false},
   {"invoice_id":4,"invoice_number":"INV-D","client_name":"D","amount_owing":1,"due_date":"2026-05-31","days_overdue":50,"can_send_reminder":false},
   {"invoice_id":5,"invoice_number":"INV-E","client_name":"E","amount_owing":1,"due_date":"2026-05-31","days_overdue":60,"can_send_reminder":false},
   {"invoice_id":6,"invoice_number":"INV-F","client_name":"F","amount_owing":1,"due_date":"2026-05-31","days_overdue":70,"can_send_reminder":false}]},
 "invoices":{"invoices":[
   {"invoice_id":546,"invoice_number":"INV-2026-0527","client_name":"Z","issue_date":"2026-11-20","status":"draft","total":1149.75,"amount_owing":0},
   {"invoice_id":545,"invoice_number":"INV-2026-0526","client_name":"Y","issue_date":"2026-11-21","status":"partially_paid","total":100,"amount_owing":40}]},
 "expenses":{"this_month":{"label":"This month","from":"2026-11-01","to":"2026-11-28","clamped_to_closed_books":false,"total":18395.65,
   "categories":[{"category":"Labour — Crew Wages","amount":12320.62},{"category":"Other","amount":206.23}]},
   "year_to_date":null,"basis":"the books, before tax"},
 "gst":{"quarter_to_date":{"period_label":"Q4 2026","from":"2026-10-01","to":"2026-11-28","gst_collected":2863.35,"gst_paid_on_expenses":188.32,"net":2675.03,"net_is_refund":false,"note":"Meals ITC limited to 50%: −$4.35"},"year_to_date":null,"is_report_only":true},
 "export":{"available":true,"path":null,"format":"xlsx","needs_web_session":true}}
"""#
let o = try! JSONDecoder().decode(MoneyOverview.self, from: Data(doc.utf8))

// Decoding: nulls stay nil, nothing invented.
check(o.emptyState == nil, "empty_state null")
check(o.export?.path == nil, "export path null stays nil")
eq(o.export?.available, true, "export available")
eq(MoneyLogic.receiptsWaiting(o), 2, "receipts waiting")

// Absent sections are off, never zero.
let bare = try! JSONDecoder().decode(MoneyOverview.self, from: Data(#"{"success":true,"as_of":"2026-11-28","books_closed_before":null,"features":{}}"#.utf8))
for s in MoneyLogic.Section.allCases { check(!MoneyLogic.hasFigures(s, bare), "bare \(s)") }
check(MoneyLogic.nothingYet(bare), "bare is nothing yet")
eq(MoneyLogic.emptyMessage(bare), MoneyLogic.nothingYet, "own words only when the server sent none")
let es = try! JSONDecoder().decode(MoneyOverview.self, from: Data(#"{"receipts_waiting":2,"empty_state":{"reason":"receipts_waiting","receipts_waiting":2,"message":"2 receipts are waiting for your approval. Figures appear here once a receipt is approved or an invoice is sent."}}"#.utf8))
eq(MoneyLogic.emptyMessage(es), "2 receipts are waiting for your approval. Figures appear here once a receipt is approved or an invoice is sent.", "server message as is")
eq(MoneyLogic.emptyAction(es), .reviewReceipts, "waiting -> review receipts")
eq(MoneyLogic.emptyAction(bare), .photographReceipt, "none waiting -> photograph")
eq(MoneyLogic.receiptsWaitingLine(1), "1 receipt is waiting for your approval and is not in these figures yet.", "line 1")
eq(MoneyLogic.receiptsWaitingLine(3), "3 receipts are waiting for your approval and are not in these figures yet.", "line n")

// Figures present.
for s in MoneyLogic.Section.allCases { check(MoneyLogic.hasFigures(s, o), "full \(s)") }
check(!MoneyLogic.nothingYet(o), "full is not empty")
// Export needs the server's yes; a path alone is not enough.
var noExport = o; noExport.export = MoneyExport(available: false, path: "/x", format: nil, needsWebSession: nil)
check(!MoneyLogic.hasFigures(.export, noExport), "export off")

// Overdue: oldest first, five at most.
let od = MoneyLogic.oldestOverdue(o.owed!.oldestOverdue!)
eq(od.count, 5, "five overdue")
eq(od.first?.invoiceNumber, "INV-B", "oldest first")
check(!od.contains { $0.invoiceNumber == "INV-C" }, "the youngest drops")
eq(MoneyLogic.lateLine(od[0]), "INV-B · 181 days late", "late line")
eq(MoneyLogic.lateLine(MoneyOverdueInvoice(invoiceId: 1, invoiceNumber: "X", clientName: nil, amountOwing: 1, dueDate: nil, daysOverdue: 1, canSendReminder: nil)), "X · 1 day late", "1 day")

// Statuses are the server's word. A draft is never "Paid", whatever amount_owing says.
let inv = MoneyLogic.lastInvoices(o.invoices!.invoices!)
eq(inv.first?.invoiceNumber, "INV-2026-0526", "newest first")
eq(MoneyLogic.invoiceSubline(inv[1]), "INV-2026-0527 · Draft", "draft stays draft")
eq(MoneyLogic.invoiceSubline(inv[0]), "INV-2026-0526 · Partially paid", "status tidied only")
check(!MoneyLogic.invoiceSubline(inv[1]).contains("Paid"), "no Paid on a draft")
eq(MoneyLogic.statusText(nil), "", "no status, no label")
let many: [MoneyInvoiceLine] = (0..<14).map { (n: Int) -> MoneyInvoiceLine in
    let day: String = n + 1 < 10 ? "0\(n + 1)" : "\(n + 1)"
    return MoneyInvoiceLine(invoiceId: n, invoiceNumber: "N\(n)", clientName: "c", issueDate: "2026-11-" + day, status: "sent", total: 1, amountOwing: 1)
}
eq(MoneyLogic.lastInvoices(many).count, 10, "ten invoices")
eq(MoneyLogic.lastInvoices(many).first?.invoiceNumber, "N13", "newest of many")

// Money text.
eq(MoneyLogic.money(1234.5), "$1,234.50", "money")
eq(MoneyLogic.money(-4.35), "-$4.35", "negative")
eq(MoneyLogic.money(0), "$0.00", "zero")
eq(MoneyLogic.money(-0.001), "$0.00", "no negative zero")
eq(MoneyLogic.money(311405.58), "$311,405.58", "big")

// Expenses keep the server's order, Other last.
eq(MoneyLogic.categoriesToShow(o.expenses?.thisMonth).map { $0.category ?? "" }, ["Labour — Crew Wages", "Other"], "categories as sent")

// GST: note only when it names a real amount.
eq(MoneyLogic.gstNoteToShow("Meals ITC limited to 50%: −$4.35"), "Meals ITC limited to 50%: −$4.35", "real note")
check(MoneyLogic.gstNoteToShow("Meals ITC limited to 50%: -$0.00") == nil, "zero note hidden")
check(MoneyLogic.gstNoteToShow("") == nil && MoneyLogic.gstNoteToShow(nil) == nil, "empty note")
eq(MoneyLogic.gstDifference(o.gst!.quarterToDate!), 2675.03, "difference from server net")
eq(MoneyLogic.gstDifference(MoneyGSTPeriod(gstCollected: 10, gstPaidOnExpenses: 4)), 6, "difference computed when net missing")
eq(MoneyLogic.gstTitle(o.gst?.quarterToDate), "GST, Q4 2026", "gst title")
eq(MoneyLogic.gstTitle(nil), "GST", "gst title bare")

// Closed books.
eq(MoneyLogic.closedBooksLine(o.sales?.yearToDate), "Counted from Jan 1, when your books closed.", "clamped line")
check(MoneyLogic.closedBooksLine(o.sales?.thisMonth) == nil, "not clamped")

// Screen state.
eq(MoneyLogic.viewState(loading: true, hasData: false, online: true, failed: false), .skeleton, "first load")
eq(MoneyLogic.viewState(loading: false, hasData: false, online: false, failed: false), .offlineEmpty, "offline nothing saved")
eq(MoneyLogic.viewState(loading: false, hasData: false, online: true, failed: true), .error, "error only with nothing to show")
eq(MoneyLogic.viewState(loading: false, hasData: true, online: false, failed: true), .content, "copy wins offline")
eq(MoneyLogic.viewState(loading: true, hasData: true, online: true, failed: false), .content, "copy while loading")

// Status line and "as of".
var cal = Calendar(identifier: .gregorian); let tz = TimeZone(identifier: "America/Vancouver")!; cal.timeZone = tz
let now = cal.date(from: DateComponents(timeZone: tz, year: 2026, month: 11, day: 29, hour: 16, minute: 5))!
let today = cal.date(from: DateComponents(timeZone: tz, year: 2026, month: 11, day: 29, hour: 15, minute: 42))!
let earlier = cal.date(from: DateComponents(timeZone: tz, year: 2026, month: 11, day: 27, hour: 9, minute: 3))!
eq(MoneyLogic.asOf(today, now: now, calendar: cal, timeZone: tz), "3:42 pm", "as of today")
eq(MoneyLogic.asOf(earlier, now: now, calendar: cal, timeZone: tz), "Nov 27, 9:03 am", "as of other day")
eq(MoneyLogic.statusLine(.offline(today), now: now, calendar: cal, timeZone: tz), "No signal. Showing your numbers as of 3:42 pm.", "offline line")
eq(MoneyLogic.statusLine(.refreshFailed(earlier), now: now, calendar: cal, timeZone: tz), "Couldn't refresh. Showing your numbers as of Nov 27, 9:03 am.", "refresh failed line")
eq(MoneyLogic.statusLine(.updating, now: now), "Updating…", "updating")
check(MoneyLogic.statusLine(.none, now: now) == nil, "no status")
eq(MoneyLogic.status(loading: false, hasData: true, online: false, failed: false, savedAt: today), .offline(today), "offline status")
eq(MoneyLogic.status(loading: true, hasData: true, online: true, failed: false, savedAt: today), .updating, "updating status")
eq(MoneyLogic.status(loading: false, hasData: true, online: true, failed: true, savedAt: today), .refreshFailed(today), "failed status")
eq(MoneyLogic.status(loading: false, hasData: false, online: false, failed: false, savedAt: nil), .none, "no copy no status")

// Saved copy: nil stays nil through the disk round trip; the string "null" is never a path.
let copy = MoneySavedCopy(overview: o, savedAt: today)
let enc = JSONEncoder(); enc.dateEncodingStrategy = .iso8601
let dec = JSONDecoder(); dec.dateDecodingStrategy = .iso8601
let back = try! dec.decode(MoneySavedCopy.self, from: try! enc.encode(copy))
check(back.overview == o, "round trip equal")
check(back.overview.export?.path == nil, "path nil after cache")
check(back.overview.emptyState == nil, "empty state nil after cache")
check(back.overview.expenses?.yearToDate == nil, "null period nil after cache")
eq(MoneyExportLogic.defaultPeriod(serverPath: "null"), .lastYear, "string null is not a path")
eq(MoneyExportLogic.defaultPeriod(serverPath: nil), .lastYear, "nil path")

// Who sees the tab, and the cache file name.
check(MoneyLogic.showsMoneyTab(isOwnerOrManager: true, deniedByServer: false), "owner sees Money")
check(!MoneyLogic.showsMoneyTab(isOwnerOrManager: true, deniedByServer: true), "403 hides Money")
check(!MoneyLogic.showsMoneyTab(isOwnerOrManager: false, deniedByServer: false), "crew never")
eq(MoneyLogic.cacheFileName(host: "mowology.ca", userId: 4), "money-mowology.ca-4.json", "file name")
check(MoneyLogic.cacheFileName(host: "mowology.ca", userId: 0) == nil, "no user no file")
check(MoneyLogic.cacheFileName(host: "a.ittai.ca", userId: 4) != MoneyLogic.cacheFileName(host: "b.ittai.ca", userId: 4), "business-specific")
check(!(MoneyLogic.cacheFileName(host: "../x/..", userId: 4) ?? "").contains("/"), "no path tricks")

// Export.
eq(MoneyExportLogic.defaultPeriod(serverPath: "/crm/ledger/export.php?report=accountant&period=this_year"), .thisYear, "default period")
eq(MoneyExportLogic.defaultPeriod(serverPath: "/x?period=bogus"), .lastYear, "unknown period")
eq(MoneyExportLogic.safeName("../../etc/Acme-for-accountant-2026-01-01-2026-11-29.xlsx", period: .thisYear), "Acme-for-accountant-2026-01-01-2026-11-29.xlsx", "safe name")
eq(MoneyExportLogic.safeName(nil, period: .lastMonth), "for-accountant-last_month.xlsx", "default name")
eq(MoneyExportLogic.safeName("a b$c", period: .lastMonth), "a_b_c.xlsx", "odd characters")
eq(MoneyExportLogic.nameFromDisposition(#"attachment; filename="acme-for-accountant-2026-01-01-2026-11-29.xlsx""#), "acme-for-accountant-2026-01-01-2026-11-29.xlsx", "disposition")
check(MoneyExportLogic.nameFromDisposition(nil) == nil, "no disposition")
check(MoneyExportLogic.datesFromName("acme-for-accountant-2026-01-01-2026-11-29.xlsx")?.to == "2026-11-29", "dates")
check(MoneyExportLogic.isSpreadsheet(contentType: MoneyExportLogic.xlsxType + "; charset=binary"), "xlsx type")
check(!MoneyExportLogic.isSpreadsheet(contentType: "application/json"), "json is a refusal")
check(!MoneyExportLogic.tooBig(25 * 1024 * 1024) && MoneyExportLogic.tooBig(25 * 1024 * 1024 + 1), "size cap")
eq(MoneyExportLogic.failure(status: 0), "No signal. Try again when you're back online.", "fail 0")
eq(MoneyExportLogic.failure(status: 403), "Your sign-in can't prepare this file. Ask the owner.", "fail 403")
eq(MoneyExportLogic.failure(status: 500), "Couldn't prepare the file. Nothing was sent. Try again.", "fail 500")
check(!MoneyExportLogic.failure(status: 500).contains("500"), "no raw code")
check(MoneyExportLogic.fraction(read: 5, total: 0) == nil, "unknown length")
eq(MoneyExportLogic.fraction(read: 5, total: 10), 0.5, "half")
eq(MoneyExportLogic.sizeText(41 * 1024), "41 KB", "size")
eq(MoneyExportLogic.savedLine(period: .lastYear, name: "x-for-accountant-2025-01-01-2025-12-31.xlsx", size: 41 * 1024, madeAt: today, now: now, timeZone: tz), "Last year, Jan 1 to Dec 31 · 41 KB · made 3:42 pm", "saved line")
check(!MoneyExportLogic.canPrepare(preparing: false, online: false) && !MoneyExportLogic.canPrepare(preparing: true, online: true) && MoneyExportLogic.canPrepare(preparing: false, online: true), "can prepare")

print("MoneyTests: all passed")
