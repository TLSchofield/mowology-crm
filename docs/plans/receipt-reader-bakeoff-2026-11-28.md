# Receipt reader bake-off — 2026-11-28

Aggregate numbers only. No vendor names, no amounts per receipt. Raw per-receipt results are in `~/.mowology-corpus/` (outside git, never given to Codex).

**Question:** which engine should read a receipt first? Tim: "I want the best receipt reader possible."
**Method:** replay every owner-approved receipt (status approved/forwarded, stored Vision OCR text, photo still on prod) through each reader and score each field against the owner-approved values. 317 receipts, 269 of them with a confirmed vendor. Prod was read-only throughout (`scripts/prod-run.sh` previews, rolled back). The API key never left the server; Tim approved sending his own approved receipt photos to the model provider for this one comparison.

**Spend:** about $6.5 of the $10 cap, summed from the API's own token counts at list price (see Unverified). The shared ledger file over-counts because parallel runs raced on it; the sum of per-run costs is the figure used here.

## 1. The scoreboard

Reusable. `scripts/receipt-reader-scoreboard.php <corpus-v2.json> [--candidate run.json]` scores any reader; the corpus comes from `scripts/receipt-corpus-export-v2.php`; `scripts/receipt-reader-report-tables.php` prints these tables. Header money and date rules are the nightly scorecard's own (`ReceiptParserScoreService::truthOf/sameValue`, ±1 cent); the current reader's total score (74.1%) matches the nightly figure.

Fields: vendor (name match against the approved vendor name or aliases), vendor resolved (name, or the printed GST number or phone is the approved vendor's), date, subtotal, GST, PST, total, payment method (counted only where the reader committed to an answer), line items adding up to the approved subtotal, the vendor's GST number where it is printed.

## 2. Results on all 317 approved receipts

| reader | vendor | vendor resolved | date | subtotal | GST | PST | total | line items add up | all 5 header fields right | seconds / receipt (median) | USD / receipt |
|---|---|---|---|---|---|---|---|---|---|---|---|
| (a) current: Vision text → parser rules | 56% | 88% | 85% | 55% | 72% | 81% | **74%** | 32% | 49% | 0.001 | $0 |
| (b) Haiku 5.5 reads the **photo** | 91% | 94% | 91% | 73% | 94% | 92% | **96%** | 61% | 64% | 6.2 (p90 12) | **$0.0007** |
| (b) Sonnet 5.5 reads the **photo** | 92% | 95% | 91% | 77% | 95% | 92% | **96%** | 63% | 68% | 2.6 (p90 4.4) | $0.0091 |
| (c) Haiku 5.5 reads the stored **Vision text** | 88% | 94% | 88% | 61% | 87% | 90% | 91% | 51% | 56% | 2.4 | $0.0004 |
| (c) Sonnet 5.5 reads the stored **Vision text** | 90% | 95% | 87% | 61% | 85% | 89% | 88% | 54% | 57% | 1.9 | $0.0053 |

Notes:
- Reading the photo beats reading the OCR text with the same model: the model sees which price sits beside which name and does not inherit the OCR's reading-order mistakes. Haiku on the photo is the cheapest way to get the best total.
- Haiku and Sonnet tie on total (96%). Sonnet is faster (about 2.6 s vs 6.2 s) and slightly better on subtotal and line items, for about 13 times the cost.
- Vendor "name" for the current reader is the parser's header hint after merging the vendor branch that was deployed today (56.5% on my fuzzy match; the vendor branch's own strict replay reports 53.5%, 144/269). The two numbers measure slightly different things; both are far below the model's 91–92%.
- Line items adding up to the subtotal stays the weakest field for every reader (32% rules, 61–63% model). Some of that is the approved subtotal convention, not the reader (unverified).

### Hardest five (picked by current-reader failures) and larger models, 20-receipt pilot only

The pilot is the first 20 of a fixed, seeded set that includes the 5 receipts the current reader fails most. Pilot numbers are noisy (one receipt = 5 points); they are shown to rank the larger models, not to size accuracy.

| reader (pilot of 20) | total | all 5 header right | line items add up | USD / receipt |
|---|---|---|---|---|
| current | 45% | 30% | 25% | $0 |
| Haiku 5.5 photo | 80% | 50% | 62% | $0.0008 |
| Sonnet 5.5 photo | 75% | 50% | 69% | $0.0089 |
| **Opus 5.5 photo** | 85% | **65%** | **88%** | $0.0197 |
| Fable 5.2 photo | 85% | 55% | 69% | $0.0362 |

On the hardest five alone: total right current 0/5; Haiku photo 3/5; Sonnet photo 3/5; Opus photo 4/5; Fable photo 4/5; Haiku on OCR text 3/5. The long faint thin slips improve a lot but are still the failure cluster (see Failure kinds).

### The phone's own text (ML Kit), 22 receipts only

