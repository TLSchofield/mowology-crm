# Traps already hit — read before any write to the books

Grouped by area (2026-10-29). Add a new entry the same day a mistake is found, under its area: date, what
happened, the signature, the rule. Start with the one-line rules below; open the entry when your work touches it.

## Working rules

- **2026-10-11 — Claims made without checking** — Cite the query you ran; search code and this skill before claiming a gap.

## Receipts, GST and the reader

- **2026-10-11 — GST below 5% flagged as wrong** — Flag GST only when it is ABOVE 5% of the subtotal; tax rules live in one place.
- **A question kept the receipt as it was when Penny asked (2026-10-12, Lawnboy #412)** — A question shown to Tim is rebuilt from the record as it is now, never from a snapshot.
- **2026-10-12 — Receipt said credit card, the bank line said chequing (Vital Auto #384)** — The statement line decides where money came from; a receipt's method is a claim to check.
- **2026-10-13 — Penny read the receipt right, but only her desktop card showed it (Chevron #424)** — Whatever Penny knows about a receipt is shown wherever it is opened; an accepted correction teaches the reader too.
- **2026-10-13 — Rescan kept a $2.61 coffee at subtotal −2.39 (Chevron #355)** — An amount that cannot be true is a failed read, never a value; a re-read must be able to replace it.

- **Champion's invoice number was never read (2026-11-06)** — its numbered REPAIR ORDER pads print the number beside the shop's name and OCR glues it on ("CHAMPION LAWN MOWER SALES AND SERVICE 15826"), with no label; `ReceiptFactsService::parse()` now takes it on repair-order forms only (a trailing number elsewhere is a store number). Three "nothing printed proves it" pairs became "same invoice".
- **A duplicate merge taught Penny things nobody said (2026-11-06)** — carrying a copy's job/category into the kept receipt went through the gate as a person's override (`expense_gate:duplicates` lessons), and an Undo left the merge's "she was right" lesson behind; `duplicates` is now a `LESSON_SKIP_SOURCES` source and `unmerge()` retracts the agreement.
- **Approved twin receipts were never re-checked (2026-10-29)** — `TwinFinder::find()` plus a daily `TwinCheckService` now ask about approved receipts that copy a purchase already linked to a bank line; Penny's own "different" call from printed facts is not final.
## Bank statements and balancing

- **2026-10-05 — Future-dated bank rows** — Before re-dating rows, look for a later session covering the same period and walk the running balance.
- **2026-10-12 — bank balancing lessons (chequing vs Vancity)** — The bank line says where money came from; measure the gap the same way every time; never undo a whole Jobber batch.
- **Quiet accounts looked "Not imported" every month (2026-10-13)** — "No lines" is not "not imported": ask the statement what it printed.
- **Month-ends ignored another account's line (2026-10-13)** — Month-end balances come only from the main account's own statement track.
- **Chequing $504 below the bank: receipts and their bank line both took the money (2026-10-15)** — Link a receipt's bank line BEFORE approving it; for a duplicate pair keep the original and reject the copy.

## Deposits, payments and e-Transfers

- **2026-10-11 — `InvoiceReconciliationService::detach()` un-pays the invoice** — Undo a backfill link with `DepositBackfillService::undo()`; read a function's writes before using it as an undo.
- **2026-10-11 — Remittance emails are mostly not read (coverage gap; "broken" was an overclaim)** — A poller reporting zero needs its search window and mailbox checked before it is called broken.
- **`applyAllocation()` with a deposit id does not reconcile the deposit (found 2026-10-12)** — Pay an invoice FROM a deposit through `attach()`; check the deposit's type after every such write.
- **Same-amount monthly payers swap deposits (2026-10-13)** — Before marking a deposit "already recorded", check the invoice it names has no deposit of its own.
- **A same-amount payer's deposit marked against the wrong month (Alex Shi Ke Wang, 2026-10-13)** — For a same-amount monthly payer, "already recorded" only against the invoice dated for that deposit's month.
- **The cheque writer isn't the client (Kanco for Beedie Development, 2026-10-13)** — A property manager may write the cheque: link by the payment note and exact sum, never name similarity.
- **A memo naming several invoices pre-filled the first one with the whole transfer (Alison's $232.84, 2026-11-05)** — `matchInvoice()` picks ONE invoice; when the memo names several, ask `EtransferInboxService::namedInvoices()` and pay exactly those. Year-less numbers ("invoices 0065, 0066") are looked up, never assumed, and never auto-recorded; a memo naming more than one invoice always waits for a person.
- **Bank interest offered as a payment for an invoice (2026-11-20, $0.01 → INV-2026-0485)** — `PaymentMatchService` took every unlinked bank credit as a deposit, so a cent-exact invoice pulled a $0.01 interest line, and 9 interest lines clogged the "left" list. Banks print the same line spaced, squashed (`INTERESTCREDITEDTOACCOUNT(CREDITINTEREST)`) or sentence-case, so a `\bINTEREST\b` rule alone misses it. Now `notPaymentReason()` (outcome `not_payment`, only for the unnamed "other" deposit kind) plus a per-business learned skip (`learnedSkips()`); never a bare substring ("INTERESTING GARDENS"). Any new rule about what is not a client payment goes there, not on the page.
- **Interac money the CRM never sees (2026-10-14)** — An overpayment is credit, not income; pause chasing while a payment is on the way.

## Income, the Jobber era and the ledger

- **2026-10-06 — Income double count (~$210K)** — A deposit that pays an invoice must become a transfer; re-check 2026 reports with Steve.
- **Jobber import must not re-record income** — Never import Jobber invoices as paid; Jobber data only annotates the deposits.
- **2026-10-12 — Jobber-era deposits: Jobber never saw cheques and EFTs** — Match cheque/EFT deposits to the open Jobber invoice balance; the invoice date decides 2025 vs 2026.
- **2026-10-13 — Balance sheet out by twice the GST ITC balance** — Contra accounts are signed by the statement section they sit in, never by their own normal balance.
- **2026-10-13 — 6850 is two things (FIXED 2026-10-13: code + the 82 old lines moved to 6800)** — One account number, one meaning: check the chart's name before posting to a code.
- **Silent catch around a journal post (2026-10-13)** — Never wrap a journal post in a catch that logs and carries on; a books write lands in both places or neither.

## Stripe and card payments

- **2026-10-12 — Security audit group C (money)** — A payment email records nothing unless its sender is proven; autopay only from the cardholder entering the card.
- **Payments can't charge twice any more (2026-10-13, from Fable's invoicing review)** — Use `StripeErrorRules` for "could the card have been charged?"; an unknown outcome is never auto-retried.

## Invoices and sending

- **Invoices bounced off a client's accounts-payable system for two months (found 2026-10-12)** — Read accounts-payable rejection emails the same day; re-send the backlog whenever a sending rule changes.

## Shareholders, payroll and cards

- **Transfers to Katrenna = her draws (2026-10-13)** — Transfers to Katrenna are her draws (1302), never an expense; loans are kept per person.
- **Shareholders' e-Transfers: pay up to Wave net, the rest is loan (Tim, 2026-10-13)** — e-Transfers are pay up to the shareholder's Wave net; the rest is their loan; match run-together names too.
- **Two Visa cards (Tim, 2026-10-13)** — Visa …9843 is the business card (2400); …1023 is personal (a payment to it is a draw).
- **Business Visa ••4701 is mostly personal (Tim, 2026-10-13)** — Only Wave fees, Apple and Anthropic on 4701 are business; the rest, with interest and fees, is personal (1300).
- **Owner pay is fixed: $2,310.56 per Wave payday (2026-10-13)** — Owner pay is $2,310.56 per Wave payday; anything taken beyond that is a draw to 1300.

## Review rounds: rules now enforced in code

- **2026-10-12 — Independent review (Fable, 6 sections), fixed the same day** — Rules from the 6-section review that are enforced in code; read before changing any of them.
- **2026-10-12 — review round 2 (Fable, screens / crons / iPhone / card)** — Rules from the screens/crons/iPhone/card review that are enforced in code; read before undoing.

---

# Working rules

### 2026-10-11 — Claims made without checking
"Two bank accounts have future-dated data" (grouped by `bank_import_rows.account_id`, which is the
category); "Stripe deposits are double-counted" (Stripe payouts were already reconciled by
`StripePayoutService`). **Rule:** cite the query; search code + this skill before claiming a gap.


# Receipts, GST and the reader

### 2026-10-11 — GST below 5% flagged as wrong
Risk check and Penny's preparer both required GST ≈ 5% of the subtotal; mixed baskets (zero-rated
groceries, deposits) were flagged (Chevron $0.12). Fixed to "at most 5%" in `checkGstMismatch()`
and `ReceiptBookkeeperService::check()`; 14 stored false flags cleared through the gate.
**Rule:** tax rules belong in one place (see SKILL.md "GST rate — one source").


### A question kept the receipt as it was when Penny asked (2026-10-12, Lawnboy #412)
`penny_questions` stored the job, amount and contract at scan time. The owner had split #412
(seed → shop stock, mulch → a job) and the mulch was on the wrong job (998 W 19th); after the
correction Penny still asked "$200 for 998 West 19th — covered by their contract?". The three $84
mulch loads that day (#412's mulch line, #413, #417) all went to Oakridge Gardens (6015 Tisdall).
Fixed: `PennyQuestionService::open()` reads the expense's current job and that job's contract,
and for a split receipt asks only about the lines allocated to the job (`splitPart()`); seed in
stock is never "unbilled". **Rule:** a question shown to Tim is rebuilt from the record as it is
now, never from a snapshot.


### 2026-10-12 — Receipt said credit card, the bank line said chequing (Vital Auto #384)
#384 ($1,711.70) was saved as `credit_card` (posted Cr 2400) and then linked to chequing line tx 43028
(Sep 16), which reversed the line's own entry: chequing was never credited and 2400 held a phantom
liability. Also: `fundingAccountFor()` treated anything containing "card" as credit ("debit_card" →
2400), and the receipt parser read "Visa Debit" as a credit card. Fixed: every link goes through
`ReceiptFundingCheck::onLink()` — a clear mismatch sets the method from the line (gate source
`bank_line`, re-posted, activity logged, Penny notice); company card on chequing or cash/cheque on the
card statement is a Penny question, nothing changed. Sweep of all 98 links on 2026-10-12: no others.
**Also found:** a manual link left the receipt's own `accounting_transactions` row (reference_type
'expense') AND the bank line both counted as expenses in single-entry reports — 29 pairs, $3,565.96 in
2026 (journal was fine: matched lines are not posted). Reports now use `AccountingService::countedSql()`.
**Rule:** the statement line decides where money came from; a receipt's method is a claim to check.


### 2026-10-13 — Penny read the receipt right, but only her desktop card showed it (Chevron #424)
The reader (Vision text, `line_items_source = 'vision'`) kept two "CRF 0.07" lines and guessed Fuel; Penny's
suggestion #248 read the coffee, two Diet Cokes, the deposit and the CRF ($8.83) and said Meals. The phone receipt
screens showed only the reader's version, so it looked as if Penny had missed the drinks. The same receipt also
read "GST 5.0000 % 0.42" as GST 5.00 (the rate's "5.00", subtotal −2.33): fixed in `extractLabeledTax()`.
**Fixed:** her pending read shows on the iPhone detail and the web/Android modal (`PennyReadService`), "Use Penny's
version" goes through `decide()` (her items replace the reader's), and approval teaches the reader the vendor's
layout (`teachReaderFromPenny()`): this Vision text prints each price ABOVE its name, which the generic pass can't
pair. **Rule:** whatever Penny knows about a receipt is shown wherever that receipt is opened; an accepted
correction of the reader must teach the reader, not only Penny.


### 2026-10-13 — Rescan kept a $2.61 coffee at subtotal −2.39 (Chevron #355)
Stored at capture with GST 5.00 (the old "GST 5.0000 % 0.12" misread), subtotal −2.39. Rescan re-ran the (fixed)
parser, but Vision printed the amount on the line BELOW "GST 5.0000 %": the split-line pattern didn't allow the space
before "%", so GST was missed, the column fallback read GST 2.61 / subtotal 0.00, and the bare "0.12" pulled the tax
label in as the only line item. The coffee line ("… 1 2.49 2.49P") matched no item pattern. And the rescan only filled
EMPTY form fields, so the bad stored amounts survived every rescan. Penny had never read it (she prepares only some
receipts a day) and the Add Item picker offered Crusher Dust / Road Base (Chevron has no vendor_products, so typing
fell through to all CRM products). **Fixed:** split-line rate with a space; `NAME QTY UNIT TOTAL<flag>` items (flag
required — a tilted photo's rebuilt rows add up by chance); `isTaxOrSummaryLabel()` / `dropTaxLineItems()` on every
pass; `sanitizeReceiptAmounts()` (negative subtotal, tax ≥ total or > 14% → fall back); rescan repairs impossible
stored amounts on open receipts when the read agrees on the total (`amountRepair()`), and re-reads Penny's open read;
"Ask Penny" in the modal; picker = `vendorItemSuggestions()`. **Rule:** an amount that cannot be true is a failed
read, never a value; a re-read must be able to replace a value that cannot be true.


### 2026-10-29 — Approved twin receipts: $531.33 in May counted twice
Eight approved receipts were second photos of purchases whose bank line was linked to another receipt, so chequing was $531.33 under the bank in May. `DuplicateReceiptService::pairsFor()` only looks at draft / pending receipts, `removeCopy()` refuses an approved copy, and two pairs (#229/#148 scale ticket + card slip one minute apart, #152/#261 one misread digit) had been dismissed by Penny herself from the printed facts (`dismissed_by` NULL) minutes before approval. Four bank lines were also linked to the wrong receipt (a $0.00 read, a rejected copy, $0.70 and $50.00 off). **Signature:** same vendor, total and date, one bank line; identical printed time or ticket number. **Rule:** printed time and a 5+ character ticket number lead; a scale ticket's Time Out followed by a card slip within 5 minutes is one visit; a short number (under 5 characters) is never identity evidence (three real $84 loads shared "006"); only a person's dismissal is final. `TwinFinder::find()` detects, `TwinCheckService` asks (phase 1 changes nothing). Plan: `docs/plans/2026-10-29-penny-possible-twin-check.md`.

# Bank statements and balancing

### 2026-10-05 — Future-dated bank rows
A December 2025 statement imported before the year fix was dated 2026 (session 13, 122 rows).
Fixed by fix-1122 (session rolled back). **Rule:** before re-dating rows, look for a later
session covering the same period and walk the running balance.


### 2026-10-12 — bank balancing lessons (chequing vs Vancity)

- **The bank line says where money came from.** Receipt #384 (Vital Auto $1,711.70) was saved as
  credit_card and posted Cr 2400. The chequing debit was linked to it, which reversed the bank entry, so
  chequing was never credited and a phantom card debt sat on the books. Tim: "no cheques, only debit card".
  Linking a receipt to a bank/card line must make the receipt's payment source match that line, and tell the
  user. `fundingAccountFor()` used to send anything containing "card" to 2400 (a debit card is chequing).
- **Measure the gap the same way every time:** books = SUM(debit−credit) on 1010 to the statement's last
  date; bank = the CSV running balance on that date; leave the +$5,325.33 opening out (waiting on the
  accountant). Vancity changes same-day running balances between exports, so dedupe statement lines on
  (date, amount), keeping the most copies any single file has. Never dedupe on balance.
- **Same-day "deposit and take back" pairs are not payments.** Jan 20 $225.69 and Feb 4 $282.50: a
  "Cheque deposit-branch" credit and a debit with the same wording the same day. Move both to 1100 as
  transfers so they net to zero.
- **Jobber "marked paid later":** a deposit can be days or months before the Jobber payment date, and
  of a different kind (BGC's EFT was marked as an e-Transfer 7 days later). Match by invoice and amount,
  then use the catch-up path. Never require the Jobber date to fall within 3 days.
- **A chargeback after a batch of cheques** (Colyvan, Jul 3 $456.84 + $7.50) usually means one of them
  was a duplicate payment. Pair it with the duplicate as transfers on 1100 and book the fee to bank
  charges. NEVER undo a whole Jobber batch to move one deposit; batches hold many.
- **Debit-marked receipts with no chequing line** are usually card purchases or duplicate captures
  (Home Depot $64.26 ×4). Ask; don't book them to chequing.
- **QuickBooks (the accountant's books)** held $51,948 of A/R at YE2025, about $48K of it pre-2025 and stale.
  2025 itself was clean. Ricole (ricole@sitlim.com) was asked on 2026-10-12 about writing it off and about
  the 2026 opening A/R. Don't open 2026 from the $51,948 until she answers.
- **Colyvan (VR1450) pays through LeapAP.** Invoices go to their LeapAP address with the PDF. Reminders
  without a PDF are rejected there, so send them to the property manager instead.


### Quiet accounts looked "Not imported" every month (2026-10-13)
- The statements check only knew an account's month was in from its lines. Reserve funds ••6819 has had no
  line since Nov 2025, so every month showed red although each Vancity PDF prints its section ("0.69, no
  activity"); GST Reserves ••6827 went red in any month without an interest line.
- Fixed: the PDF importer records every account section it reads, quiet ones too
  (`BankImportService::statementSections()` → `recordSections()`, table `bank_statement_sections`, migration
  1360; Vancity's page-1 ACCOUNT SUMMARY via `vancitySummary()` gives each account's opening/closing). The
  check (`StatementCoverageService::monthStatus()`) calls such a month **quiet — in, no activity** with its
  balance; a quiet month opening away from the last known balance is a break (`quietSectionBreaks()`).
  Backfill = re-import the monthly PDFs (a statement with nothing new can be recorded on its own).
- Same day: identical lines inside one statement are real (30 Mar 2026 7-Eleven −6.47 / +6.47 / −6.47);
  `orderLines()` drops a line as a copy only when an EARLIER import had at least as many. Breaks and possible
  gaps in closed years (before the business's closed date (`ClosedBooks::openFrom()`), or a later fully locked year) are summed
  into one quiet line ("FY2025 (closed): …"), never listed as alarms.
- **Rule:** "no lines" is not "not imported" — ask the statement what it printed.


### Month-ends ignored another account's line (2026-10-13)
- `BankBalanceCheckService::statementBalances()` now reads only the main account's track
  (`StatementCoverageService::walkChain()` returns `track_of` / `main`). Chequing Mar–May had read a GST Reserves
  interest balance ($8.59) as its month-end — drift showed +$18.6K; now −$585 / −$1,733 / +$779 (real, still open).


### Chequing $504 below the bank: receipts and their bank line both took the money (2026-10-15)
- **Signature:** the statements check shows a gap that the "others" list explains — approved receipts paid by
  debit, posted DR expense / CR 1010, while the very same purchase's bank line (same vendor, amount, day) sat
  unlinked and posted its own CR 1010. Nine of them (Feb–Sep) made $370 of the gap; two more were duplicates:
  the same Chevron receipt scanned again in August (#309, #319) and linked to the bank line, while the
  originals (#165, #166) were approved later and posted on their own.
- **Also:** a receipt saved at the misread amount ($9.52) and linked to a $10.00 line keeps the line's own
  entry too (retirement needs the amounts to agree) — fix the receipt total and the sync retires the line.
- **Rule:** before approving a receipt, link its bank line (Find Match); for a duplicate pair keep the
  original, move the link to it, reject the copy (the reject reverses its entry). Measure the effect with
  `StatementBooksCheckService::check()` per month: gap = others − missing, where "missing" lines (never
  imported) are covered by receipts on purpose.
- **Card statement sections** imported before the closing-balance parser fix had `closing_balance` NULL; filled
  from the PDFs / the next statement's opening on 2026-10-15. `BankBalanceCheckService::report()` still shows
  one bogus card month (statement 5) — its card statements need fixing; check 2400 directly against closings.


# Deposits, payments and e-Transfers

### 2026-10-11 — `InvoiceReconciliationService::detach()` un-pays the invoice
Built for deposits attached to *unpaid* invoices: it subtracts the allocation from `amount_paid`,
sets the invoice back to unpaid/overdue, NULLs `paid_at` and `payment_reference`, and deletes the
invoice's income row. Used to undo a link onto an invoice paid months earlier, it turned
INV-2026-0010 "overdue $1,194.39" on production (restored from activity_log 1408 + journal entry
20). **Rule:** undo a backfill link with `DepositBackfillService::undo()`; read a function's
writes before using it as an undo.


### 2026-10-11 — Remittance emails are mostly not read (coverage gap; "broken" was an overclaim)
`yardi_eft_inbox_poll` ran 2,663 times reporting "Scanned 0 email(s)". First read as broken; the
likelier cause (from its code, not yet checked against the mailbox): it only searches exact
DoNotReply@yardi.com mail in office@, looks back 21 days and ignores anything before 2026-08-05 —
the office@ Yardi remittances are all May–Jul. It never opens info@ or iCloud (where Dorset's land),
and nothing reads SparcPay (strata BCS4428). **Rule:** a poller reporting zero needs its search
window and mailbox checked before it is called broken; and the remittances that name invoice numbers
are not being used yet.


### `applyAllocation()` with a deposit id does not reconcile the deposit (found 2026-10-12)
Recording VCHA's INV-2026-0371 against the 14 Sep cheque with `applyAllocation(..., $transactionId, ...)`
marked the invoice paid and wrote an income row, but left the deposit as `income` — the same $1,235.44
counted twice (caught in the prod-run preview). **Rule:** paying an invoice FROM a bank deposit goes
through `InvoiceReconciliationService::attach($transactionId, [[invoice_id, amount]], $userId)`, which
records the payment AND flips the deposit to `transfer`; a payment already recorded is tied to its
deposit with `linkAllocationsToDeposit()`. Check the deposit's `type` after every such write.


### Same-amount monthly payers swap deposits (2026-10-13)
- Strata BCS4079 pays $262.50 every month. The Oct 8 deposit (for INV-0425, email "invoice 2026 0425") was attached to INV-0366 from the invoice page's amount-and-name list. On 2026-10-12 the Sep 9 deposit (really INV-0366's) was marked "already recorded" against INV-0308, which already had its own Aug 21 deposit. Result: INV-0425 looked unpaid and its card said "claim it" for money already in the bank.
- Fixed by re-linking: Sep 9 → INV-0366, Oct 8 → INV-0425 (+$262.50 income that had been missing).
- Guard: `InvoiceReconciliationService::emailNamesOtherInvoice()` — `attach()` and the bank desk refuse a deposit whose Interac email names a different open invoice by number (override: Record anyway / `$force`).
- Before marking a deposit "already recorded", check the invoice it names doesn't already have its own deposit.
- e-Transfer cards: a same-amount bank credit after the email date shows "probably deposited <date>", not the claim link.


### A same-amount payer's deposit marked against the wrong month (Alex Shi Ke Wang, 2026-10-13)
- Pays $378.16 monthly. The Sep 2 deposit was marked "already recorded = INV-0303" (paid by the Aug 1 deposit);
  then the Oct 7 Interac notice was recorded against INV-0361 AND the Oct 7 bank line against INV-0420. Cash total
  right, dates a month off. Fixed: Sep 2 → INV-0361 (re-dated), notice → INV-0420.
- **Rule:** for a same-amount monthly payer, "already recorded" only against the invoice dated for that deposit's
  month, after checking no other deposit pays it (same family as Strata BCS4079 above).


### The cheque writer isn't the client (Kanco for Beedie Development, 2026-10-13)
- Cheques and EFTs recorded before their deposit now auto-link like e-Transfers
  (`InvoiceReconciliationService::LINKABLE_METHODS`), same payer + exact sum only.
- Kanco's $683.56 cheque paid four Beedie Development / Cambridge Apartments invoices: the bank memo names the
  cheque writer, the invoices name the client, so the payer check (rightly) refused. Linked by hand from Tim's
  payment note. **Rule:** a property manager or parent company may write the cheque — link by the payment note and
  exact sum, never by name similarity; a remembered payer alias (Kanco → Beedie) is future work.


### Interac money the CRM never sees (2026-10-14)
- Autodeposit for the business stopped on 2026-06-12 (Interac text: "Your Autodeposit registration is no longer
  active"), so transfers since then arrive as "claim your money" and wait (Kamaljeet: Sep 9 → claimed Sep 23).
  Re-registering is Tim's (online banking).
- Interac emails go to whatever address the client typed: Joseph Gallentine's $65 (Sep 17) reached no mailbox the
  CRM reads. The bank line names OUR business ("e-Transfer credit … MOWOLOGY LAWNS AND LANDSCAPES LTD"), so the
  payer is often in no record at all — except Tim's banking app and Interac's alert texts (short code 100001,
  "NAME sent you money", no amount). Bridge 1.1 sends those names to the CRM (needs Text Message Forwarding on the
  iMac); Penny shows them on the deposit card. Some alerts are personal money (Gary Hughes 2026-06-06) — a hint only.
- Bank names ≠ CRM names: "Joe Gal" was JOSEPH GALLENTINE (renamed 2026-10-14). $65 for a $63 invoice was a $2 tip
  (no GST: a voluntary tip is not consideration).
- `invoices.payment_method` has no 'account_credit' on production (migration 1102's enum step never ran; prod is
  non-strict, so 5 credit-paid invoices hold ''). Run its runner page.
- **An overpayment is credit, not income** (2026-10-14, Alberta 3025 Strata paid INV-0251 twice in a $165.38
  e-Transfer). Keep it with "Keep $X as credit" (`EtransferInboxService::creditRest()` →
  `ClientCreditService::addOverpayment()`): DR 1010 / CR 2160 on the day it came, linked to the e-Transfer, so its
  bank line settles as a transfer (`InvoiceReconciliationService::allocatedTotal()` counts it). Never leave the rest
  unassigned and link the deposit — the leftover reads as income. Refunds are Tim's to send.
- **Interac changed its email layout in Oct 2026**: "Message:" sits inside the Transfer Details box, before "Date:".
  The old reader stored no memo, so nothing knew which invoice was paid and reminders could chase it.
- **Chasing pauses while a payment is on the way**: `PaymentOnTheWay::sql()` is the one check for reminders, the
  overdue flip, automations and autopay. Compare invoice numbers in one collation (prod mixes 0900_ai_ci and
  general_ci; a raw compare is an SQL error that stops the cron).


# Income, the Jobber era and the ledger

### 2026-10-06 — Income double count (~$210K)
Unmatched bank deposits stayed `type='income'` beside their invoices' own income rows.
Stripe payouts, income clean-up and the deposit backfill have removed most of it; 2026 reports
should be re-checked with Steve before he relies on them.


### Jobber import must not re-record income
Importing Jobber invoices as *paid* would make `syncFromInvoices()` record their income again on
top of the deposits. Jobber-era deposits stay the income record; Jobber data only annotates them.


### 2026-10-12 — Jobber-era deposits: Jobber never saw cheques and EFTs
Payers who paid by cheque (VML, Laburnum) or Yardi EFT (Dorset, Norsan) were often never marked paid
in Jobber, so their 2026 deposits have no Jobber payment and sat as income. **Rule:** match such a
deposit to the open balance of the Jobber invoice(s) it pays (`JobberLedgerService::bookMatched`),
using the Yardi remittance (mowology@icloud.com / office@) where there is one; the invoice date decides
2025 receivable vs 2026 income. Full lessons: Obsidian Accounting-Ledger.md.


### 2026-10-13 — Balance sheet out by twice the GST ITC balance
`ReportingService::buildBalanceSheet()` signed each line by its own normal balance, so 2210 GST/HST Input Tax Credits
(a debit-normal *liability*) was ADDED to liabilities: the sheet showed "does not balance" by $1,021.78 (2 × $510.89)
on production while the trial balance and income statement agreed with journal_lines to the cent. Fixed: lines are
signed by their section (assets debit-positive, liabilities/equity credit-positive). **Rule:** contra accounts are
signed by the statement section they sit in, never by their own normal balance.


### 2026-10-13 — 6850 is two things (FIXED 2026-10-13: code + the 82 old lines moved to 6800)
On production 6850 is named "Meals & Entertainment" (BankDeskService, BankGuidanceService and the bank desk file meals
there), but `StripePayoutService` books Stripe processing fees to 6850 as "Payment Processing Fees". Meals are 50% for
ITCs and income tax (GIFI 8523); card fees are 100% (8716). Until they are split, the GIFI mapping of 6850 is wrong for
one of them. **Rule:** one account number, one meaning — check the chart's name before posting to a code.
- Fixed: `StripePayoutService::feeAccountId()` and `BankImportService::getProcessingFeesAccountId()` use **6800 Bank
  Charges & Fees** and never an account named Meals (`ProcessingFeeAccountTest`). 82 fee lines ($1,028.30, all 2026)
  were on 6850; moved to 6800 with Tim's yes (all 82 re-posted; Meals keeps $370.41 of real meals).


### Silent catch around a journal post (2026-10-13)
- `StripePayoutService::apply` built `LedgerSyncService` with one argument; the TypeError was caught and logged, so
  every fee booked at payout time reached `accounting_transactions` but not the journal. Fixed same day.
- Fable's review found the family; all fixed and deployed 2026-10-13 (Part A of
  `docs/plans/2026-10-13-ledger-silent-failures.md`):
  - nightly sync counted real failures as "skipped" → now `LedgerSyncService::noteFailure()` names each
    (source, id, reason) and `AccountingService::journalProblem()` makes the cron a warning; a closed year
    (`LedgerSyncService::isExpectedSkip()`) is the only quiet skip. A replay on production found 0 failures today.
  - `BankLineMoveService::move()` is all-or-nothing; inside a caller's transaction a failure throws.
  - Deleting a posted receipt is refused if its entry can't be reversed (`ExpenseGateHooks::unpost(..., strict)`).
  - Receipt edits inside a caller's transaction (Penny's card) re-post at once — the "nightly repost" never existed.
  - **2026-11-05 (Codex nightly):** the same was still true when the gate owned the transaction — the receipt committed, then a failed repost/unpost was only logged. Now the books change runs strictly before the gate commits, always; `BankTransferDirectionRepair` reverses + reposts in one transaction per line; deposit backfill locks the deposit row and sources Jobber payments in one transaction (branch `codex-fixes/2026-11-05`, not deployed).
  - Undoing an import / removing a duplicate line reverses its entries (`BankImportService::reverseJournalForLines()`).
  - On a card statement a line the parser called a charge ("GOOGLE *PAYMENT") is never a payoff.
- **Rule:** see operating-rules "A books write lands in both places or neither".


# Stripe and card payments

### 2026-10-12 — Security audit group C (money)
Now enforced in code — don't undo:
- **A payment email records nothing unless its sender is proven** (exact address + verified DKIM,
  `MailAuth`): unproven Yardi lines are 'medium' and `recordWhenBanked()` skips them; Interac notices
  that are unproven or forwarded are capped at 'medium'; `autoRecordFullyCertain()` and
  `recordWhenBanked()` need `etransfer_notifications.sender_verified = 1` (migration 1340 — until it
  runs nothing auto-records).
- **Stripe disputes and refunds reach the journal** (`StripeEventLedgerService`, migration 1342,
  idempotent per event id): dispute → invoice `dispute_status`, DR 1100 / CR 1010, Charlie emails Tim;
  won → reversed; refund → DR 2160 Customer Deposits / CR 1010 (the invoice is left for a person).
  A late `payment_failed` never overwrites a succeeded payment.
- **Autopay is switched on only by the cardholder entering the card** (SetupIntent, or a payment with
  a NEW card) — never from an invoice link's "use saved card".
- Scanned bank statements OCR through Google Vision or local Tesseract only, never OCR.space.
- AI receipt calls have a daily ceiling (`LlmDailyCap`; ops_settings `llm_daily_cap_<bucket>`).


### Payments can't charge twice any more (2026-10-13, from Fable's invoicing review)
- One rule for "could the card have been charged?": `StripeErrorRules` (`canForgetIntent()`: only `resource_missing`;
  `chargeOutcomeUnknown()`: lost connection, Stripe 5xx, unknown error, idempotency clash).
  - Customer pay page: any other error → "try again in a minute", never a second PaymentIntent.
  - Autopay: an unknown outcome is never auto-retried (`failure_code = 'api_unknown'`, staff email: check Stripe first).
- Webhook re-reads `stripe_payments` FOR UPDATE inside its transaction (a redelivered part payment counted once).
- A card payment on an invoice already paid another way → activity `stripe_overpayment` → Charlie urgent alert
  ("probably paid twice — refund?"). Penny never refunds by herself.
- Client credit applies inside one locked transaction with its journal entry (`ClientCreditService::applyToInvoice()`).
  Still Tim's choice: apply credit automatically before autopay (the portal already says it does).


# Invoices and sending

### Invoices bounced off a client's accounts-payable system for two months (found 2026-10-12)
Colyvan Pacific (strata VR 1450, Mark dela Cruz) moved to LeapAP on 30 July; Tim registered and the
CRM sent VR 1450's invoices to the LeapAP address — link-only, because monthly contract billing had
no PDF until 2026-10-06. LeapAP rejected each one ("No PDF or image attachments found") and every
reminder; INV-2026-0314/-0372/-0431 ($1,370.52) went unpaid and nobody saw the rejection emails in
office@. The 2026-10-06 PDF gate fixed new invoices but the backlog was never re-sent: 57 unpaid
invoices were sent before it, 8 never had a PDF at all.
**Signature:** an invoice sitting "overdue" for a client who pays reliably; LeapAP "not accepted"
mail in office@. **Rule:** read accounts-payable rejection emails and flag them the same day;
re-send the backlog whenever an invoice-sending rule changes.


# Shareholders, payroll and cards

### Transfers to Katrenna = her draws (2026-10-13)
- "Funds transfer … Pay As You Go Chequing (…6912)" (Jul onward) and "FUNDS TRANSFER TO REL #4659904" (Feb–Jun,
  her Vancity membership; once mis-booked INTO GST Reserves 1025) are both Katrenna's.
- "Funds transfer … Pay As You Go Chequing (…6912)" is Katrenna's personal account. The business sends her
  money (no money of hers comes in): these are her **draws**, never an expense. Book to **1302 Shareholder
  loan — Katrenna Marenych** (child of 1300; 15 transfers Feb–Oct, $2,170, moved there 2026-10-13).
- Shareholder loans are kept **per person**: s.15(2) (repay or include within one year after year-end) and
  s.80.4 interest apply per shareholder. The accountant clears a debit balance by salary/dividend at year-end.


### Shareholders' e-Transfers: pay up to Wave net, the rest is loan (Tim, 2026-10-13)
- e-Transfers to Tim or Katrenna are PAY up to that person's Wave net pay for the month; anything beyond goes
  to their own shareholder loan (Tim 1300, Katrenna 1302). WavePayrollImportService does the match once the
  month's Wave "Wage & Tax Report" is imported and approved.
- Built 2026-10-13: the shareholder list is ops_settings `payroll_shareholders` ("Name=code" per line, migration
  1361; `WavePayrollImportService::shareholders()`); each one's sweep is `WavePayrollImportService::sweeps()` and
  `buildEntry()` posts one DR/CR pair per shareholder on their own account. A shortfall (transfers below net) is
  CR their loan — wages still owed to them. Booked months show the entry as posted (journal lines), not rebuilt.
- **Trap found doing it:** half the year's e-Transfers print the name run together —
  "ETRANSFERDEBIT(TIMSCHOFIELD)", "ETRANSFERDEBIT(KATRENNAMARENYCH)" (Jan–Feb, Jun). Word-based name matching
  (`nameMatches()`, `ShareholderAccountService::isFromShareholder()`) never saw them; both now also match
  FIRSTLAST with the letters joined. Her "Funds transfer … Pay As You Go Chequing" and "FUNDS TRANSFER TO REL
  #4659904" lines carry no name and are never matched as pay.


### Two Visa cards (Tim, 2026-10-13)
- Vancity Visa …9843 = the BUSINESS card (Credit Card Payable 2400; statements imported there).
- Vancity Visa …1023 = Tim's PERSONAL card. A payment to it from business chequing is a draw → 1300 (the Jul 31
  $1,800 moved there). Never import its statements into 2400; only its business charges (e.g. Wave payroll fees)
  are booked, as paid by Tim (owed back to him).
- The business account usually makes TWO Visa auto-payments a month (~$82 and a larger one) — find out which card
  each belongs to before booking both to 2400.


### Business Visa ••4701 is mostly personal (Tim, 2026-10-13)
- Business on 4701: Wave payroll fees (6800), Apple iCloud/email (Office/Admin), Anthropic/Claude (software).
- Personal → 1300: Netflix, Gold's Gym, HelloFresh, ClassPass, Ergatta, WTPLUS, ElevenLabs, Scribd, restaurants/
  groceries, AND the card's interest and overlimit fees (Tim: personal). 2026 moved: 46 lines $1,760.06 + interest/fees.
- A card statement's own "PAYMENT RECEIVED"/"AUTOMATIC PAYMENT" line is the payoff — never a charge.
- Other cards: Visa …3176 (seen on a Shell receipt), TD 0937/5276/2735 — Tim's personal; only business charges book,
  as owner_paid.


### Owner pay is fixed: $2,310.56 per Wave payday (2026-10-13)
- Wave Jan–Sep 2026: Tim $56,392 gross / 19 paydays → net exactly $2,310.56 (fed $344.80, BC $144.05, CPP $168.59
  per payday). Through Oct 8 he took $53,708.01 by e-Transfer against $46,211.20 for 20 paydays: **$7,496.81 is a
  draw → 1300**. Every one of those transfers is still on 5100 until the Wave months are imported.
- Two $2,310.56 transfers on consecutive days (Oct 7, Oct 8) were catch-up, not a mistake — count paydays vs
  transfers for the period before calling one a duplicate.


# Review rounds: rules now enforced in code

### 2026-10-12 — Independent review (Fable, 6 sections), fixed the same day
Each rule below is now enforced in code; listed so a future change doesn't undo it.
- **Ledger revenue = issued invoices only.** Drafts/cancelled/void are never posted; an entry is
  reversed when an invoice is cancelled or goes back to draft (`LedgerSyncService::invoiceIsIssued`).
  4 sat in revenue ($1,181.55). Reversing alone is useless — the nightly sync re-posts reversed sources.
- **Client prepayment = 2160 Customer Deposits**, not income; applying credit posts DR 2160 / CR AR
  (`ClientCreditService`). Roberge cheque #011 counted twice.
- **No automatic posting dated before the business's closed date** (`ClosedBooks::before()`, which replaced the constant
  `LedgerService::FY_START` on 2026-11-27): late 2025 records used to be re-dated into 2026 on top of the opening. A business
  with NO closed date refuses nothing. Tests building 2025 history use `allowingClosedYear()`.
- **Journal posting joins an outer transaction** (`postEntry`, `reverseEntry`): reverse + change is
  all-or-nothing (receipt repost, delete, duplicate clean-up, account-map repost).
- **Yardi email alone never pays an invoice** — the From header is forgeable and the host adds no
  verification stamp (checked); the remittance's deposit must be in the bank (`recordWhenBanked`).
- **Interac:** replies skipped; a notice not from Interac (or our own Fwd:) is never 'high'.
- **Payments are dated when the money moved** (remittance / notice date), not the day recorded.
- **Deposit ↔ recorded-payment auto-link:** never before 2026-02-25, 3-day window, unique on both
  sides (another same-amount deposit nearby = leave it for a person). `attach()` locks the deposit.
- **A visit is invoiced once** (row lock; INV-0179/0185 and INV-0181/0183 were both paid twice).
- **Duplicates are compared within one kind of statement** (card vs bank) — a card payoff was
  dropped as a "duplicate" of the card statement's own payment line.
- **No bank rule from generic wording** (`BankRuleLearning::GENERIC_WORDS`).
- **Emailed receipts:** no ITC on GST the parser estimated; exempt vendors honoured; PST kept.
- **Phone receipts never go to the accountant unapproved**; set-aside copies can't be approved.
- **Contract billing:** one run at a time, GST from Settings, failed emails held and retried,
  greeting/SMS to whoever the invoice is addressed to; only `monthly` counts as contract-billed.
- Also fixed (same day, second pass): Jobber-era deposit booking is all-or-nothing; statements
  leave off invoices billed to a company the contact isn't part of (own company, or its primary/
  billing contact, counts as theirs); Interac/Yardi readers look back to their last good run after an
  outage (≤120 days); clean-up "record payment" is one transaction; no manual correction of a
  Stripe-paid invoice; credit top-ups keep the first payment date; a plain edit can't re-open an
  approved receipt; day-first statement files are detected per file.
- **Not fixed — needs Tim:** Laburnum Heights INV-0088/0089 (GST unpaid, possible double count),
  and counting part-paid "overdue" invoices as income waits on that answer. The bank statement
  balance proof can't run: no imported statement has both opening and closing balances saved, and
  card vs bank amounts are signed differently — fix needs real statements with balances.


### 2026-10-12 — review round 2 (Fable, screens / crons / iPhone / card)
Now enforced in code — don't undo:
- **Every session POST to the money APIs carries the CSRF token** (bank-import, transactions, accounts,
  rules, expenses batch_forward / qb_retry), read before `session_write_close()`. JS sends
  `X-CSRF-Token: window.MW_CSRF_TOKEN`. Ledger sync and rules apply are POST-only.
- **Undoing a bank import needs billing.edit** (staff have expenses.edit).
- **The transactions screen can't change a bank / invoice / expense line's amount, tax, date or status**,
  and nothing in a locked month (`AccountingService::editTransaction`); a bank line's account moves with
  its journal entry (BankLineMoveService).
- **API errors:** database / PHP errors are logged and the user sees a generic sentence; only int
  400–599 codes reach `http_response_code()` (`app/Core/ApiResponse.php`).
- **Only approved receipts go to the accountant from every path** — `ExpenseService::sendBlockReason()`
  (receipt-actions send, QBService batch forward + retry); create never auto-sends; the review queue
  lists approved only. Desktop edit / line items / reassign / rescan follow the iPhone rule
  (`ExpenseService::editBlockReason`); crew see / export only their own receipts.
- **Crons never report a silent success:** journal sync failure = error (sync_ledger); no e-Transfer
  mailbox = error; receipt poll office@ login failure = warning and it looks back after an outage;
  receipt_archive records in `cron_runs`. OCR stale window 20 min. One Penny prepare round at a time
  (MySQL `GET_LOCK`).
- **Penny's card / brief:** chase only invoices late for that client (past due and past their habit);
  GST to claim back applies the meals ITC rate and skips held duplicates; AI cost = live only;
  "Found to bill" counts only once an issued invoice exists on the job; questions on rejected receipts /
  receipts moved off the job are gone; "asking the crew" counts only ASKABLE items; carousels remove a
  decided item by id and block Next/Prev while busy. Freedom profit: revenue before GST, void out,
  costs = approved/sent receipts less GST.
- **iPhone 1.3.28:** queued receipt photos live in Application Support; a 4xx is never queued and never
  blocks the queue; a failed save after a good upload keeps the item and retries only the save; queues
  drain only the signed-in person's items; "12,50" reads as 12.50.

Dropped / not done:
- `QBService::_qbLoadExpense` selects `e.tax_amount`, which doesn't exist on production, so batch forward /
  retry fail. **Tim decided (2026-10-12): receipts are NEVER emailed to the accountant.** The accountant
  downloads them or asks for them; each month's receipts get zipped and stored once that month is reconciled.
  Leave batch forward dead.
- Desktop `public/crm/api/receipt-send.php` still sends a draft (the office sending from the desktop is
  treated as approval) — left as is.
- Freedom dashboard: **Tim decided that drafts count** (2026-10-12). Costs = draft + pending + approved + forwarded,
  pre-GST; rejected/cancelled excluded (2026 costs $33,396 at the time).
- `process_ocr_queue` records a run only when there were jobs (a no-op every minute would flood
  cron_runs), so its "last run" can look old.

### 2026-11-03 — Two plugin formulas that failed on our data (Penny harvest, part 1)
- **Monthly payroll and P&L comparisons mislead until normalised (2026-11-03):** Wave months hold 2–3 paydays (compare per
  payday); `getProfitLoss()` rows can carry liability accounts (GST collected, card payable) — filter codes 4–8 before narrating
  "expenses"; a sign flip or two losses must be said in figures, never as a percentage ("down 308%").
- **"Missing" Stripe payouts that were booked all along (2026-11-03, settlement states):** a single-charge payout is matched
  at import straight to its invoice (bank line type `transfer`, `payment_reference` = `pi_…` or the invoice number, no
  `po_` reference). A matcher that only recognises `po_` references calls those payouts missing. And the fee rows
  ("Payment processing fee — Preauthorized credit STRIPE", type `expense`, positive amount) share the deposit's description:
  filter bank lines by type income/transfer before calling anything a Stripe deposit.
- **A plain "same vendor, same total within 90 days" duplicate rule asked 48 questions**, nearly all $200 fuel prepays and
  $84 Lawnboy loads — amounts the vendor charges every time. Rule now: an amount seen 3+ times for a vendor in the window
  is habitual and never asked about; nothing under $25 is asked (`RepeatAmountFinder::HABIT_COUNT`, `MIN_AMOUNT`). 3 questions
  remained. Signature: a Penny question count that jumps by dozens after a rule change = the rule is matching a habit.
- **stddev ÷ mean of payment lag is not a confidence band for a weekly forecast.** A client who paid 10 days early 26 times
  and 12 days late 3 times scored the 50% cap, the same as a client all over the place; with early payments clamped it got
  worse. Band is now the share of a client's payments more than 7 days off their own median lag
  (`CashFlowForecastService::band()`): 10% for that client, 40–60% for the erratic ones. Never ship a formula's first number
  without the `prod-run.sh` dry run — both of these were caught there, not in tests.
- **The enquiry/first email is not a reply** (same day, Sam's LeadScore): any "engagement" signal must be compared with the
  record's own creation time, or every email-sourced row looks like it "replied today".
## 2026-10-12 — bank balancing lessons (chequing vs Vancity)

- **The bank line says where money came from.** Receipt #384 (Vital Auto $1,711.70) was saved as
  credit_card and posted Cr 2400. The chequing debit was linked to it, which reversed the bank entry, so
  chequing was never credited and a phantom card debt sat on the books. Tim: "no cheques, only debit card".
  Linking a receipt to a bank/card line must make the receipt's payment source match that line, and tell the
  user. `fundingAccountFor()` used to send anything containing "card" to 2400 (a debit card is chequing).
- **Measure the gap the same way every time:** books = SUM(debit−credit) on 1010 to the statement's last
  date; bank = the CSV running balance on that date; leave the +$5,325.33 opening out (waiting on the
  accountant). Vancity changes same-day running balances between exports, so dedupe statement lines on
  (date, amount), keeping the most copies any single file has. Never dedupe on balance.
- **Same-day "deposit and take back" pairs are not payments.** Jan 20 $225.69 and Feb 4 $282.50: a
  "Cheque deposit-branch" credit and a debit with the same wording the same day. Move both to 1100 as
  transfers so they net to zero.
- **Jobber "marked paid later":** a deposit can be days or months before the Jobber payment date, and
  of a different kind (BGC's EFT was marked as an e-Transfer 7 days later). Match by invoice and amount,
  then use the catch-up path. Never require the Jobber date to fall within 3 days.
- **A chargeback after a batch of cheques** (Colyvan, Jul 3 $456.84 + $7.50) usually means one of them
  was a duplicate payment. Pair it with the duplicate as transfers on 1100 and book the fee to bank
  charges. NEVER undo a whole Jobber batch to move one deposit; batches hold many.
- **Debit-marked receipts with no chequing line** are usually card purchases or duplicate captures
  (Home Depot $64.26 ×4). Ask; don't book them to chequing.
- **QuickBooks (the accountant's books)** held $51,948 of A/R at YE2025, about $48K of it pre-2025 and stale.
  2025 itself was clean. Ricole (ricole@sitlim.com) was asked on 2026-10-12 about writing it off and about
  the 2026 opening A/R. Don't open 2026 from the $51,948 until she answers.
- **Colyvan (VR1450) pays through LeapAP.** Invoices go to their LeapAP address with the PDF. Reminders
  without a PDF are rejected there, so send them to the property manager instead.

## 2026-10-12 — Receipt said credit card, the bank line said chequing (Vital Auto #384)
#384 ($1,711.70) was saved as `credit_card` (posted Cr 2400) and then linked to chequing line tx 43028
(Sep 16), which reversed the line's own entry: chequing was never credited and 2400 held a phantom
liability. Also: `fundingAccountFor()` treated anything containing "card" as credit ("debit_card" →
2400), and the receipt parser read "Visa Debit" as a credit card. Fixed: every link goes through
`ReceiptFundingCheck::onLink()` — a clear mismatch sets the method from the line (gate source
`bank_line`, re-posted, activity logged, Penny notice); company card on chequing or cash/cheque on the
card statement is a Penny question, nothing changed. Sweep of all 98 links on 2026-10-12: no others.
**Also found:** a manual link left the receipt's own `accounting_transactions` row (reference_type
'expense') AND the bank line both counted as expenses in single-entry reports — 29 pairs, $3,565.96 in
2026 (journal was fine: matched lines are not posted). Reports now use `AccountingService::countedSql()`.
**Rule:** the statement line decides where money came from; a receipt's method is a claim to check.


## 2026-10-12 — Security audit group C (money)
Now enforced in code — don't undo:
- **A payment email records nothing unless its sender is proven** (exact address + verified DKIM,
  `MailAuth`): unproven Yardi lines are 'medium' and `recordWhenBanked()` skips them; Interac notices
  that are unproven or forwarded are capped at 'medium'; `autoRecordFullyCertain()` and
  `recordWhenBanked()` need `etransfer_notifications.sender_verified = 1` (migration 1340 — until it
  runs nothing auto-records).
- **Stripe disputes and refunds reach the journal** (`StripeEventLedgerService`, migration 1342,
  idempotent per event id): dispute → invoice `dispute_status`, DR 1100 / CR 1010, Kaname emails Tim;
  won → reversed; refund → DR 2160 Customer Deposits / CR 1010 (the invoice is left for a person).
  A late `payment_failed` never overwrites a succeeded payment.
- **Autopay is switched on only by the cardholder entering the card** (SetupIntent, or a payment with
  a NEW card) — never from an invoice link's "use saved card".
- Scanned bank statements OCR through Google Vision or local Tesseract only, never OCR.space.
- AI receipt calls have a daily ceiling (`LlmDailyCap`; ops_settings `llm_daily_cap_<bucket>`).

## 2026-10-13 — Penny read the receipt right, but only her desktop card showed it (Chevron #424)
The reader (Vision text, `line_items_source = 'vision'`) kept two "CRF 0.07" lines and guessed Fuel; Penny's
suggestion #248 read the coffee, two Diet Cokes, the deposit and the CRF ($8.83) and said Meals. The phone receipt
screens showed only the reader's version, so it looked as if Penny had missed the drinks. The same receipt also
read "GST 5.0000 % 0.42" as GST 5.00 (the rate's "5.00", subtotal −2.33): fixed in `extractLabeledTax()`.
**Fixed:** her pending read shows on the iPhone detail and the web/Android modal (`PennyReadService`), "Use Penny's
version" goes through `decide()` (her items replace the reader's), and approval teaches the reader the vendor's
layout (`teachReaderFromPenny()`): this Vision text prints each price ABOVE its name, which the generic pass can't
pair. **Rule:** whatever Penny knows about a receipt is shown wherever that receipt is opened; an accepted
correction of the reader must teach the reader, not only Penny.


## 2026-10-13 — Balance sheet out by twice the GST ITC balance
`ReportingService::buildBalanceSheet()` signed each line by its own normal balance, so 2210 GST/HST Input Tax Credits
(a debit-normal *liability*) was ADDED to liabilities: the sheet showed "does not balance" by $1,021.78 (2 × $510.89)
on production while the trial balance and income statement agreed with journal_lines to the cent. Fixed: lines are
signed by their section (assets debit-positive, liabilities/equity credit-positive). **Rule:** contra accounts are
signed by the statement section they sit in, never by their own normal balance.

## 2026-10-13 — 6850 is two things (FIXED 2026-10-13: code + the 82 old lines moved to 6800)
On production 6850 is named "Meals & Entertainment" (BankDeskService, BankGuidanceService and the bank desk file meals
there), but `StripePayoutService` books Stripe processing fees to 6850 as "Payment Processing Fees". Meals are 50% for
ITCs and income tax (GIFI 8523); card fees are 100% (8716). Until they are split, the GIFI mapping of 6850 is wrong for
one of them. **Rule:** one account number, one meaning — check the chart's name before posting to a code.
- Fixed: `StripePayoutService::feeAccountId()` and `BankImportService::getProcessingFeesAccountId()` use **6800 Bank
  Charges & Fees** and never an account named Meals (`ProcessingFeeAccountTest`). 82 fee lines ($1,028.30, all 2026)
  were on 6850; moved to 6800 with Tim's yes (all 82 re-posted; Meals keeps $370.41 of real meals).

## 2026-10-13 — Rescan kept a $2.61 coffee at subtotal −2.39 (Chevron #355)
Stored at capture with GST 5.00 (the old "GST 5.0000 % 0.12" misread), subtotal −2.39. Rescan re-ran the (fixed)
parser, but Vision printed the amount on the line BELOW "GST 5.0000 %": the split-line pattern didn't allow the space
before "%", so GST was missed, the column fallback read GST 2.61 / subtotal 0.00, and the bare "0.12" pulled the tax
label in as the only line item. The coffee line ("… 1 2.49 2.49P") matched no item pattern. And the rescan only filled
EMPTY form fields, so the bad stored amounts survived every rescan. Penny had never read it (she prepares only some
receipts a day) and the Add Item picker offered Crusher Dust / Road Base (Chevron has no vendor_products, so typing
fell through to all CRM products). **Fixed:** split-line rate with a space; `NAME QTY UNIT TOTAL<flag>` items (flag
required — a tilted photo's rebuilt rows add up by chance); `isTaxOrSummaryLabel()` / `dropTaxLineItems()` on every
pass; `sanitizeReceiptAmounts()` (negative subtotal, tax ≥ total or > 14% → fall back); rescan repairs impossible
stored amounts on open receipts when the read agrees on the total (`amountRepair()`), and re-reads Penny's open read;
"Ask Penny" in the modal; picker = `vendorItemSuggestions()`. **Rule:** an amount that cannot be true is a failed
read, never a value; a re-read must be able to replace a value that cannot be true.


## Same-amount monthly payers swap deposits (2026-10-13)
- Strata BCS4079 pays $262.50 every month. The Oct 8 deposit (for INV-0425, email "invoice 2026 0425") was attached to INV-0366 from the invoice page's amount-and-name list. On 2026-10-12 the Sep 9 deposit (really INV-0366's) was marked "already recorded" against INV-0308, which already had its own Aug 21 deposit. Result: INV-0425 looked unpaid and its card said "claim it" for money already in the bank.
- Fixed by re-linking: Sep 9 → INV-0366, Oct 8 → INV-0425 (+$262.50 income that had been missing).
- Guard: `InvoiceReconciliationService::emailNamesOtherInvoice()` — `attach()` and the bank desk refuse a deposit whose Interac email names a different open invoice by number (override: Record anyway / `$force`).
- Before marking a deposit "already recorded", check the invoice it names doesn't already have its own deposit.
- e-Transfer cards: a same-amount bank credit after the email date shows "probably deposited <date>", not the claim link.

## Transfers to Katrenna = her draws (2026-10-13)
- "Funds transfer … Pay As You Go Chequing (…6912)" (Jul onward) and "FUNDS TRANSFER TO REL #4659904" (Feb–Jun,
  her Vancity membership; once mis-booked INTO GST Reserves 1025) are both Katrenna's.
- "Funds transfer … Pay As You Go Chequing (…6912)" is Katrenna's personal account. The business sends her
  money (no money of hers comes in): these are her **draws**, never an expense. Book to **1302 Shareholder
  loan — Katrenna Marenych** (child of 1300; 15 transfers Feb–Oct, $2,170, moved there 2026-10-13).
- Shareholder loans are kept **per person**: s.15(2) (repay or include within one year after year-end) and
  s.80.4 interest apply per shareholder. The accountant clears a debit balance by salary/dividend at year-end.

## Quiet accounts looked "Not imported" every month (2026-10-13)
- The statements check only knew an account's month was in from its lines. Reserve funds ••6819 has had no
  line since Nov 2025, so every month showed red although each Vancity PDF prints its section ("0.69, no
  activity"); GST Reserves ••6827 went red in any month without an interest line.
- Fixed: the PDF importer records every account section it reads, quiet ones too
  (`BankImportService::statementSections()` → `recordSections()`, table `bank_statement_sections`, migration
  1360; Vancity's page-1 ACCOUNT SUMMARY via `vancitySummary()` gives each account's opening/closing). The
  check (`StatementCoverageService::monthStatus()`) calls such a month **quiet — in, no activity** with its
  balance; a quiet month opening away from the last known balance is a break (`quietSectionBreaks()`).
  Backfill = re-import the monthly PDFs (a statement with nothing new can be recorded on its own).
- Same day: identical lines inside one statement are real (30 Mar 2026 7-Eleven −6.47 / +6.47 / −6.47);
  `orderLines()` drops a line as a copy only when an EARLIER import had at least as many. Breaks and possible
  gaps in closed years (before the business's closed date (`ClosedBooks::openFrom()`), or a later fully locked year) are summed
  into one quiet line ("FY2025 (closed): …"), never listed as alarms.
- **Rule:** "no lines" is not "not imported" — ask the statement what it printed.

## Shareholders' e-Transfers: pay up to Wave net, the rest is loan (Tim, 2026-10-13)
- e-Transfers to Tim or Katrenna are PAY up to that person's Wave net pay for the month; anything beyond goes
  to their own shareholder loan (Tim 1300, Katrenna 1302). WavePayrollImportService does the match once the
  month's Wave "Wage & Tax Report" is imported and approved.
- Built 2026-10-13: the shareholder list is ops_settings `payroll_shareholders` ("Name=code" per line, migration
  1361; `WavePayrollImportService::shareholders()`); each one's sweep is `WavePayrollImportService::sweeps()` and
  `buildEntry()` posts one DR/CR pair per shareholder on their own account. A shortfall (transfers below net) is
  CR their loan — wages still owed to them. Booked months show the entry as posted (journal lines), not rebuilt.
- **Trap found doing it:** half the year's e-Transfers print the name run together —
  "ETRANSFERDEBIT(TIMSCHOFIELD)", "ETRANSFERDEBIT(KATRENNAMARENYCH)" (Jan–Feb, Jun). Word-based name matching
  (`nameMatches()`, `ShareholderAccountService::isFromShareholder()`) never saw them; both now also match
  FIRSTLAST with the letters joined. Her "Funds transfer … Pay As You Go Chequing" and "FUNDS TRANSFER TO REL
  #4659904" lines carry no name and are never matched as pay.

## Two Visa cards (Tim, 2026-10-13)
- Vancity Visa …9843 = the BUSINESS card (Credit Card Payable 2400; statements imported there).
- Vancity Visa …1023 = Tim's PERSONAL card. A payment to it from business chequing is a draw → 1300 (the Jul 31
  $1,800 moved there). Never import its statements into 2400; only its business charges (e.g. Wave payroll fees)
  are booked, as paid by Tim (owed back to him).
- The business account usually makes TWO Visa auto-payments a month (~$82 and a larger one) — find out which card
  each belongs to before booking both to 2400.

## Business Visa ••4701 is mostly personal (Tim, 2026-10-13)
- Business on 4701: Wave payroll fees (6800), Apple iCloud/email (Office/Admin), Anthropic/Claude (software).
- Personal → 1300: Netflix, Gold's Gym, HelloFresh, ClassPass, Ergatta, WTPLUS, ElevenLabs, Scribd, restaurants/
  groceries, AND the card's interest and overlimit fees (Tim: personal). 2026 moved: 46 lines $1,760.06 + interest/fees.
- A card statement's own "PAYMENT RECEIVED"/"AUTOMATIC PAYMENT" line is the payoff — never a charge.
- Other cards: Visa …3176 (seen on a Shell receipt), TD 0937/5276/2735 — Tim's personal; only business charges book,
  as owner_paid.

## Silent catch around a journal post (2026-10-13)
- `StripePayoutService::apply` built `LedgerSyncService` with one argument; the TypeError was caught and logged, so
  every fee booked at payout time reached `accounting_transactions` but not the journal. Fixed same day.
- Fable's review found the family; all fixed and deployed 2026-10-13 (Part A of
  `docs/plans/2026-10-13-ledger-silent-failures.md`):
  - nightly sync counted real failures as "skipped" → now `LedgerSyncService::noteFailure()` names each
    (source, id, reason) and `AccountingService::journalProblem()` makes the cron a warning; a closed year
    (`LedgerSyncService::isExpectedSkip()`) is the only quiet skip. A replay on production found 0 failures today.
  - `BankLineMoveService::move()` is all-or-nothing; inside a caller's transaction a failure throws.
  - Deleting a posted receipt is refused if its entry can't be reversed (`ExpenseGateHooks::unpost(..., strict)`).
  - Receipt edits inside a caller's transaction (Penny's card) re-post at once — the "nightly repost" never existed.
  - Undoing an import / removing a duplicate line reverses its entries (`BankImportService::reverseJournalForLines()`).
  - On a card statement a line the parser called a charge ("GOOGLE *PAYMENT") is never a payoff.
- **Rule:** see operating-rules "A books write lands in both places or neither".

## Owner pay is fixed: $2,310.56 per Wave payday (2026-10-13)
- Wave Jan–Sep 2026: Tim $56,392 gross / 19 paydays → net exactly $2,310.56 (fed $344.80, BC $144.05, CPP $168.59
  per payday). Through Oct 8 he took $53,708.01 by e-Transfer against $46,211.20 for 20 paydays: **$7,496.81 is a
  draw → 1300**. Every one of those transfers is still on 5100 until the Wave months are imported.
- Two $2,310.56 transfers on consecutive days (Oct 7, Oct 8) were catch-up, not a mistake — count paydays vs
  transfers for the period before calling one a duplicate.

## A same-amount payer's deposit marked against the wrong month (Alex Shi Ke Wang, 2026-10-13)
- Pays $378.16 monthly. The Sep 2 deposit was marked "already recorded = INV-0303" (paid by the Aug 1 deposit);
  then the Oct 7 Interac notice was recorded against INV-0361 AND the Oct 7 bank line against INV-0420. Cash total
  right, dates a month off. Fixed: Sep 2 → INV-0361 (re-dated), notice → INV-0420.
- **Rule:** for a same-amount monthly payer, "already recorded" only against the invoice dated for that deposit's
  month, after checking no other deposit pays it (same family as Strata BCS4079 above).

## Payments can't charge twice any more (2026-10-13, from Fable's invoicing review)
- One rule for "could the card have been charged?": `StripeErrorRules` (`canForgetIntent()`: only `resource_missing`;
  `chargeOutcomeUnknown()`: lost connection, Stripe 5xx, unknown error, idempotency clash).
  - Customer pay page: any other error → "try again in a minute", never a second PaymentIntent.
  - Autopay: an unknown outcome is never auto-retried (`failure_code = 'api_unknown'`, staff email: check Stripe first).
- Webhook re-reads `stripe_payments` FOR UPDATE inside its transaction (a redelivered part payment counted once).
- A card payment on an invoice already paid another way → activity `stripe_overpayment` → Kaname urgent alert
  ("probably paid twice — refund?"). Penny never refunds by herself.
- Client credit applies inside one locked transaction with its journal entry (`ClientCreditService::applyToInvoice()`).
  Still Tim's choice: apply credit automatically before autopay (the portal already says it does).

## The cheque writer isn't the client (Kanco for Beedie Development, 2026-10-13)
- Cheques and EFTs recorded before their deposit now auto-link like e-Transfers
  (`InvoiceReconciliationService::LINKABLE_METHODS`), same payer + exact sum only.
- Kanco's $683.56 cheque paid four Beedie Development / Cambridge Apartments invoices: the bank memo names the
  cheque writer, the invoices name the client, so the payer check (rightly) refused. Linked by hand from Tim's
  payment note. **Rule:** a property manager or parent company may write the cheque — link by the payment note and
  exact sum, never by name similarity; a remembered payer alias (Kanco → Beedie) is future work.

## Month-ends ignored another account's line (2026-10-13)
- `BankBalanceCheckService::statementBalances()` now reads only the main account's track
  (`StatementCoverageService::walkChain()` returns `track_of` / `main`). Chequing Mar–May had read a GST Reserves
  interest balance ($8.59) as its month-end — drift showed +$18.6K; now −$585 / −$1,733 / +$779 (real, still open).

## Interac money the CRM never sees (2026-10-14)
- Autodeposit for the business stopped on 2026-06-12 (Interac text: "Your Autodeposit registration is no longer
  active"), so transfers since then arrive as "claim your money" and wait (Kamaljeet: Sep 9 → claimed Sep 23).
  Re-registering is Tim's (online banking).
- Interac emails go to whatever address the client typed: Joseph Gallentine's $65 (Sep 17) reached no mailbox the
  CRM reads. The bank line names OUR business ("e-Transfer credit … MOWOLOGY LAWNS AND LANDSCAPES LTD"), so the
  payer is often in no record at all — except Tim's banking app and Interac's alert texts (short code 100001,
  "NAME sent you money", no amount). Bridge 1.1 sends those names to the CRM (needs Text Message Forwarding on the
  iMac); Penny shows them on the deposit card. Some alerts are personal money (Gary Hughes 2026-06-06) — a hint only.
- Bank names ≠ CRM names: "Joe Gal" was JOSEPH GALLENTINE (renamed 2026-10-14). $65 for a $63 invoice was a $2 tip
  (no GST: a voluntary tip is not consideration).
- `invoices.payment_method` has no 'account_credit' on production (migration 1102's enum step never ran; prod is
  non-strict, so 5 credit-paid invoices hold ''). Run its runner page.
- **An overpayment is credit, not income** (2026-10-14, Alberta 3025 Strata paid INV-0251 twice in a $165.38
  e-Transfer). Keep it with "Keep $X as credit" (`EtransferInboxService::creditRest()` →
  `ClientCreditService::addOverpayment()`): DR 1010 / CR 2160 on the day it came, linked to the e-Transfer, so its
  bank line settles as a transfer (`InvoiceReconciliationService::allocatedTotal()` counts it). Never leave the rest
  unassigned and link the deposit — the leftover reads as income. Refunds are Tim's to send.
- **Interac changed its email layout in Oct 2026**: "Message:" sits inside the Transfer Details box, before "Date:".
  The old reader stored no memo, so nothing knew which invoice was paid and reminders could chase it.
- **Chasing pauses while a payment is on the way**: `PaymentOnTheWay::sql()` is the one check for reminders, the
  overdue flip, automations and autopay. Compare invoice numbers in one collation (prod mixes 0900_ai_ci and
  general_ci; a raw compare is an SQL error that stops the cron).

## Chequing $504 below the bank: receipts and their bank line both took the money (2026-10-15)
- **Signature:** the statements check shows a gap that the "others" list explains — approved receipts paid by
  debit, posted DR expense / CR 1010, while the very same purchase's bank line (same vendor, amount, day) sat
  unlinked and posted its own CR 1010. Nine of them (Feb–Sep) made $370 of the gap; two more were duplicates:
  the same Chevron receipt scanned again in August (#309, #319) and linked to the bank line, while the
  originals (#165, #166) were approved later and posted on their own.
- **Also:** a receipt saved at the misread amount ($9.52) and linked to a $10.00 line keeps the line's own
  entry too (retirement needs the amounts to agree) — fix the receipt total and the sync retires the line.
- **Rule:** before approving a receipt, link its bank line (Find Match); for a duplicate pair keep the
  original, move the link to it, reject the copy (the reject reverses its entry). Measure the effect with
  `StatementBooksCheckService::check()` per month: gap = others − missing, where "missing" lines (never
  imported) are covered by receipts on purpose.
- **Card statement sections** imported before the closing-balance parser fix had `closing_balance` NULL; filled
  from the PDFs / the next statement's opening on 2026-10-15. `BankBalanceCheckService::report()` still shows
  one bogus card month (statement 5) — its card statements need fixing; check 2400 directly against closings.

## Personal purchases claimed GST (fixed 2026-10-19)
`buildExpenseEntry` claimed the full GST on every receipt whatever its account, so a Personal receipt (posted to
1300 Due from Shareholder) still debited 2210 — GST back on a non-business purchase — and the GST return listed
it. Now no ITC on any 1300–1309 account (whole receipt + split shares), the return and the desk drop unsplit
Personal receipts, and Personal always posts to a shareholder account, never the category map. Production had
no posted Personal receipt, so nothing was reposted. Don't confuse with `owner_paid` (a BUSINESS purchase paid
personally: funded by 1300, keeps its GST credit).

## Chequing $973 under the bank: approved receipts booked twice with their unlinked bank lines (2026-10-20)
A receipt books its purchase (CR 1010) when approved; its bank line ALSO books it unless linked (then the line's entry
is retired). Receipts approved without a link, a duplicate receipt (#281 = #164), a total read as the taxes (#337 $1.03 vs
$11.53) and a line linked to a REJECTED copy (#44 → #124) each double- or zero-booked a purchase. Fixed + approval now links
the one exact line. Also: the repost tool must never "fix" 1015/1016 holding-account lines (its old plan would have moved
152 of them and booked $36,390 of deposits as income), and a receipt category must never take a revenue account
(4900 "Other Services" aliases the service type 'other' — 3 receipts were income). Feb's −$80: Home Depot #7 $64.26 is
marked debit but no statement line has it (paid another way — ask Tim).


## A GST number names the operator, not the brand (2026-11-04)
A McDonald's inside an Esso station printed the station franchisee's GST/HST number (841236417RT0001), the same one the
Esso vendor carries. Linking receipts to vendors by GST number alone would file that McDonald's under Esso, and old
"R" numbers on gas-station receipts belong to the dealer, so different Esso stations print different numbers.
**Rule:** a GST number may confirm a vendor the name already points to, or pick between candidates; it never
assigns a vendor on its own. A vendor record keeps the first number seen (empty fields only); franchises legitimately
show several.

## A column check with a placeholder turns a feature off (2026-11-04)
`SHOW COLUMNS ... LIKE ?` fails under native prepares (production), the try/catch answers "column missing", and the
feature quietly never runs (vendor commons link, header-layout lessons). Quote the value instead. Verify any
"skip when the migration hasn't run" guard on production with a prod-run preview, not only in SQLite tests.

## 2026-11-06 — a summary-label rule ate real deposit items; a heading carried a price
Adding a bare `DEPOSIT` to `isTaxOrSummaryLabel()` (meant for a weigh ticket's `Deposit: $0.00`) dropped the
bottle-deposit items the reader names "Deposit" on four Chevron receipts; treating a lone `AMOUNT` as a heading
dropped a taxi's fare line ("Amount 21.75"). **Signature:** a replay where a change fixes many receipts and quietly
breaks a few. **Rule:** every reader change is replayed on the stored receipts (gains AND breaks) before it ships;
labels match only with their colon (`Deposit:`), and a heading word is dropped only when it can't be an item name.

### 2026-11-06 — The AI read the items right and was thrown away: the gate's subtotal was the rules' misread
Backtest of the line-item AI step on 21 receipts whose items don't add up: on 6 of the 12 rejections the AI's items summed
exactly to the amount Tim approved (Shell #518 36.99, Vital Auto #384 1,528.30, London Drugs #382 581.48…), but
`validateLlmLineItems()` compares them with `parseReceiptText()`'s subtotal, which was wrong (35.23, 1.52, 610.55). Chevron
fails by exactly its bottle deposits (excluded by the prompt, included in the printed subtotal). Sending the photo changed
no verdict. **Rule:** before blaming the reader for a `sum_mismatch`, check the reference subtotal against the printed one.

### 2026-11-06 — GST invented on GST-free receipts (City of Vancouver landfill)
The parser guessed "5% GST inside the total" for any receipt with no GST line: Tim's $41.00 landfill ticket read $39.05 + $1.95
GST, and approved entry #63 claims $2.38 GST on a $50 ticket. Landfill tipping fees carry no GST. **Rule:** a receipt that
names no tax anywhere charged none (`receiptPrintsNoTax()`); the 5% guess runs only when the receipt names a tax.


## 2026-11-06 — day/month order: a Home Depot 12/02/25 read as 2 December
`extractDate()` assumed month first for any a/b/yy with both ≤ 12. Home Depot (Canada) prints day first (26/02/26,
19/02/26); receipt #535 "12/02/25" was 12 Feb 2025, and #260 "06/05/25" (6 May) had been approved as 5 June.
**Rule now:** `receiptDateOrder()` takes the order from any other real date on the receipt (a return-by date with a
13–31; product codes like 10-20-10 never vote); else the vendor's learned `date_order` lesson; else month first. An
approved date teaches the vendor's order only when the person changed it — keeping the reader's guess is not proof.

### 2026-11-06 — 2025 receipts called "duplicates" without checking; the rule is file + trace
Tim photographed 2025 receipts and Claude called them duplicate drafts. None had been booked; four matched 2025 bank
lines exactly. **Rule (Tim):** a receipt dated in a closed year is stored and traced to its 2025 bank line —
`ExpenseApprovalService::fileAsBooked()` then `BankImportService::attachExpenseMatch()` (correct a misread total first;
the link refuses unequal amounts). Never approved as a new expense; never called a duplicate until both expenses and
bank lines were searched. A 2025 receipt with no bank line (#535 Home Depot $10.04) is a question for Tim.

### 2026-11-06 — "G.S.T." / "P.S.T." with dots were not tax lines to the reader
Northwest Landscape #537 printed G.S.T. 4.53 and P.S.T. 6.34; the reader saw no GST line and guessed 5% of the total
(4.83, no PST). `parseReceiptText()` now reads dotted labels as GST/PST/HST (replay: 6 fixed, none worse).

### 2026-11-06 — Lordco read as Costco: the commons learned a vendor's phone from a mis-filed receipt
A Lordco receipt saved as Costco (Oct 24) taught the vendor commons Lordco's phone and lordco.com under "Costco"; a commons
phone match (95) then beat everything, so every Lordco receipt read as Costco — and a local "Lordco" vendor did not help.
**Rule:** a phone / web domain from the paper belongs to a vendor only when the paper names that vendor
(`VendorIdentity::namedOnPaper`), both for matching (`kbResolveVendorFromOcr`) and learning (`publishLesson`). A GST number
match stays trusted. Fix the system, not the receipt: hand corrections teach nothing (Tim, 2026-11-06).


## 2026-11-06 — "net of fee" given to cheques and e-Transfers on the invoices list
`scoreDeposit()` allowed a 0–6.5% shortfall as a card fee on any deposit. Only processors keep a fee: VML's $1,195.36 cheque
was offered for VCHA's $1,235.44 invoices and a $378.16 e-Transfer for Obsidian's $399. Now only Stripe/unnamed payouts
(`InvoiceReconciliationService::mayCarryFee()`). Also: production's copy of this service carried Yardi remittance evidence
(`mismatch`, `evidence`) that was in no branch — pull and `cmp` before editing it.

## 2026-11-08 — the capture review: filing took an expense out of the books on one bank line's word
The automatic 2025 filing rested on the reader's date plus one bank line at the same amount, the evidence `linkBank()` uses after
a person has approved. Here it removes the expense with no one looking. One approved receipt in 95 had 2026 read as 2025, and 11 of
263 approved receipts found a unique stranger line a year back. **Rule:** line within 3 days and dated in the closed year, not cash,
no doubts (`ClosedYearReceiptTrace::doubts`); `ops_settings closed_year_autofile` defaults to `propose` (Penny's one-tap
`file_closed_year` question, web card only so far); `auto` still asks about anything doubtful and leaves a notice with Undo.
Do not require the vendor name for everything: only 112 of 253 real links name it. `DATE_UNREADABLE` can't gate this: every
backlog receipt carries it.

## 2026-11-08 — a phone number named the vendor on the local list too
The Lordco/Costco fix guarded the commons only. A vendor's phone printed on another shop's receipt (97 cases where the paper didn't
name that vendor and the approved vendor was another, 4 where it was the right one) outscored a printed name. `matchVendorFromOcr`
now needs `namedOnPaper`; intake no longer back-fills phone or website (`VendorDetailsService::fillFromReceipt` does, after a person confirms).

## 2026-11-08 — iPhone queue: a 4xx deleted the photo
Any 4xx counted as the server's answer about the photo and the file was removed, so a hosting 403/404 or a full disk (PHP answers 400)
could empty the whole queue. **Rule:** only the app's own 413/415 are refusals, and a refusal keeps the photo for Try again / Discard.

## QuickBooks payments for other businesses (2026-11-09)

- `invoices.payment_method` is an ENUM without `quickbooks`, and Mowology already has 9 blank values in it, so changing the ENUM can fail. `QboClientPayService` passes `'other'` to `applyAllocation()` and then sets `invoice_payment_allocations.method` (a VARCHAR) to `quickbooks`.
- Never compare QuickBooks' paid amount with `invoices.amount_paid`. Account credit is in `amount_paid` but not in QuickBooks. Compare with the payments linked in `qbo_links`.
- QuickBooks returns `InvoiceLink` even with online payment off, and that page cannot take a payment. Show it only when the invoice reads back with online payment allowed (`QboClientPayService::payUrl`).
- Total minus Balance also falls for a QuickBooks credit memo, which would be recorded as a payment. Ittai originates these invoices, so credit memos belong in Ittai.
- A `prod-run` preview that touches QuickBooks can renew its sign-in and then roll the new token back. Use `--commit`, and never `return` from a snippet (nothing prints).

## The flow line and the month's books (2026-11-10)

- A month's books-against-bank difference is CUMULATIVE (books minus bank at month end), so a gap born in January shows on every later month. Mark a figure equal to the month before as carried; never ask about it again as a new gap (`PennyMonthJobAdapter::monthDiscs()` / `askMonth()`).
- Sorting bank lines (Approve moves a line between expense accounts) clears the "lines to sort" blocker but never moves the bank balance: a month with $0 lines left can still be off the bank. The strip's resting caption is "Nothing to decide", never "all clear".
- `accounting_transactions.bank_account` is empty on bank imports. The account a line came out of is the 1010/1020/1025/2400 side of its journal entry (`journal_entries` source `bank_import`, live: `reversed_by_entry_id IS NULL AND status = 'posted'`).
- "Keep it" on the Bank card files a `bank_line_reviews` row, which removes the line from the waiting queue: it counts as sorted without a category change.
- January 2026 chequing sits $7.01 above the bank because filed FY2025 cash ($11,017.00) is $7.01 above the Dec 31 statements ($11,009.99 = 1010 2,679.92 + 1025 8,329.38 + 1020 0.69; the card is not cash). It is question 7 for Ricole, not a bug in the importer: only she can say whether a Jan 1 correcting entry may be posted. Measured 2026-11-10.
- Nothing goes to Ricole until Tim says so (held since 2026-10-13); the in-app list (`accountant_questions`) is where questions wait, and it is hidden from the accountant's own login.


### Linking a closed-year receipt to a bank line moves the month off the bank (2026-11-10)
- University Landscapers $157.50: the Jan 20 2026 e-Transfer debit matched receipt #474 dated Dec 30 2025 (FY2025: filed, locked, receipts there are never booked again, so it has NO journal entry). `BankDeskService::decide()` with an `expense_id` calls `move()` with `journal = false`, which reverses the line's own entry on the promise that the receipt's entry stands in for it. Here there is none: January's chequing books went from +$7.01 to +$164.51 over the bank (all later months shifted by the same $157.50).
- **Rule:** never link a bank line to a receipt dated before the ledger's first month (`PennyMonthJobAdapter::withoutClosedYearReceipts()` keeps such lines off the flow line). The Bank card still offers it: check the receipt date first. The right treatment of a Jan payment for a Dec 30 bill is to settle the payable (Dr 2000 Accounts Payable / Cr 1010), if the bill is in the filed A/P — confirm with the accountant.

### Merchant matching on bank lines (2026-11-10)
- `BankImportService::descriptionKey()` strips any token with 5+ digits, so `DAIRYQUEEN27339VANCOUVERBCCA` and `SHELLC01018…` both become `pointofsale` and every card purchase matches every other. Use `BankLineEvidence::stem()` for "what has this payee been filed as". Run any new evidence on real lines read-only before it ships (that is how this was found).
- The `vendors` table holds receipt-OCR fragments as names/aliases ("STORE #: 43016", "SANS", "pnty", "city of"). Match a vendor only at the start of the merchant text, names 4+ letters, aliases 8+ (`BankLineEvidence::vendorFor()`).
- Bank-line presses must say everything they do: Approve on a found receipt also links it and reverses the line's own entry (`BankDeskService::decide`), so the button reads "+ link receipt".


## 2026-11-19 — "vendor doesn't charge PST" lives on the vendor, not in the parser
A review screen that nags "PST is missing" for a vendor that never charges it (City of Vancouver landfill) is fixed with the vendor's `pst_exempt` flag (migration 1459), beside `gst_exempt`; `applyVendorPstExempt()` zeroes PST at intake. Emailed-receipt paths (`ReceiptInboxService`, `ReceiptInboxRereadService`) do not read it yet.

### Split PST and unbilled-contract cover (2026-11-16)
- `ExpenseSplitService::allocate()`: a line the owner marked `pst_taxable=false` must never carry PST. Before, with no line marked true the printed-PST inference ran over every line, so the "off" line could still get PST. Explicit false removes the line from the inference.
- `UnbilledVisitService::contractCovers()`: an active seasonal/annual/custom contract covers a visit with no invoice only when the visit is under a year old. Older visits with no invoice are `contract_gap`, whatever the contract's status today.

### One closed date per business (2026-11-27)
- **Where it lives:** `ClosedBooks::before($db)` (`app/Modules/Expenses/Services/ClosedBooks.php`) = the later of ops_settings `books_closed_before` and the day after a fully locked year (`accounting_periods`); null = nothing closed (a late filer books any year). Mowology's setting is written by the prod-run snippet `scripts/snippets/set-books-closed-before-mowology.php`, never by a migration (migrations reach every business).
- **Every reader asks it:** the receipt gate, `ExpenseApprovalService::fileAsBooked`, `ClosedYearReceiptTrace`, `PennyReceiptJobAdapter`, the ledger's refusal (`LedgerService::closedBefore()`), `ReceiptBankCheck`, the web "File it" button (server flag `in_closed_period`). Month close and statement coverage start at the business's OWN first month (`ClosedBooks::openFrom()`), never a constant. A test (`ClosedBooksNoLiteralTest`) fails when a file outside the resolver carries the date.
- **Never lift only the gate:** the ledger refuses too, and the nightly sync counts that refusal as an expected skip (receipt "approved", never booked, `errors: 0`). Proof for any change here: golden replay (`scripts/closed-books/build-proof.py golden`) identical on Mowology, and the fresh-tenant run (`... fresh`) posts a 2025-04-07 entry.
- **Wording:** one function (`ClosedBooks::refusal()` / `filedReason()`); the refusal carries the JSON code `closed_period` so a phone can offer "File for the record". "Already in the books" is said only when a bank line was traced.
