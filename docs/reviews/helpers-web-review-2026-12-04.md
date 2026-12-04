# Your helpers (web CRM): Laws of UX review and toggle walk, 2026-12-04
Page: `public/crm/helpers_appstack.php` (owner only; sidebar "Your helpers" under Users & Roles; `nav-items.php` and the classic sidebar). Checked on the LOCAL site (own port 8793, real MySQL 8, seeded fake business), signed in as the local admin. Production: nothing deployed yet.

## Laws of UX (one finding per element, law named)
| Element | Law | Result |
|---|---|---|
| Six toggles, plain words, label plus one-line hint | Miller / Chunking, Tesler | OK: six rows instead of 38 permission keys; the system carries the complexity (a toggle that needs another switches it on) |
| Defaults on (Schedule, Clients, Receipts) | Hick, Pareto | OK: a first invite is two fields and one button |
| Whole row is the click target (min 56 px), switch 48x28 | Fitts | Fixed in this round: the old switch was 32x18 |
| One filled primary on the right, "Remove" outline on the left | Hick, Jakob, button-order rule | OK; Remove asks first (browser confirm; the server does not require the confirmation: a deliberate owner POST with the CSRF token is the owner's own act) |
| Full seats: a sentence instead of a disabled form | Error prevention, signifier | OK ("All 3 places are in use. Remove someone to add another.") |
| Empty state: what a helper is for | Peak-end, Zeigarnik | OK |
| "Invited, not signed in yet" chip (dashed border, words) | Not colour-only | OK |
| After sending: the link to share yourself, shown once | Postel, Goal-gradient | OK; Post-Redirect-Get so a refresh or double click cannot invite twice (Codex finding, fixed) |
| Receipts approve toggle needs Receipts | Error prevention | OK (JS keeps them consistent and the server adds the dependency too) |

## Codex findings (page, service, migration)
Fixed: replayable POST (now post-redirect-get plus buttons disabled on submit); owner not just any admin; GET owner-only; seat race; subject-line injection; role-name collision. Not changed: the client-side Remove confirmation is a UX guard, not a security boundary.

## Real bug found only on MySQL (tests run on SQLite)
`users.role` is an ENUM on MySQL; saving 'helper' failed ("Data truncated"). Fixed with migration `1475_helper_role.sql` (same pattern as 1355 for the accountant; keeps every value and the default; safe to run twice, tested twice locally) and a clear message if a business has not had it yet. Also: the claim records the owner in `ops_settings`, not `business_settings`; the check was reading the wrong table.

## Toggle walk (tools/helper-toggle-walk.sh, local only)
Each toggle alone: invite through the page, sign in as that helper, open five pages that belong to the toggles and three owner pages.
| Toggle | Must open | Also opened | Refused (403) |
|---|---|---|---|
| Schedule and visits | jobs/index | nothing else | clients, invoices, expenses, accounting reports, users, settings, helpers |
| Clients and properties | clients | nothing else | all others |
| Quotes, invoices and payments | invoices | clients (dependency) | all others |
| Receipts: take photos and enter | expenses | nothing else | all others |
| Books and reports | accounting/reports | nothing else | all others |
No toggle opened Users & Roles, Settings or Your helpers. `receipts_approve` has no web page of its own (app/API only).

## Findings to decide (Tim)
1. **"Receipts" is wider on the web than its name.** `expenses.view/edit` also gate the accounting overview, profitability, transactions, chart of accounts, bank import and the freedom dashboard (see `php tools/helper-reach.php`). A helper with only "Receipts" can open `accounting_appstack.php`-family money pages. Tim's intent (an assistant sees no books) needs either new permission keys for receipts-only, or those pages to require `ledger.view`. Not done: it changes access for existing roles.
2. **"Quotes, invoices and payments" also opens invoice/quote reports and exports** (`billing.view`), and quotes and invoices share keys (no split).
3. Toggle names say what the owner thinks; the keys behind them are coarser. `php tools/helper-reach.php` lists exactly which pages each toggle opens.
