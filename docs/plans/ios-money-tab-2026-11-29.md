# iPhone Money tab — plan (2026-11-29)

Branch `ios-money-tab` (from `origin/feature/language`). Server is done and live: `GET /api/money/overview` (`docs/money-overview-api.md`), and `GET /api/ledger/accountant-export?period=` (a JWT download, `ledger.view`). No server change needed.
Android reference (read-only): `MoneyScreen.kt`, `MoneyLogic.kt`, `MoneyModels.kt`, `ExportLogic.kt`, `MoneyExportCard.kt`.

Standing rules this plan keeps: Laws of UX on each screen; copy through the copywriting skill's Chief check; Schedule/Receipts is the look reference (build on it, not copy); Ittai v1.2, brand indigo; **no card payments**, no pay link; **no advice** (numbers only); income counted once, on the invoice (we show the server's numbers, never add bank deposits or re-derive); offline stated; no crew names (the server sends none; we add none); no trade-specific wording.

## 1. Navigation

Today's owner bar: Schedule · Search · Kaname · Receipts · Add. Crew bar: Schedule · Search · Receipts · Account · Add.

**Recommendation: owners/managers get Schedule · Money · Kaname · Receipts · Add.** Money takes Search's slot (second from the left). Search moves into a box at the top of Kaname's screen ("Search or ask…") that opens the same search screen full-screen.

| Law | Why this option |
|---|---|
| Hick | The bar stays at five choices. Adding a sixth (or putting Money in a menu) makes every tap choose among more. |
| Fitts | Money is a bar slot under the thumb, not a card three screens deep. Search becomes a full-width box (a bigger target than a 24 pt icon) at the top of the chief-of-staff screen. |
| Jakob | The same bar as Android's owner build, so an owner on both platforms finds Money in the same place. Search-as-a-box-on-the-home-screen is the pattern phones already teach. |

Alternatives rejected: a sixth tab (Hick; the meniscus bar is laid out for five); Money inside Kaname only (hides the owner's second most-asked question, "how are we doing?", behind a tap; the platforms would differ).

**Owner search** (`Features/Search/OwnerSearchViews.swift`, `SearchView`) is not rewritten. `SearchView` gets an optional `onClose`; Kaname's box presents it with `.fullScreenCover` and a Close button (it owns a NavigationStack, so it must not be pushed inside Kaname's). Everything inside it (answers, Ask Kaname, groups, scopes, nearby, recents) is unchanged. The `.search` bar tab remains for crew and for owners who are not allowed Money (below).

**Non-owners**: no Money tab, never a 403 screen. Crew bar unchanged. A manager whose role lacks the two permission keys (`ledger.view` + `billing.edit`) sees the tab only until the first answer: a 403 is remembered per user and business (`MoneyAccess`), the bar returns Search to that slot, and nothing is drawn about it. The overview is requested once at launch for owners/managers (same as the ready brief) so the swap happens before they open it.

## 2. Content (parity with Android, and what we fix)

Screen order, top to bottom, every block drawn only when the server sent it **and** it has figures (a new business sees no card of zeros):

1. Status line (only when needed): offline / refresh failed / "Updating…" — see §4.
2. Receipts waiting (new, quiet): when `receipts_waiting` > 0 and figures exist: "2 receipts are waiting for your approval and are not in these figures yet." tappable → Receipts tab (Zeigarnik; one tap to the open loop). Android only showed this inside the empty state.
3. **Sales** — This month (strong), Year to date; basis line from the server (`basis`: "invoices, before tax"). If `clamped_to_closed_books`, a meta line "Counted from <date>, when your books closed." (Android ignored it.)
4. **Money owed** — Owed to you (strong), Overdue; then the oldest overdue (server sends 5, oldest first; we still sort by `days_overdue` and cap at 5): client, `INV-… · 181 days late`, amount owing. No Remind button in v1 (the endpoint is read-only; the existing reminder path is not wired to the iPhone Money tab — declined, backlog).
5. **Last invoices** — newest 10 (cap 10): client, `INV-… · <server status>`, total.
6. **Expenses by category, this month** — server's top 6 + Other, biggest first; "Other" stays last (it can exceed a named row but is the remainder; sorted by amount would put it above named rows, so keep server order: it is already amount-descending with Other last). Title says "this month" (Android's title did not say which period; clarity fix).
7. **GST, <period label>** — GST collected, GST paid on expenses, Difference (strong; label "Difference" never "owe"), the server's `note` only when it names a real amount (never "−$0.00"), and "A report of your records." `is_report_only` is respected. No advice wording.
8. **For your accountant** — present only when `export.available` (§3).
9. Empty state (when `empty_state` is set and no figure section is on): the server's `message` **as is**, plus one next step: "Review receipts" if `receipts_waiting` > 0, else "Photograph a receipt".

**Not copied from Android (bugs):**
- *Draft invoices shown as "Paid".* The iPhone never relabels a status. The last-invoices row shows the server's `status` string verbatim (capitalised, underscores to spaces), and never derives anything from `amount_owing` (it is 0 for drafts too). A test feeds `draft`, `sent`, `paid` and asserts the label is the server's.
- *Cached export path.* `export.path` and every nullable field decode as `String?`/`Double?`. The cache is `Codable`, nil is omitted/encoded as nil and decodes back to nil; the string "null" or "" is never accepted as a path. A test round-trips a snapshot with `path: null` and `export: null`.
- Also: figures decode as optional with 0 default only for display; a missing section is "off", never zero.

## 3. Accountant export

The iPhone has **no** existing export for the Penny card (checked: no `xlsx`, `UIActivityViewController` or `ShareLink` in the app besides unrelated text). So: native download + share sheet, never a browser. The web path in `export.path` (`needs_web_session`) is **not** used; the JWT endpoint `GET /api/ledger/accountant-export?period=this_year|last_year|this_month|last_month` is.

