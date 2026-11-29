# Receipt photos and AI: privacy notice (DRAFT 2026-11-28, not published)

Status: draft for Tim. Not legal advice: have someone who knows Canadian privacy law (PIPEDA, and BC's PIPA for BC businesses)
read it before it ships. Every claim marked [VERIFY] must be re-checked on the day it is published.

## 1. Short notice (Tim, 2026-11-28: NOT a pop-up, nothing in the way of capture). It sits behind a small link at the foot of Penny's page, 'How Penny reads your receipts', always there; nothing is shown before the first receipt.

**How Penny reads your receipts**

When you photograph a receipt, the photo is sent securely to two services that read it for us:

- **Google** reads the printed text.
- **Anthropic** runs an AI that picks out the vendor, date, amounts and items.

They process it outside Canada, including in the United States. They may not use your receipt photos to train their AI models [VERIFY: Anthropic Commercial Terms, section B, effective 17 Jun 2025; Google Cloud Vision data-usage page].
Anthropic deletes what it receives within 30 days, unless the law or a safety check requires longer [VERIFY: Anthropic privacy centre, "How long do you store my organization's data?", 1 Jul 2026]. Google does not keep the photo after reading it [VERIFY: Google Cloud Vision data-usage page, undated].

Your receipt photos and what Penny reads from them are stored in Canada on our servers.

Penny is an AI and can be wrong. Check the amounts and the date before you file. If something looks wrong, tell Penny and she learns.

You can ask us to delete your receipts at any time: [contact].

[ Close ]   [ Privacy page ]

## 2. Long form (privacy page, replaces the third-party table and the "All data is stored in Canada" line)

Third-party services that see receipt photos:

| Service | Purpose | What it receives | Where | Kept for |
|---|---|---|---|---|
| Google Cloud Vision | Reads the printed text on a receipt photo | The receipt photo | Processed outside Canada, including the US [VERIFY region: Google's Vision page does not state one; its general Data Processing Addendum allows any country where Google operates] | Not kept after reading; request logs kept to run the service and prevent abuse [VERIFY] |
| Anthropic (Claude API) | AI reads the photo and text to find the vendor, date, amounts and items | The receipt photo and the text read from it | Processed in the United States [VERIFY: Anthropic's API page does not state a region] | Deleted within 30 days by default; up to 2 years if flagged for a safety review [VERIFY] |

Replace "All data is stored in Canada" with: "Your account data, receipt photos and the records Penny keeps are stored on servers in Canada.
Receipt photos are also sent to the services above for reading, and they process them outside Canada while they do."

What we do not do: we do not sell your receipts, and we do not allow the services above to train their models on them.
We use your own confirmed corrections to improve how Penny reads your future receipts. Vendor facts that are public
(a store's name, its tax number and its usual category) may be shared with other businesses on Ittai to help them; your amounts, receipts and photos are never shared.

## 2b. Terms sentence (one line, added to the terms accepted at sign-up; no new screen)

"Receipt photos are read by third-party AI services that may process them outside Canada. See our privacy page for who and where."

Minimum to publish: the corrected 'stored in Canada' line, the two table rows, and this sentence. The in-app link above is a courtesy, not a gate.

## 3. Points to settle before publishing

1. Confirm Anthropic's region and retention for the API account actually in use (the page read on 2026-11-28 did not state a region).
2. Confirm that Google Cloud Vision is the only Google service receiving photos (not Document AI or Gemini).
3. Decide whether to offer a per-business switch "Read receipts without AI" (the photo reader's engine setting can already fall back to the old reader; that one still sends the photo to Google).
4. Clients' own terms: Sam and Claudia accept the one-line terms sentence during onboarding (the existing terms step), with the date and version stored. No separate notice screen.
5. Review the shared-vendor sentence: it matches how the vendor knowledge commons works today (only public vendor facts: name, tax number, phone, category, receipt layout).
6. Dext (checked 2026-11-28) discloses its AI providers and US transfers only in the sub-processor table of its data processing agreement, and its homepage says "stored in the EU", which that agreement contradicts. Do not copy that: say it plainly in the app, up front.