Only 22 approved receipts have the phone's text stored. On those 22, Haiku reading the **phone text** gets vendor 77%, subtotal 50%, GST 91%, total 91%. Haiku reading the **photo** gets vendor 95%, subtotal 73%, GST 100%, total 100%; Haiku on the **Vision text** 95% / 68% / 95% / 95%; the current rules 64% / 82% / 82% / 91%. Phone text as model input is clearly worse than the photo or Vision text, and the sample is small (unverified at scale).

### Failure kinds (total field)

| reader | wrong total, by kind |
|---|---|
| current rules | no total read 61 · read a smaller number (an item or tax line) 15 · read a larger number (tendered, balance) 4 · other 2 |
| Haiku photo | read a smaller number 8 · read a larger number 4 · no total read 2 |
| Sonnet photo | no total read ~11 before a re-run of 6 transport failures (now 1 receipt without an image block) · smaller 8 · larger 1 |

The rules' dominant failure (no total read, 61) mostly disappears with a model. What remains is the model picking a line amount or the tendered amount on cluttered or very tall slips.

## 3. Finding the vendor: what each signal adds

Truth is the vendor the owner confirmed. 269 receipts. `scripts/receipt-vendor-signals.php` (inputs from `scripts/receipt-signals-export.php`). A receipt's own items and learned data are excluded where it matters (items are leave-one-out).

### GPS, only when the photo was taken at the purchase
- Usable GPS point on the receipt: 263 of 269.
- Printed date and time readable and photo time known: 221. Photo time is the upload time; the capture-time field is empty on all approved receipts.
- **Snapped at the purchase** (same day as the printed date, within 30 minutes of the printed time): **117 of 269**.
- Nearest known vendor location within 150 m equals the confirmed vendor:
  - at-purchase receipts: **84.7%** (83/98); counting only hand-entered or geocoded locations (not locations learned from receipts, which would flatter the result): **74.1%** (43/58);
  - all receipts with GPS, no time test: 52.0% (104/200); seeded-only 38.0% (57/150).
  The time test is what makes GPS usable: 85% vs 52%.
- 37 vendor locations are on file, 23 of them learned from receipts, so coverage limits GPS more than the rule does.

### Line items ("seen before at this vendor")
Fires on 144 of 269 receipts, right on 95.8% of those (138/144); on the 111 receipts where the header name failed it picks the confirmed vendor for 79 (71%). Built from other receipts' approved items and the vendor product catalogue.

### Each signal alone, and as a cascade (first signal that answers decides)

| signal alone | answers | right when it answers | right on the 111 header-name failures |
|---|---|---|---|
| header name | 165 | 95.8% | 0 (by definition) |
| printed GST number / phone | 223 | 98.7% | 101 (91%) |
| GPS at purchase | 98 | 84.7% | 47 (42%) |
| items | 144 | 95.8% | 79 (71%) |
| Haiku photo: name | 257 | 99.6% | 99 (89%) |
| Haiku photo: printed GST number / phone | 217 | 98.6% | 104 (94%) |
| Sonnet photo: name | 261 | 99.2% | 101 (91%) |

| cascade, right of all 269 | with GST/phone identity | without it (a vendor not yet on file) |
|---|---|---|
| header name alone | 58.7% | 58.7% |
| + printed GST number / phone | **94.1%** | — |
| + GPS at purchase | 94.8% | 75.8% |
| + items | 94.8% | 87.7% |
| + vision model (Haiku photo) | **96.7%** | 94.8% |
| vision model alone (name or printed identity) | 98.5% (265/269) | |
| vision model alone, Sonnet | 98.9% (266/269) | |

How to read it: the printed GST number or phone is the biggest single lift (+35 points) but it only works for vendors already on file (and the vendor table may have learned them from these same receipts, so treat 94% as optimistic, like the earlier 94% matcher figure). For a vendor not yet on file, GPS adds 17 points and items 12 more over the header name, and the vision model closes most of the rest. The vision model alone resolves 98.5% of these, better than any cascade of the cheaper signals, so run it first and use the others as tie-breakers.

## 4. Offline suitability

- Rules reader (current): runs on the server from stored Vision text; the Vision OCR needs a connection too. The phone's ML Kit text works offline but is the worst input measured.
- Any model reading: needs a connection. Offline behaviour is **queues and sends later**: the app already keeps the photo and saves server-first with the real purchase time; the read happens when signal returns. That is acceptable for header facts (the owner approves later anyway).
- GPS-at-purchase is an offline-friendly signal (captured on the phone at the moment of purchase, matched on the server), so it should be captured and queued with the photo.

## 5. Recommendation

