//
//  MoneyModels.swift
//  MowologyCRM
//
//  GET /api/money/overview (docs/money-overview-api.md). Every field is optional on purpose: a section
//  the server leaves out is "off", never zero; a JSON null stays nil (also through the saved copy).
//  Pure Foundation so the logic checks compile it on the Mac.
//

import Foundation

struct MoneyOverview: Codable, Equatable {
    var asOf: String?
    var booksClosedBefore: String?
    var features: [String: Bool]?
    var receiptsWaiting: Int?
    var emptyState: MoneyEmptyState?
    var sales: MoneySales?
    var owed: MoneyOwed?
    var invoices: MoneyInvoices?
    var expenses: MoneyExpenses?
    var gst: MoneyGST?
    var export: MoneyExport?

    enum CodingKeys: String, CodingKey {
        case asOf = "as_of", booksClosedBefore = "books_closed_before", features
        case receiptsWaiting = "receipts_waiting", emptyState = "empty_state"
        case sales, owed, invoices, expenses, gst, export
    }
}

struct MoneyEmptyState: Codable, Equatable {
    var reason: String?
    var receiptsWaiting: Int?
    var message: String?
    enum CodingKeys: String, CodingKey { case reason, receiptsWaiting = "receipts_waiting", message }
}

struct MoneySalesPeriod: Codable, Equatable {
    var label: String?
    var from: String?
    var to: String?
    var clampedToClosedBooks: Bool?
    var sales: Double?
    var taxCharged: Double?
    var invoiceCount: Int?
    enum CodingKeys: String, CodingKey {
        case label, from, to, sales
        case clampedToClosedBooks = "clamped_to_closed_books", taxCharged = "tax_charged", invoiceCount = "invoice_count"
    }
}

struct MoneySales: Codable, Equatable {
    var thisMonth: MoneySalesPeriod?
    var yearToDate: MoneySalesPeriod?
    var basis: String?
    enum CodingKeys: String, CodingKey { case thisMonth = "this_month", yearToDate = "year_to_date", basis }
}

struct MoneyOverdueInvoice: Codable, Equatable, Identifiable {
    var invoiceId: Int?
    var invoiceNumber: String?
    var clientName: String?
    var amountOwing: Double?
    var dueDate: String?
    var daysOverdue: Int?
    var canSendReminder: Bool?
    var id: String { "\(invoiceId ?? 0)-\(invoiceNumber ?? "")" }
    enum CodingKeys: String, CodingKey {
        case invoiceId = "invoice_id", invoiceNumber = "invoice_number", clientName = "client_name"
        case amountOwing = "amount_owing", dueDate = "due_date", daysOverdue = "days_overdue", canSendReminder = "can_send_reminder"
    }
}

struct MoneyOwed: Codable, Equatable {
    var unpaidTotal: Double?
    var overdueTotal: Double?
    var overdueCount: Int?
    var oldestOverdue: [MoneyOverdueInvoice]?
    enum CodingKeys: String, CodingKey {
        case unpaidTotal = "unpaid_total", overdueTotal = "overdue_total", overdueCount = "overdue_count", oldestOverdue = "oldest_overdue"
    }
}

struct MoneyInvoiceLine: Codable, Equatable, Identifiable {
    var invoiceId: Int?
    var invoiceNumber: String?
    var clientName: String?
    var issueDate: String?
    /// The server's own word. Never relabelled on the phone: `amount_owing` is 0 for drafts too.
    var status: String?
    var total: Double?
    var amountOwing: Double?
    var id: String { "\(invoiceId ?? 0)-\(invoiceNumber ?? "")" }
    enum CodingKeys: String, CodingKey {
        case invoiceId = "invoice_id", invoiceNumber = "invoice_number", clientName = "client_name"
        case issueDate = "issue_date", status, total, amountOwing = "amount_owing"
    }
}

struct MoneyInvoices: Codable, Equatable {
    var invoices: [MoneyInvoiceLine]?
}

struct MoneyCategory: Codable, Equatable, Identifiable {
    var category: String?
    var amount: Double?
    var id: String { category ?? "" }
}

struct MoneyExpensePeriod: Codable, Equatable {
    var label: String?
    var from: String?
    var to: String?
    var clampedToClosedBooks: Bool?
    var total: Double?
    var categories: [MoneyCategory]?
    enum CodingKeys: String, CodingKey { case label, from, to, clampedToClosedBooks = "clamped_to_closed_books", total, categories }
}

struct MoneyExpenses: Codable, Equatable {
    var thisMonth: MoneyExpensePeriod?
    var yearToDate: MoneyExpensePeriod?
    var basis: String?
    enum CodingKeys: String, CodingKey { case thisMonth = "this_month", yearToDate = "year_to_date", basis }
}

struct MoneyGSTPeriod: Codable, Equatable {
    var periodLabel: String?
    var from: String?
    var to: String?
    var gstCollected: Double?
    var gstPaidOnExpenses: Double?
    var net: Double?
    var netIsRefund: Bool?
    var note: String?
    enum CodingKeys: String, CodingKey {
        case periodLabel = "period_label", from, to, gstCollected = "gst_collected", gstPaidOnExpenses = "gst_paid_on_expenses"
        case net, netIsRefund = "net_is_refund", note
    }
}

struct MoneyGST: Codable, Equatable {
    var quarterToDate: MoneyGSTPeriod?
    var yearToDate: MoneyGSTPeriod?
    var isReportOnly: Bool?
    enum CodingKeys: String, CodingKey { case quarterToDate = "quarter_to_date", yearToDate = "year_to_date", isReportOnly = "is_report_only" }
}

struct MoneyExport: Codable, Equatable {
    var available: Bool?
    /// Only read for the `period=` it names; the download itself uses the JWT endpoint, never this web path.
    var path: String?
    var format: String?
    var needsWebSession: Bool?
    enum CodingKeys: String, CodingKey { case available, path, format, needsWebSession = "needs_web_session" }
}

/// What is kept on the phone: the last good answer and when the phone got it.
struct MoneySavedCopy: Codable, Equatable {
    var overview: MoneyOverview
    var savedAt: Date
}
