# Android onboarding walk, samtest, 2026-11-28 (findings and tenant journey)

Build: full merge (1,581 tests green), fresh samtest tenant, Samsung SM-T227U. Laws of UX used to inform, not dictate.
Walked so far: splash, create login, password, email code, terms/quiet hours, company, books (Penny), accountant, set-up, Kaname card, Receipts first use, camera, first review. NOT yet walked: Add tab, Search tab, offline, restart mid-flow, text scale 1.3, Back from every step.

## Findings (place, what, law, fix)
1. Sign-up: "Set up my business" looks disabled before it is. Continue always looks enabled; errors shift the form so taps land on the wrong field; two identical "Tick the box" messages. (Postel, Doherty) Keep the layout still when errors appear, one message, show the real state of the button.
2. Show / Copy on the password step read as plain text. (Jakob) Make them look tappable.
3. "Cell number" wording; email step offers "Autofill code from messages" though the code is emailed. (Postel) Say phone / drop the hint.
4. Quiet hours: good (four plain choices, one suggested). The step list makes it feel long (six steps plus Review); good as a goal-gradient, keep it.
5. Company, Books, Accountant: clear, one decision each. Books step only introduces Penny (fine). Accountant "Not now" shows a dash, good.
6. Setup finish: the checklist ends with no moment of arrival (Peak-End). Add one warm line and go straight to the next step, not a blank list plus a hint.
7. Kaname hint label: it covers part of the Kaname icon (Tim, 2026-11-28). Place the label clear of the icon. (Claude's own observation, not Tim's: the tail and pulse rings also sit on the icon, and the icon turned gold with a dark glyph.)
8. "You're set up, Sam" card: copy says "photograph a receipt. Tap Receipts", main button says "Add my first job", and there is no bubble on Receipts, only a faint ring (Tim, 2026-11-28). One goal per screen (Hick): main button "Photograph a receipt" going to Receipts, "Later" stays; same bubble style on Receipts, clear of the icon.
9. "You leave every yard spotless." is landscaping wording on a business that never said its trade (house rule: no trade words). Use neutral copy or ask the trade at sign-up.
10. Receipts first use: Penny intro is strong (says what she will ask after receipt 1 and 3). The empty state repeats it; trim one of the two lines.
11. Camera: system permission prompt arrives with no warm-up line; two stacked overlays at first open ("Snap all your receipts…" with Got it, plus "Fit the whole receipt…"). Show one at a time (Cognitive load). Edge finder works; the bottom of a long slip hides behind the control bar.
12. Review: skeleton then fill works; Back asks Keep / Discard, good. "Penny couldn't read them from the photo" is wrong for a single tax: say "it". Amber marks and "Retake closer" are clear.
13. One first attempt returned to the camera with 0 receipts and nothing filed after the read finished (server had the read, flags receipt_small_in_photo). A second attempt worked. Not reproduced; check whether "receipt small" sends the owner back silently. Must never lose a draft silently.
14. Bottom tab bar sits tight against the tablet taskbar (device-specific; check phones).

## Tenant journey (proposed, for Tim's yes)
1. Sign up (as now) → 2. Quiet hours, company, books, accountant (as now) → 3. Arrival moment, one next step: photograph a receipt (not "add a job").
4. After receipt 1: Penny asks how you pay; after 3: company details (already built). 5. Day 2-3: Kaname suggests adding a client and a job, then an invoice. 6. First-use card on each tab, once, dismissible, never over the icon it points at.
Each step names its offline behaviour: receipts queue and send later; client/job/invoice need signal (say so).

## Search to Kaname, new Money tab (Tim's direction)
- Search becomes a box at the top of Kaname. The freed tab becomes "Money": prime items only, shown only when the feature is on:
  sales this month and year to date; money owed and overdue invoices (tap to send a reminder); invoices list; expenses by category; GST summary (report only, no advice); accountant export.
- Needs: phone endpoints for each number (server session), tab swap and Kaname search box (onboarding session). Not started.

## Owed
Finish the unwalked parts above; reset tablet font_scale to 1.0; Tim-To-Do update; session briefs for onboarding, receipts and a server session.

## Second pass: Add, Search, Kaname, Schedule, restart, offline, text scale (all walked at 1.3 text)
15. "Keep for later" shows "Receipt saved. Saved — it will be sent for review." and the list says "Your first receipt is on its way", but a kept receipt is NOT sent until the owner files it. Say "Kept on this device. File it when you're ready." Owner wording, not crew wording.
16. First-use tips are two styles: dark bubble on Kaname's first tap, white cards with Not now / Got it on Schedule, Search, Kaname and Receipts. One style, one dismiss. On Receipts the tip covers the "On this device (1)" row and hides Penny's intro.
17. Search tip says "Find any client, job or receipt" but the box says "Client, address, building, phone…". Match them (or make receipts searchable).
18. New client form: the Job fields sit inside it (Hick); disabled button with the reason "Add the client's first name to save this" is good. "e.g. Sam" is the owner's own name. "Use my location" looks like plain text. Add client tip says "Otto places them on the map": Otto is never introduced. Say "Your schedule places them on the map" or introduce Otto once.
19. Schedule empty state: primary button is "Add a job" while there is no client (a job needs one). Make "Add your first client" primary.
20. Kaname is empty ("Nothing needs you right now") for a new owner who has a receipt waiting and a client to add. It should lead with the next step (Zeigarnik) instead of going blank after "Later".
21. Offline: restart offline keeps the pending receipt, "No signal" banner and copy are clear (good). After the network returned the banner stayed until Refresh was tapped (about 35 s tested). Refresh on reconnect.
22. Text scale 1.3: no clipping seen on any screen walked (sign-up through Add). Not walked at 1.3: review screen long fields, Money.
Tablet font_scale reset to 1.0.

