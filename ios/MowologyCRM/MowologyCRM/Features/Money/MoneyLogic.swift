//
//  MoneyLogic.swift
//  MowologyCRM
//
//  The Money tab's rules, with no UI: what is drawn, in what order, with which words.
//  Numbers only, never advice. A status is the server's word, never worked out here.
//  Pure Foundation so ios/LogicTests compiles it on the Mac.
//

import Foundation

/// Capture groups of the first match (or group 1 of every match when `all`).
private func captures(_ pattern: String, in text: String, all: Bool) -> [String] {
    guard let re = try? NSRegularExpression(pattern: pattern) else { return [] }
    let range = NSRange(text.startIndex..., in: text)
    let ms = all ? re.matches(in: text, range: range) : (re.firstMatch(in: text, range: range).map { [$0] } ?? [])
    var out: [String] = []
    for m in ms {
        for i in 1..<max(m.numberOfRanges, 1) {
            if let r = Range(m.range(at: i), in: text) { out.append(String(text[r])) }
            if all { break }
        }
    }
    return out
}

enum MoneyLogic {
    static let overdueLimit = 5
    static let invoiceLimit = 10

    // MARK: Words

    static let title = "Money"
    static let nothingYet = "Your numbers show here once a receipt is approved or an invoice is sent."
    static let errorLine = "Couldn't load your numbers."
    static let offlineEmpty = "No signal, and nothing is saved yet. Your numbers appear here once you're back online."
    static let updating = "Updating…"
    static let gstFootnote = "A report of your records."

    // MARK: Who sees the tab

    /// The bar: owners and managers get Money in Search's slot; a person the server refused (403) keeps Search.
    /// Crew never see Money.
    static func showsMoneyTab(isOwnerOrManager: Bool, deniedByServer: Bool) -> Bool {
        isOwnerOrManager && !deniedByServer
    }

    // MARK: Money text

    /// `$1,234.56`, `-$4.35`. Always two decimals, US grouping (the app's amounts are dollars).
    static func money(_ amount: Double) -> String {
        let f = NumberFormatter()
        f.locale = Locale(identifier: "en_US_POSIX")
        f.numberStyle = .decimal
        f.minimumFractionDigits = 2
        f.maximumFractionDigits = 2
        f.usesGroupingSeparator = true
        f.groupingSeparator = ","
        f.groupingSize = 3
        let body = f.string(from: NSNumber(value: abs(amount))) ?? String(format: "%.2f", abs(amount))
        let rounded = (amount * 100).rounded() / 100
        return (rounded < 0 ? "-$" : "$") + body
    }

    // MARK: Sections

    /// Which blocks exist: absent from the server's answer means the business has that feature off.
    static func hasFigures(_ section: Section, _ o: MoneyOverview) -> Bool {
        switch section {
        case .sales:
            guard let s = o.sales else { return false }
            return (s.thisMonth?.sales ?? 0) != 0 || (s.yearToDate?.sales ?? 0) != 0
        case .owed:
            guard let w = o.owed else { return false }
            return (w.unpaidTotal ?? 0) != 0 || (w.overdueTotal ?? 0) != 0 || !(w.oldestOverdue ?? []).isEmpty
        case .invoices:
            return !(o.invoices?.invoices ?? []).isEmpty
        case .expenses:
            return (o.expenses?.thisMonth?.categories ?? []).contains { ($0.amount ?? 0) != 0 }
                || (o.expenses?.thisMonth?.total ?? 0) != 0
        case .gst:
            guard let g = o.gst?.quarterToDate else { return false }
            return (g.gstCollected ?? 0) != 0 || (g.gstPaidOnExpenses ?? 0) != 0
        case .export:
            return exportAvailable(o)
        }
    }

    enum Section: CaseIterable { case sales, owed, invoices, expenses, gst, export }

    /// The export card needs the server to say it is available. A JSON null or an empty path is not a path.
    static func exportAvailable(_ o: MoneyOverview) -> Bool {
        o.export?.available == true
    }

    /// Nothing but (perhaps) the export has figures yet.
    static func nothingYet(_ o: MoneyOverview) -> Bool {
        ![Section.sales, .owed, .invoices, .expenses, .gst].contains { hasFigures($0, o) }
    }

