## 1. Wrong, misapplied, or vague

The document’s strongest findings are often attached to the wrong law:

- Premature validation is not **Postel’s Law**; it is error prevention, appropriate feedback, and avoiding blame before interaction.
- A control that looks disabled is primarily a signifier/affordance and contrast problem—not Fitts’s Law. Fitts concerns target size and distance.
- Destructive actions beside primary actions concern error prevention and action hierarchy—not Hick or Fitts.
- Duplicate text is not necessarily Occam’s Razor; duplication may aid comprehension. Fail it only when it adds no information or causes repeated accessibility output.
- Inconsistent counts and progress are data-integrity/state-consistency defects, not Cognitive Load or Goal-Gradient effects.
- “Unavailable” on a healthy screen is false system status, not Aesthetic-Usability or Peak-End.
- State loss on rotation is continuity/recovery failure, not Tesler’s Law.
- Miller’s Law should not justify arbitrary item limits; “7±2” is frequently overgeneralized.
- Grey locked tiles may communicate sequence, but can hide future actions and resemble unavailable content. Calling this a “good pattern” is too categorical.
- “Show nothing rather than an apology” could conceal a genuine failure. Show nothing only when the missing status has no user consequence.
- “The safe, primary action should be the only big one” may make a destructive or premature action overly prominent. Hierarchy should follow task intent and risk.
- “Every idea” and “one finding per element” are costly constraints. Findings often span a workflow, state transition, or shared component.

## 2. Missing principles and field heuristics

Add Nielsen’s usability heuristics, accessibility, error prevention/recovery, recognition over recall, progressive disclosure, direct manipulation, safe defaults, undo, resumability, and explicit system/network state.

Field-specific requirements should cover:

- Direct-sun testing on physical devices at realistic brightness; never infer sunlight readability from WCAG contrast alone.
- Glove/wet-hand trials and alternatives to precision gestures.
- One-handed tests in both hands; critical actions must not require grip changes.
- Interruptions: background, lock, call, rotation, process death, then resume without losing entered data.
- Weak/offline signal: timeout, retry, queued state, duplicate prevention, conflict handling, and visible “saved locally/sent” distinctions.
- No color-only, vibration-only, or audio-only status.
- Camera, GPS, battery, and permissions failure paths.

## 3. Checkable refinements

- Interactive target passes at **48×48 dp Android** ([Android guidance](https://developer.android.com/guide/topics/ui/accessibility/views/apps-views)) and **44×44 pt iOS** ([Apple guidance](https://developer.apple.com/design/tips/)); for gloves, validate a larger project target experimentally—**UNSURE** that any universal glove size exists.
- Text contrast: **4.5:1**, or **3:1 for WCAG large text**; essential controls, states, and graphics: **3:1** ([WCAG 2.2](https://www.w3.org/TR/WCAG22/)).
- Do not use WCAG’s **24×24 CSS px** web minimum as the mobile-app design target.
- Large-text pass: no clipped, overlapping, hidden, or unreachable content at platform accessibility sizes—not merely font scale 1.3.
- Feedback pass: every tap immediately produces a visible state; operations exceeding the measured normal interaction delay show progress and remain cancellable where safe. Exact timing threshold: **UNSURE**; establish from field measurements.
- Offline pass: terminate the app after an offline edit, reopen, reconnect twice, and confirm exactly one submission with preserved attribution/time.
- Interruption pass: after each lifecycle interruption, restore field values, cursor/task position, and pending state.
- Accessibility pass: complete the task using actual VoiceOver and TalkBack, not dumps.

## 4. Better review procedure

Start with task, user, environment, risk, and success metric—not laws. Map the happy path plus loading, empty, error, permission, interruption, and offline states. Run automated geometry/contrast checks, then real-device accessibility and field-condition tests. Conduct five or more representative-user sessions where practical; compare completion rate, median time, wrong taps, reversals, assistance, and unrecovered data loss. Treat laws only as diagnostic prompts after observed failures. Rank by severity, frequency, and recoverability; retest the same scenario after correction.

## 5. One-screen checklist

1. Primary task is obvious without explanation.  
2. Current state and next action are named.  
3. Targets meet 48 dp Android / 44 pt iOS.  
4. Text and UI contrast pass WCAG AA.  
5. Color is never the sole signal.  
6. Large text causes no loss or overlap.  
7. VoiceOver/TalkBack order and names work.  
8. One-handed use needs no grip change.  
9. Gloves cause no precision-dependent failure.  
10. Sunlight test remains readable.  
11. Loading, empty, error, and offline states are honest.  
12. Inputs survive interruption and rotation.  
13. Retry cannot create duplicates.  
14. Destructive actions require recovery or confirmation.  
15. Pass is based on observed task completion.