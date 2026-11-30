# Polish report: default invoice wording for new Ittai tenants (2026-11-30)
Audience / platform / business: a tenant's customers (strata, property managers, homeowners) / invoice PDF + email / Ittai tenants (Claudia's rehearsal business first)
Commit or version reviewed: copy only, nothing built yet (branch claude/invoice-brand-bench @ 07edb2bd3 for the template it will sit in)
Specialists run: draft, pip-decks-tactics, copywriting (Chief, 25 checks), polish; penny-bc-bookkeeping and regions for the money lines

## Cards used
- Weird Or Normal? (Brand Tactics): an invoice is a Normal job. Reassuring, familiar, nothing clever.
- Hero & Guide (Storyteller Tactics): the customer is the hero, the business is the guide whose gift is an easy next step. The top line is about their invoice, not our gratitude.
- Leave it Out! (Storyteller Tactics): cut what the layout already says (company line, GST number, due date, a second thank-you).

## Final default wording
| Field | Text |
|---|---|
| Message at top | Your invoice is below. Thank you for your business. |
| How to pay: e-Transfer + cheque | Pay by Interac e-Transfer to {email}, or by cheque payable to {Business}. Put the invoice number in the e-Transfer message. |
| How to pay: e-Transfer only | Pay by Interac e-Transfer to {email}. Put the invoice number in the message. |
| How to pay: cheque only | Make your cheque payable to {Business}. Write the invoice number on it. |
| Cash added | Cash is also welcome. |
| Nothing chosen | Call {phone} and we will arrange payment. (No phone: Reply to the email this came with.) |
| Terms | Payment is due on the date shown. If that date won't work, tell us before it passes. |
| Footer | Questions about this invoice? Call {phone} or email {email}. (One contact missing: use the other.) |

Never offered: card payment (Ittai takes none). Not included by default: late fees or interest (the owner's and their accountant's call).

## Hints beside each field (shown only when the owner edits)
- No way to pay: "Tell customers how to pay. It saves them a call."
- No phone and no email anywhere: "Add a phone number or email so customers can reach you."
- Over about 60 words: "Keep this short. Customers look for the amount and due date first."
- Capitals or exclamation marks: "Plain wording reads as more professional."
- Registered for GST, no number set: "Add your GST number. Business customers need it to claim GST back." ⚑

| Stage | Verdict | Findings |
|---|---|---|
| 1 Fit | PASS | Normal, not weird. Reader first (Hero & Guide). |
| 2 Truth | ⚑ | GST hint rests on CRA GST/HST Memo 8-4 (regions file marks it Research); confirm with Sit Lim. e-Transfer address: RESOLVED (Tim, 2026-11-30): ask the owner. When they pick e-Transfer, ask "Which email receives your e-Transfers?", pre-filled with the business email and editable. No address given means the e-Transfer line is left out and the how-to-pay line falls back to "Call {phone}...". Needs one new setting (e.g. etransfer_email) and one onboarding/Settings question. |
| 3 Words | FIX applied | Top message led with "Thank you for choosing {Business}" (company as subject): rewritten reader-first. "Call us before it passes" read as an order: now "tell us". Cheque line gained "Write the invoice number on it". Hint 1 lost "It saves a phone call" (ours) for "It saves them a call" (theirs). One thank-you only (template drops a second). No exclamation marks, no "please". |
| 4 Use | PASS | Defaults are real text the owner can edit (Tesler: the system absorbs the work); hints appear on edit, not on load. |
| 5 Look and feel | n/a | Text only; colours come from the tenant brand. |
| 6 Safe and robust | PASS | No URLs, no crew names, no financial or tax advice, values escaped by the template (nl2br of esc). Mowology's own fields are not touched. |
| 7 Real people | prepared | Show an invoice for 5 seconds. Ask "How much is due, by when, and how would you pay it?" and "Who is it from?" Five real customers of a trade business, not friends. |
| 8 Ship | Tim: pending | Approve the wording. |

Chief verdict: SHIP, 4 lines rewritten.
Not checked: not read aloud to owners; not rendered on a real invoice yet (that is the next build step).

## The e-Transfer address is a one-screen question (Tim, 2026-11-30: "a big deal")
Its own question in onboarding and in Settings, never a field among others. It slides up as a sheet from the bottom (Tim, 2026-11-30), over the screen the owner is on: one question, one input, one button. On the web it is the same panel sliding up. Use the existing Ittai v1.2 sheet pattern and motion tokens; the slide, dismiss and keyboard-open behaviour are checked on the real build, not a mock (polish stage 5), and field mode and dark are checked too.
- Title: "Where should customers send e-Transfers?" One line under it: "This email goes on every invoice. A mistake sends money to the wrong place."
- The input is pre-filled with the business email and shows the address large, so a typo is easy to see. Basic format check; no other validation.
- Buttons: "Use this address" (primary), "Customers will call me instead" (secondary: no e-Transfer line is printed).
- No money moves and no banking details are asked for, only an email address. (Penny's rule 3.)
- Changing it later is the risky case, because a changed address redirects customer payments. Changing it asks the owner to confirm, writes who changed it and when, and emails the previous business address. (Decision for Tim: this confirm-and-notify step.)
- Every platform the same: CRM, iPhone and Android in the same job (memory: design decisions reach native Android too).