## Round 1 re-check on merged build (receipts 466ac58 + onboarding e60b195; onboarding's uncommitted sign-up/welcome work NOT in it)
Verified on the tablet: camera picture now ends above the control bar and the whole long slip is inside the frame (green outline); "them" only when both taxes unread; duplicate warning appears with Discard / Keep both; Retake then Close keeps the draft; the kept receipt from before was sent once the network returned and shows in the list as Pending / Check.
23. Cancelled Retake returns to Review with the skeleton again (re-reads the receipt, about 25 s) although nothing changed. Keep the read already on screen.
24. Duplicate banner says "you already filed" while the first one is still Pending. Say "a receipt you already added".
25. Total 49.28 against subtotal 49.25 with no taxes read stays amber and cues "Check the total, above", good; the reader still returns 49.28 for a 49.25 slip (reader work, faint print).
Camera opened and auto-shot straight away with receipt_auto_shoot on: fine on samtest, check the first-use tip does not say "tap the button" when the camera shoots by itself.

## Round 2 (merged b340fdb: receipts 8ce34cc + onboarding): Penny question page
Verified: after the first receipt a "Penny needs your attention / Review" banner appears on Receipts and leads to Penny's page with "How do you pay for the business?" (credit, debit, cash, e-Transfer toggles).
26. Two stacked headers on Penny's page ("Kaname" bar plus "Back / Penny"); one is enough.
27. The question card's small label shows "Waiti" (clipped "Waiting now"); fix the clipping or drop the label, the timeline already says "Waiting now".
28. The banner "Penny needs your attention" has no hint of what it is about; say "Penny has 1 question".
29. A receipt open on Review when the app is killed becomes sendable by the worker (hold is memory only; found by the receipts session). Persist the hold.
Not yet re-walked in round 2: Keep for later after restart, reconnect banner refresh (the scripted taps landed on the new banner layout).

## Round 3 (merged cae909f): Money tab on samtest
Why Money was missing: the app's crash-loop breaker had tripped (five force-stops while testing, safe mode until the next day); cleared on the tablet, Money then replaced Search. Not an app bug. Round 3 verified: empty Schedule leads with "Add your first client"; Kaname has the search box and "Penny has 1 thing for you".
30. Money screen has the title twice (top bar "Money" and heading "Money"); drop one.
31. A new business sees "GST summary, Q4 2026" with $0.00 rows and "Meals ITC limited to 50%: -$0.00". Show blocks only once they have figures (matches the plan's "prime items only"); hide the meals line at zero.
32. First-use tip style: Money uses the dark bubble with "Tap to close", Schedule/Kaname/Receipts use white cards with Not now / Got it. Pick one.
Not shown on a business with no invoices: sales, owed, invoices blocks (correct, as designed). Needs a business with invoices to walk them (Mowology is read-only for this; use samtest test data if wanted).

## Round 4: Laws of UX on the Penny banner and page (live tablet, 2026-11-29). All to be fixed; none optional.
33. Banner button says "Review", the same word as the receipt rows' "Check ›" screen; it opens a question. Say "Answer". (Jakob, Tesler)
34. Banner "Penny has 1 question" sits above two receipt rows and reads as about them; it is about how you pay. Name the topic. (Postel)
35. Banner × is 14 px wide (about 70 px from Review) and dismisses an unanswered question. Make it 44 px or remove it. (Fitts)
36. Tapping Review on Receipts lands on the Kaname tab; Back goes to Kaname's search page, not Receipts. Back must return to where the owner came from. Seen once, repeat to confirm. (Jakob, mental model)
37. Penny page names Penny twice (bar title and "Penny · Bookkeeper"). Keep one. (Occam)
38. Intro card with Close pushes the question to mid-screen; collapse after first view. (Cognitive load, Hick)
39. Six toggles run past the fold ("I paid it myself" cut off) and no Save is visible. Pin a Save button. (Zeigarnik, Goal-gradient)
40. Six equal toggles: show the common three first, "More" for the rest. Question body leads with the benefit and has a Not now. Keep optional setup questions out of any urgent needs-you count. (Hick, Tesler)

## Round 5: Laws of UX, screen by screen (live tablet, 2026-11-29). Fix all; ordered by impact within each screen.
Not re-walked this round (reviewed in rounds 1-4, findings 1-40): sign-up, setup card, camera, receipt Review.

**Tab bar (all screens)**
41. Money's icon (receipt glyph) is nearly the same as Receipts' (document glyph); two neighbours that look alike. Give Money its own glyph (coin or chart). (Similarity, Jakob)
42. Schedule's icon changes shape when selected (calendar becomes a list); the others keep theirs. Keep one glyph per tab, change only colour/size. (Recognition over recall, Jakob)
43. Tab headers are three different patterns: Schedule an avatar and "All clear", Receipts a Penny banner, Kaname and Money a plain title. Decide one pattern (title plus optional head line). (Jakob, Uniform Connectedness)

**Schedule (empty)**
44. Good: one clear primary ("Add your first client"), "Add a job" is secondary. (Hick, Von Restorff). The week strip puts today at the far right with the other six days earlier; fine, but the date control "Nov 29 ⌄" has no hint it opens a calendar. (Jakob)
45. "All clear" beside Otto's face is a status with no meaning for a new owner who has nothing yet; say what Otto does or hide until there is something to be clear about. (Cognitive load, Tesler)

**Money (empty)**
46. Says "once you have invoices or receipts" while two receipts are already Pending on Receipts. Say which: "once a receipt is filed" or similar, and match what counts. (Postel, honesty with the owner)
47. One grey line on a blank screen; add the one next step (Photograph a receipt). (Zeigarnik, Peak-End)
48. "Refresh" sits as bare text top right; make it look tappable like the Receipts refresh icon, or drop it. (Jakob)

**Kaname**
49. Banner says "1 question", this card says "1 thing for you". One word everywhere. (Jakob, vocabulary)
50. 90% of the screen is empty under one card; for a new owner lead with the next step, not a blank. (Zeigarnik) (see finding 20)

**Add sheet**
51. Three rows (Receipt, Client, Job) fill a sheet three-quarters of the screen high; fine on a phone, loose on a tablet. Fix the height to the content. (Prägnanz, Fitts: the Close button is far from the rows)
52. Only Receipt has a filled icon circle; it is deliberate but unexplained. Keep it if Receipt is the recommended first step, otherwise make all three equal. (Von Restorff)
53. Job is offered before any client exists; a job needs a client. Say so on the row or lead to Client first. (Tesler)

**Receipts list**
54. "Pending" has no object (pending what? who?). "Penny is checking" or "Needs your check" says it. The status and the "Check ›" pill both pull the eye at once. (Similarity, Cognitive load)
55. "Check ›" pill is about 80 x 24 px; make the whole row the target and keep the pill as a label. (Fitts)
56. The ⋯ menu holds one item ("Select receipts"); a menu for one thing hides it. Put it in the header until there are two. (Hick, Occam)
57. Two rows with the same vendor, date and category differ only by $0.03; the list gives no clue they may be one receipt. (already caught on Review as a duplicate warning; show a small mark here too) (Proximity, Recognition)

**New client form**
58. "Save as: Client + job / Prospect only" comes first, before the owner has said who the client is; it is a decision about what they will do with the form, asked cold. Move to the end or default quietly. (Hick, Tesler)
59. Property block: "Use my location" looks like a secondary button but is the faster path for on-site owners; put it above the address field and say what it does ("Fill from where I am"). (Tesler, Fitts)
60. Four labelled boxes of the same size for First name, Last name, Phone, Street: the form is long, with no sign of how much is left. A short line "3 fields to save" or a counter helps. (Goal-gradient)

## Round 6: Laws of UX on the iOS Add fan (screenshot only; AddDial.swift and motion not checked). Applies to Android's new Add and, where marked, iOS.
Works: single dark X (Von Restorff); reach order, six items in one column, no sub-menus (Fitts, Hick); ~56pt targets at ~67pt pitch; scrim keeps focus (Selective Attention).
61. The X sits over a label that still says "Add"; label it "Close". (Jakob)
62. A dark smear at the left edge mid-height looks like a rendering leftover; check scrim vs capture, remove if real. (Aesthetic-Usability)
63. Job's calendar-plus echoes the Schedule tab (useful); Quote's document icon echoes the Receipts tab (confusing). Give Quote a distinct glyph. (Similarity)
64. "Task" and "Job" overlap in meaning for a new owner; add a short second line or hide Task until used. (Tesler, Hick)
65. Make the label part of each button's tap target. (Fitts)
66. Scan order is top to bottom, reach order bottom to top; keep reach order, write it in the spec. (Serial Position)
67. iOS tab bar shows Search, Android shows Money: deliberate difference, record it so parity does not drift. (Jakob)
68. Stagger in under 400 ms, fade when reduced motion is on; Back and scrim tap close it. (Doherty)

## Round 7: Tim's Add-fan addition (2026-11-29): show "off" items faded; pulse the one that starts it all
69. Faded off items: show only those that are "not set up yet"; keep those outside the business's scope hidden (samtest's receipts-only scope). Server must say which kind each switch is. (Tesler, Hick)
70. A tap on a faded item answers with one line (what it is, not on yet), never silence. Keep the label readable with a short "Not on yet" line; fade the circle only. (Doherty, Postel, Cognitive load)
71. The pulsing item is the next step Kaname already names (Receipt for a receipts-first business, Client for a field business), not hard-coded to Client. Receipt stays in the Android fan, nearest the thumb. (Goal-gradient, Von Restorff)
72. Never motion alone: filled indigo circle plus a soft ring; pulse three times then rest as a static fill until the step is done; no pulse under reduced motion. (Selective Attention)
73. One pulse at a time on screen: no tip bubble or Kaname ring pulses while the fan pulses. (Cognitive load)
74. Decided by Tim 2026-11-29: the Add fan's next-step item is a filled indigo circle with a white glyph and a soft gold pulse ring (decoration only; the fill carries the state). Supersedes the indigo ring in 72. Any hint label sits clear of the icon it points at.

