# Ittai buttons: design language

Status: **DRAFT, all open calls decided by Tim 2026-12-04; awaiting his read-through.** Nothing in the CRM, iOS
or Android has changed yet.
Foundation: Ittai Design System v1.2 (frozen), flat. Live specimen: [specimen.html](specimen.html).

Colours are brand tokens, never tenant colours, until the design is finished on every page and platform
(Tim, 2026-11-14). Contrast figures below are targets; they have not yet been run through
`scripts/ittai-contrast.py`.

## 1. Rules

1. **One filled button per decision.** Everything else steps down (outline, then ghost).
2. **The expected answer is the filled brand-navy button and it comes last.** Rightmost in a row, bottom of a
   stack (section 4). Decided by Tim 2026-12-03 for both apps.
3. **The label says the action.** Verb first, sentence case, no full stop: "Create workspace", not "Create".
4. **Disabled says why.** The button stays focusable and tells you what is missing when tapped.
5. **Loading keeps the button's width,** blocks a second tap, then says what happened.
6. **Focus is always visible:** a 2px ring, 2px away from the button, in the focus colour.
7. **Targets:** 44px on desktop, 48px under 1024px or on touch, 64px for a crew main action.
8. **Flat.** No shadows on buttons. State is shown by fill, border and the focus ring only. Confirmed by Tim
   2026-12-04 after comparing a raised idea. Why: v1.2 reserves elevation for what floats (sheets, bottom nav);
   fill and border read in dark and field modes where soft shadows fail; one look all three platforms can match.
   A change would be a new design-system version.

## 2. Anatomy (five layers)

| Layer | Primary | Outline | Ghost | Danger |
|---|---|---|---|---|
| Focus ring | 2px focus colour, offset 2px | same | same | same |
| Label | 600, on-brand colour | 600, text colour | 500, meta colour | 600, on-danger colour |
| Border | none | 1px line (neutral) | none | none |
| Fill | brand | transparent | transparent | danger (status-blocked) |
| Shadow | none | none | none | none |

Radius 10 (`--it-radius-md`). Side padding 16. Label Inter 14 on desktop, 16 on phones.

**Two outlines (corrected 2026-12-04 after auditing the live CRM).** The default outline is the quiet neutral line the
lists already ship (1px `--it-line`, text-colour label). A navy outline (1px brand, brand label, class
`btn-outline-brand`) is used only beside a filled button, as "Not driving" sits beside "Send". Navy outlines on
every table row would be much louder than the live CRM and than the "rows before cards" rule allows. Danger on a
table row is the outline in the danger colour; solid danger is the confirm step only.

## 3. Kinds and sizes

| Kind | Height | Use |
|---|---|---|
| Standard | 44 desktop, 48 under 1024px or touch | Everything by default. |
| Dense | 36 desktop only, 48 on touch | Row actions in desktop tables ("Edit", "Remove"). |
| Decision tile | min 96 on web, grows with its content, radius 14 | A choice with a consequence. Icon, bold action, one line saying the result. **Phones and tablets only**, not the desktop CRM. From the Android trip gate. |
| Icon only | square, same height as its row | Needs an accessible name. |
| Main action (phone) | 56 full width, 64 for crew | One per screen, pinned in the thumb zone. |

## 4. Placement

- **Pair in a row:** quieter option on the left, filled expected answer on the right.
- **Stacked (narrow screens, tiles):** same order read downwards, so the **filled button is at the bottom**,
  nearest the thumb. The quiet way out ("Not now") sits **directly above** the filled button, never below it.
- Keep the bottom button clear of the home-indicator bar (safe-area inset).
- A "way out" is a ghost button with a real label, never bare grey text (the Android "Manager override" is the
  case to fix).
- One filled button per **decision context** (a card, a dialog, a form), not per page. A dense page with row
  actions may show several; the rows' buttons are outline or ghost.
- A pair is at most one filled and one quieter button. Three or more choices: the filled one last, the rest as
  outline or ghost above or to its left.

## 5. States

| State | Rule |
|---|---|
| Rest | as section 2 |
| Hover (pointer only) | fill moves 14% toward text colour (outline: 9% brand wash; ghost: selected fill) |
| Pressed | fill moves 28% toward text colour (outline: 18% wash; ghost: sunk fill). No movement, no opacity change. |
| Focus (keyboard) | `:focus-visible` only: 2px focus colour ring, 2px offset |
| Disabled | `aria-disabled="true"`, not the `disabled` attribute. Sunk fill, line border, meta text (never opacity). Focusable. The reason is always shown beside it on touch screens (no hover or cursor to hint), and also as a message when tapped. Avoid disabling where the user can simply be told on tap. |
| Loading | width locked to its resting width, label hidden, 18px spinner, `aria-busy="true"`, second tap ignored. A visible word names the work from the first tap ("Saving quote…"), so a slow link never looks stuck; the spinner alone is not enough. |
| Failed | label becomes the retry ("Retry send"), a status line says what happened and what is safe ("The quote is saved on this phone."). Nothing says "sent" or "saved" unless the server confirmed. |

## 6. Tokens