    /// The server's words as is; ours only when it sent none.
    static func emptyMessage(_ o: MoneyOverview) -> String {
        let m = o.emptyState?.message?.trimmingCharacters(in: .whitespacesAndNewlines) ?? ""
        return m.isEmpty ? nothingYet : m
    }

    static func receiptsWaiting(_ o: MoneyOverview) -> Int { max(0, o.receiptsWaiting ?? o.emptyState?.receiptsWaiting ?? 0) }

    /// "2 receipts are waiting for your approval and are not in these figures yet."
    static func receiptsWaitingLine(_ n: Int) -> String {
        n == 1 ? "1 receipt is waiting for your approval and is not in these figures yet."
               : "\(n) receipts are waiting for your approval and are not in these figures yet."
    }

    /// The one next step when nothing is on screen yet.
    enum EmptyAction: Equatable { case reviewReceipts, photographReceipt }
    static func emptyAction(_ o: MoneyOverview) -> EmptyAction { receiptsWaiting(o) > 0 ? .reviewReceipts : .photographReceipt }

    // MARK: Overdue and invoices

    /// Oldest first, five at most.
    static func oldestOverdue(_ rows: [MoneyOverdueInvoice]) -> [MoneyOverdueInvoice] {
        Array(rows.sorted { ($0.daysOverdue ?? 0) > ($1.daysOverdue ?? 0) }.prefix(overdueLimit))
    }

    /// Newest first, ten at most (ties keep the server's order).
    static func lastInvoices(_ rows: [MoneyInvoiceLine]) -> [MoneyInvoiceLine] {
        let indexed = rows.enumerated().sorted {
            let a = $0.element.issueDate ?? "", b = $1.element.issueDate ?? ""
            return a != b ? a > b : $0.offset < $1.offset
        }
        return Array(indexed.prefix(invoiceLimit).map { $0.element })
    }

    static func lateLine(_ r: MoneyOverdueInvoice) -> String {
        let n = r.daysOverdue ?? 0
        let late = n == 1 ? "1 day late" : "\(n) days late"
        return [r.invoiceNumber, n > 0 ? late : nil].compactMap { $0 }.filter { !$0.isEmpty }.joined(separator: " · ")
    }

    /// The server's status, as it sent it: only the case and underscores are tidied. Never "Paid" from an amount.
    static func statusText(_ raw: String?) -> String {
        let s = (raw ?? "").replacingOccurrences(of: "_", with: " ").trimmingCharacters(in: .whitespacesAndNewlines)
        guard let first = s.first else { return "" }
        return first.uppercased() + s.dropFirst()
    }

    static func invoiceSubline(_ r: MoneyInvoiceLine) -> String {
        [r.invoiceNumber, statusText(r.status)].compactMap { $0 }.filter { !$0.isEmpty }.joined(separator: " · ")
    }

    static func clientName(_ raw: String?) -> String {
        let s = (raw ?? "").trimmingCharacters(in: .whitespacesAndNewlines)
        return s.isEmpty ? "Client" : s
    }

    // MARK: Expenses, GST

    /// The server sends the top six, then "Other" last, in order. Kept as sent: sorting would put Other above named rows.
    static func categoriesToShow(_ p: MoneyExpensePeriod?) -> [MoneyCategory] {
        (p?.categories ?? []).filter { !($0.category ?? "").isEmpty }
    }