## Round 8: installed merge 8131c82 (receipts through e1f6ff9), 2026-11-29 on the tablet
Verified on device: findings 54-57 on the Receipts list. Both Southlands rows show one label "Needs your check ›" (no separate Pending pill), an amber "May be a copy" mark, and "Select" sits in the header (no one-item menu). Back from a camera draft asks Keep for later / Discard, and Discard returned to the list cleanly.
Still seen on this build (fixed in e64b7ed, not yet in the build): the failed-read screen breaks "View", "Rotate", "Retake" mid-word in the narrow photo column.
75. Opening the app on Receipts and tapping near the camera button auto-shot a dark photo and opened a junk draft on Review within seconds, with nothing in frame. Auto-shoot should not fire on a black or featureless frame. (Postel, error prevention)
Not yet seen: the onboarding session's Add fan, Penny banner/page, tab icons (not pushed).

## Round 9: installed merge e3edeeb (receipts through finding 75), 2026-11-29 on the tablet
Verified on device: finding 75. Camera opened in a dark room shows "Too dark. Add some light." and, after 13 s with 0 receipts, nothing was auto-shot and no junk draft was made. The mid-word button fix (e64b7ed) was not seen (needs the failed-read screen).
76. In that state the pill shows two messages at once: "Too dark. Add some light." and, under it, the standing tip "Snap as many receipts as you like (up to 10)". Show only the warning while it applies and bring the tip back when the light is fine. (Cognitive load; same family as finding 11)