Existing v1.2 tokens: `--it-brand`, `--it-surface`, `--it-sunk`, `--it-selected`, `--it-line`, `--it-text`,
`--it-meta`, `--it-radius-md` (10), `--it-radius-lg` (14), `--it-stroke-hairline` (1), `--it-stroke-focus` (2),
`--it-target-desktop` (44), `--it-target-phone` (48), `--it-target-crew-action` (64), `--focus`.

Needed and not yet defined (to add to the token source, not hard-coded):
`--it-on-brand` (white in light and field, #0F1512 in dark), `--it-danger` and `--it-on-danger` (status-blocked
and its label colour), `--it-target-dense` (36).

## 7. Accessibility checks

- Label contrast 7:1 in light, dark and field (run `scripts/ittai-contrast.py` on the new tokens).
- Status is never colour alone: a failed button's status line carries an icon and words.
- `prefers-reduced-motion`: no transitions, slower spinner. `forced-colors`: 2px `ButtonText` border on filled
  buttons.
- Every icon-only button has an accessible name. Tile icons are decorative.

## 8. Where each platform stands (2026-12-04)

| Platform | Today | To change |
|---|---|---|
| Web CRM | Ittai shell is opt-in (`it_design` cookie). Buttons restyled page by page (lists, calendar filters, job pages), about 250 pages use `.btn`. Primary uses the tenant green. | One global layer in the shell on brand navy; the three page copies removed. |
| iOS | `ItButtonStyle` (primary, outline, ghost, 48pt, radius 10). Pressed is 0.8 opacity, disabled is 0.55 opacity, tenant colour. Decision tile not found. | Brand colour, pressed by fill, disabled by sunk fill plus reason, add the tile. |
| Android | Decision tile exists on the trip gate. | Fix the ghost way-out; confirm pressed and disabled behaviour. |

## 9. Decided by Tim, 2026-12-04

1. **Rollout:** the new buttons ship behind the "Try the new design" switch (`it_design`). The old CRM is untouched
   for anyone not opted in.
2. **Old class names map onto the spec** (table below).
3. **Scope:** CRM office pages and the crew apps (iOS, Android). Not the public website (orange accent) or the
   customer-facing pages: separate systems.
4. **Decision tile height:** 96px minimum on web, grows with content.
5. **Decision tile on phones and tablets only.** The desktop CRM uses standard and dense buttons.
6. **Danger is a solid fill,** used on the confirm step. Anything that deletes, or sends to a client, goes through a
   confirm step (the "Review", then "Send now" pattern already used for client emails). A delete on a table row is
   an outline button with a danger border and label (my default, not yet confirmed), never a solid one.
7. **Pressed is shown by fill, not opacity,** on web, iOS and Android. This also retires the 0.55 disabled opacity,
   which fails AAA.

Not yet decided (can wait): segmented toggles (`btn-check` groups), the wording of destructive confirms, and whether
web or native parity is built first (my recommendation: web first).

### Old classes to the spec

Counts and class names come from an older branch: re-audit on `feature/language` before mapping.

| Old class | Becomes |
|---|---|
| `btn-primary`, `btn-success`, `mw-btn-green`, `mw-btn-primary` | Primary (filled brand navy) |
| `btn-secondary`, `btn-outline-secondary`, `btn-outline-primary`, `btn-outline-success`, `btn-light` | Outline |
| `btn-warning`, `btn-outline-warning` | Outline, warning shown by icon and words, never colour alone |
| `btn-danger` | Danger (solid), confirm step only |
| `btn-outline-danger` | Outline with danger border and label (row actions) |
| `btn-link` | Text link, unchanged |
| `btn-sm`, `btn-xs` | Dense |
| `btn-lg` | Standard; the phone main action is set by context, not by class |
| `btn-block` | Full width |
| `mw-btn-dismiss`, `mw-btn-icon` | Ghost and icon-only; check each use before mapping |

## 10. How the walker enforces this

Tim, 2026-12-04: "the walker should always check design rules are enforced; buttons are a good start."

| Layer | Where | When it runs |
|---|---|---|
| Source rules (shadow, opacity states, tenant fill, new `.mw-btn-*` classes, generic labels) | `scripts/guardian/rules.py`, `button-*` rules | phpunit, every commit (a ratchet: counts may only go down) |
| Rendered rules (size, flat, brand fill, disabled, label, focus ring, one filled per block, filled button last) | `scripts/design-rules/check-buttons.mjs`, real Chrome, desktop and phone width, every office page in the Ittai design | `scripts/local-site.sh smoke` (a ratchet: `scripts/design-rules/baseline.json`) |
| Rule-to-check map | `scripts/design-rules/rules.json` | phpunit: `tests/Unit/Docs/ButtonRulesEnforcedTest.php` fails if a rule in section 1 has no check or walk row, or a check maps to no rule |
| Behaviour a stylesheet cannot prove (disabled says why, loading keeps width) | Walk row, `docs/plans/android-walk-order.md` stage 12 | Every walk |

Adding a rule to section 1 means adding it to `rules.json` in the same commit. To add a page to the rendered walk, add it
to `PAGES` in `check-buttons.mjs` and run `--baseline`. A check is proven by a negative control: block the stylesheet
(`DESIGN_RULES_BLOCK=ittai-buttons.css`) and the walker must report violations. The iPhone and Android walkers get the
same checks when their lists are written (native buttons: height, filled-last order, a visible focus or selection state).