- Card "For your accountant": choose a period (this year so far / last year / this month / last month; default read from `export.path`'s `period=`, else the server's default, last year), "Prepare spreadsheet".
- States: choose → preparing (progress when the server gives a length, else indeterminate; Cancel) → done ("Ready to share." + file line + Share again + Prepare another) / failed (plain sentence, one next step, nothing raw).
- Download streams to `Caches/mw-money-export/<host>-<user>/`, one file kept (the newest), name sanitised, 25 MB cap, content type must be the xlsx type (a JSON body is a refusal: 401 → "Please sign in again.", 403 → "Your sign-in can't prepare this file. Ask the owner.", else "Couldn't prepare the file. Nothing was sent. Try again."). After success the system share sheet opens at once (Save to Files, Mail… are the person's pick). Copy is generic: "For my accountant" subject, no trade words.
- Offline: the button is disabled with "Needs signal to prepare a new one." The last file (if any) can still be shared again.
- Sign-out and business switch delete the export folder with the cache.

## 4. Offline and cache

- `MoneyCache`: one JSON file per (host, user id) in Application Support `mw-money/`, atomic write, complete-file-protection, excluded from backup. Holds the decoded overview and `savedAt`. Read only when host+user match. **Wiped on sign-out** (`AuthSession.logout`) **and on a business switch** (`TenantDataReset`), and `claim(for:)` semantics: another user's file is never read.
- Screen states (pure `MoneyLogic.view`): content (cache or fresh), skeleton (first load, online), offline-empty, error (online, nothing to show).
- Copy: offline with a copy: "No signal. Showing your numbers as of 3:42 pm." (today) / "…as of Nov 27, 3:42 pm."; online, refresh failed, copy shown: "Couldn't refresh. Showing your numbers as of …"; offline, no copy: "No signal, and nothing is saved yet. Your numbers appear here once you're back online."; error: "Couldn't load your numbers." + Try again. While a copy shows and a refresh runs: "Updating…". Never raw server text, never the HTTP code. Pull to refresh and a refresh button; when signal returns, it refreshes by itself.
- "As of" time is when the phone last got a good answer (the server's `as_of` is a date only; we show the time we saved).

## 5. Copy and Laws of UX per screen

Screen: header (`ScreenHeader(slug: "penny")`, same as Receipts: title "Money", refresh) → status line → cards. One card per section, strong figure first (von Restorff: only the headline number is semibold), rows ≥ 48 pt when tappable, tabular figures right-aligned (Gestalt/proximity: label and figure on one line), Miller: ≤ 5 overdue rows, 10 invoices, 7 categories, each card one idea. Doherty: a saved copy is shown instantly and "Updating…" appears only if the refresh takes a moment; skeleton cards on first load only. Zeigarnik: the receipts-waiting line points at the open loop. Postel: tolerant decoding, a section the server omits is simply absent. Peak-end: ends on the accountant card, whose done state is a clear "Ready to share." Aesthetic-usability: the Schedule look (surface cards on the page colour, hairlines, Inter via `itText`).
Copy (Chief check): plain, short, no "oops", no advice verbs ("owe", "should", "consider"); "Difference" not "you owe"; amounts as `$1,234.56`, negatives `-$4.35`; titles "Sales", "Money owed", "Last invoices", "Expenses by category, this month", "GST, Q4 2026", "For your accountant"; the empty-state message is the server's own words.
Accessibility: headings are header traits; each row reads as one sentence ("Linda Chen, INV-2026-0038, 181 days late, $399.00"); Dynamic Type stacks label over figure at accessibility sizes; the status line and export card are polite live regions.
Field mode and dark use the existing theme tokens only (no hex).

## 6. Build steps and tests

1. `Core/Models/MoneyModels.swift` — tolerant Codable models (pure Foundation).
2. `Features/Money/MoneyLogic.swift` — formatting, caps, late/status lines, hasFigures, nothingYet, GST note rule, view state, offline lines, export period/file-name/error rules (pure Foundation).
3. `Core/Offline/MoneyCache.swift`, `MoneyAccess` (denied flag), wipe hooks in `AuthSession.logout` and `TenantDataReset`.
4. Endpoints `.moneyOverview`, `.accountantExport(period:)`; `APIClient.downloadFile`.
5. `MoneyStore` (load, cache, denied, online, auto-refresh on reconnect), `MoneyView`, `MoneyExportCard`.
6. `MainTabView`: `.money` tab, bar rules, Search box on Kaname (`TeamView`), `-mwTab money`; DEBUG `-mwMoneyDemo full|empty|waiting|offline|offlineEmpty|error|draft` with synthetic data.
7. Tests in `ios/LogicTests/MoneyTests.swift` wired into `run.sh`: decoding of the doc's example (incl. nulls, absent sections), caps/orders, draft stays "Draft", path null stays nil through the cache, "null" string refused, GST note rule, view state table, offline lines (today/other day), export period default, file name safety, failure copy, bar tabs rule (owner/manager/crew/denied), cache key owner mismatch.
8. Whole-app `swiftc -typecheck`, `xcodebuild` in the iPhone 15 simulator, screenshots of each state to `docs/plans/ios-money-tab-screens/`.
9. Commit on `ios-money-tab`, push only `origin ios-money-tab`.

## Declined / deferred (with why)
- Remind button on overdue rows: the overview endpoint is read-only and the reminder rules (grace gate, recipients) live elsewhere; wiring it is its own change. Backlog.
- Tapping a row to open the invoice: the invoice views on iPhone are crew-oriented; opening the web page would break "never a browser". Backlog.
- Year-to-date expenses: Android shows this month only; the server sends both, so this is a cheap follow-up if Tim wants it.