    /// The note ("Meals ITC limited to 50%: -$4.35") only when it names a real amount, never "-$0.00".
    static func gstNoteToShow(_ note: String?) -> String? {
        let n = (note ?? "").trimmingCharacters(in: .whitespacesAndNewlines)
        guard !n.isEmpty else { return nil }
        let tail = n.split(separator: ":", omittingEmptySubsequences: false).last.map(String.init) ?? n
        let amounts = captures(#"\$\s*([0-9][0-9,]*(?:\.[0-9]+)?)"#, in: tail, all: true).compactMap { Double($0.replacingOccurrences(of: ",", with: "")) }
        if !amounts.isEmpty && amounts.allSatisfy({ $0 == 0 }) { return nil }
        return n
    }

    static func gstDifference(_ g: MoneyGSTPeriod) -> Double {
        g.net ?? ((g.gstCollected ?? 0) - (g.gstPaidOnExpenses ?? 0))
    }

    static func gstTitle(_ g: MoneyGSTPeriod?) -> String {
        let l = (g?.periodLabel ?? "").trimmingCharacters(in: .whitespacesAndNewlines)
        return l.isEmpty ? "GST" : "GST, \(l)"
    }

    /// "Counted from Nov 1, when your books closed." Only when the server cut the period.
    static func closedBooksLine(_ p: MoneySalesPeriod?, calendar: Calendar = .init(identifier: .gregorian)) -> String? {
        guard p?.clampedToClosedBooks == true, let from = p?.from, let d = parseDay(from) else { return nil }
        return "Counted from \(shortDate(d)), when your books closed."
    }

    // MARK: Screen state

    enum ViewState: Equatable { case skeleton, content, offlineEmpty, error }

    /// A skeleton only for the first load, the saved copy whenever there is one, an error only when there is nothing to show.
    static func viewState(loading: Bool, hasData: Bool, online: Bool, failed: Bool) -> ViewState {
        if hasData { return .content }
        if !online { return .offlineEmpty }
        if failed { return .error }
        return .skeleton
    }

    enum Status: Equatable { case none, updating, offline(Date), refreshFailed(Date) }

    static func status(loading: Bool, hasData: Bool, online: Bool, failed: Bool, savedAt: Date?) -> Status {
        guard hasData, let savedAt else { return .none }
        if !online { return .offline(savedAt) }
        if failed && !loading { return .refreshFailed(savedAt) }
        if loading { return .updating }
        return .none
    }

    static func statusLine(_ s: Status, now: Date, calendar: Calendar = .current, timeZone: TimeZone = .current) -> String? {
        switch s {
        case .none: return nil
        case .updating: return updating
        case .offline(let at): return "No signal. Showing your numbers as of \(asOf(at, now: now, calendar: calendar, timeZone: timeZone))."
        case .refreshFailed(let at): return "Couldn't refresh. Showing your numbers as of \(asOf(at, now: now, calendar: calendar, timeZone: timeZone))."
        }
    }

    /// "3:42 pm" (today) or "Nov 27, 3:42 pm".
    static func asOf(_ at: Date, now: Date, calendar: Calendar = .current, timeZone: TimeZone = .current) -> String {
        var cal = calendar; cal.timeZone = timeZone
        let time = DateFormatter(); time.locale = Locale(identifier: "en_US_POSIX"); time.timeZone = timeZone
        time.dateFormat = "h:mm a"
        let t = time.string(from: at).lowercased()
        if cal.isDate(at, inSameDayAs: now) { return t }
        let day = DateFormatter(); day.locale = Locale(identifier: "en_US_POSIX"); day.timeZone = timeZone
        day.dateFormat = "MMM d"
        return "\(day.string(from: at)), \(t)"
    }

    // MARK: Dates

    static func parseDay(_ iso: String) -> Date? {
        let f = DateFormatter(); f.locale = Locale(identifier: "en_US_POSIX"); f.timeZone = TimeZone(identifier: "UTC")
        f.dateFormat = "yyyy-MM-dd"
        return f.date(from: iso)
    }

    static func shortDate(_ d: Date) -> String {
        let f = DateFormatter(); f.locale = Locale(identifier: "en_US_POSIX"); f.timeZone = TimeZone(identifier: "UTC")
        f.dateFormat = "MMM d"
        return f.string(from: d)
    }

    static func shortDate(iso: String) -> String { parseDay(iso).map(shortDate) ?? iso }

    // MARK: Saved copy

    /// A saved copy belongs to one person on one business; anything else is not read.
    static func cacheFileName(host: String, userId: Int) -> String? {
        guard userId > 0 else { return nil }
        let safeHost = host.lowercased().filter { $0.isLetter || $0.isNumber || $0 == "." || $0 == "-" }
        guard !safeHost.isEmpty else { return nil }
        return "money-\(safeHost)-\(userId).json"
    }
}

// MARK: - Accountant export

enum MoneyExportPeriod: String, CaseIterable, Identifiable {
    case thisYear = "this_year", lastYear = "last_year", thisMonth = "this_month", lastMonth = "last_month"
    var id: String { rawValue }
    var label: String {
        switch self {
        case .thisYear: return "This year so far"
        case .lastYear: return "Last year"
        case .thisMonth: return "This month"
        case .lastMonth: return "Last month"
        }
    }
}

enum MoneyExportLogic {
    static let section = "For your accountant"
    static let button = "Prepare spreadsheet"
    static let note = "One spreadsheet of your records for that period. Needs signal."
    static let offlineNote = "Needs signal to prepare a new one."
    static let preparing = "Preparing your spreadsheet…"
    static let done = "Ready to share."
    static let maxBytes: Int64 = 25 * 1024 * 1024
    static let xlsxType = "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet"