1. **First engine: a vision model reading the photo, Haiku 5.5** (96% total vs 74%, vendor 91% vs 56%, $0.0007 a receipt, about $0.70 per thousand receipts). Latency is 6 s median, 12 s at the 90th percentile, which is fine for a background read. **Sonnet 5.5** is the same accuracy with a better subtotal and line items at 2.6 s and 13 times the cost: use it only if a screen must wait on the read.
2. **Cross-check: the existing rules parser plus an arithmetic check** (subtotal + GST + PST = total; GST/PST rates; printed GST number belongs to the named vendor). It costs nothing. Where the model and the rules disagree, or the arithmetic fails, escalate that receipt to **Opus 5.5 reading the photo** (pilot: 85% total, 88% line items on a hard set at $0.02 — evidence is 20 receipts only, so re-measure on the disagreement set before relying on it). Fable 5.2 was not better than Opus on the pilot at nearly twice the price.
3. **Offline fallback: queue the photo and capture GPS and the purchase time on the phone**; read when signal returns. Keep the rules parser on the phone text only as a draft, not as a source of truth.
4. **Vendor:** the model's name and printed GST number/phone first, then the GPS-at-purchase rule (within about 150 m, only when the photo time agrees with the printed time within 30 minutes) and the items rule as tie-breakers where the model gives no name or an ambiguous one (5 of 269 left unresolved after the model).
5. **Proposed (not built) learning:** when the owner confirms a vendor on a receipt snapped at the purchase, store that GPS point as a location of that vendor. `vendor_locations` already has a `learned` source and a `receipts_seen` counter; the new part is gating the learning on the same-day, 30-minute time test so a point taken at home never teaches a vendor. Tenant-private only; the shared knowledge layer gets only public business facts. Raw GPS is never sent to the model provider (the experiments above did not send any).

### Smallest build step to ship it behind a switch
A **shadow mode** first, no behaviour change: one ops setting (`receipt_reader_engine = rules | shadow | model`, default `rules`). In `shadow`, after a receipt is saved, send the photo to Haiku through the existing `LlmGateway` (kill switch, daily cap, cost log) with the structured schema used here (`scripts/receipt-reader-candidates-snippet.php` holds the prompt and schema), store the model's read next to the rules' read, and score both against the owner's approval in the nightly scorecard. After a week of live shadow numbers, flip to `model` with the rules parser and arithmetic check as the cross-check. Add `claude-haiku-5-5` to `ModelCatalog` first (it has no price for it, and lists Sonnet 5.5 at $3/$15 where the cached price table says $2/$10).

## 6. Unverified, and what the numbers do not say

- **Prices** come from the claude-api skill's cached table dated 2026-11-03, not from a bill: Haiku 5.5 $0.10 / $0.50, Sonnet 5.5 $2 / $10, Opus 5.5 $4 / $20, Fable 5.2 $8 / $40 per million tokens (Haiku's price is for prompts up to 100K tokens). Costs are tokens times those prices; effort was set to `low` for every model, so Sonnet's output tokens were small (about 200 per receipt against Haiku's 700).
- The owner-approved values are the truth. Where an approved value is itself a default, the score is off: payment method is "debit" on 299 of 317 receipts, so payment accuracy is reported only where the reader answered and is not used to rank readers.
- Photos are the app's own downscaled copy (long side 1568 px, `receiptLlmFileBlock`). Very tall thin slips lose detail at that size; tiling the slip into two or three overlapping crops was **not** tested and is the obvious next experiment for the failure cluster.
- Photo time is upload time, not capture time (EXIF capture time is empty). A slip uploaded from the queue later is correctly rejected by the time test, but a late upload that happens to fall inside the 30-minute window would be accepted.
- The vendor "identity" and "items" signals use vendor records and items that were learned from this same corpus; leave-one-out was applied to items only. The GPS numbers are shown with and without learned locations.
- Opus and Fable were run on 20 receipts only; the 20-receipt differences between models are within noise.
- The nightly parser score and this scoreboard agree on total (74.1%); the vendor-branch replay (`scripts/vendor-accuracy-replay.php`, on the vendor branch) was not re-run here, its figures are quoted from the session that deployed it.
- One receipt has no image to send (an HTML email) and Sonnet had 6 transport failures (`Expect: 100-continue`) that were re-run once the request header was fixed; results above include the re-run.
- No production code changed, nothing deployed, nothing pushed.

## Files
- `scripts/receipt-corpus-export-v2.php` — read-only prod snippet: approved receipts with photo path, vendor GST and phone, payment method, approved item sums.
- `scripts/receipt-reader-scoreboard.php`, `scripts/lib/reader-score.php` — scoring.
- `scripts/receipt-reader-candidates.php`, `scripts/receipt-reader-candidates-snippet.php` — batch runner through prod-run (resumable, spend-capped).
- `scripts/receipt-reader-report-tables.php` — these tables.
- `scripts/receipt-signals-export.php`, `scripts/receipt-vendor-signals.php` — GPS-at-purchase and line-item vendor signals.