## Round 10: installed merge ba4b482 (receipts through 76, onboarding 5a0c575, full tests green), 2026-11-29 on the tablet
Verified on device: the new Add fan (labelled round buttons, Close, scrim; Client filled indigo with a gold ring; Job shows "Needs a client first"; Receipt in the fan; invoice/quote/product absent on samtest's receipts-only scope); New client form (58-60: "2 more fields to save", "Fill from where I am" above the address, "Save as" at the end); Money tab has its own icon and shows the server's message "2 receipts are waiting for your approval. Figures appear here once a receipt is approved or an invoice is sent." with a "Photograph a receipt" button (46, 47); Receipts list (54-57); Schedule icon steady.
77. The optional payment question is now invisible. It left the needs-you count (server 40), so Kaname says "Nothing needs you right now." and the Receipts banner is gone, but the question is still open and nothing points to it. Add a quiet, non-urgent row on Kaname ("Penny has a question for when you have a minute") and a softer banner on Receipts; never "Nothing needs you" while a question exists. (Visibility of system status, Zeigarnik)
78. Add fan: the Close X sits at the centre of the bar (over the Kaname tab label) while the Add tab at the right shows a second faded X; the fan should rise from the Add slot like iOS, with the Add tab itself turning into the X. (Jakob, proximity)
79. Add fan: the "Close" label overlaps the Kaname tab label beneath it (the same kind of overlap as the Kaname hint covering its icon). (Common region, Tim's earlier complaint)
80. Kaname with nothing urgent is still a blank screen under one line; lead with the next step (the same step the Add fan pulses: Add your first client). (Zeigarnik; finding 50 not yet done)
Seen but not walked this round: Penny page changes (Answer, Save pinned, More row), the pulse motion, faded not-yet items (none on samtest's scope), text scale 1.3.

## Round 11: installed merge a8b61f4 (onboarding through 29c1fe2: findings 77-80), 2026-11-29 on the tablet
Verified on device: 77 Kaname shows the quiet row "Penny has a question for when you have a minute" and it opens Penny; 78 the Add fan now rises from the Add slot with the X in the Add tab (no second X); 79 no "Close" overlap with the Kaname tab; Penny page (33, 37-40): one Penny name, intro collapsed to a small "i" node, question title plus the benefit-led body ("Tell Penny once and she fills this in on every receipt. Pick every way you pay."), credit card, debit card, cash first, "More (3)", Save and "Not now" directly under the choices, then "For your accountant" below.
81. The Add fan's next-step item (Client, for this business) no longer shows as the filled indigo circle with the gold ring: across four openings the three items are all plain outlined circles. The earlier build (ba4b482) showed it. Find out whether the pulse/fill was lost or is gated on a state; the fan must always mark the one next step. (Von Restorff, Goal-gradient)
82. The Add fan's scrim has a visible seam: the strip from the tab bar down is a darker grey than the screen above it. One even scrim. (Aesthetic, common region)
Not re-seen: the Back path from the Receipts banner (the banner is gone while the question is optional, which is the intended server behaviour); Kaname still shows a blank screen under the quiet row (80 only half done: no next-step line); the pulse motion; text scale 1.3.

## Round 12: installed merge 1c18be5 (onboarding through 22349ab: findings 80-82), 2026-11-29 on the tablet (build marker and APK checked as newer than the build start before installing)
Verified: 81 the fan always marks one step (filled indigo circle with a soft gold ring); 82 the scrim seam is gone (one even, light scrim; the tab bar behind it also fades); 80 Kaname now leads with a next-step line and a primary button, then the quiet Penny row.
83. WRONG NEXT STEP. With no clients on this business, Kaname says "Your next step: add your first job." with an "Add a job" button, and the fan fills Job, while Job's own sub-line says "Needs a client first" and the Schedule says "Add your first client". The next step must be Client. Suspect: the next-step rule treats "opened Add client once" (done in my earlier walk) as having a client; it must use whether a client actually exists. Both the fan and Kaname must agree with the Schedule's empty state. (Consistency, Goal-gradient)
84. (note) The scrim is now so light that the Schedule screen behind it stays fully readable and its empty-state buttons look disabled; consider a slightly stronger veil so focus is on the fan. (Selective attention)

## Round 13: installed merge fb30e5e (onboarding through 2493d97: findings 83-84), 2026-11-29 on the tablet (build marker newer than its start, checked)
Verified: 83 with no clients Kaname says "Your next step: add your first client." with an "Add a client" button and the fan fills Client (Job still reads "Needs a client first"); 84 the scrim is stronger and the screen behind no longer competes with the fan.
85. For a moment after opening Kaname the screen said "Nothing needs you right now." and the Penny question row appeared a second later; while data is loading it must not say "Nothing needs you". Show nothing or a quiet placeholder until the first load finishes. (Visibility of system status, error prevention)
Not yet seen: the pulse motion, text scale 1.3, Back from the Penny page when entered from Receipts, the failed-read photo buttons (e64b7ed).

## Round 14: installed merge 04e8ab7 (onboarding through 9e08bf5: finding 85), 2026-11-29 on the tablet (build marker newer than its start, checked)
Verified: 85 after a cold start Kaname shows "Your next step: add your first client." with its button and the quiet Penny row together; "Nothing needs you right now." never appeared first.
86. Cold start after a force-stop: the splash, then a Schedule screen with only a spinner AND NO TAB BAR, for roughly ten seconds before anything could be tapped (not timed precisely; my first taps missed twice). Show the tab bar and a skeleton from the first frame so the owner can move, and keep the empty-state text off the screen until data arrives. (Doherty, Jakob; Doherty: under 400 ms or a progress cue)

## Round 15: installed merge 74dd4ef (onboarding through 96f9e26: finding 86 tab-bar stand-in), 2026-11-29 on the tablet
Verified on device (force-stop cold start, screenshots every ~0.8 s; debug build on an old tablet, one run, so indicative only): the tab bar is drawn with the FIRST Schedule frame (stand-in bar, then Schedule header, spinner and the bar together at about 7.7 s, where before the bar arrived 2.5-3 s after the first frame). The bar-missing part of 86 is fixed.
Not fixed, not in the onboarding session's code: from process start to the first app frame is about 6-7 s on this tablet, almost all of it the system launch image (the gold mark on navy), so time-to-first-screen is still slow. It is a debug build after a force-stop (worse than a normal start); measure on a release build before deciding anything. Possible causes to check then: Application.onCreate work, dex size, feed fetch on the main thread (the 4 s cap noted by the onboarding session).
The earlier measurement with `uiautomator dump` was wrong (it waits for an idle UI and undercounts); use screenshots or `am start -W` on a real cold start (`am kill` does not kill a live process; use `force-stop` and reset the crash-loop breaker after).

## Round 16 (2026-11-29, tablet, merge 9ee7738: fan 66ac8a4 + receipts 6ea95aa)
- **87. Add fan lists all 8 items in iPhone order** (Receipt, Job, Client, Task, Quote, Invoice, Service, Product). Seen. Job faded "Needs a client first", Service "Coming soon". Quote, Invoice, Task, Product are live although samtest has no company details or client. Tim's rule (2026-11-29): greyed items answer a tap with an explainer from the owning head and a button to the next missing step (company details, then client, then job or quote, then invoice). Follow-up sent to android-onboarding; not in this build.
- **88. HIGH: Invoice screen is a dead end.** It shows "Finished visits: Nothing waiting on an invoice." and "Your drafts: No drafts." with no New invoice button and no next step. An owner with no visits cannot create an invoice. Laws: Tesler, Zeigarnik, Jakob (every empty state names the next step). Fix: empty state says what is needed first and offers "New invoice" (client, lines, send), or the Sam explainer.
- **89. "Keep for later" reopens the same 4-receipt batch on every launch**, with the stepper at 1 of 4 and the failed-read screen, after a cold start. The batch should stay in Receipts "On this device" and not force the camera/review screen back at the owner. Finding for android-receipts.
- **90. Receipt detail: "Check…" pill squeezed to a vertical column** (letters stacked) beside "Pending approval" on the Amount row. Layout bug (receipts session).
- **91. Reader returns different totals for the same slip** ($49.25, $49.28, $49.29, $49.28; slip says $49.25), so each shot is flagged "May be a copy" against the others. Reader-side; not an app fix.

## Round 17 (2026-11-29, tablet, merge of b70853c explainers + e2e25e7 Invoice empty state)
- **92. VERIFIED: fan explainers.** Nine items. Invoice/Quote faded "Needs a client first", tap opens Sam: "To invoice you need these first, in this order: 1. A client 2. A job or a quote" with Not now / Add a client. After a client and job were created (samtest: New client form, Client + job, General service), Job, Quote and Invoice went live. Chain works end to end for the fan.
- **93. Explainer has a letter avatar and no portrait** ("O" for Otto on the saved screen; the explainer shows only the name "Sam"). Heads have portraits elsewhere (Otto's question row shows his photo). Use the portraits (Von Restorff, Jakob).
- **94. Fan top item overlaps the content behind it:** "Product" sits on top of the faded "Add a job" button; labels collide. Scrim too light / fan too tall for the screen at 9 items (same family as 82, 84).
- **95. Invoice empty state (88) is honest but a dead end for a new owner.** The Sam card says "Invoices start from a finished visit" and offers "Back to the schedule". There is still no "New invoice" (no create path on Android or the server for the app). Open decision for Tim: server action `create_manual` (client + lines) from money-tab-server, then the Android form.
- **96. HIGH (trust): visit Start and Complete stayed "waiting to send" for over 2 minutes on full Wi-Fi.** The Schedule shows "Saved on phone: 2 items - sending when signal returns" although the tablet has signal; the "Complete saved on the phone - waiting to send." banner also stays on the Schedule list. Not diagnosed (logcat gave nothing); needs the app's own outbox log or the debug panel. Possible causes: samtest feed restricts, a 4xx the queue retries forever, or the queue not flushing without an app resume. The wording "when signal returns" is wrong if the cause is not signal. Laws: Doherty, Tesler, Peak-End.
- **97. The finished $0.00 visit did not appear in Invoice "Finished visits"** (possibly because 96 is unsent, or because a $0 visit is not billable). Re-check after 96 is fixed, with a priced visit.
- **98. New client form:** works well with test data; "2 more fields to save" counter and "Fill from where I am" good. On open with keyboard the page shifts and the focused field can sit under the keyboard (street/city/postal). Check scroll-into-view.

## Round 18 (2026-11-29, tablet, merge 0b522fa: includes 6eba60d location fix; server 422 location_required live cf4b3688b)
- **99. VERIFIED (96, 97): the stuck Start/Complete drained.** After the fix the "Saved on phone: 2 items" banner cleared, the finished visit appeared under Invoice "Finished visits" with Create draft, and the draft appeared under "Your drafts" with Send. The visit-to-invoice path works end to end up to Send (Send not pressed: it emails a client).
- **100. Raw date string on the finished-visit row:** "General service · M11 29 · $0.00" (expected "Nov 29"). Format bug (same family as the receipts date fix 6ea95aa).
- **101. After "Create draft" the card does not leave the list.** The banner says "Draft saved. Numbered when online" but the visit stays under Finished visits and "Your drafts" says "No drafts." until the screen is reopened ~30 s later. An owner will tap Create draft twice. Move the row at once (optimistic), show the draft with "Waiting to number". Laws: Doherty, Zeigarnik, error prevention.
- **102. "Numbered when online" shown while the tablet is online.** Wording implies the owner has no signal; say "Draft saved. It gets its number in a moment."
- **103. HIGH (money, client-facing): a draft row offers Send with only the client name and "$0.00".** No lines, no date, no number, no preview of what the client will receive, no confirmation. Add a review step (lines, total, who it goes to, branded preview) before Send; this is also where the tenant-branding sample invoice belongs. Laws: error prevention, Peak-End, Tesler.
- **104. A $0.00 visit can be drafted and sent.** Ask before creating a $0 invoice ("This visit has no price yet. Add one?").
- **105. Cold launch reopens the kept 4-receipt batch each time (89 again, seen on three launches).** Still unfixed in this merge.

## Round 19 (2026-11-29, tablet, merge 7c38732: receipts d8b83e6/7cfcacd + onboarding + android-new-invoice; server a0073483d LIVE with migration 1464)
- **106. VERIFIED: manual invoice end to end on production.** Add > Invoice shows "New invoice"; picks the client's property (Today list + search); form has Notes, "Type a line", live Subtotal / GST 5% / Total ($100.00 + $5.00 = $105.00); Save draft; "Draft saved. It gets its number in a moment." (102 fixed); the draft appears under Your drafts as $105.00, exactly one for one tap. Server created it through `create_manual` (live since this session). Send not pressed.
- **107. VERIFIED (105): the kept receipt batch no longer reopens on a clean cold start;** lands on the Schedule. (A review screen seen right after install was only the previous process being restored.)
- **108. Stale hint on the invoice form after saving:** "Wait for the current invoice to finish saving." stays on screen 20 s after "Draft saved" appears. Clear it when the save is done.
- **109. STILL OPEN (103, HIGH): Send is one tap with no review.** Draft rows show only name and total. Add a review step (lines, GST, total, recipient, branded preview) and a confirm before Send. A draft with no recipient email can still show Send: check what Send does then.
- **110. Still open: 100 (raw date "M11 29" on the finished-visit row),  101 (list not updating at once), 104 ($0 invoice with no question).** Not seen fixed in this merge; recheck next round.

## Round 20 (2026-11-29, tablet, merge 421ca7a: android-native-timeclock e000fb7/4082c4a; samtest = tracking OFF)
- **111. VERIFIED: native Time Clock screen** replaces the web hand-off: Clock in (on the clock, running timer), Start break / End break, Clock out with a confirm dialog ("Your clock-out is saved on this phone first and will send when there is signal."). Offline (airplane): clock-out saved and listed "Clock out - waiting to send"; after reconnect it sent, the waiting line cleared, state "Off the clock", no duplicate.
- **112. Location notice not seen: samtest has tracking off,** so no notice (correct by plan, B only for tracked users). To see it, a tracked user is needed (Mowology crew-type account or turn tracking on for a test user). Copy for the notice sent to the time-clock session after copywriting + Laws of UX (headline "Otto can log your time at each job"; extra lines on what is collected, when, and whether the office can see it; "Turn on location" / "Not now" equal reach). Claims to check: whether location is read in the background; that crew trails/live pins make the location visible to the office, so the notice must not say "only for time".
- **113. Raw server text in a banner:** "Not accepted by the office system - Start General service: Location is required to start a job timer. Enable location services and try again." Jargon ("office system") and the server's own sentence. Say what happened and what to do in plain words ("Your visit start wasn't accepted because location was off. Turn on location and start it again") with a button.
- **114. Stale banners never clear on their own:** the old refusal (from the earlier test visit) and "Clock out saved on the phone - waiting to send." both stay after the clock-out has sent. Clear a banner when its item is resolved; keep refusals until the person dismisses them but say which visit and when.
- **115. Samtest GPS-off rule still open (A/B/C):** a GPS-off tenant cannot start a visit (server refuses without a location). Clock in itself works without location.

## Round 21: Fable audit, UX / accessibility / native completeness (2026-11-29, code review of merge a5910f6; "V" = I re-read the line, "U" = not yet verified by me)
- **116 V. Raw server text is systemic:** `day/DayApi.kt:218` `message()` returns the server's `message`/`error` verbatim, about 58 call sites. Map known codes to app-owned sentences in one place; fallback for the rest. (Generalises 113.)
- **117 U. HTTP codes and "office system" in user copy:** "The office answered ${code} without error details." (`receipts/ReviewViewModel.kt:105`, `office/OfficeViewModel.kt:414`, `SamViewModel.kt:139`, `PennyViewModel.kt:106`, `EquipmentViewModel.kt:76`); "Not allowed (403)." (`OfficeViewModel.kt:412`); "Status ${code}" (`FieldToolsViewModel.kt:553`); "The office system said no." (`OfficeDocumentsViewModel.kt:106-172`); "(HTTP ${code})" (`PhoneContactsViewModel.kt:65,171,174`). One shared plain-words describe().
- **118 V. A 4xx refusal still blames signal:** `day/DayLogic.kt:363` says "the office system had a problem" only for >= 500; 4xx falls to "sending when signal returns". Give 400-499 their own line (needs a look, no retry promise).
- **119 V. Time Clock footer is jargon** (`day/DayScreens.kt:1667`: "The status above comes from the office system once it has answered. Unsent taps stay listed until accepted."), and the refusal prefix "Not accepted by the office system -" (`:1562`). Cut it or say "Saved on this phone first, then sent."
- **120 V. Clock out and Start break look identical** (both OUTLINE, stacked; `DayScreens.kt:1648`, `:1664`), the shift-ending one on top. Von Restorff, Fitts: make break quieter or separate them.
- **121 U. Destructive dialogs styled three ways** (Reject/Delete filled primary `receipts/ReviewScreens.kt:275,847,1240,1245`; Discard/Remove red outline `:721,1565`; Cancel-only dialogs put Cancel in the confirm slot `:182,1085,1093,1628`; titles "Upload Failed" vs "Action failed" `:877/876`). One destructive style in `ItActionDialog`.
- **122 U. Tap targets under 48 dp:** "Dock" / "Open full screen" (`ReviewScreens.kt:559,566`, ~32 dp), line-item rename rows (`:1578`).
- **123 U. About 65 `.clickable {}` have no role/label (22 in `ReviewScreens.kt`, 12 in `ReceiptIntakeScreens.kt`); expand rows do not announce expanded/collapsed.** Shared `itTap(role,label)`.
- **124 U. Images with no description** (receipt thumbnails/zoom `ReviewScreens.kt:967`, `ReceiptIntakeScreens.kt:177,223,390,788`, equipment photo `OttoScreens.kt:470`).
- **125 U. Gallery shows "Photo unavailable" while still loading** (`camera/PhotoGalleryScreens.kt:278-283`): one state for loading and failed (Doherty).
- **126 U. Clocked-in dot pulses forever, no reduced-motion check** (`day/TimeChip.kt:144-146`; onboarding bead `OnboardingFlow.kt:111` unless gated upstream).
- **127 U. Dates/times forced to English/US, not the device locale; 24-hour setting ignored** (`office/OfficeLogic.kt:365,383,398,628,790`, `receipts/ReviewLogic.kt:126`, `ReceiptScreens.kt:114`, `OfficeCarouselLogic.kt:126`); two styles coexist ("d MMM uuuu" vs "MMM d"). Source of "M11 29" (100) not found.
- **128 U. "signal" wording inconsistent** ("No signal", "No connection", "Needs a signal", "back online"; `ui/ittai/ItOfflineLine.kt:19` is the intended single line); `auth/AccountScreen.kt:136,151` shows "action(s)".
- **129 U. Tablet stretch:** only receipts and sign-up cap their width; Day, Office, Sam, Otto, Penny have no cap or two-pane layout (800 px tablet shows full-width buttons).
- **130 U. Likely cause of 90 (squeezed "Check…" pill):** `widthIn(max = 120/128.dp)` columns at `ReviewScreens.kt:939,1332`; not rendered. Contrast of faded/disabled/amber states and text at 1.3 scale not measured; empty states and back paths not audited.
- Good already: header icon buttons 48 dp with role and description; `ItButton` 48 dp minimum; `ItNotice` polite live region with icon; reduced motion in fan, tab bar, quiz, camera, welcome, opening; confirms name the object; full-screen photo has Close; receipt date row has a spoken description.
- Native completeness inventory (Haiku, spot-checked): see `docs/plans/ittai-android-test-plan.md` and the build sessions started 2026-11-29 (sam-native, otto-native, account-native, money-export-native, plus service-form, snap-invoice, time clock).

## Round 22: Fable audit, security and privacy (2026-11-29, code review of merge a5910f6; no high-severity defect found)
- **131 V. MEDIUM: sign-out never revokes the token server-side.** `auth/NativeAuthSession.kt:249-265` clears local state only; no logout/revoke call exists in the app. Mobile JWTs live 30 days (`app/Core/Auth/PhoneSignIn.php:159`); only a password change (`pwd_v`) or `is_active` invalidates one. A token lifted from a lost or rooted phone keeps working up to 30 days after "sign out". Fix: per-user token version or `jti` deny-list checked in `JwtAuth.php`, bumped by a sign-out endpoint the app calls best-effort. (Server change: Codex review first.)
- **132 V. MEDIUM (Play policy): location permission can be requested without the prominent disclosure.** `tracking/TrackingSetupScreen.kt:119-124` launches the OS prompt whatever `state.consent` says (disclosure card is server-fetched and says "unavailable" offline); `day/FieldToolsScreens.kt:895-898` ("Use my location") prompts with no notice. Clock-in does it right (`DayScreens.kt:616-626`). Fix: gate both on the same built-in notice, text bundled in the app.
- **133 U. LOW: plaintext token fallback** `auth/TokenCipher.kt:56-61` (`sealOrPlain`, used by `tracking/TrackingApi.kt:102,120,171`): if the Keystore refuses, the shift JWT is stored in clear SharedPreferences; native sign-in fails closed, these do not.
- **134 U. LOW: files survive sign-out and business switch:** accountant exports (`office/PennyViewModel.kt:163-189`), trip PDFs (`trip/TripLogViewModel.kt:47`), equipment photos (`office/OttoScreens.kt:435`) in `cacheDir`; `day_status_cache_json.user.N` missing from `auth/SignedOutDataWipeLogic.kt:15-36`.
- **135 U. LOW: FileProvider paths wider than used** (`res/xml/file_paths.xml:3-4` exposes all external storage and the cache dir including `update/*.apk`; provider not exported).
- **136 U. LOW: server reply bodies in logcat in release** (`day/DayRepository.kt:289` up to 300 chars of server JSON; `receipts/ReceiptIntakeViewModel.kt:271` a receipt total). No tokens.
- **137 U. LOW: update checksum optional** (`update/SelfUpdateLogic.kt:44-50,102`); not exploitable for code execution (PackageInstaller enforces same signing key), integrity rests on TLS if the feed omits `apk_sha256`.
- **138 U. LOW: third-party cookies enabled in the WebView shell** (`WebShellActivity.java:95`, Mowology flavour only).
- Sound: Keystore AES-256-GCM token storage, `allowBackup=false`; only `MainActivity` exported; deep-link allow-list; WebView debugging/mixed content/cleartext off; self-update https + exact host + PackageInstaller; tenant host check and queue quarantine on business switch; sign-up code hashed, expiring, throttled; role checks duplicated on the server; crash vitals carry class and top frame only.
- Not verified by the reviewer: sign-in captcha; `LOCAL_TEST_SITE` in production config; an old debug network-security override reaching a release `tenanttest` build; plugin code; `MwCameraActivity` internals; `JwtAuth.php` still accepts tokens without `biz`/`pwd_v` (should all have expired by mid-December 2026).

## Round 23: Fable audit, field work: schedule, visits, time clock, queue (2026-11-29, code review of merge a5910f6; "V" = I re-read it)
- **139 V. HIGH: a row the server will never accept freezes the whole queue, clock-out included.** `day/DayLogic.kt:333` `classifyAnswer` sends every 5xx, every 2xx with `success:false`, and every 4xx without a JSON body to WAITING; `day/DayRepository.kt:254,284-290` bumps `attempts` (never read for a decision in the day queue) and drain returns at the first waiting row. Server cases the reviewer found: `timer.php:329` turns thrown business refusals ("Job not found", "No active timer for this job", "Timer already running") into HTTP 500; `timer.php:313` answers a failed skip as 200 `success:false`. Sequence: skip a visit offline that the office already completed, and the skip retries forever; the clock-out behind it never reaches the server. Fix: treat 2xx `success:false` as refused; for 5xx do what `FieldCreateOutboxWorker.kt:42` already does (count, let independent later rows pass, surface after N tries). Server: business refusals should be 4xx.
- **140 U. HIGH: offline Start then Complete queues a second Start that blocks the queue.** `day/DayViewModel.kt:271,290,309,854`: when the status call fails, `load()` falls back to the cached status and resets `timerVisitId` and the `day_timer_visit_id` pref to the old "no active job"; `completeAt` then passes `needsStart = timerVisitId != visitId` and queues Start #2 plus Complete. On reconnect Start #1 lands, Start #2 gets "Timer already running" (`TimeclockFunctions.php:413`, returned as 500 by `timer.php:329`), which is treated as waiting (see 139). Fix: derive "timer running" from a pending `start` row too and never overwrite `timerVisitId` from a cached status; server: answer "already running" as a 2xx no-op. (Matches what I saw on the tablet in rounds 17/18.)
- **141 U. MEDIUM: a clock-in the server declines to record can never leave the queue.** `day/DayRepository.kt:336-350`: `afterSent` returns false when a clock-in answer has no shift id; `clock.php:183-187` answers `success:true, recorded:false, clocked_in:false` (phone clock more than 7 days behind, or replayed after 7 days). Treat `recorded:false` as a refusal and show the server's message.
- **142 U. MEDIUM: a replayed offline Start never sends `queued_at`.** `day/DayRepository.kt:244-248` vs `timer.php:122` (the special-request gate recognises a replay by `queued_at`; the app sends `queued` and `client_time`). Reviewer did not read `SpecialRequestGate::check()`.
- **143 U. MEDIUM: client address text stays on the phone after sign-out.** `auth/SignedOutDataWipeLogic.kt:24-45` and `tracking/AuthLogic.kt:59` omit `day_status_cache_json.user.N` (active job title and property address), `day_cache_json.user.N`, `day_timer_visit_id.user.N`. Add to `USER_SCOPED_BASES`. (Same family as 134.)
- **144 U. LOW: a clock-in tap held behind the location notice lives only in memory** (`day/DayViewModel.kt:392,408`); a process kill loses the tap and its time. Persist the pending tap per user.
- **145 U. LOW: punch location is gated only by the Android permission** (`day/DayViewModel.kt:1036`, `DayRepository.kt:174`), not by `app_tracking_enabled` or recorded consent; the server stores it on the time entry. Confirm against "GPS off by default".
- Sound: `client_time` captured at the tap and reused on every retry; idempotency key persisted per row and cached by the server; 4xx JSON refusals dropped with the message saved; owner-scoped rows and session stamps; Room migrations, unique sync worker with backoff; tracking service foreground contract; consent default false; sign-out stops the service and wipes the geofence file; `FieldCreateOutboxWorker` handles 4xx vs 5xx correctly. Not reviewed in depth: `launch/`, `MwTrackingPlugin`, `TrackingSetupScreen` UI.

## Round 24: Fable audit, money: receipts, office documents, Money page (2026-11-29, code review of merge a5910f6; "V" = I re-read it)
- **146 V. HIGH (tenant isolation): quote/invoice outbox and price-list/invoice caches are keyed `office_docs.<userId>.*` with no business host** (`office/OfficeDocumentsStore.kt:10`); `auth/TenantDataQuarantine.kt:15-30` and `SignedOutDataWipeLogic.keysToRemove` do not cover them. Sequence: owner of business A (user id 1) queues a quote or "create invoice" offline and signs out; owner of business B (also id 1) signs in; `OfficeDocumentsWorker.kt:21-29` posts A's `property_id`/`visit_id` into B's database and `open()` shows A's cached client names and totals. Fix: key by host + user as `ReceiptActionQueueLogic.storageKey` does; add to quarantine and wipe.
- **147 V. MEDIUM: a draft invoice shows "Paid" on the Money page.** `money/MoneyModels.kt:70` `if (owing <= 0 && status != "paid") status = "paid"`, but the server sends `amount_owing = 0.0` for every status outside sent/viewed/partial/overdue and includes drafts (`app/Modules/Money/Services/MoneyOverviewService.php:307,320`). samtest has two drafts. Relabel only open statuses, or trust the server status.
- **148 U. MEDIUM: discarded or filed receipts can come back as a second expense.** `receipts/ReceiptIntakeViewModel.kt:731-734` `deleteDraft` deletes the row first and the photo second (failure swallowed), `ReceiptUploadWorker.kt:150-160` `rescueOrphans` re-inserts it after 60 s and posts to `/expenses/receipt-capture` with a `client_ref` never registered. Use `ReceiptFiles.remove` (files first) or a tombstone. Server image-hash dedupe not verified.
- **149 U. MEDIUM: duplicate lookup fails open** (`ReceiptIntakeViewModel.kt:652-660,449-451`): "File all that look right" files every unopened receipt with no duplicate check when the lookup times out or 5xx's. Treat a failed lookup as not eligible.
- **150 U. MEDIUM/LOW: receipt action queue treats every 4xx as REFUSED, including 409 `in_progress`/`unconfirmed`** (`receipts/ReceiptActionQueueLogic.kt:36-41`; server `receipt-actions.php:55` IdempotencyGuard): an approve that timed out after the server committed shows "refused" though approved; a 2xx `success:false` retries forever on the head row (`ReceiptActionWorker.kt:27`).
- **151 U. LOW:** no in-flight check before enqueue, so a double-tapped Approve/Reject posts twice with different keys (`receipts/ReviewViewModel.kt:719-725`). **152:** a 401 on the queued expense-save returns success with no token refresh, drain stops (`ReceiptUploadWorker.kt:87`). **153:** unordered `rememberSaveBody` writes can leave an older total (`ReceiptIntakeViewModel.kt:718`). **154:** receipt total logged to logcat in every build (`:270`; same family as 136).
- Reviewer's "no create_manual on the server" is NOT a finding: its worktree was behind `feature/language`; the action is live (a0073483d) and was used from the tablet.
- Sound: expense-save replay dedupes on `receipt_media_id`; receipt-capture carries a stable `client_ref`; invoice Send only through the review sheet with recipients and a per-invoice lock; quote/invoice creates carry `client_request_id` plus Idempotency-Key and keep order; Sam, Penny and review writes go through `ActionGuard` with a server-side admin check; approval rights enforced on the server; amount parsing, cents rounding and BigDecimal quote totals correct; receipt queue, `MoneyCache`, `VendorItemStore` host/user-scoped and quarantined; stale Money copy labelled with its time.