    /// The period named in the server's `export.path` (`…&period=this_year`); the server's own default (last year) when absent or unknown.
    static func defaultPeriod(serverPath: String?) -> MoneyExportPeriod {
        guard let path = serverPath, let q = path.split(separator: "?", maxSplits: 1).dropFirst().first else { return .lastYear }
        for pair in q.split(separator: "&") {
            let kv = pair.split(separator: "=", maxSplits: 1).map(String.init)
            if kv.count == 2, kv[0] == "period", let p = MoneyExportPeriod(rawValue: kv[1]) { return p }
        }
        return .lastYear
    }

    /// A name safe for the cache folder and the share sheet.
    static func safeName(_ raw: String?, period: MoneyExportPeriod) -> String {
        let last = (raw ?? "").split(separator: "/").last.map(String.init) ?? ""
        var base = String(last.map { ($0.isASCII && ($0.isLetter || $0.isNumber || $0 == "." || $0 == "_" || $0 == "-")) ? $0 : "_" })
        base = base.trimmingCharacters(in: CharacterSet(charactersIn: "_."))
        if base.isEmpty { base = "for-accountant-\(period.rawValue)" }
        return base.lowercased().hasSuffix(".xlsx") ? base : base + ".xlsx"
    }

    /// `filename="x.xlsx"` out of a Content-Disposition header.
    static func nameFromDisposition(_ header: String?) -> String? {
        guard let header, let v = captures(#"(?i)filename\*?=(?:UTF-8'')?"?([^";]+)"?"#, in: header, all: false).first else { return nil }
        return v.trimmingCharacters(in: .whitespaces)
    }

    /// The `<from>-<to>` dates the server puts at the end of the file name.
    static func datesFromName(_ name: String) -> (from: String, to: String)? {
        let g = captures(#"(\d{4}-\d{2}-\d{2})-(\d{4}-\d{2}-\d{2})(?:\.xlsx)?$"#, in: name, all: false)
        return g.count == 2 ? (g[0], g[1]) : nil
    }

    static func isSpreadsheet(contentType: String?) -> Bool {
        (contentType ?? "").split(separator: ";").first.map { $0.trimmingCharacters(in: .whitespaces).lowercased() } == xlsxType
    }

    static func tooBig(_ bytes: Int64) -> Bool { bytes > maxBytes }

    /// 0 = no answer at all. Plain words, one next step, never a code.
    static func failure(status: Int) -> String {
        switch status {
        case 0: return "No signal. Try again when you're back online."
        case 401: return "Please sign in again, then try again."
        case 403: return "Your sign-in can't prepare this file. Ask the owner."
        case -413: return "This period is too big to prepare on the phone. Try a shorter period."
        default: return "Couldn't prepare the file. Nothing was sent. Try again."
        }
    }
    static let tooBigStatus = -413

    static func fraction(read: Int64, total: Int64) -> Double? {
        total <= 0 ? nil : min(1, max(0, Double(read) / Double(total)))
    }

    static func sizeText(_ bytes: Int64) -> String {
        if bytes < 1024 { return "\(bytes) B" }
        if bytes < 1024 * 1024 { return "\((bytes + 512) / 1024) KB" }
        return String(format: "%.1f MB", Double(bytes) / 1_048_576)
    }

    /// "Last year, Jan 1 to Dec 31 · 41 KB · made Nov 29, 3:42 pm".
    static func savedLine(period: MoneyExportPeriod?, name: String, size: Int64, madeAt: Date, now: Date = Date(), timeZone: TimeZone = .current) -> String {
        var head: [String] = []
        if let period { head.append(period.label) }
        if let d = datesFromName(name) { head.append("\(MoneyLogic.shortDate(iso: d.from)) to \(MoneyLogic.shortDate(iso: d.to))") }
        var parts: [String] = []
        if !head.isEmpty { parts.append(head.joined(separator: ", ")) }
        parts.append(sizeText(size))
        parts.append("made \(MoneyLogic.asOf(madeAt, now: now, timeZone: timeZone))")
        return parts.joined(separator: " · ")
    }

    static func canPrepare(preparing: Bool, online: Bool) -> Bool { online && !preparing }
}
