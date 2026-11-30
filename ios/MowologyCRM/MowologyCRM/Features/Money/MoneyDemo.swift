//
//  MoneyDemo.swift — DEBUG only. Synthetic figures for simulator screenshots: `-mwTab money -mwMoneyDemo <kind>`
//  kind: full | empty | waiting | waitingFigures | offline | offlineEmpty | error | loading | draft | noexport
//

#if DEBUG
import Foundation

enum MoneyDemo {
    static func overview(_ kind: String) -> MoneyOverview {
        var json = full
        switch kind {
        case "empty":
            json = #"{"success":true,"as_of":"2026-11-29","books_closed_before":null,"features":{},"receipts_waiting":0,"empty_state":{"reason":"nothing_yet","receipts_waiting":0,"message":"Your numbers show here once a receipt is approved or an invoice is sent."}}"#
        case "waiting":
            json = #"{"success":true,"as_of":"2026-11-29","books_closed_before":null,"features":{},"receipts_waiting":2,"empty_state":{"reason":"receipts_waiting","receipts_waiting":2,"message":"2 receipts are waiting for your approval. Figures appear here once a receipt is approved or an invoice is sent."}}"#
        case "noexport":
            json = full.replacingOccurrences(of: #""export":{"available":true,"path":"/crm/ledger/export.php?report=accountant&period=this_year","format":"xlsx","needs_web_session":true}"#, with: #""export":{"available":false,"path":null,"format":null,"needs_web_session":null}"#)
        default: break
        }
        return (try? JSONDecoder().decode(MoneyOverview.self, from: Data(json.utf8))) ?? MoneyOverview()
    }

    private static let full = #"""
    {"success":true,"as_of":"2026-11-29","books_closed_before":"2026-01-01","features":{"sales":true,"owed":true,"invoices":true,"expenses":true,"gst":true,"export":true},
     "receipts_waiting":2,"empty_state":null,
     "sales":{"this_month":{"label":"This month","from":"2026-11-01","to":"2026-11-29","clamped_to_closed_books":false,"sales":30838.21,"tax_charged":1541.93,"invoice_count":52},
              "year_to_date":{"label":"Year to date","from":"2026-01-01","to":"2026-11-29","clamped_to_closed_books":true,"sales":311405.58,"tax_charged":15570.40,"invoice_count":748},"basis":"invoices, before tax"},
     "owed":{"unpaid_total":31835.07,"overdue_total":5491.89,"overdue_count":23,"oldest_overdue":[
       {"invoice_id":44,"invoice_number":"INV-2026-0038","client_name":"Maple Court Strata","amount_owing":399.00,"due_date":"2026-05-31","days_overdue":181,"can_send_reminder":true},
       {"invoice_id":51,"invoice_number":"INV-2026-0046","client_name":"Dana Whitfield","amount_owing":120.00,"due_date":"2026-06-30","days_overdue":151,"can_send_reminder":true},
       {"invoice_id":77,"invoice_number":"INV-2026-0070","client_name":"Harbour View Apartments","amount_owing":1840.50,"due_date":"2026-08-15","days_overdue":106,"can_send_reminder":false},
       {"invoice_id":90,"invoice_number":"INV-2026-0083","client_name":"R. Okafor","amount_owing":86.25,"due_date":"2026-09-10","days_overdue":80,"can_send_reminder":true},
       {"invoice_id":101,"invoice_number":"INV-2026-0099","client_name":"Pine & Cedar Dental","amount_owing":415.00,"due_date":"2026-10-01","days_overdue":59,"can_send_reminder":true}]},
     "invoices":{"invoices":[
       {"invoice_id":546,"invoice_number":"INV-2026-0527","client_name":"Linda Chen","issue_date":"2026-11-27","status":"draft","total":1149.75,"amount_owing":0},
       {"invoice_id":545,"invoice_number":"INV-2026-0526","client_name":"Maple Court Strata","issue_date":"2026-11-26","status":"sent","total":2300.00,"amount_owing":2300.00},
       {"invoice_id":544,"invoice_number":"INV-2026-0525","client_name":"Dana Whitfield","issue_date":"2026-11-24","status":"paid","total":240.00,"amount_owing":0},
       {"invoice_id":543,"invoice_number":"INV-2026-0524","client_name":"Harbour View Apartments","issue_date":"2026-11-22","status":"partially_paid","total":900.00,"amount_owing":300.00}]},
     "expenses":{"this_month":{"label":"This month","from":"2026-11-01","to":"2026-11-29","clamped_to_closed_books":false,"total":18395.65,"categories":[
       {"category":"Labour — Crew Wages","amount":12320.62},{"category":"Fuel","amount":2210.40},{"category":"Materials","amount":1980.00},{"category":"Equipment","amount":960.25},{"category":"Insurance","amount":718.15},{"category":"Other","amount":206.23}]},
       "year_to_date":null,"basis":"the books, before tax"},
     "gst":{"quarter_to_date":{"period_label":"Q4 2026","from":"2026-10-01","to":"2026-11-29","gst_collected":2863.35,"gst_paid_on_expenses":188.32,"net":2675.03,"net_is_refund":false,"note":"Meals ITC limited to 50%: −$4.35"},"year_to_date":null,"is_report_only":true},
     "export":{"available":true,"path":"/crm/ledger/export.php?report=accountant&period=this_year","format":"xlsx","needs_web_session":true}}
    """#
}
#endif
