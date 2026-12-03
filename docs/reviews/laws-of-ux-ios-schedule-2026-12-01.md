# Laws of UX pass: iPhone Schedule and visit (from Tim's 7 screenshots, 2026-12-01)
Read from pictures only (docs/reviews/ios-*-reference-2026-12-01.png), not the code, not a device. Verdict per element; law named. Each FIX needs the iPhone code read before it is changed.

| # | Screen / element | Law | Finding | Fix |
|---|---|---|---|---|
| 1 | Header, all screens: "Decision status unavailable" | Aesthetic-Usability, Cognitive Load, Peak-End | Reads as a fault on every screen, even with stops and the clock running. The line is the first thing seen. | FIX: show nothing or a calm real status; never an "unavailable" text. Find where it is set. |
| 2 | Empty day | Peak-End, Aesthetic-Usability | Calm icon, clear line. Good. | PASS (Android should match). |
| 3 | Line list: numbered nodes, one Navigate | Von Restorff, Hick, Goal-Gradient | One primary action on the current stop only; numbers show order and progress. | PASS. Check the other stops can still be reached with one tap (Fitts). |
| 4 | Day chips with dots | Proximity, Serial Position | Dot = has stops. Selected chip filled. Dots are the same size for 1 stop or 12: fine, calm. | PASS. A dot alone is colour/shape only: add a spoken "N stops" (a11y). |
| 5 | Clock in becomes a "0:05" pill | Doherty, Jakob | State is clear, but the pill is not obviously tappable to clock out. | DECIDE: keep pill but give it a visible "Clock out" affordance on tap/long press hint, or show "Clocked in 0:05". |
| 6 | Map: stacked pins (1+2, 5+6+7) | Proximity, Fitts | Overlapping pins cannot all be tapped. | FIX: cluster with a count or spread on zoom. |
| 7 | Map: labels only on nearest pins, crew dot "NC" | Selective Attention, Tesler | Calm. Crew dot is useful; must follow tracking consent. | PASS; consent rule noted in backlog. |
| 8 | Map stop card: Directions primary, Move quiet, amber reason | Von Restorff, Hick | Good hierarchy. The card covers the lower third and hides the map pin it belongs to. | LOW: keep the selected pin visible above the card. |
| 9 | Card list: dense (name, address, chip, last done, crew strip, ETA, menu) | Cognitive Load, Chunking, Miller | Six kinds of information per card; ETA right-aligned but wraps ("est. arrival" on a second line) and crew initials NC · TS · DR are cryptic. | FIX: drop the ETA to one line ("09:00 · 1.0 km"), name the crew strip (hover/long press) or show names; the ... menu target is small (Fitts). |
| 10 | Amber "Skipped Fri — last done 54 days ago" | Von Restorff, Peak-End | Useful, quiet. Amber is also an icon + words, not colour only. | PASS. |
| 11 | Visit detail: Skip Visit vs Start Job | Hick, Fitts, Von Restorff | Two big buttons of equal size and adjacent; Skip is destructive-ish and sits first (left) at the same height as the primary. | FIX: make Skip smaller or confirm it; keep Start Job the only big one. |
| 12 | Photo proof: After/Social locked | Zeigarnik, Goal-Gradient, Tesler | Teaches order without errors. Greyed text contrast is low. | PASS; check contrast (the grey on grey is near 3:1). |
| 13 | Work Record: "Enter a checklist item" before any tap | Postel | Error on an untouched field. | FIX: show only after a tap on Add with empty text. |
| 14 | Work Record: "Add" looks disabled | Fitts, Von Restorff | Grey underlined text beside the field. | FIX: real button, enabled when there is text. |
| 15 | Work Record: no visible Complete | Flow, Peak-End, Zeigarnik | After checking items there is no end action in view; the visit has no peak or close. | DECIDE: where does the visit finish? A "Finish visit" bar when all items are done (and a calm confirmation) is the usual answer; check the real screen below the fold first. |
| 16 | Bar icon changes with mode (list/map/cards) | Jakob, Mental Model | Icon shows the current mode, not the next one; users may tap expecting the shown view. | DECIDE: small label or a one-time hint; test with Claudia. |

Not checked: iPhone dark and field mode, large text on iPhone, VoiceOver, landscape, real device speed. Not seen: Materials and Notes tabs, the ... menu, the day picker.
Next: Tim picks which FIX/DECIDE rows go to the iPhone build; a Codex screens critique of the seven pictures (scripts/codex-screens.sh) as a second view; run the same table on the Android screens after they are rebuilt on this reference.
