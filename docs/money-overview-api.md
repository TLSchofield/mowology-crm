# Money overview — phone endpoint (read-only)

`GET /api/money/overview[?mode=all|sales|owed|invoices|expenses|gst|export]`

- Auth: `Authorization: Bearer <JWT>` (phone) or a signed-in web session.
- Who: owner/manager only, by permission keys — the caller must hold **both** `ledger.view` and `billing.edit` (admin has everything). Crew, and the confined accountant login, get `403 {"success":false,"error":"Not allowed"}`.
- `mode` (default `all`) returns one section only; an unknown value means `all`.
- Nothing is written. No crew names anywhere (clients are the invoice's own client name; "Labour — Crew Wages" is an account name).
- Code: `app/Modules/Money/Services/MoneyOverviewService.php` (logic, tested in `tests/Unit/Money/`), `app/Modules/Money/Api/overview.php` (who may ask), router entry `money` in `public/api/index.php`.
- Preview before deploy: `scripts/money/preview-overview.sh [mode]` (production, read-only, Mowology and samtest).

## Rules the numbers follow
- **Income counted once, on the invoice.** Sales = invoice subtotals before tax by issue date (not draft/cancelled/void), plus Jobber-era invoices already in the journal — the same source as the GST return, so the two agree. Bank deposits are never added.
- **Closed books.** `books_closed_before` is the business's own closed date (`ClosedBooks::before()`); no period starts before it. A period that was cut says `clamped_to_closed_books: true` and its `from` is the cut date. *Money owed* is not a period (what customers owe now), so it is not cut.
- **Expenses** come from the books (the journal's expense accounts, before tax). A business with no ledger yet gets approved receipts instead (`basis` says which).
- **GST** is a report: collected, paid on expenses (after the meals limit, same as the GST return), and the difference. No advice wording.
- **What switches a section on:** a sent invoice (not draft/cancelled/void) for sales/owed/invoices; an approved or posted receipt, or any ledger entry, for expenses. A receipt still *waiting for approval* switches nothing on; the app shows `empty_state.message` ("2 receipts are waiting for your approval. Figures appear here once a receipt is approved or an invoice is sent.") instead of a claim about "invoices or receipts".
- **Only features that are on are returned.** A section whose feature is off is absent from the response and `features.<name>` is `false`; a business with nothing set up gets only `as_of`, `books_closed_before`, `features`.

## Response
```json
{
  "success": true,
  "as_of": "2026-11-28",
  "books_closed_before": "2026-01-01",          // null = nothing closed
  "features": { "sales": true, "owed": true, "invoices": true, "expenses": true, "gst": true, "export": true },
  "receipts_waiting": 2,                        // receipts handed in, not yet approved: in no figure yet
  "empty_state": null,                          // set only when NO figure section is on: { "reason": "receipts_waiting" | "nothing_yet", "receipts_waiting": 2, "message": "…" } — show message as is

  "sales": {
    "this_month":    { "label": "This month",   "from": "2026-11-01", "to": "2026-11-28", "clamped_to_closed_books": false,
                       "sales": 30838.21, "tax_charged": 1541.93, "invoice_count": 52 },
    "year_to_date":  { "label": "Year to date", "from": "2026-01-01", "to": "2026-11-28", "clamped_to_closed_books": false,
                       "sales": 311405.58, "tax_charged": 15570.40, "invoice_count": 748 },
    "basis": "invoices, before tax"
  },

  "owed": {
    "unpaid_total": 31835.07,
    "overdue_total": 5491.89,
    "overdue_count": 23,
    "oldest_overdue": [                           // up to 5, oldest first
      { "invoice_id": 44, "invoice_number": "INV-2026-0038", "client_name": "…", "amount_owing": 399.00,
        "due_date": "2026-05-31", "days_overdue": 181, "can_send_reminder": true }
    ]
  },

  "invoices": { "invoices": [                     // last 10 by issue date, newest first; cancelled/void left out
      { "invoice_id": 546, "invoice_number": "INV-2026-0527", "client_name": "…", "issue_date": "2026-11-20",
        "status": "sent", "total": 1149.75, "amount_owing": 1149.75 }
  ] },

  "expenses": {
    "this_month":   { "label": "This month", "from": "…", "to": "…", "clamped_to_closed_books": false,
                      "total": 18395.65,
                      "categories": [ { "category": "Labour — Crew Wages", "amount": 12320.62 }, … , { "category": "Other", "amount": 206.23 } ] },
    "year_to_date": { …same shape… },
    "basis": "the books, before tax"              // or "approved receipts, before tax"
  },

  "gst": {
    "quarter_to_date": { "period_label": "Q4 2026", "from": "2026-10-01", "to": "2026-11-28",
                         "gst_collected": 2863.35, "gst_paid_on_expenses": 188.32, "net": 2675.03,
                         "net_is_refund": false, "note": "Meals ITC limited to 50%: −$4.35" },
    "year_to_date":    { …same shape… },
    "is_report_only": true
  },

  "export": { "available": true, "path": "/crm/ledger/export.php?report=accountant&period=this_year",
              "format": "xlsx", "needs_web_session": true }
}
```

Notes for the apps
- `expenses.*.categories` is the top 6 by amount, then one `"Other"` row (absent when there are 6 or fewer). `Other` is the sum of the rest, so the rows add up to `total`.
- `can_send_reminder` = the invoice has at least one recipient who may be chased (not an accounts-payable inbox or an automated invoicing system). It does not say the reminder's grace rules would send today. The send action is not part of this endpoint (this one is read-only); use the existing reminder path.
- `export.path` is a web download behind the signed-in **web session** (`ledger.view`), not a JWT endpoint: open it in the in-app web view, where the owner is signed in. `format` is `xlsx`.
- Amounts are plain numbers in dollars, two decimals. Empty categories/oldest_overdue are `[]`.
- Errors: `401` no/bad token, `403` not owner/manager, `405` not GET, `500 {"success":false,"error":"Could not load the Money overview"}`.
