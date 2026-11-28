# Polish report: Android Ittai onboarding + receipts flows (2026-11-28)

Static read of the review-branch copy (merge of claude/android-onboarding and claude/android-receipts, 4c27818). Nothing rendered, no device, no font-scale 1.3 run. Findings are leads; two re-checked by hand (Check sheet duplicate, offline filing stays open, bar hint hardcodes "Tap Receipts").

## Onboarding
| Stage | Verdict | Findings |
|---|---|---|
| 1 Fit | FIX | QuickBooks asked of everyone (OnboardingLogic.kt:296-298; OnboardingStepScreens.kt:270-300). Registry search assumes a registry exists (OnboardingLogic.kt:285). |
| 2 Truth | DECIDE | "stored scrambled, nobody at Ittai can read it" (PasswordChoiceLogic.kt:10) and "we will never ask for it by phone, text or email" (SignUpCodeScreen.kt:65) need a record behind them. |
| 3 Words | FIX | "We take your account's security seriously" is filler. QuickBooks step labelled "Accounts" beside "Your accountant" (OnboardingLogic.kt:211-213): DECIDE label. |
| 4 Use | FIX | Generated password at TITLE_28 mono may wrap mid-group (SignUpScreen.kt:233-241). Verify on device. |
| 5 Look | FIX | Welcome stacks primary first (WelcomeScreen.kt:168); sign-up gap 4dp (SignUpScreen.kt:101-106); setup step stacks primary above outline (OnboardingStepScreens.kt:290); quiet-times row has no stacking (:202-208). DECIDE: Yes/No as two outline buttons. |
| 6 Safe | FIX | Offline not stated on welcome, sign-up, code, registry search, setup. Bar hint hardcodes "Tap Receipts" (ItBarHint.kt:28), wrong for a tenant whose welcome entry is Work. |
| 7 Real people | prepared | Show Welcome 5 s: "What do you think this does?" / "What would you expect it to do for you?"; task: sign up and find the receipt step. 5 owners of non-landscaping businesses, large font too. |
| 8 Ship | Tim | |

## Receipts
| Stage | Verdict | Findings |
|---|---|---|
| 1 Fit | PASS | Warn-and-file honoured. Totals warning could say "you can still file". |
| 2 Truth | FIX | Camera banner says "tap Review receipt" but 2+ shots reads "Review N receipts". Dead tolerance rule in ReceiptIntakeLogic.kt:149-175 (screen uses LineItemsGate). |
| 3 Words | FIX | "Choose how you paid" no full stop; "↗" glyph unlabeled. |
| 4-5 Use/Look | FIX | Duplicate card stacks red Discard first (IS:262); Keep-this-receipt swaps buttons by state (IS:239); disabled-reason line shifts the footer and clips at 1.3 (IS:223); Total row ~300dp wanted vs ~272dp (IS:364-416); category-offer button wraps (IS:186); line amount can wrap (IS:538); ReceiptFacts and list row squeeze at 1.3 (RS:1296, :912); Check sheet "View line items" and "Open receipt" both call vm.open (RS:841-858), LOADING unused; edit date typed YYYY-MM-DD (RS:1628); fixed 220dp photo path when switch off (RS:1149). DECIDE: red filled destructive confirms in primary slot; refused-action Discard no confirm; no unsaved-changes prompt; "Later" also saves. |
| Camera | FIX/DECIDE | Locked shutter grey but clickable, no description (C:1138). Min outline area 0.15 may never pass for a long narrow slip (ReceiptSteadyGate.kt:100). Locked/searching outline colour only. Blur prompt uses system AlertDialog (C:830). |
| 6 Offline | FIX | Filing with no signal stays open with an error and does not queue (ReceiptIntakeViewModel.kt:441-442), though the draft body is saved. Check/edit/line edits need signal and don't say so. PASS: photo queue order, vendor list offline, action outbox. |
| Generic code | FIX | Trade fixtures "North Shore Landscape Supply" at RS:514, :986, :1488, :1491. |
| 7 Real people | prepared | Review screen 5 s: "What would you do next?" / "Items don't add up to the subtotal; what do you do?" (watch for File receipt). |
| 8 Ship | Tim | |

Not checked: render, device, 1.3 scale, motion, tests, Codex review, iPhone parity.
